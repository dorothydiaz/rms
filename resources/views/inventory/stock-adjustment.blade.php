@extends('layouts.app')

@section('title', 'Stock Adjustments & Blind Cycle Counting - Inventory')

@push('styles')
    @vite('resources/css/modules/stock-adjustment.css')
@endpush

@push('blade-data')
<script>
    window.StockAdjustmentConfig = Object.freeze({
        initialAdjustments: @json($initialAdjustments ?? []),
        initialReasonCodes: @json($initialReasonCodes ?? []),
        initialCycleCounts: @json($initialCycleCounts ?? []),
        initialItems: @json($initialItems ?? []),
        initialWarehouses: @json($initialWarehouses ?? []),
        initialLocations: @json($initialLocations ?? []),
        initialGlAccounts: @json($initialGlAccounts ?? []),
        approvalThreshold: @json($approvalThreshold ?? 5000.00),
        abcSummary: @json($abcSummary ?? []),
        csrfToken: @json(csrf_token()),
        routes: {
            adjustmentsIndex: @json(route('inventory.api.stock-adjustments.index')),
            saveDraft: @json(route('inventory.api.stock-adjustments.save-draft')),
            submitAdj: @json(route('inventory.api.stock-adjustments.submit', ['id' => '__ID__'])),
            approveAdj: @json(route('inventory.api.stock-adjustments.approve', ['id' => '__ID__'])),
            rejectAdj: @json(route('inventory.api.stock-adjustments.reject', ['id' => '__ID__'])),
            postAdj: @json(route('inventory.api.stock-adjustments.post', ['id' => '__ID__'])),
            reverseAdj: @json(route('inventory.api.stock-adjustments.reverse', ['id' => '__ID__'])),
            saveReason: @json(route('inventory.api.stock-adjustments.reasons.save')),
            cycleCountsIndex: @json(route('inventory.api.cycle-counts.index')),
            recomputeAbc: @json(route('inventory.api.cycle-counts.abc-recompute')),
            createCycleCount: @json(route('inventory.api.cycle-counts.create')),
            startCycleCount: @json(route('inventory.api.cycle-counts.start', ['id' => '__ID__'])),
            recordCycleCount: @json(route('inventory.api.cycle-counts.record', ['id' => '__ID__'])),
            submitCycleCount: @json(route('inventory.api.cycle-counts.submit', ['id' => '__ID__'])),
            approvePostCycleCount: @json(route('inventory.api.cycle-counts.approve-post', ['id' => '__ID__'])),
            cancelCycleCount: @json(route('inventory.api.cycle-counts.cancel', ['id' => '__ID__'])),
        }
    });
</script>
@endpush

@push('scripts')
    @vite('resources/js/modules/stock-adjustment.js')
@endpush

