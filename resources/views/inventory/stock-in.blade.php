@extends('layouts.app')

@section('title', 'Stock In / Receiving (GRN) - Inventory Operations')

@push('styles')
    @vite('resources/css/modules/stock-in.css')
@endpush

@push('blade-data')
<script>
    window.StockInConfig = Object.freeze({
        routes: {
            stockInData: @json(route('inventory.api.stock-in-data')),
            receiveStock: @json(route('inventory.api.receive-stock')),
            purchaseOrders: @json(route('purchase.purchase-orders')),
            warehousesPage: @json(route('inventory.warehouses')),
            movementFlowsPage: @json(route('inventory.movement-flows')),
            saveGrnDraft: @json(route('inventory.api.stock-in.save-draft')),
            postGrnDraft: @json(route('inventory.api.stock-in.post', ['id' => '__ID__'])),
            cancelGrnDraft: @json(route('inventory.api.stock-in.cancel', ['id' => '__ID__'])),
            reverseGrn: @json(route('inventory.api.stock-in.reverse', ['id' => '__ID__'])),
            matchBoard: @json(route('inventory.api.stock-in.match-board')),
            threeWayMatch: @json(route('inventory.api.stock-in.three-way-match', ['id' => '__ID__'])),
            landedCostsIndex: @json(route('inventory.api.landed-costs.index')),
            allocateLandedCost: @json(route('inventory.api.landed-costs.allocate')),
            reverseLandedCost: @json(route('inventory.api.landed-costs.reverse', ['id' => '__ID__'])),
            putawayRulesIndex: @json(route('inventory.api.putaway-rules.index')),
            savePutawayRule: @json(route('inventory.api.putaway-rules.save')),
            deletePutawayRule: @json(route('inventory.api.putaway-rules.delete', ['id' => '__ID__'])),
        },
        company: {
            name: @json($companyName ?? config('app.name', 'RMS')),
        },
        user: {
            name: @json(auth()->user()->name ?? 'Warehouse Logistics Supervisor'),
            email: @json(auth()->user()->email ?? 'warehouse@rms.ph'),
        },
        data: {
            initialPurchaseOrders: @json($initialPurchaseOrders ?? []),
            initialVendors: @json($initialVendors ?? []),
            initialProducts: @json($initialProducts ?? []),
            initialReceipts: @json($initialReceipts ?? []),
            initialWarehouses: @json($initialWarehouses ?? []),
            initialStorageAreas: @json($initialStorageAreas ?? []),
            initialMovementTypes: @json($initialMovementTypes ?? []),
            initialPutawayRules: @json($initialPutawayRules ?? []),
            initialLandedCostVouchers: @json($initialLandedCostVouchers ?? []),
            initialMatchBoard: @json($initialMatchBoard ?? []),
            initialWarehouseBins: @json($initialWarehouseBins ?? []),
            csrfToken: @json(csrf_token()),
        }
    });
</script>
@endpush

@push('scripts')
    @vite('resources/js/modules/stock-in.js')
    @vite('resources/js/modules/stock-in-phase5.js')
@endpush

