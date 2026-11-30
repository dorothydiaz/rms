@extends('layouts.app')

@section('title', 'Movement Types & Supply Routes - Inventory Configuration')

@push('styles')
    @vite('resources/css/modules/movement-supply-flows.css')
@endpush

@push('blade-data')
<script>
    window.MovementFlowsConfig = Object.freeze({
        initialWarehouses: @json($initialWarehouses ?? []),
        initialStorageAreas: @json($initialStorageAreas ?? []),
        initialBoundaryAreas: @json($initialBoundaryAreas ?? []),
        initialMovementTypes: @json($initialMovementTypes ?? []),
        initialSupplyFlows: @json($initialSupplyFlows ?? []),
        initialFlowRules: @json($initialFlowRules ?? []),
        initialCategories: @json($initialCategories ?? []),
        initialProducts: @json($initialProducts ?? []),
        branches: @json($branches ?? []),
        activeBranchId: @json($activeBranchId ?? null),
        initialPolicies: @json($initialPolicies ?? []),
        initialEffectivePolicy: @json($initialEffectivePolicy ?? []),
        initialFiscalPeriods: @json($initialFiscalPeriods ?? []),
        initialReversals: @json($initialReversals ?? []),
        initialAclScopes: @json($initialAclScopes ?? []),
        initialUsers: @json($initialUsers ?? []),
        initialLabelTemplates: @json($initialLabelTemplates ?? []),
        initialCostLayerSummary: @json($initialCostLayerSummary ?? []),
        csrfToken: @json(csrf_token()),
        routes: {
            warehousesPage: @json(route('inventory.warehouses')),
            mobileWmsPage: @json(route('inventory.mobile-wms')),
            movementFlowsApi: @json(route('inventory.api.movement-flows')),
            saveRoute: @json(route('inventory.api.movement-flows.save')),
            deleteRoute: @json(route('inventory.api.movement-flows.delete', ['id' => '__ID__'])),
            policiesIndex: @json(route('inventory.api.policies.index')),
            policiesSave: @json(route('inventory.api.policies.save')),
            policiesDelete: @json(route('inventory.api.policies.delete', ['id' => '__ID__'])),
            policiesReverse: @json(route('inventory.api.policies.reverse-document')),
            aclScopesIndex: @json(route('inventory.api.governance.scopes.index')),
            aclScopesSave: @json(route('inventory.api.governance.scopes.save')),
            aclScopesDelete: @json(route('inventory.api.governance.scopes.delete', ['id' => '__ID__'])),
            zplTemplatesIndex: @json(route('inventory.api.zpl.templates.index')),
            zplRender: @json(route('inventory.api.zpl.render')),
        }
    });
</script>
@endpush

@push('scripts')
    @vite('resources/js/modules/movement-supply-flows.js')
    @vite('resources/js/modules/movement-supply-flows-phase10.js')
@endpush

