<?php

namespace App\Http\Controllers;

use App\Models\Accounting\AcctCustomer;
use App\Models\Accounting\ChartOfAccount;
use App\Models\Branch as CanonicalBranch;
use App\Models\Hr\Branch;
use App\Models\Inventory\BillOfMaterials;
use App\Models\Inventory\BillOfMaterialsItem;
use App\Models\Inventory\BillOfMaterialsOutput;
use App\Models\Inventory\CycleCountSession;
use App\Models\Inventory\DemandForecastRun;
use App\Models\Inventory\GoodsReceipt;
use App\Models\Inventory\GoodsReceiptItem;
use App\Models\Inventory\InternalTransfer;
use App\Models\Inventory\InternalTransferItem;
use App\Models\Inventory\InventoryCategory;
use App\Models\Inventory\InventoryDocumentReversal;
use App\Models\Inventory\InventoryImportLog;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryLabelTemplate;
use App\Models\Inventory\InventoryReturn;
use App\Models\Inventory\InventorySerialNumber;
use App\Models\Inventory\InventoryUserAccessScope;
use App\Models\Inventory\ItemBarcode;
use App\Models\Inventory\ItemUomConversion;
use App\Models\Inventory\LandedCostVoucher;
use App\Models\Inventory\OpeningStockBatch;
use App\Models\Inventory\OutboundPickWave;
use App\Models\Inventory\ProductionOrder;
use App\Models\Inventory\ProductionOrderItem;
use App\Models\Inventory\PutawayRule;
use App\Models\Inventory\StockAdjustment;
use App\Models\Inventory\StockAdjustmentReason;
use App\Models\Inventory\StockCostLayer;
use App\Models\Inventory\StockLedger;
use App\Models\Inventory\StockOutOrder;
use App\Models\Inventory\StockOutOrderItem;
use App\Models\Inventory\StockReservation;
use App\Models\Inventory\WasteRecord;
use App\Models\Inventory\WasteRecordItem;
use App\Models\Inventory\UomCategory;
use App\Models\Inventory\UnitOfMeasure;
use App\Models\Inventory\VendorPriceList;
use App\Models\Inventory\Warehouse;
use App\Models\Inventory\WarehouseLocation;
use App\Models\Inventory\WarehouseMovementRoute;
use App\Models\Purchase\ProcurementVendor;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderItem;
use App\Models\ReorderingRule;
use App\Models\User;
use App\Services\CompanyBranchContext;
use App\Services\Inventory\AtpCalculationService;
use App\Services\Inventory\BranchStockService;
use App\Services\Inventory\CycleCountService;
use App\Services\Inventory\DemandForecastingAndMrpService;
use App\Services\Inventory\GrnHardeningService;
use App\Services\Inventory\InventoryCostingService;
use App\Services\Inventory\InventoryDocumentEngine;
use App\Services\Inventory\InventoryGovernanceService;
use App\Services\Inventory\InventoryPolicyService;
use App\Services\Inventory\InventoryValuationReportService;
use App\Services\Inventory\ItemLifecycleService;
use App\Services\Inventory\KitExplosionService;
use App\Services\Inventory\LandedCostService;
use App\Services\Inventory\ManufacturingService;
use App\Services\Inventory\MasterDataImportService;
use App\Services\Inventory\OpeningStockService;
use App\Services\Inventory\OutboundWaveService;
use App\Services\Inventory\PutawayRuleService;
use App\Services\Inventory\ReturnsManagementService;
use App\Services\Inventory\StockAdjustmentService;
use App\Services\Inventory\StockReservationService;
use App\Services\Inventory\StockTransferService;
use App\Services\Inventory\StrDeficitPurchaseService;
use App\Services\Inventory\ThreeWayMatchService;
use App\Services\Inventory\TraceabilityAndExpiryService;
use App\Services\Inventory\ZplLabelAndMobileWmsService;
use App\Services\InventoryWarehouseService;
use App\Services\ReplenishmentEngine;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\View\View;

class InventoryController extends Controller
{
    public function dashboard(
        Request $request,
        InventoryValuationReportService $reportSvc,
        CompanyBranchContext $branchCtx
    ): View {
        $activeBranch = $branchCtx->getActiveBranch();
        $activeCompany = $branchCtx->getActiveCompany();
        $companyId = $activeCompany?->company_id ?? ($activeBranch?->company_id !== null ? (int) $activeBranch->company_id : null);
        $branchId = (!$branchCtx->isConsolidatedView() && $activeBranch?->branch_id !== null)
            ? (int) $activeBranch->branch_id
            : null;
        $periodDays = (int) $request->query('period_days', 30);

        $initialDashboard = $reportSvc->getExecutiveDashboardPayload($companyId, $branchId, $periodDays);
        $items = InventoryItem::where('is_active', true)->orderBy('name')->get(['id', 'sku', 'name', 'category', 'uom']);
        $categories = InventoryCategory::where('is_active', true)->orderBy('name')->pluck('name')->values();

        return view('inventory.dashboard', [
            'initialDashboard' => $initialDashboard,
            'items' => $items,
            'categories' => $categories,
        ]);
    }

    /**
     * Stocks Overview - Live inventory balances, multi-warehouse tracking and audit ledger
     */
    public function stocksOverview(Request $request): View
    {
        $enriched = $this->getEnrichedStocksOverviewData();

        return view('inventory.stocks-overview', [
            'initialProducts' => $enriched['products'],
            'initialCategories' => $enriched['categories'],
            'initialLedger' => $enriched['ledger'],
            'initialWarehouses' => $enriched['warehouses'],
            'initialStorageAreas' => $enriched['storageAreas'],
        ]);
    }

    /**
     * API: Stocks Overview Live Payload
     */
    public function apiGetStocksOverviewData(): JsonResponse
    {
        $enriched = $this->getEnrichedStocksOverviewData();
        $products = $enriched['products'];

        $totalItems = $products->count();
        $totalValuation = $products->sum(function ($p) {
            return (float) $p->current_stock * (float) $p->cost_price;
        });
        $lowStockCount = $products->filter(function ($p) {
            return (float) $p->current_stock <= (float) $p->min_stock;
        })->count();
        $outOfStockCount = $products->filter(function ($p) {
            return (float) $p->current_stock <= 0;
        })->count();

        return response()->json([
            'success' => true,
            'data' => [
                'products' => $products,
                'categories' => $enriched['categories'],
                'stocksLedger' => $enriched['ledger'],
                'warehouses' => $enriched['warehouses'],
                'storageAreas' => $enriched['storageAreas'],
                'stats' => [
                    'totalItems' => $totalItems,
                    'totalValuation' => $totalValuation,
                    'lowStockCount' => $lowStockCount,
                    'outOfStockCount' => $outOfStockCount,
                ],
            ],
        ]);
    }

    /**
     * Enterprise Stocks Aggregator: Computes multi-warehouse stock balances,
     * location-specific bin holdings, and inbound open Purchase Order demand.
     */
    private function getEnrichedStocksOverviewData(): array
    {
        $branchCtx = app(CompanyBranchContext::class);
        $activeBranch = $branchCtx->getActiveBranch();
        $isConsolidated = $branchCtx->isConsolidatedView();
        $checkedBranchIds = $branchCtx->getCheckedBranchIds();

        $scopeBranchIds = [];
        if ($isConsolidated) {
            $scopeBranchIds = CanonicalBranch::active()->pluck('branch_id')->map(fn ($id) => (int) $id)->all();
        } elseif (count($checkedBranchIds) > 1) {
            $scopeBranchIds = array_map('intval', $checkedBranchIds);
        } elseif ($activeBranch) {
            $scopeBranchIds = [(int) $activeBranch->branch_id];
        }

        $hasBranchBalances = !empty($scopeBranchIds) && \App\Models\Inventory\BranchStockBalance::exists();
        $branchBalancesByItem = $hasBranchBalances
            ? \App\Models\Inventory\BranchStockBalance::with('branch:branch_id,branch_name,branch_code')
                ->whereIn('branch_id', $scopeBranchIds)
                ->get()
                ->groupBy('inventory_item_id')
            : collect();

        $products = InventoryItem::where('is_active', true)->orderBy('name')->get();
        $categories = InventoryCategory::where('is_active', true)->orderBy('name')->get();
        $ledgerQuery = StockLedger::orderByDesc('id');
        if ($hasBranchBalances && !$isConsolidated) {
            $ledgerQuery->where(function ($q) use ($scopeBranchIds) {
                $q->whereIn('branch_id', $scopeBranchIds)->orWhereNull('branch_id');
            });
        }
        $ledger = $ledgerQuery->take(100)->get();
        $warehouses = self::getDefaultWarehousesPayload();
        $storageAreas = self::getDefaultStorageAreasPayload();

        // 1. Open Purchase Orders: calculate Inbound PO demand per SKU and per Warehouse
        $openPos = PurchaseOrder::with('items')
            ->whereIn('status', ['Issued', 'Approved', 'Partially Received', 'Ready to Receive', 'Draft'])
            ->get();

        $poInboundBySku = [];
        $openPosBySku = [];

        foreach ($openPos as $po) {
            $poWhId = 'WH-MAIN';
            $poLoc = strtolower($po->delivery_location ?? '');
            foreach ($warehouses as $wh) {
                if (str_contains($poLoc, strtolower($wh['id'])) || str_contains($poLoc, strtolower($wh['code'])) || str_contains($poLoc, strtolower($wh['name']))) {
                    $poWhId = $wh['id'];
                    break;
                }
            }

            foreach ($po->items as $pi) {
                $ordered = (float) $pi->quantity;
                $recv = (float) ($pi->received_quantity ?? 0);
                $pending = max(0, $ordered - $recv);
                if ($pending > 0) {
                    $sku = $pi->sku;
                    if (!isset($poInboundBySku[$sku])) {
                        $poInboundBySku[$sku] = ['total' => 0.0, 'by_wh' => []];
                        $openPosBySku[$sku] = [];
                    }
                    $poInboundBySku[$sku]['total'] += $pending;
                    $poInboundBySku[$sku]['by_wh'][$poWhId] = ($poInboundBySku[$sku]['by_wh'][$poWhId] ?? 0.0) + $pending;

                    $openPosBySku[$sku][] = [
                        'po_number' => $po->po_number,
                        'vendor_name' => $po->vendor_name,
                        'order_date' => $po->order_date ? (is_string($po->order_date) ? $po->order_date : $po->order_date->format('Y-m-d')) : null,
                        'expected_delivery' => $po->expected_delivery ? (is_string($po->expected_delivery) ? $po->expected_delivery : $po->expected_delivery->format('Y-m-d')) : null,
                        'warehouse_id' => $poWhId,
                        'pending_qty' => $pending,
                    ];
                }
            }
        }

        // 2. Ledger balances aggregated per SKU and per Storage Location
        $ledgerLocationSums = StockLedger::selectRaw('sku, storage_location, SUM(quantity_change) as net_qty')
            ->groupBy('sku', 'storage_location')
            ->get()
            ->groupBy('sku');

        $locationToWhMap = [];
        foreach ($storageAreas as $area) {
            $locationToWhMap[strtolower(trim($area['name']))] = $area['warehouse_id'];
        }

        // 3. Production and Waste/Expiry movements aggregated per SKU
        $productionIn = StockLedger::where('transaction_type', 'PRODUCTION_IN')
            ->selectRaw('sku, SUM(quantity_change) as total_produced')
            ->groupBy('sku')
            ->pluck('total_produced', 'sku');

        $productionOut = StockLedger::where('transaction_type', 'PRODUCTION_OUT')
            ->selectRaw('sku, SUM(ABS(quantity_change)) as total_consumed')
            ->groupBy('sku')
            ->pluck('total_consumed', 'sku');

        $wasteAggregates = WasteRecordItem::whereHas('wasteRecord', function ($q) {
                $q->where('status', '!=', 'CANCELLED');
            })
            ->selectRaw("sku,
                SUM(quantity) as total_waste,
                SUM(CASE WHEN reason_code LIKE '%Expire%' OR reason_code LIKE '%Shelf%' THEN quantity ELSE 0 END) as total_expired,
                SUM(CASE WHEN reason_code NOT LIKE '%Expire%' AND reason_code NOT LIKE '%Shelf%' THEN quantity ELSE 0 END) as total_damaged,
                SUM(total_cost) as total_cost")
            ->groupBy('sku')
            ->get()
            ->keyBy('sku');

        // 4. Enrich each product (scoped to active / checked branch balances when available)
        $products = $products->map(function ($p) use ($poInboundBySku, $openPosBySku, $ledgerLocationSums, $locationToWhMap, $warehouses, $productionIn, $productionOut, $wasteAggregates, $hasBranchBalances, $branchBalancesByItem) {
            $sku = $p->sku;
            $itemBalances = $hasBranchBalances ? ($branchBalancesByItem->get($p->id) ?? collect()) : collect();
            if ($hasBranchBalances) {
                $currentStock = round((float) $itemBalances->sum('on_hand_qty'), 2);
                $reservedQty = round((float) $itemBalances->sum('reserved_qty'), 2);
                $inTransitIn = round((float) $itemBalances->sum('in_transit_in_qty'), 2);
                $inTransitOut = round((float) $itemBalances->sum('in_transit_out_qty'), 2);
                $p->current_stock = $currentStock;
                $p->reserved_qty = $reservedQty;
                $p->in_transit_in_qty = $inTransitIn;
                $p->in_transit_out_qty = $inTransitOut;
                $p->available_stock = max(0.0, round($currentStock - $reservedQty, 2));
                $p->branch_breakdown = $itemBalances->map(fn ($b) => [
                    'branch_id' => (int) $b->branch_id,
                    'branch_code' => $b->branch?->branch_code,
                    'branch_name' => $b->branch?->branch_name,
                    'on_hand_qty' => (float) $b->on_hand_qty,
                    'reserved_qty' => (float) $b->reserved_qty,
                    'available_qty' => (float) $b->available_qty,
                    'in_transit_in_qty' => (float) $b->in_transit_in_qty,
                    'in_transit_out_qty' => (float) $b->in_transit_out_qty,
                ])->values()->all();
            } else {
                $currentStock = (float) $p->current_stock;
                $p->reserved_qty = 0.0;
                $p->in_transit_in_qty = 0.0;
                $p->in_transit_out_qty = 0.0;
                $p->available_stock = max(0.0, $currentStock);
                $p->branch_breakdown = [];
            }

            $produced = (float) ($productionIn[$sku] ?? 0);
            $consumed = (float) ($productionOut[$sku] ?? 0);
            $p->production_produced = $produced;
            $p->production_consumed = $consumed;
            $p->production_net = $produced - $consumed;

            $wasteInfo = $wasteAggregates[$sku] ?? null;
            $p->waste_total = (float) ($wasteInfo->total_waste ?? 0);
            $p->waste_expired = (float) ($wasteInfo->total_expired ?? 0);
            $p->waste_damaged = (float) ($wasteInfo->total_damaged ?? 0);
            $p->waste_cost = (float) ($wasteInfo->total_cost ?? 0);

            $inboundInfo = $poInboundBySku[$sku] ?? ['total' => 0.0, 'by_wh' => []];
            $p->inbound_po_qty = (float) $inboundInfo['total'];
            $p->open_pos = $openPosBySku[$sku] ?? [];

            $whBreakdown = [];
            foreach ($warehouses as $wh) {
                $whBreakdown[$wh['id']] = [
                    'warehouse_id' => $wh['id'],
                    'code' => $wh['code'],
                    'name' => $wh['name'],
                    'on_hand' => 0.0,
                    'inbound_po' => (float) ($inboundInfo['by_wh'][$wh['id']] ?? 0.0),
                    'locations' => [],
                ];
            }

            $hasLedgerEntries = false;
            if (isset($ledgerLocationSums[$sku])) {
                foreach ($ledgerLocationSums[$sku] as $locSum) {
                    $locName = trim($locSum->storage_location ?? '');
                    if (empty($locName)) continue;
                    $qty = (float) $locSum->net_qty;
                    if ($qty <= 0) continue;
                    $hasLedgerEntries = true;

                    $whId = $locationToWhMap[strtolower($locName)] ?? null;
                    if (!$whId) {
                        $locLower = strtolower($locName);
                        if (str_contains($locLower, 'cold') || str_contains($locLower, 'freezer') || str_contains($locLower, 'meat')) {
                            $whId = 'WH-COLD';
                        } elseif (str_contains($locLower, 'bgc') || str_contains($locLower, 'pantry') || str_contains($locLower, 'boh')) {
                            $whId = 'WH-BGC';
                        } else {
                            $whId = 'WH-MAIN';
                        }
                    }

                    if (isset($whBreakdown[$whId])) {
                        $whBreakdown[$whId]['on_hand'] += $qty;
                        $whBreakdown[$whId]['locations'][] = [
                            'location_name' => $locName,
                            'qty' => $qty,
                        ];
                    }
                }
            }

            $allocatedTotal = array_sum(array_column($whBreakdown, 'on_hand'));
            if ($currentStock > $allocatedTotal || !$hasLedgerEntries) {
                $unallocated = max(0, $currentStock - $allocatedTotal);
                $defLoc = $p->storage_location ?: 'Central Commissary - Dock 1';
                $defWh = 'WH-MAIN';
                $defLower = strtolower($defLoc);
                if (str_contains($defLower, 'cold') || str_contains($defLower, 'freezer') || str_contains($defLower, 'meat') || str_contains(strtolower($p->category ?? ''), 'chilled') || str_contains(strtolower($p->category ?? ''), 'frozen')) {
                    $defWh = 'WH-COLD';
                } elseif (str_contains($defLower, 'bgc') || str_contains($defLower, 'pantry')) {
                    $defWh = 'WH-BGC';
                }

                if (isset($whBreakdown[$defWh])) {
                    $whBreakdown[$defWh]['on_hand'] += $unallocated;
                    $whBreakdown[$defWh]['locations'][] = [
                        'location_name' => $p->storage_location ?: 'Stock Zone A (Dry Goods)',
                        'qty' => $unallocated,
                    ];
                }
            }

            $primaryWh = 'WH-MAIN';
            $maxStockWh = -1;
            $primaryLoc = $p->storage_location ?: 'Stock Zone A';

            foreach ($whBreakdown as $wId => $wData) {
                if ($wData['on_hand'] > $maxStockWh) {
                    $maxStockWh = $wData['on_hand'];
                    $primaryWh = $wId;
                    if (!empty($wData['locations'])) {
                        $primaryLoc = $wData['locations'][0]['location_name'];
                    }
                }
            }

            $p->warehouse_breakdown = $whBreakdown;
            $p->primary_warehouse = $primaryWh;
            $p->primary_location = $primaryLoc;
            $p->available_to_promise = max(0, $currentStock + (float) $p->inbound_po_qty);

            return $p;
        });

        $atpMap = app(AtpCalculationService::class)->getSixBucketStockMap(
            $products->pluck('id')->map(fn ($id) => (int) $id)->all(),
            $activeBranch ? (int) $activeBranch->branch_id : null
        );
        $products = $products->map(function ($p) use ($atpMap) {
            $b = $atpMap[(int) $p->id] ?? null;
            if ($b) {
                $p->quarantined_qty = $b['quarantined_qty'];
                $p->reserved_qty = $b['reserved_qty'];
                $p->available_qty = $b['available_qty'];
                $p->in_transit_qty = $b['in_transit_qty'];
                $p->on_order_qty = $b['on_order_qty'];
                $p->future_demand_qty = $b['future_demand_qty'];
                $p->atp_qty = $b['atp_qty'];
                $p->available_to_promise = $b['atp_qty'];
            }
            return $p;
        });

        return [
            'products' => $products,
            'categories' => $categories,
            'ledger' => $ledger,
            'warehouses' => $warehouses,
            'storageAreas' => $storageAreas,
        ];
    }

    /**
     * Stock In / Receiving (GRN) Module
     */
    public function stockIn(Request $request): View
    {
        $purchaseOrders = PurchaseOrder::with('items')
            ->whereRaw("UPPER(TRIM(COALESCE(status, ''))) NOT IN ('DRAFT', 'DRAFT PO', 'PENDING APPROVAL', 'PENDING_APPROVAL', 'APPROVAL', 'CANCELLED', 'REFUSED', 'ARCHIVED')")
            ->orderByDesc('id')
            ->get();
        $vendors = ProcurementVendor::where('is_active', true)->orderBy('legal_name')->get();
        $products = InventoryItem::where('is_active', true)->orderBy('name')->get();
        $recentReceipts = GoodsReceipt::with('items')->orderByDesc('id')->take(200)->get();

        // Active company name for the printable GRN header (falls back to app name)
        $companyName = config('app.name', 'RMS');
        $activeCompanyForView = null;
        try {
            $activeCompanyForView = app(CompanyBranchContext::class)->getActiveCompany();
            if ($activeCompanyForView) {
                $companyName = $activeCompanyForView->company_trade_name ?: ($activeCompanyForView->company_legal_name ?: $companyName);
            }
        } catch (\Throwable $e) {
            // Context unavailable (e.g. no session) — keep fallback
        }

        return view('inventory.stock-in', [
            'companyName' => $companyName,
            'initialPurchaseOrders' => $purchaseOrders,
            'initialVendors' => $vendors,
            'initialProducts' => $products,
            'initialReceipts' => $recentReceipts,
            'initialWarehouses' => self::getDefaultWarehousesPayload(),
            'initialStorageAreas' => self::getDefaultStorageAreasPayload(),
            'initialMovementTypes' => self::getDefaultMovementTypesPayload(),
            'initialPutawayRules' => app(PutawayRuleService::class)->listRules($activeCompanyForView?->company_id)->values()->all(),
            'initialLandedCostVouchers' => LandedCostVoucher::with('allocations')->orderByDesc('id')->limit(60)->get(),
            'initialMatchBoard' => app(ThreeWayMatchService::class)->getMatchBoard(),
            'initialWarehouseBins' => WarehouseLocation::with('warehouse')->where('location_is_active', true)->orderBy('location_code')->get(['location_id', 'warehouse_id', 'location_code', 'location_name', 'is_quarantine']),
        ]);
    }

    /**
     * API: Stock In Initial Hydration Payload
     */
    public function apiGetStockInData(): JsonResponse
    {
        $purchaseOrders = PurchaseOrder::with('items')
            ->whereRaw("UPPER(TRIM(COALESCE(status, ''))) NOT IN ('DRAFT', 'DRAFT PO', 'PENDING APPROVAL', 'PENDING_APPROVAL', 'APPROVAL', 'CANCELLED', 'REFUSED', 'ARCHIVED')")
            ->orderByDesc('id')
            ->get();
        $vendors = ProcurementVendor::where('is_active', true)->orderBy('legal_name')->get();
        $products = InventoryItem::where('is_active', true)->orderBy('name')->get();
        $recentReceipts = GoodsReceipt::with('items')->orderByDesc('id')->take(200)->get();

        return response()->json([
            'success' => true,
            'data' => [
                'purchaseOrders' => $purchaseOrders,
                'vendors' => $vendors,
                'products' => $products,
                'goodsReceipts' => $recentReceipts,
                'warehouses' => self::getDefaultWarehousesPayload(),
                'storageAreas' => self::getDefaultStorageAreasPayload(),
                'movementTypes' => self::getDefaultMovementTypesPayload(),
                'putawayRules' => app(PutawayRuleService::class)->listRules()->values()->all(),
                'landedCostVouchers' => LandedCostVoucher::with('allocations')->orderByDesc('id')->limit(60)->get(),
                'matchBoard' => app(ThreeWayMatchService::class)->getMatchBoard(),
            ],
        ]);
    }


    /**
     * API: Receive Stock (PO fulfillment or Direct Receiving)
     * Strictly adheres to the 17-point Architectural Blueprint:
     * - Master Ledger System (SYS_LEDGER): Immutable append-only record with Before_Quantity & After_Quantity
     * - Atomic Database Transaction (Deferred Writes & Rollback Guard)
     * - Concurrency Guard: Lock rows with lockForUpdate()
     * - Bottom-up ledger state synchronization
     * - Server-side native user identity stamp
     */
    /**
     * Resolve deterministic UoM conversion ratio from source unit to target unit.
     * Queries active UnitOfMeasure rows first, then falls back to industry standards and explicit multipliers.
     */
    private static function resolveUomConversionRatio(?string $fromUom, ?string $toUom, ?float $explicitMultiplier = null): float
    {
        if ($explicitMultiplier !== null && $explicitMultiplier > 0 && abs($explicitMultiplier - 1.0) > 0.000001) {
            return $explicitMultiplier;
        }

        $fromKey = strtoupper(trim((string) $fromUom));
        $toKey = strtoupper(trim((string) $toUom));

        $aliasMap = [
            'GRAM' => 'G', 'GRAMS' => 'G', 'G' => 'G',
            'KG' => 'KG', 'KILO' => 'KG', 'KILOGRAM' => 'KG', 'KILOGRAMS' => 'KG',
            'MG' => 'MG', 'MILLIGRAM' => 'MG', 'MILLIGRAMS' => 'MG',
            'LB' => 'LB', 'LBS' => 'LB', 'POUND' => 'LB', 'POUNDS' => 'LB',
            'SACK' => 'SACK', 'SACKS' => 'SACK', 'BAG25' => 'SACK',
            'ML' => 'ML', 'MILLILITER' => 'ML', 'MILLILITRE' => 'ML',
            'L' => 'L', 'LITER' => 'L', 'LITERS' => 'L', 'LITRE' => 'L', 'LITRES' => 'L',
            'GAL' => 'GAL', 'GALLON' => 'GAL', 'GALLONS' => 'GAL',
            'PCS' => 'PCS', 'PC' => 'PCS', 'PIECE' => 'PCS', 'PIECES' => 'PCS', 'UNIT' => 'PCS',
            'DOZ' => 'DOZ', 'DOZEN' => 'DOZ',
        ];

        $normFrom = $aliasMap[$fromKey] ?? $fromKey;
        $normTo = $aliasMap[$toKey] ?? $toKey;

        if ($normFrom === '' || $normTo === '' || $normFrom === $normTo) {
            return ($explicitMultiplier !== null && $explicitMultiplier > 0) ? $explicitMultiplier : 1.0;
        }

        // Check active UnitOfMeasure registry when seeded in database
        try {
            $units = UnitOfMeasure::where('uom_is_active', true)->get()->keyBy(fn ($u) => strtoupper(trim((string) $u->uom_code)));
            $fromModel = $units->get($fromKey) ?? $units->get($normFrom);
            $toModel = $units->get($toKey) ?? $units->get($normTo);
            if ($fromModel && $toModel && strtoupper((string) $fromModel->uom_category) === strtoupper((string) $toModel->uom_category)) {
                $fromRatio = (float) $fromModel->base_ratio;
                $toRatio = (float) $toModel->base_ratio;
                if ($fromRatio > 0 && $toRatio > 0) {
                    return $fromRatio / $toRatio;
                }
            }
        } catch (\Throwable $e) {
            // Fall through to deterministic conversion table
        }

        // Standard dimensional fallback table (grams, milliliters, pieces)
        $dimensions = [
            'MG'   => ['dim' => 'MASS',   'factor' => 0.001],
            'G'    => ['dim' => 'MASS',   'factor' => 1.0],
            'KG'   => ['dim' => 'MASS',   'factor' => 1000.0],
            'LB'   => ['dim' => 'MASS',   'factor' => 453.59237],
            'SACK' => ['dim' => 'MASS',   'factor' => 25000.0],
            'ML'   => ['dim' => 'VOLUME', 'factor' => 1.0],
            'L'    => ['dim' => 'VOLUME', 'factor' => 1000.0],
            'GAL'  => ['dim' => 'VOLUME', 'factor' => 3785.41],
            'PCS'  => ['dim' => 'COUNT',  'factor' => 1.0],
            'DOZ'  => ['dim' => 'COUNT',  'factor' => 12.0],
        ];

        if (isset($dimensions[$normFrom], $dimensions[$normTo]) && $dimensions[$normFrom]['dim'] === $dimensions[$normTo]['dim']) {
            return $dimensions[$normFrom]['factor'] / $dimensions[$normTo]['factor'];
        }

        return ($explicitMultiplier !== null && $explicitMultiplier > 0) ? $explicitMultiplier : 1.0;
    }

    public function apiReceiveStock(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'po_number' => 'nullable|string|max:50',
            'vendor_id' => 'nullable|string|max:100',
            'vendor_name' => 'required|string|max:255',
            'vendor_trade_name' => 'nullable|string|max:255',
            'warehouse_id' => 'nullable|string|max:50',
            'movement_type_id' => 'nullable|string|max:50',
            'delivery_slip' => 'nullable|string|max:100',
            'carrier' => 'nullable|string|max:255',
            'reason_code' => 'nullable|string|max:100',
            'delivery_location' => 'required|string|max:255',
            'expected_delivery' => 'nullable|date',
            'received_at' => 'nullable|date',
            'backorder_policy' => 'nullable|string|in:CREATE_BACKORDER,SHORT_CLOSE',
            'intake_uuid' => 'nullable|string|max:100',
            'supervisor_override' => 'nullable|boolean',
            'variance_reason_code' => 'nullable|string|max:255',
            'qty_over_tolerance_pct' => 'nullable|numeric|min:0|max:100',
            'price_variance_tolerance_pct' => 'nullable|numeric|min:0|max:100',
            'use_mac' => 'nullable|boolean',
            'items' => 'required|array|min:1',
            'items.*.purchase_order_item_id' => 'nullable',
            'items.*.sku' => 'required|string|max:100',
            'items.*.name' => 'required|string|max:255',
            'items.*.unit' => 'nullable|string|max:50',
            'items.*.uom_multiplier' => 'nullable|numeric|min:0.0001',
            'items.*.received_qty' => 'required|numeric|min:0',
            'items.*.rejected_qty' => 'nullable|numeric|min:0',
            'items.*.rejection_reason' => 'nullable|string|max:255',
            'items.*.quarantine_location' => 'nullable|string|max:255',
            'items.*.unit_cost' => 'nullable|numeric|min:0',
            'items.*.storage_location' => 'nullable|string|max:255',
            'items.*.lot_number' => 'nullable|string|max:100',
            'items.*.expiry_date' => 'nullable|date',
            'items.*.notes' => 'nullable|string|max:500',
        ]);

        // Ensure at least one item has non-zero accepted or rejected quantity
        $hasPositiveMovement = collect($validated['items'])->some(function ($it) {
            return ((float) ($it['received_qty'] ?? 0) + (float) ($it['rejected_qty'] ?? 0)) > 0;
        });
        if (!$hasPositiveMovement) {
            return response()->json([
                'success' => false,
                'message' => 'At least one item must have an accepted or rejected quantity greater than zero.',
            ], 422);
        }

