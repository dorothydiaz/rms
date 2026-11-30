@extends('layouts.app')

@section('title', 'Reordering Rules & Replenishment Control Tower - RMS Inventory')

@push('styles')
    @vite('resources/css/modules/reorder-rules.css')
@endpush

@push('blade-data')
<script>
    window.ReorderRulesConfig = Object.freeze({
        initialRules: @json($initialRules ?? []),
        initialSimulation: @json($initialSimulation ?? []),
        initialPriceLists: @json($initialPriceLists ?? []),
        initialForecastRuns: @json($initialForecastRuns ?? []),
        branches: @json($branches ?? []),
        items: @json($items ?? []),
        vendors: @json($vendors ?? []),
        warehouses: @json($warehouses ?? []),
        csrfToken: @json(csrf_token()),
        routes: {
            rulesApi: @json(route('inventory.api.reorder-rules')),
            saveRuleApi: @json(route('inventory.api.reorder-rules.save')),
            toggleRuleApi: @json(url('/inventory/api/reorder-rules')),
            deleteRuleApi: @json(url('/inventory/api/reorder-rules')),
            simulateApi: @json(route('inventory.api.reorder-rules.simulate')),
            generateDraftsApi: @json(route('inventory.api.reorder-rules.generate-drafts')),
            vplIndex: @json(route('inventory.api.vpl.index')),
            vplSave: @json(route('inventory.api.vpl.save')),
            vplDelete: @json(route('inventory.api.vpl.delete', ['id' => '__ID__'])),
            mrpForecastRun: @json(route('inventory.api.mrp.forecast-run')),
            mrpRunsIndex: @json(route('inventory.api.mrp.runs.index')),
            mrpConvertPo: @json(route('inventory.api.mrp.convert-po')),
            mrpApplySafetyStock: @json(route('inventory.api.mrp.apply-safety-stock')),
            purchaseOrdersPage: @json(route('purchase.purchase-orders')),
            internalTransfersPage: @json(route('inventory.internal-transfer')),
            itemMasterPage: @json(route('inventory.product-categories')),
        }
    });
</script>
@endpush

@push('scripts')
    @vite('resources/js/modules/reorder-rules.js')
    @vite('resources/js/modules/reorder-rules-phase9.js')
@endpush