@section('content')
<div class="adj-workspace" id="stockAdjustmentRoot">
    <div class="adj-toast-stack" id="adjToastStack" aria-live="polite"></div>

    <!-- Header -->
    <div class="hr-parent-header">
        <div class="hr-parent-title-row">
            <div>
                <h1 class="hr-parent-title">
                    <i class="ph ph-sliders-horizontal" aria-hidden="true"></i>
                    <span>Stock Control, Adjustments &amp; Physical Audit</span>
                </h1>
                <p class="hr-parent-subtitle">
                    GL reason-code stock adjustments with monetary approval threshold gate, ABC classification, bin freeze locks, and blind cycle counts
                </p>
            </div>
            <div class="hr-page-actions">
                <button type="button" class="hr-btn hr-btn-secondary" id="btnNewCycleCountTop">
                    <i class="ph ph-clipboard-text" aria-hidden="true"></i>
                    <span>New Cycle Count</span>
                </button>
                <button type="button" class="hr-btn hr-btn-primary" id="btnNewAdjustmentTop">
                    <i class="ph ph-plus-circle" aria-hidden="true"></i>
                    <span>New Stock Adjustment</span>
                </button>
            </div>
        </div>
    </div>

    <!-- Canonical 3-Tab Sub-Navigation -->
    <nav class="rfq-nav-tabs-bar" aria-label="Stock Control Sections">
        <button type="button" class="rfq-tab-btn active" id="tabBtnAdjustments" data-adj-tab="adjustments">
            <i class="ph ph-scales" aria-hidden="true"></i>
            <span>Stock Adjustments &amp; Approvals</span>
        </button>
        <button type="button" class="rfq-tab-btn" id="tabBtnCycleCounts" data-adj-tab="cycle_counts">
            <i class="ph ph-eye-slash" aria-hidden="true"></i>
            <span>Blind Cycle Counting &amp; ABC Audit</span>
        </button>
        <button type="button" class="rfq-tab-btn" id="tabBtnReasons" data-adj-tab="reasons">
            <i class="ph ph-tag" aria-hidden="true"></i>
            <span>GL Reason Codes</span>
        </button>
    </nav>

    <!-- ================================================================ -->
    <!-- TAB 1: STOCK ADJUSTMENTS & VALUE APPROVAL WORKFLOW               -->
    <!-- ================================================================ -->
    <section id="paneAdjustments" aria-labelledby="tabBtnAdjustments">
        <div class="adj-kpi-grid" style="margin-bottom: 16px;">
            <div class="adj-kpi-card">
                <div class="adj-kpi-label"><i class="ph ph-hourglass-medium" aria-hidden="true"></i> Pending Approval</div>
                <div class="adj-kpi-value" id="kpiPendingApproval">0</div>
                <div class="adj-kpi-sub">Exceeds ₱{{ number_format((float) ($approvalThreshold ?? 5000), 2) }} threshold</div>
            </div>
            <div class="adj-kpi-card">
                <div class="adj-kpi-label"><i class="ph ph-check-circle" aria-hidden="true"></i> Posted Adjustments</div>
                <div class="adj-kpi-value" id="kpiPostedAdj">0</div>
                <div class="adj-kpi-sub">Immutable ledger &amp; FIFO/WAVG posted</div>
            </div>
            <div class="adj-kpi-card">
                <div class="adj-kpi-label"><i class="ph ph-chart-line-down" aria-hidden="true"></i> Net Value Impact</div>
                <div class="adj-kpi-value" id="kpiNetImpact">₱0.00</div>
                <div class="adj-kpi-sub">Signed value of posted adjustments</div>
            </div>
            <div class="adj-kpi-card">
                <div class="adj-kpi-label"><i class="ph ph-lock" aria-hidden="true"></i> Active Frozen Bins</div>
                <div class="adj-kpi-value" id="kpiFrozenBins">0</div>
                <div class="adj-kpi-sub">Locked during active physical counts</div>
            </div>
        </div>

        <div class="adj-panel">
            <div class="adj-panel-head">
                <div>
                    <h2 class="adj-panel-title">
                        <i class="ph ph-list-bullets" aria-hidden="true"></i>
                        <span>Adjustment Register</span>
                    </h2>
                    <p class="adj-panel-sub">
                        Threshold policy gate: adjustments exceeding ₱{{ number_format((float) ($approvalThreshold ?? 5000), 2) }} require Supervisor/Finance approval before posting.
                    </p>
                </div>
                <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" id="btnRefreshAdjustments">
                    <i class="ph ph-arrows-clockwise" aria-hidden="true"></i>
                    <span>Refresh</span>
                </button>
            </div>

            <div class="adj-toolbar">
                <div class="adj-field">
                    <label for="filterAdjSearch">Search Adjustment No. / Reason / GL</label>
                    <input type="text" id="filterAdjSearch" class="hr-input" aria-label="Search adjustment number, reason, or GL journal" placeholder="e.g. ADJ-2026 or DAMAGED">
                </div>
                <div class="adj-field adj-field-narrow">
                    <label for="filterAdjStatus">Status</label>
                    <select id="filterAdjStatus" class="hr-input">
                        <option value="">All Statuses</option>
                        <option value="DRAFT">Draft</option>
                        <option value="PENDING_APPROVAL">Pending Approval</option>
                        <option value="APPROVED">Approved</option>
                        <option value="REJECTED">Rejected</option>
                        <option value="POSTED">Posted</option>
                        <option value="REVERSED">Reversed</option>
                    </select>
                </div>
            </div>

            <div class="adj-table-wrap">
                <table class="adj-table">
                    <thead>
                        <tr>
                            <th>Adjustment No.</th>
                            <th>Date</th>
                            <th>Warehouse</th>
                            <th>Reason &amp; GL Account</th>
                            <th class="adj-num">Lines</th>
                            <th class="adj-num">Abs Value</th>
                            <th class="adj-num">Net Impact</th>
                            <th>Status</th>
                            <th>GL / Reversal</th>
                            <th class="adj-num">Actions</th>
                        </tr>
                    </thead>
                    <tbody id="adjustmentsTableBody"></tbody>
                </table>
            </div>
        </div>
    </section>

    <!-- ================================================================ -->
    <!-- TAB 2: BLIND CYCLE COUNTING & ABC PHYSICAL AUDIT                 -->
    <!-- ================================================================ -->
    <section id="paneCycleCounts" class="is-hidden" aria-labelledby="tabBtnCycleCounts">
        <div class="adj-kpi-grid" style="margin-bottom: 16px;">
            <div class="adj-kpi-card">
                <div class="adj-kpi-label"><i class="ph ph-star" aria-hidden="true"></i> Class A Items (Monthly)</div>
                <div class="adj-kpi-value" id="kpiAbcA">0</div>
                <div class="adj-kpi-sub">Top 80% inventory valuation</div>
            </div>
            <div class="adj-kpi-card">
                <div class="adj-kpi-label"><i class="ph ph-circle-half" aria-hidden="true"></i> Class B Items (Quarterly)</div>
                <div class="adj-kpi-value" id="kpiAbcB">0</div>
                <div class="adj-kpi-sub">Next 15% inventory valuation</div>
            </div>
            <div class="adj-kpi-card">
                <div class="adj-kpi-label"><i class="ph ph-circle" aria-hidden="true"></i> Class C Items (Yearly)</div>
                <div class="adj-kpi-value" id="kpiAbcC">0</div>
                <div class="adj-kpi-sub">Remaining 5% low-value SKUs</div>
            </div>
            <div class="adj-kpi-card">
                <div class="adj-kpi-label"><i class="ph ph-clipboard-text" aria-hidden="true"></i> Active / Submitted Counts</div>
                <div class="adj-kpi-value" id="kpiActiveCounts">0</div>
                <div class="adj-kpi-sub">Blind sheets &amp; frozen bin audits</div>
            </div>
        </div>

        <div class="adj-panel">
            <div class="adj-panel-head">
                <div>
                    <h2 class="adj-panel-title">
                        <i class="ph ph-barcode" aria-hidden="true"></i>
                        <span>Physical &amp; Blind Cycle Count Sessions</span>
                    </h2>
                    <p class="adj-panel-sub">
                        Expected system quantities remain strictly hidden on Blind Count sheets until physical counts are submitted, then variances auto-post to Stock Adjustment upon approval.
                    </p>
                </div>
                <div class="adj-actions-row">
                    <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" id="btnRecomputeAbc">
                        <i class="ph ph-arrows-clockwise" aria-hidden="true"></i>
                        <span>Recompute ABC Classes</span>
                    </button>
                    <button type="button" class="hr-btn hr-btn-primary hr-btn-sm" id="btnNewCycleCountTab">
                        <i class="ph ph-plus-circle" aria-hidden="true"></i>
                        <span>Schedule Cycle Count</span>
                    </button>
                </div>
            </div>

            <div class="adj-table-wrap">
                <table class="adj-table">
                    <thead>
                        <tr>
                            <th>Count No.</th>
                            <th>Date</th>
                            <th>Warehouse</th>
                            <th>Type / ABC</th>
                            <th>Blind &amp; Freeze</th>
                            <th class="adj-num">Progress</th>
                            <th class="adj-num">Variance Val</th>
                            <th>Status</th>
                            <th>Auto-Posted Adj</th>
                            <th class="adj-num">Actions</th>
                        </tr>
                    </thead>
                    <tbody id="cycleCountsTableBody"></tbody>
                </table>
            </div>
        </div>
    </section>

    <!-- ================================================================ -->
    <!-- TAB 3: GL REASON CODES                                           -->
    <!-- ================================================================ -->
    <section id="paneReasons" class="is-hidden" aria-labelledby="tabBtnReasons">
        <div class="adj-panel">
            <div class="adj-panel-head">
                <div>
                    <h2 class="adj-panel-title">
                        <i class="ph ph-book-open-text" aria-hidden="true"></i>
                        <span>Adjustment Reason Codes &amp; GL Expense Mapping</span>
                    </h2>
                    <p class="adj-panel-sub">
                        Every adjustment must pick a reason code mapped to a General Ledger account and optional mandatory narrative enforcement.
                    </p>
                </div>
                <button type="button" class="hr-btn hr-btn-primary hr-btn-sm" id="btnNewReasonCode">
                    <i class="ph ph-plus-circle" aria-hidden="true"></i>
                    <span>Add Reason Code</span>
                </button>
            </div>

            <div class="adj-table-wrap">
                <table class="adj-table">
                    <thead>
                        <tr>
                            <th>Reason Code</th>
                            <th>Reason Name</th>
                            <th>Direction</th>
                            <th>Mapped GL Account</th>
                            <th>Notes Required</th>
                            <th>Status</th>
                            <th class="adj-num">Edit</th>
                        </tr>
                    </thead>
                    <tbody id="reasonsTableBody"></tbody>
                </table>
            </div>
        </div>
    </section>
