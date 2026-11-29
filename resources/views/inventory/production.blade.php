@extends('layouts.app')

@section('title', 'Production & Process Manufacturing - Restaurant Management System')

@push('styles')
    @vite('resources/css/modules/production.css')
@endpush

@push('blade-data')
<script>
    window.ProductionConfig = Object.freeze({
        csrfToken: @json(csrf_token()),
        routes: {
            createProductionBatch: @json(route('inventory.api.create-production-batch')),
            productionData: @json(route('inventory.api.production-data')),
            transitionBase: @json(url('/inventory/api/production')),
            traceLot: @json(route('inventory.api.production-trace-lot')),
            cancelProductionBatch: @json(route('inventory.api.cancel-production-batch')),
        },
        data: {
            initialOrders: @json($initialOrders ?? []),
            initialBoms: @json($initialBoms ?? []),
            initialProducts: @json($initialProducts ?? []),
            initialLocations: @json($initialLocations ?? []),
            initialVendors: @json($initialVendors ?? []),
            recentLots: @json($recentLots ?? []),
            initialAnalytics: @json($initialAnalytics ?? []),
            stats: @json($stats ?? []),
        }
    });
</script>
@endpush

@push('scripts')
    @vite('resources/js/modules/production.js')
@endpush

@section('content')
<div class="prd-workspace" id="prdAppRoot">

    {{-- 1. Canonical Parent Header --}}
    <header class="hr-parent-header">
        <div class="hr-parent-title-row">
            <div class="prd-title-group">
                <h1 class="hr-parent-title">
                    <i class="ph ph-factory" aria-hidden="true"></i>
                    <span class="prd-truncate">Production &amp; Process Manufacturing</span>
                </h1>
                <p class="hr-parent-subtitle">
                    Multi-output assembly runs, quality grading, co-products, by-product credits, variant issuance, QC gates &amp; lot traceability.
                </p>
            </div>
            <div class="prd-header-actions">
                <a href="{{ route('inventory.recipe-management') }}" class="prd-chip-link prd-chip-link-secondary">
                    <i class="ph ph-cooking-pot" aria-hidden="true"></i>
                    <span class="prd-btn-label">BOM Config</span>
                </a>
                <a href="{{ route('inventory.product-categories') }}" class="prd-chip-link prd-chip-link-secondary">
                    <i class="ph ph-package" aria-hidden="true"></i>
                    <span class="prd-btn-label">Item Master</span>
                </a>
                <button type="button" class="prd-chip-btn prd-chip-btn-primary" onclick="switchPrdWorkspace('builder')">
                    <i class="ph ph-plus-circle" aria-hidden="true"></i>
                    <span class="prd-btn-label">New Batch Run</span>
                </button>
            </div>
        </div>
    </header>

    {{-- 2. Canonical Workspace Tabs Bar --}}
    <nav class="rfq-nav-tabs-bar" id="prdWorkspaceTabs" aria-label="Production Workspace Tabs">
        <button type="button" class="rfq-tab-btn active" id="btnPrdTabRuns" data-tab="runs" onclick="switchPrdWorkspace('runs')">
            <i class="ph ph-list-dashes" aria-hidden="true"></i>
            <span>Work Orders &amp; Runs</span>
            <span class="rfq-tab-count" id="badgeOrderCount">{{ count($initialOrders ?? []) }}</span>
        </button>
        <button type="button" class="rfq-tab-btn" id="btnPrdTabBuilder" data-tab="builder" onclick="switchPrdWorkspace('builder')">
            <i class="ph ph-cooking-pot" aria-hidden="true"></i>
            <span>New Production Batch (Assembly Run)</span>
        </button>
        <button type="button" class="rfq-tab-btn" id="btnPrdTabQc" data-tab="qc" onclick="switchPrdWorkspace('qc')">
            <i class="ph ph-shield-check" aria-hidden="true"></i>
            <span>QC Hold &amp; Re-Grading</span>
            <span class="rfq-tab-badge" id="badgeQcHoldCount">{{ $stats['qcHoldCount'] ?? 0 }} Hold</span>
        </button>
        <button type="button" class="rfq-tab-btn" id="btnPrdTabAnalytics" data-tab="analytics" onclick="switchPrdWorkspace('analytics')">
            <i class="ph ph-chart-line-up" aria-hidden="true"></i>
            <span>Yield &amp; Grade Analytics</span>
        </button>
    </nav>

    {{-- =======================================================================
         TAB 1: WORK ORDERS & RUNS
         ======================================================================= --}}
    <section id="prdTabRuns" class="rfq-tab-pane" role="tabpanel">
        <div class="rfq-kpi-grid" aria-label="Production Summary Metrics">
            <button type="button" class="rfq-kpi-card" style="text-align: left; cursor: pointer;" onclick="filterOrdersByStatus('COMPLETED')">
                <div class="rfq-kpi-header">
                    <span class="rfq-kpi-label">Completed Runs</span>
                    <span class="rfq-kpi-icon awarded"><i class="ph ph-check-circle" aria-hidden="true"></i></span>
                </div>
                <div class="rfq-kpi-val" id="kpiCompletedRuns">{{ $stats['completedBatches'] ?? 0 }}</div>
                <div class="rfq-kpi-sub">Posted to ledger &amp; stock</div>
            </button>
            <button type="button" class="rfq-kpi-card" style="text-align: left; cursor: pointer;" onclick="filterOrdersByStatus('ALL')">
                <div class="rfq-kpi-header">
                    <span class="rfq-kpi-label">Avg. Yield Efficiency</span>
                    <span class="rfq-kpi-icon"><i class="ph ph-gauge" aria-hidden="true"></i></span>
                </div>
                <div class="rfq-kpi-val" id="kpiYieldEff">{{ number_format($stats['avgYieldEfficiency'] ?? 100, 1) }}%</div>
                <div class="rfq-kpi-sub">Actual good vs planned qty</div>
            </button>
            <button type="button" class="rfq-kpi-card" style="text-align: left; cursor: pointer;" onclick="switchPrdWorkspace('qc')">
                <div class="rfq-kpi-header">
                    <span class="rfq-kpi-label">QC Hold Batches</span>
                    <span class="rfq-kpi-icon awaiting"><i class="ph ph-hourglass-high" aria-hidden="true"></i></span>
                </div>
                <div class="rfq-kpi-val" id="kpiQcHold">{{ $stats['qcHoldCount'] ?? 0 }}</div>
                <div class="rfq-kpi-sub">Awaiting QA inspection release</div>
            </button>
            <div class="rfq-kpi-card">
                <div class="rfq-kpi-header">
                    <span class="rfq-kpi-label">Net Production Valuation</span>
                    <span class="rfq-kpi-icon"><i class="ph ph-currency-circle-dollar" aria-hidden="true"></i></span>
                </div>
                <div class="rfq-kpi-val" id="kpiNetValuation">&#8369;{{ number_format($stats['totalProductionValuation'] ?? 0, 2) }}</div>
                <div class="rfq-kpi-sub">After by-product credits</div>
            </div>
        </div>

        <div class="prd-toolbar">
            <div style="display: flex; align-items: center; gap: 8px; flex: 1; min-width: 0;">
                <div class="prd-search-box">
                    <i class="ph ph-magnifying-glass" aria-hidden="true"></i>
                    <input type="text" id="prdSearchInput" class="prd-search-input" aria-label="Search batches, lots, SKUs, or grades" placeholder="Search batch #, lot #, SKU, grade..." oninput="renderProductionOrders()">
                </div>
                <select id="prdStatusFilter" class="prd-select prd-select-sm" style="max-width: 175px;" aria-label="Filter work orders by status" onchange="renderProductionOrders()">
                    <option value="ALL">All Statuses</option>
                    <option value="COMPLETED">Completed</option>
                    <option value="QC_HOLD">QC Hold (Quarantine)</option>
                    <option value="IN_PROGRESS">In Progress</option>
                    <option value="PLANNED">Planned</option>
                    <option value="CANCELLED">Cancelled</option>
                </select>
            </div>
            <div style="display: flex; align-items: center; gap: 8px;">
                <button type="button" class="prd-chip-btn prd-chip-btn-secondary is-sm" onclick="fetchLiveProductionData()">
                    <i class="ph ph-arrows-clockwise" aria-hidden="true"></i>
                    <span>Sync</span>
                </button>
            </div>
        </div>

        <div class="prd-table-wrap">
            <table class="prd-table">
                <thead>
                    <tr>
                        <th style="width: 36px;"></th>
                        <th>Batch / Lot #</th>
                        <th>Primary Product &amp; Multi-Outputs</th>
                        <th>Work Center / Alloc</th>
                        <th class="prd-num">Planned</th>
                        <th class="prd-num">Good + Scrap</th>
                        <th style="text-align: center;">Efficiency</th>
                        <th class="prd-num">Net Batch Cost</th>
                        <th>Status / QC</th>
                        <th style="text-align: right;">Actions</th>
                    </tr>
                </thead>
                <tbody id="prdOrdersTbody"></tbody>
            </table>
        </div>
    </section>

    {{-- =======================================================================
         TAB 2: NEW PRODUCTION BATCH (ASSEMBLY RUN STUDIO)
         ======================================================================= --}}
    <section id="prdTabBuilder" class="rfq-tab-pane" role="tabpanel" style="display: none;">

        {{-- Execution Step Strip --}}
        <div class="prd-stepper" aria-label="Production Run Steps">
            <div class="prd-step-pill"><span class="prd-step-num">1</span><span>Select BOM &amp; Batch Scale</span></div>
            <div class="prd-step-pill"><span class="prd-step-num">2</span><span>Issue Variants &amp; Lots</span></div>
            <div class="prd-step-pill"><span class="prd-step-num">3</span><span>Report Grades, By-Products &amp; Scrap</span></div>
            <div class="prd-step-pill"><span class="prd-step-num">4</span><span>Cost Split, QC &amp; Post</span></div>
        </div>

        <div class="prd-deficit-banner" id="prdDeficitBanner">
            <i class="ph ph-warning-circle" style="font-size: 18px; flex-shrink: 0;" aria-hidden="true"></i>
            <div id="prdDeficitDesc">Insufficient raw material stock detected for one or more ingredients.</div>
        </div>

        <div class="prd-studio-layout">
            {{-- Main Builder Canvas --}}
            <div class="prd-studio-main">

                {{-- Card 1: Recipe & Batch Setup (4 core controls + collapsible metadata) --}}
                <div class="prd-card">
                    <div class="prd-card-head">
                        <h3 class="prd-card-title">
                            <i class="ph ph-sliders" aria-hidden="true"></i>
                            <span>1. Recipe &amp; Work Order Header</span>
                        </h3>
                        <button type="button" class="prd-chip-btn prd-chip-btn-secondary is-sm" onclick="resetBuilderForm()">
                            <i class="ph ph-arrow-counter-clockwise" aria-hidden="true"></i>
                            <span>Reset</span>
                        </button>
                    </div>

                    <div class="prd-header-grid">
                        <div class="prd-field">
                            <label for="prdBomPickerTrigger">Target BOM Formula <span style="color:#dc2626;">*</span></label>
                            <button type="button"
                                    id="prdBomPickerTrigger"
                                    class="prd-picker-trigger"
                                    aria-haspopup="listbox"
                                    aria-expanded="false"
                                    onclick="openPrdPicker({ target: 'bom' }, this, event)">
                                <span class="prd-picker-text is-placeholder" id="prdBomPickerLabel">Select BOM recipe...</span>
                                <i class="ph ph-caret-down" aria-hidden="true"></i>
                            </button>
                            <input type="hidden" id="prdSelectedBomId" value="">
                        </div>

                        <div class="prd-field">
                            <label for="prdPlannedQty">Batch Target Qty <span style="color:#dc2626;">*</span></label>
                            <div style="display: flex; align-items: center; gap: 6px;">
                                <input type="number" id="prdPlannedQty" class="prd-input prd-num" min="0.01" step="any" value="10" oninput="handlePlannedQtyChanged()">
                                <span id="prdPlannedUomChip" class="prd-meta-chip" style="height: 36px; box-sizing: border-box;">PCS</span>
                            </div>
                        </div>

                        <div class="prd-field">
                            <label for="prdTargetStatus">Execution Action</label>
                            <select id="prdTargetStatus" class="prd-select" onchange="handleExecutionModeChange()">
                                <option value="COMPLETED">Complete &amp; Post to Stock</option>
                                <option value="QC_HOLD">Complete to QC Hold (Quarantine)</option>
                                <option value="IN_PROGRESS">Start Shop-Floor Run (In Progress)</option>
                                <option value="PLANNED">Save as Planned Work Order</option>
                            </select>
                        </div>

                        <div class="prd-field">
                            <label for="prdDestinationLocation">Destination Warehouse / Bin</label>
                            <select id="prdDestinationLocation" class="prd-select">
                                <option value="">Default Branch Stock</option>
                                @foreach($initialLocations ?? [] as $loc)
                                    <option value="{{ $loc->location_id }}">
                                        {{ $loc->location_name }} ({{ $loc->location_code }}){{ $loc->is_quarantine ? ' [QC]' : '' }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                    </div>

                    <div class="prd-bom-summary-strip" id="prdBomSummaryStrip" hidden>
                        <div style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
                            <span class="prd-meta-chip">BOM: <strong id="dispBomCode">—</strong></span>
                            <span class="prd-meta-chip">Std Yield: <strong id="dispBomYield">—</strong></span>
                            <span class="prd-meta-chip">Scale: <strong id="dispBatchMultiplier">1.0x</strong></span>
                            <span class="prd-meta-chip">Shelf Life: <strong id="dispBomShelfLife">7d</strong></span>
                        </div>
                        <span style="font-size: 11px; color: #64748b;" id="dispBomInstructions"></span>
                    </div>

                    <details class="prd-optional-details">
                        <summary>
                            <span><i class="ph ph-wrench" aria-hidden="true"></i> Work Center, Dates, Subcontracting/Tolling &amp; Downtime Log</span>
                            <span style="font-size: 11px; font-weight: 500; color: #64748b;">Optional shop-floor metadata</span>
                        </summary>
                        <div class="prd-optional-grid">
                            <div class="prd-field">
                                <label for="prdKitchenStation">Work Center / Prep Line</label>
                                <input type="text" id="prdKitchenStation" class="prd-input prd-input-sm" value="Central Commissary - Line 1">
                            </div>
                            <div class="prd-field">
                                <label for="prdProductionDate">Production Date</label>
                                <input type="date" id="prdProductionDate" class="prd-input prd-input-sm" value="{{ date('Y-m-d') }}">
                            </div>
                            <div class="prd-field">
                                <label for="prdExpiryDate">Expiry Date</label>
                                <input type="date" id="prdExpiryDate" class="prd-input prd-input-sm">
                            </div>
                            <div class="prd-field">
                                <label for="prdExecutionMode">Material Issue Mode</label>
                                <select id="prdExecutionMode" class="prd-select prd-select-sm">
                                    <option value="BACKFLUSH">Auto-Backflush on Completion</option>
                                    <option value="MANUAL_ISSUE">Manual Lot Picking</option>
                                </select>
                            </div>
                            <div class="prd-field">
                                <label for="prdProducedBy">Lead Operator / Chef</label>
                                <input type="text" id="prdProducedBy" class="prd-input prd-input-sm" value="{{ auth()->user()->name ?? 'Production Operator' }}">
                            </div>
                            <div class="prd-field">
                                <label for="prdVerifiedBy">QA / Supervisor</label>
                                <input type="text" id="prdVerifiedBy" class="prd-input prd-input-sm" aria-label="QA or supervisor sign-off" placeholder="Optional QA sign-off">
                            </div>
                            <div class="prd-field">
                                <label for="prdSubcontractorId">Subcontractor / Tolling Vendor</label>
                                <select id="prdSubcontractorId" class="prd-select prd-select-sm">
                                    <option value="">In-House Production (None)</option>
                                    @foreach($initialVendors ?? [] as $v)
                                        <option value="{{ $v->id }}">{{ $v->trade_name ?: $v->legal_name }} ({{ $v->vendor_code }})</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="prd-field">
                                <label for="prdDowntimeMinutes">Downtime (mins) &amp; Reason</label>
                                <div style="display: flex; gap: 4px;">
                                    <input type="number" id="prdDowntimeMinutes" class="prd-input prd-input-sm prd-num" style="width: 72px;" min="0" value="0" aria-label="Downtime minutes" placeholder="0">
                                    <input type="text" id="prdDowntimeReason" class="prd-input prd-input-sm" aria-label="Downtime reason" placeholder="Reason (Sanitation, etc.)">
                                </div>
                            </div>
                            <div class="prd-field">
                                <label for="prdLaborCostOverride">Labor Cost (&#8369;)</label>
                                <input type="number" id="prdLaborCostOverride" class="prd-input prd-input-sm prd-num" min="0" step="0.01" value="0.00" oninput="recalculateProductionAccounting()">
                            </div>
                            <div class="prd-field">
                                <label for="prdOverheadCostOverride">Factory Overhead (&#8369;)</label>
                                <input type="number" id="prdOverheadCostOverride" class="prd-input prd-input-sm prd-num" min="0" step="0.01" value="0.00" oninput="recalculateProductionAccounting()">
                            </div>
                            <div class="prd-field" style="grid-column: span 2;">
                                <label for="prdQualityNotes">Batch Sensory &amp; Run Notes</label>
                                <input type="text" id="prdQualityNotes" class="prd-input prd-input-sm" aria-label="Batch sensory and run notes" placeholder="Brix check, temperature log, yield notes...">
                            </div>
                        </div>
                    </details>
                </div>

                {{-- Card 2: Raw Material Issuance, Brand/Variant Selection & Lot Traceability --}}
                <div class="prd-card">
                    <div class="prd-card-head">
                        <h3 class="prd-card-title">
                            <i class="ph ph-flask" aria-hidden="true"></i>
                            <span>2. Raw Material Issuance, Variants &amp; Lot Traceability</span>
                        </h3>
                        <div style="display: flex; align-items: center; gap: 8px;">
                            <span class="prd-meta-chip" id="dispIngredientCountBadge">0 Components</span>
                            <button type="button" class="prd-chip-btn prd-chip-btn-secondary is-sm" onclick="addSubstituteComponentRow()">
                                <i class="ph ph-swap" aria-hidden="true"></i>
                                <span>Add Substitute</span>
                            </button>
                        </div>
                    </div>

                    <div class="prd-table-wrap">
                        <table class="prd-table" id="prdComponentsTable" style="min-width: 820px;">
                            <thead>
                                <tr>
                                    <th style="width: 24%;">Component &amp; Brand/Variant</th>
                                    <th class="prd-num" style="width: 10%;">Std Qty</th>
                                    <th class="prd-num" style="width: 11%;">Actual Qty</th>
                                    <th style="width: 14%;">UOM</th>
                                    <th style="width: 13%;">Source Lot #</th>
                                    <th class="prd-num" style="width: 10%;">On-Hand</th>
                                    <th class="prd-num" style="width: 9%;">Unit Cost</th>
                                    <th class="prd-num" style="width: 9%;">Total</th>
                                    <th style="width: 34px;"></th>
                                </tr>
                            </thead>
                            <tbody id="prdComponentsTbody">
                                <tr>
                                    <td colspan="9" style="text-align: center; padding: 28px; color: #64748b;">
                                        Select a BOM formula above to populate scaled raw materials, brand/pack variants, and FEFO lot suggestions.
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                {{-- Card 3: Multi-Output Reporting, Grading, Co-Products, By-Products & Scrap --}}
                <div class="prd-card">
                    <div class="prd-card-head">
                        <h3 class="prd-card-title">
                            <i class="ph ph-git-branch" aria-hidden="true"></i>
                            <span>3. Multi-Output, Quality Grading, By-Products &amp; Scrap</span>
                        </h3>
                        <div class="prd-alloc-tabs" role="group" aria-label="Joint Cost Allocation Method">
                            <button type="button" class="prd-alloc-btn is-active" data-alloc="FIXED_PCT" onclick="setAllocationMethod('FIXED_PCT')">Fixed %</button>
                            <button type="button" class="prd-alloc-btn" data-alloc="WEIGHT" onclick="setAllocationMethod('WEIGHT')">Weight / Qty</button>
                            <button type="button" class="prd-alloc-btn" data-alloc="NRV" onclick="setAllocationMethod('NRV')">Market Value (NRV)</button>
                            <button type="button" class="prd-alloc-btn" data-alloc="SHARED_GRADE" onclick="setAllocationMethod('SHARED_GRADE')">Equal Grade Cost</button>
                        </div>
                    </div>

                    <div style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
                        <button type="button" class="prd-chip-btn prd-chip-btn-secondary is-sm" onclick="addProductionOutputRow({ output_type: 'QUALITY_GRADE', grade_label: 'Grade B (Local)' })">
                            <i class="ph ph-medal" aria-hidden="true"></i>
                            <span>+ Quality Grade</span>
                        </button>
                        <button type="button" class="prd-chip-btn prd-chip-btn-secondary is-sm" onclick="addProductionOutputRow({ output_type: 'CO_PRODUCT' })">
                            <i class="ph ph-intersect" aria-hidden="true"></i>
                            <span>+ Co-Product</span>
                        </button>
                        <button type="button" class="prd-chip-btn prd-chip-btn-secondary is-sm" onclick="addProductionOutputRow({ output_type: 'BY_PRODUCT', disposition: 'INVENTORY', salvage_unit_value: 0 })">
                            <i class="ph ph-recycle" aria-hidden="true"></i>
                            <span>+ By-Product (Credit)</span>
                        </button>
                        <button type="button" class="prd-chip-btn prd-chip-btn-secondary is-sm" onclick="addProductionOutputRow({ output_type: 'SCRAP', disposition: 'WASTE_DISPOSAL', scrap_reason_code: 'SHRINKAGE' })">
                            <i class="ph ph-trash-simple" aria-hidden="true"></i>
                            <span>+ Scrap / Shrinkage</span>
                        </button>
                    </div>

                    <div class="prd-table-wrap">
                        <table class="prd-table" id="prdOutputsTable" style="min-width: 860px;">
                            <thead>
                                <tr>
                                    <th style="width: 14%;">Role</th>
                                    <th style="width: 24%;">Output Item (SKU) &amp; Grade Tag</th>
                                    <th class="prd-num" style="width: 10%;">Actual Qty</th>
                                    <th style="width: 14%;">UOM</th>
                                    <th class="prd-num" style="width: 11%;">Alloc % / Salvage</th>
                                    <th style="width: 15%;">Disposition / Reason</th>
                                    <th class="prd-num" style="width: 12%;">Unit Cost</th>
                                    <th style="width: 34px;"></th>
                                </tr>
                            </thead>
                            <tbody id="prdOutputsTbody">
                                <tr>
                                    <td colspan="8" style="text-align: center; padding: 24px; color: #64748b;">
                                        Select a BOM above to auto-load Primary, Quality Grade, Co-Product &amp; By-Product lines.
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    {{-- Rule-Based Auto-Grading QC Panel --}}
                    <details class="prd-optional-details">
                        <summary>
                            <span><i class="ph ph-microscope" aria-hidden="true"></i> QC Lab Inspection &amp; Rule-Based Auto-Grading</span>
                            <span id="dispAutoGradePill" class="prd-pill is-grade">Grade A (Export)</span>
                        </summary>
                        <div class="prd-optional-grid" style="align-items: end;">
                            <div class="prd-field">
                                <label for="qcDefectPct">Defect %</label>
                                <input type="number" id="qcDefectPct" class="prd-input prd-input-sm prd-num" min="0" max="100" step="0.1" value="1.5" oninput="evaluateAutoGrade()">
                            </div>
                            <div class="prd-field">
                                <label for="qcBrix">Brix / Sugar (&deg;)</label>
                                <input type="number" id="qcBrix" class="prd-input prd-input-sm prd-num" min="0" max="100" step="0.1" value="16.0" oninput="evaluateAutoGrade()">
                            </div>
                            <div class="prd-field">
                                <label for="qcMoisturePct">Moisture %</label>
                                <input type="number" id="qcMoisturePct" class="prd-input prd-input-sm prd-num" min="0" max="100" step="0.1" value="78.0" oninput="evaluateAutoGrade()">
                            </div>
                            <div class="prd-field">
                                <button type="button" class="prd-chip-btn prd-chip-btn-secondary is-sm" style="height: 31px; width: 100%; justify-content: center;" onclick="applyAutoGradeToPrimary()">
                                    <i class="ph ph-sparkle" aria-hidden="true"></i>
                                    <span>Apply Grade Tag</span>
                                </button>
                            </div>
                            <div style="grid-column: 1 / -1; font-size: 11.5px; color: #475569;" id="dispAutoGradeReason">
                                Rule check: Defect &le; 3%, Brix &ge; 14&deg; &rarr; Export Grade A.
                            </div>
                        </div>
                    </details>
                </div>
            </div>

            {{-- Right Sticky Cost & Mass Balance Accounting Panel --}}
            <aside class="prd-studio-sidebar">
                <div class="prd-card">
                    <div class="prd-card-head">
                        <h3 class="prd-card-title">
                            <i class="ph ph-calculator" aria-hidden="true"></i>
                            <span>Cost &amp; Mass Balance</span>
                        </h3>
                        <span class="prd-pill is-primary" id="dispYieldEfficiency">100.0% Yield</span>
                    </div>

                    <div class="prd-radar-grid">
                        <div class="prd-radar-box">
                            <div class="prd-radar-lbl">Raw Materials</div>
                            <div class="prd-radar-val" id="dispTotalRawCost">&#8369;0.00</div>
                        </div>
                        <div class="prd-radar-box">
                            <div class="prd-radar-lbl">Labor + Overhead</div>
                            <div class="prd-radar-val" id="dispLaborOverheadCost">&#8369;0.00</div>
                        </div>
                        <div class="prd-radar-box">
                            <div class="prd-radar-lbl">By-Product Credit</div>
                            <div class="prd-radar-val" style="color: #047857;" id="dispByproductCredit">-&#8369;0.00</div>
                        </div>
                        <div class="prd-radar-box">
                            <div class="prd-radar-lbl">Net Allocatable Cost</div>
                            <div class="prd-radar-val" style="color: var(--prd-accent);" id="dispNetBatchCost">&#8369;0.00</div>
                        </div>
                    </div>

                    <div style="display: flex; flex-direction: column; gap: 6px; font-size: 11.5px; border-top: 1px solid #f1f5f9; padding-top: 8px;">
                        <div style="display: flex; justify-content: space-between; font-weight: 700; color: #334155;">
                            <span>Output Mass Recovery</span>
                            <span id="dispMassSummary">0 Good / 0 Scrap</span>
                        </div>
                        <div class="prd-mass-bar-track" id="dispMassBarTrack">
                            <div style="width: 100%; background: var(--prd-grad);"></div>
                        </div>
                    </div>

                    <div style="display: flex; flex-direction: column; gap: 6px; border-top: 1px solid #f1f5f9; padding-top: 8px;">
                        <div style="font-size: 11px; font-weight: 700; text-transform: uppercase; color: #64748b;">Unit Cost per Output / Grade</div>
                        <div id="dispPerOutputCostList" style="display: flex; flex-direction: column; gap: 4px; font-size: 12px;">
                            <span style="color: #94a3b8;">Select a BOM to preview unit valuation.</span>
                        </div>
                    </div>

                    <label style="display: flex; align-items: center; gap: 8px; font-size: 12px; font-weight: 600; color: #334155; padding: 8px 10px; border-radius: 8px; background: #f8fafc; border: 1px solid #e2e8f0; cursor: pointer;">
                        <input type="checkbox" id="prdAllowShortageOverride" style="accent-color: #e11d48;">
                        <span>Supervisor Override (Allow Stock Shortage)</span>
                    </label>

                    <button type="button" id="btnProduceBatch" class="prd-chip-btn prd-chip-btn-primary" style="max-width: none; width: 100%; height: 42px; justify-content: center; font-size: 13.5px;" onclick="submitProductionBatch()">
                        <i class="ph ph-check-circle" aria-hidden="true"></i>
                        <span id="btnProduceBatchText">Post Production Batch</span>
                    </button>
                </div>
            </aside>
        </div>
    </section>

    {{-- =======================================================================
         TAB 3: QC HOLD & RE-GRADING QUEUE
         ======================================================================= --}}
    <section id="prdTabQc" class="rfq-tab-pane" role="tabpanel" style="display: none;">
        <div class="prd-card">
            <div class="prd-card-head">
                <h3 class="prd-card-title">
                    <i class="ph ph-shield-check" aria-hidden="true"></i>
                    <span>Quarantine / QC Hold Queue (Pending Inspection Release)</span>
                </h3>
            </div>
            <div class="prd-table-wrap">
                <table class="prd-table">
                    <thead>
                        <tr>
                            <th>Batch / Lot #</th>
                            <th>Product &amp; Outputs</th>
                            <th>Production Date</th>
                            <th>QC Metrics</th>
                            <th class="prd-num">Held Cost Value</th>
                            <th style="text-align: right;">Action</th>
                        </tr>
                    </thead>
                    <tbody id="prdQcHoldTbody"></tbody>
                </table>
            </div>
        </div>

        <div class="prd-card">
            <div class="prd-card-head">
                <h3 class="prd-card-title">
                    <i class="ph ph-arrows-left-right" aria-hidden="true"></i>
                    <span>Completed Graded Lots — Shelf-Life Re-Grading &amp; Downgrade</span>
                </h3>
            </div>
            <div class="prd-table-wrap">
                <table class="prd-table">
                    <thead>
                        <tr>
                            <th>Produced Lot #</th>
                            <th>Output Item &amp; Grade</th>
                            <th>Role</th>
                            <th class="prd-num">Quantity</th>
                            <th class="prd-num">Unit Cost</th>
                            <th>Expiry</th>
                            <th style="text-align: right;">Action</th>
                        </tr>
                    </thead>
                    <tbody id="prdRegradeTbody"></tbody>
                </table>
            </div>
        </div>
    </section>

    {{-- =======================================================================
         TAB 4: YIELD, GRADE ANALYTICS & BIDIRECTIONAL LOT TRACEABILITY
         ======================================================================= --}}
    <section id="prdTabAnalytics" class="rfq-tab-pane" role="tabpanel" style="display: none;">
        <div class="rfq-kpi-grid" aria-label="OEE & Manufacturing KPIs">
            <div class="rfq-kpi-card">
                <div class="rfq-kpi-header"><span class="rfq-kpi-label">OEE Score</span><span class="rfq-kpi-icon"><i class="ph ph-lightning" aria-hidden="true"></i></span></div>
                <div class="rfq-kpi-val" id="anOeePct">100.0%</div>
                <div class="rfq-kpi-sub" id="anOeeSub">Avail &times; Perf &times; Quality</div>
            </div>
            <div class="rfq-kpi-card">
                <div class="rfq-kpi-header"><span class="rfq-kpi-label">Availability</span><span class="rfq-kpi-icon awarded"><i class="ph ph-clock" aria-hidden="true"></i></span></div>
                <div class="rfq-kpi-val" id="anAvailPct">100.0%</div>
                <div class="rfq-kpi-sub" id="anDowntimeSub">0 mins logged downtime</div>
            </div>
            <div class="rfq-kpi-card">
                <div class="rfq-kpi-header"><span class="rfq-kpi-label">Performance</span><span class="rfq-kpi-icon"><i class="ph ph-trend-up" aria-hidden="true"></i></span></div>
                <div class="rfq-kpi-val" id="anPerfPct">100.0%</div>
                <div class="rfq-kpi-sub">Total recovery vs planned</div>
            </div>
            <div class="rfq-kpi-card">
                <div class="rfq-kpi-header"><span class="rfq-kpi-label">First-Pass Quality</span><span class="rfq-kpi-icon"><i class="ph ph-seal-check" aria-hidden="true"></i></span></div>
                <div class="rfq-kpi-val" id="anQualPct">100.0%</div>
                <div class="rfq-kpi-sub">Good output vs good + scrap</div>
            </div>
        </div>

        <div class="prd-studio-layout" style="grid-template-columns: 1fr 1fr;">
            <div class="prd-card">
                <div class="prd-card-head">
                    <h3 class="prd-card-title"><i class="ph ph-chart-bar" aria-hidden="true"></i><span>Output &amp; Grade Distribution</span></h3>
                </div>
                <div id="anGradeDistContainer" style="display: flex; flex-direction: column; gap: 10px;"></div>
            </div>

            <div class="prd-card">
                <div class="prd-card-head">
                    <h3 class="prd-card-title"><i class="ph ph-coins" aria-hidden="true"></i><span>Cost per Unit by Output &amp; Grade</span></h3>
                </div>
                <div class="prd-table-wrap">
                    <table class="prd-table">
                        <thead>
                            <tr>
                                <th>SKU / Grade</th>
                                <th>Role</th>
                                <th class="prd-num">Total Qty</th>
                                <th class="prd-num">Avg Unit Cost</th>
                            </tr>
                        </thead>
                        <tbody id="anCostByGradeTbody"></tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="prd-card">
            <div class="prd-card-head">
                <h3 class="prd-card-title"><i class="ph ph-git-commit" aria-hidden="true"></i><span>Bidirectional Batch / Lot Traceability Search</span></h3>
                <div style="display: flex; gap: 8px; align-items: center;">
                    <input type="text" id="prdTraceLotInput" class="prd-input prd-input-sm" style="width: 240px;" aria-label="Lot number or Production work order to trace" placeholder="Enter LOT-FARM-01 or LOT-PRD-...">
                    <button type="button" class="prd-chip-btn prd-chip-btn-primary is-sm" onclick="runLotTraceabilitySearch()">
                        <i class="ph ph-magnifying-glass" aria-hidden="true"></i>
                        <span>Trace Lot</span>
                    </button>
                </div>
            </div>
            <div id="prdTraceResultContainer" style="font-size: 12.5px; color: #64748b;">
                Enter any raw material supplier lot number or finished grade lot number to trace backward to ingredients or forward to finished batches &amp; ledger entries.
            </div>
        </div>
    </section>

    {{-- Reusable Top-Layer Searchable Picker Popover --}}
    <div id="prdPickerPopover" class="prd-picker-popover" role="dialog" aria-label="Search Catalog" hidden>
        <div class="prd-picker-search-wrap">
            <i class="ph ph-magnifying-glass" aria-hidden="true"></i>
            <input type="text" id="prdPickerSearchInput" class="prd-picker-search-input" aria-label="Search BOM, SKU, or item" placeholder="Search BOM, SKU, or item..." autocomplete="off">
        </div>
        <div class="prd-picker-list" id="prdPickerList" role="listbox"></div>
    </div>

    <div class="prd-toast-container" id="prdToastContainer" aria-live="polite"></div>
</div>

{{-- MODAL: PRINTABLE MULTI-OUTPUT WORK ORDER TICKET --}}
<div class="prd-modal-backdrop" id="prdTicketModal">
    <div class="prd-modal-content" id="printableBatchTicket">
        <div style="padding: 18px 22px; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center;">
            <div>
                <h3 style="margin: 0; font-size: 16px; font-weight: 800; color: #0f172a;" id="modalTicketTitle">Manufacturing Work Order Ticket</h3>
                <span style="font-size: 12px; color: #64748b;" id="modalTicketBatchNo">PRD-0000</span>
            </div>
            <div style="display: flex; gap: 8px;">
                <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" onclick="window.print()"><i class="ph ph-printer"></i> Print</button>
                <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" onclick="closePrdTicketModal()"><i class="ph ph-x"></i></button>
            </div>
        </div>
        <div style="padding: 18px 22px; display: flex; flex-direction: column; gap: 14px;" id="modalTicketBody"></div>
    </div>
</div>

{{-- MODAL: QC INSPECTION RELEASE --}}
<div class="prd-modal-backdrop" id="prdQcReleaseModal">
    <div class="prd-modal-content" style="max-width: 520px;">
        <div style="padding: 16px 20px; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center;">
            <h3 style="margin: 0; font-size: 15px; font-weight: 800;">QC Inspection &amp; Stock Release</h3>
            <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" onclick="closePrdModal('prdQcReleaseModal')"><i class="ph ph-x"></i></button>
        </div>
        <form onsubmit="submitQcRelease(event)" style="padding: 16px 20px; display: flex; flex-direction: column; gap: 12px;">
            <input type="hidden" id="qcReleaseOrderId">
            <div style="display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px;">
                <div class="prd-field"><label for="qcRelDefect">Defect %</label><input type="number" step="0.1" min="0" max="100" id="qcRelDefect" class="prd-input prd-input-sm" value="1.0"></div>
                <div class="prd-field"><label for="qcRelBrix">Brix (&deg;)</label><input type="number" step="0.1" min="0" max="100" id="qcRelBrix" class="prd-input prd-input-sm" value="15.0"></div>
                <div class="prd-field"><label for="qcRelMoisture">Moisture %</label><input type="number" step="0.1" min="0" max="100" id="qcRelMoisture" class="prd-input prd-input-sm" value="78.0"></div>
            </div>
            <div class="prd-field"><label for="qcRelVerifiedBy">QA Inspector</label><input type="text" id="qcRelVerifiedBy" class="prd-input prd-input-sm" value="{{ auth()->user()->name ?? 'QA Inspector' }}" required></div>
            <div class="prd-field"><label for="qcRelNotes">QC Release Notes</label><input type="text" id="qcRelNotes" class="prd-input prd-input-sm" aria-label="QC Release Notes" placeholder="Passed visual, brix, and sensory inspection"></div>
            <div style="display: flex; justify-content: flex-end; gap: 8px;">
                <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" onclick="closePrdModal('prdQcReleaseModal')">Cancel</button>
                <button type="submit" class="hr-btn hr-btn-primary hr-btn-sm">Approve &amp; Release to Stock</button>
            </div>
        </form>
    </div>
</div>

{{-- MODAL: RE-GRADE / DOWNGRADE OUTPUT --}}
<div class="prd-modal-backdrop" id="prdRegradeModal">
    <div class="prd-modal-content" style="max-width: 520px;">
        <div style="padding: 16px 20px; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center;">
            <h3 style="margin: 0; font-size: 15px; font-weight: 800;">Re-Grade / Downgrade Produced Lot</h3>
            <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" onclick="closePrdModal('prdRegradeModal')"><i class="ph ph-x"></i></button>
        </div>
        <form onsubmit="submitRegradeOutput(event)" style="padding: 16px 20px; display: flex; flex-direction: column; gap: 12px;">
            <input type="hidden" id="regradeOrderId">
            <input type="hidden" id="regradeSourceOutputId">
            <div style="font-size: 12px; color: #475569; background: #f8fafc; padding: 8px 10px; border-radius: 8px; border: 1px solid #e2e8f0;" id="regradeSourceSummary">—</div>
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                <div class="prd-field"><label>Quantity to Re-Grade</label><input type="number" step="0.0001" min="0.0001" id="regradeQty" class="prd-input prd-input-sm" required></div>
                <div class="prd-field"><label>New Grade Label</label><input type="text" id="regradeGradeLabel" class="prd-input prd-input-sm" value="Grade B (Local)" required></div>
            </div>
            <div class="prd-field">
                <label>Target Item / Grade SKU</label>
                <select id="regradeTargetItemId" class="prd-select prd-select-sm"></select>
            </div>
            <div class="prd-field"><label>Adjusted Unit Valuation (&#8369;)</label><input type="number" step="0.01" min="0" id="regradeUnitCost" class="prd-input prd-input-sm"></div>
            <div style="display: flex; justify-content: flex-end; gap: 8px;">
                <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" onclick="closePrdModal('prdRegradeModal')">Cancel</button>
                <button type="submit" class="hr-btn hr-btn-primary hr-btn-sm">Post Re-Grade Adjustment</button>
            </div>
        </form>
    </div>
</div>
@endsection