@section('content')
<div class="rr-workspace" id="reorderRulesApp">

    <!-- Toast Notifications Container -->
    <div class="rr-toast-container" id="rrToastContainer"></div>

    <!-- 1. Standardized RFQ / Item Master Flat Header -->
    <div class="hr-parent-header">
        <div class="hr-parent-title-row">
            <div>
                <h1 class="hr-parent-title">
                    <i class="ph ph-arrows-clockwise"></i>
                    <span>Reordering Rules &amp; Replenishment Control Tower</span>
                </h1>
                <p class="inv-parent-subtitle hr-parent-subtitle">Automated Min-Max par levels, commissary push routes, category bulk rules, and 1-click PO / Transfer generator</p>
            </div>
            <div class="hr-page-actions">
                <a href="{{ route('inventory.product-categories') }}" class="hr-btn hr-btn-secondary" title="View Item Master Catalog">
                    <i class="ph ph-folder-simple"></i>
                    <span>Item Master</span>
                </a>
                <button type="button" class="hr-btn hr-btn-secondary" onclick="runSimulationCheck()">
                    <i class="ph ph-lightning"></i>
                    <span>Run Simulator</span>
                </button>
                <button type="button" class="hr-btn hr-btn-secondary" onclick="openBatchDraftModal()">
                    <i class="ph ph-sparkle"></i>
                    <span>Generate Drafts</span>
                </button>
                <button type="button" class="hr-btn hr-btn-primary" onclick="openCreateRuleModal()">
                    <i class="ph ph-plus-circle"></i>
                    <span>New Reorder Rule</span>
                </button>
            </div>
        </div>
    </div>

    <!-- 2. Full-Width Canonical RFQ Tab Wrapper Bar (Directly Below Subtitle) -->
    <nav class="rfq-nav-tabs-bar rr-nav-tabs" id="rrTabsBar" aria-label="Reordering Rules Sections">
        <button type="button" class="rfq-tab-btn rr-tab-btn active" data-tab="rules" onclick="switchRrTab('rules')">
            <i class="ph ph-list-dashes"></i>
            <span>All Reordering Rules</span>
            <span class="rfq-tab-count rr-tab-badge" id="tabBadgeRules">0</span>
        </button>
        <button type="button" class="rfq-tab-btn rr-tab-btn" data-tab="simulator" onclick="switchRrTab('simulator')">
            <i class="ph ph-radar"></i>
            <span>Replenishment Control Tower</span>
            <span class="rfq-tab-count rr-tab-badge is-alert" id="tabBadgeSimulator">0</span>
        </button>
        <button type="button" class="rfq-tab-btn rr-tab-btn" data-tab="history" onclick="switchRrTab('history')">
            <i class="ph ph-clock-counter-clockwise"></i>
            <span>Execution History &amp; Drafts</span>
            <span class="rfq-tab-count rr-tab-badge" id="tabBadgeHistory">0</span>
        </button>
        <button type="button" class="rfq-tab-btn rr-tab-btn" id="btnTabVpl" data-tab="vpl" onclick="switchRrTab('vpl')">
            <i class="ph ph-tag" aria-hidden="true"></i>
            <span>Multi-Vendor Price Lists</span>
            <span class="rfq-tab-count rr-tab-badge" id="tabBadgeVpl">{{ count($initialPriceLists ?? []) }}</span>
        </button>
        <button type="button" class="rfq-tab-btn rr-tab-btn" id="btnTabMrp" data-tab="mrp" onclick="switchRrTab('mrp')">
            <i class="ph ph-chart-bar" aria-hidden="true"></i>
            <span>Demand Forecast &amp; MRP</span>
            <span class="rfq-tab-count rr-tab-badge" id="tabBadgeMrp">{{ count($initialForecastRuns ?? []) }}</span>
        </button>
    </nav>

    <!-- =================================================================== -->
    <!-- TAB PANE 1: ALL REORDERING RULES                                    -->
    <!-- Sequence: KPI Grid -> Detached .inv-filter-bar -> Detached .inv-grid-card -->
    <!-- =================================================================== -->
    <div class="rr-tab-pane active" id="pane-rules">

        <!-- KPI Metrics Ribbon -->
        <div class="rfq-kpi-grid rr-kpi-grid">
            <div class="rfq-kpi-card" onclick="applyStatusQuickFilter('active')">
                <div class="rfq-kpi-header">
                    <span class="rfq-kpi-label">Active Reorder Rules</span>
                    <div class="rfq-kpi-icon"><i class="ph ph-git-branch"></i></div>
                </div>
                <div class="rfq-kpi-val" id="kpiActiveRules">0</div>
                <div class="rfq-kpi-sub" id="kpiActiveSub">Across all branch locations</div>
            </div>
            <div class="rfq-kpi-card" onclick="switchRrTab('simulator')">
                <div class="rfq-kpi-header">
                    <span class="rfq-kpi-label">Under-Par Deficits</span>
                    <div class="rfq-kpi-icon awaiting"><i class="ph ph-warning-circle"></i></div>
                </div>
                <div class="rfq-kpi-val" id="kpiTriggeredCount">0</div>
                <div class="rfq-kpi-sub" id="kpiTriggeredSub">Action required: stock below min par</div>
            </div>
            <div class="rfq-kpi-card">
                <div class="rfq-kpi-header">
                    <span class="rfq-kpi-label">Est. PO Reorder Value</span>
                    <div class="rfq-kpi-icon" style="color: #2563eb; background: rgba(37, 99, 235, 0.12);"><i class="ph ph-shopping-cart-simple"></i></div>
                </div>
                <div class="rfq-kpi-val" id="kpiPoValue">₱0.00</div>
                <div class="rfq-kpi-sub" id="kpiPoSub">Suggested vendor purchase total</div>
            </div>
            <div class="rfq-kpi-card">
                <div class="rfq-kpi-header">
                    <span class="rfq-kpi-label">Commissary Push Units</span>
                    <div class="rfq-kpi-icon awarded"><i class="ph ph-arrows-left-right"></i></div>
                </div>
                <div class="rfq-kpi-val" id="kpiTransferUnits">0 Units</div>
                <div class="rfq-kpi-sub" id="kpiTransferSub">Pending internal transfers from hub</div>
            </div>
        </div>

        <!-- Detached Industrial Filter & Action Toolbar (Identical to Item Master / RFQ) -->
        <section class="inv-filter-bar rr-toolbar" aria-label="Reordering Rules Filter Bar">
            <div class="inv-filter-left">
                <div class="inv-search-wrapper">
                    <i class="ph ph-magnifying-glass inv-search-icon"></i>
                    <input type="text" id="ruleSearchInput" class="inv-search-input" placeholder="Search rule code, SKU, item, category..." oninput="handleRuleSearch(this.value)" autocomplete="off">
                </div>

                <select id="branchGlobalFilter" class="rr-select" onchange="filterRulesByBranch(this.value)" title="Filter by Branch">
                    <option value="all">All Branches</option>
                    @foreach($branches as $b)
                        <option value="{{ $b->branch_id }}">{{ $b->branch_name }}</option>
                    @endforeach
                </select>

                <select id="categoryFilter" class="rr-select" onchange="applyFilters()" title="Filter by Category">
                    <option value="all">All Categories</option>
                </select>

                <select id="strategyFilter" class="rr-select" onchange="applyFilters()" title="Filter by Strategy">
                    <option value="all">All Strategies</option>
                    <option value="min_max">Min-Max Par</option>
                    <option value="commissary_push">Commissary Push</option>
                    <option value="jit_back_to_back">JIT Demand</option>
                </select>

                <select id="routeFilter" class="rr-select" onchange="applyFilters()" title="Filter by Route">
                    <option value="all">All Routes</option>
                    <option value="purchase_order">Purchase Order (PO)</option>
                    <option value="internal_transfer">Internal Transfer (TRF)</option>
                </select>

                <select id="statusFilter" class="rr-select" onchange="applyFilters()" title="Filter by Status">
                    <option value="all">All Status</option>
                    <option value="active">Active Only</option>
                    <option value="inactive">Inactive Only</option>
                </select>
            </div>

            <div class="inv-filter-right">
                <div class="inv-filter-stats">
                    <span id="filteredRuleCount">0 Rules</span>
                </div>
            </div>
        </section>

        <!-- Detached Table Card Container -->
        <div class="inv-grid-card">
            <div class="inv-table-responsive" id="masterTableResponsiveContainer">
                <table class="rr-table">
                    <thead>
                        <tr>
                            <th style="width: 48px; text-align: center;">Active</th>
                            <th>Rule Code</th>
                            <th>Branch Location</th>
                            <th>Product SKU &amp; Item Name</th>
                            <th>Category</th>
                            <th>Strategy</th>
                            <th class="num">Min Par</th>
                            <th class="num">Max Par</th>
                            <th class="num">MOQ</th>
                            <th>Route &amp; Fulfillment Partner</th>
                            <th>Lead Time</th>
                            <th>Auto-Draft</th>
                            <th style="text-align: right; width: 84px;">Actions</th>
                        </tr>
                    </thead>
                    <tbody id="rulesTableBody">
                        <!-- Populated dynamically via JS -->
                    </tbody>
                </table>
            </div>
        </div>

    </div>

    <!-- =================================================================== -->
    <!-- TAB PANE 2: REPLENISHMENT CONTROL TOWER (LIVE SIMULATOR)            -->
    <!-- =================================================================== -->
    <div class="rr-tab-pane" id="pane-simulator">
        <div class="inv-filter-bar rr-sim-banner">
            <div class="rr-sim-banner-text">
                <i class="ph ph-info" style="font-size: 1.1rem;"></i>
                <span>
                    <strong>Net Available Stock Formula:</strong>
                    <code>Net Available = On Hand + In-Transit (POs &amp; Transfers) - Committed</code>.
                    When <code>Net Available &le; Min Par</code>, order quantity rounds up to MOQ:
                    <code>Ceil((Max - Net) / MOQ) &times; MOQ</code>.
                </span>
            </div>
            <div class="inv-filter-right" style="gap: 8px;">
                <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" onclick="runSimulationCheck()">
                    <i class="ph ph-arrows-clockwise"></i>
                    <span>Re-evaluate</span>
                </button>
                <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" id="btnDraftSelectedTriggered" onclick="openBatchDraftModal(getSelectedSimulatorRuleIds())" disabled>
                    <i class="ph ph-check-square"></i>
                    <span>Draft Selected (<span id="simSelectedCount">0</span>)</span>
                </button>
                <button type="button" class="hr-btn hr-btn-primary hr-btn-sm" onclick="openBatchDraftModal()">
                    <i class="ph ph-sparkle"></i>
                    <span>Draft All Triggered</span>
                </button>
            </div>
        </div>

        <div class="inv-grid-card">
            <div class="inv-table-responsive">
                <table class="rr-table" id="simulatorTable">
                    <thead>
                        <tr>
                            <th style="width: 34px; text-align: center;">
                                <input type="checkbox" id="simSelectAll" aria-label="Select all triggered items" onchange="toggleAllSimulatorSelections(this.checked)">
                            </th>
                            <th>Health State</th>
                            <th>Branch</th>
                            <th>Product &amp; SKU</th>
                            <th class="num">On-Hand</th>
                            <th class="num">In-Transit</th>
                            <th class="num" style="background:#faf5ff;">Net Available</th>
                            <th class="num">Min Reorder</th>
                            <th class="num">Max Par</th>
                            <th class="num" style="font-weight: 800; color: #9333ea;">Order Qty</th>
                            <th class="num">Est. Cost</th>
                            <th>Fulfillment Route</th>
                            <th style="text-align: right; width: 110px;">Action</th>
                        </tr>
                    </thead>
                    <tbody id="simulatorTableBody">
                        <!-- Populated dynamically via JS -->
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- =================================================================== -->
    <!-- TAB PANE 3: EXECUTION HISTORY & DRAFTS                              -->
    <!-- =================================================================== -->
    <div class="rr-tab-pane" id="pane-history">
        <div class="inv-filter-bar">
            <div class="inv-filter-left">
                <span style="font-size: 0.78rem; color: #475569; font-weight: 500;">
                    <i class="ph ph-clock-counter-clockwise" style="color: #7c3aed; vertical-align: middle;"></i>
                    Log of automated replenishment runs, generated Purchase Order drafts, and Internal Transfer requisitions.
                </span>
            </div>
            <div class="inv-filter-right" style="gap: 8px;">
                <a href="{{ route('purchase.purchase-orders') }}" class="hr-btn hr-btn-secondary hr-btn-sm">
                    <i class="ph ph-arrow-square-out"></i>
                    <span>Purchase Orders</span>
                </a>
                <a href="{{ route('inventory.internal-transfer') }}" class="hr-btn hr-btn-secondary hr-btn-sm">
                    <i class="ph ph-arrow-square-out"></i>
                    <span>Internal Transfers</span>
                </a>
            </div>
        </div>

        <div class="inv-grid-card">
            <div class="inv-table-responsive">
                <table class="rr-table">
                    <thead>
                        <tr>
                            <th>Timestamp</th>
                            <th>Document Reference</th>
                            <th>Document Type</th>
                            <th>Source &rarr; Destination</th>
                            <th class="num">Item Count</th>
                            <th class="num">Total Value / Units</th>
                            <th>Status</th>
                            <th>Created By</th>
                            <th style="text-align: right;">Action</th>
                        </tr>
                    </thead>
                    <tbody id="historyTableBody">
                        <!-- Populated dynamically via JS -->
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- =================================================================== -->
    <!-- TAB PANE 4: MULTI-VENDOR PRICE LISTS & TIERED PRICING (PHASE 9)     -->
    <!-- =================================================================== -->
    <section class="rr-tab-pane is-hidden" id="pane-vpl" aria-labelledby="btnTabVpl">
        <div class="hr-card" style="padding:18px;margin-top:12px;">
            <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:14px;">
                <div>
                    <h2 style="margin:0;font-size:1rem;font-weight:700;color:var(--text-primary,#0f172a);">Multi-Vendor Price Lists, Lead Times &amp; Tiered Pricing</h2>
                    <p style="margin:2px 0 0;font-size:0.8rem;color:var(--text-secondary,#64748b);">Rank primary &amp; secondary suppliers per SKU with MOQs, lead time variability, and volume discount breaks.</p>
                </div>
                <button type="button" class="hr-btn hr-btn-primary" id="btnOpenVplModal">
                    <i class="ph ph-plus" aria-hidden="true"></i> Add Vendor Price List
                </button>
            </div>
            <div style="overflow-x:auto;">
                <table class="rr-table" style="width:100%;">
                    <thead>
                        <tr>
                            <th>SKU / UoM</th>
                            <th>Rank &amp; Vendor</th>
                            <th class="num">Base Unit Price</th>
                            <th>Volume Discount Tiers</th>
                            <th class="num">MOQ</th>
                            <th class="num">Lead Time</th>
                            <th style="text-align:right;">Actions</th>
                        </tr>
                    </thead>
                    <tbody id="vplRegistryBody"></tbody>
                </table>
            </div>
        </div>
    </section>

    <!-- =================================================================== -->
    <!-- TAB PANE 5: DEMAND FORECASTING, SAFETY STOCK & BOM MRP (PHASE 9)    -->
    <!-- =================================================================== -->
    <section class="rr-tab-pane is-hidden" id="pane-mrp" aria-labelledby="btnTabMrp">
        <div class="hr-card" style="padding:18px;margin-top:12px;">
            <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:14px;">
                <div>
                    <h2 style="margin:0;font-size:1rem;font-weight:700;color:var(--text-primary,#0f172a);">Demand Forecasting, Statistical Safety Stock &amp; BOM MRP</h2>
                    <p style="margin:2px 0 0;font-size:0.8rem;color:var(--text-secondary,#64748b);">Forecast consumption velocity from ledger history, compute Z-score safety stock, and explode net BOM raw material POs.</p>
                </div>
                <div style="display:flex;gap:8px;flex-wrap:wrap;">
                    <button type="button" class="hr-btn hr-btn-primary" id="btnRunMrpForecast">
                        <i class="ph ph-lightning" aria-hidden="true"></i> Run Forecast &amp; MRP
                    </button>
                    <button type="button" class="hr-btn hr-btn-secondary" id="btnApplySafetyStock">
                        <i class="ph ph-shield-check" aria-hidden="true"></i> Apply Safety Stock to Rules
                    </button>
                    <button type="button" class="hr-btn hr-btn-secondary" id="btnConvertMrpPo">
                        <i class="ph ph-shopping-cart" aria-hidden="true"></i> Convert MRP to Draft PO
                    </button>
                </div>
            </div>

            <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end;margin-bottom:14px;">
                <div>
                    <label for="mrpLookbackDays" style="display:block;font-size:0.78rem;font-weight:600;margin-bottom:4px;">Lookback (Days)</label>
                    <input type="number" min="14" max="365" id="mrpLookbackDays" class="hr-input" aria-label="Forecast Lookback Days" value="90" style="max-width:130px;">
                </div>
                <div>
                    <label for="mrpHorizonDays" style="display:block;font-size:0.78rem;font-weight:600;margin-bottom:4px;">Horizon (Days)</label>
                    <input type="number" min="7" max="180" id="mrpHorizonDays" class="hr-input" aria-label="Forecast Horizon Days" value="30" style="max-width:130px;">
                </div>
                <div>
                    <label for="mrpSeasonality" style="display:block;font-size:0.78rem;font-weight:600;margin-bottom:4px;">Seasonality Multiplier</label>
                    <input type="number" step="0.05" min="0.25" max="5.0" id="mrpSeasonality" class="hr-input" aria-label="Seasonality Multiplier" value="1.00" style="max-width:150px;">
                </div>
                <div>
                    <label for="mrpZScore" style="display:block;font-size:0.78rem;font-weight:600;margin-bottom:4px;">Service Level (Z)</label>
                    <select id="mrpZScore" class="hr-input" aria-label="Service Level Z Score" style="max-width:170px;">
                        <option value="1.28">90% (Z = 1.28)</option>
                        <option value="1.65" selected>95% (Z = 1.65)</option>
                        <option value="2.33">99% (Z = 2.33)</option>
                    </select>
                </div>
            </div>

            <div id="mrpSummaryBanner" style="padding:10px 14px;border-radius:10px;border:1px solid var(--border-color,#e2e8f0);background:#faf5ff;margin-bottom:14px;font-size:0.84rem;">
                Configure forecast window parameters and click Run Forecast &amp; MRP to compute statistical safety stock and exploded raw material requirements.
            </div>

            <h3 style="margin:0 0 8px;font-size:0.9rem;font-weight:700;">SKU Demand Forecast &amp; Safety Stock</h3>
            <div style="overflow-x:auto;margin-bottom:16px;">
                <table class="rr-table" style="width:100%;">
                    <thead>
                        <tr>
                            <th>SKU / Item</th>
                            <th class="num">Daily Demand</th>
                            <th class="num">Safety Stock</th>
                            <th class="num">Computed ROP</th>
                            <th class="num">ATP</th>
                            <th class="num">Order Qty</th>
                            <th>Best Ranked Vendor</th>
                        </tr>
                    </thead>
                    <tbody id="mrpForecastBody"></tbody>
                </table>
            </div>

            <h3 style="margin:0 0 8px;font-size:0.9rem;font-weight:700;">Exploded BOM Raw Material MRP Requirements</h3>
            <div style="overflow-x:auto;">
                <table class="rr-table" style="width:100%;">
                    <thead>
                        <tr>
                            <th>Raw Material SKU</th>
                            <th>Parent Finished BOMs</th>
                            <th class="num">Gross Need</th>
                            <th class="num">Raw ATP</th>
                            <th class="num">Order Qty (MOQ)</th>
                            <th>Ranked Vendor</th>
                            <th class="num">Est. PO Cost</th>
                        </tr>
                    </thead>
                    <tbody id="mrpRawMaterialsBody"></tbody>
                </table>
            </div>
        </div>
    </section>

    <!-- =================================================================== -->
    <!-- 5. CANONICAL HALF-SCREEN DRAWER: CREATE / EDIT REORDERING RULE      -->
    <!-- Supports Single Product/SKU OR Category / Multi-SKU Bulk Assignment  -->
    <!-- =================================================================== -->
    <div class="rms-drawer-backdrop" id="ruleDrawerBackdrop" onclick="closeRuleModal()" aria-hidden="true"></div>

    <aside class="rms-drawer-panel" id="ruleModalBackdrop" aria-labelledby="ruleModalTitle" aria-hidden="true">

        <!-- 1. Sticky Drawer Header -->
        <div class="rms-drawer-header">
            <div class="rms-drawer-head-left">
                <div class="rms-drawer-icon"><i class="ph ph-sliders-horizontal"></i></div>
                <div style="min-width: 0;">
                    <div class="rms-drawer-title-row">
                        <h2 class="rms-drawer-title" id="ruleModalTitle">Configure Reordering Rule</h2>
                        <span class="rr-mono-chip" id="drawerRuleCodeChip">NEW-RULE</span>
                        <span class="rr-badge strat-minmax" id="drawerStrategyChip">Min-Max</span>
                        <span class="rr-status-pill active" id="drawerStatusPill">Active</span>
                    </div>
                    <p class="rms-drawer-sub" id="ruleModalSubtitle">Apply par thresholds across specific SKUs or entire Product Categories in one step.</p>
                </div>
            </div>
            <div class="rms-drawer-head-actions">
                <button type="button" class="rr-btn rr-btn-danger-outline" id="btnDeleteRuleInDrawer" style="display: none; padding: 5px 10px; font-size: 0.74rem;" onclick="deleteEditingRuleFromDrawer()" title="Delete Rule">
                    <i class="ph ph-trash"></i>
                    <span>Delete</span>
                </button>
                <button type="button" class="rms-drawer-close" onclick="closeRuleModal()" title="Close Drawer (Esc)" aria-label="Close drawer">
                    <i class="ph ph-x"></i>
                </button>
            </div>
        </div>

        <!-- 2. RFQ-Style Navigation Tabs Strip -->
        <div class="rms-drawer-tabs-strip">
            <nav class="rfq-nav-tabs-bar rms-drawer-nav" aria-label="Reordering Rule Sections">
                <button type="button" class="rfq-tab-btn active" data-rr-drawer-tab="general" onclick="switchRuleDrawerTab('general')">
                    <i class="ph ph-package"></i>
                    <span>Products, Categories &amp; Strategy</span>
                    <span class="rfq-tab-count" id="drawerScopeTabCount">0 SKUs</span>
                </button>
                <button type="button" class="rfq-tab-btn" data-rr-drawer-tab="thresholds" onclick="switchRuleDrawerTab('thresholds')">
                    <i class="ph ph-chart-line-up"></i>
                    <span>Par Thresholds &amp; Order Math</span>
                </button>
                <button type="button" class="rfq-tab-btn" data-rr-drawer-tab="routing" onclick="switchRuleDrawerTab('routing')">
                    <i class="ph ph-arrows-split"></i>
                    <span>Fulfillment Route &amp; Auto-Draft</span>
                </button>
            </nav>
        </div>

        <!-- 3. Scrollable Drawer Body -->
        <form id="ruleForm" class="rms-drawer-body" novalidate onsubmit="handleRuleFormSubmit(event)">
            <input type="hidden" id="formRuleId" name="id">

            <!-- TAB 1: Products, Categories, Branch & Strategy -->
            <div class="rms-drawer-tab-pane active" id="rrDrawerPane-general">
                <div class="rms-drawer-card">
                    <div class="rms-drawer-card-head">
                        <span class="rms-drawer-card-title"><i class="ph ph-compass"></i><span>Strategy &amp; Branch Facility</span></span>
                        <span class="rms-drawer-card-badge">Master Rule Setup</span>
                    </div>
                    <div class="rms-drawer-card-body">
                        <div class="rr-form-group" style="margin-bottom: 12px;">
                            <label class="rr-form-label">Replenishment Strategy <strong style="color:#ef4444;">*</strong></label>
                            <div class="rr-strategy-cards" id="rrStrategyCards">
                                <button type="button" class="rr-select-card active" data-strat="min_max" onclick="selectRuleStrategyCard('min_max')">
                                    <div class="rr-select-card-head">
                                        <span class="rr-select-icon purple"><i class="ph ph-chart-bar"></i></span>
                                        <span class="rr-select-title">Min-Max Par</span>
                                    </div>
                                    <span class="rr-select-desc">Order up to Max when Net &le; Min</span>
                                </button>
                                <button type="button" class="rr-select-card" data-strat="commissary_push" onclick="selectRuleStrategyCard('commissary_push')">
                                    <div class="rr-select-card-head">
                                        <span class="rr-select-icon emerald"><i class="ph ph-truck"></i></span>
                                        <span class="rr-select-title">Commissary Push</span>
                                    </div>
                                    <span class="rr-select-desc">Replenish branch from Central Hub</span>
                                </button>
                                <button type="button" class="rr-select-card" data-strat="jit_back_to_back" onclick="selectRuleStrategyCard('jit_back_to_back')">
                                    <div class="rr-select-card-head">
                                        <span class="rr-select-icon amber"><i class="ph ph-lightning"></i></span>
                                        <span class="rr-select-title">JIT Demand</span>
                                    </div>
                                    <span class="rr-select-desc">Exact-MOQ demand replenishment</span>
                                </button>
                            </div>
                            <select id="formStrategy" class="rr-form-select" style="display: none;" onchange="updateRuleDrawerLivePreview()">
                                <option value="min_max">Min-Max (Order Point)</option>
                                <option value="commissary_push">Central Commissary Push</option>
                                <option value="jit_back_to_back">JIT / Demand Driven</option>
                            </select>
                        </div>

                        <div class="rr-form-grid">
                            <div class="rr-form-group">
                                <label class="rr-form-label" for="formBranchSelect">
                                    <span>Target Branch Location <strong style="color: #ef4444;">*</strong></span>
                                </label>
                                <select id="formBranchSelect" class="rr-form-select" required onchange="updateRuleDrawerLivePreview()">
                                    @foreach($branches as $b)
                                        <option value="{{ $b->branch_id }}" data-name="{{ $b->branch_name }}">{{ $b->branch_name }} ({{ $b->branch_code }})</option>
                                    @endforeach
                                </select>
                            </div>

                            <div class="rr-form-group">
                                <label class="rr-form-label" for="formTargetWarehouseSelect">
                                    <span>Receiving Warehouse Facility</span>
                                </label>
                                <select id="formTargetWarehouseSelect" class="rr-form-select" onchange="updateRuleDrawerLivePreview()">
                                    <option value="">-- Branch Default Storage --</option>
                                    @foreach($warehouses as $wh)
                                        <option value="{{ $wh->warehouse_id }}">{{ $wh->warehouse_code }} — {{ $wh->warehouse_name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Product / Category Multi-Select Card (Shown on Create) + Single SKU Edit Fallback -->
                <div class="rms-drawer-card">
                    <div class="rms-drawer-card-head">
                        <span class="rms-drawer-card-title"><i class="ph ph-tag"></i><span>Target Products &amp; Categories</span></span>
                        <span class="rms-drawer-card-badge" id="drawerSelectedSkuBadge">0 SKUs Selected</span>
                    </div>
                    <div class="rms-drawer-card-body">
                        <!-- Single SKU Select Mode (Visible when editing 1 rule, or synced automatically) -->
                        <div id="drawerSingleSkuSection" style="display: none;">
                            <div class="rr-form-group">
                                <label class="rr-form-label" for="formProductSelect">
                                    <span>Product / SKU <strong style="color: #ef4444;">*</strong></span>
                                </label>
                                <select id="formProductSelect" class="rr-form-select" onchange="handleFormProductChange(this.value)">
                                    <option value="">-- Select Product Master --</option>
                                    @foreach($items as $it)
                                        <option value="{{ $it->id }}" data-sku="{{ $it->sku }}" data-name="{{ $it->name }}" data-category="{{ $it->category }}" data-uom="{{ $it->uom }}" data-cost="{{ $it->cost_price }}" data-stock="{{ $it->current_stock }}">
                                            {{ $it->sku }} — {{ $it->name }} ({{ $it->uom }})
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                        </div>

                        <!-- Multi-SKU & Category Bulk Selection Mode (Shown when creating new rule) -->
                        <div id="drawerBulkScopeSection">
                            <div class="rr-scope-header-row">
                                <span style="font-size: 0.74rem; font-weight: 700; color: #334155;">Quick Select by Product Category (Bulk Apply):</span>
                                <div style="display: flex; gap: 6px;">
                                    <button type="button" class="rr-btn rr-btn-outline" style="padding: 3px 8px; font-size: 0.7rem;" onclick="selectAllVisibleScopeSkus()">Select All</button>
                                    <button type="button" class="rr-btn rr-btn-outline" style="padding: 3px 8px; font-size: 0.7rem;" onclick="clearScopeSelection()">Clear</button>
                                </div>
                            </div>

                            <!-- Interactive Category Chips -->
                            <div class="rr-cat-chips-wrap" id="drawerCategoryChips">
                                <!-- Populated dynamically with product counts per category -->
                            </div>

                            <!-- Searchable SKU Checklist -->
                            <div class="rr-scope-search-row">
                                <div class="rr-search-box" style="width: 100%;">
                                    <i class="ph ph-magnifying-glass"></i>
                                    <input type="text" id="drawerSkuFilterInput" class="rr-search-input" placeholder="Filter products by SKU, name, or category..." oninput="renderDrawerSkuChecklist()">
                                </div>
                            </div>

                            <div class="rr-sku-checklist" id="drawerScopeSkuChecklist">
                                <!-- Populated dynamically with checkboxes -->
                            </div>
                        </div>

                        <!-- Selected Product Lookup Chip (when single product selected) -->
                        <div class="rr-lookup-chip" id="drawerProductSummaryChip" style="display: none; margin-top: 12px;">
                            <div class="rr-lookup-chip-item"><span>SKU</span><strong id="chipProdSku" style="font-family: monospace;">—</strong></div>
                            <div class="rr-lookup-chip-item"><span>Category</span><strong id="chipProdCategory">—</strong></div>
                            <div class="rr-lookup-chip-item"><span>Base UOM</span><strong id="chipProdUom">—</strong></div>
                            <div class="rr-lookup-chip-item"><span>Unit Cost</span><strong id="chipProdCost">₱0.00</strong></div>
                            <div class="rr-lookup-chip-item"><span>Global Stock</span><strong id="chipProdStock">0</strong></div>
                        </div>

                        <div style="margin-top: 12px; padding-top: 12px; border-top: 1px solid #f1f5f9; display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap;">
                            <label class="rr-switch-card">
                                <input type="checkbox" id="formIsActive" checked onchange="updateRuleDrawerLivePreview()">
                                <div>
                                    <div class="rr-switch-title">Rule Active in Replenishment Simulator</div>
                                    <div class="rr-switch-desc">Paused rules remain saved without generating low-stock triggers.</div>
                                </div>
                            </label>
                            <button type="button" class="rr-btn rr-btn-secondary" onclick="switchRuleDrawerTab('thresholds')">
                                <span>Next: Par Thresholds</span>
                                <i class="ph ph-arrow-right"></i>
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- TAB 2: Par Thresholds & Order Math -->
            <div class="rms-drawer-tab-pane" id="rrDrawerPane-thresholds">
                <div class="rms-drawer-card">
                    <div class="rms-drawer-card-head">
                        <span class="rms-drawer-card-title"><i class="ph ph-sliders"></i><span>Min / Max Boundaries &amp; Packaging Multiples</span></span>
                        <span class="rms-drawer-card-badge">Applied to Selected Scope</span>
                    </div>
                    <div class="rms-drawer-card-body">
                        <div class="rr-form-grid">
                            <div class="rr-form-group">
                                <label class="rr-form-label" for="formMinStock">
                                    <span>Min Stock / Reorder Point <strong style="color: #ef4444;">*</strong></span>
                                </label>
                                <input type="number" step="0.01" min="0" id="formMinStock" class="rr-form-input" placeholder="e.g. 15.00" oninput="updateRuleDrawerLivePreview()">
                                <span class="rr-form-hint">Triggers replenishment when Net Available &le; Min</span>
                            </div>

                            <div class="rr-form-group">
                                <label class="rr-form-label" for="formMaxStock">
                                    <span>Max Target Par Stock <strong style="color: #ef4444;">*</strong></span>
                                </label>
                                <input type="number" step="0.01" min="0.01" id="formMaxStock" class="rr-form-input" placeholder="e.g. 50.00" oninput="updateRuleDrawerLivePreview()">
                                <span class="rr-form-hint">Must be greater than Min Stock</span>
                            </div>

                            <div class="rr-form-group">
                                <label class="rr-form-label" for="formSafetyBuffer">
                                    <span>Safety Buffer (Critical Floor)</span>
                                </label>
                                <input type="number" step="0.01" min="0" id="formSafetyBuffer" class="rr-form-input" value="0" placeholder="Auto (30% of Min)" oninput="updateRuleDrawerLivePreview()">
                                <span class="rr-form-hint">Marks item CRITICAL UNDER PAR below this floor</span>
                            </div>

                            <div class="rr-form-group">
                                <label class="rr-form-label" for="formMoq">
                                    <span>Minimum Order Qty (MOQ) <strong style="color: #ef4444;">*</strong></span>
                                </label>
                                <input type="number" step="0.01" min="1" id="formMoq" class="rr-form-input" value="1.00" oninput="updateRuleDrawerLivePreview()">
                                <span class="rr-form-hint">Rounds deficit up to crate / box / sack multiples</span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Live Math Formula Sandbox -->
                <div class="rms-drawer-card">
                    <div class="rms-drawer-card-head">
                        <span class="rms-drawer-card-title"><i class="ph ph-calculator"></i><span>Live Replenishment Formula Preview</span></span>
                        <span class="rms-drawer-card-badge" id="drawerMathBadge">Healthy / Check</span>
                    </div>
                    <div class="rms-drawer-card-body">
                        <div class="rr-math-preview-grid">
                            <div class="rr-math-box">
                                <span>Est. Branch On-Hand</span>
                                <strong id="mathEstOnHand">0</strong>
                            </div>
                            <div class="rr-math-box">
                                <span>Trigger Point (&le; Min)</span>
                                <strong id="mathTriggerAt">0</strong>
                            </div>
                            <div class="rr-math-box accent">
                                <span>Replenish to Max (MOQ)</span>
                                <strong id="mathSuggestedQty">0</strong>
                            </div>
                            <div class="rr-math-box">
                                <span>Projected Order Value</span>
                                <strong id="mathEstCost">₱0.00</strong>
                            </div>
                        </div>
                        <p class="rr-form-hint" style="margin: 10px 0 0 0;">
                            Formula: <code>Order Qty = Ceil((Max - Net Available) / MOQ) &times; MOQ</code> when <code>Net Available &le; Min Par</code>.
                        </p>
                    </div>
                </div>
            </div>

            <!-- TAB 3: Fulfillment Route & Auto-Draft -->
            <div class="rms-drawer-tab-pane" id="rrDrawerPane-routing">
                <div class="rms-drawer-card">
                    <div class="rms-drawer-card-head">
                        <span class="rms-drawer-card-title"><i class="ph ph-git-fork"></i><span>Fulfillment Source &amp; Supply Route</span></span>
                        <span class="rms-drawer-card-badge">PO or Internal Transfer</span>
                    </div>
                    <div class="rms-drawer-card-body">
                        <div class="rr-form-group" style="margin-bottom: 14px;">
                            <label class="rr-form-label">Action Fulfillment Route <strong style="color:#ef4444;">*</strong></label>
                            <div class="rr-route-cards" id="rrRouteCards">
                                <button type="button" class="rr-select-card active" data-route="purchase_order" onclick="selectRuleRouteCard('purchase_order')">
                                    <div class="rr-select-card-head">
                                        <span class="rr-select-icon blue"><i class="ph ph-shopping-cart"></i></span>
                                        <span class="rr-select-title">Purchase Order (External Vendor)</span>
                                    </div>
                                    <span class="rr-select-desc">Creates draft vendor PO with 12% VAT computation</span>
                                </button>
                                <button type="button" class="rr-select-card" data-route="internal_transfer" onclick="selectRuleRouteCard('internal_transfer')">
                                    <div class="rr-select-card-head">
                                        <span class="rr-select-icon purple"><i class="ph ph-arrows-left-right"></i></span>
                                        <span class="rr-select-title">Internal Transfer (Commissary)</span>
                                    </div>
                                    <span class="rr-select-desc">Creates draft stock transfer from central hub</span>
                                </button>
                            </div>
                            <select id="formActionRoute" class="rr-form-select" style="display: none;" onchange="handleFormRouteToggle(this.value)">
                                <option value="purchase_order">Purchase Order (External Vendor)</option>
                                <option value="internal_transfer">Internal Transfer (Central Commissary)</option>
                            </select>
                        </div>

                        <div class="rr-form-grid">
                            <div class="rr-form-group full" id="groupVendorSection">
                                <label class="rr-form-label" for="formVendorSelect">
                                    <span>Preferred Vendor Partner</span>
                                </label>
                                <select id="formVendorSelect" class="rr-form-select" onchange="updateRuleDrawerLivePreview()">
                                    <option value="">-- Direct Supply / Default Vendor --</option>
                                    @foreach($vendors as $v)
                                        <option value="{{ $v->id }}" data-name="{{ $v->legal_name }}">{{ $v->legal_name }} ({{ $v->vendor_code }})</option>
                                    @endforeach
                                </select>
                            </div>

                            <div class="rr-form-group full" id="groupCommissarySection" style="display: none;">
                                <label class="rr-form-label" for="formWarehouseSelect">
                                    <span>Source Central Commissary / Warehouse</span>
                                </label>
                                <select id="formWarehouseSelect" class="rr-form-select" onchange="updateRuleDrawerLivePreview()">
                                    @foreach($warehouses as $wh)
                                        <option value="{{ $wh->warehouse_id }}" data-name="{{ $wh->warehouse_name }}">{{ $wh->warehouse_name }} ({{ $wh->warehouse_code }})</option>
                                    @endforeach
                                </select>
                            </div>

                            <div class="rr-form-group">
                                <label class="rr-form-label" for="formLeadTime">
                                    <span>Lead Time (Days) <strong style="color:#ef4444;">*</strong></span>
                                </label>
                                <input type="number" min="0" id="formLeadTime" class="rr-form-input" value="2" oninput="updateRuleDrawerLivePreview()">
                                <span class="rr-form-hint">Days required from trigger to dock arrival</span>
                            </div>

                            <div class="rr-form-group">
                                <label class="rr-form-label" for="formNotes">Operational Notes</label>
                                <input type="text" id="formNotes" class="rr-form-input" placeholder="e.g. Keep extra weekend buffer">
                            </div>

                            <div class="rr-form-group full">
                                <label class="rr-switch-card">
                                    <input type="checkbox" id="formAutoDraft" onchange="updateRuleDrawerLivePreview()">
                                    <div>
                                        <div class="rr-switch-title">Enable Automated Batch Draft Generation</div>
                                        <div class="rr-switch-desc">Automatically queues selected items in PO / Internal Transfer replenishment runs when under par.</div>
                                    </div>
                                </label>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

        </form>

        <!-- 4. Sticky Drawer Footer -->
        <div class="rms-drawer-footer">
            <div class="rms-drawer-footer-meta">
                <span>Scope: <strong id="drawerFooterScopeSummary">0 SKUs</strong></span>
                <span>·</span>
                <span>Par: <strong id="drawerFooterParSummary">0 / 0</strong></span>
                <span>·</span>
                <span>Route: <strong id="drawerFooterRouteSummary">PO</strong></span>
            </div>
            <div class="rms-drawer-footer-actions">
                <button type="button" class="rr-btn rr-btn-secondary" onclick="closeRuleModal()">Cancel</button>
                <button type="submit" form="ruleForm" class="rr-btn rr-btn-primary" id="btnSaveRule">
                    <i class="ph ph-floppy-disk"></i>
                    <span id="btnSaveRuleLabel">Save Rule</span>
                </button>
            </div>
        </div>
    </aside>

    <!-- 6. BATCH DRAFT CONFIRMATION MODAL -->
    <div class="rr-modal-backdrop" id="batchModalBackdrop" onclick="handleBatchBackdropClick(event)">
        <div class="rr-modal-card rr-batch-modal-card" style="width: 900px; max-width: 96vw;">
            <div class="rr-modal-header">
                <div class="rr-modal-title">
                    <i class="ph ph-sparkle" style="color: var(--rr-brand);"></i>
                    <span>Generate Replenishment Drafts</span>
                </div>
                <button type="button" class="rr-modal-close-btn" onclick="closeBatchDraftModal()">
                    <i class="ph ph-x"></i>
                </button>
            </div>
            <div class="rr-modal-body">
                <div id="batchModalSummaryText" style="font-size: 0.8rem; color: #475569; line-height: 1.5;">
                    Evaluating live par level deficits...
                </div>
                <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px;margin-top:10px;padding:10px 12px;border-radius:8px;background:#f8fafc;border:1px solid #e2e8f0;">
                    <label for="batchCombineSinglePo" style="display:flex;align-items:center;gap:8px;font-size:0.8rem;font-weight:600;color:#0f172a;cursor:pointer;">
                        <input type="checkbox" id="batchCombineSinglePo" onchange="updateBatchModalSelectionSummary()">
                        <span>Combine all selected Purchase Order items into 1 single Draft PO</span>
                    </label>
                    <div id="batchCombineVendorWrap" class="is-hidden" style="display:flex;align-items:center;gap:8px;min-width:240px;">
                        <label for="batchCombineVendorSelect" style="font-size:0.75rem;font-weight:600;color:#475569;white-space:nowrap;">Consolidated PO Vendor</label>
                        <select id="batchCombineVendorSelect" class="rr-form-select" style="padding:5px 8px;font-size:0.78rem;" onchange="updateBatchModalSelectionSummary()">
                            <option value="">Use first item's preferred vendor</option>
                            @foreach($vendors as $v)
                            <option value="{{ $v->id }}">{{ $v->legal_name }} ({{ $v->vendor_code }})</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <div class="rr-table-container" style="max-height: 300px; overflow-y: auto; margin-top: 10px;">
                    <table class="rr-table">
                        <thead>
                            <tr>
                                <th style="width: 36px; text-align: center;">
                                    <input type="checkbox" id="batchSelectAll" aria-label="Select all triggered items" onchange="toggleAllBatchDraftSelections(this.checked)">
                                </th>
                                <th>Item &amp; SKU</th>
                                <th>Branch</th>
                                <th class="num">Net Avail</th>
                                <th class="num">Min</th>
                                <th class="num" style="width: 112px;">Order Qty</th>
                                <th style="width: 148px;">UOM</th>
                                <th>Route</th>
                                <th>Target Partner / Source</th>
                            </tr>
                        </thead>
                        <tbody id="batchModalTableBody">
                            <!-- Populated dynamically -->
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="rr-modal-footer">
                <button type="button" class="rr-btn rr-btn-secondary" onclick="closeBatchDraftModal()">Cancel</button>
                <button type="button" class="rr-btn rr-btn-primary" id="btnConfirmBatchDraft" onclick="executeBatchDraftGeneration()">
                    <i class="ph ph-paper-plane-tilt"></i>
                    <span>Confirm &amp; Create Drafts</span>
                </button>
            </div>
        </div>
    </div>

    <!-- Phase 9 Modal: Add / Update Vendor Price List -->
    <div id="vplModal" class="is-hidden" role="dialog" aria-modal="true" aria-labelledby="vplModalTitle" style="position:fixed;inset:0;background:rgba(15,23,42,0.55);z-index:10050;display:flex;align-items:center;justify-content:center;padding:16px;">
        <div class="hr-card" style="width:100%;max-width:540px;padding:20px;max-height:90vh;overflow-y:auto;">
            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px;">
                <h3 id="vplModalTitle" style="margin:0;font-size:1rem;font-weight:700;">Configure Multi-Vendor Price List</h3>
                <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" id="btnCloseVplModal" aria-label="Close vendor price list modal">
                    <i class="ph ph-x" aria-hidden="true"></i>
                </button>
            </div>
            <div style="display:grid;gap:12px;">
                <div>
                    <label for="vplItemId" style="display:block;font-size:0.78rem;font-weight:600;margin-bottom:4px;">Inventory Item</label>
                    <select id="vplItemId" class="hr-input" aria-label="Vendor Price List Item"></select>
                </div>
                <div>
                    <label for="vplVendorId" style="display:block;font-size:0.78rem;font-weight:600;margin-bottom:4px;">Supplier</label>
                    <select id="vplVendorId" class="hr-input" aria-label="Vendor Price List Supplier"></select>
                </div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                    <div>
                        <label for="vplRankInput" style="display:block;font-size:0.78rem;font-weight:600;margin-bottom:4px;">Vendor Rank Priority</label>
                        <input type="number" min="1" max="20" id="vplRankInput" class="hr-input" aria-label="Vendor Rank Priority" value="1">
                    </div>
                    <div>
                        <label for="vplUnitPriceInput" style="display:block;font-size:0.78rem;font-weight:600;margin-bottom:4px;">Base Unit Price</label>
                        <input type="number" step="0.01" min="0.01" id="vplUnitPriceInput" class="hr-input" aria-label="Base Unit Price" placeholder="0.00">
                    </div>
                </div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                    <div>
                        <label for="vplMoqInput" style="display:block;font-size:0.78rem;font-weight:600;margin-bottom:4px;">MOQ</label>
                        <input type="number" step="1" min="1" id="vplMoqInput" class="hr-input" aria-label="Minimum Order Quantity" value="1">
                    </div>
                    <div>
                        <label for="vplLeadDaysInput" style="display:block;font-size:0.78rem;font-weight:600;margin-bottom:4px;">Lead Time (Days)</label>
                        <input type="number" min="1" max="365" id="vplLeadDaysInput" class="hr-input" aria-label="Supplier Lead Time Days" value="3">
                    </div>
                </div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                    <div>
                        <label for="vplLeadStdInput" style="display:block;font-size:0.78rem;font-weight:600;margin-bottom:4px;">Lead Time Std Dev (Days)</label>
                        <input type="number" step="0.1" min="0" id="vplLeadStdInput" class="hr-input" aria-label="Lead Time Std Dev Days" value="0.5">
                    </div>
                    <div>
                        <label for="vplTierMinQty" style="display:block;font-size:0.78rem;font-weight:600;margin-bottom:4px;">Volume Tier Min Qty</label>
                        <input type="number" step="1" min="0" id="vplTierMinQty" class="hr-input" aria-label="Volume Tier Minimum Qty" placeholder="e.g. 50">
                    </div>
                </div>
                <div>
                    <label for="vplTierPrice" style="display:block;font-size:0.78rem;font-weight:600;margin-bottom:4px;">Volume Tier Discount Unit Price</label>
                    <input type="number" step="0.01" min="0" id="vplTierPrice" class="hr-input" aria-label="Volume Tier Discount Unit Price" placeholder="Optional discounted unit price">
                </div>
            </div>
            <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:16px;">
                <button type="button" class="hr-btn hr-btn-secondary" id="btnCancelVplModal">Cancel</button>
                <button type="button" class="hr-btn hr-btn-primary" id="btnConfirmSaveVpl">Save Price List</button>
            </div>
        </div>
    </div>

</div>
@endsection
