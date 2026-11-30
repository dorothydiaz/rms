<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\Inventory\InternalTransfer;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\VendorPriceList;
use App\Models\Purchase\ProcurementVendor;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderItem;
use DomainException;
use Illuminate\Support\Facades\DB;

class StrDeficitPurchaseService
{
    public function __construct(
        protected BranchStockService $branchStockService
    ) {
    }

    /**
     * Evaluate requested transfer quantities against source branch nettable stock
     * and return exact shortage quantities per line.
     */
    public function calculateTransferDeficits(InternalTransfer $transfer): array
    {
        $transfer->loadMissing('items');
        $skus = $transfer->items->pluck('sku')->filter()->unique()->values()->all();
        $itemsBySku = InventoryItem::whereIn('sku', $skus)->get()->keyBy('sku');

        $srcBranchId = $transfer->source_branch_id !== null ? (int) $transfer->source_branch_id : null;
        $branchMap = $srcBranchId !== null
            ? $this->branchStockService->getBranchStockMap($srcBranchId, $itemsBySku->pluck('id')->all())
            : [];

        $lines = [];
        foreach ($transfer->items as $tItem) {
            $inv = $itemsBySku->get($tItem->sku);
            if (!$inv) {
                continue;
            }
            $requested = round((float) $tItem->requested_qty, 4);
            $bRow = $branchMap[$inv->id] ?? null;
            $sourceAvail = $bRow !== null
                ? max(0.0, (float) $bRow['available_qty'])
                : max(0.0, (float) $inv->current_stock);

            $deficit = max(0.0, round($requested - $sourceAvail, 4));
            if ($deficit > 0.0001) {
                $lines[] = [
                    'transfer_item_id' => $tItem->id,
                    'inventory_item_id' => $inv->id,
                    'sku' => $inv->sku,
                    'item_name' => $tItem->item_name ?: $inv->name,
                    'uom' => $tItem->uom ?: ($inv->uom ?: 'PCS'),
                    'requested_qty' => $requested,
                    'source_available_qty' => $sourceAvail,
                    'deficit_qty' => $deficit,
                    'estimated_unit_cost' => (float) $inv->cost_price,
                ];
            }
        }

        return $lines;
    }

    /**
     * Auto-convert central warehouse shortages on an Inter-Branch STR into a linked Draft Supplier PO.
     */
    public function convertDeficitToDraftPo(int $transferId, ?int $vendorId, string $actor): array
    {
        return DB::transaction(function () use ($transferId, $vendorId, $actor) {
            $transfer = InternalTransfer::with('items')->lockForUpdate()->findOrFail($transferId);

            if (!empty($transfer->deficit_po_id)) {
                throw new DomainException("Transfer [{$transfer->transfer_number}] already generated Draft PO [{$transfer->deficit_po_number}].");
            }

            if (in_array(strtoupper((string) $transfer->status), ['RECEIVED', 'CANCELLED', 'REJECTED'], true)) {
                throw new DomainException("Transfer [{$transfer->transfer_number}] is {$transfer->status} and cannot convert deficits to PO.");
            }

            $deficits = $this->calculateTransferDeficits($transfer);
            if (empty($deficits)) {
                throw new DomainException("Source warehouse has sufficient stock for [{$transfer->transfer_number}]; zero shortage to convert to Purchase Order.");
            }

            $vendor = $vendorId ? ProcurementVendor::find($vendorId) : null;
            if (!$vendor) {
                $firstSku = $deficits[0]['sku'] ?? null;
                $rankedPrice = $firstSku
                    ? VendorPriceList::where('sku', $firstSku)->where('is_active', true)->orderBy('rank_priority')->first()
                    : null;
                if ($rankedPrice && $rankedPrice->vendor_id) {
                    $vendor = ProcurementVendor::find($rankedPrice->vendor_id);
                }
            }
            if (!$vendor) {
                $vendor = ProcurementVendor::where('is_active', true)->orderBy('id')->first();
            }

            $poNo = $this->generateNextStrPoNumber();
            $subtotal = 0.0;
            $preparedLines = [];

            foreach ($deficits as $d) {
                $unitPrice = (float) $d['estimated_unit_cost'];
                if ($vendor) {
                    $vpl = VendorPriceList::where('vendor_code', $vendor->vendor_code)
                        ->where('sku', $d['sku'])
                        ->where('is_active', true)
                        ->first();
                    if ($vpl && (float) $vpl->unit_price > 0) {
                        $unitPrice = (float) $vpl->unit_price;
                    }
                }
                $lineTotal = round((float) $d['deficit_qty'] * $unitPrice, 2);
                $subtotal = round($subtotal + $lineTotal, 2);

                $preparedLines[] = [
                    'sku' => $d['sku'],
                    'item_name' => $d['item_name'],
                    'specs' => "STR Shortage Replenishment for {$transfer->transfer_number}",
                    'uom' => $d['uom'],
                    'quantity' => $d['deficit_qty'],
                    'unit_price' => round($unitPrice, 2),
                    'total_amount' => $lineTotal,
                    'received_quantity' => 0,
                    'rejected_quantity' => 0,
                    'status' => 'PENDING',
                ];
            }

            $po = PurchaseOrder::create([
                'po_number' => $poNo,
                'po_type' => 'vendor',
                'vendor_id' => $vendor?->vendor_code,
                'vendor_name' => $vendor?->legal_name ?: 'Unassigned Supplier (Draft)',
                'vendor_trade_name' => $vendor?->trade_name,
                'order_date' => now()->toDateString(),
                'expected_delivery' => now()->addDays(3)->toDateString(),
                'delivery_location' => $transfer->source_location ?: 'Central Warehouse',
                'special_notes' => "Auto-converted from STR {$transfer->transfer_number} deficit.",
                'status' => 'Draft',
                'subtotal' => $subtotal,
                'tax_amount' => 0,
                'gross_total' => $subtotal,
                'created_by_user' => $actor,
            ]);

            if ($transfer->company_id !== null || $transfer->source_branch_id !== null) {
                DB::table('purchase_order_header')->where('id', $po->id)->update([
                    'company_id' => $transfer->company_id,
                    'branch_id' => $transfer->source_branch_id,
                ]);
            }

            foreach ($preparedLines as $lineData) {
                $lineData['purchase_order_id'] = $po->id;
                PurchaseOrderItem::create($lineData);
            }

            $transfer->update([
                'deficit_po_id' => $po->id,
                'deficit_po_number' => $po->po_number,
                'notes' => trim(($transfer->notes ? $transfer->notes . ' | ' : '') . "Shortage auto-converted to Draft PO {$po->po_number}"),
            ]);

            return [
                'transfer' => $transfer->fresh('items'),
                'purchase_order' => $po->fresh('items'),
                'deficits' => $deficits,
            ];
        });
    }

    private function generateNextStrPoNumber(): string
    {
        $year = now()->format('Y');
        $prefix = "PO-STR-{$year}-";

        $last = PurchaseOrder::query()
            ->where('po_number', 'like', $prefix . '%')
            ->lockForUpdate()
            ->orderByDesc('po_number')
            ->value('po_number');

        $seq = 1;
        if ($last && preg_match('/^PO-STR-\d{4}-(\d+)$/', (string) $last, $m)) {
            $seq = ((int) $m[1]) + 1;
        }

        return sprintf('%s%04d', $prefix, $seq);
    }
}

