<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\Inventory\OutboundPickWave;
use App\Models\Inventory\OutboundPickWaveOrder;
use App\Models\Inventory\OutboundPickWaveTask;
use App\Models\Inventory\StockOutOrder;
use App\Models\Inventory\StockOutOrderItem;
use App\Models\Inventory\StockReservation;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OutboundWaveService
{
    public function __construct(
        protected StockReservationService $reservationService
    ) {
    }

    /**
     * Consolidate multiple Stock Out orders into a single Wave Pick Sheet sorted by storage bin/zone.
     */
    public function createWave(array $payload, ?int $companyId, ?int $branchId, string $actor): OutboundPickWave
    {
        return DB::transaction(function () use ($payload, $companyId, $branchId, $actor) {
            $orderIds = array_values(array_unique(array_map('intval', $payload['stock_out_order_ids'] ?? [])));
            if (empty($orderIds)) {
                throw new DomainException('Select at least one Stock Out order to build a Pick Wave.');
            }

            $orders = StockOutOrder::with(['items.inventoryItem'])
                ->whereIn('id', $orderIds)
                ->lockForUpdate()
                ->get();

            if ($orders->count() !== count($orderIds)) {
                throw new DomainException('One or more selected Stock Out orders could not be found.');
            }

            foreach ($orders as $order) {
                if (in_array(strtoupper((string) $order->status), ['SHIPPED', 'CANCELLED'], true)) {
                    throw new DomainException("Order [{$order->order_number}] is {$order->status} and cannot be added to a pick wave.");
                }
                if (!empty($order->pick_wave_id)) {
                    $existingWave = OutboundPickWave::find($order->pick_wave_id);
                    if ($existingWave && !in_array(strtoupper((string) $existingWave->status), ['CANCELLED', 'COMPLETED'], true)) {
                        throw new DomainException("Order [{$order->order_number}] is already assigned to active wave [{$existingWave->wave_number}].");
                    }
                }
            }

            $groupedTasks = [];
            $totalRequested = 0.0;

            foreach ($orders as $order) {
                foreach ($order->items as $line) {
                    $reqQty = round((float) $line->requested_qty, 4);
                    if ($reqQty <= 0) {
                        continue;
                    }
                    $loc = trim((string) ($line->storage_location ?: ($line->inventoryItem?->storage_location ?: 'ZZZ-UNASSIGNED')));
                    $key = strtolower($loc) . '|' . strtolower((string) $line->sku);

                    if (!isset($groupedTasks[$key])) {
                        $groupedTasks[$key] = [
                            'inventory_item_id' => $line->inventory_item_id ?? $line->inventoryItem?->id,
                            'sku' => $line->sku,
                            'item_name' => $line->item_name,
                            'uom' => $line->uom ?: 'PCS',
                            'storage_location' => $loc,
                            'requested_qty' => 0.0,
                            'source_order_ids' => [],
                        ];
                    }

                    $groupedTasks[$key]['requested_qty'] = round($groupedTasks[$key]['requested_qty'] + $reqQty, 4);
                    if (!in_array($order->id, $groupedTasks[$key]['source_order_ids'], true)) {
                        $groupedTasks[$key]['source_order_ids'][] = $order->id;
                    }
                    $totalRequested = round($totalRequested + $reqQty, 4);
                }
            }

            if (empty($groupedTasks)) {
                throw new DomainException('Selected orders contain zero requested quantities.');
            }

            // Sort consolidated pick tasks along warehouse bin walking path
            uasort($groupedTasks, function ($a, $b) {
                $locCmp = strcasecmp((string) $a['storage_location'], (string) $b['storage_location']);
                return $locCmp !== 0 ? $locCmp : strcasecmp((string) $a['sku'], (string) $b['sku']);
            });

            $waveNo = $this->generateNextWaveNumber();
            $wave = OutboundPickWave::create([
                'wave_uuid' => (string) Str::uuid(),
                'wave_number' => $waveNo,
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'warehouse_id' => $payload['warehouse_id'] ?? null,
                'wave_name' => trim((string) ($payload['wave_name'] ?? "Wave {$waveNo}")),
                'pick_strategy' => strtoupper(trim((string) ($payload['pick_strategy'] ?? 'ZONE_BIN'))),
                'assigned_picker' => !empty($payload['assigned_picker']) ? trim((string) $payload['assigned_picker']) : null,
                'status' => 'DRAFT',
                'total_orders' => $orders->count(),
                'total_lines' => count($groupedTasks),
                'total_requested_qty' => $totalRequested,
                'total_picked_qty' => 0,
                'created_by' => $actor,
                'notes' => !empty($payload['notes']) ? trim((string) $payload['notes']) : null,
            ]);

            foreach ($orders as $order) {
                OutboundPickWaveOrder::create([
                    'outbound_pick_wave_id' => $wave->id,
                    'stock_out_order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'order_status' => $order->status,
                ]);
                $order->update(['pick_wave_id' => $wave->id]);
            }

            foreach ($groupedTasks as $task) {
                $task['outbound_pick_wave_id'] = $wave->id;
                $task['status'] = 'PENDING';
                $task['picked_qty'] = 0;
                OutboundPickWaveTask::create($task);
            }

            return $wave->fresh(['waveOrders', 'tasks']);
        });
    }

    /**
     * Release wave to warehouse floor pickers, optionally locking HARD reservations per order line.
     */
    public function releaseWave(int $waveId, bool $reserveHard, string $actor): OutboundPickWave
    {
        return DB::transaction(function () use ($waveId, $reserveHard, $actor) {
            $wave = OutboundPickWave::with(['waveOrders.stockOutOrder.items', 'tasks'])->lockForUpdate()->findOrFail($waveId);
            if (strtoupper((string) $wave->status) !== 'DRAFT') {
                throw new DomainException("Wave [{$wave->wave_number}] is {$wave->status} and cannot be released.");
            }

            foreach ($wave->waveOrders as $wo) {
                $order = $wo->stockOutOrder;
                if (!$order) {
                    continue;
                }

                if ($reserveHard) {
                    foreach ($order->items as $line) {
                        $need = round((float) $line->requested_qty, 4);
                        if ($need <= 0 || !$line->inventory_item_id) {
                            continue;
                        }

                        $already = StockReservation::where('reference_type', 'STOCK_OUT')
                            ->where('reference_id', (string) $order->id)
                            ->where('inventory_item_id', $line->inventory_item_id)
                            ->where('status', 'ACTIVE')
                            ->exists();

                        if (!$already) {
                            $this->reservationService->createReservation([
                                'inventory_item_id' => $line->inventory_item_id,
                                'reservation_type' => 'HARD',
                                'reference_type' => 'STOCK_OUT',
                                'reference_id' => (string) $order->id,
                                'reference_no' => $order->order_number,
                                'reserved_qty' => $need,
                                'branch_id' => $order->branch_id ?? $wave->branch_id,
                                'notes' => "Auto-reserved by Pick Wave {$wave->wave_number}",
                            ], $wave->company_id, $order->branch_id ?? $wave->branch_id, $actor);
                        }
                    }
                }

                if (strtoupper((string) $order->status) === 'DRAFT') {
                    $order->update(['status' => 'PICKING']);
                    $wo->update(['order_status' => 'PICKING']);
                }
            }

            $wave->update([
                'status' => 'RELEASED',
                'released_at' => now(),
            ]);

            return $wave->fresh(['waveOrders', 'tasks']);
        });
    }

    /**
     * Confirm consolidated wave picks and automatically distribute picked quantities back into underlying Stock Out order lines.
     */
    public function confirmWaveTaskPicks(int $waveId, array $picks, string $actor): OutboundPickWave
    {
        return DB::transaction(function () use ($waveId, $picks, $actor) {
            $wave = OutboundPickWave::with(['waveOrders', 'tasks'])->lockForUpdate()->findOrFail($waveId);
            if (!in_array(strtoupper((string) $wave->status), ['DRAFT', 'RELEASED', 'PICKING'], true)) {
                throw new DomainException("Wave [{$wave->wave_number}] is {$wave->status} and cannot record picks.");
            }

            $tasksById = $wave->tasks->keyBy('id');
            $orderIds = $wave->waveOrders->pluck('stock_out_order_id')->all();
            $now = now();

            foreach ($picks as $pick) {
                $taskId = (int) ($pick['task_id'] ?? $pick['id'] ?? 0);
                /** @var OutboundPickWaveTask|null $task */
                $task = $tasksById->get($taskId);
                if (!$task) {
                    continue;
                }

                $pickedQty = round(max(0.0, (float) ($pick['picked_qty'] ?? 0)), 4);
                $reqQty = (float) $task->requested_qty;
                $taskStatus = $pickedQty >= ($reqQty - 0.0001) ? 'PICKED' : ($pickedQty > 0 ? 'SHORT' : 'PENDING');

                $task->update([
                    'picked_qty' => $pickedQty,
                    'status' => $taskStatus,
                    'picked_by' => $actor,
                    'picked_at' => $now,
                ]);

                // Distribute consolidated picked quantity cleanly back into matching StockOutOrderItem lines
                $remainingToAllocate = $pickedQty;
                $orderLines = StockOutOrderItem::whereIn('stock_out_order_id', $orderIds)
                    ->where('sku', $task->sku)
                    ->orderBy('stock_out_order_id')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                foreach ($orderLines as $ol) {
                    $alloc = min((float) $ol->requested_qty, $remainingToAllocate);
                    $ol->packed_qty = round($alloc, 2);
                    $ol->save();
                    $remainingToAllocate = max(0.0, round($remainingToAllocate - $alloc, 4));
                }
            }

            // Recompute parent order statuses cleanly
            foreach ($wave->waveOrders as $wo) {
                $order = StockOutOrder::with('items')->lockForUpdate()->find($wo->stock_out_order_id);
                if (!$order || strtoupper((string) $order->status) === 'SHIPPED') {
                    continue;
                }
                $totalPacked = round((float) $order->items->sum('packed_qty'), 2);
                $allFulfilled = $order->items->every(fn ($i) => (float) $i->packed_qty >= (float) $i->requested_qty);
                $newSt = $allFulfilled && $totalPacked > 0 ? 'PACKED' : ($totalPacked > 0 ? 'PICKING' : $order->status);

                $order->update([
                    'total_packed_qty' => $totalPacked,
                    'status' => $newSt,
                    'picker_name' => $wave->assigned_picker ?: $actor,
                ]);
                $wo->update(['order_status' => $newSt]);
            }

            $freshTasks = $wave->tasks()->get();
            $totalPicked = round((float) $freshTasks->sum('picked_qty'), 4);
            $allDone = $freshTasks->every(fn ($t) => in_array($t->status, ['PICKED', 'SHORT'], true));

            $wave->update([
                'total_picked_qty' => $totalPicked,
                'status' => $allDone ? 'COMPLETED' : 'PICKING',
                'completed_at' => $allDone ? $now : null,
            ]);

            return $wave->fresh(['waveOrders', 'tasks']);
        });
    }

    public function cancelWave(int $waveId, string $actor): OutboundPickWave
    {
        return DB::transaction(function () use ($waveId, $actor) {
            $wave = OutboundPickWave::with('waveOrders')->lockForUpdate()->findOrFail($waveId);
            if (strtoupper((string) $wave->status) === 'COMPLETED') {
                throw new DomainException("Completed wave [{$wave->wave_number}] cannot be cancelled.");
            }

            foreach ($wave->waveOrders as $wo) {
                $this->reservationService->consumeReservationsForReference('STOCK_OUT', (string) $wo->stock_out_order_id, $wave->branch_id, $actor);
                StockOutOrder::where('id', $wo->stock_out_order_id)
                    ->where('status', '!=', 'SHIPPED')
                    ->update(['pick_wave_id' => null]);
            }

            $wave->update([
                'status' => 'CANCELLED',
                'notes' => trim(($wave->notes ? $wave->notes . ' | ' : '') . "Cancelled by {$actor}"),
            ]);

            return $wave->fresh(['waveOrders', 'tasks']);
        });
    }

    private function generateNextWaveNumber(): string
    {
        $year = now()->format('Y');
        $prefix = "WAVE-{$year}-";

        $last = OutboundPickWave::query()
            ->where('wave_number', 'like', $prefix . '%')
            ->lockForUpdate()
            ->orderByDesc('wave_number')
            ->value('wave_number');

        $seq = 1;
        if ($last && preg_match('/^WAVE-\d{4}-(\d+)$/', (string) $last, $m)) {
            $seq = ((int) $m[1]) + 1;
        }

        return sprintf('%s%05d', $prefix, $seq);
    }
}

