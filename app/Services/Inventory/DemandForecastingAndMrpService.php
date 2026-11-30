<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\Branch;
use App\Models\Inventory\BillOfMaterials;
use App\Models\Inventory\BranchStockBalance;
use App\Models\Inventory\DemandForecastRun;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockLedger;
use App\Models\Inventory\VendorPriceList;
use App\Models\Purchase\ProcurementVendor;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderItem;
use App\Models\ReorderingRule;
use Carbon\Carbon;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class DemandForecastingAndMrpService
{
    /**
     * Statistical Safety Stock & Reorder Point:
     * SS = Z * sqrt(L * sigma_D^2 + D_bar^2 * sigma_L^2)
     * ROP = (D_bar * L) + SS
     */
    public function calculateSafetyStock(
        float $avgDailyDemand,
        float $demandStdDev,
        float $leadTimeDays,
        float $leadTimeStdDev = 0.0,
        float $zScore = 1.65
    ): array {
        $d = max(0.0, $avgDailyDemand);
        $sd = max(0.0, $demandStdDev);
        $l = max(0.0, $leadTimeDays);
        $sl = max(0.0, $leadTimeStdDev);
        $z = max(0.0, $zScore);

        $leadTimeDemand = round($d * $l, 4);
        $variance = ($l * ($sd * $sd)) + (($d * $d) * ($sl * $sl));
        $safetyStock = round($z * sqrt(max(0.0, $variance)), 4);
        $rop = round($leadTimeDemand + $safetyStock, 4);

        return [
            'safety_stock' => $safetyStock,
            'reorder_point' => $rop,
            'lead_time_demand' => $leadTimeDemand,
        ];
    }

    /**
     * Resolve ranked active multi-vendor quotes for an item + volume-break tier pricing.
     */
    public function resolveBestVendorQuote(string $sku, float $qty = 1.0, ?int $preferredVendorId = null): ?array
    {
        $cleanSku = strtolower(trim($sku));
        if ($cleanSku === '') {
            return null;
        }

        $today = now()->toDateString();
        $rows = VendorPriceList::query()
            ->whereRaw('LOWER(sku) = ?', [$cleanSku])
            ->where('is_active', true)
            ->orderBy('rank_priority')
            ->orderBy('unit_price')
            ->get()
            ->filter(function (VendorPriceList $vpl) use ($today) {
                if ($vpl->effective_from && $vpl->effective_from->toDateString() > $today) {
                    return false;
                }
                if ($vpl->effective_to && $vpl->effective_to->toDateString() < $today) {
                    return false;
                }
                return true;
            })
            ->values();

        if ($rows->isEmpty()) {
            return null;
        }

        $ranked = [];
        foreach ($rows as $row) {
            $eval = $this->evaluateTieredPrice($row, max(1.0, $qty));
            $ranked[] = [
                'id' => $row->id,
                'vendor_id' => $row->vendor_id,
                'vendor_code' => $row->vendor_code,
                'vendor_name' => $row->vendor_name,
                'uom' => $row->uom,
                'rank_priority' => (int) $row->rank_priority,
                'moq' => max(1.0, (float) $row->moq),
                'lead_time_days' => max(1, (int) $row->lead_time_days),
                'lead_time_std_days' => (float) ($row->lead_time_std_days ?? 0),
                'base_unit_price' => round((float) $row->unit_price, 4),
                'effective_unit_price' => $eval['unit_price'],
                'applied_tier_min_qty' => $eval['tier_min_qty'],
                'price_tiers' => $row->price_tiers ?? [],
            ];
        }

        $selected = $ranked[0];
        if ($preferredVendorId !== null) {
            foreach ($ranked as $candidate) {
                if ((int) $candidate['vendor_id'] === $preferredVendorId) {
                    $selected = $candidate;
                    break;
                }
            }
        }

        return array_merge($selected, ['ranked_vendors' => $ranked]);
    }

    /**
     * Save or update a Multi-Vendor Price List entry with volume-break price tiers.
     */
    public function saveVendorPriceList(array $payload): VendorPriceList
    {
        $vendor = !empty($payload['vendor_id'])
            ? ProcurementVendor::findOrFail((int) $payload['vendor_id'])
            : ProcurementVendor::where('vendor_code', trim((string) ($payload['vendor_code'] ?? '')))->firstOrFail();

        $item = !empty($payload['inventory_item_id'])
            ? InventoryItem::findOrFail((int) $payload['inventory_item_id'])
            : InventoryItem::whereRaw('LOWER(sku) = ?', [strtolower(trim((string) ($payload['sku'] ?? '')))])->firstOrFail();

        $uom = trim((string) ($payload['uom'] ?? $item->uom ?? 'PCS')) ?: 'PCS';

        $cleanTiers = [];
        if (!empty($payload['price_tiers']) && is_array($payload['price_tiers'])) {
            foreach ($payload['price_tiers'] as $tier) {
                $minQ = (float) ($tier['min_qty'] ?? 0);
                $price = (float) ($tier['unit_price'] ?? 0);
                if ($minQ > 0 && $price > 0) {
                    $cleanTiers[] = [
                        'min_qty' => round($minQ, 4),
                        'unit_price' => round($price, 4),
                    ];
                }
            }
            usort($cleanTiers, fn ($a, $b) => $a['min_qty'] <=> $b['min_qty']);
        }

        $attrs = [
            'vendor_id' => $vendor->id,
            'vendor_code' => $vendor->vendor_code,
            'vendor_name' => $vendor->trade_name ?: $vendor->legal_name,
            'inventory_item_id' => $item->id,
            'sku' => $item->sku,
            'uom' => $uom,
            'unit_price' => round((float) ($payload['unit_price'] ?? $item->cost_price ?? 0), 4),
            'price_tiers' => $cleanTiers ?: null,
            'currency_code' => strtoupper(trim((string) ($payload['currency_code'] ?? 'PHP'))),
            'moq' => max(1.0, round((float) ($payload['moq'] ?? 1), 4)),
            'lead_time_days' => max(1, (int) ($payload['lead_time_days'] ?? 3)),
            'lead_time_std_days' => max(0.0, round((float) ($payload['lead_time_std_days'] ?? 0), 2)),
            'rank_priority' => max(1, (int) ($payload['rank_priority'] ?? 1)),
            'effective_from' => !empty($payload['effective_from']) ? $payload['effective_from'] : null,
            'effective_to' => !empty($payload['effective_to']) ? $payload['effective_to'] : null,
            'is_active' => array_key_exists('is_active', $payload) ? (bool) $payload['is_active'] : true,
            'notes' => !empty($payload['notes']) ? trim((string) $payload['notes']) : null,
        ];

        if (!empty($payload['id'])) {
            $vpl = VendorPriceList::findOrFail((int) $payload['id']);
            $vpl->update($attrs);
            return $vpl->fresh();
        }

        return VendorPriceList::updateOrCreate(
            [
                'vendor_code' => $vendor->vendor_code,
                'sku' => $item->sku,
                'uom' => $uom,
            ],
            $attrs
        );
    }

    /**
     * Execute Historical Consumption Forecast & BOM Raw Material MRP Explosion.
     */
    public function runDemandForecastAndMrp(array $params, ?int $companyId, ?int $branchId, string $actor): array
    {
        $lookbackDays = max(14, min(365, (int) ($params['lookback_days'] ?? 90)));
        $horizonDays = max(7, min(180, (int) ($params['horizon_days'] ?? 30)));
        $seasonality = max(0.25, min(5.0, (float) ($params['seasonality_factor'] ?? 1.0)));
        $zScore = max(1.0, min(3.0, (float) ($params['service_level_z'] ?? 1.65)));

        $now = now();
        $cutoff = $now->copy()->subDays($lookbackDays)->startOfDay();

        $items = InventoryItem::query()
            ->where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('inventory_class')->orWhere('inventory_class', '!=', 'SERVICE');
            })
            ->orderBy('name')
            ->get();

        // Batch load ledger outbound daily buckets across lookback window
        $dailyBySku = [];
        $ledgerRows = StockLedger::query()
            ->where('quantity_change', '<', 0)
            ->where('created_at', '>=', $cutoff)
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->get(['sku', 'quantity_change', 'created_at']);

        foreach ($ledgerRows as $r) {
            $k = strtolower(trim((string) $r->sku));
            $day = Carbon::parse((string) $r->created_at)->toDateString();
            $dailyBySku[$k][$day] = ($dailyBySku[$k][$day] ?? 0.0) + abs((float) $r->quantity_change);
        }

        // Batch load ATP components per item
        $atpMap = $this->buildAtpMap($items->all(), $branchId);

        // Load active BOMs indexed by finished_item_id
        $bomsByFinishedId = BillOfMaterials::with('items.rawItem')
            ->where('is_active', true)
            ->get()
            ->keyBy('finished_item_id');

        $finishedForecast = [];
        $rawGrossDemand = []; // item_id => ['qty' => float, 'sources' => array]

        foreach ($items as $item) {
            $skuKey = strtolower(trim((string) $item->sku));
            $dayMap = $dailyBySku[$skuKey] ?? [];
            $totalConsumed = array_sum($dayMap);
            $hasBom = $bomsByFinishedId->has($item->id);

            if ($totalConsumed <= 0.0001 && !$hasBom) {
                continue;
            }

            $avgDaily = $totalConsumed / $lookbackDays;
            $sqSum = 0.0;
            foreach ($dayMap as $dayQty) {
                $diff = $dayQty - $avgDaily;
                $sqSum += ($diff * $diff);
            }
            $zeroDays = max(0, $lookbackDays - count($dayMap));
            if ($zeroDays > 0) {
                $sqSum += ($zeroDays * ($avgDaily * $avgDaily));
            }
            $dailyStd = sqrt($sqSum / $lookbackDays);

            $adjAvgDaily = round($avgDaily * $seasonality, 4);
            $adjStdDaily = round($dailyStd * $seasonality, 4);

            $baseQuote = $this->resolveBestVendorQuote($item->sku, 1.0);
            $leadTime = $baseQuote ? (float) $baseQuote['lead_time_days'] : 3.0;
            $leadStd = $baseQuote ? (float) $baseQuote['lead_time_std_days'] : 0.0;
            $moq = $baseQuote ? (float) $baseQuote['moq'] : 1.0;

            $ssData = $this->calculateSafetyStock($adjAvgDaily, $adjStdDaily, $leadTime, $leadStd, $zScore);
            $horizonDemand = round($adjAvgDaily * $horizonDays, 4);
            $atpInfo = $atpMap[$item->id] ?? ['atp' => 0.0, 'on_hand' => 0.0, 'incoming' => 0.0];
            $atp = (float) $atpInfo['atp'];

            $netReq = max(0.0, round(($horizonDemand + $ssData['safety_stock']) - $atp, 4));
            $suggestedOrderQty = $netReq > 0.0001
                ? round(ceil($netReq / max(1.0, $moq)) * max(1.0, $moq), 4)
                : 0.0;

            $finalQuote = $suggestedOrderQty > 0 ? $this->resolveBestVendorQuote($item->sku, $suggestedOrderQty) : $baseQuote;
            $effPrice = $finalQuote ? (float) $finalQuote['effective_unit_price'] : (float) $item->cost_price;

            $finishedForecast[] = [
                'inventory_item_id' => $item->id,
                'sku' => $item->sku,
                'item_name' => $item->name,
                'uom' => $item->uom ?: 'PCS',
                'total_lookback_consumed' => round($totalConsumed, 4),
                'avg_daily_demand' => $adjAvgDaily,
                'demand_std_dev' => $adjStdDaily,
                'lead_time_days' => (int) $leadTime,
                'safety_stock' => $ssData['safety_stock'],
                'reorder_point' => $ssData['reorder_point'],
                'horizon_demand' => $horizonDemand,
                'current_atp' => $atp,
                'net_requirement' => $netReq,
                'moq' => $moq,
                'suggested_order_qty' => $suggestedOrderQty,
                'preferred_vendor_id' => $finalQuote['vendor_id'] ?? null,
                'preferred_vendor_name' => $finalQuote['vendor_name'] ?? 'Unassigned Supplier',
                'unit_price' => round($effPrice, 4),
                'estimated_purchase_value' => round($suggestedOrderQty * $effPrice, 2),
                'has_bom' => $hasBom,
            ];

            // Explode active BOM raw materials when finished item has a net requirement
            if ($netReq > 0.0001 && $hasBom) {
                /** @var BillOfMaterials $bom */
                $bom = $bomsByFinishedId->get($item->id);
                $yield = max(0.0001, (float) $bom->yield_quantity);
                $scale = $netReq / $yield;
                foreach ($bom->items as $bLine) {
                    if (!$bLine->rawItem) {
                        continue;
                    }
                    $waste = 1.0 + (max(0.0, (float) $bLine->waste_percentage) / 100.0);
                    $compGross = round($scale * (float) $bLine->quantity * $waste, 4);
                    if ($compGross <= 0) {
                        continue;
                    }
                    $rawId = $bLine->rawItem->id;
                    if (!isset($rawGrossDemand[$rawId])) {
                        $rawGrossDemand[$rawId] = [
                            'item' => $bLine->rawItem,
                            'gross_qty' => 0.0,
                            'sources' => [],
                        ];
                    }
                    $rawGrossDemand[$rawId]['gross_qty'] = round($rawGrossDemand[$rawId]['gross_qty'] + $compGross, 4);
                    $rawGrossDemand[$rawId]['sources'][] = "{$item->sku} ({$bom->bom_code})";
                }
            }
        }

        // Net raw material gross demand against raw material ATP & vendor MOQ / tiers
        $mrpRawMaterials = [];
        $totalMrpVal = 0.0;
        $rawIds = array_keys($rawGrossDemand);
        if (!empty($rawIds)) {
            $rawAtp = $this->buildAtpMap(array_map(fn ($r) => $r['item'], $rawGrossDemand), $branchId);
            foreach ($rawGrossDemand as $rawId => $entry) {
                /** @var InventoryItem $rawItem */
                $rawItem = $entry['item'];
                $gross = $entry['gross_qty'];
                $atp = (float) ($rawAtp[$rawId]['atp'] ?? 0.0);
                $net = max(0.0, round($gross - $atp, 4));
                $baseQuote = $this->resolveBestVendorQuote($rawItem->sku, max(1.0, $net));
                $moq = $baseQuote ? (float) $baseQuote['moq'] : 1.0;
                $orderQty = $net > 0.0001 ? round(ceil($net / $moq) * $moq, 4) : 0.0;
                $tierQuote = $orderQty > 0 ? $this->resolveBestVendorQuote($rawItem->sku, $orderQty) : $baseQuote;
                $uPrice = $tierQuote ? (float) $tierQuote['effective_unit_price'] : (float) $rawItem->cost_price;
                $estVal = round($orderQty * $uPrice, 2);
                $totalMrpVal = round($totalMrpVal + $estVal, 2);

                $mrpRawMaterials[] = [
                    'inventory_item_id' => $rawItem->id,
                    'sku' => $rawItem->sku,
                    'item_name' => $rawItem->name,
                    'uom' => $rawItem->uom ?: 'PCS',
                    'gross_requirement' => $gross,
                    'current_atp' => $atp,
                    'net_requirement' => $net,
                    'moq' => $moq,
                    'suggested_order_qty' => $orderQty,
                    'preferred_vendor_id' => $tierQuote['vendor_id'] ?? null,
                    'preferred_vendor_name' => $tierQuote['vendor_name'] ?? 'Unassigned Supplier',
                    'unit_price' => round($uPrice, 4),
                    'applied_tier_min_qty' => $tierQuote['applied_tier_min_qty'] ?? null,
                    'estimated_purchase_value' => $estVal,
                    'sources' => array_values(array_unique($entry['sources'])),
                ];
            }
        }

        // Include direct non-BOM items' suggested purchase value too
        $directPoVal = array_sum(array_map(
            fn ($f) => $f['has_bom'] ? 0.0 : (float) $f['estimated_purchase_value'],
            $finishedForecast
        ));
        $grandPoVal = round($totalMrpVal + $directPoVal, 2);

        $run = DB::transaction(function () use (
            $companyId, $branchId, $lookbackDays, $horizonDays, $zScore,
            $seasonality, $finishedForecast, $mrpRawMaterials, $grandPoVal, $actor
        ) {
            $runNo = $this->generateNextRunNumber();
            return DemandForecastRun::create([
                'run_uuid' => (string) Str::uuid(),
                'run_number' => $runNo,
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'lookback_days' => $lookbackDays,
                'horizon_days' => $horizonDays,
                'service_level_z' => $zScore,
                'seasonality_factor' => $seasonality,
                'total_skus_analyzed' => count($finishedForecast),
                'total_suggested_purchase_value' => $grandPoVal,
                'bom_raw_materials_count' => count($mrpRawMaterials),
                'summary_json' => [
                    'finished_goods_count' => count($finishedForecast),
                    'mrp_raw_materials_count' => count($mrpRawMaterials),
                    'total_suggested_purchase_value' => $grandPoVal,
                ],
                'created_by' => $actor,
            ]);
        });

        return [
            'run' => $run,
            'summary' => [
                'run_number' => $run->run_number,
                'total_skus_analyzed' => count($finishedForecast),
                'bom_raw_materials_count' => count($mrpRawMaterials),
                'total_suggested_purchase_value' => $grandPoVal,
            ],
            'finished_goods_forecast' => $finishedForecast,
            'mrp_raw_material_requirements' => $mrpRawMaterials,
        ];
    }

    /**
     * Convert MRP / Forecast requirements into vendor-grouped Draft Purchase Orders using tiered VPL pricing.
     */
    public function convertMrpToDraftPos(array $mrpLines, ?int $companyId, ?int $branchId, string $actor): array
    {
        $validLines = array_values(array_filter($mrpLines, fn ($l) => (float) ($l['order_qty'] ?? $l['suggested_order_qty'] ?? 0) > 0));
        if (empty($validLines)) {
            throw new DomainException('Select at least one MRP requirement with quantity > 0 to generate a Draft PO.');
        }

        return DB::transaction(function () use ($validLines, $companyId, $branchId, $actor) {
            $groupedByVendor = [];
            foreach ($validLines as $row) {
                $item = !empty($row['inventory_item_id'])
                    ? InventoryItem::findOrFail((int) $row['inventory_item_id'])
                    : InventoryItem::whereRaw('LOWER(sku) = ?', [strtolower(trim((string) ($row['sku'] ?? '')))])->firstOrFail();

                $orderQty = round((float) ($row['order_qty'] ?? $row['suggested_order_qty']), 4);
                $prefVendorId = isset($row['vendor_id']) && $row['vendor_id'] !== '' ? (int) $row['vendor_id'] : null;
                $quote = $this->resolveBestVendorQuote($item->sku, $orderQty, $prefVendorId);

                $vendorId = $quote['vendor_id'] ?? $prefVendorId ?? 0;
                $groupedByVendor[$vendorId][] = [
                    'item' => $item,
                    'order_qty' => $orderQty,
                    'quote' => $quote,
                    'unit_price' => $quote ? (float) $quote['effective_unit_price'] : (float) $item->cost_price,
                ];
            }

            $branchName = $branchId ? Branch::where('branch_id', $branchId)->value('branch_name') : 'Central Warehouse';
            $createdPos = [];

            foreach ($groupedByVendor as $vendorId => $lines) {
                $vendor = $vendorId > 0 ? ProcurementVendor::find($vendorId) : null;
                if (!$vendor) {
                    $vendor = ProcurementVendor::where('is_active', true)->orderBy('id')->first();
                }

                $poNo = $this->generateNextMrpPoNumber();
                $subtotal = 0.0;
                foreach ($lines as $l) {
                    $subtotal = round($subtotal + ($l['order_qty'] * $l['unit_price']), 2);
                }

                $po = PurchaseOrder::create([
                    'po_number' => $poNo,
                    'po_type' => 'vendor',
                    'vendor_id' => $vendor?->vendor_code,
                    'vendor_name' => $vendor?->legal_name ?: 'Unassigned Supplier (Draft)',
                    'vendor_trade_name' => $vendor?->trade_name,
                    'order_date' => now()->toDateString(),
                    'expected_delivery' => now()->addDays((int) ($lines[0]['quote']['lead_time_days'] ?? 3))->toDateString(),
                    'delivery_location' => $branchName ?: 'Central Warehouse',
                    'special_notes' => 'Auto-generated from Phase 9 Demand Forecast / BOM MRP run.',
                    'status' => 'Draft',
                    'subtotal' => $subtotal,
                    'tax_amount' => 0,
                    'gross_total' => $subtotal,
                    'created_by_user' => $actor,
                ]);

                if ($companyId !== null || $branchId !== null) {
                    DB::table('purchase_order_header')->where('id', $po->id)->update([
                        'company_id' => $companyId,
                        'branch_id' => $branchId,
                    ]);
                }

                foreach ($lines as $l) {
                    /** @var InventoryItem $it */
                    $it = $l['item'];
                    $lineTotal = round($l['order_qty'] * $l['unit_price'], 2);
                    PurchaseOrderItem::create([
                        'purchase_order_id' => $po->id,
                        'sku' => $it->sku,
                        'item_name' => $it->name,
                        'specs' => 'MRP Requirement (Tiered Price: ' . round($l['unit_price'], 2) . ')',
                        'uom' => $it->uom ?: 'PCS',
                        'quantity' => $l['order_qty'],
                        'unit_price' => round($l['unit_price'], 2),
                        'total_amount' => $lineTotal,
                        'received_quantity' => 0,
                        'rejected_quantity' => 0,
                        'status' => 'PENDING',
                    ]);
                }

                $createdPos[] = $po->fresh('items');
            }

            return $createdPos;
        });
    }

    /**
     * Push computed statistical safety stock & reorder points into active ReorderingRule rows.
     */
    public function applySafetyStockToRules(array $items, ?int $branchId): int
    {
        $updated = 0;
        foreach ($items as $entry) {
            $itemId = (int) ($entry['inventory_item_id'] ?? 0);
            if ($itemId <= 0) {
                continue;
            }
            $rules = ReorderingRule::where('product_id', $itemId)
                ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
                ->get();

            foreach ($rules as $rule) {
                $rop = round((float) ($entry['reorder_point'] ?? $rule->min_stock), 2);
                $ss = round((float) ($entry['safety_stock'] ?? $rule->safety_buffer), 2);
                $horizon = round((float) ($entry['horizon_demand'] ?? 0), 2);

                $rule->update([
                    'safety_buffer' => $ss,
                    'min_stock' => $rop,
                    'reorder_point' => $rop,
                    'max_stock' => max((float) $rule->max_stock, round($rop + $horizon, 2)),
                    'last_evaluated_at' => now(),
                ]);
                $updated++;
            }
        }

        return $updated;
    }

    private function evaluateTieredPrice(VendorPriceList $vpl, float $qty): array
    {
        $unitPrice = round((float) $vpl->unit_price, 4);
        $appliedMinQty = null;

        if (is_array($vpl->price_tiers)) {
            $tiers = $vpl->price_tiers;
            usort($tiers, fn ($a, $b) => (float) ($a['min_qty'] ?? 0) <=> (float) ($b['min_qty'] ?? 0));
            foreach ($tiers as $t) {
                $minQ = (float) ($t['min_qty'] ?? 0);
                $tPrice = (float) ($t['unit_price'] ?? 0);
                if ($minQ > 0 && $tPrice > 0 && $qty >= $minQ) {
                    $unitPrice = round($tPrice, 4);
                    $appliedMinQty = $minQ;
                }
            }
        }

        return [
            'unit_price' => $unitPrice,
            'tier_min_qty' => $appliedMinQty,
        ];
    }

    private function buildAtpMap(array $items, ?int $branchId): array
    {
        $ids = array_values(array_unique(array_map(fn ($i) => (int) $i->id, $items)));
        $skus = array_values(array_unique(array_map(fn ($i) => (string) $i->sku, $items)));
        if (empty($ids)) {
            return [];
        }

        $balById = [];
        if ($branchId !== null) {
            foreach (BranchStockBalance::where('branch_id', $branchId)->whereIn('inventory_item_id', $ids)->get() as $b) {
                $balById[$b->inventory_item_id] = [
                    'on_hand' => (float) $b->on_hand_qty,
                    'quarantined' => (float) ($b->quarantined_qty ?? 0),
                    'reserved' => (float) $b->reserved_qty,
                    'in_transit' => (float) $b->in_transit_in_qty,
                ];
            }
        } else {
            $rows = BranchStockBalance::whereIn('inventory_item_id', $ids)
                ->selectRaw('inventory_item_id, SUM(on_hand_qty) as oh, SUM(quarantined_qty) as q, SUM(reserved_qty) as r, SUM(in_transit_in_qty) as tr')
                ->groupBy('inventory_item_id')
                ->get();
            foreach ($rows as $b) {
                $balById[(int) $b->inventory_item_id] = [
                    'on_hand' => (float) $b->oh,
                    'quarantined' => (float) $b->q,
                    'reserved' => (float) $b->r,
                    'in_transit' => (float) $b->tr,
                ];
            }
        }

        $openPoBySku = [];
        if (Schema::hasTable('purchase_order_lines') && Schema::hasTable('purchase_order_header') && !empty($skus)) {
            $poRows = DB::table('purchase_order_lines as pol')
                ->join('purchase_order_header as poh', 'poh.id', '=', 'pol.purchase_order_id')
                ->whereIn('pol.sku', $skus)
                ->whereNotIn('poh.status', ['Received', 'Completed', 'Cancelled', 'Rejected', 'Closed'])
                ->selectRaw('pol.sku, SUM(CASE WHEN pol.quantity > COALESCE(pol.received_quantity, 0) THEN pol.quantity - COALESCE(pol.received_quantity, 0) ELSE 0 END) as qty')
                ->groupBy('pol.sku')
                ->get();
            foreach ($poRows as $r) {
                $openPoBySku[strtolower((string) $r->sku)] = (float) $r->qty;
            }
        }

        $openOutBySku = [];
        if (Schema::hasTable('stock_out_lines') && Schema::hasTable('stock_out_header') && !empty($skus)) {
            $outRows = DB::table('stock_out_lines as sol')
                ->join('stock_out_header as soh', 'soh.id', '=', 'sol.stock_out_order_id')
                ->whereIn('sol.sku', $skus)
                ->whereIn('soh.status', ['DRAFT', 'PICKING', 'PACKED'])
                ->when($branchId !== null, fn ($q) => $q->where('soh.branch_id', $branchId))
                ->selectRaw('sol.sku, SUM(CASE WHEN sol.requested_qty > COALESCE(sol.packed_qty, 0) THEN sol.requested_qty - COALESCE(sol.packed_qty, 0) ELSE 0 END) as qty')
                ->groupBy('sol.sku')
                ->get();
            foreach ($outRows as $r) {
                $openOutBySku[strtolower((string) $r->sku)] = (float) $r->qty;
            }
        }

        $map = [];
        foreach ($items as $it) {
            $b = $balById[$it->id] ?? null;
            $onHand = $b !== null ? $b['on_hand'] : (float) $it->current_stock;
            $quarantined = $b !== null ? $b['quarantined'] : 0.0;
            $reserved = $b !== null ? $b['reserved'] : 0.0;
            $inTransit = $b !== null ? $b['in_transit'] : 0.0;
            $incomingPo = $openPoBySku[strtolower((string) $it->sku)] ?? 0.0;
            $openOut = $openOutBySku[strtolower((string) $it->sku)] ?? 0.0;

            $available = max(0.0, round($onHand - $quarantined - $reserved, 4));
            $atp = max(0.0, round($available + $incomingPo + $inTransit - $openOut, 4));

            $map[$it->id] = [
                'on_hand' => $onHand,
                'quarantined' => $quarantined,
                'reserved' => $reserved,
                'incoming' => round($incomingPo + $inTransit, 4),
                'future_demand' => $openOut,
                'atp' => $atp,
            ];
        }

        return $map;
    }

    private function generateNextRunNumber(): string
    {
        $year = now()->format('Y');
        $prefix = "MRP-{$year}-";
        $last = DemandForecastRun::query()
            ->where('run_number', 'like', $prefix . '%')
            ->lockForUpdate()
            ->orderByDesc('run_number')
            ->value('run_number');
        $seq = 1;
        if ($last && preg_match('/^MRP-\d{4}-(\d+)$/', (string) $last, $m)) {
            $seq = ((int) $m[1]) + 1;
        }
        return sprintf('%s%04d', $prefix, $seq);
    }

    private function generateNextMrpPoNumber(): string
    {
        $year = now()->format('Y');
        $prefix = "PO-MRP-{$year}-";
        $last = PurchaseOrder::query()
            ->where('po_number', 'like', $prefix . '%')
            ->lockForUpdate()
            ->orderByDesc('po_number')
            ->value('po_number');
        $seq = 1;
        if ($last && preg_match('/^PO-MRP-\d{4}-(\d+)$/', (string) $last, $m)) {
            $seq = ((int) $m[1]) + 1;
        }
        return sprintf('%s%04d', $prefix, $seq);
    }
}

