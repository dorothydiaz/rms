@extends('layouts.app')

@section('title', 'Bill of Materials (BOM) & Recipe Management - Restaurant Management System')

@push('styles')
    @vite('resources/css/modules/recipe-management.css')
@endpush

@push('blade-data')
<script>
    window.RecipeManagementConfig = Object.freeze({
        csrfToken: @json(csrf_token()),
        routes: {
            list: @json(route('inventory.api.boms.index')),
            save: @json(route('inventory.api.boms.save')),
            deleteBase: @json(url('/inventory/api/boms')),
            stocksOverview: @json(route('inventory.stocks-overview')),
            production: @json(route('inventory.production')),
            productCategories: @json(route('inventory.product-categories')),
        },
        data: {
            initialBoms: @json($initialBoms ?? []),
            products: @json($initialProducts ?? []),
            categories: @json($initialCategories ?? []),
        }
    });
</script>
@endpush

@push('scripts')
    @vite('resources/js/modules/recipe-management.js')
@endpush

@section('content')
<div class="bom-page-container" id="bomAppRoot">

    {{-- 1. Canonical Parent Header — Single-Line Responsive Chip Truncation --}}
    <header class="hr-parent-header">
        <div class="hr-parent-title-row">
            <div class="bom-title-group">
                <h1 class="hr-parent-title" title="Bill of Materials (BOM) & Recipe Management">
                    <i class="ph ph-cooking-pot" aria-hidden="true"></i>
                    <span class="bom-truncate-text">Bill of Materials &amp; Recipe Management</span>
                </h1>
                <p class="hr-parent-subtitle" title="Configure product recipes, shared quality grades, by-products, UOM conversions, and unit costing.">
                    Configure recipes, shared quality grades, by-products, UOM conversions &amp; live margin analysis.
                </p>
            </div>
            <div class="bom-header-actions">
                <a href="{{ route('inventory.production') }}" class="bom-chip-btn bom-chip-btn-secondary" title="Open Production Runs">
                    <i class="ph ph-factory" aria-hidden="true"></i>
                    <span class="bom-btn-label">Production</span>
                </a>
                <a href="{{ route('inventory.product-categories') }}" class="bom-chip-btn bom-chip-btn-secondary" title="Open Item Master Catalog">
                    <i class="ph ph-package" aria-hidden="true"></i>
                    <span class="bom-btn-label">Item Master</span>
                </a>
                <button type="button" class="bom-chip-btn bom-chip-btn-primary" onclick="openBomConfigure('new')" title="Create new BOM recipe (F2)">
                    <i class="ph ph-plus-circle" aria-hidden="true"></i>
                    <span class="bom-btn-label">New BOM</span>
                </button>
            </div>
        </div>
    </header>

    {{-- 2. Workspace Tabs Bar (Matches Item Master & Stock-In Standard) --}}
    <nav class="rfq-nav-tabs-bar" id="bomWorkspaceTabs" aria-label="BOM Workspace Sections">
        <button type="button" class="rfq-tab-btn active" id="btnBomTabDirectory" data-workspace="directory" onclick="switchBomWorkspace('directory')" title="BOM Directory">
            <i class="ph ph-list-bullets" aria-hidden="true"></i>
            <span class="bom-tab-label">BOM Directory</span>
            <span class="rfq-tab-count" id="bomTabDirectoryCount">0</span>
        </button>
        <button type="button" class="rfq-tab-btn" id="btnBomTabConfigure" data-workspace="configure" onclick="switchBomWorkspace('configure')" title="BOM Configuration">
            <i class="ph ph-sliders-horizontal" aria-hidden="true"></i>
            <span class="bom-tab-label" id="bomTabConfigureLabel">BOM Configuration</span>
            <span class="rfq-tab-badge" id="bomTabConfigureModeBadge">New</span>
        </button>
    </nav>

    {{-- =======================================================================
         TAB 1: BOM DIRECTORY
         ======================================================================= --}}
    <div id="bomWorkspaceDirectory" class="rfq-tab-pane" role="tabpanel" aria-labelledby="btnBomTabDirectory">

        {{-- Standardized RMS KPI Cards (Matches Stock-In / RFQ Card Architecture) --}}
        <section class="rfq-kpi-grid" aria-label="BOM Summary Metrics">
            <div class="rfq-kpi-card" id="kpiCardTotal" onclick="handleBomStatusFilter('ALL')" title="Show all configured BOMs">
                <div class="rfq-kpi-header">
                    <span class="rfq-kpi-label">Configured BOMs</span>
                    <span class="rfq-kpi-icon"><i class="ph ph-cooking-pot" aria-hidden="true"></i></span>
                </div>
                <div class="rfq-kpi-val" id="kpiTotalBoms">0</div>
                <div class="rfq-kpi-sub" id="kpiTotalBomsSub">Active recipe blueprints</div>
            </div>

            <div class="rfq-kpi-card" id="kpiCardMargin" onclick="handleBomStatusFilter('HEALTHY')" title="Filter profitable BOMs (Margin >= 20%)">
                <div class="rfq-kpi-header">
                    <span class="rfq-kpi-label">Avg. Gross Margin</span>
                    <span class="rfq-kpi-icon awarded"><i class="ph ph-trend-up" aria-hidden="true"></i></span>
                </div>
                <div class="rfq-kpi-val" id="kpiAvgMargin">0.0%</div>
                <div class="rfq-kpi-sub" id="kpiAvgMarginSub">Recipe unit economics</div>
            </div>

            <div class="rfq-kpi-card" id="kpiCardMulti" onclick="handleBomStatusFilter('MULTI_OUTPUT')" title="Filter BOMs with Quality Grades, Co-Products, or By-Products">
                <div class="rfq-kpi-header">
                    <span class="rfq-kpi-label">Grades &amp; By-Products</span>
                    <span class="rfq-kpi-icon"><i class="ph ph-git-branch" aria-hidden="true"></i></span>
                </div>
                <div class="rfq-kpi-val" id="kpiMultiOutputBoms">0</div>
                <div class="rfq-kpi-sub">Shared grades &amp; secondary outputs</div>
            </div>

            <div class="rfq-kpi-card" id="kpiCardAlerts" onclick="handleBomStatusFilter('ALERT')" title="Filter deficit margins or unlinked UOM warnings">
                <div class="rfq-kpi-header">
                    <span class="rfq-kpi-label">Margin / UOM Alerts</span>
                    <span class="rfq-kpi-icon awaiting"><i class="ph ph-warning" aria-hidden="true"></i></span>
                </div>
                <div class="rfq-kpi-val" id="kpiAlertCount">0</div>
                <div class="rfq-kpi-sub" id="kpiAlertCountSub">Deficit or unlinked UOMs</div>
            </div>
        </section>

        {{-- Compact Directory Toolbar (Constrained Search — Zero > Overflow) --}}
        <section class="bom-directory-toolbar" aria-label="Directory Filters">
            <div class="bom-toolbar-left">
                <div class="bom-search-box">
                    <i class="ph ph-magnifying-glass" aria-hidden="true"></i>
                    <input type="text" id="bomSearchInput" class="bom-search-input" placeholder="Search SKU, recipe, grade..." aria-label="Search BOM directory" autocomplete="off">
                </div>
                <select id="bomCategoryFilter" class="bom-compact-select" aria-label="Filter by product category" onchange="handleBomCategoryFilter(this.value)">
                    <option value="ALL">All Categories</option>
                </select>
                <select id="bomStatusFilter" class="bom-compact-select" aria-label="Filter by status" onchange="handleBomStatusFilter(this.value)">
                    <option value="ALL">All Recipes</option>
                    <option value="HEALTHY">Profitable (&ge; 20%)</option>
                    <option value="MULTI_OUTPUT">Grades / By-Products</option>
                    <option value="ALERT">Alerts (Deficit / UOM)</option>
                </select>
            </div>
            <div class="bom-toolbar-right">
                <span class="bom-count-pill" id="bomDirectoryCountPill">0 recipes</span>
                <button type="button" class="bom-chip-btn bom-chip-btn-secondary" onclick="toggleAllBomBreakdowns()" title="Expand or collapse all recipe details">
                    <i class="ph ph-arrows-out-line-vertical" id="iconExpandAllBoms" aria-hidden="true"></i>
                    <span class="bom-btn-label" id="textExpandAllBoms">Expand All</span>
                </button>
            </div>
        </section>

        {{-- Master BOM Table --}}
        <section class="bom-master-card" aria-label="Bill of Materials Directory Table">
            <div class="bom-table-container">
                <table class="bom-table" id="bomMasterTable">
                    <thead>
                        <tr>
                            <th style="width: 40px;"></th>
                            <th>Primary Product / Grades &amp; Outputs</th>
                            <th>Category</th>
                            <th>Batch Yield</th>
                            <th class="th-right">Unit Cost</th>
                            <th class="th-right">Selling Price</th>
                            <th>Margin Health</th>
                            <th class="th-right" style="width: 120px;">Actions</th>
                        </tr>
                    </thead>
                    <tbody id="bomMasterTbody"></tbody>
                </table>
            </div>
        </section>
    </div>

    {{-- =======================================================================
         TAB 2: BOM CONFIGURATION WORKSPACE (Full-Width Studio)
         ======================================================================= --}}
    <div id="bomWorkspaceConfigure" class="rfq-tab-pane" role="tabpanel" aria-labelledby="btnBomTabConfigure" style="display: none;">

        {{-- Configuration Sub-Header --}}
        <div class="bom-config-topbar">
            <div class="bom-config-topbar-left">
                <button type="button" class="bom-chip-btn bom-chip-btn-secondary" onclick="switchBomWorkspace('directory')" title="Back to BOM Directory">
                    <i class="ph ph-arrow-left" aria-hidden="true"></i>
                    <span class="bom-btn-label">Directory</span>
                </button>
                <div class="bom-config-title-wrap">
                    <h2 class="bom-config-heading" id="configBomTitle">Create BOM Configuration</h2>
                    <p class="bom-config-sub" id="configBomSubtitle">Select a finished product, add raw ingredients, and link quality grades or by-products.</p>
                </div>
            </div>
            <div class="bom-header-actions">
                <button type="button" class="bom-chip-btn bom-chip-btn-secondary" id="btnCloneBomAction" onclick="cloneActiveBomToProduct()" style="display: none;" title="Clone this exact recipe &amp; ingredient quantities for another product (e.g. Good Waffles)">
                    <i class="ph ph-copy" aria-hidden="true"></i>
                    <span class="bom-btn-label">Clone to Product</span>
                </button>
            </div>
        </div>

        <form id="bomConfigForm" onsubmit="handleSaveBom(event)" novalidate>
            <input type="hidden" id="bomEditingId" value="">
            <input type="hidden" id="bomPrimaryItemId" value="">

            <div class="bom-config-layout">
                {{-- Left Canvas --}}
                <div class="bom-config-main">

                    {{-- Card 1: Primary Finished Product & Batch Yield --}}
                    <section class="bom-config-card" aria-label="Primary Finished Product">
                        <div class="bom-card-head">
                            <h3 class="bom-card-title">
                                <i class="ph ph-package" aria-hidden="true"></i>
                                <span>1. Finished Product &amp; Batch Yield</span>
                            </h3>
                        </div>

                        <div class="bom-header-grid">
                            <div class="bom-field">
                                <label for="bomPrimaryItemTrigger">Finished Product (Item Master)</label>
                                <button type="button"
                                        id="bomPrimaryItemTrigger"
                                        class="bom-item-picker-trigger"
                                        aria-haspopup="listbox"
                                        aria-expanded="false"
                                        onclick="openBomItemPicker({ target: 'primary' }, this, event)">
                                    <span class="bom-item-picker-text is-placeholder" id="bomPrimaryItemLabel">Select finished product...</span>
                                    <i class="ph ph-caret-down" aria-hidden="true"></i>
                                </button>
                            </div>

                            <div class="bom-field">
                                <label for="bomBatchYield">Batch Yield Qty</label>
                                <input type="number" step="0.01" min="0.01" id="bomBatchYield" class="bom-input bom-input-num" value="1" oninput="handlePrimaryYieldChange()" required>
                            </div>

                            <div class="bom-field">
                                <label for="bomYieldUom">Yield UOM</label>
                                <div class="bom-uom-cell-wrap">
                                    <select id="bomYieldUom" data-uom-select data-uom-placeholder="UOM" onchange="handlePrimaryUomChange(this.value)">
                                        <option value="PCS">PCS</option>
                                    </select>
                                    <span class="bom-uom-warn-badge" id="bomYieldUomWarn" hidden>
                                        <i class="ph ph-warning" aria-hidden="true"></i>
                                        <span class="bom-uom-warn-text">No link</span>
                                    </span>
                                </div>
                            </div>

                            <div class="bom-field">
                                <label for="bomLaborCost">Labor Cost (&#8369;)</label>
                                <input type="number" step="0.01" min="0" id="bomLaborCost" class="bom-input bom-input-num" value="0.00" oninput="recalculateBomFinancials()">
                            </div>

                            <div class="bom-field">
                                <label for="bomOverheadCost">Overhead (&#8369;)</label>
                                <input type="number" step="0.01" min="0" id="bomOverheadCost" class="bom-input bom-input-num" value="0.00" oninput="recalculateBomFinancials()">
                            </div>
                        </div>

                        {{-- Auto-Filled Read-Only Item Master Summary Chip (Single Source of Truth) --}}
                        <div class="bom-item-summary-chip" id="bomPrimarySummaryChip" hidden>
                            <div class="bom-summary-meta-items">
                                <span class="bom-meta-chip">SKU: <strong id="chipPrimarySku">—</strong></span>
                                <span class="bom-meta-chip">Category: <strong id="chipPrimaryCategory">—</strong></span>
                                <span class="bom-meta-chip">Base UOM: <strong id="chipPrimaryBaseUom">—</strong></span>
                                <span class="bom-meta-chip">Tracking: <strong id="chipPrimaryTracking">By Lots</strong></span>
                                <span class="bom-meta-chip">Selling Price: <strong id="chipPrimaryPrice">&#8369;0.00</strong></span>
                            </div>
                            <a href="{{ route('inventory.product-categories') }}" class="bom-edit-master-link" target="_blank" rel="noopener">
                                <span>Manage Lot Tracking &amp; Category in Item Master</span>
                                <i class="ph ph-arrow-square-out" aria-hidden="true"></i>
                            </a>
                        </div>

                        {{-- Collapsible Optional Metadata (<20% usage fields) --}}
                        <details class="bom-optional-details" id="bomOptionalDetails">
                            <summary>
                                <span><i class="ph ph-sliders" aria-hidden="true"></i> Production Timing, Shelf Life &amp; POS Deduction Rules</span>
                                <span style="font-size: 11px; font-weight: 500; color: #64748b;">Optional parameters</span>
                            </summary>
                            <div class="bom-optional-body">
                                <div class="bom-field">
                                    <label for="bomSellingPrice">Selling Price Override (&#8369;)</label>
                                    <input type="number" step="0.01" min="0" id="bomSellingPrice" class="bom-input bom-input-sm bom-input-num" placeholder="0.00" oninput="recalculateBomFinancials()">
                                </div>
                                <div class="bom-field">
                                    <label for="bomPrepMinutes">Prep Time (mins)</label>
                                    <input type="number" step="1" min="0" id="bomPrepMinutes" class="bom-input bom-input-sm bom-input-num" value="30">
                                </div>
                                <div class="bom-field">
                                    <label for="bomShelfLifeDays">Shelf Life (days)</label>
                                    <input type="number" step="1" min="0" id="bomShelfLifeDays" class="bom-input bom-input-sm bom-input-num" value="7">
                                </div>
                                <div class="bom-field" style="justify-content: flex-end;">
                                    <label for="bomExplodeOnSale">POS Auto-Deduct</label>
                                    <label style="display: inline-flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 600; text-transform: none; color: #0f172a; height: 32px; cursor: pointer;">
                                        <input type="checkbox" id="bomExplodeOnSale" checked style="accent-color: var(--brand-primary, #9333ea);">
                                        <span>Explode BOM on Sale</span>
                                    </label>
                                </div>
                                <div class="bom-field" style="grid-column: 1 / -1;">
                                    <label for="bomInstructions">Preparation Notes / SOP</label>
                                    <input type="text" id="bomInstructions" class="bom-input bom-input-sm" placeholder="Optional kitchen mixing, grading, or packaging notes...">
                                </div>
                            </div>
                        </details>
                    </section>

                    {{-- Card 2: Raw Materials & Ingredients --}}
                    <section class="bom-config-card" aria-label="Raw Material Ingredients">
                        <div class="bom-card-head">
                            <h3 class="bom-card-title">
                                <i class="ph ph-flask" aria-hidden="true"></i>
                                <span>2. Raw Material Ingredients</span>
                            </h3>
                            <div class="bom-card-actions">
                                <button type="button" class="bom-chip-btn bom-chip-btn-secondary" onclick="addBomIngredientRow()">
                                    <i class="ph ph-plus" aria-hidden="true"></i>
                                    <span class="bom-btn-label">Add Ingredient</span>
                                </button>
                            </div>
                        </div>

                        <div class="bom-lines-table-wrap" id="bomIngredientsTableWrap">
                            <table class="bom-lines-table" id="bomIngredientsTable">
                                <thead>
                                    <tr>
                                        <th style="width: 34%;">Ingredient Item</th>
                                        <th style="width: 11%;">Qty</th>
                                        <th style="width: 21%;">UOM</th>
                                        <th style="width: 10%;">Waste %</th>
                                        <th style="width: 12%; text-align: right;">Unit Cost</th>
                                        <th style="width: 12%; text-align: right;">Line Total</th>
                                        <th style="width: 40px;"></th>
                                    </tr>
                                </thead>
                                <tbody id="bomIngredientRowsContainer"></tbody>
                            </table>
                        </div>
                    </section>

                    {{-- Card 3: Quality Grades (Same Recipe), Co-Products & By-Products --}}
                    <section class="bom-config-card" aria-label="Quality Grades, Co-Products and By-Products">
                        <div class="bom-card-head">
                            <h3 class="bom-card-title">
                                <i class="ph ph-git-branch" aria-hidden="true"></i>
                                <span>3. Quality Grades (Same Recipe), Co-Products &amp; By-Products</span>
                            </h3>
                            <div class="bom-card-actions">
                                <button type="button" class="bom-chip-btn bom-chip-btn-secondary" onclick="addBomOutputRow({ output_type: 'QUALITY_GRADE' })" title="Link another product using the exact same recipe &amp; ingredients (e.g. Good Waffles)">
                                    <i class="ph ph-medal" aria-hidden="true"></i>
                                    <span class="bom-btn-label">+ Quality Grade</span>
                                </button>
                                <button type="button" class="bom-chip-btn bom-chip-btn-secondary" onclick="addBomOutputRow({ output_type: 'CO_PRODUCT' })" title="Add joint co-product sharing batch cost">
                                    <i class="ph ph-intersect" aria-hidden="true"></i>
                                    <span class="bom-btn-label">+ Co-Product</span>
                                </button>
                                <button type="button" class="bom-chip-btn bom-chip-btn-secondary" onclick="addBomOutputRow({ output_type: 'BY_PRODUCT' })" title="Add secondary by-product / trim">
                                    <i class="ph ph-recycle" aria-hidden="true"></i>
                                    <span class="bom-btn-label">+ By-Product</span>
                                </button>
                            </div>
                        </div>

                        <div class="bom-outputs-helper">
                            <i class="ph ph-info" aria-hidden="true"></i>
                            <span>
                                <strong>Quality Grade (Same Recipe):</strong> Output products like <em>Good Waffles</em> alongside <em>Premium Waffles</em> share the identical ingredient quantities &amp; unit cost.
                                <strong>Co-Product:</strong> Splits batch cost by Allocation %.
                                <strong>By-Product:</strong> Secondary output (0% cost by default); actual graded yields are finalized per batch in Production.
                            </span>
                        </div>

                        <div class="bom-lines-table-wrap" id="bomOutputsTableWrap">
                            <table class="bom-lines-table" id="bomOutputsTable">
                                <thead>
                                    <tr>
                                        <th style="width: 17%;">Output Role</th>
                                        <th style="width: 31%;">Output Item</th>
                                        <th style="width: 11%;">Exp. Qty</th>
                                        <th style="width: 21%;">UOM</th>
                                        <th style="width: 10%; text-align: right;">Cost %</th>
                                        <th style="width: 10%; text-align: right;">Unit Cost</th>
                                        <th style="width: 40px;"></th>
                                    </tr>
                                </thead>
                                <tbody id="bomOutputRowsContainer"></tbody>
                            </table>
                        </div>
                    </section>
                </div>

                {{-- Right Sticky Financial & Cost Allocation Radar --}}
                <aside class="bom-config-sidebar" aria-label="Live Recipe Costing Radar">
                    <div class="bom-radar-card">
                        <div class="bom-card-head">
                            <h3 class="bom-card-title">
                                <i class="ph ph-chart-line-up" aria-hidden="true"></i>
                                <span>Live Financial Radar</span>
                            </h3>
                            <span class="bom-profit-pill" id="radarHealthTag" style="background: #f1f5f9; color: #475569;">Draft</span>
                        </div>

                        <div class="bom-radar-summary-grid">
                            <div class="bom-radar-stat-box">
                                <div class="bom-radar-stat-label">Raw Material Cost</div>
                                <div class="bom-radar-stat-val" id="radarRawCost">&#8369;0.00</div>
                            </div>
                            <div class="bom-radar-stat-box">
                                <div class="bom-radar-stat-label">Total Batch Cost</div>
                                <div class="bom-radar-stat-val" id="radarBatchCost">&#8369;0.00</div>
                            </div>
                            <div class="bom-radar-stat-box">
                                <div class="bom-radar-stat-label">Unit Recipe Cost</div>
                                <div class="bom-radar-stat-val" id="radarTotalCost">&#8369;0.00</div>
                            </div>
                            <div class="bom-radar-stat-box">
                                <div class="bom-radar-stat-label">Selling Price</div>
                                <div class="bom-radar-stat-val" id="radarSellingPrice">&#8369;0.00</div>
                            </div>
                            <div class="bom-radar-stat-box">
                                <div class="bom-radar-stat-label">Gross Profit / Unit</div>
                                <div class="bom-radar-stat-val" id="radarGrossProfit">&#8369;0.00</div>
                            </div>
                            <div class="bom-radar-stat-box">
                                <div class="bom-radar-stat-label">Margin %</div>
                                <div class="bom-radar-stat-val" id="radarProfitMargin">0.0%</div>
                            </div>
                        </div>

                        <div style="display: flex; flex-direction: column; gap: 5px; padding-top: 4px; border-top: 1px solid #f1f5f9;">
                            <div style="display: flex; justify-content: space-between; font-size: 11px; font-weight: 700; color: #475569;">
                                <span>Batch Cost Allocation</span>
                                <span id="radarAllocLabel">100% Primary</span>
                            </div>
                            <div class="bom-alloc-bar-track">
                                <div class="bom-alloc-primary" id="radarAllocPrimaryBar" style="width: 100%;"></div>
                                <div class="bom-alloc-other" id="radarAllocOtherBar" style="width: 0%;"></div>
                            </div>
                            <div id="radarGradesSummary" style="font-size: 11px; color: #64748b;"></div>
                        </div>

                        <div class="bom-radar-banner is-neutral" id="radarBanner">
                            <i class="ph ph-info" id="radarBannerIcon" aria-hidden="true"></i>
                            <span id="radarBannerText">Select a primary finished product and raw ingredients to calculate unit margin.</span>
                        </div>
                    </div>
                </aside>
            </div>

            {{-- Configuration Sticky Footer --}}
            <div class="bom-config-footer" style="margin-top: 12px;">
                <div class="bom-footer-status" id="bomFooterStatus">
                    <i class="ph ph-check-circle" style="color: #10b981;" aria-hidden="true"></i>
                    <span id="bomFooterStatusText">Ready to configure recipe. Item Master attributes stay synced from Catalog.</span>
                </div>
                <div class="bom-footer-actions">
                    <button type="button" class="bom-chip-btn bom-chip-btn-secondary" onclick="switchBomWorkspace('directory')">
                        <span class="bom-btn-label">Cancel</span>
                    </button>
                    <button type="submit" class="bom-chip-btn bom-chip-btn-primary" id="btnSaveBom">
                        <i class="ph ph-check-circle" aria-hidden="true"></i>
                        <span class="bom-btn-label" id="btnSaveBomText">Save BOM Configuration</span>
                    </button>
                </div>
            </div>
        </form>
    </div>

    {{-- Reusable Floating Stock-In Style Item Picker Popover --}}
    <div id="bomItemPickerDropdown" class="bom-item-picker-popover" role="dialog" aria-label="Select Item from Catalog" hidden>
        <div class="bom-picker-search-wrap">
            <i class="ph ph-magnifying-glass" aria-hidden="true"></i>
            <input type="text" id="bomItemPickerSearch" class="bom-picker-search-input" placeholder="Search item name, SKU, or category..." autocomplete="off" aria-label="Search catalog items">
        </div>
        <div class="bom-picker-list" id="bomItemPickerList" role="listbox"></div>
    </div>

    {{-- Non-Blocking Toast Container (Success, Amber UOM Link Warning, Error) --}}
    <div class="bom-toast-container" id="bomToastContainer" aria-live="polite"></div>

</div>
@endsection