</div>

<!-- ==================================================================== -->
<!-- MODAL 1: CREATE / EDIT / VIEW STOCK ADJUSTMENT (4 HEADER INPUTS)     -->
<!-- ==================================================================== -->
<div class="adj-modal-backdrop is-hidden" id="adjustmentModal" role="dialog" aria-modal="true" aria-labelledby="adjustmentModalTitle">
    <div class="adj-modal-card">
        <div class="adj-panel-head" style="margin-bottom: 0;">
            <div>
                <h2 class="adj-panel-title" id="adjustmentModalTitle">New Stock Adjustment</h2>
                <p class="adj-panel-sub" id="adjustmentModalSub">Assigns ADJ-YYYY-NNNNN sequentially upon posting.</p>
            </div>
            <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" id="btnCloseAdjModal">
                <i class="ph ph-x" aria-hidden="true"></i>
                <span>Close</span>
            </button>
        </div>

        <div id="adjThresholdAlert" class="adj-alert-banner is-hidden">
            <i class="ph ph-warning-circle" aria-hidden="true"></i>
            <span id="adjThresholdAlertText"></span>
        </div>

        <!-- Strictly 4 Visible Header Inputs -->
        <div class="adj-header-grid">
            <div class="adj-field">
                <label for="adjWarehouseId">Warehouse</label>
                <select id="adjWarehouseId" class="hr-input">
                    <option value="">Default Branch Warehouse</option>
                </select>
            </div>
            <div class="adj-field">
                <label for="adjDate">Adjustment Posting Date</label>
                <input type="date" id="adjDate" class="hr-input" value="{{ now()->toDateString() }}">
            </div>
            <div class="adj-field">
                <label for="adjReasonCode">Reason Code (GL Mapped)</label>
                <select id="adjReasonCode" class="hr-input"></select>
            </div>
            <div class="adj-field">
                <label for="adjNotes">Reason Explanation / Reference Notes</label>
                <input type="text" id="adjNotes" class="hr-input" aria-label="Reason explanation or reference notes" placeholder="Explain cause of stock variance">
            </div>
        </div>

        <div id="adjLineBuilder" class="adj-builder-box">
            <div class="adj-toolbar" style="margin-bottom: 8px;">
                <div class="adj-field adj-field-wide">
                    <label for="adjLineItemId">Item (SKU)</label>
                    <select id="adjLineItemId" class="hr-input">
                        <option value="">Select stocked item...</option>
                    </select>
                </div>
                <div class="adj-field">
                    <label for="adjLineLocationId">Bin / Storage Location</label>
                    <select id="adjLineLocationId" class="hr-input">
                        <option value="">Default Bin</option>
                    </select>
                </div>
                <div class="adj-field adj-field-narrow">
                    <label for="adjLineQtyDelta">Qty Delta (+ / -)</label>
                    <input type="number" step="0.0001" id="adjLineQtyDelta" class="hr-input adj-num" aria-label="Quantity delta positive or negative" placeholder="-5 or +5">
                </div>
                <div class="adj-field adj-field-narrow">
                    <label for="adjLineUnitCost">Unit Cost (₱)</label>
                    <input type="number" step="0.0001" min="0" id="adjLineUnitCost" class="hr-input adj-num" aria-label="Unit cost in PHP" placeholder="0.00">
                </div>
            </div>
            <div class="adj-footer-actions">
                <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" id="btnAddAdjLine">
                    <i class="ph ph-plus" aria-hidden="true"></i>
                    <span>Add Line</span>
                </button>
            </div>
        </div>

        <div class="adj-table-wrap">
            <table class="adj-table">
                <thead>
                    <tr>
                        <th>SKU &amp; Item</th>
                        <th>Bin</th>
                        <th class="adj-num">System Snapshot</th>
                        <th class="adj-num">Qty Delta</th>
                        <th class="adj-num">Unit Cost</th>
                        <th class="adj-num">Abs Value</th>
                        <th class="adj-num">Remove</th>
                    </tr>
                </thead>
                <tbody id="adjLinesBody"></tbody>
            </table>
        </div>

        <div class="adj-gl-preview">
            <span><strong>GL Account:</strong> <span id="adjGlAccountLabel">—</span></span>
            <span>Abs Value: <strong id="adjTotalAbsValue">₱0.00</strong> | Net Impact: <strong id="adjNetImpactValue">₱0.00</strong></span>
        </div>

        <div class="adj-footer-actions">
            <button type="button" class="hr-btn hr-btn-secondary" id="btnSaveAdjDraft">Save Draft</button>
            <button type="button" class="hr-btn hr-btn-secondary is-hidden" id="btnSubmitAdjForApproval">Submit for Approval</button>
            <button type="button" class="hr-btn hr-btn-primary" id="btnPostAdjDirect">Save &amp; Post Adjustment</button>
        </div>
    </div>
