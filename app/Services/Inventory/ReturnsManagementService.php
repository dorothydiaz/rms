<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\Accounting\AcctCustomerMemo;
use App\Models\Accounting\AcctVendorMemo;
use App\Models\Inventory\BranchStockBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryReturn;
use App\Models\Inventory\InventoryReturnLine;
use App\Models\Inventory\StockCostLayer;
use App\Models\Inventory\StockLedger;
use App\Models\Purchase\ProcurementVendor;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class ReturnsManagementService
{
    public function __construct(
        protected InventoryPolicyService $policyService,
        protected InventoryCostingService $costingService,
        protected BranchStockService $branchStockService,
        protected TraceabilityAndExpiryService $traceService
    ) {
    }

    /**
     * Receive Customer Return (RMA) directly into non-nettable QC Quarantine.
     */
    public function createCustomerRma(array $payload, ?int $companyId, ?int $branchId, string $actor): InventoryReturn
    {
        $this->policyService->assertOpenAccountingPeriod($companyId, now()->toDateString());

        $rawLines = $payload['lines'] ?? [];
        if (empty($rawLines) || !is_array($rawLines)) {
            throw new DomainException('Customer RMA requires at least one return line.');
        }

        return DB::transaction(function () use ($payload, $rawLines, $companyId, $branchId, $actor) {
            $rmaNo = $this->generateNextReturnNumber('RMA');
            $now = now();

            $rma = InventoryReturn::create([
                'return_uuid' => (string) Str::uuid(),
                'return_number' => $rmaNo,
                'return_type' => 'CUSTOMER_RMA',
                'status' => 'QUARANTINE',
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'warehouse_id' => $payload['warehouse_id'] ?? null,
                'customer_id' => $payload['customer_id'] ?? null,
                'customer_name' => trim((string) ($payload['customer_name'] ?? 'Walk-In Customer')),
                'sales_order_id' => $payload['sales_order_id'] ?? null,
                'sales_invoice_id' => $payload['sales_invoice_id'] ?? null,
                'invoice_number' => $payload['invoice_number'] ?? null,
                'reason_summary' => !empty($payload['reason_summary']) ? trim((string) $payload['reason_summary']) : 'Customer Return for QC Inspection',
                'notes' => !empty($payload['notes']) ? trim((string) $payload['notes']) : null,
                'created_by' => $actor,
            ]);

            $totalQty = 0.0;
            $totalCost = 0.0;
            $totalCredit = 0.0;

            foreach ($rawLines as $idx => $line) {
                $lineNo = $idx + 1;
                $item = !empty($line['inventory_item_id'])
                    ? InventoryItem::lockForUpdate()->find((int) $line['inventory_item_id'])
                    : InventoryItem::whereRaw('LOWER(sku) = ?', [strtolower(trim((string) ($line['sku'] ?? '')))])->lockForUpdate()->first();

                if (!$item) {
                    throw new DomainException("RMA Line #{$lineNo}: Inventory item could not be resolved.");
                }

                $qty = round((float) ($line['return_qty'] ?? 0), 4);
                if ($qty <= 0) {
                    throw new DomainException("RMA Line #{$lineNo}: Return quantity must be greater than zero.");
                }

                $unitCost = round((float) ($line['unit_cost'] ?? $item->cost_price ?? 0), 4);
                $unitCredit = round((float) ($line['unit_credit_price'] ?? $item->selling_price ?? $unitCost), 4);
                $lineCredit = round($qty * $unitCredit, 2);

                InventoryReturnLine::create([
                    'inventory_return_id' => $rma->id,
                    'inventory_item_id' => $item->id,
                    'sku' => $item->sku,
                    'item_name' => $item->name,
                    'uom' => $item->uom ?: 'PCS',
                    'return_qty' => $qty,
                    'unit_cost' => $unitCost,
                    'unit_credit_price' => $unitCredit,
                    'line_total' => $lineCredit,
                    'batch_lot_no' => !empty($line['batch_lot_no']) ? trim((string) $line['batch_lot_no']) : null,
                    'serial_number' => !empty($line['serial_number']) ? trim((string) $line['serial_number']) : null,
                    'expiry_date' => !empty($line['expiry_date']) ? $line['expiry_date'] : null,
                    'disposition' => 'PENDING',
                    'qc_notes' => !empty($line['qc_notes']) ? trim((string) $line['qc_notes']) : null,
                    'destination_bin' => 'QC-QUARANTINE',
                ]);

                $before = (float) $item->current_stock;
                $after = round($before + $qty, 4);
                $item->current_stock = $after;
                $item->save();

                if ($branchId !== null) {
                    $bal = $this->ensureAndSyncBranchBalance($branchId, (int) $item->id, $companyId, $before);
                    $bal->on_hand_qty = round((float) $bal->on_hand_qty + $qty, 4);
                    $bal->quarantined_qty = round((float) $bal->quarantined_qty + $qty, 4);
                    $bal->last_movement_at = $now;
                    $bal->save();
                }

                StockLedger::create([
                    'transaction_uuid' => (string) Str::uuid(),
                    'branch_id' => $branchId,
                    'sku' => $item->sku,
                    'inventory_item_id' => $item->id,
                    'item_name' => $item->name,
                    'transaction_type' => 'RMA_QUARANTINE_IN',
                    'reference_type' => 'inventory_returns',
                    'reference_id' => $rma->id,
                    'reference_no' => $rmaNo,
                    'before_quantity' => $before,
                    'quantity_change' => $qty,
                    'after_quantity' => $after,
                    'unit_cost' => round($unitCost, 2),
                    'total_value' => round($qty * $unitCost, 2),
                    'batch_lot_no' => $line['batch_lot_no'] ?? null,
                    'expiry_date' => $line['expiry_date'] ?? null,
                    'storage_location' => 'QC-QUARANTINE',
                    'performed_by' => $actor,
                    'notes' => "Customer RMA received into QC Quarantine from {$rma->customer_name}.",
                    'created_at' => $now,
                ]);

                if (!empty($line['serial_number'])) {
                    $this->traceService->recordSerialEvent((string) $line['serial_number'], 'CUSTOMER_RMA', [
                        'inventory_item_id' => $item->id,
                        'company_id' => $companyId,
                        'branch_id' => $branchId,
                        'batch_lot_no' => $line['batch_lot_no'] ?? null,
                        'expiry_date' => $line['expiry_date'] ?? null,
                        'unit_cost' => $unitCost,
                        'status' => 'QUARANTINE',
                        'location' => 'QC-QUARANTINE',
                        'customer_name' => $rma->customer_name,
                        'reference_type' => 'CUSTOMER_RMA',
                        'reference_no' => $rmaNo,
                        'notes' => 'Customer return placed in QC Quarantine.',
                    ], $actor);
                }

                $totalQty = round($totalQty + $qty, 4);
                $totalCost = round($totalCost + ($qty * $unitCost), 2);
                $totalCredit = round($totalCredit + $lineCredit, 2);
            }

            $rma->update([
                'total_qty' => $totalQty,
                'total_cost_value' => $totalCost,
                'total_credit_debit_amount' => $totalCredit,
            ]);

            return $rma->fresh('lines');
        });
    }

    /**
     * QC Inspect & Dispose a Quarantined Customer RMA (RESTOCK, REPAIR, or SCRAP) + generate linked Credit Note.
     */
    public function inspectAndPostCustomerRma(
        int $returnId,
        array $dispositions,
        bool $createCreditNote,
        string $actor
    ): array {
        return DB::transaction(function () use ($returnId, $dispositions, $createCreditNote, $actor) {
            /** @var InventoryReturn $rma */
            $rma = InventoryReturn::with('lines')->lockForUpdate()->findOrFail($returnId);
            if ($rma->return_type !== 'CUSTOMER_RMA') {
                throw new DomainException("Document [{$rma->return_number}] is not a Customer RMA.");
            }
            if ($rma->status !== 'QUARANTINE') {
                throw new DomainException("RMA [{$rma->return_number}] is already {$rma->status} and cannot be inspected again.");
            }

            $this->policyService->assertOpenAccountingPeriod(
                $rma->company_id !== null ? (int) $rma->company_id : null,
                now()->toDateString()
            );

            $dispByLine = [];
            foreach ($dispositions as $d) {
                if (isset($d['line_id'])) {
                    $dispByLine[(int) $d['line_id']] = $d;
                }
            }

            $now = now();
            $branchId = $rma->branch_id !== null ? (int) $rma->branch_id : null;
            $companyId = $rma->company_id !== null ? (int) $rma->company_id : null;

            foreach ($rma->lines as $line) {
                $input = $dispByLine[$line->id] ?? [];
                $decision = strtoupper(trim((string) ($input['disposition'] ?? 'RESTOCK')));
                if (!in_array($decision, ['RESTOCK', 'REPAIR', 'SCRAP'], true)) {
                    throw new DomainException("Invalid RMA disposition [{$decision}]. Allowed: RESTOCK, REPAIR, SCRAP.");
                }

                $qty = round((float) $line->return_qty, 4);
                $item = InventoryItem::lockForUpdate()->findOrFail((int) $line->inventory_item_id);
                $bal = $branchId !== null
                    ? BranchStockBalance::where('branch_id', $branchId)->where('inventory_item_id', $item->id)->lockForUpdate()->first()
                    : null;

                $destBin = !empty($input['destination_bin']) ? trim((string) $input['destination_bin']) : null;

                if ($decision === 'RESTOCK') {
                    if ($bal) {
                        $bal->quarantined_qty = max(0.0, round((float) $bal->quarantined_qty - $qty, 4));
                        $bal->last_movement_at = $now;
                        $bal->save();
                    }

                    $this->costingService->recordInboundLayer([
                        'item' => $item,
                        'qty' => $qty,
                        'unit_cost' => (float) $line->unit_cost,
                        'company_id' => $companyId,
                        'branch_id' => $branchId,
                        'warehouse_id' => $rma->warehouse_id,
                        'source_doc_type' => 'CUSTOMER_RMA',
                        'source_doc_id' => (string) $rma->id,
                        'source_doc_no' => $rma->return_number,
                        'lot_number' => $line->batch_lot_no,
                        'performed_by' => $actor,
                    ]);

                    $destBin = $destBin ?: ($item->storage_location ?: 'Main Storage');
                    StockLedger::create([
                        'transaction_uuid' => (string) Str::uuid(),
                        'branch_id' => $branchId,
                        'sku' => $item->sku,
                        'inventory_item_id' => $item->id,
                        'item_name' => $item->name,
                        'transaction_type' => 'RMA_RESTOCK',
                        'reference_type' => 'inventory_returns',
                        'reference_id' => $rma->id,
                        'reference_no' => $rma->return_number,
                        'before_quantity' => (float) $item->current_stock,
                        'quantity_change' => 0,
                        'after_quantity' => (float) $item->current_stock,
                        'unit_cost' => round((float) $line->unit_cost, 2),
                        'total_value' => round($qty * (float) $line->unit_cost, 2),
                        'batch_lot_no' => $line->batch_lot_no,
                        'expiry_date' => $line->expiry_date,
                        'storage_location' => $destBin,
                        'performed_by' => $actor,
                        'notes' => "QC Approved RESTOCK ({$qty} {$line->uom}) released from Quarantine to Available Stock.",
                        'created_at' => $now,
                    ]);

                    if ($line->serial_number) {
                        $this->traceService->recordSerialEvent($line->serial_number, 'RESTOCK', [
                            'status' => 'IN_STOCK',
                            'location' => $destBin,
                            'reference_type' => 'CUSTOMER_RMA',
                            'reference_no' => $rma->return_number,
                            'branch_id' => $branchId,
                            'notes' => 'QC Restocked to sellable inventory.',
                        ], $actor);
                    }
                } elseif ($decision === 'REPAIR') {
                    $destBin = $destBin ?: 'REPAIR-BAY';
                    StockLedger::create([
                        'transaction_uuid' => (string) Str::uuid(),
                        'branch_id' => $branchId,
                        'sku' => $item->sku,
                        'inventory_item_id' => $item->id,
                        'item_name' => $item->name,
                        'transaction_type' => 'RMA_REPAIR_HOLD',
                        'reference_type' => 'inventory_returns',
                        'reference_id' => $rma->id,
                        'reference_no' => $rma->return_number,
                        'before_quantity' => (float) $item->current_stock,
                        'quantity_change' => 0,
                        'after_quantity' => (float) $item->current_stock,
                        'unit_cost' => round((float) $line->unit_cost, 2),
                        'total_value' => round($qty * (float) $line->unit_cost, 2),
                        'batch_lot_no' => $line->batch_lot_no,
                        'expiry_date' => $line->expiry_date,
                        'storage_location' => $destBin,
                        'performed_by' => $actor,
                        'notes' => "QC Routed {$qty} {$line->uom} to Repair Bay (remains non-nettable).",
                        'created_at' => $now,
                    ]);

                    if ($line->serial_number) {
                        $this->traceService->recordSerialEvent($line->serial_number, 'REPAIR_HOLD', [
                            'status' => 'QUARANTINE',
                            'location' => $destBin,
                            'reference_type' => 'CUSTOMER_RMA',
                            'reference_no' => $rma->return_number,
                            'branch_id' => $branchId,
                            'notes' => 'Routed to Repair Bay.',
                        ], $actor);
                    }
                } else {
                    // SCRAP: release from Quarantine and write off from On-Hand
                    $before = (float) $item->current_stock;
                    $after = max(0.0, round($before - $qty, 4));
                    $item->current_stock = $after;
                    $item->save();

                    if ($bal) {
                        $bal->quarantined_qty = max(0.0, round((float) $bal->quarantined_qty - $qty, 4));
                        $bal->on_hand_qty = max(0.0, round((float) $bal->on_hand_qty - $qty, 4));
                        $bal->last_movement_at = $now;
                        $bal->save();
                    }

                    $destBin = $destBin ?: 'SCRAP-ZONE';
                    StockLedger::create([
                        'transaction_uuid' => (string) Str::uuid(),
                        'branch_id' => $branchId,
                        'sku' => $item->sku,
                        'inventory_item_id' => $item->id,
                        'item_name' => $item->name,
                        'transaction_type' => 'RMA_SCRAP_OUT',
                        'reference_type' => 'inventory_returns',
                        'reference_id' => $rma->id,
                        'reference_no' => $rma->return_number,
                        'before_quantity' => $before,
                        'quantity_change' => -$qty,
                        'after_quantity' => $after,
                        'unit_cost' => round((float) $line->unit_cost, 2),
                        'total_value' => round($qty * (float) $line->unit_cost, 2),
                        'batch_lot_no' => $line->batch_lot_no,
                        'expiry_date' => $line->expiry_date,
                        'storage_location' => $destBin,
                        'performed_by' => $actor,
                        'notes' => "QC Condemned / Scrapped ({$qty} {$line->uom}) from Quarantine.",
                        'created_at' => $now,
                    ]);

                    if ($line->serial_number) {
                        $this->traceService->recordSerialEvent($line->serial_number, 'SCRAPPED', [
                            'status' => 'SCRAPPED',
                            'location' => $destBin,
                            'reference_type' => 'CUSTOMER_RMA',
                            'reference_no' => $rma->return_number,
                            'branch_id' => $branchId,
                            'notes' => 'Condemned during RMA QC inspection.',
                        ], $actor);
                    }
                }

                $line->update([
                    'disposition' => $decision,
                    'destination_bin' => $destBin,
                    'qc_notes' => !empty($input['qc_notes']) ? trim((string) $input['qc_notes']) : $line->qc_notes,
                    'inspected_qty' => $qty,
                ]);
            }

            $creditNote = null;
            $creditAmount = round((float) $rma->total_credit_debit_amount, 4);
            if ($createCreditNote && $creditAmount > 0 && Schema::hasTable('acct_customer_memos')) {
                $memoNo = 'CM-' . $rma->return_number;
                $creditNote = AcctCustomerMemo::create([
                    'memo_id' => (string) Str::uuid(),
                    'memo_number' => $memoNo,
                    'company_id' => (string) ($rma->company_id ?? '1'),
                    'branch_id' => (string) ($rma->branch_id ?? 'BR-01'),
                    'customer_id' => $rma->customer_id ?: (string) Str::uuid(),
                    'customer_name' => $rma->customer_name ?: 'Walk-In Customer',
                    'memo_type' => 'CREDIT',
                    'memo_date' => $now->toDateString(),
                    'sales_invoice_id' => $rma->sales_invoice_id,
                    'invoice_number' => $rma->invoice_number,
                    'amount' => $creditAmount,
                    'tax_amount' => 0,
                    'total_amount' => $creditAmount,
                    'unapplied_amount' => $creditAmount,
                    'reason' => $rma->reason_summary ?: "Customer RMA {$rma->return_number}",
                    'status' => 'DRAFT',
                    'notes' => "Auto-generated from Customer RMA {$rma->return_number}.",
                    'created_by' => $actor,
                ]);

                $rma->accounting_memo_id = $creditNote->memo_id;
                $rma->accounting_memo_number = $creditNote->memo_number;
            }

            $rma->status = 'POSTED';
            $rma->inspected_by = $actor;
            $rma->inspected_at = $now;
            $rma->posted_by = $actor;
            $rma->posted_at = $now;
            $rma->save();

            return [
                'return' => $rma->fresh('lines'),
                'credit_note' => $creditNote,
            ];
        });
    }

    /**
     * Execute Vendor Return (RTV), deduct inventory & cost layers, and generate linked Vendor Debit Note.
     */
    public function createAndPostVendorRtv(array $payload, ?int $companyId, ?int $branchId, string $actor): array
    {
        $this->policyService->assertOpenAccountingPeriod($companyId, now()->toDateString());

        $rawLines = $payload['lines'] ?? [];
        if (empty($rawLines) || !is_array($rawLines)) {
            throw new DomainException('Vendor Return (RTV) requires at least one return line.');
        }

        return DB::transaction(function () use ($payload, $rawLines, $companyId, $branchId, $actor) {
            $vendor = null;
            if (!empty($payload['vendor_id'])) {
                $vendor = ProcurementVendor::find((int) $payload['vendor_id']);
            } elseif (!empty($payload['vendor_code'])) {
                $vendor = ProcurementVendor::where('vendor_code', trim((string) $payload['vendor_code']))->first();
            }

            $rtvNo = $this->generateNextReturnNumber('RTV');
            $now = now();

            $rtv = InventoryReturn::create([
                'return_uuid' => (string) Str::uuid(),
                'return_number' => $rtvNo,
                'return_type' => 'VENDOR_RTV',
                'status' => 'POSTED',
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'warehouse_id' => $payload['warehouse_id'] ?? null,
                'vendor_id' => $vendor?->id,
                'vendor_code' => $vendor?->vendor_code ?? ($payload['vendor_code'] ?? 'VND-GEN'),
                'vendor_name' => $vendor?->legal_name ?? ($payload['vendor_name'] ?? 'Supplier'),
                'purchase_order_id' => $payload['purchase_order_id'] ?? null,
                'goods_receipt_id' => $payload['goods_receipt_id'] ?? null,
                'grn_number' => $payload['grn_number'] ?? null,
                'reason_summary' => !empty($payload['reason_summary']) ? trim((string) $payload['reason_summary']) : 'Defective Supplier Stock Return',
                'notes' => !empty($payload['notes']) ? trim((string) $payload['notes']) : null,
                'created_by' => $actor,
                'posted_by' => $actor,
                'posted_at' => $now,
            ]);

            $totalQty = 0.0;
            $totalCost = 0.0;
            $totalDebit = 0.0;

            foreach ($rawLines as $idx => $line) {
                $lineNo = $idx + 1;
                $item = !empty($line['inventory_item_id'])
                    ? InventoryItem::lockForUpdate()->find((int) $line['inventory_item_id'])
                    : InventoryItem::whereRaw('LOWER(sku) = ?', [strtolower(trim((string) ($line['sku'] ?? '')))])->lockForUpdate()->first();

                if (!$item) {
                    throw new DomainException("RTV Line #{$lineNo}: Inventory item could not be resolved.");
                }

                $qty = round((float) ($line['return_qty'] ?? 0), 4);
                if ($qty <= 0) {
                    throw new DomainException("RTV Line #{$lineNo}: Return quantity must be greater than zero.");
                }

                $before = (float) $item->current_stock;
                $bal = $branchId !== null
                    ? $this->ensureAndSyncBranchBalance($branchId, (int) $item->id, $companyId, $before)
                    : null;

                $available = $bal !== null
                    ? max(0.0, round((float) $bal->on_hand_qty - (float) $bal->quarantined_qty - (float) $bal->reserved_qty, 4))
                    : $before;

                $deductionCheck = $this->policyService->assertStockDeductionAllowed($item, $available, $qty, [
                    'company_id' => $companyId,
                    'warehouse_id' => $payload['warehouse_id'] ?? null,
                    'lot_number' => $line['batch_lot_no'] ?? null,
                    'has_lot_or_serial' => !empty($line['batch_lot_no']) || !empty($line['serial_number']),
                ]);

                $unitCost = round((float) ($line['unit_cost'] ?? $item->cost_price ?? 0), 4);
                $lineDebit = round($qty * $unitCost, 2);

                InventoryReturnLine::create([
                    'inventory_return_id' => $rtv->id,
                    'inventory_item_id' => $item->id,
                    'sku' => $item->sku,
                    'item_name' => $item->name,
                    'uom' => $item->uom ?: 'PCS',
                    'return_qty' => $qty,
                    'unit_cost' => $unitCost,
                    'unit_credit_price' => $unitCost,
                    'line_total' => $lineDebit,
                    'batch_lot_no' => !empty($line['batch_lot_no']) ? trim((string) $line['batch_lot_no']) : null,
                    'serial_number' => !empty($line['serial_number']) ? trim((string) $line['serial_number']) : null,
                    'expiry_date' => !empty($line['expiry_date']) ? $line['expiry_date'] : null,
                    'disposition' => 'RETURN_TO_VENDOR',
                    'qc_notes' => !empty($line['qc_notes']) ? trim((string) $line['qc_notes']) : null,
                    'inspected_qty' => $qty,
                ]);

                $after = round($before - $qty, 4);
                $item->current_stock = $after;
                $item->save();

                if ($bal !== null) {
                    $bal->on_hand_qty = round((float) $bal->on_hand_qty - $qty, 4);
                    $bal->last_movement_at = $now;
                    $bal->save();
                }

                $openLayerQty = (float) StockCostLayer::query()
                    ->where('inventory_item_id', $item->id)
                    ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
                    ->where('is_negative_deficit', false)
                    ->where('is_closed', false)
                    ->where('remaining_qty', '>', 0)
                    ->sum('remaining_qty');

                $layerConsumeQty = !empty($deductionCheck['is_negative'])
                    ? $qty
                    : round(min($qty, $openLayerQty), 4);

                if ($layerConsumeQty > 0.0001) {
                    $this->costingService->consumeLayers([
                        'item' => $item,
                        'qty' => $layerConsumeQty,
                        'company_id' => $companyId,
                        'branch_id' => $branchId,
                        'warehouse_id' => $payload['warehouse_id'] ?? null,
                        'consuming_doc_type' => 'VENDOR_RTV',
                        'consuming_doc_id' => (string) $rtv->id,
                        'consuming_doc_no' => $rtvNo,
                        'lot_number' => $line['batch_lot_no'] ?? null,
                        'allow_negative' => !empty($deductionCheck['is_negative']),
                        'fallback_unit_cost' => $deductionCheck['fallback_unit_cost'] ?? $unitCost,
                    ]);
                }

                StockLedger::create([
                    'transaction_uuid' => (string) Str::uuid(),
                    'branch_id' => $branchId,
                    'sku' => $item->sku,
                    'inventory_item_id' => $item->id,
                    'item_name' => $item->name,
                    'transaction_type' => 'VENDOR_RTV_OUT',
                    'reference_type' => 'inventory_returns',
                    'reference_id' => $rtv->id,
                    'reference_no' => $rtvNo,
                    'before_quantity' => $before,
                    'quantity_change' => -$qty,
                    'after_quantity' => $after,
                    'unit_cost' => round($unitCost, 2),
                    'total_value' => $lineDebit,
                    'batch_lot_no' => $line['batch_lot_no'] ?? null,
                    'expiry_date' => $line['expiry_date'] ?? null,
                    'storage_location' => $item->storage_location,
                    'performed_by' => $actor,
                    'notes' => "Vendor Return (RTV) shipped back to {$rtv->vendor_name}.",
                    'created_at' => $now,
                ]);

                if (!empty($line['serial_number'])) {
                    $this->traceService->recordSerialEvent((string) $line['serial_number'], 'VENDOR_RTV', [
                        'inventory_item_id' => $item->id,
                        'company_id' => $companyId,
                        'branch_id' => $branchId,
                        'batch_lot_no' => $line['batch_lot_no'] ?? null,
                        'status' => 'RETURNED_TO_VENDOR',
                        'location' => 'VENDOR-RETURNED',
                        'vendor_name' => $rtv->vendor_name,
                        'reference_type' => 'VENDOR_RTV',
                        'reference_no' => $rtvNo,
                        'notes' => 'Returned to supplier under RTV.',
                    ], $actor);
                }

                $totalQty = round($totalQty + $qty, 4);
                $totalCost = round($totalCost + $lineDebit, 2);
                $totalDebit = round($totalDebit + $lineDebit, 2);
            }

            $debitNote = null;
            if ($totalDebit > 0 && Schema::hasTable('acct_vendor_memos')) {
                $memoNo = 'DM-' . $rtvNo;
                $debitNote = AcctVendorMemo::create([
                    'memo_id' => (string) Str::uuid(),
                    'memo_number' => $memoNo,
                    'company_id' => (string) ($companyId ?? '1'),
                    'branch_id' => (string) ($branchId ?? 'BR-01'),
                    'vendor_id' => (string) ($rtv->vendor_code ?: 'VND-GEN'),
                    'vendor_name' => (string) ($rtv->vendor_name ?: 'Supplier'),
                    'memo_type' => 'DEBIT',
                    'memo_date' => $now->toDateString(),
                    'stock_in_id' => null,
                    'grn_number' => $rtv->grn_number,
                    'amount' => $totalDebit,
                    'tax_amount' => 0,
                    'total_amount' => $totalDebit,
                    'unapplied_amount' => $totalDebit,
                    'reason' => $rtv->reason_summary ?: "Vendor Return {$rtvNo}",
                    'status' => 'DRAFT',
                    'notes' => "Auto-generated from Vendor Return {$rtvNo}.",
                    'created_by' => $actor,
                ]);

                $rtv->accounting_memo_id = $debitNote->memo_id;
                $rtv->accounting_memo_number = $debitNote->memo_number;
            }

            $rtv->total_qty = $totalQty;
            $rtv->total_cost_value = $totalCost;
            $rtv->total_credit_debit_amount = $totalDebit;
            $rtv->save();

            return [
                'return' => $rtv->fresh('lines'),
                'debit_note' => $debitNote,
            ];
        });
    }

    private function ensureAndSyncBranchBalance(int $branchId, int $itemId, ?int $companyId, float $itemStock): BranchStockBalance
    {
        $balances = $this->branchStockService->ensureAndLockBalances($branchId, [$itemId], $companyId);
        /** @var BranchStockBalance $bal */
        $bal = $balances->get($itemId);
        if ($bal->wasRecentlyCreated && $itemStock > 0) {
            $bal->on_hand_qty = $itemStock;
            $bal->save();
        }

        return $bal;
    }

    private function generateNextReturnNumber(string $prefixType): string
    {
        $year = now()->format('Y');
        $prefix = "{$prefixType}-{$year}-";

        $last = InventoryReturn::query()
            ->where('return_number', 'like', $prefix . '%')
            ->lockForUpdate()
            ->orderByDesc('return_number')
            ->value('return_number');

        $seq = 1;
        if ($last && preg_match('/^' . preg_quote($prefixType, '/') . '-\d{4}-(\d+)$/', (string) $last, $m)) {
            $seq = ((int) $m[1]) + 1;
        }

        return sprintf('%s%04d', $prefix, $seq);
    }
}

