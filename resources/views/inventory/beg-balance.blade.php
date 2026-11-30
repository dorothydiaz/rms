@extends('layouts.app')

@section('title', 'Opening Stock Cutover & Data Migration - Inventory')

@push('styles')
    @vite('resources/css/modules/beg-balance.css')
@endpush

@push('blade-data')
<script>
    window.BegBalanceConfig = Object.freeze({
        initialBatches: @json($initialBatches ?? []),
        initialItems: @json($initialItems ?? []),
        initialWarehouses: @json($initialWarehouses ?? []),
        initialLocations: @json($initialLocations ?? []),
        initialOffsetAccounts: @json($initialOffsetAccounts ?? []),
        defaultOffsetAccountId: @json($defaultOffsetAccountId ?? null),
        initialImportEntities: @json($initialImportEntities ?? []),
        initialImportLogs: @json($initialImportLogs ?? []),
        activeCompanyId: @json($activeCompanyId ?? null),
        activeBranchId: @json($activeBranchId ?? null),
        csrfToken: @json(csrf_token()),
        routes: {
            batchesIndex: @json(route('inventory.api.opening-stock.index')),
            saveDraft: @json(route('inventory.api.opening-stock.save-draft')),
            postBatch: @json(route('inventory.api.opening-stock.post', ['id' => '__ID__'])),
            cancelBatch: @json(route('inventory.api.opening-stock.cancel', ['id' => '__ID__'])),
            reverseBatch: @json(route('inventory.api.opening-stock.reverse', ['id' => '__ID__'])),
            templateUrl: @json(route('inventory.api.migration.template', ['entity' => '__ENTITY__'])),
            previewImport: @json(route('inventory.api.migration.preview')),
            commitImport: @json(route('inventory.api.migration.commit')),
            migrationLogs: @json(route('inventory.api.migration.logs')),
        }
    });
</script>
@endpush

@push('scripts')
    @vite('resources/js/modules/beg-balance.js')
@endpush