</div>

<!-- ==================================================================== -->
<!-- MODAL 2: SCHEDULE BLIND CYCLE COUNT / ABC AUDIT                      -->
<!-- ==================================================================== -->
<div class="adj-modal-backdrop is-hidden" id="createCycleCountModal" role="dialog" aria-modal="true" aria-labelledby="ccCreateModalTitle">
    <div class="adj-modal-card adj-modal-card-sm">
        <div class="adj-panel-head" style="margin-bottom: 0;">
            <div>
                <h2 class="adj-panel-title" id="ccCreateModalTitle">Schedule Physical Cycle Count</h2>
                <p class="adj-panel-sub">Select ABC class scope, blind mode, and inventory bin freeze protection.</p>
            </div>
            <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" id="btnCloseCreateCcModal">
                <i class="ph ph-x" aria-hidden="true"></i>
                <span>Close</span>
            </button>
        </div>

        <div class="adj-field">
            <label for="ccWarehouseId">Warehouse</label>
            <select id="ccWarehouseId" class="hr-input">
                <option value="">Default Branch Warehouse</option>
            </select>
        </div>
        <div class="adj-field">
            <label for="ccDate">Count Date</label>
            <input type="date" id="ccDate" class="hr-input" value="{{ now()->toDateString() }}">
        </div>
        <div class="adj-field">
            <label for="ccAbcFilter">ABC Item Scope</label>
            <select id="ccAbcFilter" class="hr-input">
                <option value="ALL">All Stocked Items (Full Physical)</option>
                <option value="A">Class A (Monthly — High Value)</option>
                <option value="B">Class B (Quarterly — Mid Value)</option>
                <option value="C">Class C (Yearly — Low Value)</option>
            </select>
        </div>
        <div class="adj-field">
            <label for="ccNotes">Audit Notes</label>
            <input type="text" id="ccNotes" class="hr-input" aria-label="Cycle count audit notes" placeholder="e.g. Monthly Class A cold storage blind check">
        </div>

        <label style="display:flex;align-items:center;gap:8px;font-size:0.82rem;font-weight:600;cursor:pointer;">
            <input type="checkbox" id="ccBlindToggle" checked>
            <span>Blind Count Mode (hide expected system quantities while counting)</span>
        </label>
        <label style="display:flex;align-items:center;gap:8px;font-size:0.82rem;font-weight:600;cursor:pointer;">
            <input type="checkbox" id="ccFreezeToggle" checked>
            <span>Freeze Inventory (lock targeted bins against Stock Out / Adjustments during audit)</span>
        </label>

        <div class="adj-footer-actions">
            <button type="button" class="hr-btn hr-btn-secondary" id="btnCancelCreateCcModal">Cancel</button>
            <button type="button" class="hr-btn hr-btn-primary" id="btnConfirmCreateCc">Create Count Session</button>
        </div>
    </div>
