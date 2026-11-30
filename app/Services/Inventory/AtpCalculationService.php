<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\Inventory\BranchStockBalance;
use App\Models\Inventory\InventoryItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AtpCalculationService
{
    /**
     * Compute 6 real-time stock status buckets + ATP per item:
     * 1. physical_on_hand
     * 2. quarantined_qty
     * 3. reserved_qty
     * 4. available_qty = max(0, physical_on_hand - quarantined_qty - reserved_qty)
     * 5. in_transit_qty + on_order_qty (incoming supply)
     * 6. atp_qty = available_qty + in_transit_qty + on_order_qty - future_demand_qty
     *
     * @param  array<int, int>  $itemIds
     * @return array<int, array<string, float>>
     */
    public function getSixBucketStockMap(array $itemIds = [], ?int $branchId = null): array
    {
        $items = InventoryItem::query()
            ->when(!empty($itemIds), fn ($q) => $q->whereIn('id', array_map('intval', $itemIds)))
            ->get(['id', 'sku', 'current_stock']);

        if ($items->isEmpty()) {
            return [];
        }

        $targetIds = $items->pluck('id')->map(fn ($id) => (int) $id)->all();
        $skuToId = $items->mapWithKeys(fn ($i) => [strtoupper((string) $i->sku) => (int) $i->id])->all();

        // 1. Branch Stock Balances
        $balRows = BranchStockBalance::query()
            ->whereIn('inventory_item_id', $targetIds)
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->get()
            ->groupBy('inventory_item_id');

        // 2. Open PO incoming supply
        $poSupplyByItemId = [];
        if (Schema::hasTable('purchase_order_lines') && Schema::hasTable('purchase_order_header')) {
            $poRows = DB::table('purchase_order_lines as pol')
                ->join('purchase_order_header as poh', 'poh.id', '=', 'pol.purchase_order_id')
                ->whereIn('poh.status', ['draft', 'pending', 'approved', 'issued', 'partial', 'APPROVED', 'ISSUED', 'PARTIAL'])
                ->selectRaw('UPPER(pol.sku) as sku_upper, SUM(CASE WHEN pol.quantity > COALESCE(pol.received_quantity, 0) THEN pol.quantity - COALESCE(pol.received_quantity, 0) ELSE 0 END) as open_qty')
                ->groupBy(DB::raw('UPPER(pol.sku)'))
                ->get();
            foreach ($poRows as $row) {
                $iid = $skuToId[(string) $row->sku_upper] ?? null;
                if ($iid !== null) {
                    $poSupplyByItemId[$iid] = (float) $row->open_qty;
                }
            }
        }

        // 3. Open Outbound Future Demand (unshipped Stock Out requests)
        $futureDemandByItemId = [];
        if (Schema::hasTable('stock_out_lines') && Schema::hasTable('stock_out_header')) {
            $soRows = DB::table('stock_out_lines as sol')
                ->join('stock_out_header as soh', 'soh.id', '=', 'sol.stock_out_order_id')
                ->whereIn('sol.inventory_item_id', $targetIds)
                ->whereIn('soh.status', ['DRAFT', 'PENDING_APPROVAL', 'APPROVED', 'PICKING', 'PACKED'])
                ->when($branchId !== null, fn ($q) => $q->where('soh.branch_id', $branchId))
                ->selectRaw('sol.inventory_item_id, SUM(sol.requested_qty) as demand_qty')
                ->groupBy('sol.inventory_item_id')
                ->get();
            foreach ($soRows as $row) {
                $futureDemandByItemId[(int) $row->inventory_item_id] = (float) $row->demand_qty;
            }
        }

        $map = [];
        foreach ($items as $item) {
            $id = (int) $item->id;
            $branches = $balRows->get($id);

            $physicalOnHand = $branches && $branches->isNotEmpty()
                ? (float) $branches->sum('on_hand_qty')
                : (float) $item->current_stock;
            $quarantined = $branches ? (float) $branches->sum('quarantined_qty') : 0.0;
            $reserved = $branches ? (float) $branches->sum('reserved_qty') : 0.0;
            $inTransit = $branches ? (float) $branches->sum('in_transit_in_qty') : 0.0;
            $branchOnOrder = $branches ? (float) $branches->sum('on_order_qty') : 0.0;
            $onOrder = max($branchOnOrder, (float) ($poSupplyByItemId[$id] ?? 0.0));
            $futureDemand = (float) ($futureDemandByItemId[$id] ?? 0.0);

            $available = max(0.0, round($physicalOnHand - $quarantined - $reserved, 4));
            $atp = round($available + $inTransit + $onOrder - $futureDemand, 4);

            $map[$id] = [
                'physical_on_hand' => round($physicalOnHand, 4),
                'quarantined_qty' => round($quarantined, 4),
                'reserved_qty' => round($reserved, 4),
                'available_qty' => $available,
                'in_transit_qty' => round($inTransit, 4),
                'on_order_qty' => round($onOrder, 4),
                'future_demand_qty' => round($futureDemand, 4),
                'atp_qty' => $atp,
            ];
        }

        return $map;
    }
}