@section('content')
<div class="ob-workspace" id="begBalanceRoot">
    <div class="ob-toast-stack" id="obToastStack" aria-live="polite"></div>

    <!-- Page Header -->
    <div class="hr-parent-header">
        <div class="hr-parent-title-row">
            <div>
                <h1 class="hr-parent-title">
                    <i class="ph ph-scales" aria-hidden="true"></i>
                    <span>Opening Stock Cutover &amp; Data Migration</span>
                </h1>
                <p class="hr-parent-subtitle">
                    Go-live Beginning Balance cutover batches with GL Migration Clearing offset, FIFO/WAVG cost layers, and 7-entity CSV import center
                </p>
            </div>
            <div class="hr-page-actions">
                <button type="button" class="hr-btn hr-btn-secondary" id="btnSwitchToMigrationTop">
                    <i class="ph ph-file-csv" aria-hidden="true"></i>
                    <span>CSV Import Center</span>
                </button>
                <button type="button" class="hr-btn hr-btn-primary" id="btnNewOpeningBatch">
                    <i class="ph ph-plus-circle" aria-hidden="true"></i>
                    <span>New Opening Stock Batch</span>
                </button>
            </div>
        </div>
    </div>

    <!-- Canonical Sub-Module Tabs -->
    <nav class="rfq-nav-tabs-bar" aria-label="Beg Balance and Migration Sections">
        <button type="button" class="rfq-tab-btn active" id="tabBtnCutover" data-ob-tab="cutover">
            <i class="ph ph-stack-plus" aria-hidden="true"></i>
            <span>Opening Stock Cutover (Beg Balance)</span>
        </button>
        <button type="button" class="rfq-tab-btn" id="tabBtnMigration" data-ob-tab="migration">
            <i class="ph ph-upload-simple" aria-hidden="true"></i>
            <span>Master Data Import Center</span>
        </button>
    </nav>

    <!-- ================================================================ -->
    <!-- TAB 1: OPENING STOCK CUTOVER (BEG BALANCE)                       -->
    <!-- ================================================================ -->
    <section id="paneCutover" aria-labelledby="tabBtnCutover">
        <div class="ob-kpi-grid" style="margin-bottom: 16px;">
            <div class="ob-kpi-card">
                <div class="ob-kpi-label"><i class="ph ph-file-dashed" aria-hidden="true"></i> Draft Cutover Batches</div>
                <div class="ob-kpi-value" id="kpiDraftCount">0</div>
                <div class="ob-kpi-sub">Staged for review — zero ledger impact</div>
            </div>
            <div class="ob-kpi-card">
                <div class="ob-kpi-label"><i class="ph ph-check-circle" aria-hidden="true"></i> Posted Cutover Batches</div>
                <div class="ob-kpi-value" id="kpiPostedCount">0</div>
                <div class="ob-kpi-sub">Immutable ledger &amp; FIFO/WAVG seeded</div>
            </div>
            <div class="ob-kpi-card">
                <div class="ob-kpi-label"><i class="ph ph-currency-circle-dollar" aria-hidden="true"></i> Active Opening Value</div>
                <div class="ob-kpi-value" id="kpiPostedValue">₱0.00</div>
                <div class="ob-kpi-sub">Posted baseline net of reversals</div>
            </div>
            <div class="ob-kpi-card">
                <div class="ob-kpi-label"><i class="ph ph-arrow-u-up-left" aria-hidden="true"></i> Reversed Batches</div>
                <div class="ob-kpi-value" id="kpiReversedCount">0</div>
                <div class="ob-kpi-sub">REV-OB offset audit records</div>
            </div>
        </div>

        <div class="ob-panel">
            <div class="ob-panel-head">
                <div>
                    <h2 class="ob-panel-title">
                        <i class="ph ph-list-checks" aria-hidden="true"></i>
                        <span>Opening Balance Batch Directory</span>
                    </h2>
                    <p class="ob-panel-sub">
                        Draft batches can be edited or imported via CSV. Posting locks into the immutable stock ledger and writes an Inventory vs. Opening Clearing GL journal.
                    </p>
                </div>
                <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" id="btnRefreshBatches">
                    <i class="ph ph-arrows-clockwise" aria-hidden="true"></i>
                    <span>Refresh</span>
                </button>
            </div>

            <div class="ob-toolbar">
                <div class="ob-field">
                    <label for="filterBatchSearch">Search Batch / Warehouse / Journal</label>
                    <input type="text" id="filterBatchSearch" class="hr-input" aria-label="Search Batch, Warehouse, or Journal" placeholder="e.g. OB-2026 or Central Warehouse">
                </div>
                <div class="ob-field" style="max-width: 220px;">
                    <label for="filterBatchStatus">Status</label>
                    <select id="filterBatchStatus" class="hr-input">
                        <option value="">All Statuses</option>
                        <option value="DRAFT">Draft</option>
                        <option value="POSTED">Posted</option>
                        <option value="REVERSED">Reversed</option>
                        <option value="CANCELLED">Cancelled</option>
                    </select>
                </div>
            </div>

            <div class="ob-table-wrap">
                <table class="ob-table">
                    <thead>
                        <tr>
                            <th>Batch No.</th>
                            <th>Cutover Date</th>
                            <th>Warehouse</th>
                            <th>GL Offset Account</th>
                            <th class="ob-num">Lines</th>
                            <th class="ob-num">Total Qty</th>
                            <th class="ob-num">Total Value</th>
                            <th>Status</th>
                            <th>GL Journal / Reversal</th>
                            <th class="ob-num">Actions</th>
                        </tr>
                    </thead>
                    <tbody id="batchesTableBody">
                        <tr>
                            <td colspan="10" style="text-align: center; padding: 24px;">Loading opening stock batches...</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <!-- ================================================================ -->
    <!-- TAB 2: MASTER DATA IMPORT CENTER (7-ENTITY CSV ENGINE)           -->
    <!-- ================================================================ -->
    <section id="paneMigration" class="is-hidden" aria-labelledby="tabBtnMigration">
        <div class="ob-panel" style="margin-bottom: 16px;">
            <div class="ob-panel-head">
                <div>
                    <h2 class="ob-panel-title">
                        <i class="ph ph-database" aria-hidden="true"></i>
                        <span>Multi-Entity Master Data Import Engine</span>
                    </h2>
                    <p class="ob-panel-sub" id="migrationEntityDesc">
                        Download validated templates, run dry-run checks before touching the database, or commit directly with full error reporting.
                    </p>
                </div>
                <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" id="btnDownloadCsvTemplate">
                    <i class="ph ph-download-simple" aria-hidden="true"></i>
                    <span>Download CSV Template</span>
                </button>
            </div>

            <div class="ob-entity-grid" id="migrationEntityButtons" role="group" aria-label="Import Entity Type"></div>

            <div id="migrationExpectedColsWrap" style="margin-bottom: 14px;">
                <span style="font-size: 0.75rem; font-weight: 700; color: var(--text-secondary, #4b5563);">Expected CSV Headers:</span>
                <div class="ob-col-chip-list" id="migrationExpectedCols"></div>
            </div>

            <!-- Extra Cutover Staging Controls shown only when Opening Stock entity is selected -->
            <div id="migrationOpeningOptions" class="ob-toolbar is-hidden" style="background: var(--canvas-bg, #f9fafb); padding: 12px; border-radius: 10px; border: 1px solid var(--border-color, #e5e7eb);">
                <div class="ob-field">
                    <label for="migCutoverDate">Stage Draft Cutover Date</label>
                    <input type="date" id="migCutoverDate" class="hr-input" value="{{ now()->toDateString() }}">
                </div>
                <div class="ob-field">
                    <label for="migWarehouseId">Default Warehouse (if blank in CSV)</label>
                    <select id="migWarehouseId" class="hr-input">
                        <option value="">Resolve from CSV warehouse_code</option>
                    </select>
                </div>
                <div class="ob-field">
                    <label for="migOffsetAccountId">Opening Balance Offset GL Account</label>
                    <select id="migOffsetAccountId" class="hr-input"></select>
                </div>
            </div>

            <input type="file" id="migrationCsvFileInput" accept=".csv,text/csv" class="is-hidden" aria-label="Upload CSV file">
            <button type="button" class="ob-dropzone-btn" id="btnPickMigrationCsv">
                <i class="ph ph-cloud-arrow-up" style="font-size: 1.8rem; color: var(--brand-primary, #f97316);" aria-hidden="true"></i>
                <strong id="migrationPickedFileName">Choose CSV File to Upload &amp; Validate</strong>
                <span style="font-size: 0.78rem; color: var(--text-secondary, #6b7280);">
                    Supports UTF-8 CSV exports from Excel / legacy ERPs. Dry-Run preview never writes to the database.
                </span>
            </button>

            <details style="margin-top: 12px;">
                <summary style="cursor: pointer; font-size: 0.8rem; font-weight: 600; color: var(--brand-primary, #f97316);">
                    Or paste raw CSV rows directly (optional)
                </summary>
                <div class="ob-field" style="margin-top: 8px;">
                    <label for="migrationCsvTextarea">Raw CSV Text</label>
                    <textarea id="migrationCsvTextarea" class="hr-input" rows="5" placeholder="Paste CSV header + rows here..."></textarea>
                </div>
            </details>

            <div class="ob-toolbar" style="margin-top: 14px; justify-content: space-between; align-items: center;">
                <label style="display: inline-flex; align-items: center; gap: 8px; font-size: 0.82rem; font-weight: 600; cursor: pointer;">
                    <input type="checkbox" id="chkSkipImportErrors">
                    <span>Skip invalid rows on commit (import valid rows only)</span>
                </label>
                <div style="display: flex; flex-wrap: wrap; gap: 8px;">
                    <button type="button" class="hr-btn hr-btn-secondary" id="btnDryRunImport">
                        <i class="ph ph-magnifying-glass" aria-hidden="true"></i>
                        <span>Dry-Run Validate</span>
                    </button>
                    <button type="button" class="hr-btn hr-btn-primary" id="btnCommitImport">
                        <i class="ph ph-check-fat" aria-hidden="true"></i>
                        <span>Commit Import</span>
                    </button>
                </div>
            </div>
        </div>

        <!-- Dry-Run / Commit Validation Results -->
        <div class="ob-panel is-hidden" id="migrationPreviewPanel" style="margin-bottom: 16px;">
            <div class="ob-panel-head">
                <div>
                    <h3 class="ob-panel-title" id="migrationPreviewTitle">Validation Preview</h3>
                    <p class="ob-panel-sub" id="migrationPreviewStats"></p>
                </div>
            </div>
            <div class="ob-table-wrap">
                <table class="ob-table">
                    <thead>
                        <tr>
                            <th>CSV Line</th>
                            <th>Status</th>
                            <th>Action</th>
                            <th>Details</th>
                        </tr>
                    </thead>
                    <tbody id="migrationPreviewBody"></tbody>
                </table>
            </div>
        </div>

        <!-- Import Audit Logs -->
        <div class="ob-panel">
            <div class="ob-panel-head">
                <div>
                    <h3 class="ob-panel-title">
                        <i class="ph ph-clock-counter-clockwise" aria-hidden="true"></i>
                        <span>Data Import Audit History</span>
                    </h3>
                    <p class="ob-panel-sub">Immutable record of committed CSV imports across all 7 master entities.</p>
                </div>
            </div>
            <div class="ob-table-wrap">
                <table class="ob-table">
                    <thead>
                        <tr>
                            <th>Timestamp</th>
                            <th>Entity</th>
                            <th>File Name</th>
                            <th class="ob-num">Total</th>
                            <th class="ob-num">Created</th>
                            <th class="ob-num">Updated</th>
                            <th class="ob-num">Errors</th>
                            <th>Status</th>
                            <th>Imported By</th>
                        </tr>
                    </thead>
                    <tbody id="migrationLogsBody"></tbody>
                </table>
            </div>
        </div>
    </section>