</div>

<!-- ==================================================================== -->
<!-- MODAL 3: EXECUTE BLIND COUNT SHEET / REVIEW & AUTO-POST VARIANCE     -->
<!-- ==================================================================== -->
<div class="adj-modal-backdrop is-hidden" id="cycleCountSheetModal" role="dialog" aria-modal="true" aria-labelledby="ccSheetTitle">
    <div class="adj-modal-card">
        <div class="adj-panel-head" style="margin-bottom: 0;">
            <div>
                <h2 class="adj-panel-title" id="ccSheetTitle">Cycle Count Sheet</h2>
                <p class="adj-panel-sub" id="ccSheetSub">Enter counted quantities carefully.</p>
            </div>
            <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" id="btnCloseCcSheetModal">
                <i class="ph ph-x" aria-hidden="true"></i>
                <span>Close</span>
            </button>
        </div>

        <div id="ccBlindBanner" class="adj-alert-banner is-hidden">
            <i class="ph ph-eye-slash" aria-hidden="true"></i>
            <span>Blind Count Active: Expected system quantities are masked until the count sheet is submitted.</span>
        </div>

        <div class="adj-table-wrap">
            <table class="adj-table">
                <thead>
                    <tr>
                        <th>SKU &amp; Item</th>
                        <th>ABC</th>
                        <th>Bin</th>
                        <th class="adj-num" id="ccThSystemQty">System Qty</th>
                        <th class="adj-num">Physical Count</th>
                        <th class="adj-num" id="ccThVariance">Variance</th>
                    </tr>
                </thead>
                <tbody id="ccSheetLinesBody"></tbody>
            </table>
        </div>

        <div class="adj-footer-actions">
            <button type="button" class="hr-btn hr-btn-secondary is-hidden" id="btnSaveBlindCounts">Save Physical Counts</button>
            <button type="button" class="hr-btn hr-btn-primary is-hidden" id="btnSubmitBlindCounts">Submit for Variance Review</button>
            <button type="button" class="hr-btn hr-btn-primary is-hidden" id="btnApproveAutoPostCc">Approve &amp; Auto-Post Variance</button>
        </div>
    </div>
