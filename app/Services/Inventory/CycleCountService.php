<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\Inventory\BranchStockBalance;
use App\Models\Inventory\CycleCountLine;
use App\Models\Inventory\CycleCountSession;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\Warehouse;
use App\Models\Inventory\WarehouseLocation;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CycleCountService
{
    public function __construct(
        protected StockAdjustmentService $adjustmentService,
        protected BranchStockService $branchStockService
    ) {
    }

    /**
     * Rank active stocked items into A (top 80% inventory value), B (80-95%), C (>95%).
     */
    public function recomputeAbcClassification(): array
    {
        $items = InventoryItem::query()
            ->where(fn ($q) => $q->whereNull('lifecycle_status')->orWhere('lifecycle_status', '!=', 'OBSOLETE'))
            ->where(fn ($q) => $q->whereNull('inventory_class')->orWhere('inventory_class', '!=', 'SERVICE'))
            ->get();

        $scored = $items->map(function (InventoryItem $i) {
            $stockVal = max(0.0, (float) $i->current_stock) * max(0.0, (float) $i->cost_price);
            return [
                'item' => $i,
                'value' => $stockVal > 0 ? $stockVal : max(0.01, (float) $i->cost_price),
            ];
        })->sortByDesc('value')->values();

        $grandTotal = max(0.01, (float) $scored->sum('value'));
        $running = 0.0;
        $counts = ['A' => 0, 'B' => 0, 'C' => 0];
        $now = now();

        foreach ($scored as $idx => $entry) {
            $pctBefore = $running / $grandTotal;
            $running += $entry['value'];

            $class = ($idx === 0 || $pctBefore < 0.80)
                ? 'A'
                : ($pctBefore < 0.95 ? 'B' : 'C');

            $entry['item']->update([
                'abc_class' => $class,
                'abc_last_computed_at' => $now,
            ]);
            $counts[$class]++;
        }

        return $counts;
    }

    public function getAbcSummary(): array
    {
        $rows = InventoryItem::query()
            ->where(fn ($q) => $q->whereNull('lifecycle_status')->orWhere('lifecycle_status', '!=', 'OBSOLETE'))
            ->where(fn ($q) => $q->whereNull('inventory_class')->orWhere('inventory_class', '!=', 'SERVICE'))
            ->get(['abc_class']);

        return [
            'A' => $rows->where('abc_class', 'A')->count(),
            'B' => $rows->where('abc_class', 'B')->count(),
            'C' => $rows->where('abc_class', 'C')->count(),
            'unclassified' => $rows->whereNull('abc_class')->count(),
        ];
    }

    public function createSession(array $payload, ?int $companyId, ?int $branchId, string $actor): CycleCountSession
    {
        return DB::transaction(function () use ($payload, $companyId, $branchId, $actor) {
            $warehouse = null;
            if (!empty($payload['warehouse_id'])) {
                $warehouse = Warehouse::where('warehouse_id', (string) $payload['warehouse_id'])->first();
                if (!$warehouse) {
                    throw new DomainException("Selected warehouse [{$payload['warehouse_id']}] does not exist.");
                }
            }

            $effCompanyId = $warehouse && $warehouse->company_id !== null ? (int) $warehouse->company_id : $companyId;
            $effBranchId = $warehouse && $warehouse->branch_id !== null ? (int) $warehouse->branch_id : $branchId;

            $abcFilter = strtoupper(trim((string) ($payload['abc_filter'] ?? 'ALL')));
            $countType = strtoupper(trim((string) ($payload['count_type'] ?? 'CYCLE_ABC')));
            $itemIds = !empty($payload['item_ids']) && is_array($payload['item_ids'])
                ? array_values(array_unique(array_map('intval', $payload['item_ids'])))
                : [];

            $query = InventoryItem::query()
                ->where(fn ($q) => $q->whereNull('lifecycle_status')->orWhere('lifecycle_status', '!=', 'OBSOLETE'))
                ->where(fn ($q) => $q->whereNull('inventory_class')->orWhere('inventory_class', '!=', 'SERVICE'));

            if (!empty($itemIds)) {
                $query->whereIn('id', $itemIds);
            } elseif (in_array($abcFilter, ['A', 'B', 'C'], true)) {
                $query->where('abc_class', $abcFilter);
            }

            $items = $query->orderBy('name')->get();
            if ($items->isEmpty()) {
                throw new DomainException('No stocked items matched the selected ABC filter or item scope. Recompute ABC classes or choose ALL items.');
            }

            $defaultLoc = null;
            if (!empty($payload['location_id'])) {
                $defaultLoc = WarehouseLocation::where('location_id', (string) $payload['location_id'])->first();
            } elseif ($warehouse) {
                $defaultLoc = WarehouseLocation::where('warehouse_id', $warehouse->warehouse_id)
                    ->where('location_is_active', true)
                    ->orderByDesc('is_default')
                    ->first();
            }

            $branchBalances = $effBranchId !== null
                ? BranchStockBalance::where('branch_id', $effBranchId)
                    ->whereIn('inventory_item_id', $items->pluck('id')->all())
                    ->get()
                    ->keyBy('inventory_item_id')
                : collect();

            $countDate = !empty($payload['count_date']) ? (string) $payload['count_date'] : now()->toDateString();
            $countNo = $this->generateNextCountNumber($countDate);

            $session = CycleCountSession::create([
                'session_uuid' => (string) Str::uuid(),
                'count_number' => $countNo,
                'company_id' => $effCompanyId,
                'branch_id' => $effBranchId,
                'warehouse_id' => $warehouse?->warehouse_id,
                'warehouse_name' => $warehouse?->warehouse_name ?? 'Default Warehouse',
                'count_date' => $countDate,
                'count_type' => $countType,
                'abc_filter' => $abcFilter,
                'is_blind_count' => array_key_exists('is_blind_count', $payload) ? (bool) $payload['is_blind_count'] : true,
                'freeze_inventory' => array_key_exists('freeze_inventory', $payload) ? (bool) $payload['freeze_inventory'] : true,
                'status' => 'DRAFT',
                'total_items' => $items->count(),
                'counted_items' => 0,
                'variance_items' => 0,
                'total_variance_value' => 0,
                'notes' => !empty($payload['notes']) ? trim((string) $payload['notes']) : null,
                'created_by' => $actor,
            ]);

            foreach ($items as $item) {
                $bal = $branchBalances->get($item->id);
                $sysQty = $bal ? (float) $bal->on_hand_qty : (float) $item->current_stock;
                $unitCost = $bal && (float) $bal->avg_unit_cost > 0 ? (float) $bal->avg_unit_cost : (float) $item->cost_price;

                CycleCountLine::create([
                    'cycle_count_session_id' => $session->id,
                    'inventory_item_id' => $item->id,
                    'sku' => $item->sku,
                    'item_name' => $item->name,
                    'abc_class' => $item->abc_class,
                    'location_id' => $defaultLoc?->location_id,
                    'location_code' => $defaultLoc?->location_code ?? ($item->storage_location ?: 'Main Storage'),
                    'uom' => $item->uom ?? 'PCS',
                    'system_qty' => round($sysQty, 4),
                    'counted_qty' => null,
                    'variance_qty' => 0,
                    'unit_cost' => round($unitCost, 4),
                    'variance_value' => 0,
                ]);
            }

            return $session->fresh(['lines']);
        });
    }

    public function startAndFreezeSession(int $sessionId, string $actor): CycleCountSession
    {
        return DB::transaction(function () use ($sessionId, $actor) {
            $session = CycleCountSession::with('lines')->lockForUpdate()->findOrFail($sessionId);
            if (strtoupper((string) $session->status) !== 'DRAFT') {
                throw new DomainException("Cycle count [{$session->count_number}] is {$session->status} and cannot be started.");
            }

            $frozenIds = [];
            if ($session->freeze_inventory) {
                $locIds = $session->lines->pluck('location_id')->filter()->unique()->values()->all();
                $locQuery = WarehouseLocation::query()->where('location_is_active', true);

                if (!empty($locIds)) {
                    $locQuery->whereIn('location_id', $locIds);
                } elseif (!empty($session->warehouse_id)) {
                    $locQuery->where('warehouse_id', $session->warehouse_id);
                } else {
                    $locQuery->whereRaw('1 = 0');
                }

                $locations = $locQuery->lockForUpdate()->get();
                foreach ($locations as $loc) {
                    if ($loc->is_count_frozen && (int) $loc->frozen_by_cycle_count_id !== $session->id) {
                        throw new DomainException("Bin [{$loc->location_code}] is already frozen by Cycle Count #{$loc->frozen_by_cycle_count_id}.");
                    }
                    $loc->update([
                        'is_count_frozen' => true,
                        'frozen_by_cycle_count_id' => $session->id,
                        'frozen_at' => now(),
                    ]);
                    $frozenIds[] = $loc->location_id;
                }
            }

            $session->update([
                'status' => 'IN_PROGRESS',
                'frozen_location_ids' => $frozenIds,
                'started_by' => $actor,
                'started_at' => now(),
            ]);

            return $session->fresh(['lines']);
        });
    }

    public function recordBlindCounts(int $sessionId, array $counts, string $actor): CycleCountSession
    {
        return DB::transaction(function () use ($sessionId, $counts, $actor) {
            $session = CycleCountSession::with('lines')->lockForUpdate()->findOrFail($sessionId);
            if (!in_array(strtoupper((string) $session->status), ['IN_PROGRESS', 'DRAFT'], true)) {
                throw new DomainException("Counts can only be recorded while session [{$session->count_number}] is IN_PROGRESS or DRAFT.");
            }

            $linesById = $session->lines->keyBy('id');
            $now = now();

            foreach ($counts as $entry) {
                $lineId = (int) ($entry['line_id'] ?? $entry['id'] ?? 0);
                /** @var CycleCountLine|null $line */
                $line = $linesById->get($lineId);
                if (!$line) {
                    continue;
                }

                if ($entry['counted_qty'] === null || $entry['counted_qty'] === '') {
                    continue;
                }

                $counted = round(max(0.0, (float) $entry['counted_qty']), 4);
                $sys = (float) $line->system_qty;
                $varQty = round($counted - $sys, 4);
                $varVal = round($varQty * (float) $line->unit_cost, 2);

                $line->update([
                    'counted_qty' => $counted,
                    'variance_qty' => $varQty,
                    'variance_value' => $varVal,
                    'counted_by' => $actor,
                    'counted_at' => $now,
                    'notes' => isset($entry['notes']) ? trim((string) $entry['notes']) : $line->notes,
                ]);
            }

            $freshLines = $session->lines()->get();
            $countedItems = $freshLines->whereNotNull('counted_qty')->count();
            $varianceItems = $freshLines->filter(fn (CycleCountLine $l) => $l->counted_qty !== null && abs((float) $l->variance_qty) > 0.0001)->count();
            $totalVarianceVal = round((float) $freshLines->sum('variance_value'), 2);

            $session->update([
                'counted_items' => $countedItems,
                'variance_items' => $varianceItems,
                'total_variance_value' => $totalVarianceVal,
            ]);

            return $session->fresh(['lines']);
        });
    }

    public function submitSession(int $sessionId, string $actor): CycleCountSession
    {
        return DB::transaction(function () use ($sessionId, $actor) {
            $session = CycleCountSession::with('lines')->lockForUpdate()->findOrFail($sessionId);
            if (!in_array(strtoupper((string) $session->status), ['IN_PROGRESS', 'DRAFT'], true)) {
                throw new DomainException("Cycle count [{$session->count_number}] cannot be submitted from {$session->status}.");
            }

            $countedCount = $session->lines->whereNotNull('counted_qty')->count();
            if ($countedCount === 0) {
                throw new DomainException('Enter at least one physical count before submitting for variance review.');
            }

            $session->update([
                'status' => 'SUBMITTED',
                'submitted_by' => $actor,
                'submitted_at' => now(),
            ]);

            return $session->fresh(['lines']);
        });
    }

    public function approveAndAutoPostVariance(int $sessionId, string $actor): array
    {
        return DB::transaction(function () use ($sessionId, $actor) {
            $session = CycleCountSession::with('lines')->lockForUpdate()->findOrFail($sessionId);
            if (strtoupper((string) $session->status) !== 'SUBMITTED') {
                throw new DomainException("Cycle count [{$session->count_number}] must be SUBMITTED before approval.");
            }

            // Always unfreeze bins owned by this cycle count session
            $this->unfreezeSessionLocations($session->id);

            $varianceLines = $session->lines
                ->filter(fn (CycleCountLine $l) => $l->counted_qty !== null && abs((float) $l->variance_qty) > 0.0001)
                ->values();

            $adjustment = null;
            $glJournal = null;

            if ($varianceLines->isNotEmpty()) {
                $this->adjustmentService->ensureDefaultReasonCodes($session->company_id);

                $adjPayloadLines = $varianceLines->map(fn (CycleCountLine $l) => [
                    'inventory_item_id' => $l->inventory_item_id,
                    'sku' => $l->sku,
                    'location_id' => $l->location_id,
                    'location_code' => $l->location_code,
                    'uom' => $l->uom,
                    'system_qty_snapshot' => (float) $l->system_qty,
                    'qty_delta' => (float) $l->variance_qty,
                    'unit_cost' => (float) $l->unit_cost,
                    'line_reason_note' => "Cycle Count {$session->count_number}: System {$l->system_qty} vs Counted {$l->counted_qty}",
                ])->all();

                $draft = $this->adjustmentService->saveDraft([
                    'warehouse_id' => $session->warehouse_id,
                    'adjustment_date' => $session->count_date?->toDateString() ?: now()->toDateString(),
                    'reason_code' => 'COUNT_VARIANCE',
                    'source_cycle_count_id' => $session->id,
                    'notes' => "Auto-generated physical count variance from {$session->count_number}",
                    'lines' => $adjPayloadLines,
                ], $session->company_id, $session->branch_id, $actor);

                $posted = $this->adjustmentService->postAdjustment(
                    id: $draft->id,
                    actor: $actor,
                    bypassFreezeCheck: true,
                    bypassApprovalGate: true
                );

                $adjustment = $posted['adjustment'];
                $glJournal = $posted['gl_journal'];
            }

            $session->update([
                'status' => 'APPROVED_POSTED',
                'generated_adjustment_id' => $adjustment?->id,
                'generated_adjustment_no' => $adjustment?->adjustment_number,
                'approved_by' => $actor,
                'approved_at' => now(),
            ]);

            return [
                'session' => $this->formatSession($session->fresh(['lines'])),
                'adjustment' => $adjustment ? $this->adjustmentService->formatAdjustment($adjustment) : null,
                'gl_journal' => $glJournal,
            ];
        });
    }

    public function cancelSession(int $sessionId, string $actor): CycleCountSession
    {
        return DB::transaction(function () use ($sessionId, $actor) {
            $session = CycleCountSession::lockForUpdate()->findOrFail($sessionId);
            if (strtoupper((string) $session->status) === 'APPROVED_POSTED') {
                throw new DomainException("Approved cycle count [{$session->count_number}] cannot be cancelled; reverse its generated stock adjustment instead.");
            }

            $this->unfreezeSessionLocations($session->id);
            $session->update([
                'status' => 'CANCELLED',
                'notes' => trim(($session->notes ? $session->notes . ' | ' : '') . "Cancelled by {$actor}"),
            ]);

            return $session->fresh(['lines']);
        });
    }

    /**
     * Format Cycle Count Session with strict Blind Count masking while IN_PROGRESS / DRAFT.
     */
    public function formatSession(CycleCountSession $session): array
    {
        $st = strtoupper((string) $session->status);
        $blindMask = (bool) $session->is_blind_count && in_array($st, ['DRAFT', 'IN_PROGRESS'], true);

        return [
            'id' => $session->id,
            'session_uuid' => $session->session_uuid,
            'count_number' => $session->count_number,
            'company_id' => $session->company_id,
            'branch_id' => $session->branch_id,
            'warehouse_id' => $session->warehouse_id,
            'warehouse_name' => $session->warehouse_name,
            'count_date' => $session->count_date ? $session->count_date->toDateString() : null,
            'count_type' => $session->count_type,
            'abc_filter' => $session->abc_filter,
            'is_blind_count' => (bool) $session->is_blind_count,
            'blind_masked' => $blindMask,
            'freeze_inventory' => (bool) $session->freeze_inventory,
            'status' => $session->status,
            'generated_adjustment_id' => $session->generated_adjustment_id,
            'generated_adjustment_no' => $session->generated_adjustment_no,
            'total_items' => (int) $session->total_items,
            'counted_items' => (int) $session->counted_items,
            'variance_items' => $blindMask ? null : (int) $session->variance_items,
            'total_variance_value' => $blindMask ? null : (float) $session->total_variance_value,
            'notes' => $session->notes,
            'created_by' => $session->created_by,
            'started_by' => $session->started_by,
            'submitted_by' => $session->submitted_by,
            'approved_by' => $session->approved_by,
            'lines' => $session->relationLoaded('lines')
                ? $session->lines->map(fn (CycleCountLine $l) => [
                    'id' => $l->id,
                    'inventory_item_id' => $l->inventory_item_id,
                    'sku' => $l->sku,
                    'item_name' => $l->item_name,
                    'abc_class' => $l->abc_class,
                    'location_id' => $l->location_id,
                    'location_code' => $l->location_code,
                    'uom' => $l->uom,
                    'system_qty' => $blindMask ? null : (float) $l->system_qty,
                    'counted_qty' => $l->counted_qty !== null ? (float) $l->counted_qty : null,
                    'variance_qty' => $blindMask ? null : (float) $l->variance_qty,
                    'unit_cost' => $blindMask ? null : (float) $l->unit_cost,
                    'variance_value' => $blindMask ? null : (float) $l->variance_value,
                    'blind_masked' => $blindMask,
                    'notes' => $l->notes,
                ])->values()->all()
                : [],
        ];
    }

    private function unfreezeSessionLocations(int $sessionId): void
    {
        WarehouseLocation::where('frozen_by_cycle_count_id', $sessionId)
            ->update([
                'is_count_frozen' => false,
                'frozen_by_cycle_count_id' => null,
                'frozen_at' => null,
            ]);
    }

    private function generateNextCountNumber(string $date): string
    {
        $year = substr($date, 0, 4) ?: now()->format('Y');
        $prefix = "CC-{$year}-";

        $lastNo = CycleCountSession::query()
            ->where('count_number', 'like', $prefix . '%')
            ->lockForUpdate()
            ->orderByDesc('count_number')
            ->value('count_number');

        $seq = 1;
        if ($lastNo && preg_match('/^CC-\d{4}-(\d+)$/', (string) $lastNo, $m)) {
            $seq = ((int) $m[1]) + 1;
        }

        return sprintf('%s%05d', $prefix, $seq);
    }
}

