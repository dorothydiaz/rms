<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\Accounting\VendorBillHeader;
use App\Models\Inventory\GoodsReceipt;
use App\Models\Inventory\GoodsReceiptItem;
use App\Models\Inventory\InventoryItem;
use DomainException;

class ThreeWayMatchService
{
    /**
     * Evaluate PO <-> GRN <-> Vendor Invoice 3-Way Match and persist match status.
     */
    public function evaluateGrnMatch(int $grnId, ?array $overrideInvoiceLines = null): array
    {
        $grn = GoodsReceipt::with(['items', 'purchaseOrder.items'])->findOrFail($grnId);
        $po = $grn->purchaseOrder;

        if (!$po) {
            $grn->update(['three_way_match_status' => 'DIRECT_NO_PO']);
            return [
                'grn_id' => $grn->id,
                'grn_number' => $grn->grn_number,
                'po_number' => null,
                'match_status' => 'DIRECT_NO_PO',
                'lines' => [],
                'vendor_bills' => [],
            ];
        }

        // Aggregate non-reversed GRNs tied to this PO
        $activeGrnIds = GoodsReceipt::query()
            ->where('purchase_order_id', $po->id)
            ->whereNotIn('status', ['DRAFT', 'CANCELLED', 'REVERSED'])
            ->pluck('id')
            ->all();

        $allGrnLines = !empty($activeGrnIds)
            ? GoodsReceiptItem::whereIn('goods_receipt_id', $activeGrnIds)->get()
            : collect();

        $bills = VendorBillHeader::with('lines')
            ->where('purchase_order_id', $po->id)
            ->whereNotIn('vendor_bill_status', ['VOIDED', 'CANCELLED', 'REVERSED'])
            ->get();

        $billedLines = collect();
        if ($overrideInvoiceLines !== null) {
            foreach ($overrideInvoiceLines as $ol) {
                $billedLines->push((object) [
                    'po_line_id' => $ol['po_line_id'] ?? null,
                    'sku' => $ol['sku'] ?? null,
                    'bill_quantity' => (float) ($ol['billed_qty'] ?? 0),
                    'bill_unit_price' => (float) ($ol['billed_unit_price'] ?? 0),
                ]);
            }
        } else {
            foreach ($bills as $b) {
                foreach ($b->lines as $bl) {
                    $billedLines->push($bl);
                }
            }
        }

        $itemsById = InventoryItem::whereIn('id', $billedLines->pluck('item_id')->filter()->all())
            ->pluck('sku', 'id');

        $lineComparisons = [];
        $hasQtyMismatch = false;
        $hasPriceVariance = false;
        $hasOverBilled = false;
        $anyBilled = $billedLines->isNotEmpty();

        foreach ($po->items as $poLine) {
            $poQty = round((float) $poLine->quantity, 4);
            $poPrice = round((float) $poLine->unit_price, 2);

            $matchingGrn = $allGrnLines->filter(fn ($gl) =>
                (int) $gl->purchase_order_item_id === (int) $poLine->id
                || ($gl->purchase_order_item_id === null && strcasecmp((string) $gl->sku, (string) $poLine->sku) === 0)
            );
            $grnAcceptedQty = round((float) $matchingGrn->sum(fn ($gl) => (float) ($gl->accepted_qty ?? $gl->received_qty)), 4);
            $grnRejectedQty = round((float) $matchingGrn->sum('rejected_qty'), 4);

            $matchingBills = $billedLines->filter(function ($bl) use ($poLine, $itemsById) {
                if (isset($bl->po_line_id) && (int) $bl->po_line_id === (int) $poLine->id) {
                    return true;
                }
                $billSku = $bl->sku ?? ($issetId = isset($bl->item_id) ? ($itemsById[$bl->item_id] ?? null) : null);
                if ($billSku && $poLine->sku && strcasecmp((string) $billSku, (string) $poLine->sku) === 0) {
                    return true;
                }
                return false;
            });

            $billedQty = round((float) $matchingBills->sum('bill_quantity'), 4);
            $billedAmount = round((float) $matchingBills->sum(fn ($bl) => (float) $bl->bill_quantity * (float) $bl->bill_unit_price), 2);
            $billedUnitPrice = $billedQty > 0 ? round($billedAmount / $billedQty, 2) : 0.0;

            $qtyVariance = round($billedQty - $grnAcceptedQty, 4);
            $priceVariance = $billedQty > 0 ? round($billedUnitPrice - $poPrice, 2) : 0.0;

            $lineStatus = 'MATCHED';
            if (!$anyBilled || $billedQty <= 0.0001) {
                $lineStatus = 'PENDING_BILL';
            } elseif ($billedQty > ($grnAcceptedQty + 0.0001) || $billedQty > ($poQty + 0.0001)) {
                $lineStatus = 'OVER_BILLED';
                $hasOverBilled = true;
            } elseif (abs($qtyVariance) > 0.0001) {
                $lineStatus = 'QTY_MISMATCH';
                $hasQtyMismatch = true;
            } elseif (abs($priceVariance) > 0.01) {
                $lineStatus = 'PRICE_VARIANCE';
                $hasPriceVariance = true;
            }

            $lineComparisons[] = [
                'po_line_id' => $poLine->id,
                'sku' => $poLine->sku,
                'item_name' => $poLine->item_name,
                'uom' => $poLine->uom,
                'po_qty' => $poQty,
                'po_unit_price' => $poPrice,
                'grn_accepted_qty' => $grnAcceptedQty,
                'grn_rejected_qty' => $grnRejectedQty,
                'billed_qty' => $billedQty,
                'billed_unit_price' => $billedUnitPrice,
                'qty_variance' => $qtyVariance,
                'price_variance' => $priceVariance,
                'line_status' => $lineStatus,
            ];
        }

        $overallStatus = !$anyBilled
            ? 'PENDING_BILL'
            : ($hasOverBilled
                ? 'OVER_BILLED'
                : ($hasQtyMismatch
                    ? 'QTY_MISMATCH'
                    : ($hasPriceVariance ? 'PRICE_VARIANCE' : 'MATCHED')));

        $grn->update(['three_way_match_status' => $overallStatus]);

        if ($overrideInvoiceLines === null && $bills->isNotEmpty()) {
            foreach ($bills as $b) {
                $b->update([
                    'bill_match_status' => $overallStatus === 'MATCHED' ? 'MATCHED' : 'VARIANCE',
                ]);
            }
        }

        return [
            'grn_id' => $grn->id,
            'grn_number' => $grn->grn_number,
            'po_number' => $po->po_number,
            'vendor_name' => $po->vendor_name,
            'match_status' => $overallStatus,
            'lines' => $lineComparisons,
            'vendor_bills' => $bills->map(fn ($b) => [
                'vendor_bill_id' => $b->vendor_bill_id,
                'vendor_bill_number' => $b->vendor_bill_number,
                'vendor_invoice_number' => $b->vendor_invoice_number,
                'bill_total_amount' => (float) $b->bill_total_amount,
                'status' => $b->vendor_bill_status,
            ])->values()->all(),
        ];
    }

    public function getMatchBoard(): array
    {
        return GoodsReceipt::query()
            ->withCount('items')
            ->whereNotIn('status', ['CANCELLED'])
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (GoodsReceipt $g) => [
                'id' => $g->id,
                'grn_number' => $g->grn_number,
                'po_number' => $g->po_number,
                'vendor_name' => $g->vendor_name,
                'delivery_location' => $g->delivery_location,
                'received_by' => $g->received_by,
                'items_count' => (int) ($g->items_count ?? 0),
                'status' => $g->status,
                'items_subtotal' => (float) $g->items_subtotal,
                'landed_cost_allocated_total' => (float) ($g->landed_cost_allocated_total ?? 0),
                'three_way_match_status' => $g->three_way_match_status ?: ($g->purchase_order_id ? 'PENDING_BILL' : 'DIRECT_NO_PO'),
                'gl_journal_number' => $g->gl_journal_number,
                'reversal_doc_no' => $g->reversal_doc_no,
                'received_at' => $g->received_at ? $g->received_at->toDateTimeString() : null,
            ])
            ->values()
            ->all();
    }
}