</div>

<!-- ==================================================================== -->
<!-- MODAL 4: ADD / EDIT GL REASON CODE                                   -->
<!-- ==================================================================== -->
<div class="adj-modal-backdrop is-hidden" id="reasonModal" role="dialog" aria-modal="true" aria-labelledby="reasonModalTitle">
    <div class="adj-modal-card adj-modal-card-sm">
        <div class="adj-panel-head" style="margin-bottom: 0;">
            <h2 class="adj-panel-title" id="reasonModalTitle">Save GL Reason Code</h2>
            <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" id="btnCloseReasonModal">
                <i class="ph ph-x" aria-hidden="true"></i>
                <span>Close</span>
            </button>
        </div>

        <div class="adj-field">
            <label for="reasonCodeInput">Reason Code</label>
            <input type="text" id="reasonCodeInput" class="hr-input" aria-label="Reason Code" placeholder="e.g. SPOILAGE_POWER">
        </div>
        <div class="adj-field">
            <label for="reasonNameInput">Reason Name</label>
            <input type="text" id="reasonNameInput" class="hr-input" aria-label="Reason Name" placeholder="e.g. Cold-Chain Power Loss">
        </div>
        <div class="adj-field">
            <label for="reasonDirectionInput">Allowed Direction</label>
            <select id="reasonDirectionInput" class="hr-input">
                <option value="DECREASE">Decrease Only (-)</option>
                <option value="INCREASE">Increase Only (+)</option>
                <option value="BOTH">Both (+ / -)</option>
            </select>
        </div>
        <div class="adj-field">
            <label for="reasonGlAccountId">Mapped GL Expense / Variance Account</label>
            <select id="reasonGlAccountId" class="hr-input"></select>
        </div>
        <label style="display:flex;align-items:center;gap:8px;font-size:0.82rem;font-weight:600;cursor:pointer;">
            <input type="checkbox" id="reasonRequiresNotes">
            <span>Require explanatory notes when selected</span>
        </label>

        <div class="adj-footer-actions">
            <button type="button" class="hr-btn hr-btn-secondary" id="btnCancelReasonModal">Cancel</button>
            <button type="button" class="hr-btn hr-btn-primary" id="btnConfirmSaveReason">Save Reason Code</button>
        </div>
    </div>
