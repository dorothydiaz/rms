<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\Inventory\BranchStockBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockReservation;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StockReservationService
{
    public function __construct(
        protected BranchStockService $branchStockService
    ) {
    }

    /**
     * Create a HARD or SOFT reservation.
     * HARD locks nettable stock on BranchStockBalance.reserved_qty inside an atomic transaction.
     * SOFT records an advisory hold without locking physical fulfillment against higher-priority orders.
     */
    public function createReservation(array $payload, ?int $companyId, ?int $branchId, string $actor): StockReservation
    {
        return DB::transaction(function () use ($payload, $companyId, $branchId, $actor) {
            $item = !empty($payload['inventory_item_id'])
                ? InventoryItem::lockForUpdate()->findOrFail((int) $payload['inventory_item_id'])
                : InventoryItem::whereRaw('LOWER(sku) = ?', [strtolower(trim((string) ($payload['sku'] ?? '')))])->lockForUpdate()->firstOrFail();

            $qty = round((float) ($payload['reserved_qty'] ?? 0), 4);
            if ($qty <= 0) {
                throw new DomainException('Reservation quantity must be greater than zero.');
            }

            $type = strtoupper(trim((string) ($payload['reservation_type'] ?? 'HARD')));
            if (!in_array($type, ['HARD', 'SOFT'], true)) {
                throw new DomainException("Invalid reservation type [{$type}]. Use HARD or SOFT.");
            }

            $effBranchId = isset($payload['branch_id']) && $payload['branch_id'] !== ''
                ? (int) $payload['branch_id']
                : $branchId;

            if ($type === 'HARD') {
                $avail = $this->getNettableAvailableQty($item, $effBranchId, $companyId, lockAndSync: true);
                if ($qty > ($avail + 0.0001)) {
                    throw new DomainException(
                        "Cannot create HARD reservation for [{$item->sku}]: requested {$qty}, nettable available is {$avail}."
                    );
                }

                if ($effBranchId !== null) {
                    $bal = BranchStockBalance::where('branch_id', $effBranchId)
                        ->where('inventory_item_id', $item->id)
                        ->lockForUpdate()
                        ->first();
                    if ($bal) {
                        $bal->reserved_qty = round((float) $bal->reserved_qty + $qty, 4);
                        $bal->save();
                    }
                }
            }

            $resNo = $this->generateNextReservationNumber();

            return StockReservation::create([
                'reservation_uuid' => (string) Str::uuid(),
                'reservation_number' => $resNo,
                'company_id' => $companyId,
                'branch_id' => $effBranchId,
                'warehouse_id' => $payload['warehouse_id'] ?? null,
                'inventory_item_id' => $item->id,
                'sku' => $item->sku,
                'item_name' => $item->name,
                'reservation_type' => $type,
                'priority' => max(1, (int) ($payload['priority'] ?? 5)),
                'reference_type' => strtoupper(trim((string) ($payload['reference_type'] ?? 'MANUAL'))),
                'reference_id' => isset($payload['reference_id']) ? (string) $payload['reference_id'] : null,
                'reference_no' => $payload['reference_no'] ?? null,
                'reserved_qty' => $qty,
                'fulfilled_qty' => 0,
                'status' => 'ACTIVE',
                'expires_at' => !empty($payload['expires_at']) ? $payload['expires_at'] : null,
                'reserved_by' => $actor,
                'notes' => !empty($payload['notes']) ? trim((string) $payload['notes']) : null,
            ]);
        });
    }

    public function promoteSoftToHard(int $id, string $actor): StockReservation
    {
        return DB::transaction(function () use ($id) {
            $res = StockReservation::lockForUpdate()->findOrFail($id);
            if (strtoupper((string) $res->status) !== 'ACTIVE') {
                throw new DomainException("Reservation [{$res->reservation_number}] is {$res->status} and cannot be promoted.");
            }
            if (strtoupper((string) $res->reservation_type) === 'HARD') {
                return $res;
            }

            $item = InventoryItem::lockForUpdate()->findOrFail($res->inventory_item_id);
            $avail = $this->getNettableAvailableQty($item, $res->branch_id, $res->company_id, lockAndSync: true);
            $qty = (float) $res->reserved_qty;

            if ($qty > ($avail + 0.0001)) {
                throw new DomainException(
                    "Cannot promote [{$res->reservation_number}] to HARD: need {$qty}, nettable available is {$avail}."
                );
            }

            if ($res->branch_id !== null) {
                $bal = BranchStockBalance::where('branch_id', $res->branch_id)
                    ->where('inventory_item_id', $item->id)
                    ->lockForUpdate()
                    ->first();
                if ($bal) {
                    $bal->reserved_qty = round((float) $bal->reserved_qty + $qty, 4);
                    $bal->save();
                }
            }

            $res->update(['reservation_type' => 'HARD']);
            return $res->fresh();
        });
    }

    public function releaseReservation(int $id, string $actor, ?string $reason = null): StockReservation
    {
        return DB::transaction(function () use ($id, $actor, $reason) {
            $res = StockReservation::lockForUpdate()->findOrFail($id);
            if (strtoupper((string) $res->status) !== 'ACTIVE') {
                throw new DomainException("Reservation [{$res->reservation_number}] is already {$res->status}.");
            }

            if (strtoupper((string) $res->reservation_type) === 'HARD' && $res->branch_id !== null) {
                $bal = BranchStockBalance::where('branch_id', $res->branch_id)
                    ->where('inventory_item_id', $res->inventory_item_id)
                    ->lockForUpdate()
                    ->first();
                if ($bal) {
                    $bal->reserved_qty = max(0.0, round((float) $bal->reserved_qty - (float) $res->reserved_qty, 4));
                    $bal->save();
                }
            }

            $res->update([
                'status' => 'RELEASED',
                'released_by' => $actor,
                'released_at' => now(),
                'notes' => $reason ? trim(($res->notes ? $res->notes . ' | ' : '') . "Released: {$reason}") : $res->notes,
            ]);

            return $res->fresh();
        });
    }

    /**
     * Fulfill & release reservations tied to an order/reference upon physical dispatch.
     */
    public function consumeReservationsForReference(string $referenceType, string $referenceId, ?int $branchId, string $actor): void
    {
        $active = StockReservation::query()
            ->where('reference_type', strtoupper(trim($referenceType)))
            ->where('reference_id', $referenceId)
            ->where('status', 'ACTIVE')
            ->lockForUpdate()
            ->get();

        foreach ($active as $res) {
            if (strtoupper((string) $res->reservation_type) === 'HARD' && ($res->branch_id ?? $branchId) !== null) {
                $bId = (int) ($res->branch_id ?? $branchId);
                $bal = BranchStockBalance::where('branch_id', $bId)
                    ->where('inventory_item_id', $res->inventory_item_id)
                    ->lockForUpdate()
                    ->first();
                if ($bal) {
                    $bal->reserved_qty = max(0.0, round((float) $bal->reserved_qty - (float) $res->reserved_qty, 4));
                    $bal->save();
                }
            }

            $res->update([
                'fulfilled_qty' => $res->reserved_qty,
                'status' => 'FULFILLED',
                'released_by' => $actor,
                'released_at' => now(),
            ]);
        }
    }

    /**
     * Enforce that other orders' ACTIVE HARD reservations cannot be stolen by an unreserved dispatch.
     */
    public function assertStockAvailableForDispatch(
        InventoryItem $item,
        float $qtyNeeded,
        ?int $branchId = null,
        ?string $ownRefType = null,
        ?string $ownRefId = null
    ): void {
        $query = StockReservation::query()
            ->where('inventory_item_id', $item->id)
            ->where('status', 'ACTIVE')
            ->where('reservation_type', 'HARD')
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            });

        if ($branchId !== null) {
            $query->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branchId));
        }

        if ($ownRefType !== null && $ownRefId !== null) {
            $typeUpper = strtoupper(trim($ownRefType));
            $query->whereNot(function ($q) use ($typeUpper, $ownRefId) {
                $q->where('reference_type', $typeUpper)->where('reference_id', (string) $ownRefId);
            });
        }

        $otherHardReserved = round((float) $query->sum('reserved_qty'), 4);
        if ($otherHardReserved <= 0.0001) {
            return;
        }

        $bal = $branchId !== null
            ? BranchStockBalance::where('branch_id', $branchId)->where('inventory_item_id', $item->id)->first()
            : null;

        $physicalNet = $bal
            ? max(0.0, round((float) $bal->on_hand_qty - (float) ($bal->quarantined_qty ?? 0), 4))
            : max(0.0, (float) $item->current_stock);

        $unreservedAvail = max(0.0, round($physicalNet - $otherHardReserved, 4));
        if ($qtyNeeded > ($unreservedAvail + 0.0001)) {
            throw new DomainException(
                "Hard Reservation Conflict for SKU [{$item->sku}]: {$otherHardReserved} unit(s) locked by active Hard Reservation(s); only {$unreservedAvail} unreserved available to dispatch {$qtyNeeded}."
            );
        }
    }

    private function getNettableAvailableQty(InventoryItem $item, ?int $branchId, ?int $companyId, bool $lockAndSync = false): float
    {
        if ($branchId === null) {
            $otherHard = (float) StockReservation::where('inventory_item_id', $item->id)
                ->where('status', 'ACTIVE')
                ->where('reservation_type', 'HARD')
                ->sum('reserved_qty');
            return max(0.0, round((float) $item->current_stock - $otherHard, 4));
        }

        $existing = BranchStockBalance::where('branch_id', $branchId)
            ->where('inventory_item_id', $item->id)
            ->first();

        if (!$existing && $lockAndSync) {
            $balances = $this->branchStockService->ensureAndLockBalances($branchId, [$item->id], $companyId);
            $existing = $balances->get($item->id);
            if ($existing && (float) $item->current_stock > 0 && (float) $existing->on_hand_qty <= 0) {
                $existing->on_hand_qty = (float) $item->current_stock;
                $existing->save();
            }
        }

        if (!$existing) {
            return max(0.0, (float) $item->current_stock);
        }

        return max(
            0.0,
            round((float) $existing->on_hand_qty - (float) ($existing->quarantined_qty ?? 0) - (float) $existing->reserved_qty, 4)
        );
    }

    private function generateNextReservationNumber(): string
    {
        $year = now()->format('Y');
        $prefix = "RSV-{$year}-";

        $last = StockReservation::query()
            ->where('reservation_number', 'like', $prefix . '%')
            ->lockForUpdate()
            ->orderByDesc('reservation_number')
            ->value('reservation_number');

        $seq = 1;
        if ($last && preg_match('/^RSV-\d{4}-(\d+)$/', (string) $last, $m)) {
            $seq = ((int) $m[1]) + 1;
        }

        return sprintf('%s%05d', $prefix, $seq);
    }
}

