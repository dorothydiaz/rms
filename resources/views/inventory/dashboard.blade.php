@extends('layouts.app')

@section('title', 'Inventory Command Center & Financial Reports - Restaurant Management System')

@push('styles')
    @vite('resources/css/modules/inventory-dashboard.css')
@endpush

@push('blade-data')
<script>
    window.InventoryDashboardConfig = Object.freeze({
        routes: {
            executiveDashboard: @json(route('inventory.api.dashboard.executive')),
            stockCard: @json(route('inventory.api.reports.stock-card')),
            pointInTime: @json(route('inventory.api.reports.point-in-time')),
            agingDeadStock: @json(route('inventory.api.reports.aging-dead-stock')),
        },
        data: {
            initialDashboard: @json($initialDashboard ?? []),
            items: @json($items ?? []),
            categories: @json($categories ?? []),
        }
    });
</script>
@endpush

@push('scripts')
    @vite('resources/js/modules/inventory-dashboard.js')
@endpush

@section('content')
<div class="inv-dash-workspace" id="invDashRoot">
    <div class="hr-parent-header">
        <div class="hr-parent-title-row">
            <div>
                <h1 class="hr-parent-title">
                    <i class="ph ph-chart-line-up" aria-hidden="true"></i>
                    <span>Inventory Command Center &amp; Valuation Reports</span>
                </h1>
                <p class="hr-parent-subtitle">Executive stock KPIs, operational bottlenecks, chronological Stock Cards, Historical Point-in-Time Valuation vs. GL Balance Sheet, and Aging / Dead Stock analysis.</p>
            </div>
            <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
                <label for="dashPeriodSelect" style="font-size:0.8rem;font-weight:600;color:var(--text-secondary,#475569);">Turnover Window</label>
                <select id="dashPeriodSelect" class="hr-input" aria-label="Turnover Window Days" style="width:auto;">
                    <option value="30" selected>Last 30 Days</option>
                    <option value="90">Last 90 Days</option>
                    <option value="365">Last 365 Days</option>
                </select>
                <button type="button" class="hr-btn hr-btn-primary" id="btnSyncDashboard">
                    <i class="ph ph-arrows-clockwise" aria-hidden="true"></i> Refresh Live KPIs
                </button>
            </div>
        </div>
    </div>

    <nav class="hr-tabs-wrapper tabs-wrapper" aria-label="Dashboard and Financial Valuation Reports">
        <button type="button" class="tab-btn active" id="btnTabExecOverview" onclick="switchDashTab('tab-exec-overview')">
            <i class="ph ph-gauge" aria-hidden="true"></i> Executive Overview &amp; Action Board
        </button>
        <button type="button" class="tab-btn" id="btnTabStockCard" onclick="switchDashTab('tab-stock-card')">
            <i class="ph ph-receipt" aria-hidden="true"></i> Stock Card Ledger
        </button>
        <button type="button" class="tab-btn" id="btnTabPointInTime" onclick="switchDashTab('tab-point-in-time')">
            <i class="ph ph-clock-counter-clockwise" aria-hidden="true"></i> Point-in-Time Valuation &amp; GL
        </button>
        <button type="button" class="tab-btn" id="btnTabAgingStock" onclick="switchDashTab('tab-aging-dead-stock')">
            <i class="ph ph-hourglass-low" aria-hidden="true"></i> Aging &amp; Dead Stock
        </button>
    </nav>

    <!-- TAB 1: EXECUTIVE OVERVIEW & ACTION BOARD -->
    <section class="inv-dash-tab active" id="tab-exec-overview" aria-labelledby="btnTabExecOverview">
        <div class="inv-dash-kpis">
            <div class="inv-dash-kpi-card">
                <span class="inv-dash-kpi-label">Real-Time Stock Valuation</span>
                <span class="inv-dash-kpi-val" id="kpiTotalValuation">₱0.00</span>
                <span class="inv-dash-kpi-sub" id="kpiValuationSub">0 units across 0 SKUs</span>
            </div>
            <div class="inv-dash-kpi-card">
                <span class="inv-dash-kpi-label">Inventory Turnover Ratio</span>
                <span class="inv-dash-kpi-val" id="kpiTurnoverRatio">0.00x</span>
                <span class="inv-dash-kpi-sub" id="kpiTurnoverSub">Annualized 0.00x</span>
            </div>
            <div class="inv-dash-kpi-card">
                <span class="inv-dash-kpi-label">Low / Out-of-Stock Alerts</span>
                <span class="inv-dash-kpi-val" id="kpiLowStockCount">0</span>
                <span class="inv-dash-kpi-sub" id="kpiOutStockSub">0 out-of-stock</span>
            </div>
            <div class="inv-dash-kpi-card">
                <span class="inv-dash-kpi-label">Expiring Lots (≤30d FEFO)</span>
                <span class="inv-dash-kpi-val" id="kpiExpiringCount">0</span>
                <span class="inv-dash-kpi-sub" id="kpiQuarantineSub">Quarantine 0.00 | In-Transit 0.00</span>
            </div>
        </div>

        <div class="inv-dash-board-grid">
            <div class="hr-card" style="padding:16px;">
                <h2 style="margin:0 0 10px;font-size:0.96rem;font-weight:700;">Out-of-Stock &amp; Low-Stock Alerts</h2>
                <div style="overflow-x:auto;">
                    <table class="po-table" style="width:100%;">
                        <thead>
                            <tr>
                                <th>SKU / Item</th>
                                <th class="inv-num">Available</th>
                                <th class="inv-num">Min Par</th>
                                <th>Severity</th>
                            </tr>
                        </thead>
                        <tbody id="dashLowStockBody"></tbody>
                    </table>
                </div>
            </div>

            <div class="hr-card" style="padding:16px;">
                <h2 style="margin:0 0 10px;font-size:0.96rem;font-weight:700;">Expiring Stock Widget (FEFO)</h2>
                <div style="overflow-x:auto;">
                    <table class="po-table" style="width:100%;">
                        <thead>
                            <tr>
                                <th>SKU / Item</th>
                                <th>Lot / Batch</th>
                                <th>Expiry Date</th>
                                <th>Risk</th>
                            </tr>
                        </thead>
                        <tbody id="dashExpiringLotsBody"></tbody>
                    </table>
                </div>
            </div>

            <div class="hr-card" style="padding:16px;">
                <h2 style="margin:0 0 10px;font-size:0.96rem;font-weight:700;">Pending Supplier Receipts (PO Pipeline)</h2>
                <div style="overflow-x:auto;">
                    <table class="po-table" style="width:100%;">
                        <thead>
                            <tr>
                                <th>PO #</th>
                                <th>Supplier</th>
                                <th>ETA</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody id="dashPendingReceiptsBody"></tbody>
                    </table>
                </div>
            </div>

            <div class="hr-card" style="padding:16px;">
                <h2 style="margin:0 0 10px;font-size:0.96rem;font-weight:700;">Pending Shipments &amp; Branch Transfers</h2>
                <div style="overflow-x:auto;">
                    <table class="po-table" style="width:100%;">
                        <thead>
                            <tr>
                                <th>Document #</th>
                                <th>Destination / Route</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody id="dashPendingMovementsBody"></tbody>
                    </table>
                </div>
            </div>
        </div>
    </section>

    <!-- TAB 2: STOCK CARD / LEDGER REPORT -->
    <section class="inv-dash-tab is-hidden" id="tab-stock-card" aria-labelledby="btnTabStockCard">
        <div class="hr-card" style="padding:18px;">
            <div class="inv-dash-filter-row">
                <div class="inv-dash-filter-field" style="min-width:240px;flex:1;">
                    <label for="scItemId">Item / SKU</label>
                    <select id="scItemId" class="hr-input" aria-label="Stock Card Item">
                        @foreach($items ?? [] as $it)
                            <option value="{{ $it->id }}">[{{ $it->sku }}] {{ $it->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="inv-dash-filter-field">
                    <label for="scFromDate">From Date</label>
                    <input type="date" id="scFromDate" class="hr-input" aria-label="Stock Card From Date">
                </div>
                <div class="inv-dash-filter-field">
                    <label for="scToDate">To Date</label>
                    <input type="date" id="scToDate" class="hr-input" aria-label="Stock Card To Date">
                </div>
                <button type="button" class="hr-btn hr-btn-primary" id="btnRunStockCard">Generate Stock Card</button>
                <button type="button" class="hr-btn hr-btn-secondary" id="btnExportStockCardCsv">Export CSV</button>
            </div>

            <div id="scSummaryBar" class="inv-dash-recon-banner">Select an item and click Generate Stock Card to view chronological running quantity and financial balance.</div>

            <div style="overflow-x:auto;">
                <table class="po-table" style="width:100%;">
                    <thead>
                        <tr>
                            <th>Timestamp</th>
                            <th>Reference / Type</th>
                            <th>Location</th>
                            <th>User</th>
                            <th class="inv-num">Qty In</th>
                            <th class="inv-num">Qty Out</th>
                            <th class="inv-num">Unit Cost</th>
                            <th class="inv-num">Running Qty</th>
                            <th class="inv-num">Running Value</th>
                        </tr>
                    </thead>
                    <tbody id="scEntriesBody"></tbody>
                </table>
            </div>
        </div>
    </section>

    <!-- TAB 3: HISTORICAL POINT-IN-TIME VALUATION & GL RECONCILIATION -->
    <section class="inv-dash-tab is-hidden" id="tab-point-in-time" aria-labelledby="btnTabPointInTime">
        <div class="hr-card" style="padding:18px;">
            <div class="inv-dash-filter-row">
                <div class="inv-dash-filter-field">
                    <label for="pitAsOfInput">Cutoff Date</label>
                    <input type="date" id="pitAsOfInput" class="hr-input" aria-label="Point in Time Cutoff Date" value="{{ now()->toDateString() }}">
                </div>
                <div class="inv-dash-filter-field">
                    <label for="pitCategorySelect">Category Filter</label>
                    <select id="pitCategorySelect" class="hr-input" aria-label="Point in Time Category Filter">
                        <option value="ALL">All Categories</option>
                        @foreach($categories ?? [] as $cat)
                            <option value="{{ $cat }}">{{ $cat }}</option>
                        @endforeach
                    </select>
                </div>
                <button type="button" class="hr-btn hr-btn-primary" id="btnRunPitValuation">Reconstruct Historical Valuation</button>
                <button type="button" class="hr-btn hr-btn-secondary" id="btnExportPitCsv">Export CSV</button>
            </div>

            <div id="pitReconBanner" class="inv-dash-recon-banner">Reconstruct inventory valuation at any past date and reconcile directly against the General Ledger Inventory Asset account.</div>

            <div style="overflow-x:auto;">
                <table class="po-table" style="width:100%;">
                    <thead>
                        <tr>
                            <th>SKU / Item</th>
                            <th>Category</th>
                            <th class="inv-num">Qty On Hand</th>
                            <th class="inv-num">Effective Cost</th>
                            <th class="inv-num">Historical Valuation</th>
                        </tr>
                    </thead>
                    <tbody id="pitRowsBody"></tbody>
                </table>
            </div>
        </div>
    </section>

    <!-- TAB 4: INVENTORY AGING & DEAD STOCK REPORT -->
    <section class="inv-dash-tab is-hidden" id="tab-aging-dead-stock" aria-labelledby="btnTabAgingStock">
        <div class="hr-card" style="padding:18px;">
            <div class="inv-dash-filter-row">
                <div class="inv-dash-filter-field">
                    <label for="agingAsOfInput">Analysis Date</label>
                    <input type="date" id="agingAsOfInput" class="hr-input" aria-label="Aging Analysis Date" value="{{ now()->toDateString() }}">
                </div>
                <div class="inv-dash-filter-field">
                    <label for="agingCategorySelect">Category Filter</label>
                    <select id="agingCategorySelect" class="hr-input" aria-label="Aging Category Filter">
                        <option value="ALL">All Categories</option>
                        @foreach($categories ?? [] as $cat)
                            <option value="{{ $cat }}">{{ $cat }}</option>
                        @endforeach
                    </select>
                </div>
                <button type="button" class="hr-btn hr-btn-primary" id="btnRunAgingReport">Analyze Aging &amp; Dead Stock</button>
                <button type="button" class="hr-btn hr-btn-secondary" id="btnExportAgingCsv">Export CSV</button>
            </div>

            <div id="agingBucketsGrid" class="inv-dash-buckets"></div>

            <div style="overflow-x:auto;">
                <table class="po-table" style="width:100%;">
                    <thead>
                        <tr>
                            <th>SKU / Item</th>
                            <th>Category</th>
                            <th class="inv-num">On-Hand Qty</th>
                            <th class="inv-num">Tied-Up Valuation</th>
                            <th class="inv-num">Days Idle</th>
                            <th>Aging Bucket</th>
                        </tr>
                    </thead>
                    <tbody id="agingRowsBody"></tbody>
                </table>
            </div>
        </div>
    </section>
</div>
@endsection