@section('content')
<div class="rfq-workspace-container" id="grnAppRoot">

    <!-- Global Pessimistic UI Locking Spinner Overlay -->
    <div class="rfq-lock-overlay" id="grnGlobalLockOverlay" style="display: none;" aria-hidden="true">
        <div class="rfq-spinner"></div>
        <div style="font-weight: 700; font-size: 1.05rem;" id="grnLockMessage">Processing Intake & Ledger Commit...</div>
        <div style="font-size: 0.82rem; opacity: 0.8;">Applying atomic database locks to update PO fulfillment & write immutable stock ledger</div>
    </div>

    <!-- Toast Notifications Root -->
    <div class="rfq-toast-container" id="grnToastContainer"></div>

    <!-- 1. Page Header — HR-Style Flat Title Row (No Box Ribbon Container) -->
    <div class="hr-parent-header">
        <div class="hr-parent-title-row">
            <div>
                <h1 class="hr-parent-title">
                    <i class="ph ph-tray-arrow-down"></i>
                    <span>Stock In / Receiving (GRN)</span>
                </h1>
                <p class="hr-parent-subtitle">Purchase Order Intake, Barcode Verification, Backlog Tracking & Physical Putaway</p>
            </div>
            <div class="hr-page-actions">
                <a href="{{ route('inventory.stocks-overview') }}" class="hr-btn hr-btn-secondary" title="View Stocks Overview">
                    <i class="ph ph-squares-four"></i>
                    <span>Stocks Overview</span>
                </a>
                <a href="{{ route('inventory.product-categories') }}" class="hr-btn hr-btn-secondary" title="View Item Master Catalog">
                    <i class="ph ph-folder-simple"></i>
                    <span>Item Master</span>
                </a>
                <a href="{{ route('purchase.purchase-orders') }}" class="hr-btn hr-btn-secondary" title="View Purchase Orders Directory">
                    <i class="ph ph-receipt"></i>
                    <span>Purchase Orders</span>
                </a>
                <button type="button" class="hr-btn hr-btn-primary" onclick="startDirectBypassIntake()" title="Receive Direct Inbound Spot Stock without a PO">
                    <i class="ph ph-plus-circle"></i>
                    <span>Direct Inbound</span>
                </button>
            </div>
        </div>
    </div>

    <!-- 2. Segmented Nav Tabs Bar (RFQ Design System) -->
    <nav class="rfq-nav-tabs-bar" id="grnTabsBar">
        <button type="button" class="rfq-tab-btn active" id="tabBtnOrdersQueue" onclick="switchGrnMode('queue')">
            <i class="ph ph-list-dashes"></i>
            <span>Incoming Orders Queue</span>
            <span class="rfq-tab-count" id="badgeQueueCount">0</span>
        </button>
        <button type="button" class="rfq-tab-btn" id="tabBtnIntakeBuilder" onclick="switchGrnMode('builder')">
            <i class="ph ph-barcode"></i>
            <span id="tabBuilderTitle">Stock Intake Sheet (GRN)</span>
            <span class="rfq-tab-badge" id="badgeIntakeStatus">New Intake</span>
        </button>
        <button type="button" class="rfq-tab-btn" id="tabBtnGrnRegister" onclick="switchGrnMode('grn_register')">
            <i class="ph ph-check-square-offset" aria-hidden="true"></i>
            <span>Posted GRNs &amp; 3-Way Match</span>
            <span class="rfq-tab-count" id="badgeGrnRegisterCount">{{ count($initialMatchBoard ?? []) }}</span>
        </button>
        <button type="button" class="rfq-tab-btn" id="tabBtnLandedCosts" onclick="switchGrnMode('landed_costs')">
            <i class="ph ph-truck" aria-hidden="true"></i>
            <span>Landed Cost Allocation</span>
        </button>
        <button type="button" class="rfq-tab-btn" id="tabBtnPutawayRules" onclick="switchGrnMode('putaway_rules')">
            <i class="ph ph-map-pin-line" aria-hidden="true"></i>
            <span>Putaway Rules</span>
        </button>
    </nav>

    <!-- =====================================================================
         TAB 1: INCOMING ORDERS QUEUE (PO TRACKER & BACKLOG MONITOR)
         ===================================================================== -->
    <div class="rfq-tab-pane active" id="panelOrdersQueue">
        <!-- KPI Metrics Grid (Uniform Border & Styling across all 4 Cards) -->
        <div class="rfq-kpi-grid">
            <div class="rfq-kpi-card" data-kpi-filter="READY" onclick="filterQueueByStatus('READY')">
                <div class="rfq-kpi-header">
                    <span class="rfq-kpi-label">Pending Intake Orders</span>
                    <div class="rfq-kpi-icon purple"><i class="ph ph-clock-countdown"></i></div>
                </div>
                <div class="rfq-kpi-val" id="grnKpiPendingOrders">0 Ready</div>
                <div class="rfq-kpi-sub">Approved POs ready for dock intake</div>
            </div>

            <div class="rfq-kpi-card" data-kpi-filter="FULFILLED" onclick="filterQueueByStatus('FULFILLED')">
                <div class="rfq-kpi-header">
                    <span class="rfq-kpi-label">Units Received Today</span>
                    <div class="rfq-kpi-icon emerald"><i class="ph ph-check-circle"></i></div>
                </div>
                <div class="rfq-kpi-val" id="grnKpiUnitsToday">0.00</div>
                <div class="rfq-kpi-sub">Total physical units verified at dock</div>
            </div>

            <div class="rfq-kpi-card" data-kpi-filter="PARTIAL" onclick="filterQueueByStatus('PARTIAL')">
                <div class="rfq-kpi-header">
                    <span class="rfq-kpi-label">Active Backorders</span>
                    <div class="rfq-kpi-icon awaiting"><i class="ph ph-arrows-split"></i></div>
                </div>
                <div class="rfq-kpi-val" id="grnKpiActiveBackorders">0 Orders</div>
                <div class="rfq-kpi-sub">Partially delivered POs with pending balances</div>
            </div>

            <div class="rfq-kpi-card" data-kpi-filter="ALL" onclick="filterQueueByStatus('ALL')">
                <div class="rfq-kpi-header">
                    <span class="rfq-kpi-label">Receiving Facilities</span>
                    <div class="rfq-kpi-icon draft"><i class="ph ph-warehouse"></i></div>
                </div>
                <div class="rfq-kpi-val" id="grnKpiHubsCount">3 Facilities</div>
                <div class="rfq-kpi-sub" id="grnKpiHubsList">WH-MAIN · WH-COLD · WH-BGC</div>
            </div>
        </div>

        <!-- RFQ Panel Card for Incoming Orders Table -->
        <div class="rfq-panel-card" style="overflow: visible;">
            <!-- Clean Filter & Search Toolbar: Inbound Status Pills + Search + Active Column Filter Chips -->
            <div class="rfq-items-toolbar grn-queue-toolbar">
                <div class="rfq-toolbar-left grn-queue-toolbar-left">
                    <div class="grn-queue-search-wrap">
                        <i class="ph ph-magnifying-glass" style="position: absolute; left: 10px; top: 50%; transform: translateY(-50%); color: #94a3b8; font-size: 14px;"></i>
                        <input type="text" class="rfq-input" id="queueSearchInput" aria-label="Search incoming orders queue" placeholder="Search PO #, vendor partner, warehouse, or SKU... (/)" oninput="onQueueSearchInput(this.value)">
                    </div>

                    <div class="grn-queue-status-pills is-inline" role="group" aria-label="Inbound status filter">
                        <button type="button" class="grn-status-pill-btn is-active" data-queue-status-pill="ALL" onclick="filterQueueByStatus('ALL')">
                            <span>All</span>
                            <span class="grn-pill-counter" id="pillCountAll">0</span>
                        </button>
                        <button type="button" class="grn-status-pill-btn" data-queue-status-pill="READY" onclick="filterQueueByStatus('READY')">
                            <span>To Receive</span>
                            <span class="grn-pill-counter" id="pillCountReady">0</span>
                        </button>
                        <button type="button" class="grn-status-pill-btn" data-queue-status-pill="PARTIAL" onclick="filterQueueByStatus('PARTIAL')">
                            <span>Partial</span>
                            <span class="grn-pill-counter" id="pillCountPartial">0</span>
                        </button>
                        <button type="button" class="grn-status-pill-btn" data-queue-status-pill="FULFILLED" onclick="filterQueueByStatus('FULFILLED')">
                            <span>Completed</span>
                            <span class="grn-pill-counter" id="pillCountFulfilled">0</span>
                        </button>
                    </div>

                    <div id="queueActiveFilterChips" class="grn-active-filter-chips"></div>
                </div>

                <div class="rfq-toolbar-right grn-queue-toolbar-right">
                    <button type="button" class="hr-btn hr-btn-primary hr-btn-sm" onclick="startDirectBypassIntake()" style="padding: 5px 12px; font-size: 12px; border-radius: 8px;">
                        <i class="ph ph-plus-circle"></i>
                        <span>Direct Inbound</span>
                    </button>
                </div>
            </div>

            <!-- RFQ Responsive Table with Sortable Headers, Header Filters & Gear Settings Button -->
            <div class="rfq-table-responsive" style="position: relative; overflow-x: auto;">
                <table class="rfq-table" id="queueTable" data-rms-custom-sort="1">
                    <colgroup id="queueColgroup"></colgroup>
                    <thead id="queueTableThead">
                        <tr id="queueTableTheadRow">
                            <!-- Rendered dynamically by renderQueueTableHeader() with rfq-th-settings-btn gear icon -->
                        </tr>
                    </thead>
                    <tbody id="queueTableBody">
                        <!-- Populated dynamically via JS -->
                    </tbody>
                </table>
            </div>

            <!-- Floating Settings Dropdown Menu Anchored to End Column Settings Gear (Viewport-clamped outside table scroll container) -->
            <div id="queueTableSettingsDropdown" class="rfq-table-settings-dropdown grn-queue-settings-popover" style="display: none;" onclick="event.stopPropagation()">
                <div class="rfq-settings-dropdown-header">
                    <div class="rfq-settings-title-row">
                        <div class="rfq-settings-title">
                            <i class="ph ph-gear-six"></i>
                            <span>Table Columns & Sequence</span>
                        </div>
                        <span class="rfq-col-badge-default" id="queueColActiveCounter">12 of 15 visible</span>
                    </div>
                    <div class="rfq-settings-links-row">
                        <button type="button" class="rfq-settings-link-btn" onclick="resetQueueColumnDefaults()">Reset to Default</button>
                        <button type="button" class="rfq-settings-link-btn" onclick="showAllQueueColumns()">Select All</button>
                        <button type="button" class="rfq-settings-link-btn" onclick="resetQueueColumnWidths()">Reset Widths</button>
                    </div>
                    <input type="text" class="rfq-settings-search-input" id="queueColSearchInput" placeholder="Filter columns..." oninput="handleQueueColSearch(this.value)">
                </div>
                <div class="rfq-settings-col-list" id="queueColCheckboxesList">
                    <!-- Populated dynamically with draggable items -->
                </div>
            </div>

            <!-- Column Header Filter Popover (Receiving Hubs & Inbound Status) -->
            <div id="queueColFilterPopover" class="rfq-table-settings-dropdown grn-col-filter-popover is-hidden" role="dialog" aria-label="Filter queue column"></div>

            <!-- RFQ Pagination Bar -->
            <div class="rfq-pagination-bar" id="queuePaginationBar" style="display: flex; align-items: center; justify-content: space-between; padding: 8px 16px; border-top: 1px solid #f1f5f9; background: rgba(248, 250, 252, 0.65); flex-wrap: wrap; gap: 10px;">
                <div style="font-size: 12px; color: #64748b;" id="queuePaginationInfo">
                    Showing <strong id="queueCountVisible" style="color: #0f172a;">0</strong> of <strong id="queueCountTotal" style="color: #0f172a;">0</strong> incoming purchase orders
                </div>
                <div style="font-size: 11.5px; color: #64748b; display: flex; align-items: center; gap: 6px;">
                    <i class="ph ph-info" style="color: #9333ea;"></i>
                    <span>Click any PO Reference or <strong>Receive Intake</strong> to open in the Phase 3 Stock Intake Sheet</span>
                </div>
            </div>
        </div>
    </div>

    <!-- =====================================================================
         TAB 2: STOCK INTAKE SHEET (GRN) — PURCHASE ORDER BUILDER (PHASE 3) LAYOUT
         (Stock-Focused Physical Intake: Cost & Amount Hidden in Gear Menu by Default)
         ===================================================================== -->
    <div class="po-tab-pane rfq-tab-pane grn-builder" id="panelIntakeBuilder" style="display: none;">

        <!-- ZONE 1: Top Action Bar + Right-Aligned 12.5% Chevron Pipeline -->
        <div class="po-lifecycle-bar-container rfq-lifecycle-bar-container stage-theme-issued grn-zone1" id="grnLifecycleStepperWrap">
            <div class="grn-zone1-actions" role="toolbar" aria-label="Receiving stage actions">
                <input type="file" id="grnProofFileInput" accept="image/*,.pdf" multiple hidden onchange="onGrnProofAttached(this)">
                <button type="button" class="grn-top-action-btn is-neutral" id="btnGrnAttachProof" onclick="document.getElementById('grnProofFileInput')?.click()" title="Attach delivery slip or inspection photo proof">
                    <i class="ph ph-paperclip" aria-hidden="true"></i>
                    <span class="grn-top-btn-sep" aria-hidden="true"></span>
                    <span id="btnGrnAttachProofLabel">Attach Proof</span>
                </button>

                <button type="button" class="grn-top-action-btn is-neutral" id="btnFooterSaveDraft" onclick="handleGrnSecondaryAction()" title="Save current intake sheet as a local draft">
                    <i class="ph ph-floppy-disk" aria-hidden="true"></i>
                    <span class="grn-top-btn-sep" aria-hidden="true"></span>
                    <span id="btnFooterSaveDraftLabel">Save Draft</span>
                </button>

                <button type="button" class="grn-top-action-btn is-danger" id="btnRejectReturnGrn" onclick="handleGrnRejectOrReturn()" title="Reject / Return delivery or move to quarantine">
                    <i class="ph ph-warning" aria-hidden="true"></i>
                    <span class="grn-top-btn-sep" aria-hidden="true"></span>
                    <span>Reject / Return</span>
                </button>

                <button type="button" class="grn-top-action-btn is-primary" id="btnConfirmIntake" onclick="handleGrnPrimaryStepAction()" title="Confirm current step &amp; proceed (F10)">
                    <span class="grn-top-btn-check" aria-hidden="true"><i class="ph-bold ph-check"></i></span>
                    <span class="grn-top-btn-sep" aria-hidden="true"></span>
                    <span id="btnConfirmIntakeLabel">Confirm Dock Receipt →</span>
                </button>
            </div>

            <!-- Hidden compatibility status chips -->
            <div hidden aria-hidden="true">
                <span id="grnStatusChip" data-state="draft"><span id="grnStatusChipText">Draft · Not Posted</span></span>
                <span id="grnDraftIndicator"><span id="grnDraftIndicatorText">Draft saved</span></span>
            </div>

            <!-- Receiving -> (QC if route has inspection) -> Storage -> Status; rendered by renderGrnChevronPipeline() -->
            <div class="po-chevron-pipeline rfq-chevron-pipeline" id="grnLifecycleProgressBar" role="list" aria-label="Inbound route stages"></div>
            <div class="grn-chevron-tooltip" id="grnChevronTooltip" role="tooltip" hidden></div>
        </div>

        <!-- LIVE STAGE STOCK-MOVEMENT SIMULATION BANNER (Triggered on every stage transition) -->
        <div class="grn-stage-transit-banner" id="grnStageTransitBanner" role="status" aria-live="polite" hidden>
            <div class="grn-transit-node is-source">
                <span class="grn-transit-node-icon"><i class="ph ph-storefront" aria-hidden="true"></i></span>
                <div class="grn-transit-node-text">
                    <span class="grn-transit-node-kicker">FROM STAGE</span>
                    <strong id="grnTransitFromLabel">Vendor / Receiving</strong>
                </div>
            </div>

            <div class="grn-transit-track-wrap">
                <div class="grn-transit-track">
                    <div class="grn-transit-fill"></div>
                    <div class="grn-transit-shuttle">
                        <i class="ph-fill ph-package" aria-hidden="true"></i>
                        <span id="grnTransitUnitsBadge">0.00 Units</span>
                    </div>
                </div>
                <span class="grn-transit-stage-chip" id="grnTransitStageChip">Stage 1 → Stage 2</span>
            </div>

            <div class="grn-transit-node is-dest">
                <span class="grn-transit-node-icon"><i class="ph ph-warehouse" aria-hidden="true"></i></span>
                <div class="grn-transit-node-text">
                    <span class="grn-transit-node-kicker">MOVING TO</span>
                    <strong id="grnTransitToLabel">Quality Check</strong>
                </div>
            </div>
        </div>

        <!-- BACKORDER STAGE PIPELINE BANNER (Routes unshipped balance Vendor -> Receipt -> QC -> Stocks) -->
        <div class="grn-backorder-stage-banner" id="grnBackorderStageBanner" role="region" aria-label="Backorder stage queue" hidden>
            <div class="grn-bo-banner-left">
                <span class="grn-bo-banner-icon"><i class="ph ph-clock-countdown" aria-hidden="true"></i></span>
                <div class="grn-bo-banner-copy">
                    <div class="grn-bo-banner-title">
                        <span id="grnBackorderBannerTitle">Backorder Scheduled</span>
                        <span class="grn-bo-banner-flow-badge" id="grnBackorderFlowStepsText">Vendor → Receipt → QC → Stocks</span>
                    </div>
                    <p class="grn-bo-banner-sub" id="grnBackorderBannerText">Remaining balance will restart from Stage 1 when next delivery arrives.</p>
                </div>
            </div>
            <button type="button" class="grn-btn grn-btn-primary grn-btn-xs" id="btnStartNextBackorderStage" onclick="startBackorderStageFlow()" hidden>
                <i class="ph ph-arrow-clockwise" aria-hidden="true"></i>
                <span>Start Backorder Intake (Stage 1) →</span>
            </button>
        </div>

        <!-- ZONE 2: Identity Ribbon + Operational Form Grid -->
        <div class="po-panel-card rfq-panel-card grn-header-card" id="grnTopBannerCard">
            <!-- Unified segmented metadata strip: GRN Ref | PO Selector | Mode | Active Route Preset -->
            <div class="grn-ribbon">
                <div class="grn-identity-strip" role="group" aria-label="Document identity and purchase order link">
                    <div class="grn-id-seg grn-id-seg-ref">
                        <span class="grn-id-key">GRN</span>
                        <div class="grn-id-val-row">
                            <span id="intakeDocNoDisplay" class="grn-id-val">GRN-DIRECT</span>
                            <button type="button" class="grn-seg-icon-btn" onclick="copyGrnReference()" title="Copy GRN reference" aria-label="Copy GRN reference">
                                <i class="ph ph-copy" aria-hidden="true"></i>
                            </button>
                        </div>
                    </div>

                    <div class="grn-id-seg grn-id-seg-po">
                        <label class="grn-id-key" for="grnPoPickerTrigger">PO</label>
                        <div class="grn-id-val-row">
                            <select id="intakePoSelect" class="grn-po-select" hidden aria-hidden="true" tabindex="-1" onchange="onIntakePoSelected(this.value)">
                                <option value="">Direct Inbound (Bypass PO)</option>
                            </select>
                            <div class="grn-po-picker-wrap" id="grnPoPickerWrap">
                                <button type="button" class="grn-po-picker-trigger" id="grnPoPickerTrigger" onclick="toggleGrnPoPicker(event)" aria-haspopup="listbox" aria-expanded="false" title="Select linked Purchase Order or Direct Inbound">
                                    <span class="grn-po-picker-label" id="grnPoPickerLabel">Direct Inbound (Bypass PO)</span>
                                    <i class="ph ph-caret-down grn-picker-caret" aria-hidden="true"></i>
                                </button>
                            </div>
                            <button type="button" class="grn-seg-icon-btn" id="grnOpenPoBtn" onclick="openActivePoInPurchaseModule()" title="Open in Purchase Order module" aria-label="Open linked purchase order in Purchase Order module" hidden>
                                <i class="ph ph-arrow-square-out" aria-hidden="true"></i>
                            </button>
                        </div>
                    </div>

                    <div class="grn-id-seg grn-id-seg-mode" hidden>
                        <span class="grn-id-key">PO</span>
                        <div class="grn-id-val-row">
                            <span class="grn-mode-tag sent" id="intakeModeBadge">
                                <span id="intakeModeText">Direct Spot Inbound</span>
                            </span>
                        </div>
                    </div>
                </div>

                <div class="grn-route-preset-pill" title="Active Inbound Movement Preset">
                    <i class="ph ph-check-circle" aria-hidden="true"></i>
                    <span id="routePresetBadge">3-Step Quality Check</span>
                </div>
            </div>

            <!-- Single 6-Column Operational Row: Vendor/Supplier | Movement Type | Route | ETA | Arrival Date | Delivery Number -->
            <div class="grn-form-grid grn-form-row-6">
                <div class="grn-field">
                    <label class="grn-label" for="grnVendorPickerTrigger">
                        <span><i class="ph ph-users" aria-hidden="true"></i> Vendor / Supplier</span>
                    </label>
                    <select id="intakeVendorSelect" class="grn-control" hidden aria-hidden="true" tabindex="-1" onchange="onIntakeVendorChanged()" required></select>
                    <button type="button" class="grn-header-picker-trigger" id="grnVendorPickerTrigger" onclick="toggleGrnHeaderPicker('vendor', this, event)" aria-haspopup="listbox" aria-expanded="false" title="Select Vendor / Supplier">
                        <span class="grn-header-picker-label" id="grnVendorPickerLabel">Choose Vendor Partner...</span>
                        <i class="ph ph-caret-down grn-picker-caret" aria-hidden="true"></i>
                    </button>
                </div>

                <div class="grn-field">
                    <label class="grn-label" for="grnMovementTypePickerTrigger">
                        <span><i class="ph ph-cube" aria-hidden="true"></i> Movement Type</span>
                    </label>
                    <select id="intakeMovementTypeSelect" class="grn-control" hidden aria-hidden="true" tabindex="-1" onchange="onIntakeMovementTypeChanged(this.value)" required></select>
                    <button type="button" class="grn-header-picker-trigger" id="grnMovementTypePickerTrigger" onclick="toggleGrnHeaderPicker('movementType', this, event)" aria-haspopup="listbox" aria-expanded="false" title="Select Inbound Movement Type">
                        <span class="grn-header-picker-label" id="grnMovementTypePickerLabel">Select Movement Type...</span>
                        <i class="ph ph-caret-down grn-picker-caret" aria-hidden="true"></i>
                    </button>
                </div>

                <div class="grn-field">
                    <label class="grn-label" for="grnRoutePickerTrigger" id="grnRouteLabel">
                        <span><i class="ph ph-git-branch" aria-hidden="true"></i> Route</span>
                    </label>
                    <select id="intakeCombinedRouteSelect" class="grn-control" hidden aria-hidden="true" tabindex="-1" aria-label="Route Source to Destination" onchange="onIntakeCombinedRouteChanged(this.value)"></select>
                    <button type="button" class="grn-header-picker-trigger" id="grnRoutePickerTrigger" onclick="toggleGrnHeaderPicker('route', this, event)" aria-haspopup="listbox" aria-expanded="false" title="Select Route Stage">
                        <span class="grn-header-picker-label" id="grnRoutePickerLabel">Source &gt; Destination</span>
                        <i class="ph ph-caret-down grn-picker-caret" aria-hidden="true"></i>
                    </button>
                </div>

                <div class="grn-field">
                    <label class="grn-label" for="intakeExpectedDelivery">
                        <span><i class="ph ph-calendar-blank" aria-hidden="true"></i> Est. Time of Arrival</span>
                    </label>
                    <input type="date" id="intakeExpectedDelivery" class="grn-control" onchange="onIntakeHeaderChanged()">
                </div>

                <div class="grn-field">
                    <label class="grn-label" for="intakeReceivedAt">
                        <span><i class="ph ph-calendar-check" aria-hidden="true"></i> Arrival Date</span>
                    </label>
                    <input type="date" id="intakeReceivedAt" class="grn-control" value="{{ now()->format('Y-m-d') }}" onchange="onIntakeHeaderChanged()" required>
                </div>

                <div class="grn-field">
                    <label class="grn-label" for="intakeDeliverySlip">
                        <span><i class="ph ph-file-text" aria-hidden="true"></i> Delivery Number</span>
                    </label>
                    <input type="text" id="intakeDeliverySlip" class="grn-control" maxlength="100" placeholder="e.g. DR-2026-0001" oninput="onIntakeHeaderChanged()">
                </div>
            </div>

            <!-- Hidden compatibility controls preserving existing route/payload hooks -->
            <div hidden aria-hidden="true">
                <span id="grnRouteStageBadge">Step 1/3: Receive at Inbound Dock</span>
                <select id="intakeSourceLocationSelect" aria-label="Source location" onchange="onIntakeSourceLocationChanged(this.value)"></select>
                <select id="intakeDestinationLocationSelect" aria-label="Destination location" onchange="onIntakeDestinationLocationChanged(this.value)"></select>
                <input type="text" id="intakeDeliveryNotes" value="">
                <input type="hidden" id="intakeWarehouseSelect" value="WH-MAIN">
                <input type="hidden" id="intakeCarrier" value="">
                <input type="hidden" id="intakeReceiverName" value="{{ auth()->user()->name ?? 'Warehouse Supervisor' }}">
            </div>
        </div>

        <!-- ZONE 3: Items Panel (full width on <1440px) + GRN Mockup (sticky column / drawer) -->
        <div class="po-builder-split-body rfq-builder-split-body grn-split-body" id="grnBuilderSplitBody">

            <div class="po-items-panel-col rfq-items-panel-col">
                <div class="po-items-panel rfq-items-panel">
                    <!-- Locked Banner Shown Immediately Once GRN Is Posted -->
                    <div class="grn-posted-locked-banner" id="grnPostedLockedBanner" role="status" hidden>
                        <div class="grn-posted-locked-info">
                            <i class="ph-fill ph-lock-key" aria-hidden="true"></i>
                            <span id="grnPostedLockedText">Posted &amp; Locked — This GRN is finalized in SYS_LEDGER and can no longer be edited.</span>
                        </div>
                        <div class="grn-posted-locked-actions">
                            <button type="button" class="grn-btn grn-btn-secondary grn-btn-xs" onclick="openGrnDocumentPreview()">
                                <i class="ph ph-printer" aria-hidden="true"></i>
                                <span>Print A4 GRN</span>
                            </button>
                            <button type="button" class="grn-btn grn-btn-secondary grn-btn-xs" onclick="switchGrnMode('queue')">
                                <i class="ph ph-list-dashes" aria-hidden="true"></i>
                                <span>Back to Queue</span>
                            </button>
                        </div>
                    </div>

                    <!-- Contextual Read-Only Historical Step Banner -->
                    <div class="grn-step-readonly-banner" id="grnReadOnlyStepBanner" role="status" hidden>
                        <div class="grn-step-readonly-info">
                            <i class="ph ph-lock-key" aria-hidden="true"></i>
                            <span id="grnReadOnlyStepText">Viewing completed step in read-only mode.</span>
                        </div>
                        <button type="button" class="grn-btn grn-btn-primary grn-btn-xs" id="btnBannerReturnActiveStep" onclick="returnToActiveGrnStep()">
                            <i class="ph ph-arrow-bend-up-right" aria-hidden="true"></i>
                            <span id="btnBannerReturnActiveStepLabel">Return to Active Step [Step 2]</span>
                        </button>
                    </div>

                    <!-- Contextual QA & Inspection Verification Strip (Active on QA/Inspection steps) -->
                    <div class="grn-qa-inspection-bar" id="grnQaInspectionBar" role="region" aria-label="Quality Check &amp; Inspection Parameters" hidden>
                        <div class="grn-qa-bar-title">
                            <i class="ph ph-seal-check" aria-hidden="true"></i>
                            <span>QA &amp; Inspection Gate</span>
                        </div>
                        <div class="grn-qa-bar-controls">
                            <label class="grn-qa-field" for="grnQaTempInput">
                                <span>Temp (°C)</span>
                                <input type="number" step="0.1" id="grnQaTempInput" class="grn-control grn-qa-input" value="2.4" oninput="onGrnQaParamChanged()" placeholder="2.4">
                            </label>
                            <label class="grn-qa-field" for="grnQaResultSelect">
                                <span>Disposition</span>
                                <select id="grnQaResultSelect" class="grn-control grn-qa-select" onchange="onGrnQaParamChanged()">
                                    <option value="PASS">Pass — Specs &amp; Seals OK</option>
                                    <option value="FAIL">Fail — Out of Spec / Damaged</option>
                                </select>
                            </label>
                            <label class="grn-qa-check" for="grnQaChecklistVerified">
                                <input type="checkbox" id="grnQaChecklistVerified" checked onchange="onGrnQaParamChanged()">
                                <span>Checklist &amp; Lot Verified</span>
                            </label>
                            <button type="button" class="grn-btn grn-btn-danger-outline grn-btn-xs" id="btnFailQaQuarantine" onclick="failGrnQaAndQuarantine()" title="Fail QA inspection &amp; move shipment to Quarantine" hidden>
                                <i class="ph ph-shield-warning" aria-hidden="true"></i>
                                <span id="btnFailQaQuarantineLabel">Fail QA / Quarantine</span>
                            </button>
                        </div>
                    </div>

                    <!-- Items toolbar: Enterprise Search Bar + Unplanned Item -->
                    <div class="grn-items-toolbar">
                        <div class="grn-scan-bar">
                            <i class="ph ph-magnifying-glass" aria-hidden="true"></i>
                            <label for="grnScanInput" class="sr-only">Scan barcode or type SKU / Item Name</label>
                            <input type="text" id="grnScanInput" class="grn-scan-input" autocomplete="off" spellcheck="false" placeholder="Scan barcode or type SKU / Item Name..." title="Press F2 to focus scanner, Enter to add" onkeydown="onGrnScanKeydown(event)">
                        </div>

                        <div class="grn-items-toolbar-right">
                            <span class="po-items-counter-pill rfq-items-counter-pill" id="intakeItemCountBadge">0 Line Items</span>
                            <div class="grn-unplanned-wrap">
                                <button type="button" class="grn-btn grn-btn-secondary" id="btnAddUnplannedItem" onclick="toggleUnplannedItemPicker(event)" aria-haspopup="listbox" aria-expanded="false" title="Pick an item from catalog or add an unplanned line">
                                    <i class="ph ph-plus" aria-hidden="true"></i>
                                    <span>Unplanned Item</span>
                                </button>
                                <div class="grn-unplanned-popover" id="grnUnplannedItemDropdown" role="dialog" aria-label="Add Unplanned Item" hidden onclick="event.stopPropagation()">
                                    <div class="grn-unplanned-search-wrap">
                                        <i class="ph ph-magnifying-glass" aria-hidden="true"></i>
                                        <input type="text" id="grnUnplannedSearchInput" class="grn-unplanned-search" placeholder="Search SKU or item name..." oninput="renderUnplannedItemPickerList(this.value)" autocomplete="off">
                                    </div>
                                    <div class="grn-unplanned-list" id="grnUnplannedItemList" role="listbox"></div>
                                    <div class="grn-unplanned-foot">
                                        <button type="button" class="grn-unplanned-blank-btn" onclick="addAdHocIntakeRow(null, true); closeUnplannedItemPicker();">
                                            <i class="ph ph-plus-circle" aria-hidden="true"></i>
                                            <span>Add Blank / Custom Unlisted Line</span>
                                        </button>
                                    </div>
                                </div>
                            </div>
                            <button type="button" class="grn-btn grn-btn-secondary grn-mockup-toggle" id="grnMockupToggleBtn" onclick="toggleGrnMockupDrawer()" aria-controls="grnMockupPanelCol" aria-expanded="false" title="Show GRN document panel">
                                <i class="ph ph-file-text" aria-hidden="true"></i>
                                <span>GRN Panel</span>
                            </button>
                        </div>
                    </div>

                    <!-- Table viewport with gear column settings (cost hidden by default) -->
                    <div class="po-table-responsive rfq-table-responsive grn-table-viewport" id="grnTableContainer">
                        <table class="po-table rfq-table grn-items-table" id="intakeTable">
                            <colgroup id="intakeColgroup"></colgroup>
                            <thead id="intakeTableThead">
                                <tr id="intakeItemsTheadRow"></tr>
                            </thead>
                            <tbody id="intakeTableBody"></tbody>
                        </table>
                    </div>

                    <!-- Compact footer: metrics · progress · single primary CTA -->
                    <div class="grn-footer">
                        <div class="grn-footer-metrics">
                            <div class="grn-metric">
                                <span class="grn-metric-label">Lines</span>
                                <span class="grn-metric-val" id="summaryGrnLines">0</span>
                            </div>
                            <div class="grn-metric">
                                <span class="grn-metric-label">Ordered</span>
                                <span class="grn-metric-val" id="sumOrderedUnits">0.00</span>
                            </div>
                            <div class="grn-metric">
                                <span class="grn-metric-label">Receiving Now</span>
                                <span class="grn-metric-val is-success" id="sumReceivedNowUnits">0.00</span>
                            </div>
                            <div class="grn-metric">
                                <span class="grn-metric-label">Backlog</span>
                                <span class="grn-metric-val is-warning" id="sumBalanceUnits">0.00</span>
                            </div>
                            <div class="grn-metric" id="grnOverReceiptMetric" hidden>
                                <span class="grn-metric-label">Over-receipt</span>
                                <span class="grn-metric-val is-danger" id="sumOverUnits">0.00</span>
                            </div>
                            <div class="grn-metric" id="grnOptionalCostSummaryRow" hidden>
                                <span class="grn-metric-label">Valuation</span>
                                <span class="grn-metric-val is-accent" id="sumIntakeValuation">₱ 0.00</span>
                            </div>
                        </div>

                        <div class="grn-footer-progress">
                            <div class="grn-progress-head">
                                <span>Fulfillment</span>
                                <strong id="fulfillmentRateText">0.0%</strong>
                            </div>
                            <div class="grn-progress-track" role="progressbar" aria-label="PO fulfillment rate" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" id="fulfillmentProgressTrack">
                                <div class="grn-progress-fill" id="fulfillmentProgressBar"></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- GRN Document Mockup (sticky column ≥1440px, slide-in drawer below) -->
            <aside class="po-mockup-panel-col rfq-mockup-panel-col grn-mockup-col" id="grnMockupPanelCol" aria-label="Goods receipt document preview">
                <div class="po-panel-card po-mockup-card rfq-panel-card rfq-mockup-card">
                    <div class="grn-mockup-head">
                        <div class="grn-mockup-title">
                            <i class="ph ph-file-text" aria-hidden="true"></i>
                            <span>Goods Receipt (GRN)</span>
                            <span class="grn-mockup-pages" id="grnMockupPageCountBadge">1 Page (A4)</span>
                            <span class="grn-live-dot" aria-hidden="true"></span>
                            <span class="grn-live-text">Live</span>
                        </div>
                        <div class="grn-mockup-actions">
                            <button type="button" class="grn-btn grn-btn-secondary grn-btn-xs" onclick="openGrnDocumentPreview()" title="Print A4 GRN (F8)">
                                <i class="ph ph-printer" aria-hidden="true"></i>
                                <span>Print A4</span>
                            </button>
                            <button type="button" class="grn-icon-btn grn-icon-btn-lg grn-mockup-close" onclick="toggleGrnMockupDrawer(false)" aria-label="Close GRN panel">
                                <i class="ph ph-x" aria-hidden="true"></i>
                            </button>
                        </div>
                    </div>

                    <div class="po-mockup-content-wrap rfq-mockup-content-wrap" id="grnMockupContentWrap">
                        <div class="po-live-mockup-container rfq-live-mockup-container" id="grnLiveMockupSheet"></div>
                    </div>
                </div>
            </aside>
            <div class="grn-drawer-backdrop" id="grnDrawerBackdrop" onclick="toggleGrnMockupDrawer(false)" hidden></div>

        </div>

        <!-- Root-Level Floating Searchable Pickers (Viewport-fixed to prevent clipping) -->
        <div class="grn-unplanned-popover grn-floating-picker grn-po-popover" id="grnPoPickerDropdown" role="dialog" aria-label="Select Purchase Order" hidden onclick="event.stopPropagation()">
            <div class="grn-unplanned-search-wrap">
                <i class="ph ph-magnifying-glass" aria-hidden="true"></i>
                <input type="text" id="grnPoSearchInput" class="grn-unplanned-search" placeholder="Search PO #, vendor, or status..." oninput="renderGrnPoPickerList(this.value)" autocomplete="off">
            </div>
            <div class="grn-unplanned-list" id="grnPoPickerList" role="listbox"></div>
            <div class="grn-unplanned-foot">
                <button type="button" class="grn-unplanned-blank-btn" onclick="selectGrnPoFromPicker('')">
                    <i class="ph ph-lightning" aria-hidden="true"></i>
                    <span>Direct Inbound (Bypass PO)</span>
                </button>
            </div>
        </div>

        <div class="grn-unplanned-popover grn-floating-picker grn-header-popover" id="grnHeaderFieldPickerDropdown" role="dialog" aria-label="Select Option" hidden onclick="event.stopPropagation()">
            <div class="grn-unplanned-search-wrap">
                <i class="ph ph-magnifying-glass" aria-hidden="true"></i>
                <input type="text" id="grnHeaderFieldSearchInput" class="grn-unplanned-search" placeholder="Search..." oninput="renderGrnHeaderPickerList(this.value)" autocomplete="off">
            </div>
            <div class="grn-unplanned-list" id="grnHeaderFieldPickerList" role="listbox"></div>
        </div>

        <div class="grn-unplanned-popover grn-floating-picker" id="grnRowItemPickerDropdown" role="dialog" aria-label="Select Item from Catalog" hidden onclick="event.stopPropagation()">
            <div class="grn-unplanned-search-wrap">
                <i class="ph ph-magnifying-glass" aria-hidden="true"></i>
                <input type="text" id="grnRowItemSearchInput" class="grn-unplanned-search" placeholder="Search SKU or item name..." oninput="renderRowItemPickerList(this.value)" autocomplete="off">
            </div>
            <div class="grn-unplanned-list" id="grnRowItemPickerList" role="listbox"></div>
            <div class="grn-unplanned-foot">
                <button type="button" class="grn-unplanned-blank-btn" onclick="selectCustomUnlistedForActiveRow()">
                    <i class="ph ph-pencil-simple" aria-hidden="true"></i>
                    <span>Custom / Unlisted Item...</span>
                </button>
            </div>
        </div>
    </div><!-- /#panelIntakeBuilder -->

    <!-- =====================================================================
         POPUP MODAL: LOT NUMBER & EXPIRY SPECIFICATION
         ===================================================================== -->
    <div id="grnLotExpiryModal" class="grn-modal-overlay" style="display: none;" onclick="closeLotExpiryModalOnBackdrop(event)">
        <div class="grn-modal-card" role="dialog" aria-modal="true" aria-labelledby="lotModalHeading" aria-describedby="lotModalItemTitle" onclick="event.stopPropagation()" onkeydown="onLotModalKeydown(event)">
            <div class="grn-modal-head">
                <div class="grn-modal-head-left">
                    <div class="grn-modal-icon"><i class="ph ph-calendar-plus" aria-hidden="true"></i></div>
                    <div>
                        <h3 class="grn-modal-title" id="lotModalHeading">Lot &amp; Expiry Specification</h3>
                        <div class="grn-modal-sub" id="lotModalItemTitle">SKU • Item Name</div>
                    </div>
                </div>
                <button type="button" class="grn-icon-btn grn-icon-btn-lg" onclick="closeLotExpiryModal()" aria-label="Close dialog">
                    <i class="ph ph-x" aria-hidden="true"></i>
                </button>
            </div>
            <div class="grn-modal-body">
                <input type="hidden" id="lotModalRowIdx" value="">
                <div class="grn-field">
                    <div class="grn-label">
                        <label for="lotModalLotNumber">Batch / Lot Number <span class="grn-req" aria-hidden="true">*</span></label>
                        <button type="button" class="grn-btn grn-btn-ghost grn-btn-xs" onclick="generateRandomLotNumber()">
                            <i class="ph ph-magic-wand" aria-hidden="true"></i> Auto Generate
                        </button>
                    </div>
                    <input type="text" id="lotModalLotNumber" class="grn-control grn-mono" maxlength="100" placeholder="e.g. LOT-261101-01">
                </div>

                <div class="grn-modal-grid-2">
                    <div class="grn-field">
                        <label class="grn-label" for="lotModalExpiryDate"><span>Expiry Date</span></label>
                        <input type="date" id="lotModalExpiryDate" class="grn-control">
                    </div>
                    <div class="grn-field">
                        <label class="grn-label" for="lotModalMfgDate"><span>Production / Mfg Date</span></label>
                        <input type="date" id="lotModalMfgDate" class="grn-control">
                    </div>
                </div>

                <div class="grn-field">
                    <label class="grn-label" for="lotModalNotes"><span>Quality &amp; Storage Notes</span></label>
                    <textarea id="lotModalNotes" class="grn-control grn-textarea" rows="2" maxlength="180" placeholder="e.g. Seal verified, temp probe 2.8°C, grade A"></textarea>
                </div>
                <div class="grn-modal-error" id="lotModalError" role="alert" hidden></div>
            </div>
            <div class="grn-modal-foot">
                <button type="button" class="grn-btn grn-btn-ghost" onclick="closeLotExpiryModal()">Cancel</button>
                <button type="button" class="grn-btn grn-btn-primary" onclick="saveLotExpiryModal()">
                    <i class="ph ph-check-circle" aria-hidden="true"></i> Save Details
                </button>
            </div>
        </div>
    </div>

    <!-- =====================================================================
         POPUP MODAL: RMS-THEMED PARTIAL SHIPMENT & BACKORDER STAGE RESOLUTION
         ===================================================================== -->
    <div id="grnBackorderModal" class="grn-modal-overlay" style="display: none;" onclick="closeGrnBackorderModal()">
        <div class="grn-modal-card grn-bo-modal-card" role="dialog" aria-modal="true" aria-labelledby="grnBoModalHeading" aria-describedby="grnBoModalSubtitle" onclick="event.stopPropagation()">
            <div class="grn-modal-head">
                <div class="grn-modal-head-left">
                    <div class="grn-modal-icon"><i class="ph ph-git-diff" aria-hidden="true"></i></div>
                    <div>
                        <h3 class="grn-modal-title" id="grnBoModalHeading">Partial Delivery &amp; Backorder Resolution</h3>
                        <div class="grn-modal-sub" id="grnBoModalSubtitle">PO Reference • Stage Transition</div>
                    </div>
                </div>
                <button type="button" class="grn-icon-btn grn-icon-btn-lg" onclick="closeGrnBackorderModal()" aria-label="Close dialog">
                    <i class="ph ph-x" aria-hidden="true"></i>
                </button>
            </div>

            <div class="grn-modal-body grn-bo-modal-body">
                <!-- Dynamic Route Stage Flow (Vendor > Receipt > QC > Stocks) -->
                <div class="grn-bo-flow-box">
                    <span class="grn-bo-section-kicker">BACKORDER INBOUND STAGE PIPELINE</span>
                    <div class="grn-bo-stage-flow" id="grnBoModalStageFlow"></div>
                </div>

                <!-- 3 Quantitative KPI Delta Cards -->
                <div class="grn-bo-kpi-grid">
                    <div class="grn-bo-kpi-card">
                        <span class="grn-bo-kpi-label">Expected PO Balance</span>
                        <strong class="grn-bo-kpi-val" id="grnBoExpectedUnits">0.00</strong>
                    </div>
                    <div class="grn-bo-kpi-card is-moving">
                        <span class="grn-bo-kpi-label">Moving to Next Stage</span>
                        <strong class="grn-bo-kpi-val" id="grnBoReceivingUnits">0.00</strong>
                    </div>
                    <div class="grn-bo-kpi-card is-shortage">
                        <span class="grn-bo-kpi-label">Backorder Remainder</span>
                        <strong class="grn-bo-kpi-val" id="grnBoShortageUnits">0.00</strong>
                    </div>
                </div>

                <!-- Itemized Shortage Breakdown -->
                <div class="grn-bo-lines-list" id="grnBoLinesList"></div>

                <!-- Selectable RMS Policy Cards -->
                <div class="grn-bo-options" role="radiogroup" aria-label="Unfulfilled remainder handling policy">
                    <button type="button" class="grn-bo-option-card is-selected" data-bo-policy="CREATE_BACKORDER" role="radio" aria-checked="true" onclick="selectGrnBoPolicyOption('CREATE_BACKORDER')">
                        <span class="grn-bo-opt-radio" aria-hidden="true"><i class="ph-fill ph-check-circle"></i></span>
                        <span class="grn-bo-opt-content">
                            <span class="grn-bo-opt-title-row">
                                <strong>Create Backorder &amp; Route All Stages</strong>
                                <span class="grn-bo-rec-pill">Recommended</span>
                            </span>
                            <span class="grn-bo-opt-desc">Advance current units through the active workflow now, and queue remaining units to re-enter at Stage 1 (Vendor → Receipt → QC → Stocks).</span>
                        </span>
                    </button>

                    <button type="button" class="grn-bo-option-card" data-bo-policy="SHORT_CLOSE" role="radio" aria-checked="false" onclick="selectGrnBoPolicyOption('SHORT_CLOSE')">
                        <span class="grn-bo-opt-radio" aria-hidden="true"><i class="ph ph-circle"></i></span>
                        <span class="grn-bo-opt-content">
                            <span class="grn-bo-opt-title-row">
                                <strong>Short-Close Unshipped Remainder</strong>
                                <span class="grn-bo-warn-pill">Closes PO</span>
                            </span>
                            <span class="grn-bo-opt-desc">Proceed with received quantities only and cancel the unfulfilled PO balance upon final Putaway to Stocks.</span>
                        </span>
                    </button>
                </div>
            </div>

            <div class="grn-modal-foot">
                <button type="button" class="grn-btn grn-btn-ghost" onclick="closeGrnBackorderModal()">Review Quantities</button>
                <button type="button" class="grn-btn grn-btn-primary" id="btnConfirmBoModalChoice" onclick="confirmGrnBackorderModalChoice()">
                    <i class="ph ph-arrow-right" aria-hidden="true"></i>
                    <span>Confirm Policy &amp; Move Stock →</span>
                </button>
            </div>
        </div>
    </div>

    <!-- Draft resume banner (Frontend Rule 16) -->
    <div class="grn-resume-banner" id="grnResumeBanner" role="status" hidden>
        <i class="ph ph-clock-counter-clockwise" aria-hidden="true"></i>
        <span id="grnResumeBannerText">Unsaved intake draft found.</span>
        <button type="button" class="grn-btn grn-btn-primary grn-btn-xs" onclick="resumeGrnDraft()">Resume</button>
        <button type="button" class="grn-btn grn-btn-ghost grn-btn-xs" onclick="discardGrnDraft()">Discard</button>
    </div>

    <!-- =====================================================================
         TAB 3: GRN REGISTER (POSTED/DRAFT/REV-*) & 3-WAY MATCH ENGINE (/ux-skill)
         ===================================================================== -->
    <section class="rfq-tab-pane is-hidden" id="panelGrnRegister" aria-labelledby="tabBtnGrnRegister">
        <div class="rfq-kpi-grid grn-reg-kpi-grid" role="group" aria-label="Posted GRN & 3-Way Match Summary">
            <button type="button" class="rfq-kpi-card grn-reg-kpi-btn is-selected" data-reg-kpi="ALL">
                <div class="rfq-kpi-header">
                    <span class="rfq-kpi-label">Total GRNs</span>
                    <span class="rfq-kpi-icon purple"><i class="ph ph-receipt" aria-hidden="true"></i></span>
                </div>
                <div class="rfq-kpi-val grn-tabular" id="regKpiTotal">0</div>
                <div class="rfq-kpi-sub">Posted, draft &amp; reversed vouchers</div>
            </button>

            <button type="button" class="rfq-kpi-card grn-reg-kpi-btn" data-reg-kpi="MATCHED">
                <div class="rfq-kpi-header">
                    <span class="rfq-kpi-label">3-Way Matched</span>
                    <span class="rfq-kpi-icon emerald"><i class="ph ph-check-circle" aria-hidden="true"></i></span>
                </div>
                <div class="rfq-kpi-val grn-tabular" id="regKpiMatched">0</div>
                <div class="rfq-kpi-sub">PO = GRN = Vendor Bill reconciled</div>
            </button>

            <button type="button" class="rfq-kpi-card grn-reg-kpi-btn" data-reg-kpi="PENDING_BILL">
                <div class="rfq-kpi-header">
                    <span class="rfq-kpi-label">Pending Vendor Bill</span>
                    <span class="rfq-kpi-icon awaiting"><i class="ph ph-hourglass-medium" aria-hidden="true"></i></span>
                </div>
                <div class="rfq-kpi-val grn-tabular" id="regKpiPending">0</div>
                <div class="rfq-kpi-sub">Awaiting AP invoice match</div>
            </button>

            <button type="button" class="rfq-kpi-card grn-reg-kpi-btn" data-reg-kpi="VARIANCE">
                <div class="rfq-kpi-header">
                    <span class="rfq-kpi-label">Discrepancies</span>
                    <span class="rfq-kpi-icon draft"><i class="ph ph-warning-circle" aria-hidden="true"></i></span>
                </div>
                <div class="rfq-kpi-val grn-tabular" id="regKpiVariance">0</div>
                <div class="rfq-kpi-sub">Quantity, price, or over-billed variances</div>
            </button>
        </div>

        <div class="rfq-panel-card grn-reg-panel">
            <div class="grn-reg-header-bar">
                <div class="grn-reg-heading-block">
                    <h2 class="grn-reg-title">Goods receipt register &amp; 3-way match</h2>
                    <p class="grn-reg-subtitle">Audit PO vs GRN vs Vendor Bill tolerances, post Draft GRNs, or execute atomic reversals (REV-GRN-*).</p>
                </div>
                <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" id="btnRefreshGrnRegister">
                    <i class="ph ph-arrows-clockwise" aria-hidden="true"></i>
                    <span>Refresh Register</span>
                </button>
            </div>

            <div class="rfq-items-toolbar grn-reg-toolbar">
                <div class="grn-reg-search-group">
                    <label for="grnRegSearchInput" class="sr-only">Search GRN register</label>
                    <div class="grn-queue-search-wrap grn-reg-search-wrap">
                        <i class="ph ph-magnifying-glass grn-reg-search-icon" aria-hidden="true"></i>
                        <input type="search" id="grnRegSearchInput" class="rfq-input" aria-label="Search GRN register" placeholder="Search GRN #, PO #, vendor, or GL journal...">
                    </div>
                </div>

                <div class="grn-reg-filter-pills" role="group" aria-label="Filter GRNs by 3-Way Match Status">
                    <button type="button" class="grn-status-pill-btn is-active" data-reg-filter="ALL">All</button>
                    <button type="button" class="grn-status-pill-btn" data-reg-filter="MATCHED">Matched</button>
                    <button type="button" class="grn-status-pill-btn" data-reg-filter="PENDING_BILL">Pending Bill</button>
                    <button type="button" class="grn-status-pill-btn" data-reg-filter="VARIANCE">Discrepancy</button>
                    <button type="button" class="grn-status-pill-btn" data-reg-filter="DIRECT_NO_PO">Direct Receipt</button>
                    <button type="button" class="grn-status-pill-btn" data-reg-filter="REVERSED">Reversed</button>
                </div>
            </div>

            <div class="rfq-table-responsive">
                <table class="rfq-table grn-reg-table" id="grnRegisterTable">
                    <thead>
                        <tr>
                            <th>GRN Voucher</th>
                            <th>PO / Source</th>
                            <th>Vendor Partner</th>
                            <th>Receipt Status</th>
                            <th>3-Way Match</th>
                            <th class="grn-th-num">Subtotal</th>
                            <th class="grn-th-num">Landed Cost</th>
                            <th>GL / Reversal Audit</th>
                            <th class="grn-th-actions">Actions</th>
                        </tr>
                    </thead>
                    <tbody id="grnRegisterBody"></tbody>
                </table>
            </div>
        </div>

        <div class="rfq-panel-card grn-match-card is-hidden" id="grnThreeWayMatchCard" role="region" aria-labelledby="matchReportTitle">
            <div class="grn-match-head">
                <div class="grn-match-title-wrap">
                    <div class="grn-match-title-row">
                        <h3 class="grn-match-title" id="matchReportTitle">3-Way Match Breakdown</h3>
                        <span id="matchReportBadge"></span>
                    </div>
                    <p class="grn-match-sub" id="matchReportSub"></p>
                </div>
                <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" id="btnCloseMatchReport" aria-label="Close 3-Way Match Breakdown">
                    <i class="ph ph-x" aria-hidden="true"></i>
                    <span>Close</span>
                </button>
            </div>

            <div class="grn-match-summary-strip" id="matchSummaryMetrics"></div>
            <div class="grn-match-bills-bar is-hidden" id="matchLinkedBills"></div>

            <div class="rfq-table-responsive">
                <table class="rfq-table grn-match-table">
                    <thead>
                        <tr>
                            <th>SKU &amp; Item</th>
                            <th class="grn-th-num">PO Qty</th>
                            <th class="grn-th-num">PO Price</th>
                            <th class="grn-th-num">GRN Accepted</th>
                            <th class="grn-th-num">Billed Qty</th>
                            <th class="grn-th-num">Billed Price</th>
                            <th class="grn-th-num">Qty Var</th>
                            <th class="grn-th-num">Price Var</th>
                            <th>Line Status</th>
                        </tr>
                    </thead>
                    <tbody id="grnThreeWayMatchLinesBody"></tbody>
                </table>
            </div>
        </div>
    </section>

    <!-- MODAL: ATOMIC GRN REVERSAL (ACCESSIBLE REPLACEMENT FOR PROMPT) -->
    <div class="grn-modal-backdrop is-hidden" id="grnReverseModal" role="dialog" aria-modal="true" aria-labelledby="grnRevModalTitle">
        <div class="grn-modal-card grn-rev-modal-card">
            <div class="grn-rev-modal-head">
                <h2 id="grnRevModalTitle" class="grn-rev-modal-title">Reverse posted goods receipt</h2>
                <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" id="btnCloseReverseGrnModal" aria-label="Close reversal dialog">
                    <i class="ph ph-x" aria-hidden="true"></i>
                </button>
            </div>
            <p class="grn-rev-modal-desc" id="grnReverseModalSubtitle">
                This posts an immutable REV-GRN entry, backs out inventory stock &amp; FIFO layers, and creates a reversing GL journal entry.
            </p>
            <div class="grn-rev-field">
                <label for="grnReverseReasonInput" class="grn-rev-label">Audit Reason for Reversal</label>
                <textarea id="grnReverseReasonInput" class="hr-input grn-rev-textarea" rows="3" placeholder="e.g. Wrong vendor invoice attached, duplicate dock submission, damaged batch return..."></textarea>
            </div>
            <div class="grn-rev-modal-actions">
                <button type="button" class="hr-btn hr-btn-secondary" id="btnCancelReverseGrnModal">Cancel</button>
                <button type="button" class="hr-btn hr-btn-primary" id="btnConfirmReverseGrn">Confirm Atomic Reversal</button>
            </div>
        </div>
    </div>

    <!-- =====================================================================
         TAB 4: POST-RECEIPT LANDED COST ALLOCATION ENGINE
         ===================================================================== -->
    <section class="rfq-tab-pane is-hidden" id="panelLandedCosts" aria-labelledby="tabBtnLandedCosts">
        <div class="grn-card" style="padding: 18px 20px; width: 100%;">
            <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:12px;margin-bottom:14px;">
                <div>
                    <h2 style="margin:0;font-size:1rem;font-weight:700;">Post-Receipt Landed Cost Allocation</h2>
                    <p style="margin:2px 0 0;font-size:0.8rem;color:var(--text-secondary);">Capitalize freight, customs, insurance &amp; handling proportionally onto posted GRN layers (splitting inventory vs sold COGS).</p>
                </div>
                <button type="button" class="hr-btn hr-btn-primary hr-btn-sm" id="btnOpenAllocateLandedCostModal">
                    <i class="ph ph-plus-circle" aria-hidden="true"></i>
                    <span>Allocate Landed Cost</span>
                </button>
            </div>
            <div style="overflow-x:auto;">
                <table class="rfq-table" style="width:100%;">
                    <thead>
                        <tr>
                            <th>Voucher No.</th>
                            <th>GRN Ref</th>
                            <th>Date</th>
                            <th>Method</th>
                            <th style="text-align:right;">Total Charges</th>
                            <th style="text-align:right;">To Inventory</th>
                            <th style="text-align:right;">To COGS</th>
                            <th>Status / GL</th>
                            <th style="text-align:right;">Actions</th>
                        </tr>
                    </thead>
                    <tbody id="landedCostVouchersBody"></tbody>
                </table>
            </div>
        </div>
    </section>

    <!-- =====================================================================
         TAB 5: PUTAWAY RULES ENGINE
         ===================================================================== -->
    <section class="rfq-tab-pane is-hidden" id="panelPutawayRules" aria-labelledby="tabBtnPutawayRules">
        <div class="grn-card" style="padding: 18px 20px; width: 100%;">
            <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:12px;margin-bottom:14px;">
                <div>
                    <h2 style="margin:0;font-size:1rem;font-weight:700;">Automated Storage Putaway Rules</h2>
                    <p style="margin:2px 0 0;font-size:0.8rem;color:var(--text-secondary);">Priority-ranked routing rules directing incoming stock to Cold Zones, Bulk Racks, or SKU-specific bins.</p>
                </div>
                <button type="button" class="hr-btn hr-btn-primary hr-btn-sm" id="btnOpenPutawayRuleModal">
                    <i class="ph ph-plus-circle" aria-hidden="true"></i>
                    <span>New Putaway Rule</span>
                </button>
            </div>
            <div style="overflow-x:auto;">
                <table class="rfq-table" style="width:100%;">
                    <thead>
                        <tr>
                            <th style="text-align:right;">Priority</th>
                            <th>Rule Name</th>
                            <th>Criteria</th>
                            <th>Target Bin</th>
                            <th>Cold Chain</th>
                            <th>Status</th>
                            <th style="text-align:right;">Delete</th>
                        </tr>
                    </thead>
                    <tbody id="putawayRulesBody"></tbody>
                </table>
            </div>
        </div>
    </section>

    <!-- MODAL: ALLOCATE LANDED COST -->
    <div class="grn-modal-backdrop is-hidden" id="landedCostModal" role="dialog" aria-modal="true" aria-labelledby="lcModalTitle">
        <div class="grn-modal-card" style="max-width:620px;padding:20px;">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
                <h2 id="lcModalTitle" style="margin:0;font-size:1rem;font-weight:700;">Allocate Landed Cost to Posted GRN</h2>
                <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" id="btnCloseLcModal">Close</button>
            </div>
            <div style="display:flex;flex-direction:column;gap:10px;">
                <div>
                    <label for="lcGrnId" style="display:block;font-size:0.75rem;font-weight:600;margin-bottom:4px;">Posted GRN</label>
                    <select id="lcGrnId" class="hr-input"></select>
                </div>
                <div style="display:flex;flex-wrap:wrap;gap:10px;">
                    <div style="flex:1 1 180px;">
                        <label for="lcDate" style="display:block;font-size:0.75rem;font-weight:600;margin-bottom:4px;">Allocation Date</label>
                        <input type="date" id="lcDate" class="hr-input" value="{{ now()->toDateString() }}">
                    </div>
                    <div style="flex:1 1 180px;">
                        <label for="lcMethod" style="display:block;font-size:0.75rem;font-weight:600;margin-bottom:4px;">Allocation Method</label>
                        <select id="lcMethod" class="hr-input">
                            <option value="BY_VALUE">Proportional by Line Value</option>
                            <option value="BY_QUANTITY">Proportional by Base Qty</option>
                            <option value="BY_WEIGHT">Proportional by Weight (kg)</option>
                            <option value="BY_VOLUME">Proportional by Volume (cbm)</option>
                            <option value="EQUAL">Equal Split Across Lines</option>
                        </select>
                    </div>
                </div>
                <div style="display:flex;flex-wrap:wrap;gap:10px;">
                    <div style="flex:1 1 120px;">
                        <label for="lcFreight" style="display:block;font-size:0.75rem;font-weight:600;margin-bottom:4px;">Freight (₱)</label>
                        <input type="number" step="0.01" min="0" id="lcFreight" class="hr-input" aria-label="Freight cost" placeholder="0.00" value="0">
                    </div>
                    <div style="flex:1 1 120px;">
                        <label for="lcCustoms" style="display:block;font-size:0.75rem;font-weight:600;margin-bottom:4px;">Customs (₱)</label>
                        <input type="number" step="0.01" min="0" id="lcCustoms" class="hr-input" aria-label="Customs duty" placeholder="0.00" value="0">
                    </div>
                    <div style="flex:1 1 120px;">
                        <label for="lcInsurance" style="display:block;font-size:0.75rem;font-weight:600;margin-bottom:4px;">Insurance (₱)</label>
                        <input type="number" step="0.01" min="0" id="lcInsurance" class="hr-input" aria-label="Insurance charge" placeholder="0.00" value="0">
                    </div>
                    <div style="flex:1 1 120px;">
                        <label for="lcHandling" style="display:block;font-size:0.75rem;font-weight:600;margin-bottom:4px;">Handling (₱)</label>
                        <input type="number" step="0.01" min="0" id="lcHandling" class="hr-input" aria-label="Handling fee" placeholder="0.00" value="0">
                    </div>
                </div>
                <div>
                    <label for="lcVendorBillRef" style="display:block;font-size:0.75rem;font-weight:600;margin-bottom:4px;">Freight / Broker Invoice Ref</label>
                    <input type="text" id="lcVendorBillRef" class="hr-input" aria-label="Freight or Broker Invoice Reference" placeholder="e.g. FWD-INV-2026-88">
                </div>
            </div>
            <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px;">
                <button type="button" class="hr-btn hr-btn-secondary" id="btnCancelLcModal">Cancel</button>
                <button type="button" class="hr-btn hr-btn-primary" id="btnConfirmAllocateLc">Post Allocation</button>
            </div>
        </div>
    </div>

    <!-- MODAL: NEW PUTAWAY RULE -->
    <div class="grn-modal-backdrop is-hidden" id="putawayRuleModal" role="dialog" aria-modal="true" aria-labelledby="prModalTitle">
        <div class="grn-modal-card" style="max-width:540px;padding:20px;">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
                <h2 id="prModalTitle" style="margin:0;font-size:1rem;font-weight:700;">Configure Putaway Routing Rule</h2>
                <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" id="btnClosePrModal">Close</button>
            </div>
            <div style="display:flex;flex-direction:column;gap:10px;">
                <div>
                    <label for="prName" style="display:block;font-size:0.75rem;font-weight:600;margin-bottom:4px;">Rule Name</label>
                    <input type="text" id="prName" class="hr-input" aria-label="Putaway rule name" placeholder="e.g. Route Dairy to Cold Zone C">
                </div>
                <div style="display:flex;flex-wrap:wrap;gap:10px;">
                    <div style="flex:1 1 120px;">
                        <label for="prPriority" style="display:block;font-size:0.75rem;font-weight:600;margin-bottom:4px;">Priority (1 = highest)</label>
                        <input type="number" min="1" id="prPriority" class="hr-input" value="10">
                    </div>
                    <div style="flex:1 1 180px;">
                        <label for="prMatchCategory" style="display:block;font-size:0.75rem;font-weight:600;margin-bottom:4px;">Match Category (optional)</label>
                        <input type="text" id="prMatchCategory" class="hr-input" aria-label="Match item category" placeholder="e.g. Dairy">
                    </div>
                </div>
                <div>
                    <label for="prTargetBinId" style="display:block;font-size:0.75rem;font-weight:600;margin-bottom:4px;">Target Storage Bin</label>
                    <select id="prTargetBinId" class="hr-input"></select>
                </div>
                <label style="display:flex;align-items:center;gap:8px;font-size:0.8rem;font-weight:600;cursor:pointer;">
                    <input type="checkbox" id="prColdChain">
                    <span>Require Cold-Chain Item</span>
                </label>
            </div>
            <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px;">
                <button type="button" class="hr-btn hr-btn-secondary" id="btnCancelPrModal">Cancel</button>
                <button type="button" class="hr-btn hr-btn-primary" id="btnConfirmSavePr">Save Putaway Rule</button>
            </div>
        </div>
    </div>

</div>
@endsection
