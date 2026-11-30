<?php

namespace App\Services;

use App\Models\Purchase\PurchaseOrder;
use App\Models\ReorderingRule;
use App\Services\Inventory\DemandForecastingAndMrpService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ReplenishmentEngine
{
    /**
     * Run replenishment simulation across active rules
     *
     * @param array $ruleIds
     * @param int|null $branchId
     * @return array
     */
    public function simulateRules(array $ruleIds = [], ?int $branchId = null): array
    {
        $query = ReorderingRule::query()->where('is_active', true);

        if (!empty($ruleIds)) {
            $query->whereIn('id', $ruleIds);
        }

        if ($branchId) {
            $query->where('branch_id', $branchId);
        }

        $rules = $query->orderBy('branch_name')->orderBy('product_name')->get();

        $simulationResults = [];
        $summary = [
            'total_rules' => $rules->count(),
            'triggered_count' => 0,
            'critical_count' => 0,
            'healthy_count' => 0,
            'total_suggested_po_value' => 0.00,
            'total_suggested_transfer_units' => 0.00,
        ];

        $hasPoTables = Schema::hasTable('purchase_order_lines') && Schema::hasTable('purchase_order_header');
        $hasTransferTables = Schema::hasTable('stock_transfer_lines') && Schema::hasTable('stock_transfer_header');
        $hasStockOutTables = Schema::hasTable('stock_out_lines') && Schema::hasTable('stock_out_header');
        $hasBranchBalances = Schema::hasTable('branch_stock_balances') && DB::table('branch_stock_balances')->exists();
        $mrpService = app(DemandForecastingAndMrpService::class);

        foreach ($rules as $rule) {
            $item = DB::table('item_master')->where('id', $rule->product_id)->first();
            $costPrice = $item ? (float) $item->cost_price : 45.00;
            $physicalStock = $item ? (float) $item->current_stock : 0.00;

            $branchBal = $hasBranchBalances && $rule->branch_id
                ? DB::table('branch_stock_balances')
                    ->where('branch_id', $rule->branch_id)
                    ->where('inventory_item_id', $rule->product_id)
                    ->first()
                : null;

            $onHand = $branchBal
                ? (float) $branchBal->on_hand_qty
                : ($hasBranchBalances ? 0.00 : $physicalStock);
            $quarantined = $branchBal ? (float) ($branchBal->quarantined_qty ?? 0) : 0.00;
            $committed = $branchBal ? (float) $branchBal->reserved_qty : 0.00;

            // Calculate remaining in-transit POs scoped to this branch (or unallocated)
            $inTransitPOs = 0.00;
            if ($hasPoTables) {
                $inTransitPOs = (float) DB::table('purchase_order_lines as pol')
                    ->join('purchase_order_header as poh', 'poh.id', '=', 'pol.purchase_order_id')
                    ->where('pol.sku', $rule->product_sku)
                    ->whereIn('pol.status', ['draft', 'pending', 'approved', 'issued'])
                    ->where(function ($q) use ($rule) {
                        $q->where('poh.delivery_location', $rule->branch_name)
                          ->orWhereNull('poh.delivery_location')
                          ->orWhere('poh.delivery_location', '');
                    })
                    ->selectRaw('COALESCE(SUM(CASE WHEN pol.quantity > COALESCE(pol.received_quantity, 0) THEN pol.quantity - COALESCE(pol.received_quantity, 0) ELSE 0 END), 0) as qty')
                    ->value('qty');
            }

            // Calculate pending in-transit Commissary Transfers destined for this branch
            $inTransitTransfers = 0.00;
            if ($hasTransferTables) {
                $inTransitTransfers = (float) DB::table('stock_transfer_lines as stl')
                    ->join('stock_transfer_header as sth', 'sth.id', '=', 'stl.internal_transfer_id')
                    ->where('stl.sku', $rule->product_sku)
                    ->where('sth.destination_branch_id', $rule->branch_id)
                    ->whereIn('sth.status', ['DRAFT', 'PENDING', 'APPROVED', 'IN_TRANSIT'])
                    ->selectRaw('COALESCE(SUM(CASE WHEN stl.requested_qty > COALESCE(stl.received_qty, 0) THEN stl.requested_qty - COALESCE(stl.received_qty, 0) ELSE 0 END), 0) as qty')
                    ->value('qty');
            }

            // Open future outbound demand
            $futureDemand = 0.00;
            if ($hasStockOutTables) {
                $futureDemand = (float) DB::table('stock_out_lines as sol')
                    ->join('stock_out_header as soh', 'soh.id', '=', 'sol.stock_out_order_id')
                    ->where('sol.sku', $rule->product_sku)
                    ->when($rule->branch_id, fn ($q) => $q->where('soh.branch_id', $rule->branch_id))
                    ->whereIn('soh.status', ['DRAFT', 'PICKING', 'PACKED'])
                    ->selectRaw('COALESCE(SUM(CASE WHEN sol.requested_qty > COALESCE(sol.packed_qty, 0) THEN sol.requested_qty - COALESCE(sol.packed_qty, 0) ELSE 0 END), 0) as qty')
                    ->value('qty');
            }

            $inTransit = round($inTransitPOs + $inTransitTransfers, 2);

            // Nettable Available = On-Hand - Quarantined - Reserved; ATP = Nettable + Incoming - Future Demand
            $netAvailable = max(0.00, round(($onHand - $quarantined - $committed) + $inTransit - $futureDemand, 4));
            $minStock = (float) $rule->min_stock;
            $maxStock = (float) $rule->max_stock;
            $moq = max(1.0, (float) $rule->moq);

            $isTriggered = ($netAvailable <= $minStock);
            $orderQty = 0.00;
            $status = 'HEALTHY_PAR';

            if ($netAvailable <= ($rule->safety_buffer ?: ($minStock * 0.3))) {
                $status = 'CRITICAL_UNDER_PAR';
            } elseif ($netAvailable <= $minStock) {
                $status = 'WARNING_LOW';
            } elseif ($netAvailable >= ($maxStock * 1.25)) {
                $status = 'OVERSTOCKED';
            }

            $vplQuote = null;
            $effectiveUnitCost = $costPrice;
            if ($isTriggered) {
                $deficit = max(0.00, $maxStock - $netAvailable);
                $vplPreview = $mrpService->resolveBestVendorQuote((string) $rule->product_sku, max(1.0, $deficit), $rule->preferred_vendor_id);
                if ($vplPreview && $rule->moq <= 1) {
                    $moq = max(1.0, (float) $vplPreview['moq']);
                }
                $orderQty = ceil($deficit / $moq) * $moq;
                $vplQuote = $mrpService->resolveBestVendorQuote((string) $rule->product_sku, max(1.0, $orderQty), $rule->preferred_vendor_id);
                if ($vplQuote) {
                    $effectiveUnitCost = (float) $vplQuote['effective_unit_price'];
                }

                $summary['triggered_count']++;

                if ($status === 'CRITICAL_UNDER_PAR') {
                    $summary['critical_count']++;
                }

                $estCost = round($orderQty * $effectiveUnitCost, 2);

                if ($rule->action_route === 'purchase_order') {
                    $summary['total_suggested_po_value'] += $estCost;
                } else {
                    $summary['total_suggested_transfer_units'] += $orderQty;
                }
            } else {
                $summary['healthy_count']++;
                $estCost = 0.00;
            }

            $simulationResults[] = [
                'rule_id' => $rule->id,
                'rule_code' => $rule->rule_code,
                'branch_id' => $rule->branch_id,
                'branch_name' => $rule->branch_name,
                'product_id' => $rule->product_id,
                'product_sku' => $rule->product_sku,
                'product_name' => $rule->product_name,
                'category' => $rule->category,
                'uom' => $rule->uom,
                'unit_cost' => $effectiveUnitCost,
                'tiered_unit_price' => $vplQuote['effective_unit_price'] ?? $effectiveUnitCost,
                'ranked_vendor_name' => $vplQuote['vendor_name'] ?? ($rule->preferred_vendor_name ?: 'Direct Supply'),
                'lead_time_days' => $vplQuote['lead_time_days'] ?? ($rule->lead_time_days ?: 3),
                'strategy' => $rule->strategy,
                'strategy_label' => $rule->strategy_label,
                'min_stock' => $minStock,
                'max_stock' => $maxStock,
                'safety_buffer' => (float) ($rule->safety_buffer ?: round($minStock * 0.3, 2)),
                'moq' => $moq,
                'on_hand' => $onHand,
                'quarantined' => $quarantined,
                'in_transit' => $inTransit,
                'committed' => $committed,
                'future_demand' => $futureDemand,
                'atp' => $netAvailable,
                'net_available' => $netAvailable,
                'is_triggered' => $isTriggered,
                'suggested_order_qty' => $orderQty,
                'estimated_cost' => $estCost,
                'status' => $status,
                'action_route' => $rule->action_route,
                'action_route_label' => $rule->action_route_label,
                'preferred_vendor_id' => $vplQuote['vendor_id'] ?? $rule->preferred_vendor_id,
                'preferred_vendor_name' => $vplQuote['vendor_name'] ?? ($rule->preferred_vendor_name ?: 'Direct Supply'),
                'source_warehouse_id' => $rule->source_warehouse_id,
                'source_warehouse_name' => $rule->source_warehouse_name ?: 'Central Hub',
                'target_warehouse_id' => $rule->target_warehouse_id,
                'auto_generate_draft' => (bool) $rule->auto_generate_draft,
            ];
        }

        return [
            'summary' => $summary,
            'items' => $simulationResults,
            'simulated_at' => now()->format('M d, Y • h:i A'),
        ];
    }

    /**
     * Batch generate draft Purchase Orders and Internal Transfers
     *
     * @param array $ruleIds
     * @param string $performedBy
     * @param array $options Optional keys: combine_into_single_po (bool), target_vendor_id (?int), custom_quantities (array<rule_id, qty>)
     * @return array
     */
    public function batchGenerateDrafts(array $ruleIds, string $performedBy = 'System Replenishment Engine', array $options = []): array
    {
        $simulation = $this->simulateRules($ruleIds);
        $customQuantities = is_array($options['custom_quantities'] ?? null) ? $options['custom_quantities'] : [];
        $customUoms = is_array($options['custom_uoms'] ?? null) ? $options['custom_uoms'] : [];
        $combineIntoSinglePo = !empty($options['combine_into_single_po']);
        $targetVendorId = !empty($options['target_vendor_id']) ? (int) $options['target_vendor_id'] : null;

        $triggeredItems = [];
        foreach ($simulation['items'] as $item) {
            $ruleKey = (string) $item['rule_id'];
            $overrideUom = $customUoms[$item['rule_id']] ?? $customUoms[$ruleKey] ?? null;
            if (is_string($overrideUom) && trim($overrideUom) !== '') {
                $item['uom'] = strtoupper(trim($overrideUom));
            }

            $overrideQty = null;
            if (array_key_exists($item['rule_id'], $customQuantities)) {
                $overrideQty = (float) $customQuantities[$item['rule_id']];
            } elseif (array_key_exists($ruleKey, $customQuantities)) {
                $overrideQty = (float) $customQuantities[$ruleKey];
            }

            if ($overrideQty !== null && $overrideQty > 0) {
                $item['suggested_order_qty'] = round($overrideQty, 2);
                $item['estimated_cost'] = round($item['suggested_order_qty'] * (float) $item['unit_cost'], 2);
                $triggeredItems[] = $item;
            } elseif ($item['is_triggered'] && $item['suggested_order_qty'] > 0) {
                $triggeredItems[] = $item;
            }
        }

        if (empty($triggeredItems)) {
            return [
                'success' => false,
                'message' => 'No replenishment deficit found among selected rules. All stock levels are within par boundaries.',
                'created_purchase_orders' => [],
                'created_transfers' => [],
            ];
        }

        $createdPOs = [];
        $createdTransfers = [];
        $now = now();

        DB::beginTransaction();
        try {
            // Group PO items by vendor (or consolidate into 1 PO when requested)
            $poGroups = [];
            $transferGroups = [];

            foreach ($triggeredItems as $item) {
                if ($item['action_route'] === 'purchase_order') {
                    $vendorId = $targetVendorId ?: ($item['preferred_vendor_id'] ?: 1);
                    if ($combineIntoSinglePo) {
                        $poGroups['__SINGLE_PO__'][] = $item;
                    } else {
                        $poGroups[$vendorId][] = $item;
                    }
                } else {
                    $sourceWh = $item['source_warehouse_id'] ?: 'WH-CENTRAL';
                    $branchId = $item['branch_id'];
                    $transferGroups["{$sourceWh}_{$branchId}"][] = $item;
                }
            }

            $year = date('Y');
            $poPrefix = "PO-{$year}-";
            $latestPo = PurchaseOrder::where('po_number', 'like', "{$poPrefix}%")
                ->lockForUpdate()
                ->orderByDesc('id')
                ->first();
            $nextSeq = 1;
            if ($latestPo && preg_match('/-(\d+)$/', (string) $latestPo->po_number, $m)) {
                $nextSeq = ((int) $m[1]) + 1;
            } else {
                $nextSeq = PurchaseOrder::whereYear('created_at', $year)->count() + 1;
            }

            // Create Draft Purchase Orders using canonical PO-YYYY-NNNN sequence & Draft PO lifecycle status
            foreach ($poGroups as $groupKey => $lines) {
                $vendorId = $groupKey === '__SINGLE_PO__'
                    ? ($targetVendorId ?: ($lines[0]['preferred_vendor_id'] ?: 1))
                    : (int) $groupKey;

                $vendor = DB::table('vendor_master')->where('id', $vendorId)->first();
                $vendorName = $vendor ? $vendor->legal_name : ($lines[0]['preferred_vendor_name'] ?? 'Direct Vendor');

                do {
                    $poNumber = sprintf('%s%04d', $poPrefix, $nextSeq++);
                } while (PurchaseOrder::where('po_number', $poNumber)->exists());

                $subtotal = 0.00;
                $maxLeadTime = 3;
                $branches = [];
                foreach ($lines as $line) {
                    $subtotal += ($line['suggested_order_qty'] * $line['unit_cost']);
                    $maxLeadTime = max($maxLeadTime, (int) ($line['lead_time_days'] ?? 3));
                    if (!empty($line['branch_name'])) {
                        $branches[$line['branch_name']] = true;
                    }
                }
                $taxAmount = round($subtotal * 0.12, 2);
                $grossTotal = round($subtotal + $taxAmount, 2);
                $branchSummary = implode(', ', array_keys($branches)) ?: ($lines[0]['branch_name'] ?? 'Central Commissary');
                $poNotes = $combineIntoSinglePo && count($lines) > 1
                    ? "Consolidated Draft PO combining " . count($lines) . " replenishment items ({$branchSummary}) — requires review & approval in Purchase Orders."
                    : "Automated draft generated by Reordering Rules Engine for {$branchSummary} — requires review & approval in Purchase Orders.";

                $poId = DB::table('purchase_order_header')->insertGetId([
                    'po_number' => $poNumber,
                    'po_type' => 'automated_replenishment',
                    'rfq_reference' => 'AUTO-PAR-TRIGGER',
                    'vendor_id' => $vendorId,
                    'vendor_name' => $vendorName,
                    'vendor_trade_name' => $vendor ? ($vendor->trade_name ?: $vendor->legal_name) : $vendorName,
                    'vendor_contact_person' => $vendor->contact_person ?? null,
                    'vendor_phone' => $vendor->phone ?? null,
                    'vendor_email' => $vendor->email ?? null,
                    'vendor_address' => $vendor->address ?? null,
                    'order_date' => $now->toDateString(),
                    'expected_delivery' => $now->copy()->addDays($maxLeadTime)->toDateString(),
                    'delivery_location' => $lines[0]['branch_name'] ?? 'Central Commissary - Receiving Dock 1',
                    'special_notes' => $poNotes,
                    'payment_status' => 'Unpaid / Credit',
                    'payment_method' => 'Trade Credit (Net 30/15)',
                    'amount_paid' => 0.00,
                    'balance_due' => $grossTotal,
                    'status' => 'Draft PO',
                    'subtotal' => round($subtotal, 2),
                    'tax_amount' => $taxAmount,
                    'gross_total' => $grossTotal,
                    'created_by_user' => $performedBy,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                foreach ($lines as $line) {
                    DB::table('purchase_order_lines')->insert([
                        'purchase_order_id' => $poId,
                        'sku' => $line['product_sku'],
                        'item_name' => $line['product_name'],
                        'specs' => "Par Deficit ({$line['branch_name']}): Ordered {$line['suggested_order_qty']} {$line['uom']} (MOQ: {$line['moq']})",
                        'category' => $line['category'] ?? 'Raw Ingredients',
                        'uom' => $line['uom'],
                        'quantity' => $line['suggested_order_qty'],
                        'unit_price' => $line['unit_cost'],
                        'total_amount' => round($line['suggested_order_qty'] * $line['unit_cost'], 2),
                        'received_quantity' => 0.00,
                        'status' => 'PENDING',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    // Update rule audit
                    DB::table('reordering_rules')->where('id', $line['rule_id'])->update([
                        'last_triggered_at' => $now,
                        'last_order_qty' => $line['suggested_order_qty'],
                        'last_evaluated_at' => $now,
                    ]);
                }

                $createdPOs[] = [
                    'po_id' => $poId,
                    'po_number' => $poNumber,
                    'status' => 'Draft PO',
                    'vendor_name' => $vendorName,
                    'branch_name' => $branchSummary,
                    'items_count' => count($lines),
                    'gross_total' => $grossTotal,
                ];
            }

            // Create Internal Transfers
            foreach ($transferGroups as $groupKey => $lines) {
                $transferNumber = 'TRF-AUTO-' . strtoupper(substr(uniqid(), -6));
                $destBranchId = (int) $lines[0]['branch_id'];
                $destBranch = DB::table('branches')->where('branch_id', $destBranchId)->first();
                $sourceBranch = ($destBranch && $destBranch->default_source_branch_id)
                    ? DB::table('branches')->where('branch_id', $destBranch->default_source_branch_id)->first()
                    : DB::table('branches')
                        ->where('branch_is_active', true)
                        ->where('branch_id', '!=', $destBranchId)
                        ->where('can_supply_branches', true)
                        ->orderByRaw("CASE WHEN branch_role = 'CENTRAL_COMMISSARY' THEN 0 ELSE 1 END")
                        ->orderBy('branch_id')
                        ->first();

                $sourceLocation = $sourceBranch?->branch_name ?? ($lines[0]['source_warehouse_name'] ?? 'Central Commissary');
                $destinationLocation = $lines[0]['branch_name'];
                $totalUnits = array_sum(array_column($lines, 'suggested_order_qty'));
                $totalValuation = 0.00;

                foreach ($lines as $line) {
                    $totalValuation += ($line['suggested_order_qty'] * $line['unit_cost']);
                }

                $transferId = DB::table('stock_transfer_header')->insertGetId([
                    'company_id' => $destBranch?->company_id,
                    'transfer_number' => $transferNumber,
                    'transfer_type' => 'COMMISSARY_REPLENISHMENT',
                    'status' => 'DRAFT',
                    'priority' => 'HIGH',
                    'source_location' => $sourceLocation,
                    'source_branch_id' => $sourceBranch?->branch_id,
                    'destination_location' => $destinationLocation,
                    'destination_branch_id' => $destBranchId,
                    'requisition_reference' => 'AUTO-PAR-PUSH',
                    'reason_code' => 'REORDER_POINT_BREACH',
                    'requested_by' => $performedBy,
                    'total_items_count' => count($lines),
                    'total_requested_qty' => $totalUnits,
                    'total_transferred_qty' => 0.00,
                    'total_received_qty' => 0.00,
                    'total_valuation' => $totalValuation,
                    'notes' => 'Auto-generated draft transfer requisition triggered by branch par-level deficit.',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                foreach ($lines as $line) {
                    $srcAvail = $sourceBranch
                        ? (float) (DB::table('branch_stock_balances')
                            ->where('branch_id', $sourceBranch->branch_id)
                            ->where('inventory_item_id', $line['product_id'])
                            ->selectRaw('CASE WHEN (on_hand_qty - reserved_qty) > 0 THEN (on_hand_qty - reserved_qty) ELSE 0 END as avail')
                            ->value('avail') ?? 0.00)
                        : 0.00;

                    DB::table('stock_transfer_lines')->insert([
                        'internal_transfer_id' => $transferId,
                        'inventory_item_id' => $line['product_id'],
                        'sku' => $line['product_sku'],
                        'item_name' => $line['product_name'],
                        'category' => $line['category'] ?? 'Raw Ingredients',
                        'uom' => $line['uom'],
                        'source_available_stock' => round($srcAvail, 2),
                        'requested_qty' => $line['suggested_order_qty'],
                        'transferred_qty' => 0.00,
                        'received_qty' => 0.00,
                        'unit_cost' => $line['unit_cost'],
                        'total_cost' => round($line['suggested_order_qty'] * $line['unit_cost'], 2),
                        'storage_location' => $destinationLocation,
                        'notes' => 'Auto-replenishment line item.',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    // Update rule audit
                    DB::table('reordering_rules')->where('id', $line['rule_id'])->update([
                        'last_triggered_at' => $now,
                        'last_order_qty' => $line['suggested_order_qty'],
                        'last_evaluated_at' => $now,
                    ]);
                }

                $createdTransfers[] = [
                    'transfer_id' => $transferId,
                    'transfer_number' => $transferNumber,
                    'source_location' => $sourceLocation,
                    'destination_location' => $destinationLocation,
                    'items_count' => count($lines),
                    'total_units' => $totalUnits,
                ];
            }

            DB::commit();

            return [
                'success' => true,
                'message' => 'Replenishment drafts generated successfully!',
                'created_purchase_orders' => $createdPOs,
                'created_transfers' => $createdTransfers,
            ];
        } catch (\Throwable $e) {
            DB::rollBack();
            return [
                'success' => false,
                'message' => 'Error generating replenishment drafts: ' . $e->getMessage(),
                'created_purchase_orders' => [],
                'created_transfers' => [],
            ];
        }
    }
}

