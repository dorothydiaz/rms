<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\Accounting\ChartOfAccount;
use App\Models\Accounting\GlJournalHeader;
use App\Models\Branch as CanonicalBranch;
use App\Models\Inventory\BranchStockBalance;
use App\Models\Inventory\GoodsReceipt;
use App\Models\Inventory\GoodsReceiptItem;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockLedger;
use App\Models\Inventory\Warehouse;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderItem;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class GrnHardeningService
{
    public function __construct(
        protected InventoryPolicyService $policyService,
        protected InventoryCostingService $costingService,
        protected InventoryDocumentEngine $documentEngine,
        protected BranchStockService $branchStockService,
        protected ItemLifecycleService $lifecycleService,
        protected PutawayRuleService $putawayService,
        protected StockAdjustmentService $adjustmentService
    ) {
    }

    /**
     * Save or update a DRAFT GRN. Holds temporary DRAFT-GRN-* number with zero Stock Ledger / PO / GL impact.
     */
    public function saveDraftGrn(array $payload, ?int $companyId, ?int $branchId, string $actor): GoodsReceipt
    {
        return DB::transaction(function () use ($payload, $companyId, $branchId, $actor) {
            $grn = null;
            if (!empty($payload['id'])) {
                $grn = GoodsReceipt::lockForUpdate()->findOrFail((int) $payload['id']);
                if (strtoupper((string) $grn->status) !== 'DRAFT') {
                    throw new DomainException("GRN [{$grn->grn_number}] is {$grn->status} and can no longer be edited.");
                }
            }

            $po = null;
            if (!empty($payload['purchase_order_id'])) {
                $po = PurchaseOrder::with('items')->find((int) $payload['purchase_order_id']);
            } elseif (!empty($payload['po_number'])) {
                $po = PurchaseOrder::with('items')->where('po_number', trim((string) $payload['po_number']))->first();
            }

            $warehouse = !empty($payload['warehouse_id'])
                ? Warehouse::where('warehouse_id', (string) $payload['warehouse_id'])->first()
                : null;

            $effCompanyId = $warehouse && $warehouse->company_id !== null ? (int) $warehouse->company_id : $companyId;
            $effBranchId = ($warehouse && $warehouse->branch_id !== null)
                ? (int) $warehouse->branch_id
                : ($branchId ?? \App\Models\Branch::active()->orderBy('branch_id')->value('branch_id'));
            if ($effBranchId !== null) {
                $effBranchId = (int) $effBranchId;
            }

            $rawLines = $payload['lines'] ?? [];
            if (empty($rawLines) || !is_array($rawLines)) {
                throw new DomainException('Draft GRN requires at least one receiving line.');
            }

            $preparedLines = [];
            $subtotal = 0.0;

            foreach ($rawLines as $idx => $line) {
                $lineNo = $idx + 1;
                $item = !empty($line['inventory_item_id'])
                    ? InventoryItem::find((int) $line['inventory_item_id'])
                    : (!empty($line['sku']) ? InventoryItem::whereRaw('LOWER(sku) = ?', [strtolower(trim((string) $line['sku']))])->first() : null);

                if (!$item) {
                    throw new DomainException("Line #{$lineNo}: Item could not be matched in Item Master.");
                }

                $accepted = round(max(0.0, (float) ($line['accepted_qty'] ?? $line['received_qty'] ?? 0)), 4);
                $rejected = round(max(0.0, (float) ($line['rejected_qty'] ?? 0)), 4);
                if ($accepted <= 0 && $rejected <= 0) {
                    throw new DomainException("Line #{$lineNo}: Accepted or Rejected quantity must be > 0 for [{$item->sku}].");
                }

                $unitCost = round(max(0.0, (float) ($line['unit_cost'] ?? $item->cost_price ?? 0)), 2);
                $mult = max(0.0001, (float) ($line['uom_multiplier'] ?? 1));
                $baseQty = round($accepted * $mult, 4);
                $lineTotal = round($accepted * $unitCost, 2);
                $subtotal = round($subtotal + $lineTotal, 2);

                $weightKg = isset($line['weight_kg']) && $line['weight_kg'] !== '' ? (float) $line['weight_kg'] : null;
                $volumeCbm = isset($line['volume_cbm']) && $line['volume_cbm'] !== '' ? (float) $line['volume_cbm'] : null;
                $putaway = $this->putawayService->resolvePutawayLocation($item, $warehouse?->warehouse_id, $weightKg, $volumeCbm, $effCompanyId);

                $poLineId = $line['purchase_order_item_id'] ?? null;
                if (!$poLineId && $po) {
                    $poLine = $po->items->firstWhere('sku', $item->sku);
                    $poLineId = $poLine?->id;
                }

                $preparedLines[] = [
                    'purchase_order_item_id' => $poLineId,
                    'sku' => $item->sku,
                    'item_name' => $item->name,
                    'uom' => $item->uom ?: strtoupper((string) ($line['uom'] ?? 'PCS')),
                    'purchasing_uom' => strtoupper((string) ($line['purchasing_uom'] ?? $line['uom'] ?? $item->uom ?? 'PCS')),
                    'uom_multiplier' => $mult,
                    'received_qty' => $accepted,
                    'accepted_qty' => $accepted,
                    'rejected_qty' => $rejected,
                    'rejection_reason' => $rejected > 0 ? ($line['rejection_reason'] ?? 'Failed QC Inspection') : null,
                    'quarantine_location' => $rejected > 0 ? ($line['quarantine_location'] ?? 'Inbound Quarantine & Vendor Return Cage') : null,
                    'base_qty' => $baseQty,
                    'unit_cost' => $unitCost,
                    'total_cost' => $lineTotal,
                    'lot_number' => !empty($line['lot_number']) ? trim((string) $line['lot_number']) : null,
                    'expiry_date' => !empty($line['expiry_date']) ? (string) $line['expiry_date'] : null,
                    'putaway_location_id' => $line['putaway_location_id'] ?? ($putaway['location_id'] ?? null),
                    'putaway_location_code' => $line['putaway_location_code'] ?? ($putaway['location_code'] ?? null),
                    'putaway_rule_id' => $putaway['rule_id'] ?? null,
                    'weight_kg' => $weightKg,
                    'volume_cbm' => $volumeCbm,
                    'notes' => !empty($line['notes']) ? trim((string) $line['notes']) : null,
                ];
            }

            $attrs = [
                'company_id' => $effCompanyId,
                'branch_id' => $effBranchId,
                'warehouse_id' => $warehouse?->warehouse_id,
                'purchase_order_id' => $po?->id,
                'po_number' => $po?->po_number,
                'vendor_id' => $po?->vendor_id ?? ($payload['vendor_id'] ?? null),
                'vendor_name' => $po?->vendor_name ?? ($payload['vendor_name'] ?? 'Direct Supplier'),
                'vendor_trade_name' => $po?->vendor_trade_name ?? ($payload['vendor_trade_name'] ?? null),
                'delivery_slip_no' => $payload['delivery_slip_no'] ?? null,
                'carrier_name' => $payload['carrier_name'] ?? null,
                'reason_code' => $payload['reason_code'] ?? ($po ? 'Standard PO Delivery' : 'Direct Spot Purchase'),
                'delivery_location' => $warehouse?->warehouse_name ?? ($payload['delivery_location'] ?? 'Main Receiving Dock'),
                'settlement_mode' => $payload['settlement_mode'] ?? 'Post-Audit Accounts Payable',
                'payment_method' => $payload['payment_method'] ?? 'Accounts Payable',
                'freight_cost' => 0,
                'customs_cost' => 0,
                'handling_cost' => 0,
                'total_landed_costs' => 0,
                'items_subtotal' => $subtotal,
                'gross_total' => $subtotal,
                'received_at' => !empty($payload['received_at']) ? (string) $payload['received_at'] : now(),
                'received_by' => $actor,
                'status' => 'DRAFT',
                'notes' => $payload['notes'] ?? ($po ? "Fulfillment for PO {$po->po_number}" : 'Direct inbound stock receiving'),
            ];

            if ($grn) {
                $grn->update($attrs);
                $grn->items()->delete();
            } else {
                $attrs['grn_number'] = 'DRAFT-GRN-' . strtoupper(Str::random(6));
                $grn = GoodsReceipt::create($attrs);
            }

            foreach ($preparedLines as $l) {
                $l['goods_receipt_id'] = $grn->id;
                GoodsReceiptItem::create($l);
            }

            return $grn->fresh(['items', 'purchaseOrder']);
        });
    }

    /**
     * Post a DRAFT GRN: enforces Period Lock + Bin Freeze, generates GRN-YYYY-NNNNN,
     * updates stock, PO fulfillment, FIFO/WAVG cost layers, and DR Inventory / CR GRNI GL journal.
     */
    public function postDraftGrn(int $grnId, string $actor): array
    {
        return DB::transaction(function () use ($grnId, $actor) {
            $grn = GoodsReceipt::with(['items', 'purchaseOrder'])->lockForUpdate()->findOrFail($grnId);
            $this->documentEngine->assertTransitionAllowed($grn->status, 'POSTED');

            if ($grn->items->isEmpty()) {
                throw new DomainException("GRN [{$grn->grn_number}] has no items to post.");
            }

            $postDate = $grn->received_at ? $grn->received_at->toDateString() : now()->toDateString();
            $this->policyService->assertOpenAccountingPeriod($grn->company_id, $postDate);

            $putawayLocIds = $grn->items->pluck('putaway_location_id')->filter()->values()->all();
            $this->adjustmentService->assertLocationsNotFrozen($grn->warehouse_id, $putawayLocIds);

            $permanentNo = $this->generateNextPermanentNumber($postDate);
            $po = $grn->purchaseOrder;
            $now = now();
            $acceptedPayloads = [];
            $branchDeltas = [];
            $quarantineDeltas = [];

            foreach ($grn->items as $line) {
                $item = InventoryItem::where('sku', $line->sku)->lockForUpdate()->first();
                if (!$item) {
                    throw new DomainException("SKU [{$line->sku}] no longer exists in Item Master.");
                }
                $this->lifecycleService->assertOperationAllowed($item, 'PURCHASING');

                $acceptedQty = (float) ($line->accepted_qty ?? $line->received_qty);
                $rejectedQty = (float) ($line->rejected_qty ?? 0);
                $mult = max(0.0001, (float) ($line->uom_multiplier ?? 1));
                $baseQty = round($acceptedQty * $mult, 4);
                $baseUnitCost = $mult > 0 ? round((float) $line->unit_cost / $mult, 6) : (float) $line->unit_cost;

                if ($acceptedQty > 0) {
                    $before = (float) $item->current_stock;
                    $after = round($before + $baseQty, 4);
                    if ($baseUnitCost > 0 && $after > 0) {
                        $item->cost_price = round(((max(0.0, $before) * (float) $item->cost_price) + ($baseQty * $baseUnitCost)) / $after, 2);
                    }
                    $item->current_stock = $after;
                    $item->save();

                    $targetLoc = $line->putaway_location_code ?: ($grn->delivery_location ?: 'Main Storage');

                    StockLedger::create([
                        'transaction_uuid' => (string) Str::uuid(),
                        'branch_id' => $grn->branch_id,
                        'sku' => $item->sku,
                        'inventory_item_id' => $item->id,
                        'item_name' => $item->name,
                        'transaction_type' => $po ? 'PURCHASE_RECEIPT' : 'DIRECT_RECEIVING',
                        'reference_type' => 'goods_receipts',
                        'reference_id' => $grn->id,
                        'reference_no' => $permanentNo,
                        'before_quantity' => $before,
                        'quantity_change' => $baseQty,
                        'after_quantity' => $after,
                        'unit_cost' => round($baseUnitCost, 2),
                        'total_value' => round((float) $line->total_cost, 2),
                        'batch_lot_no' => $line->lot_number,
                        'expiry_date' => $line->expiry_date ? $line->expiry_date->toDateString() : null,
                        'storage_location' => $targetLoc,
                        'performed_by' => $actor,
                        'notes' => "Posted GRN {$permanentNo}" . ($po ? " (PO: {$po->po_number})" : '') . " | Putaway: {$targetLoc}",
                        'created_at' => $now,
                    ]);

                    $branchDeltas[$item->id] = [
                        'qty' => ($branchDeltas[$item->id]['qty'] ?? 0.0) + $baseQty,
                        'unit_cost' => round($baseUnitCost, 4),
                    ];

                    $acceptedPayloads[] = [
                        'item' => $item,
                        'base_qty' => $baseQty,
                        'base_unit_cost' => $baseUnitCost,
                        'line_value' => round((float) $line->total_cost, 2),
                        'lot_number' => $line->lot_number,
                        'location_id' => $line->putaway_location_id,
                    ];
                }

                if ($rejectedQty > 0) {
                    $rejBase = round($rejectedQty * $mult, 4);
                    $quarantineDeltas[$item->id] = ($quarantineDeltas[$item->id] ?? 0.0) + $rejBase;

                    StockLedger::create([
                        'transaction_uuid' => (string) Str::uuid(),
                        'branch_id' => $grn->branch_id,
                        'sku' => $item->sku,
                        'inventory_item_id' => $item->id,
                        'item_name' => $item->name,
                        'transaction_type' => 'QUARANTINE_HOLD',
                        'reference_type' => 'goods_receipts',
                        'reference_id' => $grn->id,
                        'reference_no' => $permanentNo,
                        'before_quantity' => (float) $item->current_stock,
                        'quantity_change' => 0.0,
                        'after_quantity' => (float) $item->current_stock,
                        'unit_cost' => round($baseUnitCost, 2),
                        'total_value' => round($rejectedQty * (float) $line->unit_cost, 2),
                        'batch_lot_no' => $line->lot_number,
                        'expiry_date' => $line->expiry_date ? $line->expiry_date->toDateString() : null,
                        'storage_location' => $line->quarantine_location ?: 'Inbound Quarantine',
                        'performed_by' => $actor,
                        'notes' => "QC Quarantine Hold {$rejBase} {$item->uom} under {$permanentNo}",
                        'created_at' => $now,
                    ]);
                }

                if ($po && $line->purchase_order_item_id) {
                    $poLine = PurchaseOrderItem::lockForUpdate()->find($line->purchase_order_item_id);
                    if ($poLine) {
                        $poLine->received_quantity = round((float) $poLine->received_quantity + $acceptedQty, 4);
                        $poLine->rejected_quantity = round((float) ($poLine->rejected_quantity ?? 0) + $rejectedQty, 4);
                        $poLine->status = $poLine->received_quantity >= (float) $poLine->quantity ? 'FULFILLED' : 'PARTIAL';
                        $poLine->save();
                    }
                }
            }

            if ($grn->branch_id !== null && !empty($branchDeltas)) {
                $this->branchStockService->creditBranchOnStockIn((int) $grn->branch_id, $branchDeltas, $grn->company_id);
            }
            if ($grn->branch_id !== null && !empty($quarantineDeltas)) {
                $balances = $this->branchStockService->ensureAndLockBalances((int) $grn->branch_id, array_keys($quarantineDeltas), $grn->company_id);
                foreach ($quarantineDeltas as $itemId => $qQty) {
                    $bal = $balances->get($itemId);
                    if ($bal) {
                        $bal->quarantined_qty = round((float) ($bal->quarantined_qty ?? 0) + $qQty, 4);
                        $bal->save();
                    }
                }
            }

            if ($po) {
                $allPoItems = PurchaseOrderItem::where('purchase_order_id', $po->id)->get();
                $allFulfilled = $allPoItems->every(fn ($it) => (float) $it->received_quantity >= (float) $it->quantity);
                $anyReceived = $allPoItems->some(fn ($it) => (float) $it->received_quantity > 0);
                if ($allFulfilled) {
                    $po->status = 'Fully Received';
                } elseif ($anyReceived) {
                    $po->status = 'Partially Received';
                }
                $po->save();
            }

            $grn->update([
                'grn_number' => $permanentNo,
                'status' => 'POSTED',
                'received_at' => $now,
                'received_by' => $actor,
            ]);

            $glJournal = $this->recordCostLayersAndGlForPostedReceipt(
                $grn->fresh(),
                $acceptedPayloads,
                $grn->company_id !== null ? (int) $grn->company_id : null,
                $grn->branch_id !== null ? (int) $grn->branch_id : null,
                $actor
            );

            return [
                'receipt' => $grn->fresh(['items', 'purchaseOrder']),
                'gl_journal' => $glJournal,
            ];
        });
    }

    /**
     * Create FIFO/WAVG stock_cost_layers and post DR Inventory Asset / CR GRNI perpetual GL journal.
     */
    public function recordCostLayersAndGlForPostedReceipt(
        GoodsReceipt $grn,
        array $acceptedPayloads,
        ?int $companyId,
        ?int $branchId,
        string $actor
    ): ?GlJournalHeader {
        if (empty($acceptedPayloads)) {
            return null;
        }

        $debitsByAsset = [];
        $totalGrniCredit = 0.0;
        $receivedDate = $grn->received_at ? $grn->received_at->toDateString() : now()->toDateString();

        foreach ($acceptedPayloads as $row) {
            /** @var InventoryItem $item */
            $item = $row['item'];
            $baseQty = (float) ($row['base_qty'] ?? 0);
            $baseUnitCost = (float) ($row['base_unit_cost'] ?? 0);
            $lineVal = (float) ($row['line_value'] ?? round($baseQty * $baseUnitCost, 2));

            if ($baseQty <= 0) {
                continue;
            }

            $glAndVal = $this->lifecycleService->resolveEffectiveGlAccounts($item, $companyId);

            $this->costingService->recordInboundLayer([
                'item' => $item,
                'qty' => $baseQty,
                'unit_cost' => $baseUnitCost,
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'warehouse_id' => $grn->warehouse_id,
                'location_id' => $row['location_id'] ?? null,
                'source_doc_type' => 'GOODS_RECEIPT',
                'source_doc_id' => (string) $grn->id,
                'source_doc_no' => $grn->grn_number,
                'lot_number' => $row['lot_number'] ?? null,
                'received_at' => $receivedDate,
                'performed_by' => $actor,
                'valuation_method' => $glAndVal['valuation_method'] ?? 'WEIGHTED_AVERAGE',
            ]);

            if (!empty($glAndVal['inventory_asset']) && $lineVal > 0) {
                $acctId = (string) $glAndVal['inventory_asset'];
                $debitsByAsset[$acctId] = round(($debitsByAsset[$acctId] ?? 0.0) + $lineVal, 2);
                $totalGrniCredit = round($totalGrniCredit + $lineVal, 2);
            }
        }

        if ($companyId === null || $totalGrniCredit <= 0 || empty($debitsByAsset)) {
            return null;
        }

        $grniAccount = ChartOfAccount::where('company_id', (string) $companyId)
            ->where('system_role', 'GRNI_ACCRUED_PURCHASES')
            ->where('is_active', true)
            ->first();

        if (!$grniAccount) {
            return null;
        }

        $branchStr = (string) ($branchId ?? '1');
        $lines = [];
        foreach ($debitsByAsset as $assetAccountId => $amt) {
            if ($amt <= 0) {
                continue;
            }
            $lines[] = [
                'account_id' => $assetAccountId,
                'branch_id' => $branchStr,
                'description' => "Inventory Receipt Asset ({$grn->grn_number})",
                'debit' => $amt,
                'credit' => 0.0,
            ];
        }
        $lines[] = [
            'account_id' => $grniAccount->account_id,
            'branch_id' => $branchStr,
            'description' => "GRNI Accrued Purchases ({$grn->grn_number})",
            'debit' => 0.0,
            'credit' => $totalGrniCredit,
        ];

        $journal = $this->documentEngine->postPerpetualGlJournal([
            'company_id' => $companyId,
            'branch_id' => (int) ($branchId ?? 1),
            'warehouse_id' => $grn->warehouse_id,
            'journal_date' => $receivedDate,
            'journal_type' => 'GOODS_RECEIPT',
            'source_document_type' => 'GOODS_RECEIPT',
            'source_document_id' => (string) $grn->id,
            'source_document_number' => $grn->grn_number,
            'description' => "Goods Receipt Intake {$grn->grn_number}",
            'performed_by' => $actor,
            'lines' => $lines,
        ]);

        if ($journal) {
            $grn->update([
                'gl_journal_id' => $journal->journal_id,
                'gl_journal_number' => $journal->journal_number,
            ]);
        }

        return $journal;
    }

    public function cancelDraftGrn(int $grnId, string $actor): GoodsReceipt
    {
        return DB::transaction(function () use ($grnId, $actor) {
            $grn = GoodsReceipt::lockForUpdate()->findOrFail($grnId);
            $this->documentEngine->assertTransitionAllowed($grn->status, 'CANCELLED');

            $grn->update([
                'status' => 'CANCELLED',
                'notes' => trim(($grn->notes ? $grn->notes . ' | ' : '') . "Cancelled by {$actor}"),
            ]);

            return $grn->fresh(['items']);
        });
    }

    /**
     * Atomically reverse any Posted/Completed GRN under REV-GRN-*, rolling back PO quantities,
     * quarantined counts, FIFO/WAVG layers, Stock Ledger, and linked GL journal.
     */
    public function reversePostedGrn(int $grnId, string $reason, ?string $reversalDate, string $actor): array
    {
        return DB::transaction(function () use ($grnId, $reason, $reversalDate, $actor) {
            $grn = GoodsReceipt::with(['items', 'purchaseOrder'])->lockForUpdate()->findOrFail($grnId);
            $stUpper = strtoupper((string) $grn->status);
            if (in_array($stUpper, ['DRAFT', 'CANCELLED', 'REVERSED'], true)) {
                throw new DomainException("GRN [{$grn->grn_number}] is {$grn->status} and cannot be reversed.");
            }

            $res = $this->documentEngine->reversePostedDocument([
                'company_id' => $grn->company_id !== null ? (int) $grn->company_id : null,
                'branch_id' => $grn->branch_id !== null ? (int) $grn->branch_id : null,
                'original_doc_type' => 'GOODS_RECEIPT',
                'original_doc_id' => (string) $grn->id,
                'original_doc_no' => $grn->grn_number,
                'reversal_reason' => $reason ?: 'GRN Receiving Reversal',
                'reversal_date' => $reversalDate ?: now()->toDateString(),
                'journal_id' => $grn->gl_journal_id,
                'performed_by' => $actor,
            ]);

            // Roll back PO fulfillment & Branch quarantined qty
            $po = $grn->purchaseOrder;
            foreach ($grn->items as $line) {
                $accepted = (float) ($line->accepted_qty ?? $line->received_qty);
                $rejected = (float) ($line->rejected_qty ?? 0);
                $mult = max(0.0001, (float) ($line->uom_multiplier ?? 1));

                if ($rejected > 0 && $grn->branch_id !== null) {
                    $invItem = InventoryItem::where('sku', $line->sku)->first();
                    if ($invItem) {
                        $bal = BranchStockBalance::where('branch_id', $grn->branch_id)
                            ->where('inventory_item_id', $invItem->id)
                            ->lockForUpdate()
                            ->first();
                        if ($bal) {
                            $bal->quarantined_qty = max(0.0, round((float) $bal->quarantined_qty - ($rejected * $mult), 4));
                            $bal->save();
                        }
                    }
                }

                if ($po && $line->purchase_order_item_id) {
                    $poLine = PurchaseOrderItem::lockForUpdate()->find($line->purchase_order_item_id);
                    if ($poLine) {
                        $poLine->received_quantity = max(0.0, round((float) $poLine->received_quantity - $accepted, 4));
                        $poLine->rejected_quantity = max(0.0, round((float) ($poLine->rejected_quantity ?? 0) - $rejected, 4));
                        $poLine->status = $poLine->received_quantity >= (float) $poLine->quantity
                            ? 'FULFILLED'
                            : ($poLine->received_quantity > 0 ? 'PARTIAL' : 'PENDING');
                        $poLine->save();
                    }
                }
            }

            if ($po) {
                $allPoItems = PurchaseOrderItem::where('purchase_order_id', $po->id)->get();
                $allFulfilled = $allPoItems->every(fn ($it) => (float) $it->received_quantity >= (float) $it->quantity);
                $anyReceived = $allPoItems->some(fn ($it) => (float) $it->received_quantity > 0);
                $po->status = $allFulfilled
                    ? 'Fully Received'
                    : ($anyReceived ? 'Partially Received' : 'Approved / Issued');
                $po->save();
            }

            $grn->update([
                'status' => 'REVERSED',
                'reversal_doc_no' => $res['reversal']->reversal_doc_no,
                'reversed_by' => $actor,
                'reversed_at' => now(),
            ]);

            return [
                'receipt' => $grn->fresh(['items', 'purchaseOrder']),
                'reversal' => $res['reversal'],
                'reversal_journal' => $res['reversal_journal'],
            ];
        });
    }

    private function generateNextPermanentNumber(string $date): string
    {
        $year = substr($date, 0, 4) ?: now()->format('Y');
        $prefix = "GRN-{$year}-";

        $lastNo = GoodsReceipt::query()
            ->where('grn_number', 'like', $prefix . '%')
            ->lockForUpdate()
            ->orderByDesc('grn_number')
            ->value('grn_number');

        $seq = 1;
        if ($lastNo && preg_match('/^GRN-\d{4}-(\d+)$/', (string) $lastNo, $m)) {
            $seq = ((int) $m[1]) + 1;
        }

        return sprintf('%s%05d', $prefix, $seq);
    }
}