@section('content')
<div class="msf-workspace" id="msfAppRoot">

    <!-- Toast Notifications Container -->
    <div class="msf-toast-container" id="msfToastContainer"></div>

    <!-- =================================================================== -->
    <!-- DIRECTORY VIEW: Header, KPIs, Modern Controls Bar & 5-Per-Row Cards  -->
    <!-- =================================================================== -->
    <div id="msfDirectoryView" class="msf-directory-view">

        <!-- 1. Standardized RFQ-Style Flat Page Header -->
        <div class="hr-parent-header">
            <div class="hr-parent-title-row">
                <div>
                    <h1 class="hr-parent-title">
                        <i class="ph ph-arrows-split"></i>
                        <span>Movement Types &amp; Supply Routes</span>
                    </h1>
                    <p class="hr-parent-subtitle">Standard warehouse operation templates, supply routing rules, inventory costing &amp; negative stock policies, and period locks</p>
                </div>
                <div class="hr-page-actions">
                    <a href="{{ route('inventory.warehouses') }}" class="hr-btn hr-btn-secondary">
                        <i class="ph ph-warehouse"></i>
                        <span>Warehouse &amp; Storage Area</span>
                    </a>
                    <button type="button" class="hr-btn hr-btn-primary" onclick="openMovementTypeModal()">
                        <i class="ph ph-plus-circle"></i>
                        <span>New Movement Type</span>
                    </button>
                </div>
            </div>
        </div>

        <!-- Canonical Sub-Module Tabs -->
        <nav class="rfq-nav-tabs-bar" aria-label="Configuration Sections">
            <button type="button" class="rfq-tab-btn active" id="btnMsfTopTabRoutes" onclick="switchMsfTopTab('routes')">
                <i class="ph ph-git-branch" aria-hidden="true"></i>
                <span>Movement Types &amp; Supply Routes</span>
            </button>
            <button type="button" class="rfq-tab-btn" id="btnMsfTopTabPolicies" onclick="switchMsfTopTab('policies')">
                <i class="ph ph-shield-check" aria-hidden="true"></i>
                <span>Inventory Policies, Costing &amp; Period Lock</span>
            </button>
            <button type="button" class="rfq-tab-btn" id="btnMsfTopTabGovernance" onclick="switchMsfTopTab('governance')">
                <i class="ph ph-user-check" aria-hidden="true"></i>
                <span>Governance (SoD &amp; ACL) &amp; ZPL Labels</span>
            </button>
        </nav>

        <div id="msfTopPaneRoutes">
        <!-- 2. Clean 3-Card KPI Summary Bar -->
        <div class="msf-kpi-grid">
            <div class="msf-kpi-card" onclick="filterByKind('ALL')">
                <div class="msf-kpi-head">
                    <span class="msf-kpi-label">Active Movement Types</span>
                    <span class="msf-kpi-icon purple"><i class="ph ph-barcode"></i></span>
                </div>
                <div class="msf-kpi-val" id="msfKpiTotalTypes">0</div>
                <div class="msf-kpi-sub" id="msfKpiTotalSub">Standard operations available across warehouses</div>
            </div>

            <div class="msf-kpi-card">
                <div class="msf-kpi-head">
                    <span class="msf-kpi-label">Configured Operations</span>
                    <span class="msf-kpi-icon blue"><i class="ph ph-flow-arrow"></i></span>
                </div>
                <div class="msf-kpi-val" id="msfKpiOpsBreakdown">0 In · 0 Out</div>
                <div class="msf-kpi-sub">Receipts, dispatches, transfers &amp; adjustments</div>
            </div>

            <div class="msf-kpi-card">
                <div class="msf-kpi-head">
                    <span class="msf-kpi-label">Facilities &amp; Chain Integrity</span>
                    <span class="msf-kpi-icon emerald"><i class="ph ph-buildings"></i></span>
                </div>
                <div class="msf-kpi-val" id="msfKpiFacilities">0 Facilities</div>
                <div class="msf-kpi-sub" id="msfKpiFacilitiesList">Central, Cold-Chain &amp; Branch Hubs</div>
            </div>
        </div>

        <!-- 3. Modern Single-Row Controls Bar -->
        <div class="msf-controls-bar" role="region" aria-label="Movement Type Filters and Search">
            <div class="msf-controls-left">
                <!-- Operation Kind Segmented Pills -->
                <div class="msf-segmented-track" id="msfKindPills" role="tablist" aria-label="Filter by operation kind">
                    <button type="button" class="msf-seg-btn active" data-kind="ALL" onclick="filterByKind('ALL')">
                        <span>All</span>
                        <span class="msf-seg-count" id="msfCountAll">0</span>
                    </button>
                    <button type="button" class="msf-seg-btn" data-kind="Inbound Receipt" onclick="filterByKind('Inbound Receipt')">
                        <span class="msf-seg-dot inbound"></span>
                        <span>Inbound</span>
                        <span class="msf-seg-count" id="msfCountInbound">0</span>
                    </button>
                    <button type="button" class="msf-seg-btn" data-kind="Outbound Dispatch" onclick="filterByKind('Outbound Dispatch')">
                        <span class="msf-seg-dot outbound"></span>
                        <span>Outbound</span>
                        <span class="msf-seg-count" id="msfCountOutbound">0</span>
                    </button>
                    <button type="button" class="msf-seg-btn" data-kind="Internal Transfer" onclick="filterByKind('Internal Transfer')">
                        <span class="msf-seg-dot transfer"></span>
                        <span>Transfers</span>
                        <span class="msf-seg-count" id="msfCountTransfer">0</span>
                    </button>
                    <button type="button" class="msf-seg-btn" data-kind="Adjustment / Scrap" onclick="filterByKind('Adjustment / Scrap')">
                        <span class="msf-seg-dot adjustment"></span>
                        <span>Adjustments</span>
                        <span class="msf-seg-count" id="msfCountAdjust">0</span>
                    </button>
                </div>

                <span class="msf-controls-divider" aria-hidden="true"></span>

                <!-- Facility Scope Pills -->
                <div class="msf-facility-filter">
                    <span class="msf-facility-label" title="Filter by warehouse facility"><i class="ph ph-warehouse"></i></span>
                    <div class="msf-facility-pills" id="msfWarehousePills">
                        <button type="button" class="msf-fac-btn active" data-wh="ALL" onclick="filterByWarehouse('ALL')">All</button>
                    </div>
                </div>
            </div>

            <!-- Right Search Input -->
            <div class="msf-search-wrap">
                <div class="msf-search-box">
                    <i class="ph ph-magnifying-glass"></i>
                    <input type="text" id="msfSearchInput" placeholder="Search code, route, category, or area..." oninput="onSearchInput(this.value)">
                    <button type="button" class="msf-search-clear" id="msfSearchClearBtn" onclick="clearMsfSearch()" title="Clear search" style="display: none;">
                        <i class="ph ph-x"></i>
                    </button>
                </div>
            </div>
        </div>

        <!-- 4. Movement Types & Configured Routes Cards List -->
        <div class="msf-cards-container" id="msfCardsContainer">
            <!-- Rendered dynamically by renderMovementTypeCards() -->
        </div>
        </div> <!-- /#msfTopPaneRoutes -->

        <!-- =================================================================== -->
        <!-- INVENTORY POLICIES, COST LAYERS, PERIOD LOCK & REVERSALS TAB        -->
        <!-- =================================================================== -->
        <div id="msfTopPanePolicies" style="display: none;">
            <div class="msf-policy-kpi-grid">
                <div class="msf-kpi-card">
                    <div class="msf-kpi-head">
                        <span class="msf-kpi-label">Active Valuation Engine</span>
                        <span class="msf-kpi-icon purple"><i class="ph ph-layers" aria-hidden="true"></i></span>
                    </div>
                    <div class="msf-kpi-val" id="polKpiValuation">WEIGHTED_AVERAGE</div>
                    <div class="msf-kpi-sub" id="polKpiCostLayers">0 active cost layers</div>
                </div>
                <div class="msf-kpi-card">
                    <div class="msf-kpi-head">
                        <span class="msf-kpi-label">Negative Stock Policy</span>
                        <span class="msf-kpi-icon blue"><i class="ph ph-shield-warning" aria-hidden="true"></i></span>
                    </div>
                    <div class="msf-kpi-val" id="polKpiNegative">STRICT BLOCK</div>
                    <div class="msf-kpi-sub" id="polKpiDeficits">0 open deficit layers</div>
                </div>
                <div class="msf-kpi-card">
                    <div class="msf-kpi-head">
                        <span class="msf-kpi-label">Perpetual GL &amp; Period Lock</span>
                        <span class="msf-kpi-icon emerald"><i class="ph ph-lock-key" aria-hidden="true"></i></span>
                    </div>
                    <div class="msf-kpi-val" id="polKpiGlMode">AUTO_POST</div>
                    <div class="msf-kpi-sub" id="polKpiPeriodCount">Fiscal period lock active</div>
                </div>
            </div>

            <!-- Global Policy Form Card (<= 6 visible controls) -->
            <div class="msf-bento-card" style="margin-top: 14px;">
                <div class="msf-bento-head">
                    <span class="msf-bento-title">
                        <i class="ph ph-gear-fine" aria-hidden="true"></i>
                        <span>Global Inventory Engine Policy</span>
                    </span>
                    <button type="button" class="msf-btn msf-btn-primary msf-btn-sm" onclick="saveGlobalInventoryPolicy()">
                        <i class="ph ph-floppy-disk" aria-hidden="true"></i>
                        <span>Save Global Policy</span>
                    </button>
                </div>
                <div class="msf-bento-body">
                    <div class="msf-policy-form-grid">
                        <div class="msf-form-group">
                            <label class="msf-label" for="polDefaultValuation">Default Costing Method</label>
                            <select id="polDefaultValuation" class="msf-select">
                                <option value="WEIGHTED_AVERAGE">Weighted Average Cost</option>
                                <option value="FIFO">FIFO (First-In, First-Out Layers)</option>
                                <option value="STANDARD_COST">Standard Cost</option>
                            </select>
                        </div>
                        <div class="msf-form-group">
                            <label class="msf-label" for="polGlMode">Perpetual GL Journal Mode</label>
                            <select id="polGlMode" class="msf-select">
                                <option value="AUTO_POST">AUTO_POST (Post Immediately to GL)</option>
                                <option value="DRAFT">DRAFT (Queue for Accounting Review)</option>
                                <option value="DISABLED">DISABLED (Sub-ledger Only)</option>
                            </select>
                        </div>
                        <div class="msf-form-group">
                            <label class="msf-label" for="polAllowNegative">Global Negative Stock Rule</label>
                            <select id="polAllowNegative" class="msf-select">
                                <option value="0">Strictly Block Zero / Negative Stock</option>
                                <option value="1">Allow Negative Stock (Non-Lot Items Only)</option>
                            </select>
                        </div>
                        <div class="msf-form-group">
                            <label class="msf-label" for="polBlockLotSerial">Lot &amp; Serial Negative Guard</label>
                            <select id="polBlockLotSerial" class="msf-select">
                                <option value="1">Always Block Negative on Lot/Serial SKUs</option>
                                <option value="0">Follow Warehouse / Global Rule</option>
                            </select>
                        </div>
                        <div class="msf-form-group">
                            <label class="msf-label" for="polFallbackCost">Negative Stock Fallback Cost</label>
                            <select id="polFallbackCost" class="msf-select">
                                <option value="WEIGHTED_AVG">Current Weighted Average Cost</option>
                                <option value="LAST_PURCHASE">Last Purchase Receipt Cost</option>
                            </select>
                        </div>
                        <div class="msf-form-group">
                            <label class="msf-label" for="polAdjThreshold">Adjustment Approval Threshold (&#8369;)</label>
                            <input type="number" id="polAdjThreshold" class="msf-input" style="font-variant-numeric: tabular-nums;" min="0" step="100" value="5000">
                        </div>
                    </div>
                    <div style="margin-top: 10px; display: flex; align-items: center; gap: 8px;">
                        <input type="checkbox" id="polEnforcePeriodLock" checked style="width: 16px; height: 16px;">
                        <label for="polEnforcePeriodLock" style="font-size: 12.5px; font-weight: 600; color: #334155; cursor: pointer;">
                            Enforce Accounting Period Lock (block warehouse postings inside LOCKED or CLOSED fiscal periods)
                        </label>
                    </div>
                </div>
            </div>

            <!-- Scoped Overrides Card -->
            <div class="msf-bento-card" style="margin-top: 14px;">
                <div class="msf-bento-head">
                    <span class="msf-bento-title">
                        <i class="ph ph-sliders" aria-hidden="true"></i>
                        <span>Warehouse, Bin &amp; Category Policy Overrides</span>
                    </span>
                    <button type="button" class="msf-btn msf-btn-outline msf-btn-sm" onclick="openPolicyOverrideModal()">
                        <i class="ph ph-plus" aria-hidden="true"></i>
                        <span>Add Scoped Override</span>
                    </button>
                </div>
                <div class="msf-bento-body" style="padding: 0; overflow-x: auto;">
                    <table class="msf-policy-table">
                        <thead>
                            <tr>
                                <th>Precedence Scope</th>
                                <th>Target</th>
                                <th>Negative Stock</th>
                                <th>Fallback Cost</th>
                                <th>Valuation</th>
                                <th style="text-align: right;">Action</th>
                            </tr>
                        </thead>
                        <tbody id="msfPolicyOverridesTbody"></tbody>
                    </table>
                </div>
            </div>

            <!-- Fiscal Periods & Reversals Grid -->
            <div class="msf-policy-grid-2" style="margin-top: 14px;">
                <div class="msf-bento-card">
                    <div class="msf-bento-head">
                        <span class="msf-bento-title"><i class="ph ph-calendar-check" aria-hidden="true"></i><span>Accounting Fiscal Periods</span></span>
                    </div>
                    <div class="msf-bento-body" style="padding: 0; overflow-x: auto;">
                        <table class="msf-policy-table">
                            <thead>
                                <tr>
                                    <th>Period</th>
                                    <th>Date Range</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody id="msfFiscalPeriodsTbody"></tbody>
                        </table>
                    </div>
                </div>

                <div class="msf-bento-card">
                    <div class="msf-bento-head">
                        <span class="msf-bento-title"><i class="ph ph-arrow-u-up-left" aria-hidden="true"></i><span>Document Reversals (REV-*)</span></span>
                    </div>
                    <div class="msf-bento-body" style="padding: 0; overflow-x: auto;">
                        <table class="msf-policy-table">
                            <thead>
                                <tr>
                                    <th>Reversal #</th>
                                    <th>Original Doc</th>
                                    <th>Value</th>
                                    <th>Reason</th>
                                </tr>
                            </thead>
                            <tbody id="msfReversalsTbody"></tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div> <!-- /#msfTopPanePolicies -->

        <!-- PHASE 10 PANE: GOVERNANCE (SoD, BRANCH/WAREHOUSE ACL) & ZPL LABEL TEMPLATES -->
        <div id="msfTopPaneGovernance" class="is-hidden">
            <div class="hr-card" style="padding:18px;margin-top:14px;">
                <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:12px;">
                    <div>
                        <h2 style="margin:0;font-size:1rem;font-weight:700;">Segregation of Duties (SoD) &amp; Branch Access Control</h2>
                        <p style="margin:2px 0 0;font-size:0.8rem;color:#64748b;">Block creators from self-approving/self-posting Adjustments or Branch Transfers, and enforce branch-scoped ACL permissions.</p>
                    </div>
                    <div style="display:flex;gap:8px;flex-wrap:wrap;">
                        <button type="button" class="hr-btn hr-btn-secondary" onclick="window.location.href='{{ route('inventory.mobile-wms') }}'">
                            <i class="ph ph-device-mobile-camera" aria-hidden="true"></i> Open Mobile WMS Terminal
                        </button>
                        <button type="button" class="hr-btn hr-btn-primary" id="btnSaveGovToggles">Save Governance Flags</button>
                    </div>
                </div>

                <div style="display:flex;gap:20px;flex-wrap:wrap;margin-bottom:16px;">
                    <label for="govToggleSod" style="display:flex;align-items:center;gap:8px;font-size:0.85rem;font-weight:600;">
                        <input type="checkbox" id="govToggleSod" aria-label="Enforce Segregation of Duties">
                        <span>Enforce Segregation of Duties (Creator ≠ Approver)</span>
                    </label>
                    <label for="govToggleAcl" style="display:flex;align-items:center;gap:8px;font-size:0.85rem;font-weight:600;">
                        <input type="checkbox" id="govToggleAcl" aria-label="Enforce Branch and Warehouse ACL">
                        <span>Enforce Branch &amp; Warehouse ACL Restrictions</span>
                    </label>
                </div>

                <div style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;margin-bottom:14px;padding-top:12px;border-top:1px solid #e2e8f0;">
                    <div style="min-width:190px;">
                        <label for="aclUserId" style="display:block;font-size:0.78rem;font-weight:600;margin-bottom:4px;">User Account</label>
                        <select id="aclUserId" class="hr-input" aria-label="ACL User Account"></select>
                    </div>
                    <div style="min-width:190px;">
                        <label for="aclBranchId" style="display:block;font-size:0.78rem;font-weight:600;margin-bottom:4px;">Branch Scope</label>
                        <select id="aclBranchId" class="hr-input" aria-label="ACL Branch Scope"></select>
                    </div>
                    <label for="aclCanTransact" style="display:flex;align-items:center;gap:6px;font-size:0.82rem;font-weight:600;padding-bottom:8px;">
                        <input type="checkbox" id="aclCanTransact" aria-label="Allow Transact" checked> Transact
                    </label>
                    <label for="aclCanApprove" style="display:flex;align-items:center;gap:6px;font-size:0.82rem;font-weight:600;padding-bottom:8px;">
                        <input type="checkbox" id="aclCanApprove" aria-label="Allow Approve"> Approve
                    </label>
                    <label for="aclCanAdjust" style="display:flex;align-items:center;gap:6px;font-size:0.82rem;font-weight:600;padding-bottom:8px;">
                        <input type="checkbox" id="aclCanAdjust" aria-label="Allow Post Adjustment"> Post Adj
                    </label>
                    <button type="button" class="hr-btn hr-btn-primary" id="btnSaveAclScope">Grant Access Scope</button>
                </div>

                <div style="overflow-x:auto;margin-bottom:18px;">
                    <table class="po-table" style="width:100%;">
                        <thead>
                            <tr>
                                <th>User</th>
                                <th>Branch Scope</th>
                                <th>View / Transact</th>
                                <th>Can Approve</th>
                                <th>Post Adjustment</th>
                                <th style="text-align:right;">Action</th>
                            </tr>
                        </thead>
                        <tbody id="aclScopesBody"></tbody>
                    </table>
                </div>

                <h3 style="margin:0 0 8px;font-size:0.95rem;font-weight:700;">Zebra ZPL II Sticker Templates (Item, Lot &amp; Bin)</h3>
                <div style="overflow-x:auto;">
                    <table class="po-table" style="width:100%;">
                        <thead>
                            <tr>
                                <th>Code</th>
                                <th>Template Name</th>
                                <th>Type</th>
                                <th>Dimensions</th>
                                <th style="text-align:right;">Preview</th>
                            </tr>
                        </thead>
                        <tbody id="zplTemplatesBody"></tbody>
                    </table>
                </div>
                <pre id="govZplPreviewBox" class="is-hidden" style="margin-top:12px;background:#0f172a;color:#e2e8f0;padding:12px;border-radius:8px;font-size:0.78rem;overflow-x:auto;"></pre>
            </div>
        </div>

    </div>

    <!-- Compact Scoped Policy Override Modal (<= 5 Inputs) -->
    <div id="msfPolicyOverrideModal" class="msf-modal-backdrop" hidden>
        <div class="msf-modal-box">
            <div class="msf-modal-head">
                <h3 style="margin:0;font-size:15px;font-weight:700;color:#0f172a;">Add Scoped Policy Override</h3>
                <button type="button" class="msf-drawer-close" onclick="closePolicyOverrideModal()" aria-label="Close modal">
                    <i class="ph ph-x"></i>
                </button>
            </div>
            <form onsubmit="submitScopedPolicyOverride(event)" class="msf-bento-body" style="display:flex;flex-direction:column;gap:12px;">
                <div class="msf-form-group">
                    <label class="msf-label" for="ovrScopeType">Scope Level</label>
                    <select id="ovrScopeType" class="msf-select" onchange="refreshOverrideScopeTargets()">
                        <option value="CATEGORY">Item Category</option>
                        <option value="WAREHOUSE">Warehouse</option>
                        <option value="BIN">Specific Bin / Location</option>
                    </select>
                </div>
                <div class="msf-form-group">
                    <label class="msf-label" for="ovrScopeTarget">Target Record</label>
                    <select id="ovrScopeTarget" class="msf-select" required></select>
                </div>
                <div class="msf-form-group">
                    <label class="msf-label" for="ovrAllowNegative">Negative Stock Policy</label>
                    <select id="ovrAllowNegative" class="msf-select">
                        <option value="0">Block Negative Stock</option>
                        <option value="1">Allow Negative Stock (Non-Lot)</option>
                    </select>
                </div>
                <div class="msf-form-group">
                    <label class="msf-label" for="ovrValuation">Valuation Method</label>
                    <select id="ovrValuation" class="msf-select">
                        <option value="WEIGHTED_AVERAGE">Weighted Average</option>
                        <option value="FIFO">FIFO</option>
                        <option value="STANDARD_COST">Standard Cost</option>
                    </select>
                </div>
                <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:4px;">
                    <button type="button" class="msf-btn msf-btn-outline msf-btn-sm" onclick="closePolicyOverrideModal()">Cancel</button>
                    <button type="submit" class="msf-btn msf-btn-primary msf-btn-sm">Save Override</button>
                </div>
            </form>
        </div>
    </div>

    <!-- =================================================================== -->
    <!-- HALF-SCREEN DRAWER (Below Top Main Header): Configure Route Editor   -->
    <!-- =================================================================== -->
    <div class="msf-drawer-backdrop" id="msfDrawerBackdrop" onclick="closeMovementTypeModal()" aria-hidden="true"></div>

    <aside class="msf-drawer-panel" id="msfMovementTypeModal" aria-labelledby="msfModalTitle" aria-hidden="true">

        <!-- 1. Sticky Drawer Header -->
        <div class="msf-drawer-header">
            <div class="msf-drawer-head-left">
                <div class="msf-hero-icon" id="msfHeroIcon">
                    <i class="ph ph-arrows-split"></i>
                </div>
                <div style="min-width: 0;">
                    <div class="msf-hero-title-row">
                        <h2 class="msf-hero-title" id="msfModalTitle">Configure Movement Type &amp; Route</h2>
                        <span class="msf-card-code" id="msfHeroCodeChip">NEW-ROUTE</span>
                        <span class="msf-kind-indicator inbound" id="msfHeroKindChip">
                            <span class="msf-kind-dot"></span>
                            <span>Inbound Receipt</span>
                        </span>
                        <span class="msf-status-pill active" id="msfHeroStatusPill">Active</span>
                    </div>
                    <p class="msf-hero-sub" id="msfModalSubtitle">Define operation identity, configure multi-step hand-offs, and assign category rules.</p>
                </div>
            </div>

            <div class="msf-drawer-head-actions">
                <div class="msf-chain-pill ok" id="msfHeroChainBadge">
                    <i class="ph ph-link"></i>
                    <span>Continuous</span>
                </div>
                <button type="button" class="msf-btn msf-btn-outline msf-btn-sm" id="msfWorkspaceDuplicateBtn" onclick="duplicateEditingMovementType()" style="display: none;" title="Duplicate Route">
                    <i class="ph ph-copy"></i>
                    <span>Duplicate</span>
                </button>
                <button type="button" class="msf-btn msf-btn-danger-outline msf-btn-sm" id="msfWorkspaceDeleteBtn" onclick="deleteEditingMovementType()" style="display: none;" title="Delete Route">
                    <i class="ph ph-trash"></i>
                </button>
                <button type="button" class="msf-drawer-close" onclick="closeMovementTypeModal()" title="Close Drawer (Esc)" aria-label="Close drawer">
                    <i class="ph ph-x"></i>
                </button>
            </div>
        </div>

        <!-- 2. RFQ-Style Tab Navigation Bar -->
        <div class="msf-drawer-tabs-strip">
            <nav class="rfq-nav-tabs-bar msf-drawer-nav" aria-label="Movement Type Configuration Tabs">
                <button type="button" class="rfq-tab-btn msf-page-tab-btn active" data-msf-tab="general" onclick="switchMsfWorkspaceTab('general')">
                    <i class="ph ph-identification-card"></i>
                    <span>General &amp; Operation Spec</span>
                </button>
                <button type="button" class="rfq-tab-btn msf-page-tab-btn" data-msf-tab="pipeline" onclick="switchMsfWorkspaceTab('pipeline')">
                    <i class="ph ph-git-fork"></i>
                    <span>Route Pipeline &amp; Step Sequence</span>
                    <span class="rfq-tab-count msf-tab-count" id="msfTabStepCount">0</span>
                </button>
                <button type="button" class="rfq-tab-btn msf-page-tab-btn" data-msf-tab="rules" onclick="switchMsfWorkspaceTab('rules')">
                    <i class="ph ph-sliders-horizontal"></i>
                    <span>Category Rules &amp; Policies</span>
                    <span class="rfq-tab-count msf-tab-count" id="msfTabRuleCount">All</span>
                </button>
            </nav>
        </div>

        <!-- 3. Scrollable Drawer Body -->
        <form id="msfMovementTypeForm" class="msf-drawer-body" onsubmit="event.preventDefault(); saveMovementType();">
            <input type="hidden" id="msfFormId" value="">

            <!-- TAB 1: GENERAL & OPERATION SPECIFICATION -->
            <div class="msf-page-tab-pane active" id="msfPaneGeneral">
                <div class="msf-bento-card">
                    <div class="msf-bento-head">
                        <span class="msf-bento-title">
                            <i class="ph ph-identification-card"></i>
                            <span>Operation Identity &amp; Facility Assignment</span>
                        </span>
                        <span class="msf-bento-badge">Required Master Fields</span>
                    </div>
                    <div class="msf-bento-body">
                        <div class="msf-form-group" style="margin-bottom: 14px;">
                            <label class="msf-label">Operation Classification <span class="req">*</span></label>
                            <div class="msf-kind-selector-grid" id="msfKindSelectorCards">
                                <button type="button" class="msf-kind-select-card active" data-kind-val="Inbound Receipt" onclick="selectModalOperationKind('Inbound Receipt')">
                                    <div class="msf-kind-select-head">
                                        <span class="msf-kind-select-icon inbound"><i class="ph ph-arrow-down-left"></i></span>
                                        <span class="msf-kind-select-title">Inbound Receipt</span>
                                    </div>
                                    <span class="msf-kind-select-desc">+ Stock In from suppliers or returns</span>
                                </button>

                                <button type="button" class="msf-kind-select-card" data-kind-val="Outbound Dispatch" onclick="selectModalOperationKind('Outbound Dispatch')">
                                    <div class="msf-kind-select-head">
                                        <span class="msf-kind-select-icon outbound"><i class="ph ph-arrow-up-right"></i></span>
                                        <span class="msf-kind-select-title">Outbound Dispatch</span>
                                    </div>
                                    <span class="msf-kind-select-desc">- Stock Out for branch delivery or POS</span>
                                </button>

                                <button type="button" class="msf-kind-select-card" data-kind-val="Internal Transfer" onclick="selectModalOperationKind('Internal Transfer')">
                                    <div class="msf-kind-select-head">
                                        <span class="msf-kind-select-icon transfer"><i class="ph ph-arrows-left-right"></i></span>
                                        <span class="msf-kind-select-title">Internal Transfer</span>
                                    </div>
                                    <span class="msf-kind-select-desc">Bin-to-bin relocation or staging move</span>
                                </button>

                                <button type="button" class="msf-kind-select-card" data-kind-val="Stock Adjustment" onclick="selectModalOperationKind('Stock Adjustment')">
                                    <div class="msf-kind-select-head">
                                        <span class="msf-kind-select-icon adjustment"><i class="ph ph-trash"></i></span>
                                        <span class="msf-kind-select-title">Adjustment / Scrap</span>
                                    </div>
                                    <span class="msf-kind-select-desc">Spoilage write-offs or cycle counts</span>
                                </button>
                            </div>

                            <select id="msfFormKind" class="msf-select" style="display: none;" onchange="onModalKindChange()">
                                <option value="Inbound Receipt">Inbound Receipt (+ Stock In)</option>
                                <option value="Outbound Dispatch">Outbound Dispatch (- Stock Out)</option>
                                <option value="Internal Transfer">Internal Transfer (Relocation)</option>
                                <option value="Stock Adjustment">Adjustment / Scrap (Write-Off)</option>
                            </select>
                        </div>

                        <div class="msf-form-grid-2">
                            <div class="msf-form-group">
                                <label class="msf-label" for="msfFormName">Operation Name <span class="req">*</span></label>
                                <input type="text" id="msfFormName" class="msf-input" placeholder="e.g. Vendor Goods Receipt (Dry Goods)" required oninput="updateLivePreview()">
                            </div>
                            <div class="msf-form-group">
                                <label class="msf-label" for="msfFormCode">Short Code <span class="req">*</span> <span class="msf-hint">(e.g. WH-MAIN-IN)</span></label>
                                <input type="text" id="msfFormCode" class="msf-input mono" placeholder="e.g. WH-MAIN-IN" required oninput="this.value = this.value.toUpperCase().replace(/[^A-Z0-9-]/g, ''); updateLivePreview();">
                            </div>
                            <div class="msf-form-group">
                                <label class="msf-label" for="msfFormWarehouse">Target Warehouse Facility <span class="req">*</span></label>
                                <select id="msfFormWarehouse" class="msf-select" required onchange="onModalWarehouseChange()">
                                    <!-- Populated dynamically -->
                                </select>
                            </div>
                            <div class="msf-form-group">
                                <label class="msf-label" for="msfFormTriggerDoc">Source ERP Document Trigger</label>
                                <select id="msfFormTriggerDoc" class="msf-select" onchange="updateLivePreview()">
                                    <option value="PO Goods Receipt (GRN)">PO Goods Receipt (GRN)</option>
                                    <option value="POS / Sales Order Dispatch">POS / Sales Order Dispatch</option>
                                    <option value="Branch Transfer Requisition">Branch Transfer Requisition</option>
                                    <option value="Internal Bin Relocation">Internal Bin Relocation</option>
                                    <option value="Cycle Count / Scrap Write-Off">Cycle Count / Scrap Write-Off</option>
                                    <option value="Vendor Return (RMA)">Vendor Return (RMA)</option>
                                </select>
                            </div>
                            <div class="msf-form-group full">
                                <label class="msf-label" for="msfFormHandlingNote">Operator Handling &amp; Compliance Instructions</label>
                                <textarea id="msfFormHandlingNote" class="msf-textarea" rows="2" placeholder="e.g. Enforce FEFO expiry verification &amp; core temperature check below -18°C before put-away..." oninput="updateLivePreview()"></textarea>
                            </div>
                        </div>

                        <div class="msf-tab-footer-cta">
                            <label class="msf-switch-card">
                                <input type="checkbox" id="msfFormIsActive" checked onchange="updateLivePreview()">
                                <div>
                                    <div class="msf-switch-title">Operation Active for Warehouse Execution</div>
                                    <div class="msf-switch-desc">Inactive movement types are hidden from handheld scanners and automatic triggers.</div>
                                </div>
                            </label>
                            <button type="button" class="msf-btn msf-btn-secondary" onclick="switchMsfWorkspaceTab('pipeline')">
                                <span>Next: Route Pipeline &amp; Steps</span>
                                <i class="ph ph-arrow-right"></i>
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Live Operation Blueprint Card -->
                <div class="msf-bento-card">
                    <div class="msf-bento-head">
                        <span class="msf-bento-title"><i class="ph ph-clipboard-text"></i><span>Live Operation Blueprint</span></span>
                        <span class="msf-bento-badge" id="msfSummaryActivePill">Active</span>
                    </div>
                    <div class="msf-bento-body">
                        <div class="msf-summary-rows-2col">
                            <div class="msf-summary-row"><span>Operation Code</span><strong class="mono" id="msfSumCode">—</strong></div>
                            <div class="msf-summary-row"><span>Target Facility</span><strong id="msfSumWarehouse">—</strong></div>
                            <div class="msf-summary-row"><span>Operation Kind</span><strong id="msfSumKind">—</strong></div>
                            <div class="msf-summary-row"><span>Ledger Effect</span><strong id="msfSumEffect">—</strong></div>
                            <div class="msf-summary-row"><span>ERP Trigger</span><strong id="msfSumTrigger">—</strong></div>
                            <div class="msf-summary-row"><span>Category Scope</span><strong id="msfSumCategories">All Categories</strong></div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- TAB 2: ROUTE PIPELINE & STEP SEQUENCE -->
            <div class="msf-page-tab-pane" id="msfPanePipeline">
                <div class="msf-bento-card">
                    <div class="msf-bento-head">
                        <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                            <span class="msf-bento-title">
                                <i class="ph ph-flow-arrow"></i>
                                <span>Live Route Pipeline</span>
                            </span>
                            <span class="msf-chain-pill ok" id="msfChainStatusBanner">
                                <i class="ph ph-check-circle"></i>
                                <span>Continuous Handoffs</span>
                            </span>
                        </div>

                        <div class="msf-presets-bar">
                            <button type="button" class="msf-preset-btn" onclick="applyRoutePreset('1-Step Direct')">
                                <i class="ph ph-arrow-right"></i> 1-Step
                            </button>
                            <button type="button" class="msf-preset-btn" onclick="applyRoutePreset('2-Step Staged')">
                                <i class="ph ph-arrows-split"></i> 2-Step
                            </button>
                            <button type="button" class="msf-preset-btn" onclick="applyRoutePreset('3-Step Quality Check')">
                                <i class="ph ph-shield-check"></i> 3-Step QA
                            </button>
                            <button type="button" class="msf-btn msf-btn-outline msf-btn-sm" id="msfAutoChainBtn" onclick="autoChainModalSteps()" title="Sync each step's Origin Area to match the previous step's Destination Area">
                                <i class="ph ph-link"></i>
                                <span>Auto-Chain</span>
                            </button>
                        </div>
                    </div>

                    <div class="msf-bento-body">
                        <!-- Live Draggable Pipeline Preview -->
                        <div class="msf-modal-route-preview" id="msfModalRoutePreview">
                            <!-- Populated by updateModalRoutePreview() -->
                        </div>

                        <!-- Draggable Step Sequence Builder -->
                        <div class="msf-steps-toolbar">
                            <span class="msf-steps-toolbar-title">
                                <i class="ph ph-dots-six-vertical"></i>
                                <span>Step Sequence &amp; Scanner Checkpoints (Drag cards or use arrows to reorder)</span>
                            </span>
                            <button type="button" class="msf-btn msf-btn-secondary msf-btn-sm" onclick="addNewStepToModal()">
                                <i class="ph ph-plus"></i>
                                <span>Add Next Step</span>
                            </button>
                        </div>

                        <div class="msf-steps-container" id="msfModalStepsContainer">
                            <!-- Populated dynamically by renderModalSteps() -->
                        </div>
                    </div>
                </div>

                <!-- Topology Diagnostics Card -->
                <div class="msf-bento-card">
                    <div class="msf-bento-head">
                        <span class="msf-bento-title"><i class="ph ph-git-commit"></i><span>Topology Diagnostics</span></span>
                    </div>
                    <div class="msf-bento-body">
                        <div class="msf-summary-rows-2col">
                            <div class="msf-summary-row"><span>Total Steps</span><strong id="msfSumSteps">0 Steps</strong></div>
                            <div class="msf-summary-row"><span>Chain Continuity</span><strong id="msfSumChain">Continuous</strong></div>
                            <div class="msf-summary-row"><span>Initial Origin</span><strong id="msfDiagOrigin">—</strong></div>
                            <div class="msf-summary-row"><span>Final Destination</span><strong id="msfDiagDest">—</strong></div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- TAB 3: CATEGORY AUTO-ROUTING & EXECUTION POLICIES -->
            <div class="msf-page-tab-pane" id="msfPaneRules">
                <div class="msf-bento-card">
                    <div class="msf-bento-head">
                        <span class="msf-bento-title">
                            <i class="ph ph-tag"></i>
                            <span>Product Categories Covered by This Route</span>
                        </span>
                        <button type="button" class="msf-btn msf-btn-outline msf-btn-sm" onclick="clearModalCategories()">
                            <span>Reset to All Categories</span>
                        </button>
                    </div>
                    <div class="msf-bento-body">
                        <p class="msf-field-help" style="margin: 0 0 12px 0;">
                            Select specific product categories to automatically route matching SKUs through this operation's checkpoints. Leave unselected to apply across all categories.
                        </p>
                        <div class="msf-category-chips-grid" id="msfCategoryRulesGrid">
                            <!-- Populated dynamically by renderModalCategoryChips() -->
                        </div>
                    </div>
                </div>

                <div class="msf-bento-card">
                    <div class="msf-bento-head">
                        <span class="msf-bento-title">
                            <i class="ph ph-sliders"></i>
                            <span>Allocation &amp; Exception Policies</span>
                        </span>
                        <span class="msf-bento-badge">Execution Governance</span>
                    </div>
                    <div class="msf-bento-body">
                        <div class="msf-form-grid-2">
                            <div class="msf-form-group">
                                <label class="msf-label" for="msfFormAllocation">Bin Removal / Put-Away Strategy</label>
                                <select id="msfFormAllocation" class="msf-select" onchange="updateLivePreview()">
                                    <option value="FEFO (Earliest Expiry First)">FEFO — Earliest Expiry First (Perishables)</option>
                                    <option value="FIFO (Oldest Receipt First)">FIFO — Oldest Receipt First (Standard)</option>
                                    <option value="Closest Available Bin">Closest Available Bin (Fastest Pick)</option>
                                </select>
                            </div>
                            <div class="msf-form-group">
                                <label class="msf-label" for="msfFormShortagePolicy">Step Quantity Variance Policy</label>
                                <select id="msfFormShortagePolicy" class="msf-select" onchange="updateLivePreview()">
                                    <option value="Create Backorder">Allow Partial &amp; Create Backorder</option>
                                    <option value="Cancel Remainder">Allow Partial &amp; Cancel Remainder</option>
                                    <option value="Strict Full Qty">Require Full Scheduled Quantity</option>
                                </select>
                            </div>
                        </div>

                        <div class="msf-summary-rows-2col" style="margin-top: 12px; padding-top: 12px; border-top: 1px solid #f1f5f9;">
                            <div class="msf-summary-row"><span>Allocation Rule</span><strong id="msfRuleSumAlloc">FEFO (Earliest Expiry First)</strong></div>
                            <div class="msf-summary-row"><span>Shortage Policy</span><strong id="msfRuleSumShortage">Create Backorder</strong></div>
                            <div class="msf-summary-row"><span>Category Filter</span><strong id="msfRuleSumCats">All Categories</strong></div>
                        </div>
                    </div>
                </div>
            </div>

        </form>

        <!-- 4. Sticky Drawer Footer -->
        <div class="msf-drawer-footer">
            <div class="msf-drawer-footer-metrics">
                <span class="msf-footer-stat"><strong id="msfMetricStepCount">0</strong> Steps</span>
                <span class="msf-footer-sep">·</span>
                <span class="msf-footer-stat"><strong id="msfMetricScanCount">0</strong> Scans</span>
                <span class="msf-footer-sep">·</span>
                <span class="msf-footer-stat">Chain: <strong id="msfMetricChainState">OK</strong></span>
            </div>

            <div class="msf-drawer-footer-actions">
                <button type="button" class="msf-btn msf-btn-outline" onclick="closeMovementTypeModal()">Cancel</button>
                <button type="button" class="msf-btn msf-btn-primary" onclick="saveMovementType()">
                    <i class="ph ph-floppy-disk"></i>
                    <span>Save Movement Type &amp; Route</span>
                </button>
            </div>
        </div>

    </aside>

</div>
@endsection