</div>

<!-- ==================================================================== -->
<!-- MODAL: CREATE / EDIT / VIEW OPENING STOCK BATCH (4 HEADER INPUTS)    -->
<!-- ==================================================================== -->
<div class="ob-modal-backdrop is-hidden" id="openingBatchModal" role="dialog" aria-modal="true" aria-labelledby="openingBatchModalTitle">
    <div class="ob-modal-card">
        <div class="ob-panel-head" style="margin-bottom: 0;">
            <div>
                <h2 class="ob-panel-title" id="openingBatchModalTitle">New Opening Stock Cutover Batch</h2>
                <p class="ob-panel-sub" id="openingBatchModalSub">System assigns OB-YYYY-NNNNN permanently upon posting.</p>
            </div>
            <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" id="btnCloseBatchModal">
                <i class="ph ph-x" aria-hidden="true"></i>
                <span>Close</span>
            </button>
        </div>

        <!-- Strictly 4 Visible Header Inputs -->
        <div class="ob-header-grid">
            <div class="ob-field">
                <label for="batchWarehouseId">Target Warehouse</label>
                <select id="batchWarehouseId" class="hr-input">
                    <option value="">Default Branch Warehouse</option>
                </select>
            </div>
            <div class="ob-field">
                <label for="batchCutoverDate">Go-Live Cutover Date</label>
                <input type="date" id="batchCutoverDate" class="hr-input" value="{{ now()->toDateString() }}">
            </div>
            <div class="ob-field">
                <label for="batchOffsetAccountId">Opening Balance GL Offset Account</label>
                <select id="batchOffsetAccountId" class="hr-input"></select>
            </div>
            <div class="ob-field">
                <label for="batchNotes">Cutover Reference / Notes</label>
                <input type="text" id="batchNotes" class="hr-input" aria-label="Cutover Reference or Notes" placeholder="e.g. Initial go-live physical inventory count">
            </div>
        </div>

        <!-- Line Entry Builder (collapsed/hidden cleanly in read-only mode) -->
        <div id="batchLineBuilderPanel" style="background: var(--canvas-bg, #f9fafb); border: 1px solid var(--border-color, #e5e7eb); border-radius: 10px; padding: 12px;">
            <div class="ob-toolbar" style="margin-bottom: 8px;">
                <div class="ob-field" style="flex: 2 1 220px;">
                    <label for="lineItemId">Item (SKU)</label>
                    <select id="lineItemId" class="hr-input">
                        <option value="">Select stocked item...</option>
                    </select>
                </div>
                <div class="ob-field">
                    <label for="lineLocationId">Bin / Storage Location</label>
                    <select id="lineLocationId" class="hr-input">
                        <option value="">Default Bin</option>
                    </select>
                </div>
                <div class="ob-field">
                    <label for="lineQuantity">Opening Qty</label>
                    <input type="number" step="0.0001" min="0.0001" id="lineQuantity" class="hr-input ob-num" aria-label="Opening Quantity" placeholder="0.00">
                </div>
                <div class="ob-field">
                    <label for="lineUnitCost">Historical Unit Cost (₱)</label>
                    <input type="number" step="0.0001" min="0" id="lineUnitCost" class="hr-input ob-num" aria-label="Historical Unit Cost" placeholder="0.00">
                </div>
            </div>

            <details>
                <summary style="cursor: pointer; font-size: 0.78rem; font-weight: 600; color: var(--brand-primary, #f97316);">
                    Optional Traceability (Lot / Serial / Expiry / Notes)
                </summary>
                <div class="ob-toolbar" style="margin-top: 8px; margin-bottom: 4px;">
                    <div class="ob-field">
                        <label for="lineBatchLotNo">Lot / Batch No.</label>
                        <input type="text" id="lineBatchLotNo" class="hr-input" aria-label="Lot or Batch Number" placeholder="e.g. LOT-OB-001">
                    </div>
                    <div class="ob-field">
                        <label for="lineSerialNo">Serial No.</label>
                        <input type="text" id="lineSerialNo" class="hr-input" aria-label="Serial Number" placeholder="Optional unique SN">
                    </div>
                    <div class="ob-field">
                        <label for="lineExpiryDate">Expiry Date</label>
                        <input type="date" id="lineExpiryDate" class="hr-input">
                    </div>
                    <div class="ob-field">
                        <label for="lineNote">Line Note</label>
                        <input type="text" id="lineNote" class="hr-input" aria-label="Line Note" placeholder="Optional note">
                    </div>
                </div>
            </details>

            <div style="margin-top: 10px; display: flex; justify-content: flex-end;">
                <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" id="btnAddOpeningLine">
                    <i class="ph ph-plus" aria-hidden="true"></i>
                    <span>Add Line to Batch</span>
                </button>
            </div>
        </div>

        <div class="ob-table-wrap">
            <table class="ob-table">
                <thead>
                    <tr>
                        <th>SKU &amp; Item</th>
                        <th>Bin / Location</th>
                        <th>Lot / Serial / Expiry</th>
                        <th class="ob-num">Qty (UoM)</th>
                        <th class="ob-num">Unit Cost</th>
                        <th class="ob-num">Line Value</th>
                        <th class="ob-num">Remove</th>
                    </tr>
                </thead>
                <tbody id="batchLinesBody">
                    <tr>
                        <td colspan="7" style="text-align: center; padding: 18px;">No lines added yet.</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="ob-gl-preview" id="batchGlPreview">
            <span><strong>GL Preview:</strong> DR Inventory Asset <strong id="glPreviewDebit">₱0.00</strong> / CR <span id="glPreviewOffsetLabel">Opening Balance Clearing</span> <strong id="glPreviewCredit">₱0.00</strong></span>
            <span>Total Qty: <strong id="batchTotalQty">0.00</strong></span>
        </div>

        <div style="display: flex; justify-content: flex-end; gap: 10px; flex-wrap: wrap;">
            <button type="button" class="hr-btn hr-btn-secondary" id="btnSaveDraftBatch">
                <i class="ph ph-floppy-disk" aria-hidden="true"></i>
                <span>Save Draft</span>
            </button>
            <button type="button" class="hr-btn hr-btn-primary" id="btnSaveAndPostBatch">
                <i class="ph ph-check-circle" aria-hidden="true"></i>
                <span>Save &amp; Post Cutover</span>
            </button>
        </div>
    </div>
