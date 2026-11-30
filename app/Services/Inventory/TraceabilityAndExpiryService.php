<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\Inventory\GoodsReceiptItem;
use App\Models\Inventory\InternalTransferItem;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryReturnLine;
use App\Models\Inventory\InventorySerialEvent;
use App\Models\Inventory\InventorySerialNumber;
use App\Models\Inventory\ProductionOrder;
use App\Models\Inventory\ProductionOrderItem;
use App\Models\Inventory\ProductionOrderOutput;
use App\Models\Inventory\StockLedger;
use App\Models\Inventory\StockOutOrderItem;
use Carbon\Carbon;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class TraceabilityAndExpiryService
{
    /**
     * Enforce Expiry Date & Recall Hold locks on outbound allocation, transfer, or sale.
     */
    public function assertLotNotExpired(
        string $sku,
        ?string $batchLotNo,
        ?string $asOfDate = null,
        ?string $serialNumber = null
    ): void {
        $today = $asOfDate ? Carbon::parse($asOfDate)->toDateString() : now()->toDateString();
        $lot = $batchLotNo !== null ? trim($batchLotNo) : '';
        $serial = $serialNumber !== null ? trim($serialNumber) : '';

        if ($lot !== '') {
            $recalledSerial = InventorySerialNumber::query()
                ->where(function ($q) use ($lot) {
                    $q->where('batch_lot_no', $lot)->orWhere('serial_number', $lot);
                })
                ->where(function ($q) {
                    $q->where('recall_flag', true)->orWhere('status', 'RECALLED');
                })
                ->first();

            if ($recalledSerial) {
                $reason = $recalledSerial->recall_reason ?: 'Quality Recall Hold';
                throw new DomainException(
                    "Lot/Serial [{$lot}] for SKU [{$sku}] is under active RECALL HOLD ({$reason}) and cannot be allocated or dispatched."
                );
            }

            if (Schema::hasTable('lots')) {
                $lotRow = DB::table('lots')
                    ->where('lot_number', $lot)
                    ->orderByDesc('lot_created_at')
                    ->first();

                if ($lotRow) {
                    if (strtoupper((string) ($lotRow->lot_status ?? '')) === 'RECALLED') {
                        throw new DomainException(
                            "Lot [{$lot}] for SKU [{$sku}] is under RECALL HOLD and cannot be allocated or dispatched."
                        );
                    }
                    if (!empty($lotRow->expiration_date)) {
                        $exp = Carbon::parse((string) $lotRow->expiration_date)->toDateString();
                        if ($exp < $today) {
                            throw new DomainException(
                                "Lot/Batch [{$lot}] for SKU [{$sku}] expired on {$exp} and is blocked from allocation or dispatch."
                            );
                        }
                    }
                }
            }

            $expiredSerial = InventorySerialNumber::query()
                ->where('batch_lot_no', $lot)
                ->where('sku', $sku)
                ->whereNotNull('expiry_date')
                ->whereDate('expiry_date', '<', $today)
                ->first();

            if ($expiredSerial && $expiredSerial->expiry_date) {
                $exp = $expiredSerial->expiry_date->toDateString();
                throw new DomainException(
                    "Lot/Batch [{$lot}] for SKU [{$sku}] expired on {$exp} and is blocked from allocation or dispatch."
                );
            }

            $latestLedgerWithExpiry = StockLedger::query()
                ->where('sku', $sku)
                ->where('batch_lot_no', $lot)
                ->whereNotNull('expiry_date')
                ->orderByDesc('id')
                ->first();

            if ($latestLedgerWithExpiry && $latestLedgerWithExpiry->expiry_date) {
                $exp = Carbon::parse((string) $latestLedgerWithExpiry->expiry_date)->toDateString();
                if ($exp < $today) {
                    throw new DomainException(
                        "Lot/Batch [{$lot}] for SKU [{$sku}] expired on {$exp} and is blocked from allocation or dispatch."
                    );
                }
            }

            $grnLine = GoodsReceiptItem::query()
                ->where('sku', $sku)
                ->where('lot_number', $lot)
                ->whereNotNull('expiry_date')
                ->orderByDesc('id')
                ->first();

            if ($grnLine && $grnLine->expiry_date) {
                $exp = Carbon::parse((string) $grnLine->expiry_date)->toDateString();
                if ($exp < $today) {
                    throw new DomainException(
                        "Lot/Batch [{$lot}] for SKU [{$sku}] expired on {$exp} and is blocked from allocation or dispatch."
                    );
                }
            }
        }

        if ($serial !== '') {
            $serialRow = InventorySerialNumber::where('serial_number', $serial)->first();
            if ($serialRow) {
                if ($serialRow->recall_flag || strtoupper((string) $serialRow->status) === 'RECALLED') {
                    throw new DomainException(
                        "Serial [{$serial}] for SKU [{$sku}] is under RECALL HOLD ({$serialRow->recall_reason}) and is blocked from dispatch."
                    );
                }
                if ($serialRow->expiry_date && $serialRow->expiry_date->toDateString() < $today) {
                    $exp = $serialRow->expiry_date->toDateString();
                    throw new DomainException(
                        "Serial [{$serial}] for SKU [{$sku}] expired on {$exp} and is blocked from allocation or dispatch."
                    );
                }
            }
        }
    }

    /**
     * Register one or more unique serial numbers with optional lot, supplier/PO/GRN lineage, and expiry date.
     *
     * @return array<int, InventorySerialNumber>
     */
    public function registerSerialNumbers(array $payload, ?int $companyId, ?int $branchId, string $actor): array
    {
        return DB::transaction(function () use ($payload, $companyId, $branchId, $actor) {
            $item = !empty($payload['inventory_item_id'])
                ? InventoryItem::findOrFail((int) $payload['inventory_item_id'])
                : InventoryItem::whereRaw('LOWER(sku) = ?', [strtolower(trim((string) ($payload['sku'] ?? '')))])->firstOrFail();

            $rawList = $payload['serial_numbers'] ?? [];
            if (is_string($rawList)) {
                $rawList = preg_split('/[\r\n,;]+/', $rawList) ?: [];
            }
            if (empty($rawList) && !empty($payload['serial_number'])) {
                $rawList = preg_split('/[\r\n,;]+/', (string) $payload['serial_number']) ?: [];
            }

            $serials = array_values(array_unique(array_filter(array_map(
                fn ($s) => trim((string) $s),
                is_array($rawList) ? $rawList : []
            ))));

            if (empty($serials)) {
                throw new DomainException('Provide at least one serial number to register.');
            }

            $existing = InventorySerialNumber::whereIn('serial_number', $serials)->pluck('serial_number')->all();
            if (!empty($existing)) {
                throw new DomainException('Duplicate serial numbers already exist: ' . implode(', ', $existing));
            }

            $created = [];
            $now = now();

            foreach ($serials as $serialNo) {
                $row = InventorySerialNumber::create([
                    'serial_uuid' => (string) Str::uuid(),
                    'serial_number' => $serialNo,
                    'company_id' => $companyId,
                    'branch_id' => $branchId,
                    'warehouse_id' => $payload['warehouse_id'] ?? null,
                    'inventory_item_id' => $item->id,
                    'sku' => $item->sku,
                    'item_name' => $item->name,
                    'batch_lot_no' => !empty($payload['batch_lot_no']) ? trim((string) $payload['batch_lot_no']) : null,
                    'expiry_date' => !empty($payload['expiry_date']) ? $payload['expiry_date'] : null,
                    'unit_cost' => round((float) ($payload['unit_cost'] ?? $item->cost_price ?? 0), 4),
                    'status' => strtoupper(trim((string) ($payload['status'] ?? 'IN_STOCK'))),
                    'storage_location' => $payload['storage_location'] ?? $item->storage_location,
                    'vendor_name' => $payload['vendor_name'] ?? null,
                    'source_po_number' => $payload['source_po_number'] ?? null,
                    'source_grn_number' => $payload['source_grn_number'] ?? null,
                    'production_batch_no' => $payload['production_batch_no'] ?? null,
                    'notes' => $payload['notes'] ?? null,
                ]);

                InventorySerialEvent::create([
                    'serial_number_id' => $row->id,
                    'serial_number' => $serialNo,
                    'event_type' => 'REGISTERED',
                    'reference_type' => !empty($payload['source_grn_number']) ? 'GOODS_RECEIPT' : 'MANUAL',
                    'reference_no' => $payload['source_grn_number'] ?? ($payload['production_batch_no'] ?? null),
                    'branch_id' => $branchId,
                    'counterparty' => $payload['vendor_name'] ?? null,
                    'location' => $row->storage_location,
                    'performed_by' => $actor,
                    'notes' => !empty($payload['notes']) ? trim((string) $payload['notes']) : 'Serial unit registered for end-to-end recall traceability.',
                    'created_at' => $now,
                ]);

                $created[] = $row->fresh('events');
            }

            return $created;
        });
    }

    /**
     * Upsert/update a serial unit and record a lifecycle event inside an active flow.
     */
    public function recordSerialEvent(string $serialNumber, string $eventType, array $meta, string $actor): ?InventorySerialNumber
    {
        $clean = trim($serialNumber);
        if ($clean === '') {
            return null;
        }

        $row = InventorySerialNumber::where('serial_number', $clean)->lockForUpdate()->first();
        if (!$row && !empty($meta['inventory_item_id'])) {
            $item = InventoryItem::find((int) $meta['inventory_item_id']);
            if ($item) {
                $row = InventorySerialNumber::create([
                    'serial_uuid' => (string) Str::uuid(),
                    'serial_number' => $clean,
                    'company_id' => $meta['company_id'] ?? null,
                    'branch_id' => $meta['branch_id'] ?? null,
                    'inventory_item_id' => $item->id,
                    'sku' => $item->sku,
                    'item_name' => $item->name,
                    'batch_lot_no' => $meta['batch_lot_no'] ?? null,
                    'expiry_date' => $meta['expiry_date'] ?? null,
                    'unit_cost' => (float) ($meta['unit_cost'] ?? $item->cost_price ?? 0),
                    'status' => $meta['status'] ?? 'IN_STOCK',
                    'storage_location' => $meta['location'] ?? $item->storage_location,
                ]);
            }
        }

        if (!$row) {
            return null;
        }

        $updates = [];
        if (!empty($meta['status'])) {
            $updates['status'] = strtoupper((string) $meta['status']);
        }
        if (array_key_exists('location', $meta) && $meta['location'] !== null) {
            $updates['storage_location'] = $meta['location'];
        }
        if (!empty($meta['customer_name'])) {
            $updates['customer_name'] = $meta['customer_name'];
        }
        if (!empty($meta['vendor_name'])) {
            $updates['vendor_name'] = $meta['vendor_name'];
        }
        if (!empty($updates)) {
            $row->update($updates);
        }

        InventorySerialEvent::create([
            'serial_number_id' => $row->id,
            'serial_number' => $row->serial_number,
            'event_type' => strtoupper($eventType),
            'reference_type' => $meta['reference_type'] ?? null,
            'reference_no' => $meta['reference_no'] ?? null,
            'branch_id' => $meta['branch_id'] ?? $row->branch_id,
            'counterparty' => $meta['counterparty'] ?? ($meta['customer_name'] ?? $meta['vendor_name'] ?? null),
            'location' => $meta['location'] ?? $row->storage_location,
            'performed_by' => $actor,
            'notes' => $meta['notes'] ?? null,
            'created_at' => now(),
        ]);

        return $row->fresh('events');
    }

    /**
     * Place an immediate Recall Hold on all serials and lots matching an identifier (serial OR batch/lot number).
     */
    public function flagRecall(string $identifier, string $reason, string $actor): array
    {
        $q = trim($identifier);
        if ($q === '') {
            throw new DomainException('Specify a Lot/Batch Number or Serial Number to trigger Recall Hold.');
        }
        $cleanReason = trim($reason) !== '' ? trim($reason) : 'Quality Safety Recall';

        return DB::transaction(function () use ($q, $cleanReason, $actor) {
            $now = now();
            $serials = InventorySerialNumber::query()
                ->where(function ($sub) use ($q) {
                    $sub->where('serial_number', $q)->orWhere('batch_lot_no', $q);
                })
                ->lockForUpdate()
                ->get();

            foreach ($serials as $s) {
                $s->update([
                    'recall_flag' => true,
                    'status' => 'RECALLED',
                    'recall_reason' => $cleanReason,
                    'recalled_at' => $now,
                ]);

                InventorySerialEvent::create([
                    'serial_number_id' => $s->id,
                    'serial_number' => $s->serial_number,
                    'event_type' => 'RECALL_HOLD',
                    'reference_type' => 'RECALL',
                    'reference_no' => $q,
                    'branch_id' => $s->branch_id,
                    'counterparty' => $s->customer_name ?: $s->vendor_name,
                    'location' => $s->storage_location,
                    'performed_by' => $actor,
                    'notes' => "Recall flagged: {$cleanReason}",
                    'created_at' => $now,
                ]);
            }

            $recalledLotsCount = 0;
            if (Schema::hasTable('lots')) {
                $recalledLotsCount = (int) DB::table('lots')
                    ->where('lot_number', $q)
                    ->update([
                        'lot_status' => 'RECALLED',
                        'lot_updated_at' => $now,
                    ]);
            }

            return [
                'identifier' => $q,
                'reason' => $cleanReason,
                'recalled_serials_count' => $serials->count(),
                'recalled_lots_count' => $recalledLotsCount,
                'trace' => $this->traceEndToEnd($q),
            ];
        });
    }

    /**
     * End-to-End Bidirectional Recall Graph:
     * Inbound Supplier PO/GRN -> Production Batch -> Branch Transfers -> Customer Deliveries -> Returns & Ledger.
     */
    public function traceEndToEnd(string $query): array
    {
        $q = trim($query);
        if ($q === '') {
            throw new DomainException('Enter a Lot/Batch Number or Serial Number to trace.');
        }

        $serials = InventorySerialNumber::with(['events' => fn ($ev) => $ev->orderBy('id')])
            ->where(function ($sub) use ($q) {
                $sub->where('serial_number', $q)->orWhere('batch_lot_no', $q);
            })
            ->get();

        $lotNumbers = collect([$q])
            ->merge($serials->pluck('batch_lot_no')->filter())
            ->map(fn ($v) => trim((string) $v))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $receiptLines = GoodsReceiptItem::with('receipt')
            ->whereIn('lot_number', $lotNumbers)
            ->orderBy('id')
            ->get();

        $prodBatchQuery = ProductionOrder::query()
            ->whereIn('batch_lot_number', $lotNumbers);
        $prodOutputIds = ProductionOrderOutput::whereIn('produced_lot_number', $lotNumbers)
            ->orWhere('produced_serial_number', $q)
            ->pluck('production_order_id')
            ->all();
        $prodIngIds = ProductionOrderItem::whereIn('source_lot_number', $lotNumbers)
            ->pluck('production_order_id')
            ->all();
        $allProdIds = array_values(array_unique(array_merge(
            $prodBatchQuery->pluck('id')->all(),
            $prodOutputIds,
            $prodIngIds
        )));
        $productionBatches = empty($allProdIds)
            ? collect()
            : ProductionOrder::whereIn('id', $allProdIds)->orderBy('id')->get();

        $transferLines = InternalTransferItem::with('transfer')
            ->whereIn('batch_lot_no', $lotNumbers)
            ->orderBy('id')
            ->get();

        $deliveryLines = StockOutOrderItem::with('order')
            ->whereIn('batch_lot_no', $lotNumbers)
            ->orderBy('id')
            ->get();

        $returnLines = InventoryReturnLine::with('inventoryReturn')
            ->where(function ($sub) use ($lotNumbers, $q) {
                $sub->whereIn('batch_lot_no', $lotNumbers)->orWhere('serial_number', $q);
            })
            ->orderBy('id')
            ->get();

        $ledgerHistory = StockLedger::query()
            ->whereIn('batch_lot_no', $lotNumbers)
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(100)
            ->get();

        $affectedCustomers = collect()
            ->merge($deliveryLines->map(fn ($l) => $l->order?->customer_name ?: $l->order?->destination_location))
            ->merge($serials->pluck('customer_name'))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $affectedSuppliers = collect()
            ->merge($receiptLines->map(fn ($l) => $l->receipt?->vendor_name ?: $l->receipt?->vendor_trade_name))
            ->merge($serials->pluck('vendor_name'))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $affectedBranches = collect()
            ->merge($transferLines->flatMap(fn ($l) => [$l->transfer?->source_location, $l->transfer?->destination_location]))
            ->merge($ledgerHistory->pluck('storage_location'))
            ->filter()
            ->unique()
            ->values()
            ->all();

        return [
            'query' => $q,
            'lot_numbers' => $lotNumbers,
            'impact_summary' => [
                'serials_count' => $serials->count(),
                'recalled_serials_count' => $serials->where('recall_flag', true)->count(),
                'receipts_count' => $receiptLines->count(),
                'production_count' => $productionBatches->count(),
                'transfers_count' => $transferLines->count(),
                'deliveries_count' => $deliveryLines->count(),
                'returns_count' => $returnLines->count(),
                'affected_customers' => $affectedCustomers,
                'affected_suppliers' => $affectedSuppliers,
                'affected_branches' => $affectedBranches,
            ],
            'serials' => $serials,
            'inbound_receipts' => $receiptLines,
            'production_batches' => $productionBatches,
            'internal_transfers' => $transferLines,
            'customer_deliveries' => $deliveryLines,
            'returns' => $returnLines,
            'ledger_history' => $ledgerHistory,
        ];
    }
}