</div>

<!-- ==================================================================== -->
<!-- MODAL 5: REJECT OR REVERSE REASON PROMPT                             -->
<!-- ==================================================================== -->
<div class="adj-modal-backdrop is-hidden" id="adjActionPromptModal" role="dialog" aria-modal="true" aria-labelledby="adjPromptTitle">
    <div class="adj-modal-card adj-modal-card-sm">
        <div class="adj-panel-head" style="margin-bottom: 0;">
            <div>
                <h2 class="adj-panel-title" id="adjPromptTitle">Confirm Action</h2>
                <p class="adj-panel-sub" id="adjPromptSub"></p>
            </div>
            <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" id="btnClosePromptModal">
                <i class="ph ph-x" aria-hidden="true"></i>
                <span>Close</span>
            </button>
        </div>

        <div class="adj-field is-hidden" id="adjPromptDateWrap">
            <label for="adjPromptDate">Reversal Date</label>
            <input type="date" id="adjPromptDate" class="hr-input" value="{{ now()->toDateString() }}">
        </div>
        <div class="adj-field">
            <label for="adjPromptReason">Mandatory Reason</label>
            <textarea id="adjPromptReason" class="hr-input" rows="3" placeholder="Provide detailed audit reason..."></textarea>
        </div>

        <div class="adj-footer-actions">
            <button type="button" class="hr-btn hr-btn-secondary" id="btnCancelPromptModal">Cancel</button>
            <button type="button" class="hr-btn hr-btn-primary" id="btnConfirmPromptModal">Confirm</button>
        </div>
    </div>
</div>
@endsection