        // Accounting Period Lock Guard (Phase 1 Policy Engine)
        $branchCtxPolicy = app(CompanyBranchContext::class);
        $activeBranchPolicy = $branchCtxPolicy->getActiveBranch();
        $policyCompanyId = $activeBranchPolicy?->company_id !== null ? (int) $activeBranchPolicy->company_id : null;
        try {
            app(InventoryPolicyService::class)->assertOpenAccountingPeriod(
                $policyCompanyId,
                (string) ($validated['received_at'] ?? now()->toDateString())
            );
        } catch (DomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        // Idempotency Shield (Pillar 3 Rule 10)
        if (!empty($validated['intake_uuid'])) {
            $idempotencyKey = 'rms_intake_tx_' . $validated['intake_uuid'];
            if (!\Illuminate\Support\Facades\Cache::add($idempotencyKey, true, 60)) {
                return response()->json([
                    'success' => true,
                    'message' => 'Intake already received and recorded (idempotent replay prevented).',
                ]);
            }
        }

        return DB::transaction(function () use ($validated, $request) {
            $year = date('Y');
            $prefix = !empty($validated['po_number']) ? 'GRN' : 'DIR-REC';
            $grnPrefix = "{$prefix}-{$year}-";

            // FIX-02: Collision-safe sequential GRN voucher numbering under transaction lock
            $latestGrn = GoodsReceipt::where('grn_number', 'like', "{$grnPrefix}%")->lockForUpdate()->orderByDesc('id')->first();
            $nextSeq = 1;
            if ($latestGrn && preg_match('/-(\d+)$/', (string) $latestGrn->grn_number, $m)) {
                $nextSeq = ((int) $m[1]) + 1;
            } else {
                $nextSeq = GoodsReceipt::whereYear('created_at', $year)->count() + 1;
            }
            do {
                $grnNumber = sprintf('%s%04d', $grnPrefix, $nextSeq++);
            } while (GoodsReceipt::where('grn_number', $grnNumber)->exists());

            $po = null;
            if (!empty($validated['po_number'])) {
                $po = PurchaseOrder::where('po_number', $validated['po_number'])->lockForUpdate()->first();
                if (!$po) {
                    return response()->json([
                        'success' => false,
                        'message' => "Purchase Order {$validated['po_number']} not found.",
                    ], 404);
                }

                // FIX-02: Enforce PO approval gate & reject closed/cancelled POs before Stock In receiving
                $poStatusUpper = strtoupper(trim((string) $po->status));
                if (in_array($poStatusUpper, ['DRAFT', 'DRAFT PO', 'PENDING APPROVAL', 'PENDING_APPROVAL', 'APPROVAL'], true)) {
                    return response()->json([
                        'success' => false,
                        'message' => "Purchase Order {$po->po_number} is still in {$po->status} status and must be Approved / Issued in Purchase Orders before Stock In receiving.",
                    ], 422);
                }
                if (in_array($poStatusUpper, ['FULLY RECEIVED', 'FULFILLED', 'CANCELLED', 'REFUSED', 'SHORT-CLOSED'], true)) {
                    return response()->json([
                        'success' => false,
                        'message' => "Purchase Order {$po->po_number} is already {$po->status} and cannot receive additional stock.",
                    ], 422);
                }

                if (!empty($validated['expected_delivery'])) {
                    $po->expected_delivery = $validated['expected_delivery'];
                    $po->save();
                }
            }

            $supervisorOverride = (bool) ($validated['supervisor_override'] ?? $request->boolean('supervisor_override'));
            $varianceReason = trim((string) ($validated['variance_reason_code'] ?? ''));
            $qtyTolerancePct = (float) ($validated['qty_over_tolerance_pct'] ?? 0.0);
            $priceTolerancePct = (float) ($validated['price_variance_tolerance_pct'] ?? 2.0);
            $hasOverrideReason = $supervisorOverride && $varianceReason !== '';

            // Stamped native user identity (Pillar 4 Rule 15)
            $performedBy = auth()->user()->name ?? auth()->user()->email ?? 'Warehouse Logistics Supervisor';
            $now = now();
            $receivedAt = !empty($validated['received_at'])
                ? \Carbon\Carbon::parse($validated['received_at'])->setTimeFrom($now)
                : $now;

            $receiptNotes = $po ? "Fulfillment for PO {$po->po_number}" : 'Direct inbound stock receiving';
            if ($hasOverrideReason) {
                $receiptNotes .= " | Supervisor Variance Override: {$varianceReason}";
            }

            $branchCtxIn = app(CompanyBranchContext::class);
            $activeBranchIn = $branchCtxIn->getActiveBranch() ?? CanonicalBranch::active()->orderBy('branch_id')->first();
            $activeCompanyIn = $branchCtxIn->getActiveCompany();
            $inCompanyId = $activeCompanyIn?->company_id ?? ($activeBranchIn?->company_id !== null ? (int) $activeBranchIn->company_id : null);
            $inBranchId = $activeBranchIn?->branch_id !== null ? (int) $activeBranchIn->branch_id : null;
            $inWarehouseId = $activeBranchIn
                ? Warehouse::where('branch_id', $activeBranchIn->branch_id)->where('warehouse_is_active', true)->orderByDesc('is_default')->value('warehouse_id')
                : null;

            // Create Goods Receipt Header
            $receipt = GoodsReceipt::create([
                'company_id' => $inCompanyId,
                'branch_id' => $inBranchId,
                'warehouse_id' => $inWarehouseId,
                'grn_number' => $grnNumber,
                'purchase_order_id' => $po ? $po->id : null,
                'po_number' => $validated['po_number'] ?? null,
                'vendor_id' => $validated['vendor_id'] ?? null,
                'vendor_name' => $validated['vendor_name'],
                'vendor_trade_name' => $validated['vendor_trade_name'] ?? null,
                'delivery_slip_no' => $validated['delivery_slip'] ?? null,
                'carrier_name' => $validated['carrier'] ?? null,
                'reason_code' => $validated['reason_code'] ?? ($po ? 'Standard PO Delivery' : 'Direct Inbound Intake'),
                'delivery_location' => $validated['delivery_location'],
                'settlement_mode' => $po ? 'PURCHASE_ORDER' : 'IMMEDIATE_COD',
                'payment_method' => 'Trade Credit (Net 30/15)',
                'payment_ref' => null,
                'freight_cost' => 0.00,
                'customs_cost' => 0.00,
                'handling_cost' => 0.00,
                'total_landed_costs' => 0.00,
                'items_subtotal' => 0.00,
                'gross_total' => 0.00,
                'received_at' => $receivedAt,
                'received_by' => $performedBy,
                'status' => 'COMPLETED',
                'notes' => $receiptNotes,
            ]);

            // High-Performance Vectorized Batching (Pillar 2 Rule 5)
            $skus = collect($validated['items'])->pluck('sku')->unique()->toArray();

            // Pre-fetch all relevant inventory items with locks in 1 query
            $inventoryItems = InventoryItem::whereIn('sku', $skus)->lockForUpdate()->get()->keyBy('sku');

            // Pre-fetch all PO lines with locks (by ID, avoiding duplicate-SKU key collapse)
            $allPoLines = $po
                ? PurchaseOrderItem::where('purchase_order_id', $po->id)->lockForUpdate()->get()
                : collect();

            $receiptItemsToInsert = [];
            $ledgerEntriesToInsert = [];
            $itemsToSave = [];
            $poItemsToSave = [];
            $branchStockDeltas = [];
            $acceptedLayerPayloads = [];
            $itemsSubtotal = 0.00;
            $putawaySvc = app(PutawayRuleService::class);

            foreach ($validated['items'] as $itemData) {
                $sku = trim($itemData['sku']);
                $acceptedQty = max(0.0, (float) ($itemData['received_qty'] ?? 0));
                $rejectedQty = max(0.0, (float) ($itemData['rejected_qty'] ?? 0));
                if (($acceptedQty + $rejectedQty) <= 0) {
                    continue;
                }

                // Resolve Inventory Item
                $invItem = $inventoryItems->get($sku);
                if (!$invItem) {
                    $invItem = InventoryItem::create([
                        'sku' => $sku,
                        'name' => $itemData['name'],
                        'category' => 'Raw Ingredients',
                        'uom' => $itemData['unit'] ?? 'Kg',
                        'cost_price' => 0.00,
                        'selling_price' => 0.00,
                        'current_stock' => 0.00,
                        'min_stock' => 10.00,
                        'max_stock' => 100.00,
                        'storage_location' => $itemData['storage_location'] ?? $validated['delivery_location'],
                        'is_active' => true,
                    ]);
                    $inventoryItems->put($sku, $invItem);
                }

                $receiptUom = $itemData['unit'] ?? $invItem->uom ?? 'PCS';
                $explicitMultiplier = isset($itemData['uom_multiplier']) && is_numeric($itemData['uom_multiplier'])
                    ? (float) $itemData['uom_multiplier']
                    : null;

                // FIX-01: Resolve deterministic conversion to Item Master Base UoM
                $multiplier = self::resolveUomConversionRatio($receiptUom, $invItem->uom, $explicitMultiplier);
                $baseQty = round($acceptedQty * $multiplier, 4);
                $rejectedBaseQty = round($rejectedQty * $multiplier, 4);

                // FIX-05: Match PO line by purchase_order_item_id first, then by SKU (preferring lines with remaining balance)
                $poItem = null;
                if ($allPoLines->isNotEmpty()) {
                    if (!empty($itemData['purchase_order_item_id'])) {
                        $poItem = $allPoLines->firstWhere('id', $itemData['purchase_order_item_id']);
                    }
                    if (!$poItem) {
                        $poItem = $allPoLines->first(function ($pl) use ($sku) {
                            return $pl->sku === $sku && ((float) $pl->received_quantity < (float) $pl->quantity);
                        }) ?? $allPoLines->firstWhere('sku', $sku);
                    }
                }

                // Resolve unit cost & enforce PO variance + over-receipt gates (FIX-03)
                $submittedCost = (isset($itemData['unit_cost']) && is_numeric($itemData['unit_cost']) && (float) $itemData['unit_cost'] > 0)
                    ? (float) $itemData['unit_cost']
                    : null;

                $unitCost = (float) ($invItem->cost_price ?? 0);
                if ($poItem) {
                    $poUomRatio = self::resolveUomConversionRatio($receiptUom, $poItem->uom, null);
                    $poNormalizedAccepted = round($acceptedQty * $poUomRatio, 4);
                    $poNormalizedRejected = round($rejectedQty * $poUomRatio, 4);
                    $remainingPoQty = max(0.0, (float) $poItem->quantity - (float) $poItem->received_quantity);
                    $maxAllowedPoQty = ($remainingPoQty * (1.0 + ($qtyTolerancePct / 100.0))) + 0.0001;

                    if ($poNormalizedAccepted > $maxAllowedPoQty && !$hasOverrideReason) {
                        throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                            'success' => false,
                            'message' => "Over-receipt blocked for SKU {$sku}: trying to receive {$poNormalizedAccepted} {$poItem->uom} against remaining PO balance of {$remainingPoQty} {$poItem->uom} (tolerance {$qtyTolerancePct}%). Supervisor override & variance_reason_code required.",
                        ], 422));
                    }

                    $poContractPrice = (float) ($poItem->unit_price ?? 0);
                    if ($submittedCost !== null && $poContractPrice > 0) {
                        $expectedReceiptCost = $poContractPrice * $poUomRatio;
                        $priceVariancePct = $expectedReceiptCost > 0
                            ? (abs($submittedCost - $expectedReceiptCost) / $expectedReceiptCost) * 100.0
                            : 0.0;

                        if ($priceVariancePct > ($priceTolerancePct + 0.0001) && !$hasOverrideReason) {
                            $roundedVar = round($priceVariancePct, 2);
                            throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                                'success' => false,
                                'message' => "Price variance blocked for SKU {$sku}: dock cost deviates {$roundedVar}% from PO contract price (limit ±{$priceTolerancePct}%). Supervisor override & variance_reason_code required.",
                            ], 422));
                        }
                        $unitCost = $submittedCost;
                    } elseif ($poContractPrice > 0) {
                        $unitCost = $poContractPrice * $poUomRatio;
                    } elseif ($submittedCost !== null) {
                        $unitCost = $submittedCost;
                    }

                    // Update PO Item in memory using PO-normalized quantities
                    $poItem->received_quantity = (float) $poItem->received_quantity + $poNormalizedAccepted;
                    $poItem->rejected_quantity = (float) ($poItem->rejected_quantity ?? 0) + $poNormalizedRejected;
                    $poItem->status = ($poItem->received_quantity >= (float) $poItem->quantity) ? 'FULFILLED' : 'PARTIAL';
                    $poItemsToSave[$poItem->id] = $poItem;
                } elseif ($submittedCost !== null) {
                    $unitCost = $submittedCost;
                }

                $totalCost = round($acceptedQty * $unitCost, 2);
                $itemsSubtotal += $totalCost;

                // Base unit cost & Moving Average Cost (MAC) update on Item Master (FIX-01)
                $baseUnitCost = $multiplier > 0 ? round($unitCost / $multiplier, 6) : $unitCost;
                $oldStock = max(0.0, (float) $invItem->current_stock);
                $oldCost = max(0.0, (float) ($invItem->cost_price ?? 0));

                if ($acceptedQty > 0 && $unitCost > 0) {
                    if (($po || $request->boolean('use_mac')) && ($oldStock + $baseQty) > 0 && $oldCost > 0) {
                        $invItem->cost_price = round((($oldStock * $oldCost) + ($baseQty * $baseUnitCost)) / ($oldStock + $baseQty), 2);
                    } else {
                        $invItem->cost_price = round($baseUnitCost, 2);
                    }
                }

                $rejectionReason = trim((string) ($itemData['rejection_reason'] ?? '')) ?: null;
                $quarantineLoc = trim((string) ($itemData['quarantine_location'] ?? '')) ?: 'Inbound Quarantine & Vendor Return Cage';
                $resolvedPutaway = $putawaySvc->resolvePutawayLocation($invItem, $inWarehouseId, null, null, $inCompanyId);

                // Prepare Receipt Item row (FIX-04)
                $receiptItemsToInsert[] = [
                    'goods_receipt_id' => $receipt->id,
                    'purchase_order_item_id' => $poItem ? $poItem->id : null,
                    'sku' => $sku,
                    'item_name' => $itemData['name'],
                    'uom' => $invItem->uom ?: $receiptUom,
                    'purchasing_uom' => $receiptUom,
                    'uom_multiplier' => $multiplier,
                    'received_qty' => $acceptedQty,
                    'accepted_qty' => $acceptedQty,
                    'rejected_qty' => $rejectedQty,
                    'rejection_reason' => $rejectedQty > 0 ? ($rejectionReason ?? 'Failed QC Inspection') : null,
                    'quarantine_location' => $rejectedQty > 0 ? $quarantineLoc : null,
                    'base_qty' => $baseQty,
                    'unit_cost' => round($unitCost, 2),
                    'total_cost' => $totalCost,
                    'lot_number' => $itemData['lot_number'] ?? null,
                    'expiry_date' => $itemData['expiry_date'] ?? null,
                    'putaway_location_id' => $resolvedPutaway['location_id'] ?? null,
                    'putaway_location_code' => $resolvedPutaway['location_code'] ?? null,
                    'putaway_rule_id' => $resolvedPutaway['rule_id'] ?? null,
                    'notes' => $itemData['notes'] ?? null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                $targetLocation = !empty($itemData['storage_location']) ? $itemData['storage_location'] : $validated['delivery_location'];

                // Prepare Master Ledger (SYS_LEDGER) immutable row for ACCEPTED stock
                if ($acceptedQty > 0) {
                    $beforeQty = (float) $invItem->current_stock;
                    $afterQty = $beforeQty + $baseQty;
                    $invItem->current_stock = $afterQty;
                    $itemsToSave[$invItem->id] = $invItem;
                    $branchStockDeltas[$invItem->id] = [
                        'qty' => ($branchStockDeltas[$invItem->id]['qty'] ?? 0.0) + $baseQty,
                        'unit_cost' => round($baseUnitCost, 4),
                    ];
                    $acceptedLayerPayloads[] = [
                        'item' => $invItem,
                        'base_qty' => $baseQty,
                        'base_unit_cost' => round($baseUnitCost, 6),
                        'line_value' => $totalCost,
                        'lot_number' => $itemData['lot_number'] ?? null,
                        'location_id' => $resolvedPutaway['location_id'] ?? null,
                    ];

                    $noteSuffix = $hasOverrideReason ? " | Variance Override: {$varianceReason}" : '';
                    $ledgerEntriesToInsert[] = [
                        'transaction_uuid' => (string) Str::uuid(),
                        'branch_id' => $inBranchId,
                        'sku' => $sku,
                        'inventory_item_id' => $invItem->id,
                        'item_name' => $invItem->name,
                        'transaction_type' => $po ? 'PURCHASE_RECEIPT' : 'DIRECT_RECEIVING',
                        'reference_type' => 'goods_receipts',
                        'reference_id' => $receipt->id,
                        'reference_no' => $receipt->grn_number,
                        'before_quantity' => $beforeQty,
                        'quantity_change' => $baseQty,
                        'after_quantity' => $afterQty,
                        'unit_cost' => round($baseUnitCost, 2),
                        'total_value' => $totalCost,
                        'batch_lot_no' => $itemData['lot_number'] ?? null,
                        'expiry_date' => $itemData['expiry_date'] ?? null,
                        'storage_location' => $targetLocation,
                        'performed_by' => $performedBy,
                        'notes' => "Dock intake under {$receipt->grn_number}" . ($po ? " (PO: {$po->po_number})" : '') . " | Target: {$targetLocation}{$noteSuffix}",
                        'created_at' => $receivedAt,
                    ];
                }

                // FIX-04: Segregated Quarantine Hold Ledger Entry for REJECTED / DAMAGED units
                if ($rejectedQty > 0) {
                    $currActive = (float) $invItem->current_stock;
                    $reasonTxt = $rejectionReason ?? 'Failed QC Inspection';
                    $ledgerEntriesToInsert[] = [
                        'transaction_uuid' => (string) Str::uuid(),
                        'branch_id' => $inBranchId,
                        'sku' => $sku,
                        'inventory_item_id' => $invItem->id,
                        'item_name' => $invItem->name,
                        'transaction_type' => 'QUARANTINE_HOLD',
                        'reference_type' => 'goods_receipts',
                        'reference_id' => $receipt->id,
                        'reference_no' => $receipt->grn_number,
                        'before_quantity' => $currActive,
                        'quantity_change' => 0.00,
                        'after_quantity' => $currActive,
                        'unit_cost' => round($baseUnitCost, 2),
                        'total_value' => round($rejectedQty * $unitCost, 2),
                        'batch_lot_no' => $itemData['lot_number'] ?? null,
                        'expiry_date' => $itemData['expiry_date'] ?? null,
                        'storage_location' => $quarantineLoc,
                        'performed_by' => $performedBy,
                        'notes' => "QC Rejected/Quarantined {$rejectedBaseQty} {$invItem->uom} ({$rejectedQty} {$receiptUom}) under {$receipt->grn_number}" . ($po ? " (PO: {$po->po_number})" : '') . " | Reason: {$reasonTxt}",
                        'created_at' => $receivedAt,
                    ];
                }
            }

            // 1-Shot Batch Inserts
            if (!empty($receiptItemsToInsert)) {
                GoodsReceiptItem::insert($receiptItemsToInsert);
            }
            if (!empty($ledgerEntriesToInsert)) {
                StockLedger::insert($ledgerEntriesToInsert);
            }

            // Bulk Save In-Memory Updated Models
            $costTouchedItemIds = [];
            foreach ($itemsToSave as $itSave) {
                $itSave->save();
                $costTouchedItemIds[] = (int) $itSave->id;
            }
            if (!empty($costTouchedItemIds)) {
                $this->recalculateBomsForItemIds($costTouchedItemIds);
            }
            foreach ($poItemsToSave as $piSave) {
                $piSave->save();
            }

            // Update receipt financials
            $receipt->items_subtotal = $itemsSubtotal;
            $receipt->gross_total = $itemsSubtotal;
            $receipt->save();

            if (!empty($branchStockDeltas)) {
                $branchCtx = app(CompanyBranchContext::class);
                $targetBranch = $branchCtx->getActiveBranch() ?? CanonicalBranch::active()->orderBy('branch_id')->first();
                if ($targetBranch) {
                    app(BranchStockService::class)->creditBranchOnStockIn(
                        (int) $targetBranch->branch_id,
                        $branchStockDeltas,
                        $targetBranch->company_id !== null ? (int) $targetBranch->company_id : null
                    );
                }
            }

            // Update Purchase Order overall status with Backorder Policy
            if ($po) {
                $allPoItems = PurchaseOrderItem::where('purchase_order_id', $po->id)->get();
                $allFulfilled = $allPoItems->every(function ($it) {
                    return (float) $it->received_quantity >= (float) $it->quantity;
                });
                $anyReceived = $allPoItems->some(function ($it) {
                    return (float) $it->received_quantity > 0;
                });

                $policy = $validated['backorder_policy'] ?? 'CREATE_BACKORDER';

                if ($allFulfilled || $policy === 'SHORT_CLOSE') {
                    $po->status = 'Fully Received';
                } elseif ($anyReceived) {
                    $po->status = 'Partially Received';
                }
                $po->save();
            }

            if (!empty($acceptedLayerPayloads)) {
                app(GrnHardeningService::class)->recordCostLayersAndGlForPostedReceipt(
                    $receipt,
                    $acceptedLayerPayloads,
                    $inCompanyId,
                    $inBranchId,
                    $performedBy
                );
            }

            return response()->json([
                'success' => true,
                'message' => "Successfully received into inventory. Voucher {$receipt->grn_number} created and posted to Stock Ledger.",
                'grn_number' => $receipt->grn_number,
                'po_number' => $receipt->po_number,
                'received_at' => $receipt->received_at->toIso8601String(),
                'items_count' => count($receiptItemsToInsert),
            ]);
        });
    }

    public function begBalance(
        OpeningStockService $openingSvc,
        MasterDataImportService $importSvc,
        CompanyBranchContext $branchCtx
    ): View {
        $activeBranch = $branchCtx->getActiveBranch();
        $activeCompany = $branchCtx->getActiveCompany();
        $companyId = $activeCompany?->company_id ?? ($activeBranch?->company_id !== null ? (int) $activeBranch->company_id : null);
        $branchId = $activeBranch?->branch_id !== null ? (int) $activeBranch->branch_id : null;

        $batches = OpeningStockBatch::with('lines')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (OpeningStockBatch $b) => $this->formatOpeningStockBatch($b))
            ->values()
            ->all();

        $items = InventoryItem::query()
            ->where(function ($q) {
                $q->whereNull('lifecycle_status')->orWhere('lifecycle_status', '!=', 'OBSOLETE');
            })
            ->where(function ($q) {
                $q->whereNull('inventory_class')->orWhere('inventory_class', '!=', 'SERVICE');
            })
            ->orderBy('name')
            ->get(['id', 'sku', 'name', 'uom', 'cost_price', 'category', 'inventory_class', 'lifecycle_status']);

        $warehouses = Warehouse::where('warehouse_is_active', true)
            ->orderBy('warehouse_name')
            ->get(['warehouse_id', 'warehouse_code', 'warehouse_name', 'warehouse_type', 'branch_id']);

        $locations = WarehouseLocation::where('location_is_active', true)
            ->orderBy('location_code')
            ->get(['location_id', 'warehouse_id', 'location_code', 'location_name', 'zone', 'aisle', 'rack', 'shelf', 'bin', 'is_quarantine']);

        $offsetAccounts = $openingSvc->listOffsetAccountOptions($companyId);
        $defaultOffsetId = collect($offsetAccounts)->firstWhere('is_default', true)['account_id']
            ?? ($offsetAccounts[0]['account_id'] ?? null);

        $importLogs = InventoryImportLog::orderByDesc('id')
            ->limit(30)
            ->get();

        return view('inventory.beg-balance', [
            'initialBatches' => $batches,
            'initialItems' => $items,
            'initialWarehouses' => $warehouses,
            'initialLocations' => $locations,
            'initialOffsetAccounts' => $offsetAccounts,
            'defaultOffsetAccountId' => $defaultOffsetId,
            'initialImportEntities' => array_values($importSvc->getEntityDefinitions()),
            'initialImportLogs' => $importLogs,
            'activeCompanyId' => $companyId,
            'activeBranchId' => $branchId,
        ]);
    }

    public function stockOut(): View
    {
        $orderTypeFilter = request()->query('order_type');
        $ordersQuery = StockOutOrder::with(['items', 'vendor', 'salesOrder'])->orderByDesc('id');
        if (!empty($orderTypeFilter)) {
            $ordersQuery->where('order_type', strtoupper(trim((string) $orderTypeFilter)));
        }
        $orders = $ordersQuery->get();
        $products = InventoryItem::where('is_active', true)->orderBy('name')->get();
        $vendors = ProcurementVendor::where('is_active', true)->orderBy('legal_name')->get();
        $categories = InventoryCategory::where('is_active', true)->orderBy('name')->get();

        $companyName = config('app.name', 'RMS');
        try {
            $activeCompany = app(\App\Services\CompanyBranchContext::class)->getActiveCompany();
            if ($activeCompany) {
                $companyName = $activeCompany->company_trade_name ?: ($activeCompany->company_legal_name ?: $companyName);
            }
        } catch (\Throwable $e) {
            // Context unavailable — keep fallback
        }

        return view('inventory.stock-out', [
            'companyName' => $companyName,
            'initialOrders' => $orders,
            'initialProducts' => $products,
            'initialVendors' => $vendors,
            'initialCategories' => $categories,
            'initialWarehouses' => self::getDefaultWarehousesPayload(),
            'initialStorageAreas' => self::getDefaultStorageAreasPayload(),
            'initialMovementTypes' => self::getDefaultMovementTypesPayload(),
            'initialWaves' => OutboundPickWave::with(['waveOrders', 'tasks'])->orderByDesc('id')->limit(60)->get(),
            'initialReservations' => StockReservation::orderByDesc('id')->limit(100)->get(),
            'initialKitBoms' => BillOfMaterials::with('items')->where('is_active', true)->where('explode_on_sale', true)->get(),
        ]);
    }

    /**
     * API: Stock Out Initial Hydration Payload
     */
    public function apiGetStockOutData(): JsonResponse
    {
        $orders = StockOutOrder::with(['items', 'vendor', 'salesOrder'])->orderByDesc('id')->get();
        $products = InventoryItem::where('is_active', true)->orderBy('name')->get();
        $vendors = ProcurementVendor::where('is_active', true)->orderBy('legal_name')->get();
        $categories = InventoryCategory::where('is_active', true)->orderBy('name')->get();

        $stats = [
            'totalOrders' => $orders->count(),
            'draftCount' => $orders->where('status', 'DRAFT')->count(),
            'pickingCount' => $orders->whereIn('status', ['PICKING', 'PACKED'])->count(),
            'shippedCount' => $orders->where('status', 'SHIPPED')->count(),
            'totalValueDispatched' => (float) $orders->where('status', 'SHIPPED')->sum('total_cost_value'),
        ];

        return response()->json([
            'success' => true,
            'data' => [
                'orders' => $orders,
                'products' => $products,
                'vendors' => $vendors,
                'categories' => $categories,
                'warehouses' => self::getDefaultWarehousesPayload(),
                'storageAreas' => self::getDefaultStorageAreasPayload(),
                'movementTypes' => self::getDefaultMovementTypesPayload(),
                'waves' => OutboundPickWave::with(['waveOrders', 'tasks'])->orderByDesc('id')->limit(60)->get(),
                'reservations' => StockReservation::orderByDesc('id')->limit(100)->get(),
                'stats' => $stats,
            ],
        ]);
    }

    /**
     * API: Create Stock Out Draft Requisition
     */
    public function apiCreateStockOutDraft(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'order_type' => 'required|string|max:50',
            'destination_type' => 'nullable|string|max:50',
            'destination_location' => 'required|string|max:255',
            'vendor_id' => 'nullable|integer',
            'vendor_name' => 'nullable|string|max:255',
            'requested_by' => 'required|string|max:255',
            'department' => 'nullable|string|max:100',
            'priority' => 'nullable|string|max:50',
            'reference_no' => 'nullable|string|max:100',
            'required_at' => 'nullable|date',
            'notes' => 'nullable|string|max:1000',
            'items' => 'required|array|min:1',
            'items.*.sku' => 'required|string|max:100',
            'items.*.inventory_item_id' => 'nullable|integer',
            'items.*.item_name' => 'required|string|max:255',
            'items.*.category' => 'nullable|string|max:100',
            'items.*.uom' => 'nullable|string|max:50',
            'items.*.requested_qty' => 'required|numeric|min:0.001',
            'items.*.packed_qty' => 'nullable|numeric|min:0',
            'items.*.batch_lot_no' => 'nullable|string|max:100',
            'items.*.unit_cost' => 'required|numeric|min:0',
            'items.*.storage_location' => 'nullable|string|max:255',
            'items.*.notes' => 'nullable|string|max:500',
        ]);

        return DB::transaction(function () use ($validated) {
            $year = date('Y');
            $seq = StockOutOrder::whereYear('created_at', $year)->count() + 1;
            do {
                $orderNumber = sprintf('SO-%s-%04d', $year, $seq);
                $seq++;
            } while (StockOutOrder::where('order_number', $orderNumber)->exists());

            $totalItemsCount = count($validated['items']);
            $totalRequestedQty = 0.00;
            $totalPackedQty = 0.00;
            $totalCostValue = 0.00;

            foreach ($validated['items'] as $item) {
                $qty = (float) $item['requested_qty'];
                $packed = (float) ($item['packed_qty'] ?? 0.00);
                $cost = (float) $item['unit_cost'];
                $totalRequestedQty += $qty;
                $totalPackedQty += $packed;
                $totalCostValue += ($qty * $cost);
            }

            $order = StockOutOrder::create([
                'order_number' => $orderNumber,
                'order_type' => $validated['order_type'],
                'status' => 'DRAFT',
                'priority' => $validated['priority'] ?? 'NORMAL',
                'destination_type' => $validated['destination_type'] ?? 'INTERNAL_KITCHEN',
                'destination_location' => $validated['destination_location'],
                'vendor_id' => $validated['vendor_id'] ?? null,
                'vendor_name' => $validated['vendor_name'] ?? null,
                'requested_by' => $validated['requested_by'],
                'department' => $validated['department'] ?? 'Kitchen Operations',
                'reference_no' => $validated['reference_no'] ?? null,
                'required_at' => $validated['required_at'] ?? null,
                'total_items_count' => $totalItemsCount,
                'total_requested_qty' => $totalRequestedQty,
                'total_packed_qty' => $totalPackedQty,
                'total_cost_value' => $totalCostValue,
                'notes' => $validated['notes'] ?? null,
            ]);

            // Vectorized pre-fetch to avoid N+1 queries inside loop
            $skus = collect($validated['items'])->pluck('sku')->filter()->unique()->values()->all();
            $itemIds = collect($validated['items'])->pluck('inventory_item_id')->filter()->unique()->values()->all();
            $invItemsBySku = InventoryItem::whereIn('sku', $skus)->get()->keyBy('sku');
            $invItemsById = !empty($itemIds) ? InventoryItem::whereIn('id', $itemIds)->get()->keyBy('id') : collect();

            foreach ($validated['items'] as $item) {
                $invItem = !empty($item['inventory_item_id'])
                    ? ($invItemsById->get($item['inventory_item_id']) ?? $invItemsBySku->get($item['sku']))
                    : $invItemsBySku->get($item['sku']);

                $availableStock = $invItem ? (float) $invItem->current_stock : 0.00;
                $qty = (float) $item['requested_qty'];
                $packedQty = (float) ($item['packed_qty'] ?? 0.00);
                $unitCost = (float) $item['unit_cost'];

                StockOutOrderItem::create([
                    'stock_out_order_id' => $order->id,
                    'inventory_item_id' => $invItem ? $invItem->id : null,
                    'sku' => $item['sku'],
                    'item_name' => $item['item_name'],
                    'category' => $item['category'] ?? ($invItem ? $invItem->category : 'General'),
                    'uom' => $item['uom'] ?? ($invItem ? $invItem->uom : 'Unit'),
                    'available_stock' => $availableStock,
                    'requested_qty' => $qty,
                    'packed_qty' => $packedQty,
                    'unit_cost' => $unitCost,
                    'total_cost' => $qty * $unitCost,
                    'batch_lot_no' => $item['batch_lot_no'] ?? null,
                    'storage_location' => $item['storage_location'] ?? ($invItem ? $invItem->storage_location : null),
                    'notes' => $item['notes'] ?? null,
                ]);
            }

            $order->load(['items', 'vendor']);

            return response()->json([
                'success' => true,
                'message' => "Draft Requisition {$orderNumber} successfully created.",
                'data' => [
                    'order' => $order,
                ],
            ], 201);
        });
    }

    /**
     * API: Update Pick & Pack Quantities
     */
    public function apiUpdateStockOutPickPack(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'order_id' => 'required|exists:stock_out_header,id',
            'picker_name' => 'nullable|string|max:255',
            'carrier_name' => 'nullable|string|max:255',
            'tracking_waybill' => 'nullable|string|max:100',
            'items' => 'required|array|min:1',
            'items.*.sku' => 'required|string|max:100',
            'items.*.packed_qty' => 'required|numeric|min:0',
            'items.*.batch_lot_no' => 'nullable|string|max:100',
        ]);

        return DB::transaction(function () use ($validated) {
            $order = StockOutOrder::where('id', $validated['order_id'])->lockForUpdate()->firstOrFail();

            if ($order->status === 'SHIPPED') {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot update an already dispatched/shipped order.',
                ], 422);
            }

            $totalPacked = 0.00;
            $allMatchedOrExceeded = true;
            $hasAnyPacked = false;

            foreach ($validated['items'] as $itemUpdate) {
                $lineItem = StockOutOrderItem::where('stock_out_order_id', $order->id)
                    ->where('sku', $itemUpdate['sku'])
                    ->first();

                if ($lineItem) {
                    $packedQty = (float) $itemUpdate['packed_qty'];
                    $lineItem->packed_qty = $packedQty;
                    if (isset($itemUpdate['batch_lot_no'])) {
                        $lineItem->batch_lot_no = $itemUpdate['batch_lot_no'];
                    }
                    $lineItem->save();

                    $totalPacked += $packedQty;
                    if ($packedQty > 0) {
                        $hasAnyPacked = true;
                    }
                    if ($packedQty < $lineItem->requested_qty) {
                        $allMatchedOrExceeded = false;
                    }
                }
            }

            $newStatus = 'DRAFT';
            if ($allMatchedOrExceeded && $hasAnyPacked) {
                $newStatus = 'PACKED';
            } elseif ($hasAnyPacked) {
                $newStatus = 'PICKING';
            }

            $order->update([
                'status' => $newStatus,
                'total_packed_qty' => $totalPacked,
                'picker_name' => $validated['picker_name'] ?? $order->picker_name,
                'carrier_name' => $validated['carrier_name'] ?? $order->carrier_name,
                'tracking_waybill' => $validated['tracking_waybill'] ?? $order->tracking_waybill,
            ]);

            $order->load(['items', 'vendor']);

            return response()->json([
                'success' => true,
                'message' => "Pick & Pack progress saved for {$order->order_number}.",
                'data' => [
                    'order' => $order,
                ],
            ]);
        });
    }

    /**
     * API: Confirm Ship & Complete Stock Out (Deducts Inventory & Appends to Master Ledger)
     */
    public function apiConfirmShipStockOut(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'order_id' => 'required|exists:stock_out_header,id',
            'picker_name' => 'nullable|string|max:255',
            'carrier_name' => 'nullable|string|max:255',
            'tracking_waybill' => 'nullable|string|max:100',
            'idempotency_key' => 'nullable|string|max:120',
            'items' => 'nullable|array',
            'items.*.sku' => 'required_with:items|string|max:100',
            'items.*.packed_qty' => 'required_with:items|numeric|min:0',
            'items.*.batch_lot_no' => 'nullable|string|max:100',
        ]);

        // Accounting Period Lock Guard (Phase 1 Policy Engine)
        $branchCtxOut = app(CompanyBranchContext::class);
        $activeBranchOut = $branchCtxOut->getActiveBranch();
        $policyCompanyIdOut = $activeBranchOut?->company_id !== null ? (int) $activeBranchOut->company_id : null;
        try {
            app(InventoryPolicyService::class)->assertOpenAccountingPeriod(
                $policyCompanyIdOut,
                now()->toDateString()
            );

            $branchWarehouseIdOut = $activeBranchOut
                ? Warehouse::where('branch_id', $activeBranchOut->branch_id)
                    ->where('warehouse_is_active', true)
                    ->orderByDesc('is_default')
                    ->value('warehouse_id')
                : null;
            if ($branchWarehouseIdOut) {
                app(StockAdjustmentService::class)->assertLocationsNotFrozen($branchWarehouseIdOut);
            }
        } catch (DomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        if (!empty($validated['idempotency_key'])) {
            $cachedDispatch = \Illuminate\Support\Facades\Cache::get('stock_out_idem_' . $validated['idempotency_key']);
            if ($cachedDispatch) {
                $existingOrder = StockOutOrder::with(['items', 'vendor'])->find($cachedDispatch['order_id'] ?? $validated['order_id']);
                return response()->json([
                    'success' => true,
                    'idempotent' => true,
                    'message' => 'Dispatch already recorded (idempotent replay prevented).',
                    'data' => [
                        'order' => $existingOrder,
                    ],
                ]);
            }
        }

        try {
            return DB::transaction(function () use ($validated, $request) {
                $order = StockOutOrder::where('id', $validated['order_id'])->lockForUpdate()->firstOrFail();

                if ($order->status === 'SHIPPED') {
                    return response()->json([
                        'success' => false,
                        'message' => 'Order is already marked as SHIPPED. Inventory has already been decremented.',
                    ], 422);
                }

                // If line items packed quantities were submitted in this call, update them first
                if (!empty($validated['items'])) {
                    foreach ($validated['items'] as $itemUpdate) {
                        $lineItem = StockOutOrderItem::where('stock_out_order_id', $order->id)
                            ->where('sku', $itemUpdate['sku'])
                            ->first();
                        if ($lineItem) {
                            $lineItem->packed_qty = (float) $itemUpdate['packed_qty'];
                            if (isset($itemUpdate['batch_lot_no'])) {
                                $lineItem->batch_lot_no = $itemUpdate['batch_lot_no'];
                            }
                            $lineItem->save();
                        }
                    }
                }

                $order->load('items');
                $performedBy = auth()->user()->full_name ?? auth()->user()->name ?? auth()->user()->username ?? 'Warehouse Lead';

                $skus = $order->items->pluck('sku')->filter()->unique()->values()->all();
                $inventoryItems = InventoryItem::whereIn('sku', $skus)->lockForUpdate()->get()->keyBy('sku');
                $branchCtx = app(CompanyBranchContext::class);
                $activeBranch = $branchCtx->getActiveBranch();
                $branchId = $order->branch_id ? (int) $order->branch_id : ($activeBranch ? (int) $activeBranch->branch_id : null);
                $companyId = $order->company_id ? (int) $order->company_id : ($activeBranch?->company_id !== null ? (int) $activeBranch->company_id : null);
                $branchStockSvc = app(BranchStockService::class);
                $kitSvc = app(KitExplosionService::class);
                $resSvc = app(StockReservationService::class);

                app(InventoryGovernanceService::class)->assertBranchWarehouseAccess(
                    auth()->user(),
                    $companyId,
                    $branchId,
                    null,
                    'transact'
                );

                $totalShippedQty = 0.00;
                $totalActualCost = 0.00;
                $now = now();

                foreach ($order->items as $item) {
                    $qtyToDeduct = (float) $item->packed_qty;
                    if ($qtyToDeduct <= 0) {
                        continue;
                    }

                    $inventoryItem = $inventoryItems->get($item->sku);
                    if (!$inventoryItem) {
                        throw new \RuntimeException("Inventory item with SKU {$item->sku} not found in Item Master.");
                    }

                    $deductions = $kitSvc->resolveDispatchDeductions($inventoryItem, $qtyToDeduct);

                    foreach ($deductions as $ded) {
                        $targetItem = InventoryItem::where('id', $ded['item']->id)->lockForUpdate()->firstOrFail();
                        $dedQty = (float) $ded['qty'];
                        $dedUnitCost = $ded['is_kit_component'] ? (float) $ded['unit_cost'] : (float) $item->unit_cost;

                        // Enforce Expiry Date & Recall Hold Lock (Phase 7)
                        if (!empty($item->batch_lot_no)) {
                            app(TraceabilityAndExpiryService::class)->assertLotNotExpired(
                                $targetItem->sku,
                                (string) $item->batch_lot_no
                            );
                        }

                        // Enforce Hard Reservation lock protection (other orders cannot steal reserved stock)
                        $resSvc->assertStockAvailableForDispatch($targetItem, $dedQty, $branchId, 'STOCK_OUT', (string) $order->id);

                        $beforeQty = (float) $targetItem->current_stock;
                        $afterQty = $beforeQty - $dedQty;

                        $targetItem->current_stock = $afterQty;
                        $targetItem->save();

                        if ($branchId !== null) {
                            $branchStockSvc->adjustBranchOnHand($branchId, (int) $targetItem->id, -$dedQty, $dedUnitCost, $companyId);
                        }

                        StockLedger::create([
                            'transaction_uuid' => (string) Str::uuid(),
                            'branch_id' => $branchId,
                            'sku' => $targetItem->sku,
                            'inventory_item_id' => $targetItem->id,
                            'item_name' => $targetItem->name,
                            'transaction_type' => $ded['transaction_type'],
                            'reference_type' => 'stock_out_orders',
                            'reference_id' => $order->id,
                            'reference_no' => $order->order_number,
                            'before_quantity' => $beforeQty,
                            'quantity_change' => -$dedQty,
                            'after_quantity' => $afterQty,
                            'unit_cost' => round($dedUnitCost, 2),
                            'total_value' => round($dedQty * $dedUnitCost, 2),
                            'batch_lot_no' => $item->batch_lot_no,
                            'storage_location' => $item->storage_location ?? $targetItem->storage_location,
                            'performed_by' => $performedBy,
                            'notes' => ($ded['note_prefix'] ? $ded['note_prefix'] . ' | ' : '')
                                . "Stock Out: [{$order->order_type}] Destination: {$order->destination_location}",
                            'created_at' => $now,
                        ]);
                    }

                    $totalShippedQty += $qtyToDeduct;
                    $totalActualCost += ($qtyToDeduct * (float) $item->unit_cost);
                }

                if ($totalShippedQty <= 0) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Cannot ship order with 0 packed items. Please pack items before dispatching.',
                    ], 422);
                }

                // Consume active reservations owned by this Stock Out Order
                $resSvc->consumeReservationsForReference('STOCK_OUT', (string) $order->id, $branchId, $performedBy);

                // Update order status to SHIPPED with server-verified approved_by
                $order->update([
                    'status' => 'SHIPPED',
                    'dispatched_at' => $now,
                    'approved_by' => $performedBy,
                    'picker_name' => $validated['picker_name'] ?? $order->picker_name ?? $performedBy,
                    'carrier_name' => $validated['carrier_name'] ?? $order->carrier_name,
                    'tracking_waybill' => $validated['tracking_waybill'] ?? $order->tracking_waybill,
                    'total_packed_qty' => $totalShippedQty,
                    'total_cost_value' => $totalActualCost,
                ]);

                $salesSync = null;
                if (!empty($order->sales_order_id)) {
                    $salesSync = app(\App\Services\Sales\SalesInventoryService::class)->onDeliveryShipped($order->fresh('items'), $performedBy);
                }

                if (!empty($validated['idempotency_key'])) {
                    \Illuminate\Support\Facades\Cache::put('stock_out_idem_' . $validated['idempotency_key'], [
                        'order_id' => $order->id,
                    ], 60);
                }

                $order->load(['items', 'vendor', 'salesOrder']);

                return response()->json([
                    'success' => true,
                    'message' => "Order {$order->order_number} successfully dispatched & inventory deducted.",
                    'data' => [
                        'order' => $order,
                        'dispatched_at' => $order->dispatched_at->format('Y-m-d H:i:s'),
                        'sales_sync' => $salesSync,
                    ],
                ]);
            });
        } catch (DomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * API: Cancel Stock Out Order
     */
    public function apiCancelStockOut(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'order_id' => 'required|exists:stock_out_header,id',
            'reason' => 'nullable|string|max:500',
        ]);

        $order = StockOutOrder::findOrFail($validated['order_id']);
        if ($order->status === 'SHIPPED') {
            return response()->json([
                'success' => false,
                'message' => 'Cannot cancel an order that has already been shipped and deducted from ledger.',
            ], 422);
        }

        $order->status = 'CANCELLED';
        $order->notes = ($order->notes ? $order->notes . ' | ' : '') . 'Cancelled: ' . ($validated['reason'] ?? 'No reason provided');
        $order->save();

        return response()->json([
            'success' => true,
            'message' => "Order {$order->order_number} has been cancelled.",
            'data' => ['order' => $order],
        ]);
    }

    /**
     * Internal Transfer Module (Branch Requests, Direct Push & Receiving)
     */
    public function internalTransfer(Request $request, StockTransferService $transferService, CompanyBranchContext $branchContext): View
    {
        $activeBranch = $branchContext->getActiveBranch();
        $activeBranchId = $activeBranch ? (int) $activeBranch->branch_id : null;
        $isConsolidated = $branchContext->isConsolidatedView();

        $branches = CanonicalBranch::active()
            ->orderBy('branch_name')
            ->get([
                'branch_id',
                'company_id',
                'branch_code',
                'branch_name',
                'branch_type',
                'branch_address_line_1',
                'branch_city',
                'branch_role',
                'default_source_branch_id',
                'can_supply_branches',
                'allow_peer_transfers',
                'can_direct_procure',
                'internal_pricing_mode',
                'internal_markup_pct',
                'auto_post_interbranch_gl',
            ])
            ->map(function (CanonicalBranch $b) {
                return [
                    'id' => (int) $b->branch_id,
                    'branch_id' => (int) $b->branch_id,
                    'company_id' => $b->company_id !== null ? (int) $b->company_id : null,
                    'code' => $b->branch_code,
                    'name' => $b->branch_name,
                    'type' => $b->branch_type,
                    'address' => trim(($b->branch_address_line_1 ?? '') . ($b->branch_city ? ', ' . $b->branch_city : ''), ', '),
                    'branch_role' => $b->branch_role ?? 'RETAIL_STORE',
                    'default_source_branch_id' => $b->default_source_branch_id !== null ? (int) $b->default_source_branch_id : null,
                    'can_supply_branches' => $b->can_supply_branches ?? true,
                    'allow_peer_transfers' => $b->allow_peer_transfers ?? true,
                    'can_direct_procure' => $b->can_direct_procure ?? true,
                    'internal_pricing_mode' => $b->internal_pricing_mode ?? 'AT_COST',
                    'internal_markup_pct' => (float) ($b->internal_markup_pct ?? 0),
                    'auto_post_interbranch_gl' => $b->auto_post_interbranch_gl ?? true,
                ];
            })
            ->values();

        $products = InventoryItem::where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'sku', 'barcode', 'name', 'category', 'uom', 'cost_price', 'min_stock', 'max_stock', 'storage_location']);

        $categories = InventoryCategory::where('is_active', true)->orderBy('name')->get(['id', 'name', 'code', 'slug']);

        $initialPayload = $transferService->getRegisterPayload(
            $request->only(['perspective', 'status', 'transfer_type', 'branch_id', 'search', 'page', 'per_page']),
            $activeBranchId,
            $isConsolidated
        );

        return view('inventory.internal-transfer', [
            'initialPayload' => $initialPayload,
            'initialProducts' => $products,
            'initialBranches' => $branches,
            'initialCategories' => $categories,
            'branchContext' => [
                'activeBranchId' => $activeBranchId,
                'activeBranchName' => $activeBranch?->branch_name,
                'activeBranchCode' => $activeBranch?->branch_code,
                'isConsolidated' => $isConsolidated,
            ],
        ]);
    }

    /**
     * API: Paginated Internal Transfer Register & SQL KPI Payload
     */
    public function apiGetInternalTransferData(Request $request, StockTransferService $transferService, CompanyBranchContext $branchContext): JsonResponse
    {
        $activeBranch = $branchContext->getActiveBranch();
        $activeBranchId = $activeBranch ? (int) $activeBranch->branch_id : null;
        $isConsolidated = $branchContext->isConsolidatedView();

        $payload = $transferService->getRegisterPayload(
            $request->only(['perspective', 'status', 'transfer_type', 'branch_id', 'search', 'page', 'per_page']),
            $activeBranchId,
            $isConsolidated
        );

        $payload['branchContext'] = [
            'activeBranchId' => $activeBranchId,
            'activeBranchName' => $activeBranch?->branch_name,
            'activeBranchCode' => $activeBranch?->branch_code,
            'isConsolidated' => $isConsolidated,
        ];

        if ($request->boolean('include_lookups')) {
            $payload['products'] = InventoryItem::where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'sku', 'barcode', 'name', 'category', 'uom', 'cost_price', 'min_stock', 'max_stock', 'storage_location']);
            $payload['branches'] = CanonicalBranch::active()
                ->orderBy('branch_name')
                ->get(['branch_id', 'company_id', 'branch_code', 'branch_name', 'branch_type', 'branch_address_line_1', 'branch_city'])
                ->map(fn (CanonicalBranch $b) => [
                    'id' => (int) $b->branch_id,
                    'branch_id' => (int) $b->branch_id,
                    'company_id' => $b->company_id !== null ? (int) $b->company_id : null,
                    'code' => $b->branch_code,
                    'name' => $b->branch_name,
                    'type' => $b->branch_type,
                    'address' => trim(($b->branch_address_line_1 ?? '') . ($b->branch_city ? ', ' . $b->branch_city : ''), ', '),
                ])->values();
        }

        return response()->json([
            'success' => true,
            'data' => $payload,
        ]);
    }

    /**
     * API: Single Transfer Detail with Live Source/Dest Branch Balances
     */
    public function apiGetInternalTransferDetail(int $id, StockTransferService $transferService): JsonResponse
    {
        $detail = $transferService->getTransferDetail($id);

        return response()->json([
            'success' => true,
            'data' => $detail,
        ]);
    }

    /**
     * API: O(1) Branch Stock Balance Map for Source Branch Selection
     */
    public function apiGetTransferBranchStock(Request $request, BranchStockService $branchStockService): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => 'required|integer|min:1',
        ]);

        $balances = $branchStockService->getBranchStockMap((int) $validated['branch_id']);

        return response()->json([
            'success' => true,
            'data' => [
                'branch_id' => (int) $validated['branch_id'],
                'balances' => $balances,
            ],
        ]);
    }

    /**
     * API: 1-Click Low-Stock Pull Suggestions between Source and Destination Branches
     */
    public function apiGetTransferLowStockSuggestions(Request $request, StockTransferService $transferService): JsonResponse
    {
        $validated = $request->validate([
            'source_branch_id' => 'required|integer|min:1',
            'destination_branch_id' => 'required|integer|min:1|different:source_branch_id',
        ]);

        $suggestions = $transferService->getLowStockSuggestions(
            (int) $validated['source_branch_id'],
            (int) $validated['destination_branch_id']
        );

        return response()->json([
            'success' => true,
            'data' => [
                'suggestions' => $suggestions,
            ],
        ]);
    }

    /**
     * API: Create Inter-Branch Stock Request (Pull Workflow)
     */
    public function apiCreateTransferRequest(Request $request, StockTransferService $transferService): JsonResponse
    {
        $validated = $request->validate([
            'source_branch_id' => 'required|integer|exists:branches,branch_id',
            'destination_branch_id' => 'required|integer|exists:branches,branch_id|different:source_branch_id',
            'priority' => 'nullable|string|in:NORMAL,HIGH,URGENT,EMERGENCY',
            'reason_code' => 'nullable|string|max:120',
            'required_at' => 'nullable|date',
            'requisition_reference' => 'nullable|string|max:100',
            'requested_by' => 'nullable|string|max:255',
            'save_as_draft' => 'nullable|boolean',
            'idempotency_key' => 'nullable|string|max:120',
            'notes' => 'nullable|string|max:1000',
            'items' => 'required|array|min:1',
            'items.*.sku' => 'required|string|max:100',
            'items.*.item_name' => 'nullable|string|max:255',
            'items.*.category' => 'nullable|string|max:100',
            'items.*.uom' => 'nullable|string|max:50',
            'items.*.uom_multiplier' => 'nullable|numeric|min:0.0001',
            'items.*.requested_qty' => 'required|numeric|min:0.01',
            'items.*.unit_cost' => 'nullable|numeric|min:0',
            'items.*.storage_location' => 'nullable|string|max:255',
            'items.*.notes' => 'nullable|string|max:500',
        ]);

        $transfer = $transferService->createRequest($validated, auth()->user());

        return response()->json([
            'success' => true,
            'message' => "Stock Request {$transfer->transfer_number} ({$transfer->status}) created successfully.",
            'data' => [
                'transfer' => $transfer,
            ],
        ], 201);
    }

    /**
     * API: Create Custom Transfer (Direct Push from Source -> IN_TRANSIT; Destination accepts via Receipt)
     */
    public function apiCreateCustomTransfer(Request $request, StockTransferService $transferService, CompanyBranchContext $branchContext): JsonResponse
    {
        $validated = $request->validate([
            'destination_branch_id' => 'nullable|integer',
            'destination_location' => 'required_without:destination_branch_id|nullable|string|max:255',
            'source_location' => 'nullable|string|max:255',
            'source_branch_id' => 'nullable|integer',
            'reason_code' => 'nullable|string|max:120',
            'required_at' => 'nullable|date',
            'dispatched_by' => 'nullable|string|max:255',
            'carrier_name' => 'nullable|string|max:255',
            'driver_plate' => 'nullable|string|max:100',
            'waybill_number' => 'nullable|string|max:100',
            'priority' => 'nullable|string|max:50',
            'idempotency_key' => 'nullable|string|max:120',
            'notes' => 'nullable|string|max:1000',
            'items' => 'required|array|min:1',
            'items.*.sku' => 'required|string|max:100',
            'items.*.inventory_item_id' => 'nullable|integer',
            'items.*.item_name' => 'nullable|string|max:255',
            'items.*.category' => 'nullable|string|max:100',
            'items.*.uom' => 'nullable|string|max:50',
            'items.*.uom_multiplier' => 'nullable|numeric|min:0.0001',
            'items.*.transferred_qty' => 'required|numeric|min:0.01',
            'items.*.unit_cost' => 'nullable|numeric|min:0',
            'items.*.storage_location' => 'nullable|string|max:255',
            'items.*.notes' => 'nullable|string|max:500',
        ]);

        $activeBranch = $branchContext->getActiveBranch();
        $transfer = $transferService->createDirectPush(
            $validated,
            auth()->user(),
            $activeBranch ? (int) $activeBranch->branch_id : null,
            $branchContext->isConsolidatedView()
        );

        return response()->json([
            'success' => true,
            'message' => "Direct Transfer {$transfer->transfer_number} dispatched and in-transit. Awaiting destination branch acceptance.",
            'data' => [
                'transfer' => $transfer,
            ],
        ], 201);
    }

    /**
     * API: Source Branch Approves Request (Reserves Stock) or Approves & Dispatches Now
     */
    public function apiApproveTransfer(Request $request, StockTransferService $transferService, CompanyBranchContext $branchContext): JsonResponse
    {
        $validated = $request->validate([
            'transfer_id' => 'required|integer|exists:stock_transfer_header,id',
            'source_branch_id' => 'nullable|integer|exists:branches,branch_id',
            'approved_by' => 'nullable|string|max:255',
            'dispatch_immediately' => 'nullable|boolean',
            'create_backorder' => 'nullable|boolean',
            'carrier_name' => 'nullable|string|max:255',
            'driver_plate' => 'nullable|string|max:100',
            'waybill_number' => 'nullable|string|max:100',
            'items' => 'nullable|array',
            'items.*.sku' => 'required_with:items|string|max:100',
            'items.*.approved_qty' => 'required_with:items|numeric|min:0',
        ]);

        $activeBranch = $branchContext->getActiveBranch();
        $result = $transferService->approve(
            (int) $validated['transfer_id'],
            $validated,
            auth()->user(),
            $activeBranch ? (int) $activeBranch->branch_id : null,
            $branchContext->isConsolidatedView()
        );

        $msg = !empty($validated['dispatch_immediately'])
            ? "Transfer {$result['transfer']->transfer_number} approved & dispatched (In Transit). Awaiting destination receipt."
            : "Transfer {$result['transfer']->transfer_number} approved and source stock reserved.";

        return response()->json([
            'success' => true,
            'message' => $msg,
            'data' => $result,
        ]);
    }

    /**
     * API: Source Branch Rejects Request
     */
    public function apiRejectTransfer(Request $request, StockTransferService $transferService, CompanyBranchContext $branchContext): JsonResponse
    {
        $validated = $request->validate([
            'transfer_id' => 'required|integer|exists:stock_transfer_header,id',
            'reason' => 'required|string|max:500',
        ]);

        $activeBranch = $branchContext->getActiveBranch();
        $transfer = $transferService->reject(
            (int) $validated['transfer_id'],
            $validated['reason'],
            auth()->user(),
            $activeBranch ? (int) $activeBranch->branch_id : null,
            $branchContext->isConsolidatedView()
        );

        return response()->json([
            'success' => true,
            'message' => "Transfer {$transfer->transfer_number} has been rejected.",
            'data' => [
                'transfer' => $transfer,
            ],
        ]);
    }

    /**
     * API: Source Branch Dispatches Approved/Requested Transfer -> IN_TRANSIT
     */
    public function apiDispatchTransfer(Request $request, StockTransferService $transferService, CompanyBranchContext $branchContext): JsonResponse
    {
        $validated = $request->validate([
            'transfer_id' => 'required|integer|exists:stock_transfer_header,id',
            'source_branch_id' => 'nullable|integer|exists:branches,branch_id',
            'dispatched_by' => 'nullable|string|max:255',
            'carrier_name' => 'nullable|string|max:255',
            'driver_plate' => 'nullable|string|max:100',
            'waybill_number' => 'nullable|string|max:100',
            'create_backorder' => 'nullable|boolean',
            'items' => 'required|array|min:1',
            'items.*.sku' => 'required|string|max:100',
            'items.*.transferred_qty' => 'required|numeric|min:0',
        ]);

        $activeBranch = $branchContext->getActiveBranch();
        $result = $transferService->dispatch(
            (int) $validated['transfer_id'],
            $validated,
            auth()->user(),
            $activeBranch ? (int) $activeBranch->branch_id : null,
            $branchContext->isConsolidatedView()
        );

        $msg = "Transfer {$result['transfer']->transfer_number} dispatched and in-transit.";
        if (!empty($result['backorder'])) {
            $msg .= " Backorder {$result['backorder']->transfer_number} created for unfulfilled balance.";
        }

        return response()->json([
            'success' => true,
            'message' => $msg,
            'data' => $result,
        ]);
    }

    /**
     * API: Destination Branch Accepts & Confirms Receipt (Credits Destination + Clears Transit)
     */
    public function apiReceiveTransfer(Request $request, StockTransferService $transferService, CompanyBranchContext $branchContext): JsonResponse
    {
        $validated = $request->validate([
            'transfer_id' => 'required|integer|exists:stock_transfer_header,id',
            'received_by' => 'nullable|string|max:255',
            'allow_partial' => 'nullable|boolean',
            'notes' => 'nullable|string|max:500',
            'items' => 'nullable|array',
            'items.*.sku' => 'required_with:items|string|max:100',
            'items.*.received_qty' => 'required_with:items|numeric|min:0',
            'items.*.variance_qty' => 'nullable|numeric|min:0',
            'items.*.variance_reason' => 'nullable|string|max:100',
        ]);

        $activeBranch = $branchContext->getActiveBranch();
        $transfer = $transferService->receive(
            (int) $validated['transfer_id'],
            $validated,
            auth()->user(),
            $activeBranch ? (int) $activeBranch->branch_id : null,
            $branchContext->isConsolidatedView()
        );

        return response()->json([
            'success' => true,
            'message' => "Transfer {$transfer->transfer_number} accepted under Receipt {$transfer->receipt_number} ({$transfer->status}).",
            'data' => [
                'transfer' => $transfer,
            ],
        ]);
    }

    /**
     * API: Cancel Internal Transfer (Releases Soft Reservations if Approved)
     */
    public function apiCancelTransfer(Request $request, StockTransferService $transferService): JsonResponse
    {
        $validated = $request->validate([
            'transfer_id' => 'required|integer|exists:stock_transfer_header,id',
            'reason' => 'nullable|string|max:500',
        ]);

        $transfer = $transferService->cancel(
            (int) $validated['transfer_id'],
            $validated['reason'] ?? 'Cancelled by warehouse supervisor',
            auth()->user()
        );

        return response()->json([
            'success' => true,
            'message' => "Transfer {$transfer->transfer_number} has been cancelled.",
            'data' => ['transfer' => $transfer],
        ]);
    }

    /**
     * API: Live Inter-Branch Due-To / Due-From Settlement Matrix
     */
    public function apiGetInterBranchSettlementMatrix(
        \App\Services\Inventory\InterBranchAccountingService $accountingService,
        CompanyBranchContext $branchContext
    ): JsonResponse {
        $company = $branchContext->getActiveCompany();
        $branch = $branchContext->getActiveBranch();

        $matrix = $accountingService->getSettlementMatrix(
            $company ? (int) $company->company_id : null,
            $branch ? (int) $branch->branch_id : null,
            $branchContext->isConsolidatedView()
        );

        return response()->json([
            'success' => true,
            'data' => $matrix,
        ]);
    }

    /**
     * API: 1-Click Settle Inter-Branch Due-To / Due-From Transfers (Posts GL Clearing Journal)
     */
    public function apiSettleInterBranchTransfers(
        Request $request,
        \App\Services\Inventory\InterBranchAccountingService $accountingService
    ): JsonResponse {
        $validated = $request->validate([
            'transfer_ids' => 'required|array|min:1',
            'transfer_ids.*' => 'integer|exists:stock_transfer_header,id',
        ]);

        $result = $accountingService->settleTransfers($validated['transfer_ids'], auth()->user());

        return response()->json([
            'success' => true,
            'message' => "Settled {$result['settled_count']} transfer(s) totaling ₱" . number_format($result['settled_amount'], 2) . '.',
            'data' => $result,
        ]);
    }

    public function stockAdjustment(
        StockAdjustmentService $adjSvc,
        CycleCountService $ccSvc,
        InventoryPolicyService $policySvc,
        CompanyBranchContext $branchCtx
    ): View {
        $activeBranch = $branchCtx->getActiveBranch();
        $activeCompany = $branchCtx->getActiveCompany();
        $companyId = $activeCompany?->company_id ?? ($activeBranch?->company_id !== null ? (int) $activeBranch->company_id : null);
        $branchId = $activeBranch?->branch_id !== null ? (int) $activeBranch->branch_id : null;

        $reasons = $adjSvc->ensureDefaultReasonCodes($companyId);
        $adjustments = StockAdjustment::with('lines')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (StockAdjustment $a) => $adjSvc->formatAdjustment($a))
            ->values()
            ->all();

        $cycleCounts = CycleCountSession::with('lines')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (CycleCountSession $s) => $ccSvc->formatSession($s))
            ->values()
            ->all();

        $items = InventoryItem::query()
            ->where(fn ($q) => $q->whereNull('lifecycle_status')->orWhere('lifecycle_status', '!=', 'OBSOLETE'))
            ->where(fn ($q) => $q->whereNull('inventory_class')->orWhere('inventory_class', '!=', 'SERVICE'))
            ->orderBy('name')
            ->get(['id', 'sku', 'name', 'uom', 'cost_price', 'current_stock', 'abc_class', 'category']);

        $warehouses = Warehouse::where('warehouse_is_active', true)
            ->orderBy('warehouse_name')
            ->get(['warehouse_id', 'warehouse_code', 'warehouse_name', 'branch_id']);

        $locations = WarehouseLocation::where('location_is_active', true)
            ->orderBy('location_code')
            ->get(['location_id', 'warehouse_id', 'location_code', 'location_name', 'is_count_frozen', 'frozen_by_cycle_count_id']);

        $policy = $policySvc->resolvePolicy($companyId);

        return view('inventory.stock-adjustment', [
            'initialAdjustments' => $adjustments,
            'initialReasonCodes' => $reasons->values()->all(),
            'initialCycleCounts' => $cycleCounts,
            'initialItems' => $items,
            'initialWarehouses' => $warehouses,
            'initialLocations' => $locations,
            'initialGlAccounts' => $adjSvc->listAdjustmentGlAccounts($companyId),
            'approvalThreshold' => (float) ($policy['adjustment_approval_threshold'] ?? 5000.00),
            'abcSummary' => $ccSvc->getAbcSummary(),
            'activeCompanyId' => $companyId,
            'activeBranchId' => $branchId,
        ]);
    }


    private function generateUniqueCategorySlug(string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name) ?: ('cat-' . strtolower(Str::random(6)));
        $slug = $base;
        $seq = 2;
        while (
            InventoryCategory::where('slug', $slug)
                ->when($ignoreId, fn($q) => $q->where('id', '!=', $ignoreId))
                ->exists()
        ) {
            $slug = "{$base}-{$seq}";
            $seq++;
        }
        return $slug;
    }

    private function ensureCategoryPathExists(array $path): void
    {
        $parentName = null;
        foreach (array_values($path) as $idx => $rawName) {
            $name = trim((string) $rawName);
            if ($name === '') {
                continue;
            }
            $existing = InventoryCategory::whereRaw('LOWER(name) = ?', [strtolower($name)])->first();
            if (!$existing) {
                InventoryCategory::create([
                    'name' => $name,
                    'parent_name' => $parentName,
                    'level' => $idx + 1,
                    'icon' => 'ph-tag',
                    'slug' => $this->generateUniqueCategorySlug($name),
                    'badge_color' => 'purple',
                    'is_active' => true,
                ]);
            }
            $parentName = $existing ? $existing->name : $name;
        }
    }

    private function resolveReorderingRulesByProductId(?int $branchId): array
    {
        $rules = ReorderingRule::query()
            ->orderByDesc('is_active')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get();

        $byProduct = [];
        foreach ($rules as $rule) {
            $pid = (int) $rule->product_id;
            if (!isset($byProduct[$pid]) || ($branchId !== null && (int) $rule->branch_id === $branchId && (int) $byProduct[$pid]->branch_id !== $branchId)) {
                $byProduct[$pid] = $rule;
            }
        }
        return $byProduct;
    }

    private function formatInventoryItem(InventoryItem $item, ?array $atpRow = null, ?ReorderingRule $rule = null): array
    {
        $meta = is_array($item->metadata) ? $item->metadata : [];
        $category = (string) ($item->category ?? 'Uncategorized');
        $categoryPath = isset($meta['category_path']) && is_array($meta['category_path']) && count($meta['category_path']) > 0
            ? array_values($meta['category_path'])
            : [$category];

        $barcodes = $item->relationLoaded('barcodes')
            ? $item->barcodes->map(fn (ItemBarcode $b) => [
                'id' => (int) $b->id,
                'barcode_value' => (string) $b->barcode_value,
                'barcode_type' => (string) $b->barcode_type,
                'uom_code' => $b->uom_code,
                'is_primary' => (bool) $b->is_primary,
                'notes' => $b->notes,
            ])->values()->all()
            : [];

        $uomOverrides = $item->relationLoaded('uomOverrides')
            ? $item->uomOverrides->map(fn (ItemUomConversion $u) => [
                'uom_conversion_id' => (string) $u->uom_conversion_id,
                'from_uom_code' => (string) $u->from_uom_code,
                'to_uom_code' => (string) $u->to_uom_code,
                'conversion_rate' => (float) $u->conversion_rate,
                'uom_conversion_is_active' => (bool) $u->uom_conversion_is_active,
            ])->values()->all()
            : [];

        $minStock = $rule ? (float) $rule->min_stock : (float) ($item->min_stock ?? 0);
        $maxStock = $rule ? (float) $rule->max_stock : (float) ($meta['target_stock'] ?? $item->max_stock ?? 0);

        return [
            'id' => (int) $item->id,
            'sku' => (string) $item->sku,
            'barcode' => (string) ($item->barcode ?? ''),
            'name' => (string) $item->name,
            'category' => $category,
            'subcategory' => (string) ($meta['subcategory'] ?? ($categoryPath[1] ?? 'Standard')),
            'category_path' => $categoryPath,
            'description' => (string) ($item->description ?? ''),
            'uom' => (string) ($item->uom ?? 'PCS'),
            'pack_size' => (string) ($meta['pack_size'] ?? '1'),
            'item_type' => (string) ($meta['item_type'] ?? 'goods'),
            'inventory_class' => (string) ($item->inventory_class ?? 'FINISHED_GOOD'),
            'lifecycle_status' => (string) ($item->lifecycle_status ?? 'ACTIVE'),
            'block_purchasing' => (bool) ($item->block_purchasing ?? false),
            'block_sales' => (bool) ($item->block_sales ?? false),
            'block_movements' => (bool) ($item->block_movements ?? false),
            'gl_inventory_account_id' => $item->gl_inventory_account_id,
            'gl_cogs_account_id' => $item->gl_cogs_account_id,
            'gl_revenue_account_id' => $item->gl_revenue_account_id,
            'gl_variance_account_id' => $item->gl_variance_account_id,
            'gl_scrap_account_id' => $item->gl_scrap_account_id,
            'barcodes' => $barcodes,
            'uom_overrides' => $uomOverrides,
            'stock_buckets' => $atpRow ?? [
                'physical_on_hand' => (float) ($item->current_stock ?? 0),
                'quarantined_qty' => 0.0,
                'reserved_qty' => 0.0,
                'available_qty' => (float) ($item->current_stock ?? 0),
                'in_transit_qty' => 0.0,
                'on_order_qty' => 0.0,
                'future_demand_qty' => 0.0,
                'atp_qty' => (float) ($item->current_stock ?? 0),
            ],
            'cost_price' => (float) ($item->cost_price ?? 0),
            'selling_price' => (float) ($item->selling_price ?? 0),
            'current_stock' => (float) ($item->current_stock ?? 0),
            'min_stock' => $minStock,
            'max_stock' => $maxStock,
            'target_stock' => $maxStock,
            'safety_stock' => (float) ($rule ? ($rule->safety_buffer ?? 0) : ($meta['safety_stock'] ?? 5)),
            'lead_time_days' => (int) ($rule ? ($rule->lead_time_days ?? 3) : ($meta['lead_time_days'] ?? 3)),
            'reorder_moq' => (float) ($rule ? ($rule->moq ?? 10) : ($meta['reorder_moq'] ?? 10)),
            'reorder_strategy' => (string) ($rule ? ($rule->strategy ?? 'min_max') : ($meta['reorder_strategy'] ?? 'min_max')),
            'reorder_action_route' => (string) ($rule ? ($rule->action_route ?? 'purchase_order') : ($meta['reorder_action_route'] ?? 'purchase_order')),
            'reorder_auto_draft' => (bool) ($rule ? $rule->auto_generate_draft : ($meta['reorder_auto_draft'] ?? false)),
            'reordering_rule' => $rule ? [
                'id' => (int) $rule->id,
                'rule_code' => (string) $rule->rule_code,
                'branch_id' => (int) $rule->branch_id,
                'branch_name' => (string) $rule->branch_name,
                'strategy' => (string) $rule->strategy,
                'action_route' => (string) $rule->action_route,
                'min_stock' => (float) $rule->min_stock,
                'max_stock' => (float) $rule->max_stock,
                'safety_buffer' => (float) ($rule->safety_buffer ?? 0),
                'moq' => (float) ($rule->moq ?? 1),
                'lead_time_days' => (int) ($rule->lead_time_days ?? 0),
                'auto_generate_draft' => (bool) $rule->auto_generate_draft,
                'is_active' => (bool) $rule->is_active,
                'preferred_vendor_id' => $rule->preferred_vendor_id ? (int) $rule->preferred_vendor_id : null,
                'preferred_vendor_name' => $rule->preferred_vendor_name,
            ] : null,
            'storage_location' => (string) ($item->storage_location ?? 'Main Storage / Dry Warehouse'),
            'tax_rate' => (string) ($meta['tax_rate'] ?? '12% VAT'),
            'supplier' => (string) ($meta['supplier'] ?? ($rule?->preferred_vendor_name ?? '')),
            'tracking_by' => (string) ($meta['tracking_by'] ?? 'lots'),
            'track_stock' => array_key_exists('track_stock', $meta) ? (bool) $meta['track_stock'] : true,
            'has_bom' => array_key_exists('has_bom', $meta) ? (bool) $meta['has_bom'] : false,
            'can_be_sold' => array_key_exists('can_be_sold', $meta) ? (bool) $meta['can_be_sold'] : true,
            'can_be_purchased' => array_key_exists('can_be_purchased', $meta) ? (bool) $meta['can_be_purchased'] : true,
            'allergens' => isset($meta['allergens']) && is_array($meta['allergens']) ? $meta['allergens'] : [],
            'variants' => isset($meta['variants']) && is_array($meta['variants']) ? $meta['variants'] : [],
            'image_url' => (string) ($meta['image_url'] ?? ''),
            'is_active' => (bool) $item->is_active,
            'created_at' => $item->created_at?->toIso8601String(),
            'updated_at' => $item->updated_at?->toIso8601String(),
        ];
    }

    private function syncItemMasterFromReorderRule(ReorderingRule $rule): void
    {
        $item = InventoryItem::find((int) $rule->product_id);
        if (!$item && !empty($rule->product_sku)) {
            $item = InventoryItem::where('sku', $rule->product_sku)->first();
        }
        if (!$item) {
            return;
        }

        $meta = is_array($item->metadata) ? $item->metadata : [];
        $meta['target_stock'] = round((float) $rule->max_stock, 2);
        $meta['safety_stock'] = round((float) ($rule->safety_buffer ?? 0), 2);
        $meta['lead_time_days'] = max(0, (int) ($rule->lead_time_days ?? 3));
        $meta['reorder_moq'] = max(1.0, (float) ($rule->moq ?? 1));
        $meta['reorder_strategy'] = (string) ($rule->strategy ?? 'min_max');
        $meta['reorder_action_route'] = (string) ($rule->action_route ?? 'purchase_order');
        $meta['reorder_auto_draft'] = (bool) $rule->auto_generate_draft;
        $meta['reorder_rule_id'] = (int) $rule->id;
        $meta['reorder_rule_code'] = (string) $rule->rule_code;
        $meta['reorder_rule_active'] = (bool) $rule->is_active;
        if (!empty($rule->preferred_vendor_name) && empty($meta['supplier'])) {
            $meta['supplier'] = (string) $rule->preferred_vendor_name;
        }

        $item->min_stock = round((float) $rule->min_stock, 2);
        $item->max_stock = round((float) $rule->max_stock, 2);
        $item->metadata = $meta;
        $item->save();
    }

    private function syncReorderRuleFromItemMaster(InventoryItem $item, array $validated): ?ReorderingRule
    {
        $branchCtx = app(CompanyBranchContext::class);
        $branch = $branchCtx->getActiveBranch() ?? CanonicalBranch::active()->orderBy('branch_id')->first();
        $branchId = $branch ? (int) $branch->branch_id : 1;
        $branchName = $branch ? (string) ($branch->branch_name ?? $branch->branch_code ?? 'Main Branch') : 'Main Branch';

        $meta = is_array($item->metadata) ? $item->metadata : [];
        $linkedRuleId = isset($meta['reorder_rule_id']) ? (int) $meta['reorder_rule_id'] : 0;

        $existing = ($linkedRuleId > 0
                ? ReorderingRule::where('id', $linkedRuleId)->where('product_id', $item->id)->first()
                : null)
            ?? ReorderingRule::where('branch_id', $branchId)
                ->where('product_id', $item->id)
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->first()
            ?? ReorderingRule::where('product_id', $item->id)
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->first();

        $minStock = round((float) ($validated['min_stock'] ?? $item->min_stock ?? 0), 2);
        $rawMax = round((float) ($validated['target_stock'] ?? $item->max_stock ?? 0), 2);
        $moq = max(1.0, round((float) ($validated['reorder_moq'] ?? ($existing?->moq ?? 10)), 2));

        $shouldSync = $existing !== null
            || !empty($validated['reorder_sync_rule'])
            || ($rawMax > $minStock && ($minStock > 0 || $rawMax > 0));

        if (!$shouldSync) {
            return null;
        }

        $maxStock = $rawMax > $minStock ? $rawMax : round($minStock + $moq, 2);
        $rawStrat = (string) ($validated['reorder_strategy'] ?? ($existing?->strategy ?? 'min_max'));
        $strategy = match (strtolower(trim($rawStrat))) {
            'jit_order', 'jit_back_to_back' => 'jit_back_to_back',
            'commissary_push' => 'commissary_push',
            default => 'min_max',
        };
        $rawRoute = (string) ($validated['reorder_action_route'] ?? ($existing?->action_route ?? 'purchase_order'));
        $actionRoute = match (strtoupper(trim($rawRoute))) {
            'TRF', 'INTERNAL_TRANSFER' => 'internal_transfer',
            default => 'purchase_order',
        };

        $safetyBuffer = array_key_exists('safety_stock', $validated) && $validated['safety_stock'] !== null
            ? round((float) $validated['safety_stock'], 2)
            : ($existing ? (float) ($existing->safety_buffer ?? 0) : 0.0);
        $leadTimeDays = array_key_exists('lead_time_days', $validated) && $validated['lead_time_days'] !== null
            ? max(0, (int) $validated['lead_time_days'])
            : ($existing ? (int) ($existing->lead_time_days ?? 3) : 3);
        $autoDraft = array_key_exists('reorder_auto_draft', $validated)
            ? (bool) $validated['reorder_auto_draft']
            : ($existing ? (bool) $existing->auto_generate_draft : false);

        $vendorId = $existing?->preferred_vendor_id;
        $vendorName = $existing?->preferred_vendor_name;
        if (!empty($validated['supplier'])) {
            $supplierStr = trim((string) $validated['supplier']);
            $vendor = ProcurementVendor::whereRaw('LOWER(legal_name) = ? OR LOWER(trade_name) = ?', [
                strtolower($supplierStr),
                strtolower($supplierStr),
            ])->first();
            if ($vendor) {
                $vendorId = (int) $vendor->id;
                $vendorName = (string) ($vendor->legal_name ?: $vendor->trade_name);
            } elseif (!$vendorName) {
                $vendorName = $supplierStr;
            }
        }

        $attrs = [
            'branch_id' => $existing ? (int) $existing->branch_id : $branchId,
            'branch_name' => $existing ? (string) $existing->branch_name : $branchName,
            'product_id' => (int) $item->id,
            'product_sku' => (string) $item->sku,
            'product_name' => (string) $item->name,
            'category' => (string) ($item->category ?: 'General'),
            'uom' => (string) ($item->uom ?: 'PCS'),
            'strategy' => $strategy,
            'min_stock' => $minStock,
            'max_stock' => $maxStock,
            'reorder_point' => $minStock,
            'moq' => $moq,
            'safety_buffer' => $safetyBuffer,
            'lead_time_days' => $leadTimeDays,
            'action_route' => $actionRoute,
            'preferred_vendor_id' => $vendorId,
            'preferred_vendor_name' => $vendorName,
            'auto_generate_draft' => $autoDraft,
            'is_active' => $existing ? (bool) $existing->is_active : (bool) $item->is_active,
            'last_evaluated_at' => now(),
        ];

        if ($existing) {
            $existing->update($attrs);
            $rule = $existing->fresh();
        } else {
            $prefix = match ($branchId) {
                1 => 'MAK',
                2 => 'BGC',
                default => 'QC',
            };
            $seq = ReorderingRule::count() + 1;
            do {
                $candidate = 'RUL-' . $prefix . '-' . str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
                $exists = ReorderingRule::where('rule_code', $candidate)->exists();
                $seq++;
            } while ($exists);

            $attrs['rule_code'] = $candidate;
            $rule = ReorderingRule::create($attrs);
        }

        $meta = is_array($item->metadata) ? $item->metadata : [];
        $meta['reorder_rule_id'] = (int) $rule->id;
        $meta['reorder_rule_code'] = (string) $rule->rule_code;
        $meta['target_stock'] = round((float) $rule->max_stock, 2);
        $item->max_stock = round((float) $rule->max_stock, 2);
        $item->metadata = $meta;
        $item->save();

        return $rule;
    }

    public function productCategories(AtpCalculationService $atpSvc): View
    {
        $branch = app(CompanyBranchContext::class)->getActiveBranch();
        $branchId = $branch ? (int) $branch->branch_id : null;
        $companyId = $branch?->company_id !== null ? (string) $branch->company_id : null;

        $atpMap = $atpSvc->getSixBucketStockMap([], $branchId);
        $rulesByProduct = $this->resolveReorderingRulesByProductId($branchId);
        $items = InventoryItem::with(['barcodes', 'uomOverrides'])
            ->orderBy('name')
            ->get()
            ->map(fn (InventoryItem $i) => $this->formatInventoryItem($i, $atpMap[(int) $i->id] ?? null, $rulesByProduct[(int) $i->id] ?? null))
            ->values()
            ->all();

        $glAccounts = ChartOfAccount::query()
            ->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId))
            ->where('is_active', true)
            ->orderBy('account_code')
            ->get(['account_id', 'account_code', 'account_name', 'account_type', 'system_role']);

        return view('inventory.product-categories', [
            'initialProducts' => $items,
            'initialCategories' => InventoryCategory::orderBy('level')->orderBy('name')->get(),
            'glAccounts' => $glAccounts,
        ]);
    }

    public function apiGetItems(AtpCalculationService $atpSvc): JsonResponse
    {
        $branch = app(CompanyBranchContext::class)->getActiveBranch();
        $branchId = $branch ? (int) $branch->branch_id : null;
        $atpMap = $atpSvc->getSixBucketStockMap([], $branchId);
        $rulesByProduct = $this->resolveReorderingRulesByProductId($branchId);
        $items = InventoryItem::with(['barcodes', 'uomOverrides'])
            ->orderBy('name')
            ->get()
            ->map(fn (InventoryItem $i) => $this->formatInventoryItem($i, $atpMap[(int) $i->id] ?? null, $rulesByProduct[(int) $i->id] ?? null))
            ->values()
            ->all();
        $categories = InventoryCategory::orderBy('level')->orderBy('name')->get();

        return response()->json([
            'success' => true,
            'items' => $items,
            'categories' => $categories,
        ]);
    }

    public function apiSaveItem(Request $request): JsonResponse
    {
        $id = $request->input('id') ? (int) $request->input('id') : null;

        $validated = $request->validate([
            'id' => 'nullable|integer|exists:item_master,id',
            'sku' => 'required|string|max:100|unique:item_master,sku,' . ($id ?: 'NULL') . ',id',
            'barcode' => 'nullable|string|max:100',
            'name' => 'required|string|max:255',
            'category' => 'nullable|string|max:150',
            'subcategory' => 'nullable|string|max:150',
            'category_path' => 'nullable|array',
            'category_path.*' => 'nullable|string|max:150',
            'description' => 'nullable|string|max:2000',
            'uom' => 'required|string|max:50',
            'pack_size' => 'nullable|string|max:100',
            'item_type' => 'nullable|string|in:goods,service,both',
            'cost_price' => 'nullable|numeric|min:0',
            'selling_price' => 'nullable|numeric|min:0',
            'min_stock' => 'nullable|numeric|min:0',
            'target_stock' => 'nullable|numeric|min:0',
            'safety_stock' => 'nullable|numeric|min:0',
            'lead_time_days' => 'nullable|integer|min:0',
            'reorder_moq' => 'nullable|numeric|min:1',
            'reorder_strategy' => 'nullable|string|in:min_max,commissary_push,jit_order,jit_back_to_back',
            'reorder_action_route' => 'nullable|string|in:PO,TRF,HYBRID,purchase_order,internal_transfer',
            'reorder_auto_draft' => 'nullable|boolean',
            'reorder_sync_rule' => 'nullable|boolean',
            'storage_location' => 'nullable|string|max:255',
            'tax_rate' => 'nullable|string|max:60',
            'supplier' => 'nullable|string|max:255',
            'tracking_by' => 'nullable|string|in:lots,quantity,serial',
            'track_stock' => 'nullable|boolean',
            'has_bom' => 'nullable|boolean',
            'can_be_sold' => 'nullable|boolean',
            'can_be_purchased' => 'nullable|boolean',
            'allergens' => 'nullable|array',
            'variants' => 'nullable|array',
            'image_url' => 'nullable|string',
            'is_active' => 'nullable|boolean',
            'inventory_class' => 'nullable|string|in:RAW_MATERIAL,WIP,FINISHED_GOOD,CONSUMABLE,SERVICE',
            'lifecycle_status' => 'nullable|string|in:ACTIVE,BLOCKED,DISCONTINUED,OBSOLETE',
            'block_purchasing' => 'nullable|boolean',
            'block_sales' => 'nullable|boolean',
            'block_movements' => 'nullable|boolean',
            'gl_inventory_account_id' => 'nullable|string|max:64',
            'gl_cogs_account_id' => 'nullable|string|max:64',
            'gl_revenue_account_id' => 'nullable|string|max:64',
            'gl_variance_account_id' => 'nullable|string|max:64',
            'gl_scrap_account_id' => 'nullable|string|max:64',
            'barcodes' => 'nullable|array',
            'barcodes.*.barcode_value' => 'required_with:barcodes|string|max:120',
            'barcodes.*.barcode_type' => 'nullable|string|in:UPC,EAN,INTERNAL,RFID',
            'barcodes.*.uom_code' => 'nullable|string|max:30',
            'barcodes.*.is_primary' => 'nullable|boolean',
            'uom_overrides' => 'nullable|array',
            'uom_overrides.*.from_uom_code' => 'required_with:uom_overrides|string|max:30',
            'uom_overrides.*.to_uom_code' => 'nullable|string|max:30',
            'uom_overrides.*.conversion_rate' => 'required_with:uom_overrides|numeric|gt:0',
        ]);

        $path = collect($validated['category_path'] ?? [])->filter(fn($v) => trim((string) $v) !== '')->values()->all();
        if (empty($path)) {
            $path = [trim((string) ($validated['category'] ?? 'Uncategorized')) ?: 'Uncategorized'];
        }
        $primaryCategory = $path[0];
        $subcategory = $validated['subcategory'] ?? ($path[1] ?? 'Standard');

        $metadata = [
            'subcategory' => $subcategory,
            'category_path' => $path,
            'pack_size' => $validated['pack_size'] ?? '1',
            'item_type' => $validated['item_type'] ?? 'goods',
            'target_stock' => (float) ($validated['target_stock'] ?? 0),
            'safety_stock' => (float) ($validated['safety_stock'] ?? 5),
            'lead_time_days' => (int) ($validated['lead_time_days'] ?? 3),
            'reorder_moq' => (float) ($validated['reorder_moq'] ?? 10),
            'reorder_strategy' => $validated['reorder_strategy'] ?? 'min_max',
            'reorder_action_route' => $validated['reorder_action_route'] ?? 'purchase_order',
            'reorder_auto_draft' => array_key_exists('reorder_auto_draft', $validated) ? (bool) $validated['reorder_auto_draft'] : false,
            'tax_rate' => $validated['tax_rate'] ?? '12% VAT',
            'supplier' => $validated['supplier'] ?? '',
            'tracking_by' => $validated['tracking_by'] ?? 'lots',
            'track_stock' => array_key_exists('track_stock', $validated) ? (bool) $validated['track_stock'] : true,
            'has_bom' => !empty($validated['has_bom']),
            'can_be_sold' => array_key_exists('can_be_sold', $validated) ? (bool) $validated['can_be_sold'] : true,
            'can_be_purchased' => array_key_exists('can_be_purchased', $validated) ? (bool) $validated['can_be_purchased'] : true,
            'allergens' => $validated['allergens'] ?? [],
            'variants' => $validated['variants'] ?? [],
            'image_url' => $validated['image_url'] ?? '',
        ];

        $isUpdate = !empty($validated['id']);

        try {
            $item = DB::transaction(function () use ($validated, $isUpdate, $primaryCategory, $path, $metadata) {
                $this->ensureCategoryPathExists($path);

                $attrs = [
                    'sku' => trim((string) $validated['sku']),
                    'barcode' => $validated['barcode'] ?? null,
                    'name' => trim((string) $validated['name']),
                    'category' => $primaryCategory,
                    'description' => $validated['description'] ?? null,
                    'uom' => strtoupper(trim((string) $validated['uom'])),
                    'cost_price' => round((float) ($validated['cost_price'] ?? 0), 2),
                    'selling_price' => round((float) ($validated['selling_price'] ?? 0), 2),
                    'min_stock' => round((float) ($validated['min_stock'] ?? 0), 2),
                    'max_stock' => round((float) ($validated['target_stock'] ?? 0), 2),
                    'storage_location' => $validated['storage_location'] ?? 'Main Storage / Dry Warehouse',
                    'metadata' => $metadata,
                    'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : true,
                    'inventory_class' => $validated['inventory_class'] ?? 'FINISHED_GOOD',
                    'gl_inventory_account_id' => $validated['gl_inventory_account_id'] ?? null,
                    'gl_cogs_account_id' => $validated['gl_cogs_account_id'] ?? null,
                    'gl_revenue_account_id' => $validated['gl_revenue_account_id'] ?? null,
                    'gl_variance_account_id' => $validated['gl_variance_account_id'] ?? null,
                    'gl_scrap_account_id' => $validated['gl_scrap_account_id'] ?? null,
                ];

                if ($isUpdate) {
                    $existing = InventoryItem::findOrFail((int) $validated['id']);
                    $existing->update($attrs);
                    $saved = $existing->fresh();
                } else {
                    $attrs['current_stock'] = 0;
                    $saved = InventoryItem::create($attrs);
                }

                // Lifecycle transition checks (OBSOLETE blocks if current_stock > 0)
                if (!empty($validated['lifecycle_status'])) {
                    $saved = app(ItemLifecycleService::class)->transitionStatus($saved, $validated['lifecycle_status'], [
                        'block_purchasing' => $validated['block_purchasing'] ?? false,
                        'block_sales' => $validated['block_sales'] ?? false,
                        'block_movements' => $validated['block_movements'] ?? false,
                    ]);
                }

                // Sync multi-barcodes / RFID if supplied
                if (array_key_exists('barcodes', $validated)) {
                    ItemBarcode::where('inventory_item_id', $saved->id)->delete();
                    foreach ($validated['barcodes'] ?? [] as $bc) {
                        $val = trim((string) ($bc['barcode_value'] ?? ''));
                        if ($val === '') continue;
                        ItemBarcode::create([
                            'inventory_item_id' => $saved->id,
                            'barcode_value' => $val,
                            'barcode_type' => strtoupper((string) ($bc['barcode_type'] ?? 'EAN')),
                            'uom_code' => !empty($bc['uom_code']) ? strtoupper((string) $bc['uom_code']) : null,
                            'is_primary' => !empty($bc['is_primary']),
                        ]);
                    }
                }

                // Sync item-specific UOM conversion overrides if supplied
                if (array_key_exists('uom_overrides', $validated)) {
                    ItemUomConversion::where('item_id', (string) $saved->id)->delete();
                    foreach ($validated['uom_overrides'] ?? [] as $ov) {
                        $fromUom = strtoupper(trim((string) ($ov['from_uom_code'] ?? '')));
                        $toUom = strtoupper(trim((string) ($ov['to_uom_code'] ?? $saved->uom)));
                        $rate = (float) ($ov['conversion_rate'] ?? 0);
                        if ($fromUom === '' || $rate <= 0) continue;
                        ItemUomConversion::create([
                            'item_id' => (string) $saved->id,
                            'from_uom_code' => $fromUom,
                            'to_uom_code' => $toUom,
                            'conversion_rate' => $rate,
                            'uom_conversion_is_active' => true,
                            'uom_conversion_created_by' => auth()->user()?->name ?? 'System',
                        ]);
                    }
                }

                $this->recalculateBomsForItemIds([(int) $saved->id]);
                $syncedRule = $this->syncReorderRuleFromItemMaster($saved, $validated);
                return [
                    'item' => $saved->fresh(['barcodes', 'uomOverrides']),
                    'rule' => $syncedRule,
                ];
            });
        } catch (DomainException|\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        $branch = app(CompanyBranchContext::class)->getActiveBranch();
        $savedItem = $item['item'];
        $syncedRule = $item['rule'];
        $atpMap = app(AtpCalculationService::class)->getSixBucketStockMap([(int) $savedItem->id], $branch ? (int) $branch->branch_id : null);

        return response()->json([
            'success' => true,
            'message' => $isUpdate ? 'Product updated successfully.' : 'Product created successfully.',
            'item' => $this->formatInventoryItem($savedItem, $atpMap[(int) $savedItem->id] ?? null, $syncedRule),
        ], $isUpdate ? 200 : 201);
    }

    public function apiImportItems(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.sku' => 'required|string|max:100',
            'items.*.name' => 'required|string|max:255',
            'items.*.barcode' => 'nullable|string|max:100',
            'items.*.category' => 'nullable|string|max:150',
            'items.*.subcategory' => 'nullable|string|max:150',
            'items.*.description' => 'nullable|string|max:2000',
            'items.*.uom' => 'nullable|string|max:50',
            'items.*.cost_price' => 'nullable|numeric|min:0',
            'items.*.selling_price' => 'nullable|numeric|min:0',
            'items.*.tax_rate' => 'nullable|string|max:60',
            'items.*.supplier' => 'nullable|string|max:255',
            'items.*.allergens' => 'nullable|array',
            'items.*.is_active' => 'nullable|boolean',
        ]);

        $added = 0;
        $updated = 0;
        $savedItems = [];

        DB::transaction(function () use ($validated, &$added, &$updated, &$savedItems) {
            $touchedIds = [];
            foreach ($validated['items'] as $row) {
                $sku = trim((string) $row['sku']);
                $category = trim((string) ($row['category'] ?? 'Uncategorized')) ?: 'Uncategorized';
                $sub = trim((string) ($row['subcategory'] ?? 'Standard')) ?: 'Standard';
                $path = $sub !== 'Standard' ? [$category, $sub] : [$category];
                $this->ensureCategoryPathExists($path);

                $existing = InventoryItem::whereRaw('LOWER(sku) = ?', [strtolower($sku)])->first();
                $meta = [
                    'subcategory' => $sub,
                    'category_path' => $path,
                    'tax_rate' => $row['tax_rate'] ?? '12% VAT',
                    'supplier' => $row['supplier'] ?? '',
                    'allergens' => $row['allergens'] ?? [],
                    'tracking_by' => 'lots',
                    'track_stock' => true,
                    'can_be_sold' => true,
                    'can_be_purchased' => true,
                ];

                $attrs = [
                    'sku' => $sku,
                    'barcode' => $row['barcode'] ?? null,
                    'name' => trim((string) $row['name']),
                    'category' => $category,
                    'description' => $row['description'] ?? null,
                    'uom' => strtoupper(trim((string) ($row['uom'] ?? 'PCS'))),
                    'cost_price' => round((float) ($row['cost_price'] ?? 0), 2),
                    'selling_price' => round((float) ($row['selling_price'] ?? 0), 2),
                    'metadata' => array_merge($existing && is_array($existing->metadata) ? $existing->metadata : [], $meta),
                    'is_active' => array_key_exists('is_active', $row) ? (bool) $row['is_active'] : true,
                ];

                if ($existing) {
                    $existing->update($attrs);
                    $fresh = $existing->fresh();
                    $savedItems[] = $this->formatInventoryItem($fresh);
                    $touchedIds[] = (int) $fresh->id;
                    $updated++;
                } else {
                    $attrs['current_stock'] = 0;
                    $created = InventoryItem::create($attrs);
                    $savedItems[] = $this->formatInventoryItem($created);
                    $touchedIds[] = (int) $created->id;
                    $added++;
                }
            }
            if (!empty($touchedIds)) {
                $this->recalculateBomsForItemIds($touchedIds);
            }
        });

        return response()->json([
            'success' => true,
            'added' => $added,
            'updated' => $updated,
            'items' => $savedItems,
        ]);
    }

    public function apiDeleteItem(int $id, ItemLifecycleService $lifecycleSvc): JsonResponse
    {
        $item = InventoryItem::findOrFail($id);

        try {
            $lifecycleSvc->assertDeletable($item);
        } catch (DomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        $item->delete();

        return response()->json([
            'success' => true,
            'deleted_id' => $id,
        ]);
    }

    public function apiTransitionItemLifecycle(Request $request, int $id, ItemLifecycleService $lifecycleSvc): JsonResponse
    {
        $validated = $request->validate([
            'lifecycle_status' => 'required|string|in:ACTIVE,BLOCKED,DISCONTINUED,OBSOLETE',
            'block_purchasing' => 'nullable|boolean',
            'block_sales' => 'nullable|boolean',
            'block_movements' => 'nullable|boolean',
        ]);

        $item = InventoryItem::findOrFail($id);
        try {
            $updated = $lifecycleSvc->transitionStatus($item, $validated['lifecycle_status'], $validated);
        } catch (DomainException|\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => "Item {$updated->sku} lifecycle set to {$updated->lifecycle_status}.",
            'item' => $this->formatInventoryItem($updated->fresh(['barcodes', 'uomOverrides'])),
        ]);
    }

    public function apiLookupItemByBarcode(Request $request, ItemLifecycleService $lifecycleSvc): JsonResponse
    {
        $code = trim((string) $request->query('code', ''));
        $match = $lifecycleSvc->lookupByBarcode($code);
        if (!$match) {
            return response()->json([
                'success' => false,
                'message' => "No active item or barcode matched [{$code}].",
            ], 404);
        }

        return response()->json([
            'success' => true,
            'matched_by' => $match['matched_by'],
            'barcode_type' => $match['barcode_type'],
            'uom_code' => $match['uom_code'],
            'item' => $this->formatInventoryItem($match['item']->fresh(['barcodes', 'uomOverrides'])),
        ]);
    }

    public function apiGetItemAtp(int $id, AtpCalculationService $atpSvc): JsonResponse
    {
        $item = InventoryItem::findOrFail($id);
        $branch = app(CompanyBranchContext::class)->getActiveBranch();
        $map = $atpSvc->getSixBucketStockMap([(int) $item->id], $branch ? (int) $branch->branch_id : null);

        return response()->json([
            'success' => true,
            'item_id' => (int) $item->id,
            'sku' => $item->sku,
            'buckets' => $map[(int) $item->id] ?? [],
        ]);
    }

    public function apiSaveCategory(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'original_name' => 'nullable|string|max:150',
            'name' => 'required|string|max:150',
            'parent_name' => 'nullable|string|max:150',
            'level' => 'nullable|integer|min:1|max:10',
            'icon' => 'nullable|string|max:60',
            'color' => 'nullable|string|max:40',
            'description' => 'nullable|string|max:1000',
            'default_valuation_method' => 'nullable|string|in:FIFO,WEIGHTED_AVERAGE,STANDARD_COST',
            'default_gl_inventory_account_id' => 'nullable|string|max:64',
            'default_gl_cogs_account_id' => 'nullable|string|max:64',
            'default_gl_revenue_account_id' => 'nullable|string|max:64',
        ]);

        $newName = trim((string) $validated['name']);
        $origName = trim((string) ($validated['original_name'] ?? ''));

        $category = DB::transaction(function () use ($validated, $newName, $origName) {
            $existing = $origName !== ''
                ? InventoryCategory::whereRaw('LOWER(name) = ?', [strtolower($origName)])->first()
                : InventoryCategory::whereRaw('LOWER(name) = ?', [strtolower($newName)])->first();

            if ($existing) {
                $existing->update([
                    'name' => $newName,
                    'parent_name' => $validated['parent_name'] ?? null,
                    'level' => (int) ($validated['level'] ?? 1),
                    'icon' => $validated['icon'] ?? 'ph-tag',
                    'slug' => $this->generateUniqueCategorySlug($newName, $existing->id),
                    'badge_color' => $validated['color'] ?? 'purple',
                    'description' => $validated['description'] ?? null,
                    'default_valuation_method' => $validated['default_valuation_method'] ?? $existing->default_valuation_method ?? 'WEIGHTED_AVERAGE',
                    'default_gl_inventory_account_id' => $validated['default_gl_inventory_account_id'] ?? $existing->default_gl_inventory_account_id,
                    'default_gl_cogs_account_id' => $validated['default_gl_cogs_account_id'] ?? $existing->default_gl_cogs_account_id,
                    'default_gl_revenue_account_id' => $validated['default_gl_revenue_account_id'] ?? $existing->default_gl_revenue_account_id,
                    'is_active' => true,
                ]);

                if ($origName !== '' && strcasecmp($origName, $newName) !== 0) {
                    InventoryCategory::whereRaw('LOWER(parent_name) = ?', [strtolower($origName)])
                        ->update(['parent_name' => $newName]);
                    InventoryItem::whereRaw('LOWER(category) = ?', [strtolower($origName)])
                        ->update(['category' => $newName]);
                }

                return $existing->fresh();
            }

            return InventoryCategory::create([
                'name' => $newName,
                'parent_name' => $validated['parent_name'] ?? null,
                'level' => (int) ($validated['level'] ?? 1),
                'icon' => $validated['icon'] ?? 'ph-tag',
                'slug' => $this->generateUniqueCategorySlug($newName),
                'badge_color' => $validated['color'] ?? 'purple',
                'description' => $validated['description'] ?? null,
                'default_valuation_method' => $validated['default_valuation_method'] ?? 'WEIGHTED_AVERAGE',
                'default_gl_inventory_account_id' => $validated['default_gl_inventory_account_id'] ?? null,
                'default_gl_cogs_account_id' => $validated['default_gl_cogs_account_id'] ?? null,
                'default_gl_revenue_account_id' => $validated['default_gl_revenue_account_id'] ?? null,
                'is_active' => true,
            ]);
        });

        return response()->json([
            'success' => true,
            'category' => $category,
        ]);
    }

    public function apiDeleteCategory(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:150',
        ]);
        $catName = trim((string) $validated['name']);
        if (strcasecmp($catName, 'Uncategorized') === 0) {
            return response()->json([
                'success' => false,
                'message' => 'The "Uncategorized" category cannot be deleted.',
            ], 422);
        }

        DB::transaction(function () use ($catName) {
            $target = InventoryCategory::whereRaw('LOWER(name) = ?', [strtolower($catName)])->first();
            $fallbackParent = $target ? $target->parent_name : null;

            InventoryCategory::whereRaw('LOWER(parent_name) = ?', [strtolower($catName)])
                ->update(['parent_name' => $fallbackParent]);

            InventoryItem::whereRaw('LOWER(category) = ?', [strtolower($catName)])
                ->update(['category' => 'Uncategorized']);

            if ($target) {
                $target->delete();
            }
        });

        return response()->json(['success' => true]);
    }

    private function formatCatalogProducts(): array
    {
        return InventoryItem::where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('lifecycle_status')
                  ->orWhere('lifecycle_status', '!=', 'OBSOLETE');
            })
            ->orderBy('name')
            ->get()
            ->map(fn(InventoryItem $item) => $this->formatInventoryItem($item))
            ->values()
            ->all();
    }

    private function formatBomPayload(BillOfMaterials $bom): array
    {
        $bom->loadMissing(['finishedItem', 'items.rawItem', 'outputs.outputItem']);

        return [
            'id' => (int) $bom->id,
            'bom_code' => (string) $bom->bom_code,
            'finished_item_id' => (int) $bom->finished_item_id,
            'productId' => (int) $bom->finished_item_id,
            'sku' => (string) $bom->sku,
            'item_name' => (string) $bom->item_name,
            'category' => (string) ($bom->category ?? $bom->finishedItem?->category ?? 'House Recipe'),
            'uom' => (string) ($bom->uom ?? $bom->finishedItem?->uom ?? 'PCS'),
            'base_uom' => (string) ($bom->finishedItem?->uom ?? $bom->uom ?? 'PCS'),
            'yield_quantity' => (float) $bom->yield_quantity,
            'labor_cost' => (float) $bom->labor_cost,
            'overhead_cost' => (float) $bom->overhead_cost,
            'total_raw_cost' => (float) $bom->total_raw_cost,
            'total_cost' => (float) $bom->total_cost,
            'unit_cost' => (float) $bom->unit_cost,
            'selling_price' => (float) $bom->selling_price,
            'margin_percentage' => (float) $bom->margin_percentage,
            'prep_time_minutes' => (int) ($bom->prep_time_minutes ?? 30),
            'shelf_life_days' => (int) ($bom->shelf_life_days ?? 7),
            'instructions' => $bom->instructions,
            'explode_on_sale' => (bool) ($bom->explode_on_sale ?? true),
            'has_uom_warning' => (bool) ($bom->has_uom_warning ?? false),
            'is_active' => (bool) $bom->is_active,
            'created_by' => (string) ($bom->created_by ?? 'System Admin'),
            'created_at' => $bom->created_at?->toIso8601String(),
            'updated_at' => $bom->updated_at?->toIso8601String(),
            'ingredients' => $bom->items->map(function (BillOfMaterialsItem $line) {
                return [
                    'id' => (int) $line->id,
                    'raw_item_id' => (int) $line->raw_item_id,
                    'sku' => (string) $line->sku,
                    'name' => (string) $line->raw_item_name,
                    'uom' => (string) $line->uom,
                    'base_uom' => (string) ($line->rawItem?->uom ?? $line->uom),
                    'quantity' => (float) $line->quantity,
                    'base_cost' => (float) ($line->rawItem?->cost_price ?? 0),
                    'unit_cost' => (float) $line->unit_cost,
                    'total_cost' => (float) $line->total_cost,
                    'waste_percentage' => (float) ($line->waste_percentage ?? 0),
                    'notes' => $line->notes,
                ];
            })->values()->all(),
            'outputs' => $bom->outputs->map(function (BillOfMaterialsOutput $out) {
                return [
                    'id' => (int) $out->id,
                    'output_type' => (string) $out->output_type,
                    'output_item_id' => $out->output_item_id ? (int) $out->output_item_id : null,
                    'sku' => (string) $out->sku,
                    'name' => (string) $out->item_name,
                    'uom' => (string) $out->uom,
                    'base_uom' => (string) ($out->outputItem?->uom ?? $out->uom),
                    'expected_quantity' => (float) $out->expected_quantity,
                    'cost_allocation_pct' => (float) $out->cost_allocation_pct,
                    'shares_same_recipe' => (bool) $out->shares_same_recipe,
                    'notes' => $out->notes,
                ];
            })->values()->all(),
        ];
    }

    private function resolveUomFactorForBom(string $fromCode, string $toCode, $uomMap): array
    {
        $fromUpper = strtoupper(trim($fromCode));
        $toUpper = strtoupper(trim($toCode));
        if ($fromUpper === '' || $toUpper === '' || $fromUpper === $toUpper) {
            return ['linked' => true, 'factor' => 1.0];
        }

        $fromUnit = $uomMap->get($fromUpper);
        $toUnit = $uomMap->get($toUpper);
        if (!$fromUnit || !$toUnit) {
            return ['linked' => false, 'factor' => 1.0];
        }

        if (strtoupper((string) $fromUnit->uom_category) !== strtoupper((string) $toUnit->uom_category)) {
            return ['linked' => false, 'factor' => 1.0];
        }

        $toRatio = (float) ($toUnit->base_ratio ?: 1.0);
        $factor = $toRatio > 0 ? ((float) ($fromUnit->base_ratio ?: 1.0) / $toRatio) : 1.0;

        return ['linked' => true, 'factor' => $factor];
    }

    private function recalculateBomsForItemIds(array $itemIds): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $itemIds), fn($id) => $id > 0)));
        if (empty($ids)) {
            return;
        }

        $bomIdsFromHeader = BillOfMaterials::whereIn('finished_item_id', $ids)->pluck('id')->all();
        $bomIdsFromLines = BillOfMaterialsItem::whereIn('raw_item_id', $ids)->pluck('bill_of_materials_id')->all();
        $affectedBomIds = array_values(array_unique(array_merge($bomIdsFromHeader, $bomIdsFromLines)));
        if (empty($affectedBomIds)) {
            return;
        }

        $uomMap = UnitOfMeasure::where('uom_is_active', true)
            ->get()
            ->keyBy(fn($u) => strtoupper((string) $u->uom_code));

        $boms = BillOfMaterials::with(['finishedItem', 'items.rawItem', 'outputs.outputItem'])
            ->whereIn('id', $affectedBomIds)
            ->get();

        foreach ($boms as $bom) {
            $hasUomWarning = false;
            $finishedBaseUom = (string) ($bom->finishedItem?->uom ?? $bom->uom ?? 'PCS');
            $yieldCheck = $this->resolveUomFactorForBom((string) $bom->uom, $finishedBaseUom, $uomMap);
            if (!$yieldCheck['linked']) {
                $hasUomWarning = true;
            }

            $totalRawCost = 0.0;
            foreach ($bom->items as $line) {
                $rawItem = $line->rawItem;
                $baseCost = (float) ($rawItem?->cost_price ?? 0);
                $baseUom = (string) ($rawItem?->uom ?? $line->uom);
                $uomRes = $this->resolveUomFactorForBom((string) $line->uom, $baseUom, $uomMap);
                if (!$uomRes['linked']) {
                    $hasUomWarning = true;
                }

                $qty = (float) $line->quantity;
                $wastePct = (float) ($line->waste_percentage ?? 0);
                $convertedUnitCost = round($baseCost * $uomRes['factor'], 4);
                $lineTotal = round($qty * (1 + ($wastePct / 100)) * ($baseCost * $uomRes['factor']), 2);
                $totalRawCost += $lineTotal;

                $line->update([
                    'raw_item_name' => $rawItem ? (string) $rawItem->name : $line->raw_item_name,
                    'sku' => $rawItem ? (string) $rawItem->sku : $line->sku,
                    'unit_cost' => $convertedUnitCost,
                    'total_cost' => $lineTotal,
                ]);
            }

            $allocatedOtherPct = 0.0;
            foreach ($bom->outputs as $out) {
                $outBaseUom = (string) ($out->outputItem?->uom ?? $out->uom);
                $outUomRes = $this->resolveUomFactorForBom((string) $out->uom, $outBaseUom, $uomMap);
                if (!$outUomRes['linked']) {
                    $hasUomWarning = true;
                }
                $allocPct = (float) ($out->cost_allocation_pct ?? 0);
                if ($out->output_type === 'CO_PRODUCT' || ($out->output_type === 'BY_PRODUCT' && $allocPct > 0)) {
                    $allocatedOtherPct += $allocPct;
                }
            }

            $laborCost = (float) ($bom->labor_cost ?? 0);
            $overheadCost = (float) ($bom->overhead_cost ?? 0);
            $yieldQty = (float) ($bom->yield_quantity ?: 1);
            $totalRawCost = round($totalRawCost, 2);
            $totalCost = round($totalRawCost + $laborCost + $overheadCost, 2);
            $primaryAllocPct = max(0.0, 100.0 - min(100.0, $allocatedOtherPct));
            $unitCost = $yieldQty > 0 ? round(($totalCost * ($primaryAllocPct / 100.0)) / $yieldQty, 2) : $totalCost;

            $sellingPrice = ($bom->finishedItem && in_array((int) $bom->finished_item_id, $ids, true))
                ? (float) ($bom->finishedItem->selling_price ?? $bom->selling_price)
                : (float) ($bom->selling_price ?? 0);

            $marginPct = 0.0;
            if ($sellingPrice > 0) {
                $marginPct = round((($sellingPrice - $unitCost) / $sellingPrice) * 100, 2);
            } elseif ($unitCost > 0) {
                $marginPct = -100.0;
            }

            $bom->update([
                'item_name' => $bom->finishedItem ? (string) $bom->finishedItem->name : $bom->item_name,
                'sku' => $bom->finishedItem ? (string) $bom->finishedItem->sku : $bom->sku,
                'category' => $bom->finishedItem?->category ?? $bom->category,
                'total_raw_cost' => $totalRawCost,
                'total_cost' => $totalCost,
                'unit_cost' => $unitCost,
                'selling_price' => round($sellingPrice, 2),
                'margin_percentage' => $marginPct,
                'has_uom_warning' => $hasUomWarning,
            ]);
        }
    }

    public function recipeManagement(): View
    {
        $boms = BillOfMaterials::with(['finishedItem', 'items.rawItem', 'outputs.outputItem'])
            ->where('is_active', true)
            ->orderBy('item_name')
            ->get();

        return view('inventory.recipe-management', [
            'initialBoms' => $boms->map(fn(BillOfMaterials $b) => $this->formatBomPayload($b))->values()->all(),
            'initialProducts' => $this->formatCatalogProducts(),
            'initialCategories' => InventoryCategory::orderBy('name')->get(),
        ]);
    }

    public function apiGetBoms(): JsonResponse
    {
        $boms = BillOfMaterials::with(['finishedItem', 'items.rawItem', 'outputs.outputItem'])
            ->where('is_active', true)
            ->orderBy('item_name')
            ->get();

        return response()->json([
            'success' => true,
            'boms' => $boms->map(fn(BillOfMaterials $b) => $this->formatBomPayload($b))->values()->all(),
            'products' => $this->formatCatalogProducts(),
        ]);
    }

    public function apiSaveBom(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id' => 'nullable|integer|exists:bom_header,id',
            'finished_item_id' => 'required|integer|exists:item_master,id',
            'uom' => 'required|string|max:50',
            'yield_quantity' => 'required|numeric|gt:0',
            'labor_cost' => 'nullable|numeric|min:0',
            'overhead_cost' => 'nullable|numeric|min:0',
            'selling_price' => 'nullable|numeric|min:0',
            'prep_time_minutes' => 'nullable|integer|min:0',
            'shelf_life_days' => 'nullable|integer|min:0',
            'instructions' => 'nullable|string|max:5000',
            'explode_on_sale' => 'nullable|boolean',
            'has_uom_warning' => 'nullable|boolean',
            'ingredients' => 'required|array|min:1',
            'ingredients.*.raw_item_id' => 'required|integer|exists:item_master,id',
            'ingredients.*.uom' => 'required|string|max:50',
            'ingredients.*.quantity' => 'required|numeric|gt:0',
            'ingredients.*.unit_cost' => 'nullable|numeric|min:0',
            'ingredients.*.waste_percentage' => 'nullable|numeric|min:0|max:100',
            'ingredients.*.notes' => 'nullable|string|max:500',
            'outputs' => 'nullable|array',
            'outputs.*.output_type' => 'required|string|in:QUALITY_GRADE,CO_PRODUCT,BY_PRODUCT',
            'outputs.*.output_item_id' => 'required|integer|exists:item_master,id',
            'outputs.*.uom' => 'required|string|max:50',
            'outputs.*.expected_quantity' => 'required|numeric|gt:0',
            'outputs.*.cost_allocation_pct' => 'nullable|numeric|min:0|max:100',
            'outputs.*.shares_same_recipe' => 'nullable|boolean',
            'outputs.*.notes' => 'nullable|string|max:500',
        ]);

        $outputsInput = $validated['outputs'] ?? [];
        $coProductAllocSum = 0.0;
        foreach ($outputsInput as $outRow) {
            if (($outRow['output_type'] ?? '') === 'CO_PRODUCT') {
                $coProductAllocSum += (float) ($outRow['cost_allocation_pct'] ?? 0);
            }
        }
        if ($coProductAllocSum > 100.0 + 0.0001) {
            return response()->json([
                'success' => false,
                'message' => 'Total Co-Product cost allocation percentage cannot exceed 100%.',
            ], 422);
        }

        $finishedItem = InventoryItem::findOrFail($validated['finished_item_id']);
        $uomMap = UnitOfMeasure::where('uom_is_active', true)->get()->keyBy(fn($u) => strtoupper((string) $u->uom_code));
        $rawItemsMap = InventoryItem::whereIn(
            'id',
            collect($validated['ingredients'])->pluck('raw_item_id')->unique()->values()
        )->get()->keyBy('id');

        $outputItemIds = collect($outputsInput)->pluck('output_item_id')->filter()->unique()->values();
        $outputItemsMap = $outputItemIds->isNotEmpty()
            ? InventoryItem::whereIn('id', $outputItemIds)->get()->keyBy('id')
            : collect();

        $hasUomWarning = !empty($validated['has_uom_warning']);
        $yieldCheck = $this->resolveUomFactorForBom((string) $validated['uom'], (string) ($finishedItem->uom ?? $validated['uom']), $uomMap);
        if (!$yieldCheck['linked']) {
            $hasUomWarning = true;
        }

        $preparedLines = [];
        $totalRawCost = 0.0;

        foreach ($validated['ingredients'] as $ing) {
            $rawItem = $rawItemsMap->get((int) $ing['raw_item_id']);
            if (!$rawItem) {
                continue;
            }
            $uomRes = $this->resolveUomFactorForBom((string) $ing['uom'], (string) ($rawItem->uom ?? $ing['uom']), $uomMap);
            if (!$uomRes['linked']) {
                $hasUomWarning = true;
            }

            $qty = (float) $ing['quantity'];
            $wastePct = (float) ($ing['waste_percentage'] ?? 0);
            // View-only authoritative costing: always derive from Item Master cost_price & UOM ratio
            $baseCost = (float) ($rawItem->cost_price ?? 0);
            $convertedUnitCost = round($baseCost * $uomRes['factor'], 4);

            $effectiveQty = $qty * $uomRes['factor'] * (1 + ($wastePct / 100));
            $lineTotal = round($effectiveQty * $baseCost, 2);
            $totalRawCost += $lineTotal;

            $preparedLines[] = [
                'raw_item_id' => (int) $rawItem->id,
                'sku' => (string) $rawItem->sku,
                'raw_item_name' => (string) $rawItem->name,
                'uom' => strtoupper(trim((string) $ing['uom'])),
                'quantity' => round($qty, 4),
                'unit_cost' => $convertedUnitCost,
                'total_cost' => $lineTotal,
                'waste_percentage' => round($wastePct, 2),
                'notes' => $ing['notes'] ?? null,
            ];
        }

        $preparedOutputs = [];
        $allocatedOtherPct = 0.0;
        foreach ($outputsInput as $outRow) {
            $outItem = $outputItemsMap->get((int) $outRow['output_item_id']);
            if (!$outItem) {
                continue;
            }
            $outUomRes = $this->resolveUomFactorForBom((string) $outRow['uom'], (string) ($outItem->uom ?? $outRow['uom']), $uomMap);
            if (!$outUomRes['linked']) {
                $hasUomWarning = true;
            }

            $outType = (string) $outRow['output_type'];
            $allocPct = (float) ($outRow['cost_allocation_pct'] ?? 0);
            if ($outType === 'CO_PRODUCT' || ($outType === 'BY_PRODUCT' && $allocPct > 0)) {
                $allocatedOtherPct += $allocPct;
            }
            $sharesSameRecipe = $outType === 'QUALITY_GRADE' || !empty($outRow['shares_same_recipe']);

            $preparedOutputs[] = [
                'output_type' => $outType,
                'output_item_id' => (int) $outItem->id,
                'sku' => (string) $outItem->sku,
                'item_name' => (string) $outItem->name,
                'uom' => strtoupper(trim((string) $outRow['uom'])),
                'expected_quantity' => round((float) $outRow['expected_quantity'], 4),
                'cost_allocation_pct' => round($allocPct, 2),
                'shares_same_recipe' => $sharesSameRecipe,
                'notes' => $outRow['notes'] ?? null,
            ];
        }

        $laborCost = (float) ($validated['labor_cost'] ?? 0);
        $overheadCost = (float) ($validated['overhead_cost'] ?? 0);
        $yieldQty = (float) $validated['yield_quantity'];
        $totalRawCost = round($totalRawCost, 2);
        $totalCost = round($totalRawCost + $laborCost + $overheadCost, 2);

        $primaryAllocPct = max(0.0, 100.0 - min(100.0, $allocatedOtherPct));
        $allocatedPrimaryCost = $totalCost * ($primaryAllocPct / 100.0);
        $unitCost = $yieldQty > 0 ? round($allocatedPrimaryCost / $yieldQty, 2) : $totalCost;

        $sellingPrice = isset($validated['selling_price']) && is_numeric($validated['selling_price'])
            ? (float) $validated['selling_price']
            : (float) ($finishedItem->selling_price ?? 0);

        $marginPct = 0.0;
        if ($sellingPrice > 0) {
            $marginPct = round((($sellingPrice - $unitCost) / $sellingPrice) * 100, 2);
        } elseif ($unitCost > 0) {
            $marginPct = -100.0;
        }

        $isUpdate = !empty($validated['id']);

        $savedBom = DB::transaction(function () use (
            $validated,
            $isUpdate,
            $finishedItem,
            $yieldQty,
            $laborCost,
            $overheadCost,
            $totalRawCost,
            $totalCost,
            $unitCost,
            $sellingPrice,
            $marginPct,
            $hasUomWarning,
            $preparedLines,
            $preparedOutputs
        ) {
            if ($isUpdate) {
                $bom = BillOfMaterials::findOrFail((int) $validated['id']);
                $bom->update([
                    'finished_item_id' => $finishedItem->id,
                    'sku' => $finishedItem->sku,
                    'item_name' => $finishedItem->name,
                    'category' => $finishedItem->category ?? 'House Recipe',
                    'uom' => strtoupper(trim((string) $validated['uom'])),
                    'yield_quantity' => $yieldQty,
                    'labor_cost' => round($laborCost, 2),
                    'overhead_cost' => round($overheadCost, 2),
                    'total_raw_cost' => $totalRawCost,
                    'total_cost' => $totalCost,
                    'unit_cost' => $unitCost,
                    'selling_price' => round($sellingPrice, 2),
                    'margin_percentage' => $marginPct,
                    'prep_time_minutes' => (int) ($validated['prep_time_minutes'] ?? $bom->prep_time_minutes ?? 30),
                    'shelf_life_days' => (int) ($validated['shelf_life_days'] ?? $bom->shelf_life_days ?? 7),
                    'instructions' => $validated['instructions'] ?? null,
                    'explode_on_sale' => array_key_exists('explode_on_sale', $validated)
                        ? (bool) $validated['explode_on_sale']
                        : (bool) ($bom->explode_on_sale ?? true),
                    'has_uom_warning' => $hasUomWarning,
                    'is_active' => true,
                ]);
                $bom->items()->delete();
                $bom->outputs()->delete();
            } else {
                $prefix = 'BOM-' . date('Ymd') . '-';
                $seq = BillOfMaterials::whereDate('created_at', date('Y-m-d'))->count() + 1;
                do {
                    $bomCode = $prefix . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
                    $seq++;
                } while (BillOfMaterials::where('bom_code', $bomCode)->exists());

                $bom = BillOfMaterials::create([
                    'bom_code' => $bomCode,
                    'finished_item_id' => $finishedItem->id,
                    'sku' => $finishedItem->sku,
                    'item_name' => $finishedItem->name,
                    'category' => $finishedItem->category ?? 'House Recipe',
                    'uom' => strtoupper(trim((string) $validated['uom'])),
                    'yield_quantity' => $yieldQty,
                    'labor_cost' => round($laborCost, 2),
                    'overhead_cost' => round($overheadCost, 2),
                    'total_raw_cost' => $totalRawCost,
                    'total_cost' => $totalCost,
                    'unit_cost' => $unitCost,
                    'selling_price' => round($sellingPrice, 2),
                    'margin_percentage' => $marginPct,
                    'prep_time_minutes' => (int) ($validated['prep_time_minutes'] ?? 30),
                    'shelf_life_days' => (int) ($validated['shelf_life_days'] ?? 7),
                    'instructions' => $validated['instructions'] ?? null,
                    'explode_on_sale' => array_key_exists('explode_on_sale', $validated)
                        ? (bool) $validated['explode_on_sale']
                        : true,
                    'has_uom_warning' => $hasUomWarning,
                    'is_active' => true,
                    'created_by' => auth()->user()?->name ?? 'System Admin',
                ]);
            }

            foreach ($preparedLines as $line) {
                $bom->items()->create($line);
            }
            foreach ($preparedOutputs as $out) {
                $bom->outputs()->create($out);
            }

            return $bom->fresh(['finishedItem', 'items.rawItem', 'outputs.outputItem']);
        });

        return response()->json([
            'success' => true,
            'message' => $isUpdate ? 'BOM configuration updated successfully.' : 'BOM configuration created successfully.',
            'bom' => $this->formatBomPayload($savedBom),
        ], $isUpdate ? 200 : 201);
    }

    public function apiDeleteBom(int $id): JsonResponse
    {
        $bom = BillOfMaterials::findOrFail($id);

        DB::transaction(function () use ($bom) {
            $bom->items()->delete();
            $bom->outputs()->delete();
            $bom->delete();
        });

        return response()->json([
            'success' => true,
            'deleted_id' => $id,
            'message' => 'BOM deleted successfully.',
        ]);
    }

    /**
     * Configuration: Unit of Measure (UOM) Directory & Management
     */
    public function uomConfiguration(): View
    {
        $categories = UomCategory::orderBy('category_name')->get();
        $units = UnitOfMeasure::orderBy('uom_category')->orderBy('uom_code')->get();

        return view('inventory.uom-configuration', [
            'initialCategories' => $categories,
            'initialUnits' => $units,
        ]);
    }

    /**
     * JSON API: Get all active UOMs and Categories for cross-app hydration
     */
    public function apiGetUoms(Request $request): JsonResponse
    {
        $includeInactive = $request->boolean('include_inactive') || $request->boolean('all');

        $categoriesQuery = UomCategory::query()->orderBy('category_name');
        if (!$includeInactive) {
            $categoriesQuery->where('category_is_active', true);
        }
        $categories = $categoriesQuery->get();

        $unitsQuery = UnitOfMeasure::query()->orderBy('uom_category')->orderBy('base_ratio');
        if (!$includeInactive) {
            $activeCategoryCodes = $categories->pluck('category_code')->toArray();
            $unitsQuery->where('uom_is_active', true)
                       ->whereIn('uom_category', $activeCategoryCodes);
        }
        $units = $unitsQuery->get();

        return response()->json([
            'success' => true,
            'categories' => $categories,
            'units' => $units,
        ])->header('Cache-Control', 'no-cache, no-store, must-revalidate')
          ->header('Pragma', 'no-cache')
          ->header('Expires', '0');
    }

    /**
     * JSON API: Store new Unit of Measure
     */
    public function apiSaveUom(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'uom_code' => 'required|string|max:20|unique:units_of_measure,uom_code',
            'uom_name' => 'required|string|max:100',
            'uom_category' => 'required|string|max:50',
            'uom_type' => 'nullable|string|in:REFERENCE,GREATER,SMALLER',
            'base_ratio' => 'required|numeric|min:0.000001',
            'is_base_unit' => 'nullable|boolean',
            'rounding_precision' => 'nullable|numeric|min:0.0001',
        ]);

        $isBase = !empty($validated['is_base_unit']);

        // If marked as base unit, update any existing base unit in this category to false
        if ($isBase) {
            UnitOfMeasure::where('uom_category', $validated['uom_category'])
                ->where('is_base_unit', true)
                ->update(['is_base_unit' => false, 'uom_type' => 'GREATER']);
            
            UomCategory::where('category_code', $validated['uom_category'])
                ->update(['base_uom_code' => strtoupper($validated['uom_code'])]);
        }

        $userId = auth()->id() ?? null;

        $uom = UnitOfMeasure::create([
            'uom_id' => (string) Str::uuid(),
            'uom_code' => strtoupper(trim($validated['uom_code'])),
            'uom_name' => trim($validated['uom_name']),
            'uom_category' => strtoupper(trim($validated['uom_category'])),
            'uom_type' => $isBase ? 'REFERENCE' : ($validated['uom_type'] ?? 'GREATER'),
            'base_ratio' => $isBase ? 1.000000 : $validated['base_ratio'],
            'is_base_unit' => $isBase,
            'rounding_precision' => $validated['rounding_precision'] ?? 0.0100,
            'uom_is_active' => true,
            'uom_created_by' => $userId,
            'uom_updated_by' => $userId,
        ]);

        return response()->json([
            'success' => true,
            'message' => "Unit of measure '{$uom->uom_code}' successfully created.",
            'uom' => $uom,
        ]);
    }

    /**
     * JSON API: Update existing Unit of Measure
     */
    public function apiUpdateUom(Request $request, string $id): JsonResponse
    {
        $uom = UnitOfMeasure::findOrFail($id);

        $validated = $request->validate([
            'uom_code' => 'required|string|max:20|unique:units_of_measure,uom_code,' . $id . ',uom_id',
            'uom_name' => 'required|string|max:100',
            'uom_category' => 'required|string|max:50',
            'uom_type' => 'nullable|string|in:REFERENCE,GREATER,SMALLER',
            'base_ratio' => 'required|numeric|min:0.000001',
            'is_base_unit' => 'nullable|boolean',
            'rounding_precision' => 'nullable|numeric|min:0.0001',
            'uom_is_active' => 'nullable|boolean',
        ]);

        $isBase = !empty($validated['is_base_unit']);

        if ($isBase && !$uom->is_base_unit) {
            UnitOfMeasure::where('uom_category', $validated['uom_category'])
                ->where('is_base_unit', true)
                ->where('uom_id', '!=', $id)
                ->update(['is_base_unit' => false, 'uom_type' => 'GREATER']);

            UomCategory::where('category_code', $validated['uom_category'])
                ->update(['base_uom_code' => strtoupper($validated['uom_code'])]);
        }

        $userId = auth()->id() ?? null;

        $uom->update([
            'uom_code' => strtoupper(trim($validated['uom_code'])),
            'uom_name' => trim($validated['uom_name']),
            'uom_category' => strtoupper(trim($validated['uom_category'])),
            'uom_type' => $isBase ? 'REFERENCE' : ($validated['uom_type'] ?? $uom->uom_type),
            'base_ratio' => $isBase ? 1.000000 : $validated['base_ratio'],
            'is_base_unit' => $isBase,
            'rounding_precision' => $validated['rounding_precision'] ?? $uom->rounding_precision,
            'uom_is_active' => isset($validated['uom_is_active']) ? (bool) $validated['uom_is_active'] : $uom->uom_is_active,
            'uom_updated_by' => $userId,
        ]);

        return response()->json([
            'success' => true,
            'message' => "Unit of measure '{$uom->uom_code}' successfully updated.",
            'uom' => $uom,
        ]);
    }

    /**
     * JSON API: Toggle UOM active status
     */
    public function apiToggleUomActive(Request $request, string $id): JsonResponse
    {
        $uom = UnitOfMeasure::findOrFail($id);
        $uom->uom_is_active = !$uom->uom_is_active;
        $uom->uom_updated_by = auth()->id() ?? null;
        $uom->save();

        $statusStr = $uom->uom_is_active ? 'activated' : 'deactivated';

        return response()->json([
            'success' => true,
            'message' => "Unit '{$uom->uom_code}' has been {$statusStr}.",
            'is_active' => $uom->uom_is_active,
            'uom' => $uom,
        ]);
    }

    /**
     * JSON API: Create New UOM Category
     */
    public function apiSaveUomCategory(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category_code' => 'required|string|max:50|unique:uom_categories,category_code',
            'category_name' => 'required|string|max:100',
            'category_description' => 'nullable|string|max:500',
            'base_uom_code' => 'nullable|string|max:20',
        ]);

        $userId = auth()->id() ?? null;

        $category = UomCategory::create([
            'category_id' => (string) Str::uuid(),
            'category_code' => strtoupper(trim($validated['category_code'])),
            'category_name' => trim($validated['category_name']),
            'category_description' => $validated['category_description'] ?? null,
            'base_uom_code' => !empty($validated['base_uom_code']) ? strtoupper(trim($validated['base_uom_code'])) : null,
            'category_is_active' => true,
            'category_created_by' => $userId,
            'category_updated_by' => $userId,
        ]);

        return response()->json([
            'success' => true,
            'message' => "Category '{$category->category_name}' successfully created.",
            'category' => $category,
        ]);
    }

    /**
     * JSON API: Toggle UOM Category active status and cascade deactivation to child units
     */
    public function apiToggleUomCategoryActive(Request $request, string $id): JsonResponse
    {
        $category = UomCategory::where('category_id', $id)
            ->orWhere('category_code', $id)
            ->firstOrFail();

        $category->category_is_active = !$category->category_is_active;
        $category->category_updated_by = auth()->id() ?? null;
        $category->save();

        $affectedCount = 0;
        // If category is deactivated, cascade deactivation to all child UOMs
        if (!$category->category_is_active) {
            $affectedCount = UnitOfMeasure::where('uom_category', $category->category_code)
                ->where('uom_is_active', true)
                ->update([
                    'uom_is_active' => false,
                    'uom_updated_by' => auth()->id() ?? null,
                    'uom_updated_at' => now(),
                ]);
        }

        $statusStr = $category->category_is_active ? 'activated' : 'deactivated';
        $message = $category->category_is_active
            ? "Category '{$category->category_name}' has been activated."
            : "Category '{$category->category_name}' has been deactivated and {$affectedCount} unit(s) archived.";

        return response()->json([
            'success' => true,
            'message' => $message,
            'is_active' => $category->category_is_active,
            'category' => $category,
            'affected_units_count' => $affectedCount,
        ]);
    }

    private function buildProductionPayload(ManufacturingService $mfg): array
    {
        $productionOrders = ProductionOrder::with(['finishedItem', 'billOfMaterials', 'items.rawItem', 'outputs.outputItem'])
            ->orderByDesc('id')
            ->take(100)
            ->get();

        $boms = BillOfMaterials::with(['finishedItem', 'items.rawItem', 'outputs.outputItem'])
            ->where('is_active', true)
            ->orderBy('item_name')
            ->get()
            ->map(fn(BillOfMaterials $b) => $this->formatBomPayload($b))
            ->values()
            ->all();

        $products = $this->formatCatalogProducts();
        $locations = WarehouseLocation::where('location_is_active', true)
            ->orderByDesc('is_quarantine')
            ->orderBy('location_name')
            ->get(['location_id', 'location_code', 'location_name', 'location_type', 'is_quarantine', 'behavior'])
            ->values()
            ->all();

        $vendors = ProcurementVendor::where('is_active', true)
            ->orderBy('legal_name')
            ->get(['id', 'vendor_code', 'legal_name', 'trade_name'])
            ->values()
            ->all();

        $recentLots = StockLedger::whereNotNull('batch_lot_no')
            ->where('batch_lot_no', '!=', '')
            ->where('quantity_change', '>', 0)
            ->orderBy('expiry_date')
            ->orderByDesc('id')
            ->take(200)
            ->get(['sku', 'batch_lot_no', 'expiry_date', 'storage_location', 'after_quantity'])
            ->groupBy('sku')
            ->map(fn($rows) => $rows->unique('batch_lot_no')->take(6)->values())
            ->toArray();

        $completedBatches = ProductionOrder::where('status', 'COMPLETED')->count();
        $totalUnitsProduced = (float) ProductionOrder::where('status', 'COMPLETED')->sum('actual_quantity');
        $totalProductionValuation = (float) ProductionOrder::where('status', 'COMPLETED')->sum('net_production_cost');
        if ($totalProductionValuation <= 0) {
            $totalProductionValuation = (float) ProductionOrder::where('status', 'COMPLETED')->sum('total_production_cost');
        }
        $avgYieldEfficiency = (float) (ProductionOrder::where('status', 'COMPLETED')->avg('yield_efficiency_percent') ?? 100);
        $analytics = $mfg->buildAnalytics($productionOrders);

        return [
            'orders' => $productionOrders,
            'boms' => $boms,
            'products' => $products,
            'locations' => $locations,
            'vendors' => $vendors,
            'recentLots' => $recentLots,
            'analytics' => $analytics,
            'stats' => [
                'completedBatches' => $completedBatches,
                'totalUnitsProduced' => $totalUnitsProduced,
                'totalProductionValuation' => $totalProductionValuation,
                'avgYieldEfficiency' => $avgYieldEfficiency,
                'qcHoldCount' => $analytics['qc_hold_count'] ?? 0,
            ],
        ];
    }

    /**
     * Production / Kitchen Assembly & Process Manufacturing Module
     */
    public function production(Request $request, ManufacturingService $mfg): View
    {
        $payload = $this->buildProductionPayload($mfg);

        return view('inventory.production', [
            'initialOrders' => $payload['orders'],
            'initialBoms' => $payload['boms'],
            'initialProducts' => $payload['products'],
            'initialLocations' => $payload['locations'],
            'initialVendors' => $payload['vendors'],
            'recentLots' => $payload['recentLots'],
            'initialAnalytics' => $payload['analytics'],
            'initialCategories' => InventoryCategory::where('is_active', true)->orderBy('name')->get(),
            'stats' => $payload['stats'],
        ]);
    }

    /**
     * API: Production Live Payload
     */
    public function apiGetProductionData(ManufacturingService $mfg): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->buildProductionPayload($mfg),
        ]);
    }

    /**
     * API: Create / Post a Multi-Output Production Batch
     */
    public function apiCreateProductionOrder(Request $request, ManufacturingService $mfg): JsonResponse
    {
        $validated = $request->validate([
            'bill_of_materials_id' => 'required|exists:bom_header,id',
            'planned_quantity' => 'required|numeric|min:0.01',
            'actual_quantity' => 'nullable|numeric|min:0.01',
            'production_date' => 'required|date',
            'expiry_date' => 'nullable|date',
            'kitchen_station' => 'nullable|string|max:120',
            'work_center' => 'nullable|string|max:120',
            'destination_location_id' => 'nullable|string|max:64',
            'subcontractor_vendor_id' => 'nullable|integer',
            'allocation_method' => 'nullable|string|in:FIXED_PCT,WEIGHT,NRV,SHARED_GRADE',
            'execution_mode' => 'nullable|string|in:BACKFLUSH,MANUAL_ISSUE',
            'target_status' => 'nullable|string|in:PLANNED,IN_PROGRESS,QC_HOLD,COMPLETED',
            'qc_hold_required' => 'nullable|boolean',
            'labor_cost' => 'nullable|numeric|min:0',
            'overhead_cost' => 'nullable|numeric|min:0',
            'downtime_minutes' => 'nullable|integer|min:0',
            'downtime_reason' => 'nullable|string|max:160',
            'scrap_reason' => 'nullable|string|max:120',
            'produced_by' => 'required|string|max:255',
            'verified_by' => 'nullable|string|max:255',
            'proceed_with_shortage' => 'nullable|boolean',
            'quality_notes' => 'nullable|string|max:1000',
            'qc_metrics' => 'nullable|array',
            'components' => 'nullable|array',
            'components.*.raw_item_id' => 'required_with:components|integer|exists:item_master,id',
            'components.*.uom' => 'nullable|string|max:50',
            'components.*.required_qty' => 'nullable|numeric|min:0',
            'components.*.actual_consumed_qty' => 'nullable|numeric|min:0',
            'components.*.bom_standard_qty' => 'nullable|numeric|min:0',
            'components.*.source_lot_number' => 'nullable|string|max:120',
            'components.*.variant_sku' => 'nullable|string|max:120',
            'components.*.variant_name' => 'nullable|string|max:160',
            'components.*.variant_group' => 'nullable|string|max:80',
            'components.*.is_substitute' => 'nullable|boolean',
            'components.*.notes' => 'nullable|string|max:500',
            'outputs' => 'nullable|array',
            'outputs.*.output_type' => 'required_with:outputs|string|in:PRIMARY,QUALITY_GRADE,CO_PRODUCT,BY_PRODUCT,SCRAP',
            'outputs.*.output_item_id' => 'nullable|integer|exists:item_master,id',
            'outputs.*.grade_label' => 'nullable|string|max:60',
            'outputs.*.uom' => 'nullable|string|max:50',
            'outputs.*.expected_quantity' => 'nullable|numeric|min:0',
            'outputs.*.output_quantity' => 'required_with:outputs|numeric|min:0',
            'outputs.*.output_scrap_quantity' => 'nullable|numeric|min:0',
            'outputs.*.cost_allocation_pct' => 'nullable|numeric|min:0|max:100',
            'outputs.*.salvage_unit_value' => 'nullable|numeric|min:0',
            'outputs.*.disposal_cost' => 'nullable|numeric|min:0',
            'outputs.*.disposition' => 'nullable|string|in:INVENTORY,QC_HOLD,RECYCLE,WASTE_DISPOSAL',
            'outputs.*.scrap_reason_code' => 'nullable|string|max:80',
            'outputs.*.catch_weight_kg' => 'nullable|numeric|min:0',
        ]);

        try {
            $result = $mfg->createBatch($validated, auth()->user()?->name ?? $validated['produced_by']);
        } catch (\InvalidArgumentException|DomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        if (!empty($result['has_shortage'])) {
            return response()->json([
                'success' => false,
                'has_shortage' => true,
                'shortages' => $result['shortages'],
                'message' => 'Raw material shortage detected for ' . count($result['shortages']) . ' ingredient(s).',
            ], 422);
        }

        if (!empty($result['touched_item_ids'])) {
            $this->recalculateBomsForItemIds($result['touched_item_ids']);
        }

        $order = $result['order'];
        return response()->json([
            'success' => true,
            'message' => "Production batch {$order->production_number} saved ({$order->status}).",
            'data' => [
                'order' => $order,
            ],
        ]);
    }

    /**
     * API: Transition Work Order Lifecycle (START, COMPLETE, RELEASE_QC, REGRADE_OUTPUT, CANCEL)
     */
    public function apiTransitionProductionOrder(Request $request, int $id, ManufacturingService $mfg): JsonResponse
    {
        $validated = $request->validate([
            'action' => 'required|string|in:START,COMPLETE,RELEASE_QC,REGRADE_OUTPUT,CANCEL',
            'qc_hold_required' => 'nullable|boolean',
            'verified_by' => 'nullable|string|max:255',
            'quality_notes' => 'nullable|string|max:1000',
            'qc_metrics' => 'nullable|array',
            'source_output_id' => 'nullable|string|max:64',
            'regrade_quantity' => 'nullable|numeric|gt:0',
            'target_item_id' => 'nullable|integer|exists:item_master,id',
            'target_grade_label' => 'nullable|string|max:60',
            'target_unit_cost' => 'nullable|numeric|min:0',
        ]);

        try {
            $result = $mfg->transitionBatch($id, $validated, auth()->user()?->name ?? 'System QA');
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        if (!empty($result['touched_item_ids'])) {
            $this->recalculateBomsForItemIds($result['touched_item_ids']);
        }

        return response()->json([
            'success' => true,
            'message' => "Batch {$result['order']->production_number} updated ({$validated['action']}).",
            'data' => [
                'order' => $result['order'],
            ],
        ]);
    }

    /**
     * API: Bidirectional Lot Traceability Lookup
     */
    public function apiTraceProductionLot(Request $request, ManufacturingService $mfg): JsonResponse
    {
        $lot = (string) $request->query('lot', '');
        return response()->json([
            'success' => true,
            'data' => $mfg->traceLot($lot),
        ]);
    }

    /**
     * API: Cancel a Production Batch (supports atomic stock reversal via ManufacturingService)
     */
    public function apiCancelProductionOrder(Request $request, ManufacturingService $mfg): JsonResponse
    {
        $validated = $request->validate([
            'production_order_id' => 'required|exists:work_order_header,id',
            'reason' => 'nullable|string|max:255',
        ]);

        try {
            $res = $mfg->transitionBatch(
                (int) $validated['production_order_id'],
                ['action' => 'CANCEL'],
                auth()->user()?->name ?? 'Supervisor'
            );
            $order = $res['order'];
            if (!empty($validated['reason'])) {
                $order->quality_notes = ($order->quality_notes ? $order->quality_notes . ' | ' : '') . 'Cancelled: ' . $validated['reason'];
                $order->save();
            }
            if (!empty($res['touched_item_ids'])) {
                $this->recalculateBomsForItemIds($res['touched_item_ids']);
            }
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => "Production Order {$order->production_number} has been cancelled and stock reversed.",
            'data' => ['order' => $order],
        ]);
    }

    /**
     * Waste & Expiry Module - Records all defects, waste, spoilage and expiry tracking
     */
    public function wasteExpiry(Request $request): View
    {
        $wasteRecords = WasteRecord::with(['items', 'branch'])->orderByDesc('id')->get();
        $products = InventoryItem::where('is_active', true)->orderBy('name')->get();
        $categories = InventoryCategory::where('is_active', true)->orderBy('name')->get();
        $branches = Branch::where('is_active', true)->orderBy('name')->get();

        // Calculate KPI Statistics
        $totalWasteValue = WasteRecord::where('status', '!=', 'CANCELLED')->sum('total_cost');
        $totalWasteItemsCount = WasteRecordItem::whereHas('wasteRecord', function ($q) {
            $q->where('status', '!=', 'CANCELLED');
        })->sum('quantity');

        $expiredCount = WasteRecordItem::whereHas('wasteRecord', function ($q) {
            $q->where('status', '!=', 'CANCELLED');
        })->where(function ($q) {
            $q->where('reason_code', 'like', '%Expire%')
              ->orWhere('reason_code', 'like', '%Shelf%');
        })->sum('quantity');

        $defectDamageCount = WasteRecordItem::whereHas('wasteRecord', function ($q) {
            $q->where('status', '!=', 'CANCELLED');
        })->where(function ($q) {
            $q->where('reason_code', 'like', '%Damage%')
              ->orWhere('reason_code', 'like', '%Defect%')
              ->orWhere('reason_code', 'like', '%Spoil%');
        })->sum('quantity');

        // Track at-risk batches/lots from recent receipts, production orders and waste items
        $trackedLots = StockLedger::whereNotNull('expiry_date')
            ->select('sku', 'item_name', 'batch_lot_no', 'expiry_date', 'storage_location', 'unit_cost')
            ->selectRaw('MAX(after_quantity) as est_quantity')
            ->whereDate('expiry_date', '>=', now()->subDays(30))
            ->groupBy('sku', 'item_name', 'batch_lot_no', 'expiry_date', 'storage_location', 'unit_cost')
            ->orderBy('expiry_date')
            ->get();

        if ($trackedLots->isEmpty()) {
            $trackedLots = GoodsReceiptItem::whereNotNull('expiry_date')
                ->select('sku', 'item_name', 'lot_number as batch_lot_no', 'expiry_date')
                ->selectRaw('received_qty as est_quantity, unit_cost')
                ->orderBy('expiry_date')
                ->get();
        }

        // Attach days remaining and risk status to tracked lots
        $now = now()->startOfDay();
        $atRiskLots = $trackedLots->map(function ($lot) use ($now) {
            $exp = \Carbon\Carbon::parse($lot->expiry_date)->startOfDay();
            $daysDiff = $now->diffInDays($exp, false);
            $lot->days_remaining = (int) $daysDiff;
            if ($daysDiff < 0) {
                $lot->risk_status = 'EXPIRED';
                $lot->badge_class = 'hr-badge-red';
            } elseif ($daysDiff <= 3) {
                $lot->risk_status = 'CRITICAL';
                $lot->badge_class = 'hr-badge-amber';
            } elseif ($daysDiff <= 7) {
                $lot->risk_status = 'WARNING';
                $lot->badge_class = 'hr-badge-purple';
            } else {
                $lot->risk_status = 'HEALTHY';
                $lot->badge_class = 'hr-badge-green';
            }
            return $lot;
        });

        $initialReturns = Schema::hasTable('inventory_returns')
            ? InventoryReturn::with('lines')->orderByDesc('id')->limit(60)->get()
            : collect();
        $initialSerials = Schema::hasTable('inventory_serial_numbers')
            ? InventorySerialNumber::with('events')->orderByDesc('id')->limit(80)->get()
            : collect();
        $initialCustomers = Schema::hasTable('acct_customers')
            ? AcctCustomer::where('is_active', true)->orderBy('customer_name')->get(['customer_id', 'customer_code', 'customer_name'])
            : collect();
        $initialVendors = ProcurementVendor::where('is_active', true)->orderBy('legal_name')->get(['id', 'vendor_code', 'legal_name', 'trade_name']);

        return view('inventory.waste-expiry', [
            'wasteRecords' => $wasteRecords,
            'products' => $products,
            'categories' => $categories,
            'branches' => $branches,
            'atRiskLots' => $atRiskLots,
            'initialReturns' => $initialReturns,
            'initialSerials' => $initialSerials,
            'initialCustomers' => $initialCustomers,
            'initialVendors' => $initialVendors,
            'kpiStats' => [
                'totalWasteValue' => (float) $totalWasteValue,
                'totalWasteItemsCount' => (float) $totalWasteItemsCount,
                'expiredCount' => (float) $expiredCount,
                'defectDamageCount' => (float) $defectDamageCount,
            ],
        ]);
    }

    /**
     * API: Get Waste & Expiry Data Payload
     */
    public function apiGetWasteExpiryData(): JsonResponse
    {
        $wasteRecords = WasteRecord::with(['items', 'branch'])->orderByDesc('id')->get();
        $products = InventoryItem::where('is_active', true)->orderBy('name')->get();

        $totalWasteValue = WasteRecord::where('status', '!=', 'CANCELLED')->sum('total_cost');
        $totalWasteItemsCount = WasteRecordItem::whereHas('wasteRecord', function ($q) {
            $q->where('status', '!=', 'CANCELLED');
        })->sum('quantity');

        return response()->json([
            'success' => true,
            'data' => [
                'wasteRecords' => $wasteRecords,
                'products' => $products,
                'stats' => [
                    'totalWasteValue' => (float) $totalWasteValue,
                    'totalWasteItemsCount' => (float) $totalWasteItemsCount,
                ],
            ],
        ]);
    }

    /**
     * API: Create Waste / Defect / Spoilage Record
     * Transactional stock deduction, immutable StockLedger record
     */
    public function apiCreateWasteRecord(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'waste_type' => 'required|in:EXPIRED,SPOILAGE,DAMAGED,DEFECTIVE,PREP_FALLOUT,STORAGE_FAILURE,OTHER',
            'branch_id' => 'nullable|exists:hr_branches,id',
            'branch_name' => 'nullable|string|max:100',
            'storage_location' => 'nullable|string|max:100',
            'disposal_method' => 'required|string|max:100',
            'reported_by' => 'required|string|max:255',
            'approved_by' => 'nullable|string|max:255',
            'waste_date' => 'required|date',
            'notes' => 'nullable|string|max:1000',
            'force_override' => 'nullable|boolean',
            'items' => 'required|array|min:1',
            'items.*.inventory_item_id' => 'required|exists:item_master,id',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.reason_code' => 'required|string|max:100',
            'items.*.batch_lot_no' => 'nullable|string|max:100',
            'items.*.expiry_date' => 'nullable|date',
            'items.*.action_taken' => 'nullable|string|max:100',
            'items.*.notes' => 'nullable|string|max:500',
        ]);

        return DB::transaction(function () use ($validated, $request) {
            // Generate sequential waste number
            $yearMonth = now()->format('Ym');
            $latestWaste = WasteRecord::where('waste_number', 'like', "WST-{$yearMonth}-%")
                ->orderByDesc('id')
                ->first();

            $nextSequence = 1;
            if ($latestWaste) {
                $parts = explode('-', $latestWaste->waste_number);
                $nextSequence = intval(end($parts)) + 1;
            }
            $wasteNumber = sprintf("WST-%s-%04d", $yearMonth, $nextSequence);

            $branchCtx = app(CompanyBranchContext::class);
            $activeBranch = $branchCtx->getActiveBranch();
            $effectiveBranchId = $validated['branch_id'] ?? ($activeBranch ? (int) $activeBranch->branch_id : null);
            $effectiveCompanyId = $activeBranch?->company_id !== null ? (int) $activeBranch->company_id : null;
            $branchStockSvc = app(BranchStockService::class);

            $wasteRecord = WasteRecord::create([
                'waste_number' => $wasteNumber,
                'waste_type' => $validated['waste_type'],
                'branch_id' => $effectiveBranchId,
                'branch_name' => $validated['branch_name'] ?? ($activeBranch?->branch_name ?? 'Central Commissary'),
                'storage_location' => $validated['storage_location'] ?? 'Main Storage / Dry Warehouse',
                'total_cost' => 0.00,
                'total_items_count' => count($validated['items']),
                'disposal_method' => $validated['disposal_method'],
                'status' => 'APPROVED',
                'reported_by' => $validated['reported_by'],
                'approved_by' => $validated['approved_by'] ?? $validated['reported_by'],
                'waste_date' => $validated['waste_date'],
                'notes' => $validated['notes'] ?? null,
            ]);

            $totalCost = 0.00;

            foreach ($validated['items'] as $line) {
                $qty = (float) $line['quantity'];
                
                // Lock inventory item row
                $item = InventoryItem::where('id', $line['inventory_item_id'])->lockForUpdate()->firstOrFail();
                $beforeStock = (float) $item->current_stock;

                // Validate stock availability unless force_override is set
                if ($beforeStock < $qty && empty($request->input('force_override'))) {
                    return response()->json([
                        'success' => false,
                        'message' => "Insufficient physical stock for SKU {$item->sku} ({$item->name}). Available: {$beforeStock} {$item->uom}, requested write-off: {$qty} {$item->uom}.",
                    ], 422);
                }

                $afterStock = max(0, $beforeStock - $qty);
                $unitCost = (float) $item->cost_price;
                $lineTotalCost = $unitCost * $qty;
                $totalCost += $lineTotalCost;

                // Deduct stock from InventoryItem & Active Branch Balance
                $item->current_stock = $afterStock;
                $item->save();

                if ($effectiveBranchId !== null) {
                    $branchStockSvc->adjustBranchOnHand((int) $effectiveBranchId, (int) $item->id, -$qty, $unitCost, $effectiveCompanyId);
                }

                // Create WasteRecordItem line
                WasteRecordItem::create([
                    'waste_record_id' => $wasteRecord->id,
                    'inventory_item_id' => $item->id,
                    'sku' => $item->sku,
                    'item_name' => $item->name,
                    'category' => $item->category,
                    'uom' => $item->uom,
                    'quantity' => $qty,
                    'unit_cost' => $unitCost,
                    'total_cost' => $lineTotalCost,
                    'reason_code' => $line['reason_code'],
                    'batch_lot_no' => $line['batch_lot_no'] ?? null,
                    'expiry_date' => $line['expiry_date'] ?? null,
                    'action_taken' => $line['action_taken'] ?? $validated['disposal_method'],
                    'notes' => $line['notes'] ?? null,
                ]);

                // Append to immutable Stock Ledger (SUBTRACTION / WASTE)
                StockLedger::create([
                    'transaction_uuid' => (string) Str::uuid(),
                    'branch_id' => $effectiveBranchId,
                    'sku' => $item->sku,
                    'inventory_item_id' => $item->id,
                    'item_name' => $item->name,
                    'transaction_type' => 'WASTE',
                    'reference_type' => 'waste_records',
                    'reference_id' => $wasteRecord->id,
                    'reference_no' => $wasteNumber,
                    'before_quantity' => $beforeStock,
                    'quantity_change' => -$qty,
                    'after_quantity' => $afterStock,
                    'unit_cost' => $unitCost,
                    'total_value' => $lineTotalCost,
                    'batch_lot_no' => $line['batch_lot_no'] ?? null,
                    'expiry_date' => $line['expiry_date'] ?? null,
                    'storage_location' => $item->storage_location ?? $wasteRecord->storage_location,
                    'performed_by' => $validated['reported_by'],
                    'notes' => "Waste write-off [{$validated['waste_type']} - {$line['reason_code']}]: " . ($line['notes'] ?? 'Item disposed/damaged'),
                ]);
            }

            // Update total cost on header
            $wasteRecord->update([
                'total_cost' => $totalCost,
            ]);

            return response()->json([
                'success' => true,
                'message' => "Waste record {$wasteNumber} successfully logged. Stock decremented by write-off quantity.",
                'data' => [
                    'wasteRecord' => $wasteRecord->load('items'),
                ],
            ]);
        });
    }

    /**
     * API: Update Waste Status (e.g. Approve, Mark Disposed, or Cancel)
     */
    public function apiUpdateWasteStatus(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'waste_record_id' => 'required|exists:stock_waste_header,id',
            'status' => 'required|in:APPROVED,DISPOSED,CANCELLED',
            'notes' => 'nullable|string|max:255',
        ]);

        return DB::transaction(function () use ($validated) {
            $record = WasteRecord::with('items')->findOrFail($validated['waste_record_id']);
            $oldStatus = $record->status;
            $newStatus = $validated['status'];

            // If cancelling an approved record, reverse stock deduction
            if ($newStatus === 'CANCELLED' && $oldStatus !== 'CANCELLED') {
                foreach ($record->items as $lineItem) {
                    $item = InventoryItem::where('id', $lineItem->inventory_item_id)->lockForUpdate()->first();
                    if ($item) {
                        $beforeStock = (float) $item->current_stock;
                        $restoreQty = (float) $lineItem->quantity;
                        $afterStock = $beforeStock + $restoreQty;

                        $item->current_stock = $afterStock;
                        $item->save();

                        StockLedger::create([
                            'transaction_uuid' => (string) Str::uuid(),
                            'sku' => $item->sku,
                            'inventory_item_id' => $item->id,
                            'item_name' => $item->name,
                            'transaction_type' => 'WASTE_REVERSAL',
                            'reference_type' => 'waste_records',
                            'reference_id' => $record->id,
                            'reference_no' => $record->waste_number,
                            'before_quantity' => $beforeStock,
                            'quantity_change' => +$restoreQty,
                            'after_quantity' => $afterStock,
                            'unit_cost' => $lineItem->unit_cost,
                            'total_value' => $lineItem->total_cost,
                            'batch_lot_no' => $lineItem->batch_lot_no,
                            'expiry_date' => $lineItem->expiry_date,
                            'storage_location' => $item->storage_location ?? 'Main Storage',
                            'performed_by' => auth()->user()->full_name ?? 'System Admin',
                            'notes' => "Reversal of cancelled waste record {$record->waste_number}",
                        ]);
                    }
                }
            }

            $record->status = $newStatus;
            if (!empty($validated['notes'])) {
                $record->notes = ($record->notes ? $record->notes . ' | ' : '') . $validated['notes'];
            }
            $record->save();

            return response()->json([
                'success' => true,
                'message' => "Waste record {$record->waste_number} status updated to {$newStatus}.",
                'data' => ['wasteRecord' => $record],
            ]);
        });
    }

    /**
     * Configuration Module 1: Warehouse & Storage Area
     */
    public function warehouseStorageAreas(InventoryWarehouseService $whService): View
    {
        $branchCtx = app(CompanyBranchContext::class);
        $scopedBranchIds = $whService->resolveScopedBranchIds();
        $branches = CanonicalBranch::active()
            ->when(!empty($scopedBranchIds), fn ($q) => $q->whereIn('branch_id', $scopedBranchIds))
            ->orderBy('branch_name')
            ->get(['branch_id', 'branch_name', 'branch_code']);
        $activeBranch = $branchCtx->getActiveBranch();

        return view('inventory.warehouse-storage', [
            'initialWarehouses' => $whService->getScopedWarehousesPayload(),
            'initialStorageAreas' => $whService->getScopedStorageAreasPayload(),
            'initialBoundaryAreas' => $this->getDefaultBoundaryAreasPayload(),
            'branches' => $branches,
            'activeBranchId' => $activeBranch ? (int) $activeBranch->branch_id : ($branches->first()?->branch_id ?? null),
        ]);
    }

    /**
     * Configuration Module 2: Movement Type & Supply Flows
     */
    public function movementSupplyFlows(InventoryWarehouseService $whService): View
    {
        $branchCtx = app(CompanyBranchContext::class);
        $scopedBranchIds = $whService->resolveScopedBranchIds();
        $branches = CanonicalBranch::active()
            ->when(!empty($scopedBranchIds), fn ($q) => $q->whereIn('branch_id', $scopedBranchIds))
            ->orderBy('branch_name')
            ->get(['branch_id', 'branch_name', 'branch_code']);
        $activeBranch = $branchCtx->getActiveBranch();

        $categories = InventoryCategory::orderBy('name')->pluck('name')->values()->toArray();
        $products = InventoryItem::orderBy('name')
            ->limit(50)
            ->get(['sku', 'name', 'category'])
            ->toArray();

        $policySvc = app(InventoryPolicyService::class);
        $zplSvc = app(ZplLabelAndMobileWmsService::class);
        $companyId = $activeBranch?->company_id !== null ? (int) $activeBranch->company_id : null;

        $initialAclScopes = Schema::hasTable('inventory_user_access_scopes')
            ? InventoryUserAccessScope::with(['user:id,username,full_name,role', 'branch:branch_id,branch_code,branch_name'])->orderByDesc('id')->limit(100)->get()
            : collect();
        $initialUsers = User::orderBy('full_name')->get(['id', 'username', 'full_name', 'role']);
        $initialLabelTemplates = Schema::hasTable('inventory_label_templates')
            ? $zplSvc->ensureDefaultTemplates()
            : collect();

        return view('inventory.movement-supply-flows', [
            'initialWarehouses' => $whService->getScopedWarehousesPayload(),
            'initialStorageAreas' => $whService->getScopedStorageAreasPayload(),
            'initialBoundaryAreas' => $this->getDefaultBoundaryAreasPayload(),
            'initialMovementTypes' => $whService->getScopedMovementTypesPayload(),
            'initialSupplyFlows' => $whService->getScopedSupplyFlowsPayload(),
            'initialFlowRules' => $whService->getScopedFlowRulesPayload(),
            'initialCategories' => $categories,
            'initialProducts' => $products,
            'branches' => $branches,
            'activeBranchId' => $activeBranch ? (int) $activeBranch->branch_id : ($branches->first()?->branch_id ?? null),
            'initialPolicies' => $policySvc->listPolicies($companyId),
            'initialEffectivePolicy' => $policySvc->resolvePolicy($companyId),
            'initialFiscalPeriods' => $policySvc->listFiscalPeriods($companyId),
            'initialReversals' => InventoryDocumentReversal::orderByDesc('id')->limit(30)->get(),
            'initialAclScopes' => $initialAclScopes,
            'initialUsers' => $initialUsers,
            'initialLabelTemplates' => $initialLabelTemplates,
            'initialCostLayerSummary' => [
                'open_layers' => StockCostLayer::where('is_closed', false)->where('is_negative_deficit', false)->count(),
                'open_deficits' => StockCostLayer::where('is_closed', false)->where('is_negative_deficit', true)->count(),
                'total_layer_value' => round((float) StockCostLayer::where('is_closed', false)->where('is_negative_deficit', false)->get()->sum(fn ($l) => (float) $l->remaining_qty * (float) $l->unit_cost), 2),
            ],
        ]);
    }

    /**
     * JSON API: Get Inventory Engine Policies, Fiscal Periods & Reversals
     */
    public function apiGetInventoryPolicies(InventoryPolicyService $policySvc): JsonResponse
    {
        $branch = app(CompanyBranchContext::class)->getActiveBranch();
        $companyId = $branch?->company_id !== null ? (int) $branch->company_id : null;

        return response()->json([
            'success' => true,
            'policies' => $policySvc->listPolicies($companyId),
            'effective' => $policySvc->resolvePolicy($companyId),
            'fiscal_periods' => $policySvc->listFiscalPeriods($companyId),
            'reversals' => InventoryDocumentReversal::orderByDesc('id')->limit(30)->get(),
            'cost_layer_summary' => [
                'open_layers' => StockCostLayer::where('is_closed', false)->where('is_negative_deficit', false)->count(),
                'open_deficits' => StockCostLayer::where('is_closed', false)->where('is_negative_deficit', true)->count(),
                'total_layer_value' => round((float) StockCostLayer::where('is_closed', false)->where('is_negative_deficit', false)->get()->sum(fn ($l) => (float) $l->remaining_qty * (float) $l->unit_cost), 2),
            ],
        ]);
    }

    /**
     * JSON API: Save Global or Scoped Inventory Policy
     */
    public function apiSaveInventoryPolicy(Request $request, InventoryPolicyService $policySvc): JsonResponse
    {
        $validated = $request->validate([
            'scope_type' => 'required|string|in:GLOBAL,WAREHOUSE,BIN,CATEGORY',
            'scope_id' => 'nullable|string|max:100',
            'scope_label' => 'nullable|string|max:160',
            'allow_negative_stock' => 'required|boolean',
            'block_lot_serial_negative' => 'required|boolean',
            'negative_fallback_cost_mode' => 'required|string|in:WEIGHTED_AVG,LAST_PURCHASE',
            'default_valuation_method' => 'required|string|in:FIFO,WEIGHTED_AVERAGE,STANDARD_COST',
            'gl_posting_mode' => 'required|string|in:AUTO_POST,DRAFT,DISABLED',
            'enforce_period_lock' => 'required|boolean',
            'enforce_segregation_of_duties' => 'nullable|boolean',
            'enforce_branch_warehouse_acl' => 'nullable|boolean',
            'adjustment_approval_threshold' => 'required|numeric|min:0',
        ]);

        $branch = app(CompanyBranchContext::class)->getActiveBranch();
        $validated['company_id'] = $branch?->company_id !== null ? (int) $branch->company_id : null;

        try {
            $policy = $policySvc->savePolicy($validated, auth()->user()?->name ?? 'System Admin');
        } catch (\InvalidArgumentException|DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => "Inventory policy saved for {$policy->scope_label}.",
            'policy' => $policy,
            'policies' => $policySvc->listPolicies($validated['company_id']),
            'effective' => $policySvc->resolvePolicy($validated['company_id']),
        ]);
    }

    /**
     * JSON API: Delete a Scoped Inventory Policy Override
     */
    public function apiDeleteInventoryPolicy(int $id, InventoryPolicyService $policySvc): JsonResponse
    {
        try {
            $policySvc->deleteOverride($id);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        $branch = app(CompanyBranchContext::class)->getActiveBranch();
        $companyId = $branch?->company_id !== null ? (int) $branch->company_id : null;

        return response()->json([
            'success' => true,
            'message' => 'Policy override deleted.',
            'policies' => $policySvc->listPolicies($companyId),
            'effective' => $policySvc->resolvePolicy($companyId),
        ]);
    }

    /**
     * JSON API: Reverse a Posted Inventory Document (REV-*)
     */
    public function apiReverseInventoryDocument(Request $request, InventoryDocumentEngine $docEngine): JsonResponse
    {
        $validated = $request->validate([
            'original_doc_type' => 'required|string|max:60',
            'original_doc_id' => 'required|string|max:64',
            'original_doc_no' => 'required|string|max:80',
            'reversal_reason' => 'required|string|max:500',
            'reversal_date' => 'nullable|date',
            'journal_id' => 'nullable|string|max:64',
        ]);

        $branch = app(CompanyBranchContext::class)->getActiveBranch();
        $validated['company_id'] = $branch?->company_id !== null ? (int) $branch->company_id : null;
        $validated['branch_id'] = $branch ? (int) $branch->branch_id : null;
        $validated['performed_by'] = auth()->user()?->name ?? 'System Admin';

        try {
            $res = $docEngine->reversePostedDocument($validated);
        } catch (DomainException|\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => "Document {$validated['original_doc_no']} reversed as {$res['reversal']->reversal_doc_no}.",
            'data' => $res,
        ]);
    }

    /**
     * JSON API: Get Warehouses, Physical Storage Areas & Boundary Areas
     */
    public function apiGetWarehousesAndAreas(InventoryWarehouseService $whService): JsonResponse
    {
        return response()->json([
            'success' => true,
            'warehouses' => $whService->getScopedWarehousesPayload(),
            'storageAreas' => $whService->getScopedStorageAreasPayload(),
            'boundaryAreas' => $this->getDefaultBoundaryAreasPayload(),
        ]);
    }

    /**
     * JSON API: Create or Update Warehouse (Auto-provisions Physical Stock, Virtual Stock & Default Movement Routes)
     */
    public function apiSaveWarehouse(Request $request, InventoryWarehouseService $whService): JsonResponse
    {
        $validated = $request->validate([
            'id' => 'nullable|string|max:64',
            'code' => 'required|string|max:50',
            'name' => 'required|string|max:180',
            'branch_id' => 'nullable|integer|exists:branches,branch_id',
            'address' => 'nullable|string|max:255',
            'manager' => 'nullable|string|max:120',
            'phone' => 'nullable|string|max:60',
            'notes' => 'nullable|string|max:1000',
            'is_active' => 'nullable|boolean',
        ]);

        $code = strtoupper(trim($validated['code']));
        $branchCtx = app(CompanyBranchContext::class);
        $branchId = $validated['branch_id'] ?? $branchCtx->getActiveBranch()?->branch_id;
        $branch = $branchId ? CanonicalBranch::find($branchId) : null;
        $isActive = $request->has('is_active') ? $request->boolean('is_active') : true;

        $existing = !empty($validated['id']) ? Warehouse::find($validated['id']) : null;

        if ($existing) {
            $duplicateCode = Warehouse::where('warehouse_code', $code)
                ->where('warehouse_id', '!=', $existing->warehouse_id)
                ->exists();
            if ($duplicateCode) {
                return response()->json(['success' => false, 'message' => "Warehouse code \"{$code}\" already exists."], 422);
            }

            $existing->update([
                'warehouse_code' => $code,
                'warehouse_name' => trim($validated['name']),
                'branch_id' => $branch ? (string) $branch->branch_id : $existing->branch_id,
                'company_id' => $branch && $branch->company_id ? (string) $branch->company_id : $existing->company_id,
                'warehouse_address_line_1' => $validated['address'] ?? null,
                'warehouse_contact_person' => $validated['manager'] ?? null,
                'warehouse_phone_number' => $validated['phone'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'warehouse_is_active' => $isActive,
                'warehouse_updated_by' => auth()->id() ? (string) auth()->id() : null,
            ]);
            $warehouse = $existing->fresh();
        } else {
            if (Warehouse::where('warehouse_id', $code)->orWhere('warehouse_code', $code)->exists()) {
                return response()->json(['success' => false, 'message' => "Warehouse code \"{$code}\" already exists."], 422);
            }

            $warehouse = Warehouse::create([
                'warehouse_id' => $code,
                'warehouse_code' => $code,
                'warehouse_name' => trim($validated['name']),
                'warehouse_type' => 'MAIN',
                'branch_id' => $branch ? (string) $branch->branch_id : null,
                'company_id' => $branch && $branch->company_id ? (string) $branch->company_id : null,
                'warehouse_address_line_1' => $validated['address'] ?? null,
                'warehouse_contact_person' => $validated['manager'] ?? null,
                'warehouse_phone_number' => $validated['phone'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'is_default' => false,
                'warehouse_is_active' => $isActive,
                'warehouse_created_by' => auth()->id() ? (string) auth()->id() : null,
            ]);

            $whService->ensureDefaultLocationsForWarehouse($warehouse);
            $whService->ensureDefaultMovementRoutesForWarehouse($warehouse);
        }

        return response()->json([
            'success' => true,
            'warehouse_id' => $warehouse->warehouse_id,
            'warehouses' => $whService->getScopedWarehousesPayload(),
            'storageAreas' => $whService->getScopedStorageAreasPayload(),
            'movementTypes' => $whService->getScopedMovementTypesPayload(),
        ]);
    }

    /**
     * JSON API: Delete a non-default Warehouse and its empty locations/routes
     */
    public function apiDeleteWarehouse(string $id, InventoryWarehouseService $whService): JsonResponse
    {
        $warehouse = Warehouse::findOrFail($id);

        if ($warehouse->is_default) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot delete a branch default warehouse.',
            ], 422);
        }

        DB::transaction(function () use ($warehouse) {
            WarehouseMovementRoute::where('warehouse_id', $warehouse->warehouse_id)->delete();
            WarehouseLocation::where('warehouse_id', $warehouse->warehouse_id)->delete();
            $warehouse->delete();
        });

        return response()->json([
            'success' => true,
            'warehouses' => $whService->getScopedWarehousesPayload(),
            'storageAreas' => $whService->getScopedStorageAreasPayload(),
            'movementTypes' => $whService->getScopedMovementTypesPayload(),
        ]);
    }

    /**
     * JSON API: Create or Update a Warehouse Storage Location (Physical or Virtual)
     */
    public function apiSaveStorageArea(Request $request, InventoryWarehouseService $whService): JsonResponse
    {
        $validated = $request->validate([
            'id' => 'nullable|string|max:80',
            'warehouse_id' => 'required|string|exists:warehouses,warehouse_id',
            'parent_id' => 'nullable|string|max:80',
            'location_kind' => 'required|string|in:Physical,Virtual',
            'name' => 'required|string|max:160',
            'code' => 'required|string|max:60',
            'area_type' => 'nullable|string|max:80',
            'behavior' => 'nullable|string|max:60',
            'barcode' => 'nullable|string|max:100',
            'is_active' => 'nullable|boolean',
        ]);

        $code = strtoupper(trim($validated['code']));
        $kind = $validated['location_kind'];
        $behavior = $validated['behavior'] ?? ($kind === 'Virtual' ? 'Virtual' : 'Storage');
        $isActive = $request->has('is_active') ? $request->boolean('is_active') : true;

        $existing = !empty($validated['id']) ? WarehouseLocation::find($validated['id']) : null;

        if ($existing) {
            $existing->update([
                'parent_id' => $validated['parent_id'] ?: null,
                'location_code' => $code,
                'location_name' => trim($validated['name']),
                'zone' => trim($validated['name']),
                'location_kind' => $kind,
                'area_type' => $validated['area_type'] ?? ($kind === 'Virtual' ? 'Virtual Location' : 'Zone'),
                'behavior' => $behavior,
                'location_type' => strtoupper($behavior),
                'barcode' => $validated['barcode'] ?: ($validated['warehouse_id'] . '-' . $code),
                'is_pickable' => $behavior === 'Storage',
                'location_is_active' => $isActive,
                'location_updated_by' => auth()->id() ? (string) auth()->id() : null,
            ]);
        } else {
            $locId = 'AREA-' . preg_replace('/[^A-Z0-9-]/', '', $validated['warehouse_id']) . '-' . strtoupper(Str::random(6));
            WarehouseLocation::create([
                'location_id' => $locId,
                'warehouse_id' => $validated['warehouse_id'],
                'parent_id' => $validated['parent_id'] ?: null,
                'location_code' => $code,
                'location_name' => trim($validated['name']),
                'zone' => trim($validated['name']),
                'location_kind' => $kind,
                'area_type' => $validated['area_type'] ?? ($kind === 'Virtual' ? 'Virtual Location' : 'Zone'),
                'behavior' => $behavior,
                'location_type' => strtoupper($behavior),
                'barcode' => $validated['barcode'] ?: ($validated['warehouse_id'] . '-' . $code),
                'is_pickable' => $behavior === 'Storage',
                'is_receipt_allowed' => true,
                'is_quarantine' => false,
                'is_default' => false,
                'location_is_active' => $isActive,
                'location_created_by' => auth()->id() ? (string) auth()->id() : null,
            ]);
        }

        return response()->json([
            'success' => true,
            'storageAreas' => $whService->getScopedStorageAreasPayload(),
        ]);
    }

    /**
     * JSON API: Delete a non-default Warehouse Storage Location and its children
     */
    public function apiDeleteStorageArea(string $id, InventoryWarehouseService $whService): JsonResponse
    {
        $area = WarehouseLocation::findOrFail($id);
        if ($area->is_default) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot delete default Stock or Virtual Stock location.',
            ], 422);
        }

        $all = WarehouseLocation::where('warehouse_id', $area->warehouse_id)->get(['location_id', 'parent_id', 'is_default']);
        $toDelete = [$area->location_id];
        $queue = [$area->location_id];

        while (!empty($queue)) {
            $curr = array_shift($queue);
            foreach ($all as $node) {
                if ($node->parent_id === $curr && !in_array($node->location_id, $toDelete, true)) {
                    if ($node->is_default) {
                        return response()->json([
                            'success' => false,
                            'message' => 'Cannot delete a parent containing a default location.',
                        ], 422);
                    }
                    $toDelete[] = $node->location_id;
                    $queue[] = $node->location_id;
                }
            }
        }

        WarehouseLocation::whereIn('location_id', $toDelete)->delete();

        return response()->json([
            'success' => true,
            'storageAreas' => $whService->getScopedStorageAreasPayload(),
        ]);
    }

    /**
     * JSON API: Get Movement Types, Supply Flows & Flow Rules
     */
    public function apiGetMovementSupplyFlows(InventoryWarehouseService $whService): JsonResponse
    {
        return response()->json([
            'success' => true,
            'movementTypes' => $whService->getScopedMovementTypesPayload(),
            'supplyFlows' => $whService->getScopedSupplyFlowsPayload(),
            'flowRules' => $whService->getScopedFlowRulesPayload(),
        ]);
    }

    /**
     * JSON API: Create or Update a Warehouse Stock Movement Route
     */
    public function apiSaveMovementRoute(Request $request, InventoryWarehouseService $whService): JsonResponse
    {
        $validated = $request->validate([
            'id' => 'nullable|string|max:80',
            'code' => 'required|string|max:60',
            'name' => 'required|string|max:180',
            'warehouse_id' => 'required|string|exists:warehouses,warehouse_id',
            'operation_kind' => 'required|string|max:80',
            'stock_effect' => 'required|string|max:60',
            'route_preset' => 'nullable|string|max:80',
            'steps' => 'required|array|min:1',
            'categories' => 'nullable|array',
            'is_active' => 'nullable|boolean',
        ]);

        $warehouse = Warehouse::findOrFail($validated['warehouse_id']);
        $isActive = $request->has('is_active') ? $request->boolean('is_active') : true;

        $existing = !empty($validated['id']) ? WarehouseMovementRoute::find($validated['id']) : null;

        if ($existing) {
            $existing->update([
                'code' => strtoupper(trim($validated['code'])),
                'name' => trim($validated['name']),
                'warehouse_id' => $warehouse->warehouse_id,
                'branch_id' => $warehouse->branch_id !== null ? (int) $warehouse->branch_id : null,
                'company_id' => $warehouse->company_id !== null ? (int) $warehouse->company_id : null,
                'operation_kind' => $validated['operation_kind'],
                'stock_effect' => $validated['stock_effect'],
                'route_preset' => $validated['route_preset'] ?? 'Custom Route',
                'steps' => $validated['steps'],
                'categories' => $validated['categories'] ?? [],
                'is_active' => $isActive,
            ]);
            $route = $existing->fresh();
        } else {
            $routeId = 'MT-' . preg_replace('/[^A-Z0-9-]/', '', $warehouse->warehouse_id) . '-' . strtoupper(Str::random(6));
            $route = WarehouseMovementRoute::create([
                'id' => $routeId,
                'code' => strtoupper(trim($validated['code'])),
                'name' => trim($validated['name']),
                'warehouse_id' => $warehouse->warehouse_id,
                'branch_id' => $warehouse->branch_id !== null ? (int) $warehouse->branch_id : null,
                'company_id' => $warehouse->company_id !== null ? (int) $warehouse->company_id : null,
                'operation_kind' => $validated['operation_kind'],
                'stock_effect' => $validated['stock_effect'],
                'route_preset' => $validated['route_preset'] ?? 'Custom Route',
                'steps' => $validated['steps'],
                'categories' => $validated['categories'] ?? [],
                'is_default' => false,
                'is_active' => $isActive,
            ]);
        }

        return response()->json([
            'success' => true,
            'route_id' => $route->id,
            'movementTypes' => $whService->getScopedMovementTypesPayload(),
        ]);
    }

    /**
     * JSON API: Delete a Stock Movement Route
     */
    public function apiDeleteMovementRoute(string $id, InventoryWarehouseService $whService): JsonResponse
    {
        $route = WarehouseMovementRoute::findOrFail($id);
        $route->delete();

        return response()->json([
            'success' => true,
            'movementTypes' => $whService->getScopedMovementTypesPayload(),
        ]);
    }

    public static function getDefaultBoundaryAreasPayload(): array
    {
        return [
            [
                'id' => 'BND-SUPPLIER',
                'name' => 'Supplier / Vendor Origin',
                'code' => 'PARTNER-SUPPLIER',
                'barcode' => 'BND-SUPPLIER-00',
                'kind' => 'Boundary',
                'behavior' => 'Boundary',
                'description' => 'Virtual origin for vendor purchase receipts. Ledger-tracked only; holds no physical balance.',
            ],
            [
                'id' => 'BND-CUSTOMER',
                'name' => 'Customer / Branch Destination',
                'code' => 'PARTNER-CUSTOMER',
                'barcode' => 'BND-CUSTOMER-00',
                'kind' => 'Boundary',
                'behavior' => 'Boundary',
                'description' => 'Virtual destination for outbound dispatches & kitchen requisitions. Ledger-tracked only.',
            ],
            [
                'id' => 'BND-SCRAP',
                'name' => 'Scrap / Spoilage & Write-Off',
                'code' => 'VIRTUAL-SCRAP',
                'barcode' => 'BND-SCRAP-00',
                'kind' => 'Boundary',
                'behavior' => 'Boundary',
                'description' => 'Virtual sink for damaged, expired, or failed-QC inventory write-offs.',
            ],
            [
                'id' => 'BND-ADJUSTMENT',
                'name' => 'Inventory Cycle Adjustment',
                'code' => 'VIRTUAL-ADJUST',
                'barcode' => 'BND-ADJUST-00',
                'kind' => 'Boundary',
                'behavior' => 'Boundary',
                'description' => 'Virtual counterpart for physical count variances and opening balances.',
            ],
        ];
    }

    public static function getDefaultWarehousesPayload(): array
    {
        return app(InventoryWarehouseService::class)->getScopedWarehousesPayload();
    }

    public static function getDefaultStorageAreasPayload(): array
    {
        return app(InventoryWarehouseService::class)->getScopedStorageAreasPayload();
    }

    public static function getDefaultMovementTypesPayload(): array
    {
        return app(InventoryWarehouseService::class)->getScopedMovementTypesPayload();
    }

    private function getDefaultSupplyFlowsPayload(): array
    {
        return app(InventoryWarehouseService::class)->getScopedSupplyFlowsPayload();
    }

    private function getDefaultFlowRulesPayload(): array
    {
        return app(InventoryWarehouseService::class)->getScopedFlowRulesPayload();
    }

    /**
     * =========================================================================
     * REORDERING RULES & REPLENISHMENT CONTROL TOWER
     * =========================================================================
     */

    /**
     * View: Reordering Rules Dashboard & Control Tower
     */
    public function reorderingRules(InventoryWarehouseService $whService): View
    {
        $engine = new ReplenishmentEngine();
        $simulation = $engine->simulateRules();

        $branches = CanonicalBranch::active()
            ->orderBy('branch_name')
            ->get(['branch_id', 'branch_name', 'branch_code']);

        $items = DB::table('item_master')
            ->select('id', 'sku', 'name', 'category', 'uom', 'cost_price', 'current_stock')
            ->where('is_active', 1)
            ->orderBy('name')
            ->get();

        $vendors = DB::table('vendor_master')
            ->select('id', 'vendor_code', 'legal_name')
            ->where('is_active', 1)
            ->orderBy('legal_name')
            ->get();

        $warehouses = collect($whService->getScopedWarehousesPayload())->map(fn ($wh) => (object) [
            'warehouse_id' => $wh['id'],
            'warehouse_code' => $wh['code'],
            'warehouse_name' => $wh['name'],
        ]);

        $initialPriceLists = Schema::hasTable('vendor_price_lists')
            ? VendorPriceList::orderBy('sku')->orderBy('rank_priority')->limit(120)->get()
            : collect();
        $initialForecastRuns = Schema::hasTable('demand_forecast_runs')
            ? DemandForecastRun::orderByDesc('id')->limit(20)->get()
            : collect();

        return view('inventory.reorder-rules', [
            'initialRules' => ReorderingRule::orderBy('branch_name')->orderBy('product_name')->get(),
            'initialSimulation' => $simulation,
            'initialPriceLists' => $initialPriceLists,
            'initialForecastRuns' => $initialForecastRuns,
            'branches' => $branches,
            'items' => $items,
            'vendors' => $vendors,
            'warehouses' => $warehouses,
        ]);
    }

    /**
     * API: Get Reordering Rules Data & Simulator State
     */
    public function apiGetReorderRulesData(Request $request): JsonResponse
    {
        $branchId = $request->query('branch_id') ? (int) $request->query('branch_id') : null;
        $strategy = $request->query('strategy');

        $query = ReorderingRule::query();

        if ($branchId) {
            $query->where('branch_id', $branchId);
        }

        if ($strategy) {
            $query->where('strategy', $strategy);
        }

        $rules = $query->orderBy('branch_name')->orderBy('product_name')->get();

        $engine = new ReplenishmentEngine();
        $simulation = $engine->simulateRules([], $branchId);

        return response()->json([
            'success' => true,
            'rules' => $rules,
            'simulation' => $simulation,
        ]);
    }

    /**
     * API: Save or Update Reordering Rule (Supports Single Rule OR Multi-SKU / Category Batch)
     */
    public function apiSaveReorderRule(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id' => 'nullable|integer',
            'rule_code' => 'nullable|string|max:50',
            'branch_id' => 'required|integer',
            'branch_name' => 'required|string|max:150',
            'product_id' => 'required_without:items_batch|nullable|integer',
            'product_sku' => 'required_without:items_batch|nullable|string|max:100',
            'product_name' => 'required_without:items_batch|nullable|string|max:255',
            'category' => 'nullable|string|max:100',
            'uom' => 'required_without:items_batch|nullable|string|max:50',
            'items_batch' => 'nullable|array|min:1',
            'items_batch.*.product_id' => 'required_with:items_batch|integer',
            'items_batch.*.product_sku' => 'required_with:items_batch|string|max:100',
            'items_batch.*.product_name' => 'required_with:items_batch|string|max:255',
            'items_batch.*.category' => 'nullable|string|max:100',
            'items_batch.*.uom' => 'required_with:items_batch|string|max:50',
            'strategy' => 'required|string|in:min_max,commissary_push,jit_back_to_back',
            'min_stock' => 'required|numeric|min:0',
            'max_stock' => 'required|numeric|gt:min_stock',
            'reorder_point' => 'nullable|numeric|min:0',
            'moq' => 'required|numeric|min:1',
            'safety_buffer' => 'nullable|numeric|min:0',
            'lead_time_days' => 'required|integer|min:0',
            'action_route' => 'required|string|in:purchase_order,internal_transfer',
            'preferred_vendor_id' => 'nullable|integer',
            'preferred_vendor_name' => 'nullable|string|max:255',
            'source_warehouse_id' => 'nullable|string|max:100',
            'source_warehouse_name' => 'nullable|string|max:255',
            'target_warehouse_id' => 'nullable|string|max:100',
            'is_active' => 'nullable|boolean',
            'auto_generate_draft' => 'nullable|boolean',
            'notes' => 'nullable|string',
        ]);

        $id = $validated['id'] ?? null;
        $batchItems = $validated['items_batch'] ?? null;

        $prefix = match ((int) $validated['branch_id']) {
            1 => 'MAK',
            2 => 'BGC',
            default => 'QC',
        };

        $generateUniqueRuleCode = function () use ($prefix): string {
            $seq = ReorderingRule::count() + 1;
            do {
                $candidate = 'RUL-' . $prefix . '-' . str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
                $exists = ReorderingRule::where('rule_code', $candidate)->exists();
                $seq++;
            } while ($exists);
            return $candidate;
        };

        $sharedAttrs = [
            'branch_id' => (int) $validated['branch_id'],
            'branch_name' => $validated['branch_name'],
            'strategy' => $validated['strategy'],
            'min_stock' => $validated['min_stock'],
            'max_stock' => $validated['max_stock'],
            'reorder_point' => $validated['reorder_point'] ?? $validated['min_stock'],
            'moq' => $validated['moq'],
            'safety_buffer' => $validated['safety_buffer'] ?? 0,
            'lead_time_days' => $validated['lead_time_days'],
            'action_route' => $validated['action_route'],
            'preferred_vendor_id' => $validated['preferred_vendor_id'] ?? null,
            'preferred_vendor_name' => $validated['preferred_vendor_name'] ?? null,
            'source_warehouse_id' => $validated['source_warehouse_id'] ?? null,
            'source_warehouse_name' => $validated['source_warehouse_name'] ?? null,
            'target_warehouse_id' => $validated['target_warehouse_id'] ?? null,
            'is_active' => $request->boolean('is_active', true),
            'auto_generate_draft' => $request->boolean('auto_generate_draft', false),
            'notes' => $validated['notes'] ?? null,
            'last_evaluated_at' => now(),
        ];

        $savedRules = DB::transaction(function () use ($id, $batchItems, $validated, $sharedAttrs, $generateUniqueRuleCode) {
            if (!empty($batchItems) && !$id) {
                $results = [];
                foreach ($batchItems as $item) {
                    $existing = ReorderingRule::where('branch_id', $sharedAttrs['branch_id'])
                        ->where('product_id', $item['product_id'])
                        ->first();

                    $attrs = array_merge($sharedAttrs, [
                        'product_id' => (int) $item['product_id'],
                        'product_sku' => $item['product_sku'],
                        'product_name' => $item['product_name'],
                        'category' => $item['category'] ?? 'General',
                        'uom' => $item['uom'],
                    ]);

                    if (!$existing) {
                        $attrs['rule_code'] = $generateUniqueRuleCode();
                    }

                    $results[] = ReorderingRule::updateOrCreate(
                        ['branch_id' => $sharedAttrs['branch_id'], 'product_id' => (int) $item['product_id']],
                        $attrs
                    );
                }
                return $results;
            }

            $attrs = array_merge($sharedAttrs, [
                'product_id' => (int) $validated['product_id'],
                'product_sku' => $validated['product_sku'],
                'product_name' => $validated['product_name'],
                'category' => $validated['category'] ?? 'General',
                'uom' => $validated['uom'],
            ]);

            if ($id) {
                $existingSingle = ReorderingRule::find($id);
            } else {
                $existingSingle = ReorderingRule::where('branch_id', $sharedAttrs['branch_id'])
                    ->where('product_id', (int) $validated['product_id'])
                    ->orderByDesc('id')
                    ->first();
            }

            if (!$existingSingle && empty($validated['rule_code'])) {
                $attrs['rule_code'] = $generateUniqueRuleCode();
            } elseif (!empty($validated['rule_code'])) {
                $attrs['rule_code'] = $validated['rule_code'];
            }

            if ($existingSingle) {
                $existingSingle->update($attrs);
                return [$existingSingle->fresh()];
            }

            return [ReorderingRule::create($attrs)];
        });

        foreach ($savedRules as $savedRule) {
            if ($savedRule instanceof ReorderingRule) {
                $this->syncItemMasterFromReorderRule($savedRule);
            }
        }

        $count = count($savedRules);
        $message = $count > 1
            ? "{$count} reordering rules applied across selected SKUs!"
            : ($id ? 'Reordering rule successfully updated!' : 'Reordering rule successfully created!');

        return response()->json([
            'success' => true,
            'message' => $message,
            'rule' => $savedRules[0] ?? null,
            'rules' => $savedRules,
        ]);
    }

    /**
     * API: Toggle Rule Active State
     */
    public function apiToggleReorderRule(Request $request, $id): JsonResponse
    {
        $rule = ReorderingRule::findOrFail($id);
        $rule->is_active = !$rule->is_active;
        $rule->save();
        $this->syncItemMasterFromReorderRule($rule);

        return response()->json([
            'success' => true,
            'message' => "Rule {$rule->rule_code} " . ($rule->is_active ? 'activated' : 'deactivated') . '.',
            'is_active' => $rule->is_active,
        ]);
    }

    /**
     * API: Delete Reordering Rule
     */
    public function apiDeleteReorderRule(Request $request, $id): JsonResponse
    {
        $rule = ReorderingRule::findOrFail($id);
        $code = $rule->rule_code;
        $rule->delete();

        return response()->json([
            'success' => true,
            'message' => "Reordering rule {$code} successfully deleted.",
        ]);
    }

    /**
     * API: Run Live Replenishment Simulation Check
     */
    public function apiRunReplenishmentSimulation(Request $request): JsonResponse
    {
        $branchId = $request->query('branch_id') ? (int) $request->query('branch_id') : null;
        $ruleIds = $request->input('rule_ids', []);

        $engine = new ReplenishmentEngine();
        $simulation = $engine->simulateRules((array) $ruleIds, $branchId);

        return response()->json([
            'success' => true,
            'simulation' => $simulation,
        ]);
    }

    /**
     * API: Batch Generate Draft Purchase Orders & Transfers
     */
    public function apiBatchGenerateDrafts(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'rule_ids' => 'required|array|min:1',
            'rule_ids.*' => 'integer',
            'combine_into_single_po' => 'nullable|boolean',
            'target_vendor_id' => 'nullable|integer',
            'custom_quantities' => 'nullable|array',
            'custom_uoms' => 'nullable|array',
        ]);

        $ruleIds = array_map('intval', $validated['rule_ids']);
        $performedBy = auth()->check() ? auth()->user()->name : 'Automated Replenishment Engine';
        $options = [
            'combine_into_single_po' => (bool) ($validated['combine_into_single_po'] ?? false),
            'target_vendor_id' => $validated['target_vendor_id'] ?? null,
            'custom_quantities' => $validated['custom_quantities'] ?? [],
            'custom_uoms' => $validated['custom_uoms'] ?? [],
        ];

        $engine = new ReplenishmentEngine();
        $result = $engine->batchGenerateDrafts($ruleIds, $performedBy, $options);

        return response()->json($result);
    }

    // =========================================================================
    // PHASE 3: OPENING STOCK CUTOVER & MULTI-ENTITY CSV IMPORT CENTER
    // =========================================================================

    private function formatOpeningStockBatch(OpeningStockBatch $b): array
    {
        return [
            'id' => $b->id,
            'batch_uuid' => $b->batch_uuid,
            'batch_number' => $b->batch_number,
            'company_id' => $b->company_id,
            'branch_id' => $b->branch_id,
            'warehouse_id' => $b->warehouse_id,
            'warehouse_name' => $b->warehouse_name,
            'cutover_date' => $b->cutover_date ? $b->cutover_date->toDateString() : null,
            'status' => $b->status,
            'offset_gl_account_id' => $b->offset_gl_account_id,
            'offset_gl_account_code' => $b->offset_gl_account_code,
            'offset_gl_account_name' => $b->offset_gl_account_name,
            'gl_journal_id' => $b->gl_journal_id,
            'gl_journal_number' => $b->gl_journal_number,
            'reversal_doc_no' => $b->reversal_doc_no,
            'total_lines' => (int) $b->total_lines,
            'total_quantity' => (float) $b->total_quantity,
            'total_value' => (float) $b->total_value,
            'notes' => $b->notes,
            'created_by' => $b->created_by,
            'posted_by' => $b->posted_by,
            'posted_at' => $b->posted_at ? $b->posted_at->toDateTimeString() : null,
            'reversed_by' => $b->reversed_by,
            'reversed_at' => $b->reversed_at ? $b->reversed_at->toDateTimeString() : null,
            'lines' => $b->relationLoaded('lines')
                ? $b->lines->map(fn ($l) => [
                    'id' => $l->id,
                    'inventory_item_id' => $l->inventory_item_id,
                    'sku' => $l->sku,
                    'item_name' => $l->item_name,
                    'warehouse_id' => $l->warehouse_id,
                    'location_id' => $l->location_id,
                    'location_code' => $l->location_code,
                    'batch_lot_no' => $l->batch_lot_no,
                    'serial_no' => $l->serial_no,
                    'expiry_date' => $l->expiry_date ? $l->expiry_date->toDateString() : null,
                    'uom' => $l->uom,
                    'quantity' => (float) $l->quantity,
                    'unit_cost' => (float) $l->unit_cost,
                    'total_value' => (float) $l->total_value,
                    'notes' => $l->notes,
                ])->values()->all()
                : [],
        ];
    }

    public function apiGetOpeningStockBatches(): JsonResponse
    {
        $batches = OpeningStockBatch::with('lines')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (OpeningStockBatch $b) => $this->formatOpeningStockBatch($b))
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'batches' => $batches,
        ]);
    }

    public function apiSaveOpeningStockDraft(
        Request $request,
        OpeningStockService $openingSvc,
        CompanyBranchContext $branchCtx
    ): JsonResponse {
        $validated = $request->validate([
            'id' => 'nullable|integer',
            'warehouse_id' => 'nullable|string|max:64',
            'cutover_date' => 'required|date',
            'offset_gl_account_id' => 'nullable|string|max:64',
            'notes' => 'nullable|string|max:2000',
            'lines' => 'required|array|min:1',
            'lines.*.inventory_item_id' => 'nullable|integer',
            'lines.*.sku' => 'nullable|string|max:100',
            'lines.*.location_id' => 'nullable|string|max:64',
            'lines.*.location_code' => 'nullable|string|max:120',
            'lines.*.batch_lot_no' => 'nullable|string|max:120',
            'lines.*.serial_no' => 'nullable|string|max:120',
            'lines.*.expiry_date' => 'nullable|date',
            'lines.*.uom' => 'nullable|string|max:50',
            'lines.*.quantity' => 'required|numeric|gt:0',
            'lines.*.unit_cost' => 'required|numeric|min:0',
            'lines.*.notes' => 'nullable|string|max:500',
        ]);

        $activeBranch = $branchCtx->getActiveBranch();
        $activeCompany = $branchCtx->getActiveCompany();
        $companyId = $activeCompany?->company_id ?? ($activeBranch?->company_id !== null ? (int) $activeBranch->company_id : null);
        $branchId = $activeBranch?->branch_id !== null ? (int) $activeBranch->branch_id : null;
        $actor = auth()->check() ? (string) auth()->user()->name : 'Inventory Migration Manager';

        try {
            $batch = $openingSvc->saveDraftBatch($validated, $companyId, $branchId, $actor);
            return response()->json([
                'success' => true,
                'message' => "Draft batch {$batch->batch_number} saved.",
                'batch' => $this->formatOpeningStockBatch($batch),
            ]);
        } catch (DomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function apiPostOpeningStockBatch(int $id, OpeningStockService $openingSvc): JsonResponse
    {
        $actor = auth()->check() ? (string) auth()->user()->name : 'Inventory Migration Manager';

        try {
            $res = $openingSvc->postBatch($id, $actor);
            /** @var OpeningStockBatch $batch */
            $batch = $res['batch'];

            return response()->json([
                'success' => true,
                'message' => "Opening Stock {$batch->batch_number} posted cleanly."
                    . ($batch->gl_journal_number ? " GL Journal {$batch->gl_journal_number} generated." : ''),
                'batch' => $this->formatOpeningStockBatch($batch),
                'gl_journal_number' => $batch->gl_journal_number,
            ]);
        } catch (DomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function apiCancelOpeningStockDraft(int $id, OpeningStockService $openingSvc): JsonResponse
    {
        $actor = auth()->check() ? (string) auth()->user()->name : 'Inventory Migration Manager';

        try {
            $batch = $openingSvc->cancelDraftBatch($id, $actor);
            return response()->json([
                'success' => true,
                'message' => "Draft batch {$batch->batch_number} cancelled.",
                'batch' => $this->formatOpeningStockBatch($batch),
            ]);
        } catch (DomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function apiReverseOpeningStockBatch(int $id, Request $request, OpeningStockService $openingSvc): JsonResponse
    {
        $validated = $request->validate([
            'reason' => 'required|string|max:500',
            'reversal_date' => 'nullable|date',
        ]);
        $actor = auth()->check() ? (string) auth()->user()->name : 'Inventory Migration Manager';

        try {
            $res = $openingSvc->reversePostedBatch(
                $id,
                (string) $validated['reason'],
                $validated['reversal_date'] ?? null,
                $actor
            );
            /** @var OpeningStockBatch $batch */
            $batch = $res['batch'];

            return response()->json([
                'success' => true,
                'message' => "Reversed under {$batch->reversal_doc_no}.",
                'batch' => $this->formatOpeningStockBatch($batch),
                'reversal_doc_no' => $batch->reversal_doc_no,
            ]);
        } catch (DomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function apiDownloadMigrationTemplate(string $entity, MasterDataImportService $importSvc)
    {
        try {
            $csv = $importSvc->buildTemplateCsv($entity);
        } catch (\InvalidArgumentException $e) {
            abort(404, $e->getMessage());
        }

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $entity . '_template.csv"',
        ]);
    }

    public function apiPreviewMasterDataImport(
        Request $request,
        MasterDataImportService $importSvc,
        CompanyBranchContext $branchCtx
    ): JsonResponse {
        return $this->handleMasterDataImport($request, $importSvc, $branchCtx, false);
    }

    public function apiCommitMasterDataImport(
        Request $request,
        MasterDataImportService $importSvc,
        CompanyBranchContext $branchCtx
    ): JsonResponse {
        return $this->handleMasterDataImport($request, $importSvc, $branchCtx, true);
    }

    private function handleMasterDataImport(
        Request $request,
        MasterDataImportService $importSvc,
        CompanyBranchContext $branchCtx,
        bool $commit
    ): JsonResponse {
        $validated = $request->validate([
            'entity' => 'required|string|max:50',
            'csv_text' => 'nullable|string',
            'file' => 'nullable|file|max:10240',
            'skip_errors' => 'nullable|boolean',
            'cutover_date' => 'nullable|date',
            'warehouse_id' => 'nullable|string|max:64',
            'offset_gl_account_id' => 'nullable|string|max:64',
            'notes' => 'nullable|string|max:1000',
        ]);

        $fileName = null;
        $csvText = (string) ($validated['csv_text'] ?? '');
        if ($request->hasFile('file') && $request->file('file')->isValid()) {
            $uploaded = $request->file('file');
            $fileName = $uploaded->getClientOriginalName();
            $csvText = (string) file_get_contents($uploaded->getRealPath());
        }

        if (trim($csvText) === '') {
            return response()->json([
                'success' => false,
                'message' => 'Provide a CSV file or paste CSV data before validating.',
            ], 422);
        }

        $activeBranch = $branchCtx->getActiveBranch();
        $activeCompany = $branchCtx->getActiveCompany();
        $companyId = $activeCompany?->company_id ?? ($activeBranch?->company_id !== null ? (int) $activeBranch->company_id : null);
        $branchId = $activeBranch?->branch_id !== null ? (int) $activeBranch->branch_id : null;
        $actor = auth()->check() ? (string) auth()->user()->name : 'Inventory Migration Manager';

        try {
            $rows = $importSvc->parseCsvText($csvText);
            $result = $importSvc->validateAndImport(
                entity: (string) $validated['entity'],
                rows: $rows,
                commit: $commit,
                companyId: $companyId,
                branchId: $branchId,
                actor: $actor,
                fileName: $fileName,
                skipErrors: (bool) ($validated['skip_errors'] ?? false),
                options: [
                    'cutover_date' => $validated['cutover_date'] ?? null,
                    'warehouse_id' => $validated['warehouse_id'] ?? null,
                    'offset_gl_account_id' => $validated['offset_gl_account_id'] ?? null,
                    'notes' => $validated['notes'] ?? null,
                ]
            );

            if (!empty($result['staged_batch']) && $result['staged_batch'] instanceof OpeningStockBatch) {
                $result['staged_batch'] = $this->formatOpeningStockBatch($result['staged_batch']);
            }

            return response()->json([
                'success' => true,
                'result' => $result,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function apiGetMigrationLogs(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'logs' => InventoryImportLog::orderByDesc('id')->limit(30)->get(),
        ]);
    }

    // =========================================================================
    // PHASE 4: STOCK ADJUSTMENTS, GL REASON CODES & BLIND CYCLE COUNTING
    // =========================================================================

    public function apiGetStockAdjustments(StockAdjustmentService $adjSvc): JsonResponse
    {
        $adjustments = StockAdjustment::with('lines')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (StockAdjustment $a) => $adjSvc->formatAdjustment($a))
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'adjustments' => $adjustments,
        ]);
    }

    public function apiSaveStockAdjustmentDraft(
        Request $request,
        StockAdjustmentService $adjSvc,
        CompanyBranchContext $branchCtx
    ): JsonResponse {
        $validated = $request->validate([
            'id' => 'nullable|integer',
            'warehouse_id' => 'nullable|string|max:64',
            'adjustment_date' => 'required|date',
            'reason_id' => 'nullable|integer',
            'reason_code' => 'nullable|string|max:40',
            'offset_gl_account_id' => 'nullable|string|max:64',
            'notes' => 'nullable|string|max:2000',
            'lines' => 'required|array|min:1',
            'lines.*.inventory_item_id' => 'nullable|integer',
            'lines.*.sku' => 'nullable|string|max:100',
            'lines.*.location_id' => 'nullable|string|max:64',
            'lines.*.location_code' => 'nullable|string|max:120',
            'lines.*.batch_lot_no' => 'nullable|string|max:120',
            'lines.*.uom' => 'nullable|string|max:50',
            'lines.*.qty_delta' => 'required|numeric|not_in:0',
            'lines.*.unit_cost' => 'nullable|numeric|min:0',
            'lines.*.line_reason_note' => 'nullable|string|max:500',
        ]);

        $activeBranch = $branchCtx->getActiveBranch();
        $activeCompany = $branchCtx->getActiveCompany();
        $companyId = $activeCompany?->company_id ?? ($activeBranch?->company_id !== null ? (int) $activeBranch->company_id : null);
        $branchId = $activeBranch?->branch_id !== null ? (int) $activeBranch->branch_id : null;
        $actor = auth()->check() ? (string) auth()->user()->name : 'Inventory Controller';

        try {
            $adj = $adjSvc->saveDraft($validated, $companyId, $branchId, $actor);
            return response()->json([
                'success' => true,
                'message' => "Draft adjustment {$adj->adjustment_number} saved.",
                'adjustment' => $adjSvc->formatAdjustment($adj),
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiSubmitStockAdjustment(int $id, StockAdjustmentService $adjSvc): JsonResponse
    {
        $actor = auth()->check() ? (string) auth()->user()->name : 'Inventory Controller';
        try {
            $adj = $adjSvc->submitForApproval($id, $actor);
            return response()->json([
                'success' => true,
                'message' => "Adjustment {$adj->adjustment_number} submitted for Manager/Finance Approval.",
                'adjustment' => $adjSvc->formatAdjustment($adj),
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiApproveStockAdjustment(int $id, StockAdjustmentService $adjSvc): JsonResponse
    {
        $actor = auth()->check() ? (string) auth()->user()->name : 'Finance Approver';
        try {
            $adj = $adjSvc->approve($id, $actor);
            return response()->json([
                'success' => true,
                'message' => "Adjustment {$adj->adjustment_number} approved and ready to post.",
                'adjustment' => $adjSvc->formatAdjustment($adj),
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiRejectStockAdjustment(int $id, Request $request, StockAdjustmentService $adjSvc): JsonResponse
    {
        $validated = $request->validate(['reason' => 'required|string|max:500']);
        $actor = auth()->check() ? (string) auth()->user()->name : 'Finance Approver';
        try {
            $adj = $adjSvc->reject($id, (string) $validated['reason'], $actor);
            return response()->json([
                'success' => true,
                'message' => "Adjustment {$adj->adjustment_number} rejected back to draft.",
                'adjustment' => $adjSvc->formatAdjustment($adj),
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiPostStockAdjustment(int $id, StockAdjustmentService $adjSvc): JsonResponse
    {
        $actor = auth()->check() ? (string) auth()->user()->name : 'Inventory Controller';
        try {
            $res = $adjSvc->postAdjustment($id, $actor);
            /** @var StockAdjustment $adj */
            $adj = $res['adjustment'];
            return response()->json([
                'success' => true,
                'message' => "Adjustment {$adj->adjustment_number} posted cleanly."
                    . ($adj->gl_journal_number ? " GL Journal {$adj->gl_journal_number} generated." : ''),
                'adjustment' => $adjSvc->formatAdjustment($adj),
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiReverseStockAdjustment(int $id, Request $request, StockAdjustmentService $adjSvc): JsonResponse
    {
        $validated = $request->validate([
            'reason' => 'required|string|max:500',
            'reversal_date' => 'nullable|date',
        ]);
        $actor = auth()->check() ? (string) auth()->user()->name : 'Inventory Controller';
        try {
            $res = $adjSvc->reversePostedAdjustment($id, (string) $validated['reason'], $validated['reversal_date'] ?? null, $actor);
            /** @var StockAdjustment $adj */
            $adj = $res['adjustment'];
            return response()->json([
                'success' => true,
                'message' => "Adjustment reversed under {$adj->reversal_doc_no}.",
                'adjustment' => $adjSvc->formatAdjustment($adj),
                'reversal_doc_no' => $adj->reversal_doc_no,
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiSaveAdjustmentReason(
        Request $request,
        StockAdjustmentService $adjSvc,
        CompanyBranchContext $branchCtx
    ): JsonResponse {
        $validated = $request->validate([
            'id' => 'nullable|integer',
            'reason_code' => 'required|string|max:40',
            'reason_name' => 'required|string|max:120',
            'direction_mode' => 'required|string|in:INCREASE,DECREASE,BOTH',
            'gl_account_id' => 'nullable|string|max:64',
            'requires_notes' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
        ]);

        $activeBranch = $branchCtx->getActiveBranch();
        $activeCompany = $branchCtx->getActiveCompany();
        $companyId = $activeCompany?->company_id ?? ($activeBranch?->company_id !== null ? (int) $activeBranch->company_id : null);

        try {
            $reason = $adjSvc->saveReasonCode($validated, $companyId);
            return response()->json([
                'success' => true,
                'message' => "Reason code {$reason->reason_code} saved.",
                'reason' => $reason,
                'reasons' => $adjSvc->ensureDefaultReasonCodes($companyId)->values()->all(),
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiGetCycleCounts(CycleCountService $ccSvc): JsonResponse
    {
        $sessions = CycleCountSession::with('lines')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (CycleCountSession $s) => $ccSvc->formatSession($s))
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'sessions' => $sessions,
            'abc_summary' => $ccSvc->getAbcSummary(),
        ]);
    }

    public function apiRecomputeAbcClassification(CycleCountService $ccSvc): JsonResponse
    {
        $counts = $ccSvc->recomputeAbcClassification();
        return response()->json([
            'success' => true,
            'message' => "ABC classification refreshed (A: {$counts['A']}, B: {$counts['B']}, C: {$counts['C']}).",
            'counts' => $counts,
            'abc_summary' => $ccSvc->getAbcSummary(),
        ]);
    }

    public function apiCreateCycleCount(
        Request $request,
        CycleCountService $ccSvc,
        CompanyBranchContext $branchCtx
    ): JsonResponse {
        $validated = $request->validate([
            'warehouse_id' => 'nullable|string|max:64',
            'location_id' => 'nullable|string|max:64',
            'count_date' => 'required|date',
            'count_type' => 'nullable|string|in:CYCLE_ABC,FULL_PHYSICAL,SPOT_CHECK',
            'abc_filter' => 'nullable|string|in:A,B,C,ALL',
            'item_ids' => 'nullable|array',
            'item_ids.*' => 'integer',
            'is_blind_count' => 'nullable|boolean',
            'freeze_inventory' => 'nullable|boolean',
            'notes' => 'nullable|string|max:2000',
        ]);

        $activeBranch = $branchCtx->getActiveBranch();
        $activeCompany = $branchCtx->getActiveCompany();
        $companyId = $activeCompany?->company_id ?? ($activeBranch?->company_id !== null ? (int) $activeBranch->company_id : null);
        $branchId = $activeBranch?->branch_id !== null ? (int) $activeBranch->branch_id : null;
        $actor = auth()->check() ? (string) auth()->user()->name : 'Audit Coordinator';

        try {
            $session = $ccSvc->createSession($validated, $companyId, $branchId, $actor);
            return response()->json([
                'success' => true,
                'message' => "Cycle Count {$session->count_number} scheduled.",
                'session' => $ccSvc->formatSession($session),
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiStartCycleCount(int $id, CycleCountService $ccSvc): JsonResponse
    {
        $actor = auth()->check() ? (string) auth()->user()->name : 'Audit Counter';
        try {
            $session = $ccSvc->startAndFreezeSession($id, $actor);
            return response()->json([
                'success' => true,
                'message' => "Cycle Count {$session->count_number} started" . ($session->freeze_inventory ? ' and target bins frozen.' : '.'),
                'session' => $ccSvc->formatSession($session),
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiRecordCycleCountLines(int $id, Request $request, CycleCountService $ccSvc): JsonResponse
    {
        $validated = $request->validate([
            'counts' => 'required|array|min:1',
            'counts.*.line_id' => 'required|integer',
            'counts.*.counted_qty' => 'nullable|numeric|min:0',
            'counts.*.notes' => 'nullable|string|max:500',
        ]);
        $actor = auth()->check() ? (string) auth()->user()->name : 'Audit Counter';

        try {
            $session = $ccSvc->recordBlindCounts($id, $validated['counts'], $actor);
            return response()->json([
                'success' => true,
                'message' => "Saved physical counts on {$session->count_number}.",
                'session' => $ccSvc->formatSession($session),
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiSubmitCycleCount(int $id, CycleCountService $ccSvc): JsonResponse
    {
        $actor = auth()->check() ? (string) auth()->user()->name : 'Audit Counter';
        try {
            $session = $ccSvc->submitSession($id, $actor);
            return response()->json([
                'success' => true,
                'message' => "Cycle Count {$session->count_number} submitted; variances revealed for supervisor review.",
                'session' => $ccSvc->formatSession($session),
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiApprovePostCycleCount(int $id, CycleCountService $ccSvc): JsonResponse
    {
        $actor = auth()->check() ? (string) auth()->user()->name : 'Inventory Supervisor';
        try {
            $res = $ccSvc->approveAndAutoPostVariance($id, $actor);
            $adjNo = $res['session']['generated_adjustment_no'] ?? null;
            return response()->json([
                'success' => true,
                'message' => "Cycle Count {$res['session']['count_number']} approved and bins unfrozen."
                    . ($adjNo ? " Auto-posted variance adjustment {$adjNo}." : ' Zero variances detected.'),
                'session' => $res['session'],
                'adjustment' => $res['adjustment'],
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiCancelCycleCount(int $id, CycleCountService $ccSvc): JsonResponse
    {
        $actor = auth()->check() ? (string) auth()->user()->name : 'Audit Coordinator';
        try {
            $session = $ccSvc->cancelSession($id, $actor);
            return response()->json([
                'success' => true,
                'message' => "Cycle Count {$session->count_number} cancelled and bins unfrozen.",
                'session' => $ccSvc->formatSession($session),
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    // =========================================================================
    // PHASE 5: GRN HARDENING, 3-WAY MATCH, PUTAWAY RULES & LANDED COST
    // =========================================================================

    public function apiSaveGrnDraft(
        Request $request,
        GrnHardeningService $grnSvc,
        CompanyBranchContext $branchCtx
    ): JsonResponse {
        $validated = $request->validate([
            'id' => 'nullable|integer',
            'purchase_order_id' => 'nullable|integer',
            'po_number' => 'nullable|string|max:100',
            'warehouse_id' => 'nullable|string|max:64',
            'vendor_id' => 'nullable|string|max:100',
            'vendor_name' => 'nullable|string|max:255',
            'delivery_slip_no' => 'nullable|string|max:100',
            'carrier_name' => 'nullable|string|max:100',
            'received_at' => 'nullable|date',
            'notes' => 'nullable|string|max:2000',
            'lines' => 'required|array|min:1',
            'lines.*.inventory_item_id' => 'nullable|integer',
            'lines.*.sku' => 'nullable|string|max:100',
            'lines.*.purchase_order_item_id' => 'nullable|integer',
            'lines.*.accepted_qty' => 'nullable|numeric|min:0',
            'lines.*.received_qty' => 'nullable|numeric|min:0',
            'lines.*.rejected_qty' => 'nullable|numeric|min:0',
            'lines.*.unit_cost' => 'nullable|numeric|min:0',
            'lines.*.uom' => 'nullable|string|max:50',
            'lines.*.uom_multiplier' => 'nullable|numeric|gt:0',
            'lines.*.lot_number' => 'nullable|string|max:120',
            'lines.*.expiry_date' => 'nullable|date',
            'lines.*.weight_kg' => 'nullable|numeric|min:0',
            'lines.*.volume_cbm' => 'nullable|numeric|min:0',
        ]);

        $activeBranch = $branchCtx->getActiveBranch();
        $activeCompany = $branchCtx->getActiveCompany();
        $companyId = $activeCompany?->company_id ?? ($activeBranch?->company_id !== null ? (int) $activeBranch->company_id : null);
        $branchId = $activeBranch?->branch_id !== null ? (int) $activeBranch->branch_id : null;
        $actor = auth()->check() ? (string) auth()->user()->name : 'Warehouse Receiver';

        try {
            $grn = $grnSvc->saveDraftGrn($validated, $companyId, $branchId, $actor);
            return response()->json([
                'success' => true,
                'message' => "Draft GRN {$grn->grn_number} saved.",
                'receipt' => $grn,
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiPostGrnDraft(int $id, GrnHardeningService $grnSvc): JsonResponse
    {
        $actor = auth()->check() ? (string) auth()->user()->name : 'Warehouse Receiver';
        try {
            $res = $grnSvc->postDraftGrn($id, $actor);
            /** @var GoodsReceipt $grn */
            $grn = $res['receipt'];
            return response()->json([
                'success' => true,
                'message' => "GRN {$grn->grn_number} posted cleanly."
                    . ($grn->gl_journal_number ? " GL Journal {$grn->gl_journal_number} generated." : ''),
                'receipt' => $grn,
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiCancelGrnDraft(int $id, GrnHardeningService $grnSvc): JsonResponse
    {
        $actor = auth()->check() ? (string) auth()->user()->name : 'Warehouse Receiver';
        try {
            $grn = $grnSvc->cancelDraftGrn($id, $actor);
            return response()->json([
                'success' => true,
                'message' => "Draft GRN {$grn->grn_number} cancelled.",
                'receipt' => $grn,
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiReversePostedGrn(int $id, Request $request, GrnHardeningService $grnSvc): JsonResponse
    {
        $validated = $request->validate([
            'reason' => 'required|string|max:500',
            'reversal_date' => 'nullable|date',
        ]);
        $actor = auth()->check() ? (string) auth()->user()->name : 'Warehouse Supervisor';

        try {
            $res = $grnSvc->reversePostedGrn($id, (string) $validated['reason'], $validated['reversal_date'] ?? null, $actor);
            /** @var GoodsReceipt $grn */
            $grn = $res['receipt'];
            return response()->json([
                'success' => true,
                'message' => "GRN reversed under {$grn->reversal_doc_no}.",
                'receipt' => $grn,
                'reversal_doc_no' => $grn->reversal_doc_no,
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiGetThreeWayMatchBoard(ThreeWayMatchService $matchSvc): JsonResponse
    {
        return response()->json([
            'success' => true,
            'board' => $matchSvc->getMatchBoard(),
        ]);
    }

    public function apiEvaluateGrnThreeWayMatch(int $id, Request $request, ThreeWayMatchService $matchSvc): JsonResponse
    {
        $invoiceLines = $request->has('invoice_lines') && is_array($request->input('invoice_lines'))
            ? $request->input('invoice_lines')
            : null;

        try {
            $report = $matchSvc->evaluateGrnMatch($id, $invoiceLines);
            return response()->json([
                'success' => true,
                'match' => $report,
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiGetLandedCostVouchers(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'vouchers' => LandedCostVoucher::with('allocations')->orderByDesc('id')->limit(60)->get(),
        ]);
    }

    public function apiAllocateLandedCost(
        Request $request,
        LandedCostService $lcSvc,
        CompanyBranchContext $branchCtx
    ): JsonResponse {
        $validated = $request->validate([
            'goods_receipt_id' => 'required|integer|exists:stock_in_header,id',
            'allocation_date' => 'required|date',
            'allocation_method' => 'required|string|in:BY_VALUE,BY_QUANTITY,BY_WEIGHT,BY_VOLUME,EQUAL',
            'vendor_bill_ref' => 'nullable|string|max:120',
            'freight_cost' => 'nullable|numeric|min:0',
            'customs_cost' => 'nullable|numeric|min:0',
            'insurance_cost' => 'nullable|numeric|min:0',
            'handling_cost' => 'nullable|numeric|min:0',
            'other_cost' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:2000',
        ]);

        $activeBranch = $branchCtx->getActiveBranch();
        $activeCompany = $branchCtx->getActiveCompany();
        $companyId = $activeCompany?->company_id ?? ($activeBranch?->company_id !== null ? (int) $activeBranch->company_id : null);
        $branchId = $activeBranch?->branch_id !== null ? (int) $activeBranch->branch_id : null;
        $actor = auth()->check() ? (string) auth()->user()->name : 'Cost Accountant';

        try {
            $res = $lcSvc->allocatePostReceipt($validated, $companyId, $branchId, $actor);
            /** @var LandedCostVoucher $voucher */
            $voucher = $res['voucher'];
            return response()->json([
                'success' => true,
                'message' => "Landed Cost {$voucher->voucher_number} allocated across {$voucher->allocations->count()} GRN line(s).",
                'voucher' => $voucher,
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiReverseLandedCostVoucher(int $id, Request $request, LandedCostService $lcSvc): JsonResponse
    {
        $validated = $request->validate([
            'reason' => 'required|string|max:500',
            'reversal_date' => 'nullable|date',
        ]);
        $actor = auth()->check() ? (string) auth()->user()->name : 'Cost Accountant';

        try {
            $res = $lcSvc->reverseVoucher($id, (string) $validated['reason'], $validated['reversal_date'] ?? null, $actor);
            return response()->json([
                'success' => true,
                'message' => "Landed Cost reversed under {$res['reversal_doc_no']}.",
                'voucher' => $res['voucher'],
                'reversal_doc_no' => $res['reversal_doc_no'],
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiGetPutawayRules(PutawayRuleService $putawaySvc, CompanyBranchContext $branchCtx): JsonResponse
    {
        $companyId = $branchCtx->getActiveCompany()?->company_id;
        return response()->json([
            'success' => true,
            'rules' => $putawaySvc->listRules($companyId)->values()->all(),
        ]);
    }

    public function apiSavePutawayRule(
        Request $request,
        PutawayRuleService $putawaySvc,
        CompanyBranchContext $branchCtx
    ): JsonResponse {
        $validated = $request->validate([
            'id' => 'nullable|integer',
            'warehouse_id' => 'nullable|string|max:64',
            'rule_name' => 'required|string|max:140',
            'priority' => 'nullable|integer|min:1|max:9999',
            'match_category' => 'nullable|string|max:150',
            'match_inventory_class' => 'nullable|string|max:40',
            'match_item_id' => 'nullable|integer',
            'requires_cold_chain' => 'nullable|boolean',
            'hazard_class' => 'nullable|string|max:40',
            'target_location_id' => 'required|string|max:64',
            'is_active' => 'nullable|boolean',
            'notes' => 'nullable|string|max:500',
        ]);

        $companyId = $branchCtx->getActiveCompany()?->company_id;
        try {
            $rule = $putawaySvc->saveRule($validated, $companyId);
            return response()->json([
                'success' => true,
                'message' => "Putaway rule '{$rule->rule_name}' saved.",
                'rule' => $rule,
                'rules' => $putawaySvc->listRules($companyId)->values()->all(),
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiDeletePutawayRule(int $id, PutawayRuleService $putawaySvc, CompanyBranchContext $branchCtx): JsonResponse
    {
        $putawaySvc->deleteRule($id);
        $companyId = $branchCtx->getActiveCompany()?->company_id;
        return response()->json([
            'success' => true,
            'message' => 'Putaway rule deleted.',
            'rules' => $putawaySvc->listRules($companyId)->values()->all(),
        ]);
    }

    public function apiSuggestPutawayBin(Request $request, PutawayRuleService $putawaySvc, CompanyBranchContext $branchCtx): JsonResponse
    {
        $item = InventoryItem::findOrFail((int) $request->query('item_id'));
        $suggestion = $putawaySvc->resolvePutawayLocation(
            $item,
            $request->query('warehouse_id') ? (string) $request->query('warehouse_id') : null,
            $request->query('weight_kg') ? (float) $request->query('weight_kg') : null,
            $request->query('volume_cbm') ? (float) $request->query('volume_cbm') : null,
            $branchCtx->getActiveCompany()?->company_id
        );

        return response()->json([
            'success' => true,
            'suggestion' => $suggestion,
        ]);
    }

    // =========================================================================
    // PHASE 6: OUTBOUND WAVES, RESERVATIONS, KIT EXPLOSION & STR DEFICIT PO
    // =========================================================================

    public function apiGetOutboundWaves(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'waves' => OutboundPickWave::with(['waveOrders', 'tasks'])->orderByDesc('id')->limit(60)->get(),
        ]);
    }

    public function apiCreateOutboundWave(
        Request $request,
        OutboundWaveService $waveSvc,
        CompanyBranchContext $branchCtx
    ): JsonResponse {
        $validated = $request->validate([
            'wave_name' => 'nullable|string|max:160',
            'pick_strategy' => 'nullable|string|in:ZONE_BIN,FIFO_LOT,SINGLE_BATCH',
            'assigned_picker' => 'nullable|string|max:120',
            'warehouse_id' => 'nullable|string|max:64',
            'notes' => 'nullable|string|max:2000',
            'stock_out_order_ids' => 'required|array|min:1',
            'stock_out_order_ids.*' => 'integer',
        ]);

        $activeBranch = $branchCtx->getActiveBranch();
        $activeCompany = $branchCtx->getActiveCompany();
        $companyId = $activeCompany?->company_id ?? ($activeBranch?->company_id !== null ? (int) $activeBranch->company_id : null);
        $branchId = $activeBranch?->branch_id !== null ? (int) $activeBranch->branch_id : null;
        $actor = auth()->check() ? (string) auth()->user()->name : 'Wave Planner';

        try {
            $wave = $waveSvc->createWave($validated, $companyId, $branchId, $actor);
            return response()->json([
                'success' => true,
                'message' => "Pick Wave {$wave->wave_number} created ({$wave->total_orders} orders, {$wave->total_lines} consolidated bin picks).",
                'wave' => $wave,
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiReleaseOutboundWave(int $id, Request $request, OutboundWaveService $waveSvc): JsonResponse
    {
        $reserveHard = $request->has('reserve_hard') ? (bool) $request->boolean('reserve_hard') : true;
        $actor = auth()->check() ? (string) auth()->user()->name : 'Wave Planner';

        try {
            $wave = $waveSvc->releaseWave($id, $reserveHard, $actor);
            return response()->json([
                'success' => true,
                'message' => "Wave {$wave->wave_number} released to floor pickers.",
                'wave' => $wave,
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiConfirmWavePicks(int $id, Request $request, OutboundWaveService $waveSvc): JsonResponse
    {
        $validated = $request->validate([
            'picks' => 'required|array|min:1',
            'picks.*.task_id' => 'required|integer',
            'picks.*.picked_qty' => 'required|numeric|min:0',
        ]);
        $actor = auth()->check() ? (string) auth()->user()->name : 'Floor Picker';

        try {
            $wave = $waveSvc->confirmWaveTaskPicks($id, $validated['picks'], $actor);
            return response()->json([
                'success' => true,
                'message' => "Wave {$wave->wave_number} picks confirmed ({$wave->status}).",
                'wave' => $wave,
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiCancelOutboundWave(int $id, OutboundWaveService $waveSvc): JsonResponse
    {
        $actor = auth()->check() ? (string) auth()->user()->name : 'Wave Planner';
        try {
            $wave = $waveSvc->cancelWave($id, $actor);
            return response()->json([
                'success' => true,
                'message' => "Wave {$wave->wave_number} cancelled.",
                'wave' => $wave,
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiGetStockReservations(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'reservations' => StockReservation::orderByDesc('id')->limit(100)->get(),
        ]);
    }

    public function apiCreateStockReservation(
        Request $request,
        StockReservationService $resSvc,
        CompanyBranchContext $branchCtx
    ): JsonResponse {
        $validated = $request->validate([
            'inventory_item_id' => 'nullable|integer',
            'sku' => 'nullable|string|max:100',
            'reservation_type' => 'required|string|in:HARD,SOFT',
            'priority' => 'nullable|integer|min:1|max:99',
            'reference_type' => 'nullable|string|max:40',
            'reference_id' => 'nullable|string|max:64',
            'reference_no' => 'nullable|string|max:80',
            'reserved_qty' => 'required|numeric|gt:0',
            'branch_id' => 'nullable|integer',
            'expires_at' => 'nullable|date',
            'notes' => 'nullable|string|max:500',
        ]);

        $activeBranch = $branchCtx->getActiveBranch();
        $activeCompany = $branchCtx->getActiveCompany();
        $companyId = $activeCompany?->company_id ?? ($activeBranch?->company_id !== null ? (int) $activeBranch->company_id : null);
        $branchId = $activeBranch?->branch_id !== null ? (int) $activeBranch->branch_id : null;
        $actor = auth()->check() ? (string) auth()->user()->name : 'Allocation Controller';

        try {
            $res = $resSvc->createReservation($validated, $companyId, $branchId, $actor);
            return response()->json([
                'success' => true,
                'message' => "{$res->reservation_type} reservation {$res->reservation_number} created.",
                'reservation' => $res,
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiPromoteStockReservation(int $id, StockReservationService $resSvc): JsonResponse
    {
        $actor = auth()->check() ? (string) auth()->user()->name : 'Allocation Controller';
        try {
            $res = $resSvc->promoteSoftToHard($id, $actor);
            return response()->json([
                'success' => true,
                'message' => "Reservation {$res->reservation_number} promoted to HARD.",
                'reservation' => $res,
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiReleaseStockReservation(int $id, Request $request, StockReservationService $resSvc): JsonResponse
    {
        $actor = auth()->check() ? (string) auth()->user()->name : 'Allocation Controller';
        try {
            $res = $resSvc->releaseReservation($id, $actor, $request->input('reason'));
            return response()->json([
                'success' => true,
                'message' => "Reservation {$res->reservation_number} released.",
                'reservation' => $res,
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiPreviewKitExplosion(Request $request, KitExplosionService $kitSvc): JsonResponse
    {
        $validated = $request->validate([
            'item_id' => 'required|integer|exists:item_master,id',
            'qty' => 'nullable|numeric|gt:0',
        ]);

        return response()->json([
            'success' => true,
            'preview' => $kitSvc->previewKitExplosion((int) $validated['item_id'], (float) ($validated['qty'] ?? 1.0)),
        ]);
    }

    public function apiGetTransferDeficits(int $id, StrDeficitPurchaseService $deficitSvc): JsonResponse
    {
        $transfer = InternalTransfer::with('items')->findOrFail($id);
        return response()->json([
            'success' => true,
            'transfer_number' => $transfer->transfer_number,
            'deficit_po_number' => $transfer->deficit_po_number,
            'deficits' => $deficitSvc->calculateTransferDeficits($transfer),
        ]);
    }

    public function apiConvertTransferDeficitToPo(int $id, Request $request, StrDeficitPurchaseService $deficitSvc): JsonResponse
    {
        $vendorId = $request->filled('vendor_id') ? (int) $request->input('vendor_id') : null;
        $actor = auth()->check() ? (string) auth()->user()->name : 'Central Planner';

        try {
            $res = $deficitSvc->convertDeficitToDraftPo($id, $vendorId, $actor);
            return response()->json([
                'success' => true,
                'message' => "Converted transfer shortage into Draft PO {$res['purchase_order']->po_number}.",
                'transfer' => $res['transfer'],
                'purchase_order' => $res['purchase_order'],
                'deficits' => $res['deficits'],
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    // =========================================================================
    // PHASE 7: RETURNS MANAGEMENT (RMA / RTV), SERIAL NUMBERS & RECALL TRACE
    // =========================================================================

    public function apiGetReturns(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'returns' => InventoryReturn::with('lines')->orderByDesc('id')->limit(60)->get(),
        ]);
    }

    public function apiCreateCustomerRma(
        Request $request,
        ReturnsManagementService $svc,
        CompanyBranchContext $branchCtx
    ): JsonResponse {
        $validated = $request->validate([
            'customer_id' => 'nullable|uuid',
            'customer_name' => 'nullable|string|max:255',
            'sales_order_id' => 'nullable|integer',
            'sales_invoice_id' => 'nullable|uuid',
            'invoice_number' => 'nullable|string|max:64',
            'warehouse_id' => 'nullable|uuid',
            'reason_summary' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:2000',
            'lines' => 'required|array|min:1',
            'lines.*.inventory_item_id' => 'nullable|integer',
            'lines.*.sku' => 'nullable|string|max:100',
            'lines.*.return_qty' => 'required|numeric|gt:0',
            'lines.*.unit_cost' => 'nullable|numeric|min:0',
            'lines.*.unit_credit_price' => 'nullable|numeric|min:0',
            'lines.*.batch_lot_no' => 'nullable|string|max:100',
            'lines.*.serial_number' => 'nullable|string|max:120',
            'lines.*.expiry_date' => 'nullable|date',
            'lines.*.qc_notes' => 'nullable|string|max:500',
        ]);

        $activeBranch = $branchCtx->getActiveBranch();
        $activeCompany = $branchCtx->getActiveCompany();
        $companyId = $activeCompany?->company_id ?? ($activeBranch?->company_id !== null ? (int) $activeBranch->company_id : null);
        $branchId = $activeBranch?->branch_id !== null ? (int) $activeBranch->branch_id : null;
        $actor = auth()->check() ? (string) auth()->user()->name : 'Returns QC Officer';

        try {
            $rma = $svc->createCustomerRma($validated, $companyId, $branchId, $actor);
            return response()->json([
                'success' => true,
                'message' => "Customer RMA {$rma->return_number} received into QC Quarantine.",
                'return' => $rma,
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiInspectCustomerRma(int $id, Request $request, ReturnsManagementService $svc): JsonResponse
    {
        $validated = $request->validate([
            'create_credit_note' => 'nullable|boolean',
            'dispositions' => 'required|array|min:1',
            'dispositions.*.line_id' => 'required|integer',
            'dispositions.*.disposition' => 'required|string|in:RESTOCK,REPAIR,SCRAP',
            'dispositions.*.destination_bin' => 'nullable|string|max:120',
            'dispositions.*.qc_notes' => 'nullable|string|max:500',
        ]);

        $actor = auth()->check() ? (string) auth()->user()->name : 'QC Inspector';
        $createCn = $request->has('create_credit_note') ? (bool) $request->boolean('create_credit_note') : true;

        try {
            $result = $svc->inspectAndPostCustomerRma($id, $validated['dispositions'], $createCn, $actor);
            return response()->json([
                'success' => true,
                'message' => "RMA {$result['return']->return_number} inspection posted.",
                'return' => $result['return'],
                'credit_note' => $result['credit_note'],
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiCreateVendorRtv(
        Request $request,
        ReturnsManagementService $svc,
        CompanyBranchContext $branchCtx
    ): JsonResponse {
        $validated = $request->validate([
            'vendor_id' => 'nullable|integer',
            'vendor_code' => 'nullable|string|max:64',
            'vendor_name' => 'nullable|string|max:255',
            'purchase_order_id' => 'nullable|integer',
            'goods_receipt_id' => 'nullable|integer',
            'grn_number' => 'nullable|string|max:64',
            'warehouse_id' => 'nullable|uuid',
            'reason_summary' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:2000',
            'lines' => 'required|array|min:1',
            'lines.*.inventory_item_id' => 'nullable|integer',
            'lines.*.sku' => 'nullable|string|max:100',
            'lines.*.return_qty' => 'required|numeric|gt:0',
            'lines.*.unit_cost' => 'nullable|numeric|min:0',
            'lines.*.batch_lot_no' => 'nullable|string|max:100',
            'lines.*.serial_number' => 'nullable|string|max:120',
            'lines.*.expiry_date' => 'nullable|date',
            'lines.*.qc_notes' => 'nullable|string|max:500',
        ]);

        $activeBranch = $branchCtx->getActiveBranch();
        $activeCompany = $branchCtx->getActiveCompany();
        $companyId = $activeCompany?->company_id ?? ($activeBranch?->company_id !== null ? (int) $activeBranch->company_id : null);
        $branchId = $activeBranch?->branch_id !== null ? (int) $activeBranch->branch_id : null;
        $actor = auth()->check() ? (string) auth()->user()->name : 'Warehouse Returns Clerk';

        try {
            $result = $svc->createAndPostVendorRtv($validated, $companyId, $branchId, $actor);
            return response()->json([
                'success' => true,
                'message' => "Vendor Return {$result['return']->return_number} posted & deducted.",
                'return' => $result['return'],
                'debit_note' => $result['debit_note'],
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiGetSerialNumbers(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'serials' => InventorySerialNumber::with('events')->orderByDesc('id')->limit(100)->get(),
        ]);
    }

    public function apiRegisterSerialNumbers(
        Request $request,
        TraceabilityAndExpiryService $svc,
        CompanyBranchContext $branchCtx
    ): JsonResponse {
        $validated = $request->validate([
            'inventory_item_id' => 'nullable|integer',
            'sku' => 'nullable|string|max:100',
            'serial_number' => 'nullable|string|max:2000',
            'serial_numbers' => 'nullable|array',
            'serial_numbers.*' => 'string|max:120',
            'batch_lot_no' => 'nullable|string|max:100',
            'expiry_date' => 'nullable|date',
            'unit_cost' => 'nullable|numeric|min:0',
            'storage_location' => 'nullable|string|max:120',
            'vendor_name' => 'nullable|string|max:255',
            'source_po_number' => 'nullable|string|max:64',
            'source_grn_number' => 'nullable|string|max:64',
            'production_batch_no' => 'nullable|string|max:64',
            'notes' => 'nullable|string|max:500',
        ]);

        $activeBranch = $branchCtx->getActiveBranch();
        $activeCompany = $branchCtx->getActiveCompany();
        $companyId = $activeCompany?->company_id ?? ($activeBranch?->company_id !== null ? (int) $activeBranch->company_id : null);
        $branchId = $activeBranch?->branch_id !== null ? (int) $activeBranch->branch_id : null;
        $actor = auth()->check() ? (string) auth()->user()->name : 'Serial Registry Controller';

        try {
            $serials = $svc->registerSerialNumbers($validated, $companyId, $branchId, $actor);
            return response()->json([
                'success' => true,
                'message' => count($serials) . ' serial number(s) registered.',
                'serials' => $serials,
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiRecallTraceSearch(Request $request, TraceabilityAndExpiryService $svc): JsonResponse
    {
        $query = trim((string) ($request->query('q') ?? $request->query('query') ?? ''));
        try {
            return response()->json([
                'success' => true,
                'trace' => $svc->traceEndToEnd($query),
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiFlagRecallHold(Request $request, TraceabilityAndExpiryService $svc): JsonResponse
    {
        $validated = $request->validate([
            'identifier' => 'required|string|max:120',
            'reason' => 'nullable|string|max:255',
        ]);
        $actor = auth()->check() ? (string) auth()->user()->name : 'QA Recall Officer';

        try {
            $res = $svc->flagRecall($validated['identifier'], (string) ($validated['reason'] ?? 'Safety Recall'), $actor);
            return response()->json([
                'success' => true,
                'message' => "Recall Hold flagged on {$res['identifier']}.",
                'recall' => $res,
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    // =========================================================================
    // PHASE 8: VALUATION REPORTS & EXECUTIVE INVENTORY DASHBOARD
    // =========================================================================

    public function apiGetExecutiveDashboard(
        Request $request,
        InventoryValuationReportService $reportSvc,
        CompanyBranchContext $branchCtx
    ): JsonResponse {
        $activeBranch = $branchCtx->getActiveBranch();
        $activeCompany = $branchCtx->getActiveCompany();
        $companyId = $activeCompany?->company_id ?? ($activeBranch?->company_id !== null ? (int) $activeBranch->company_id : null);
        $branchId = $request->filled('branch_id')
            ? (int) $request->query('branch_id')
            : ((!$branchCtx->isConsolidatedView() && $activeBranch?->branch_id !== null) ? (int) $activeBranch->branch_id : null);
        $periodDays = (int) $request->query('period_days', 30);

        return response()->json([
            'success' => true,
            'dashboard' => $reportSvc->getExecutiveDashboardPayload($companyId, $branchId, $periodDays),
        ]);
    }

    public function apiGetStockCardReport(
        Request $request,
        InventoryValuationReportService $reportSvc,
        CompanyBranchContext $branchCtx
    ) {
        $validated = $request->validate([
            'item_id' => 'required|integer|exists:item_master,id',
            'from_date' => 'nullable|date',
            'to_date' => 'nullable|date',
            'branch_id' => 'nullable|integer',
        ]);

        $activeBranch = $branchCtx->getActiveBranch();
        $branchId = isset($validated['branch_id'])
            ? (int) $validated['branch_id']
            : ((!$branchCtx->isConsolidatedView() && $activeBranch?->branch_id !== null) ? (int) $activeBranch->branch_id : null);

        $report = $reportSvc->getStockCardReport(
            (int) $validated['item_id'],
            $validated['from_date'] ?? null,
            $validated['to_date'] ?? null,
            $branchId
        );

        if (strtolower((string) $request->query('format')) === 'csv') {
            $headers = ['Timestamp', 'Transaction Type', 'Reference No', 'Lot / Batch', 'Location', 'User', 'Qty In', 'Qty Out', 'Unit Cost', 'Movement Value', 'Running Qty', 'Running Value'];
            $rows = array_map(fn ($e) => [
                $e['created_at'],
                $e['transaction_type'],
                $e['reference_no'],
                $e['batch_lot_no'] ?? '',
                $e['storage_location'] ?? '',
                $e['performed_by'] ?? '',
                $e['qty_in'],
                $e['qty_out'],
                $e['unit_cost'],
                $e['movement_value'],
                $e['running_qty'],
                $e['running_value'],
            ], $report['entries']);

            return $this->buildCsvResponse("stock-card-{$report['item']['sku']}.csv", $headers, $rows);
        }

        return response()->json([
            'success' => true,
            'report' => $report,
        ]);
    }

    public function apiGetPointInTimeValuation(
        Request $request,
        InventoryValuationReportService $reportSvc,
        CompanyBranchContext $branchCtx
    ) {
        $validated = $request->validate([
            'as_of' => 'nullable|string|max:40',
            'category' => 'nullable|string|max:120',
            'branch_id' => 'nullable|integer',
        ]);

        $activeBranch = $branchCtx->getActiveBranch();
        $activeCompany = $branchCtx->getActiveCompany();
        $companyId = $activeCompany?->company_id ?? ($activeBranch?->company_id !== null ? (int) $activeBranch->company_id : null);
        $branchId = isset($validated['branch_id'])
            ? (int) $validated['branch_id']
            : ((!$branchCtx->isConsolidatedView() && $activeBranch?->branch_id !== null) ? (int) $activeBranch->branch_id : null);

        $asOf = $validated['as_of'] ?? now()->toDateString();
        $report = $reportSvc->getPointInTimeValuationReport($asOf, $companyId, $branchId, $validated['category'] ?? null);

        if (strtolower((string) $request->query('format')) === 'csv') {
            $headers = ['SKU', 'Item Name', 'Category', 'UoM', 'Qty On Hand', 'Effective Unit Cost', 'Valuation', 'Last Movement'];
            $rows = array_map(fn ($r) => [
                $r['sku'],
                $r['item_name'],
                $r['category'],
                $r['uom'],
                $r['qty_on_hand'],
                $r['effective_unit_cost'],
                $r['valuation'],
                $r['last_movement_at'] ?? '',
            ], $report['rows']);

            return $this->buildCsvResponse('point-in-time-valuation.csv', $headers, $rows);
        }

        return response()->json([
            'success' => true,
            'report' => $report,
        ]);
    }

    public function apiGetAgingDeadStockReport(
        Request $request,
        InventoryValuationReportService $reportSvc,
        CompanyBranchContext $branchCtx
    ) {
        $validated = $request->validate([
            'as_of_date' => 'nullable|date',
            'category' => 'nullable|string|max:120',
            'branch_id' => 'nullable|integer',
        ]);

        $activeBranch = $branchCtx->getActiveBranch();
        $branchId = isset($validated['branch_id'])
            ? (int) $validated['branch_id']
            : ((!$branchCtx->isConsolidatedView() && $activeBranch?->branch_id !== null) ? (int) $activeBranch->branch_id : null);

        $report = $reportSvc->getAgingAndDeadStockReport(
            $validated['as_of_date'] ?? null,
            $branchId,
            $validated['category'] ?? null
        );

        if (strtolower((string) $request->query('format')) === 'csv') {
            $headers = ['SKU', 'Item Name', 'Category', 'Qty On Hand', 'Unit Cost', 'Valuation', 'Days Idle', 'Aging Bucket', 'Dead Stock'];
            $rows = array_map(fn ($r) => [
                $r['sku'],
                $r['item_name'],
                $r['category'],
                $r['on_hand_qty'],
                $r['unit_cost'],
                $r['valuation'],
                $r['days_idle'],
                $r['aging_bucket'],
                $r['is_dead_stock'] ? 'YES' : 'NO',
            ], $report['rows']);

            return $this->buildCsvResponse('inventory-aging-dead-stock.csv', $headers, $rows);
        }

        return response()->json([
            'success' => true,
            'report' => $report,
        ]);
    }

    private function buildCsvResponse(string $filename, array $headers, array $rows)
    {
        $handle = fopen('php://temp', 'w+');
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, $headers);
        foreach ($rows as $row) {
            fputcsv($handle, $row);
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return response($csv ?: '', 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }

    // =========================================================================
    // PHASE 9: MULTI-VENDOR PRICE LISTS, SAFETY STOCK & DEMAND FORECAST / MRP
    // =========================================================================

    public function apiGetVendorPriceLists(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'price_lists' => VendorPriceList::orderBy('sku')->orderBy('rank_priority')->limit(200)->get(),
        ]);
    }

    public function apiSaveVendorPriceList(Request $request, DemandForecastingAndMrpService $svc): JsonResponse
    {
        $validated = $request->validate([
            'id' => 'nullable|integer',
            'vendor_id' => 'nullable|integer',
            'vendor_code' => 'nullable|string|max:80',
            'inventory_item_id' => 'nullable|integer',
            'sku' => 'nullable|string|max:100',
            'uom' => 'nullable|string|max:50',
            'unit_price' => 'required|numeric|gt:0',
            'currency_code' => 'nullable|string|max:10',
            'moq' => 'nullable|numeric|gte:1',
            'lead_time_days' => 'nullable|integer|min:1|max:365',
            'lead_time_std_days' => 'nullable|numeric|min:0|max:180',
            'rank_priority' => 'nullable|integer|min:1|max:20',
            'effective_from' => 'nullable|date',
            'effective_to' => 'nullable|date',
            'is_active' => 'nullable|boolean',
            'notes' => 'nullable|string|max:500',
            'price_tiers' => 'nullable|array',
            'price_tiers.*.min_qty' => 'required_with:price_tiers|numeric|gt:0',
            'price_tiers.*.unit_price' => 'required_with:price_tiers|numeric|gt:0',
        ]);

        try {
            $vpl = $svc->saveVendorPriceList($validated);
            return response()->json([
                'success' => true,
                'message' => "Saved Vendor Price List for {$vpl->sku} ({$vpl->vendor_name}).",
                'price_list' => $vpl,
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiDeleteVendorPriceList(int $id): JsonResponse
    {
        $vpl = VendorPriceList::findOrFail($id);
        $vpl->delete();

        return response()->json([
            'success' => true,
            'message' => "Deleted price list entry for {$vpl->sku}.",
        ]);
    }

    public function apiRunDemandForecastMrp(
        Request $request,
        DemandForecastingAndMrpService $svc,
        CompanyBranchContext $branchCtx
    ): JsonResponse {
        $validated = $request->validate([
            'lookback_days' => 'nullable|integer|min:14|max:365',
            'horizon_days' => 'nullable|integer|min:7|max:180',
            'seasonality_factor' => 'nullable|numeric|min:0.25|max:5.0',
            'service_level_z' => 'nullable|numeric|min:1.0|max:3.0',
            'branch_id' => 'nullable|integer',
        ]);

        $activeBranch = $branchCtx->getActiveBranch();
        $activeCompany = $branchCtx->getActiveCompany();
        $companyId = $activeCompany?->company_id ?? ($activeBranch?->company_id !== null ? (int) $activeBranch->company_id : null);
        $branchId = isset($validated['branch_id'])
            ? (int) $validated['branch_id']
            : ((!$branchCtx->isConsolidatedView() && $activeBranch?->branch_id !== null) ? (int) $activeBranch->branch_id : null);
        $actor = auth()->check() ? (string) auth()->user()->name : 'MRP Planner';

        $result = $svc->runDemandForecastAndMrp($validated, $companyId, $branchId, $actor);

        return response()->json([
            'success' => true,
            'message' => "MRP Run {$result['run']->run_number} analyzed {$result['summary']['total_skus_analyzed']} SKUs.",
            'forecast' => $result,
        ]);
    }

    public function apiGetForecastRuns(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'runs' => DemandForecastRun::orderByDesc('id')->limit(20)->get(),
        ]);
    }

    public function apiConvertMrpToPo(
        Request $request,
        DemandForecastingAndMrpService $svc,
        CompanyBranchContext $branchCtx
    ): JsonResponse {
        $validated = $request->validate([
            'lines' => 'required|array|min:1',
            'lines.*.inventory_item_id' => 'nullable|integer',
            'lines.*.sku' => 'nullable|string|max:100',
            'lines.*.order_qty' => 'required|numeric|gt:0',
            'lines.*.vendor_id' => 'nullable|integer',
        ]);

        $activeBranch = $branchCtx->getActiveBranch();
        $activeCompany = $branchCtx->getActiveCompany();
        $companyId = $activeCompany?->company_id ?? ($activeBranch?->company_id !== null ? (int) $activeBranch->company_id : null);
        $branchId = (!$branchCtx->isConsolidatedView() && $activeBranch?->branch_id !== null) ? (int) $activeBranch->branch_id : null;
        $actor = auth()->check() ? (string) auth()->user()->name : 'MRP Buyer';

        try {
            $pos = $svc->convertMrpToDraftPos($validated['lines'], $companyId, $branchId, $actor);
            return response()->json([
                'success' => true,
                'message' => 'Generated ' . count($pos) . ' Draft Purchase Order(s) from MRP requirements.',
                'purchase_orders' => $pos,
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiApplyForecastSafetyStock(
        Request $request,
        DemandForecastingAndMrpService $svc,
        CompanyBranchContext $branchCtx
    ): JsonResponse {
        $validated = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.inventory_item_id' => 'required|integer',
            'items.*.safety_stock' => 'required|numeric|min:0',
            'items.*.reorder_point' => 'required|numeric|min:0',
            'items.*.horizon_demand' => 'nullable|numeric|min:0',
        ]);

        $activeBranch = $branchCtx->getActiveBranch();
        $branchId = (!$branchCtx->isConsolidatedView() && $activeBranch?->branch_id !== null) ? (int) $activeBranch->branch_id : null;
        $updated = $svc->applySafetyStockToRules($validated['items'], $branchId);

        return response()->json([
            'success' => true,
            'updated_rules_count' => $updated,
            'message' => "Updated statistical safety stock and ROP across {$updated} reordering rule(s).",
        ]);
    }

    // =========================================================================
    // PHASE 10: GOVERNANCE (SoD & ACL), MOBILE HANDHELD WMS & ZPL LABELS
    // =========================================================================

    public function mobileWms(
        ZplLabelAndMobileWmsService $zplSvc,
        InventoryWarehouseService $whService,
        CompanyBranchContext $branchCtx
    ): View {
        $activeBranch = $branchCtx->getActiveBranch();
        $templates = Schema::hasTable('inventory_label_templates')
            ? $zplSvc->ensureDefaultTemplates()
            : collect();
        $sessions = Schema::hasTable('cycle_count_sessions')
            ? CycleCountSession::whereIn('status', ['DRAFT', 'IN_PROGRESS', 'COUNTING'])->orderByDesc('id')->limit(20)->get(['id', 'count_number', 'status'])
            : collect();

        return view('inventory.mobile-wms', [
            'warehouses' => $whService->getScopedWarehousesPayload(),
            'templates' => $templates,
            'sessions' => $sessions,
            'activeBranchName' => $activeBranch?->branch_name ?? 'All Branches',
        ]);
    }

    public function apiGetAclScopes(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'scopes' => InventoryUserAccessScope::with(['user:id,username,full_name,role', 'branch:branch_id,branch_code,branch_name'])->orderByDesc('id')->limit(120)->get(),
        ]);
    }

    public function apiSaveAclScope(
        Request $request,
        InventoryGovernanceService $govSvc,
        CompanyBranchContext $branchCtx
    ): JsonResponse {
        $validated = $request->validate([
            'id' => 'nullable|integer',
            'user_id' => 'required|integer|exists:users,id',
            'branch_id' => 'nullable|integer',
            'warehouse_id' => 'nullable|uuid',
            'can_view' => 'nullable|boolean',
            'can_transact' => 'nullable|boolean',
            'can_approve' => 'nullable|boolean',
            'can_post_adjustment' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
        ]);

        $activeBranch = $branchCtx->getActiveBranch();
        $activeCompany = $branchCtx->getActiveCompany();
        $companyId = $activeCompany?->company_id ?? ($activeBranch?->company_id !== null ? (int) $activeBranch->company_id : null);
        $actor = auth()->check() ? (string) auth()->user()->name : 'Security Admin';

        $scope = $govSvc->saveAccessScope($validated, $companyId, $actor);

        return response()->json([
            'success' => true,
            'message' => 'Saved Branch/Warehouse Access Scope.',
            'scope' => $scope,
        ]);
    }

    public function apiDeleteAclScope(int $id): JsonResponse
    {
        $scope = InventoryUserAccessScope::findOrFail($id);
        $scope->delete();

        return response()->json([
            'success' => true,
            'message' => 'Removed Branch/Warehouse Access Scope.',
        ]);
    }

    public function apiGetZplTemplates(ZplLabelAndMobileWmsService $zplSvc): JsonResponse
    {
        return response()->json([
            'success' => true,
            'templates' => $zplSvc->ensureDefaultTemplates(),
        ]);
    }

    public function apiSaveZplTemplate(Request $request, ZplLabelAndMobileWmsService $zplSvc): JsonResponse
    {
        $validated = $request->validate([
            'id' => 'nullable|integer',
            'template_code' => 'nullable|string|max:64',
            'template_name' => 'required|string|max:160',
            'label_type' => 'required|string|in:ITEM,LOT,BIN,SHIPPING',
            'printer_dpi' => 'nullable|integer|min:150|max:600',
            'width_mm' => 'nullable|numeric|min:10|max:300',
            'height_mm' => 'nullable|numeric|min:10|max:300',
            'zpl_body' => 'required|string|max:8000',
            'is_default' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
        ]);

        $actor = auth()->check() ? (string) auth()->user()->name : 'WMS Admin';
        $tpl = $zplSvc->saveLabelTemplate($validated, $actor);

        return response()->json([
            'success' => true,
            'message' => "Saved ZPL template {$tpl->template_code}.",
            'template' => $tpl,
        ]);
    }

    public function apiRenderZplLabel(Request $request, ZplLabelAndMobileWmsService $zplSvc)
    {
        $validated = $request->validate([
            'label_type' => 'required|string|in:ITEM,LOT,BIN,SHIPPING',
            'template_id' => 'nullable|integer',
            'sku' => 'nullable|string|max:100',
            'item_name' => 'nullable|string|max:255',
            'barcode' => 'nullable|string|max:120',
            'lot_number' => 'nullable|string|max:100',
            'expiry_date' => 'nullable|string|max:40',
            'bin_code' => 'nullable|string|max:120',
            'warehouse_code' => 'nullable|string|max:64',
            'qty' => 'nullable|numeric',
            'uom' => 'nullable|string|max:40',
            'copies' => 'nullable|integer|min:1|max:500',
        ]);

        $rendered = $zplSvc->renderZplLabel(
            $validated['label_type'],
            $validated,
            isset($validated['template_id']) ? (int) $validated['template_id'] : null
        );

        if ($request->boolean('download')) {
            return response($rendered['zpl'], 200, [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="' . strtolower($rendered['template_code']) . '.zpl"',
            ]);
        }

        return response()->json([
            'success' => true,
            'label' => $rendered,
        ]);
    }

    public function apiMobileWmsScan(
        Request $request,
        ZplLabelAndMobileWmsService $zplSvc,
        CompanyBranchContext $branchCtx
    ): JsonResponse {
        $code = (string) ($request->query('code') ?? $request->query('barcode') ?? '');
        $activeBranch = $branchCtx->getActiveBranch();
        $branchId = (!$branchCtx->isConsolidatedView() && $activeBranch?->branch_id !== null) ? (int) $activeBranch->branch_id : null;

        try {
            return response()->json([
                'success' => true,
                'scan' => $zplSvc->resolveHandheldScan($code, $branchId),
            ]);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function apiMobileWmsExecute(
        Request $request,
        ZplLabelAndMobileWmsService $zplSvc,
        CompanyBranchContext $branchCtx
    ): JsonResponse {
        $validated = $request->validate([
            'action' => 'required|string|in:PUTAWAY,QUICK_RECEIVE,QUICK_PICK,CYCLE_COUNT_SCAN',
            'inventory_item_id' => 'nullable|integer',
            'sku' => 'nullable|string|max:100',
            'warehouse_id' => 'nullable|uuid',
            'bin_code' => 'nullable|string|max:120',
            'batch_lot_no' => 'nullable|string|max:100',
            'expiry_date' => 'nullable|date',
            'qty' => 'nullable|numeric|min:0',
            'cycle_count_session_id' => 'nullable|integer',
        ]);

        $activeBranch = $branchCtx->getActiveBranch();
        $activeCompany = $branchCtx->getActiveCompany();
        $companyId = $activeCompany?->company_id ?? ($activeBranch?->company_id !== null ? (int) $activeBranch->company_id : null);
        $branchId = (!$branchCtx->isConsolidatedView() && $activeBranch?->branch_id !== null) ? (int) $activeBranch->branch_id : null;

        try {
            $res = $zplSvc->executeHandheldAction($validated, $companyId, $branchId, auth()->user());
            return response()->json(array_merge(['success' => true], $res));
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }
}