</div>

<!-- ==================================================================== -->
<!-- MODAL: REVERSE POSTED OPENING STOCK BATCH                            -->
<!-- ==================================================================== -->
<div class="ob-modal-backdrop is-hidden" id="reverseBatchModal" role="dialog" aria-modal="true" aria-labelledby="reverseModalTitle">
    <div class="ob-modal-card ob-modal-card-sm">
        <div class="ob-panel-head" style="margin-bottom: 0;">
            <div>
                <h2 class="ob-panel-title" id="reverseModalTitle">Reverse Posted Opening Stock</h2>
                <p class="ob-panel-sub" id="reverseModalBatchLabel">Generates permanent REV-OB offset ledger &amp; GL journal entries.</p>
            </div>
            <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" id="btnCloseReverseModal">
                <i class="ph ph-x" aria-hidden="true"></i>
                <span>Close</span>
            </button>
        </div>

        <div class="ob-field">
            <label for="reverseDateInput">Reversal Posting Date</label>
            <input type="date" id="reverseDateInput" class="hr-input" value="{{ now()->toDateString() }}">
        </div>
        <div class="ob-field">
            <label for="reverseReasonInput">Mandatory Reversal Reason</label>
            <textarea id="reverseReasonInput" class="hr-input" rows="3" placeholder="Explain why this posted Opening Balance batch is being reversed..."></textarea>
        </div>

        <div style="display: flex; justify-content: flex-end; gap: 8px;">
            <button type="button" class="hr-btn hr-btn-secondary" id="btnCancelReverseModal">Cancel</button>
            <button type="button" class="hr-btn hr-btn-primary" id="btnConfirmReverseBatch">
                <i class="ph ph-arrow-u-up-left" aria-hidden="true"></i>
                <span>Confirm Reversal</span>
            </button>
        </div>
    </div>
</div>
@endsection
