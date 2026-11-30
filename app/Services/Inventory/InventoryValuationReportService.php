<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\Accounting\ChartOfAccount;
use App\Models\Inventory\BranchStockBalance;
use App\Models\Inventory\InternalTransfer;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventorySerialNumber;
use App\Models\Inventory\StockLedger;
use App\Models\Inventory\StockOutOrder;
use App\Models\Purchase\PurchaseOrder;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class InventoryValuationReportService
{
    /**
     * Module 1.1 & 1.2: Real-Time Executive Overview & Operational Action Board.
     */
    public function getExecutiveDashboardPayload(?int $companyId, ?int $branchId, int $periodDays = 30): array
    {
        $periodDays = max(7, min(365, $periodDays));
        $now = now();
        $periodStart = $now->copy()->subDays($periodDays);

        $items = InventoryItem::query()
            ->where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('inventory_class')->orWhere('inventory_class', '!=', 'SERVICE');
            })
            ->orderBy('name')
            ->get();

        $balanceAgg = [];
        if ($branchId !== null) {
            $rows = BranchStockBalance::where('branch_id', $branchId)->get();
            foreach ($rows as $row) {
                $balanceAgg[(int) $row->inventory_item_id] = [
                    'on_hand' => (float) $row->on_hand_qty,
                    'quarantined' => (float) $row->quarantined_qty,
                    'reserved' => (float) $row->reserved_qty,
                    'in_transit' => (float) $row->in_transit_in_qty + (float) $row->in_transit_out_qty,
                    'avg_cost' => (float) $row->avg_unit_cost,
                ];
            }
        } else {
            $rows = BranchStockBalance::query()
                ->selectRaw('inventory_item_id, SUM(on_hand_qty) as sum_oh, SUM(quarantined_qty) as sum_q, SUM(reserved_qty) as sum_r, SUM(in_transit_in_qty + in_transit_out_qty) as sum_tr, AVG(avg_unit_cost) as avg_c')
                ->groupBy('inventory_item_id')
                ->get();
            foreach ($rows as $row) {
                $balanceAgg[(int) $row->inventory_item_id] = [
                    'on_hand' => (float) $row->sum_oh,
                    'quarantined' => (float) $row->sum_q,
                    'reserved' => (float) $row->sum_r,
                    'in_transit' => (float) $row->sum_tr,
                    'avg_cost' => (float) $row->avg_c,
                ];
            }
        }

        $totalValuation = 0.0;
        $totalOnHandUnits = 0.0;
        $quarantinedUnits = 0.0;
        $quarantinedValue = 0.0;
        $reservedUnits = 0.0;
        $inTransitUnits = 0.0;
        $inTransitValue = 0.0;
        $lowStockAlerts = [];
        $outOfStockCount = 0;

        foreach ($items as $item) {
            $b = $balanceAgg[$item->id] ?? null;
            $onHand = $b !== null ? $b['on_hand'] : (float) $item->current_stock;
            $quarantined = $b !== null ? $b['quarantined'] : 0.0;
            $reserved = $b !== null ? $b['reserved'] : 0.0;
            $inTransit = $b !== null ? $b['in_transit'] : 0.0;
            $unitCost = ($b !== null && $b['avg_cost'] > 0) ? $b['avg_cost'] : (float) $item->cost_price;

            $totalOnHandUnits = round($totalOnHandUnits + $onHand, 4);
            $totalValuation = round($totalValuation + ($onHand * $unitCost), 2);
            $quarantinedUnits = round($quarantinedUnits + $quarantined, 4);
            $quarantinedValue = round($quarantinedValue + ($quarantined * $unitCost), 2);
            $reservedUnits = round($reservedUnits + $reserved, 4);
            $inTransitUnits = round($inTransitUnits + $inTransit, 4);
            $inTransitValue = round($inTransitValue + ($inTransit * $unitCost), 2);

            $minStock = (float) ($item->min_stock ?? 0);
            $available = max(0.0, round($onHand - $quarantined - $reserved, 4));
            if ($available <= 0.0001) {
                $outOfStockCount++;
                $lowStockAlerts[] = [
                    'inventory_item_id' => $item->id,
                    'sku' => $item->sku,
                    'item_name' => $item->name,
                    'category' => $item->category,
                    'uom' => $item->uom ?: 'PCS',
                    'available_qty' => $available,
                    'min_stock' => $minStock,
                    'shortfall_qty' => max(0.0, round($minStock - $available, 4)),
                    'severity' => 'OUT_OF_STOCK',
                    'ratio' => 0.0,
                ];
            } elseif ($minStock > 0 && $available <= $minStock) {
                $lowStockAlerts[] = [
                    'inventory_item_id' => $item->id,
                    'sku' => $item->sku,
                    'item_name' => $item->name,
                    'category' => $item->category,
                    'uom' => $item->uom ?: 'PCS',
                    'available_qty' => $available,
                    'min_stock' => $minStock,
                    'shortfall_qty' => max(0.0, round($minStock - $available, 4)),
                    'severity' => 'LOW_STOCK',
                    'ratio' => round($available / max(0.0001, $minStock), 4),
                ];
            }
        }

        usort($lowStockAlerts, function ($a, $b) {
            if ($a['severity'] !== $b['severity']) {
                return $a['severity'] === 'OUT_OF_STOCK' ? -1 : 1;
            }
            return $a['ratio'] <=> $b['ratio'];
        });
        $lowStockAlerts = array_slice($lowStockAlerts, 0, 25);

        // Inventory Turnover Ratio & DIO over selected window
        $outboundRows = StockLedger::query()
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->where('quantity_change', '<', 0)
            ->whereBetween('created_at', [$periodStart, $now])
            ->get(['quantity_change', 'unit_cost', 'total_value']);

        $periodCogsValue = 0.0;
        foreach ($outboundRows as $outRow) {
            $val = abs((float) $outRow->total_value);
            if ($val <= 0) {
                $val = round(abs((float) $outRow->quantity_change) * (float) $outRow->unit_cost, 2);
            }
            $periodCogsValue = round($periodCogsValue + $val, 2);
        }

        $begReport = $this->getPointInTimeValuationReport($periodStart->toDateTimeString(), $companyId, $branchId);
        $begValuation = (float) ($begReport['summary']['total_valuation'] ?? 0);
        $avgInventoryVal = $begValuation > 0.01
            ? round(($begValuation + $totalValuation) / 2, 2)
            : $totalValuation;

        $turnoverRatio = $avgInventoryVal > 0.01 ? round($periodCogsValue / $avgInventoryVal, 2) : 0.0;
        $annualizedTurnover = round($turnoverRatio * (365.0 / $periodDays), 2);
        $dio = $turnoverRatio > 0.0001 ? round($periodDays / $turnoverRatio, 1) : null;

        // Operational Action Board: Pending Receipts, Shipments, Branch Requests & FEFO Expiring Lots
        $todayStart = $now->copy()->startOfDay();

        $pendingReceipts = PurchaseOrder::query()
            ->whereNotIn('status', ['Received', 'Completed', 'Cancelled', 'Rejected', 'Closed'])
            ->when($companyId !== null && Schema::hasColumn('purchase_order_header', 'company_id'), function ($q) use ($companyId) {
                $q->where(fn ($sub) => $sub->where('company_id', $companyId)->orWhereNull('company_id'));
            })
            ->orderBy('expected_delivery')
            ->limit(20)
            ->get(['id', 'po_number', 'vendor_name', 'expected_delivery', 'status', 'gross_total'])
            ->map(function ($po) use ($todayStart) {
                $exp = $po->expected_delivery ? Carbon::parse((string) $po->expected_delivery)->startOfDay() : null;
                return [
                    'id' => $po->id,
                    'po_number' => $po->po_number,
                    'vendor_name' => $po->vendor_name,
                    'expected_delivery' => $exp?->toDateString(),
                    'status' => $po->status,
                    'gross_total' => (float) $po->gross_total,
                    'is_overdue' => $exp !== null && $exp->lt($todayStart),
                ];
            })
            ->values()
            ->all();

        $pendingShipments = StockOutOrder::query()
            ->whereIn('status', ['DRAFT', 'PICKING', 'PACKED'])
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->orderBy('required_at')
            ->limit(20)
            ->get(['id', 'order_number', 'destination_location', 'customer_name', 'status', 'total_requested_qty', 'required_at'])
            ->map(function ($o) use ($now) {
                return [
                    'id' => $o->id,
                    'order_number' => $o->order_number,
                    'destination' => $o->customer_name ?: $o->destination_location,
                    'status' => $o->status,
                    'total_requested_qty' => (float) $o->total_requested_qty,
                    'required_at' => $o->required_at?->toDateTimeString(),
                    'is_overdue' => $o->required_at !== null && $o->required_at->lt($now),
                ];
            })
            ->values()
            ->all();

        $pendingTransfers = InternalTransfer::query()
            ->whereIn('status', ['DRAFT', 'SUBMITTED', 'APPROVED', 'IN_TRANSIT', 'PARTIALLY_RECEIVED'])
            ->when($branchId !== null, function ($q) use ($branchId) {
                $q->where(fn ($sub) => $sub->where('source_branch_id', $branchId)->orWhere('destination_branch_id', $branchId));
            })
            ->orderBy('required_at')
            ->limit(20)
            ->get(['id', 'transfer_number', 'source_location', 'destination_location', 'status', 'total_requested_qty', 'required_at'])
            ->map(function ($t) use ($now) {
                return [
                    'id' => $t->id,
                    'transfer_number' => $t->transfer_number,
                    'source_location' => $t->source_location,
                    'destination_location' => $t->destination_location,
                    'status' => $t->status,
                    'total_requested_qty' => (float) $t->total_requested_qty,
                    'required_at' => $t->required_at?->toDateTimeString(),
                    'is_overdue' => $t->required_at !== null && $t->required_at->lt($now),
                ];
            })
            ->values()
            ->all();

        $cutoff30 = $todayStart->copy()->addDays(30)->toDateString();
        $expiringMap = [];

        $ledgerLots = StockLedger::query()
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<=', $cutoff30)
            ->orderBy('expiry_date')
            ->limit(60)
            ->get(['sku', 'item_name', 'batch_lot_no', 'expiry_date', 'after_quantity', 'storage_location']);

        foreach ($ledgerLots as $l) {
            $expDate = Carbon::parse((string) $l->expiry_date)->startOfDay();
            $lotKey = strtolower((string) $l->sku) . '|' . strtolower((string) ($l->batch_lot_no ?? '')) . '|' . $expDate->toDateString();
            $daysLeft = (int) $todayStart->diffInDays($expDate, false);
            $expiringMap[$lotKey] = [
                'sku' => $l->sku,
                'item_name' => $l->item_name,
                'batch_lot_no' => $l->batch_lot_no ?: 'UNLOT',
                'expiry_date' => $expDate->toDateString(),
                'days_remaining' => $daysLeft,
                'risk_tier' => $daysLeft < 0 ? 'EXPIRED' : ($daysLeft <= 7 ? 'CRITICAL_7D' : 'WARNING_30D'),
                'est_qty' => (float) $l->after_quantity,
                'storage_location' => $l->storage_location,
            ];
        }

        if (Schema::hasTable('inventory_serial_numbers')) {
            $expSerials = InventorySerialNumber::query()
                ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
                ->whereNotNull('expiry_date')
                ->whereIn('status', ['IN_STOCK', 'QUARANTINE'])
                ->whereDate('expiry_date', '<=', $cutoff30)
                ->orderBy('expiry_date')
                ->limit(40)
                ->get(['sku', 'item_name', 'batch_lot_no', 'serial_number', 'expiry_date', 'storage_location']);

            foreach ($expSerials as $s) {
                $expDate = Carbon::parse((string) $s->expiry_date)->startOfDay();
                $lotKey = strtolower((string) $s->sku) . '|' . strtolower((string) ($s->batch_lot_no ?: $s->serial_number)) . '|' . $expDate->toDateString();
                $daysLeft = (int) $todayStart->diffInDays($expDate, false);
                $expiringMap[$lotKey] = [
                    'sku' => $s->sku,
                    'item_name' => $s->item_name,
                    'batch_lot_no' => $s->batch_lot_no ?: $s->serial_number,
                    'expiry_date' => $expDate->toDateString(),
                    'days_remaining' => $daysLeft,
                    'risk_tier' => $daysLeft < 0 ? 'EXPIRED' : ($daysLeft <= 7 ? 'CRITICAL_7D' : 'WARNING_30D'),
                    'est_qty' => 1.0,
                    'storage_location' => $s->storage_location,
                ];
            }
        }

        $expiringLots = array_values($expiringMap);
        usort($expiringLots, fn ($a, $b) => $a['days_remaining'] <=> $b['days_remaining']);
        $expiringLots = array_slice($expiringLots, 0, 25);

        return [
            'period_days' => $periodDays,
            'kpis' => [
                'total_valuation' => $totalValuation,
                'total_on_hand_units' => $totalOnHandUnits,
                'active_skus_count' => $items->count(),
                'quarantined_units' => $quarantinedUnits,
                'quarantined_value' => $quarantinedValue,
                'reserved_units' => $reservedUnits,
                'in_transit_units' => $inTransitUnits,
                'in_transit_value' => $inTransitValue,
                'low_stock_count' => count($lowStockAlerts),
                'out_of_stock_count' => $outOfStockCount,
                'period_cogs_value' => $periodCogsValue,
                'avg_inventory_value' => $avgInventoryVal,
                'turnover_ratio' => $turnoverRatio,
                'annualized_turnover' => $annualizedTurnover,
                'days_inventory_outstanding' => $dio,
            ],
            'low_stock_alerts' => $lowStockAlerts,
            'action_board' => [
                'pending_receipts' => $pendingReceipts,
                'pending_shipments' => $pendingShipments,
                'pending_transfers' => $pendingTransfers,
                'expiring_lots' => $expiringLots,
            ],
        ];
    }

    /**
     * Module 7.2: Chronological Bank-Statement-Style Stock Card / Stock Ledger Report.
     */
    public function getStockCardReport(int $itemId, ?string $fromDate = null, ?string $toDate = null, ?int $branchId = null): array
    {
        $item = InventoryItem::findOrFail($itemId);
        $from = $fromDate ? Carbon::parse($fromDate)->startOfDay() : null;
        $to = $toDate ? Carbon::parse($toDate)->endOfDay() : null;

        $ledger = StockLedger::query()
            ->where(function ($q) use ($item) {
                $q->where('inventory_item_id', $item->id)->orWhere('sku', $item->sku);
            })
            ->when($branchId !== null, function ($q) use ($branchId) {
                $q->where(function ($sub) use ($branchId) {
                    $sub->where('branch_id', $branchId)
                        ->orWhereNull('branch_id');
                });
            })
            ->when($to !== null, fn ($q) => $q->where('created_at', '<=', $to))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $runQty = 0.0;
        $runValue = 0.0;
        $openingQty = 0.0;
        $openingValue = 0.0;
        $totalIn = 0.0;
        $totalOut = 0.0;
        $entries = [];

        foreach ($ledger as $row) {
            $chg = (float) $row->quantity_change;
            $unitCost = (float) $row->unit_cost;
            $rawVal = abs((float) $row->total_value);
            $moveVal = $rawVal > 0 ? $rawVal : round(abs($chg) * $unitCost, 2);

            if ($chg >= 0) {
                $runQty = round($runQty + $chg, 4);
                $runValue = round($runValue + $moveVal, 2);
            } else {
                $runQty = round($runQty - abs($chg), 4);
                $runValue = $runQty <= 0.0001
                    ? ($runQty < -0.0001 ? round($runQty * $unitCost, 2) : 0.0)
                    : max(0.0, round($runValue - $moveVal, 2));
            }

            $ts = $row->created_at ? Carbon::parse((string) $row->created_at) : now();
            if ($from !== null && $ts->lt($from)) {
                $openingQty = $runQty;
                $openingValue = $runValue;
                continue;
            }

            $qtyIn = $chg > 0 ? round($chg, 4) : 0.0;
            $qtyOut = $chg < 0 ? round(abs($chg), 4) : 0.0;
            $totalIn = round($totalIn + $qtyIn, 4);
            $totalOut = round($totalOut + $qtyOut, 4);

            $entries[] = [
                'id' => $row->id,
                'created_at' => $ts->toDateTimeString(),
                'transaction_type' => $row->transaction_type,
                'reference_no' => $row->reference_no ?: $row->transaction_uuid,
                'batch_lot_no' => $row->batch_lot_no,
                'storage_location' => $row->storage_location,
                'performed_by' => $row->performed_by,
                'qty_in' => $qtyIn,
                'qty_out' => $qtyOut,
                'unit_cost' => round($unitCost, 4),
                'movement_value' => $chg >= 0 ? round($moveVal, 2) : -round($moveVal, 2),
                'running_qty' => $runQty,
                'running_value' => $runValue,
                'running_avg_cost' => $runQty > 0.0001 ? round($runValue / $runQty, 4) : round($unitCost, 4),
                'notes' => $row->notes,
            ];
        }

        return [
            'item' => [
                'id' => $item->id,
                'sku' => $item->sku,
                'name' => $item->name,
                'category' => $item->category,
                'uom' => $item->uom ?: 'PCS',
            ],
            'filters' => [
                'from_date' => $from?->toDateString(),
                'to_date' => $to?->toDateString(),
                'branch_id' => $branchId,
            ],
            'opening_qty' => $openingQty,
            'opening_value' => $openingValue,
            'total_in_qty' => $totalIn,
            'total_out_qty' => $totalOut,
            'closing_qty' => $runQty,
            'closing_value' => $runValue,
            'entries' => $entries,
        ];
    }

    /**
     * Module 7.2: Historical Point-in-Time Valuation Report + GL Inventory Asset Reconciliation.
     */
    public function getPointInTimeValuationReport(
        string $asOfDatetime,
        ?int $companyId = null,
        ?int $branchId = null,
        ?string $category = null
    ): array {
        $asOf = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($asOfDatetime))
            ? Carbon::parse($asOfDatetime)->endOfDay()
            : Carbon::parse($asOfDatetime);

        $ledger = StockLedger::query()
            ->where('created_at', '<=', $asOf)
            ->when($branchId !== null, function ($q) use ($branchId) {
                $q->where(function ($sub) use ($branchId) {
                    $sub->where('branch_id', $branchId)
                        ->orWhereNull('branch_id');
                });
            })
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['inventory_item_id', 'sku', 'item_name', 'quantity_change', 'unit_cost', 'total_value', 'created_at']);

        $buckets = [];
        foreach ($ledger as $row) {
            $key = strtolower(trim((string) $row->sku));
            if ($key === '') {
                continue;
            }
            if (!isset($buckets[$key])) {
                $buckets[$key] = [
                    'inventory_item_id' => $row->inventory_item_id,
                    'sku' => $row->sku,
                    'item_name' => $row->item_name,
                    'qty' => 0.0,
                    'value' => 0.0,
                    'last_unit_cost' => (float) $row->unit_cost,
                    'last_movement_at' => $row->created_at ? Carbon::parse((string) $row->created_at)->toDateTimeString() : null,
                ];
            }

            $chg = (float) $row->quantity_change;
            $uCost = (float) $row->unit_cost;
            $rawVal = abs((float) $row->total_value);
            $moveVal = $rawVal > 0 ? $rawVal : round(abs($chg) * $uCost, 2);

            if ($uCost > 0) {
                $buckets[$key]['last_unit_cost'] = $uCost;
            }
            if ($row->created_at) {
                $buckets[$key]['last_movement_at'] = Carbon::parse((string) $row->created_at)->toDateTimeString();
            }

            if ($chg >= 0) {
                $buckets[$key]['qty'] = round($buckets[$key]['qty'] + $chg, 4);
                $buckets[$key]['value'] = round($buckets[$key]['value'] + $moveVal, 2);
            } else {
                $buckets[$key]['qty'] = round($buckets[$key]['qty'] - abs($chg), 4);
                if ($buckets[$key]['qty'] <= 0.0001) {
                    $buckets[$key]['value'] = $buckets[$key]['qty'] < -0.0001
                        ? round($buckets[$key]['qty'] * $buckets[$key]['last_unit_cost'], 2)
                        : 0.0;
                } else {
                    $buckets[$key]['value'] = max(0.0, round($buckets[$key]['value'] - $moveVal, 2));
                }
            }
        }

        $itemsBySku = InventoryItem::whereIn('sku', array_column($buckets, 'sku'))
            ->get(['id', 'sku', 'name', 'category', 'uom'])
            ->keyBy(fn ($i) => strtolower((string) $i->sku));

        $rows = [];
        $totalQty = 0.0;
        $totalValuation = 0.0;

        foreach ($buckets as $key => $b) {
            if (abs($b['qty']) < 0.0001 && abs($b['value']) < 0.01) {
                continue;
            }
            $meta = $itemsBySku->get($key);
            $cat = $meta?->category ?? 'Uncategorized';
            if ($category !== null && $category !== '' && strcasecmp($category, 'ALL') !== 0 && strcasecmp($cat, $category) !== 0) {
                continue;
            }

            $avgUnit = abs($b['qty']) > 0.0001
                ? round($b['value'] / $b['qty'], 4)
                : round($b['last_unit_cost'], 4);

            $rows[] = [
                'inventory_item_id' => $meta?->id ?? $b['inventory_item_id'],
                'sku' => $b['sku'],
                'item_name' => $meta?->name ?? $b['item_name'],
                'category' => $cat,
                'uom' => $meta?->uom ?: 'PCS',
                'qty_on_hand' => $b['qty'],
                'effective_unit_cost' => $avgUnit,
                'valuation' => $b['value'],
                'last_movement_at' => $b['last_movement_at'],
            ];

            $totalQty = round($totalQty + $b['qty'], 4);
            $totalValuation = round($totalValuation + $b['value'], 2);
        }

        usort($rows, fn ($a, $b) => $b['valuation'] <=> $a['valuation']);

        // GL Reconciliation against INVENTORY_ASSET COA Balance Sheet balance
        $glBalance = null;
        $glAccountsCount = 0;
        if (
            Schema::hasTable('chart_of_accounts')
            && Schema::hasTable('gl_journal_headers')
            && Schema::hasTable('gl_journal_lines')
        ) {
            $assetAccounts = ChartOfAccount::query()
                ->where('system_role', 'INVENTORY_ASSET')
                ->when($companyId !== null, fn ($q) => $q->where('company_id', (string) $companyId))
                ->pluck('account_id')
                ->all();

            $glAccountsCount = count($assetAccounts);
            if ($glAccountsCount > 0) {
                $glRow = DB::table('gl_journal_lines as jl')
                    ->join('gl_journal_headers as jh', 'jh.journal_id', '=', 'jl.journal_id')
                    ->whereIn('jl.account_id', $assetAccounts)
                    ->where('jh.status', 'POSTED')
                    ->whereDate('jh.journal_date', '<=', $asOf->toDateString())
                    ->when($companyId !== null, fn ($q) => $q->where('jh.company_id', (string) $companyId))
                    ->selectRaw('COALESCE(SUM(jl.base_debit - jl.base_credit), 0) as net_bal')
                    ->first();

                $glBalance = round((float) ($glRow->net_bal ?? 0), 2);
            }
        }

        $glVariance = $glBalance !== null ? round($totalValuation - $glBalance, 2) : null;

        return [
            'as_of_datetime' => $asOf->toDateTimeString(),
            'summary' => [
                'total_skus' => count($rows),
                'total_qty' => $totalQty,
                'total_valuation' => $totalValuation,
                'gl_inventory_balance' => $glBalance,
                'gl_variance' => $glVariance,
                'is_reconciled' => $glVariance !== null ? abs($glVariance) < 0.01 : null,
                'gl_accounts_checked' => $glAccountsCount,
            ],
            'rows' => $rows,
        ];
    }

    /**
     * Module 7.2: Inventory Aging & Dead Stock Report (>90, >180, >365 days idle).
     */
    public function getAgingAndDeadStockReport(?string $asOfDate = null, ?int $branchId = null, ?string $category = null): array
    {
        $asOf = $asOfDate ? Carbon::parse($asOfDate)->endOfDay() : now();
        $asOfDay = $asOf->copy()->startOfDay();

        $items = InventoryItem::query()
            ->where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('inventory_class')->orWhere('inventory_class', '!=', 'SERVICE');
            })
            ->when($category !== null && $category !== '' && strcasecmp($category, 'ALL') !== 0, fn ($q) => $q->where('category', $category))
            ->orderBy('name')
            ->get();

        $branchMap = [];
        if ($branchId !== null) {
            $bals = BranchStockBalance::where('branch_id', $branchId)->get();
            foreach ($bals as $b) {
                $branchMap[(int) $b->inventory_item_id] = [
                    'qty' => (float) $b->on_hand_qty,
                    'cost' => (float) $b->avg_unit_cost,
                ];
            }
        }

        $skus = $items->pluck('sku')->filter()->values()->all();
        $lastOutBySku = [];
        $lastInBySku = [];

        if (!empty($skus)) {
            $outDates = StockLedger::query()
                ->whereIn('sku', $skus)
                ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
                ->where('created_at', '<=', $asOf)
                ->where('quantity_change', '<', 0)
                ->selectRaw('sku, MAX(created_at) as last_dt')
                ->groupBy('sku')
                ->get();
            foreach ($outDates as $r) {
                $lastOutBySku[strtolower((string) $r->sku)] = (string) $r->last_dt;
            }

            $inDates = StockLedger::query()
                ->whereIn('sku', $skus)
                ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
                ->where('created_at', '<=', $asOf)
                ->where('quantity_change', '>', 0)
                ->selectRaw('sku, MAX(created_at) as last_dt')
                ->groupBy('sku')
                ->get();
            foreach ($inDates as $r) {
                $lastInBySku[strtolower((string) $r->sku)] = (string) $r->last_dt;
            }
        }

        $buckets = [
            '0_30' => ['label' => '0–30 Days (Healthy)', 'count' => 0, 'qty' => 0.0, 'value' => 0.0],
            '31_90' => ['label' => '31–90 Days (Slowing)', 'count' => 0, 'qty' => 0.0, 'value' => 0.0],
            '91_180' => ['label' => '91–180 Days (Aging)', 'count' => 0, 'qty' => 0.0, 'value' => 0.0],
            '181_365' => ['label' => '181–365 Days (High Risk)', 'count' => 0, 'qty' => 0.0, 'value' => 0.0],
            '365_PLUS' => ['label' => '>365 Days (Dead Stock)', 'count' => 0, 'qty' => 0.0, 'value' => 0.0],
        ];

        $rows = [];
        $totalValuation = 0.0;
        $deadStockValue = 0.0;
        $obsolete365Value = 0.0;

        foreach ($items as $item) {
            $b = $branchMap[$item->id] ?? null;
            $qty = $branchId !== null ? ($b['qty'] ?? 0.0) : (float) $item->current_stock;
            if ($qty <= 0.0001) {
                continue;
            }
            $uCost = ($b !== null && $b['cost'] > 0) ? $b['cost'] : (float) $item->cost_price;
            $val = round($qty * $uCost, 2);
            $skuKey = strtolower((string) $item->sku);

            $lastOut = $lastOutBySku[$skuKey] ?? null;
            $lastIn = $lastInBySku[$skuKey] ?? null;
            $refStr = $lastOut ?? $lastIn ?? ($item->created_at?->toDateTimeString() ?? $asOf->toDateTimeString());
            $refDay = Carbon::parse($refStr)->startOfDay();
            $daysIdle = max(0, (int) $refDay->diffInDays($asOfDay, false));

            $bucketKey = match (true) {
                $daysIdle <= 30 => '0_30',
                $daysIdle <= 90 => '31_90',
                $daysIdle <= 180 => '91_180',
                $daysIdle <= 365 => '181_365',
                default => '365_PLUS',
            };

            $buckets[$bucketKey]['count']++;
            $buckets[$bucketKey]['qty'] = round($buckets[$bucketKey]['qty'] + $qty, 4);
            $buckets[$bucketKey]['value'] = round($buckets[$bucketKey]['value'] + $val, 2);

            $totalValuation = round($totalValuation + $val, 2);
            $isDead = $daysIdle > 90;
            if ($isDead) {
                $deadStockValue = round($deadStockValue + $val, 2);
            }
            if ($daysIdle > 365) {
                $obsolete365Value = round($obsolete365Value + $val, 2);
            }

            $rows[] = [
                'inventory_item_id' => $item->id,
                'sku' => $item->sku,
                'item_name' => $item->name,
                'category' => $item->category,
                'uom' => $item->uom ?: 'PCS',
                'on_hand_qty' => $qty,
                'unit_cost' => round($uCost, 4),
                'valuation' => $val,
                'last_outbound_at' => $lastOut,
                'last_inbound_at' => $lastIn,
                'days_idle' => $daysIdle,
                'aging_bucket' => $bucketKey,
                'is_dead_stock' => $isDead,
            ];
        }

        usort($rows, fn ($a, $b) => $b['days_idle'] <=> $a['days_idle']);

        return [
            'as_of_date' => $asOf->toDateString(),
            'total_valuation' => $totalValuation,
            'dead_stock_value' => $deadStockValue,
            'dead_stock_pct' => $totalValuation > 0.01 ? round(($deadStockValue / $totalValuation) * 100, 1) : 0.0,
            'obsolete_365_value' => $obsolete365Value,
            'buckets' => $buckets,
            'rows' => $rows,
        ];
    }
}

