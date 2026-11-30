(() => {
    const cfg = window.BegBalanceConfig || {};
    const routes = cfg.routes || {};
    const csrfToken = cfg.csrfToken || '';

    const state = {
        activeTab: 'cutover',
        batches: Array.isArray(cfg.initialBatches) ? [...cfg.initialBatches] : [],
        items: Array.isArray(cfg.initialItems) ? cfg.initialItems : [],
        warehouses: Array.isArray(cfg.initialWarehouses) ? cfg.initialWarehouses : [],
        locations: Array.isArray(cfg.initialLocations) ? cfg.initialLocations : [],
        offsetAccounts: Array.isArray(cfg.initialOffsetAccounts) ? cfg.initialOffsetAccounts : [],
        defaultOffsetAccountId: cfg.defaultOffsetAccountId || null,
        entities: Array.isArray(cfg.initialImportEntities) ? cfg.initialImportEntities : [],
        logs: Array.isArray(cfg.initialImportLogs) ? [...cfg.initialImportLogs] : [],
        selectedEntity: 'items',
        selectedFile: null,
        editingBatchId: null,
        editingReadOnly: false,
        modalLines: [],
        reversingBatchId: null,
    };

    const $ = (id) => document.getElementById(id);

    function showToast(message, type = 'info') {
        const stack = $('obToastStack');
        if (!stack) return;
        const el = document.createElement('div');
        el.className = `ob-toast ${type === 'error' ? 'is-error' : (type === 'success' ? 'is-success' : '')}`;
        el.textContent = message;
        stack.appendChild(el);
        setTimeout(() => el.remove(), 4500);
    }

    function fmtMoney(v) {
        const n = Number(v || 0);
        return '₱' + n.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function fmtNum(v) {
        const n = Number(v || 0);
        return n.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 4 });
    }

    function esc(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    async function apiJson(url, opts = {}) {
        const res = await fetch(url, {
            method: opts.method || 'GET',
            headers: {
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrfToken,
                ...(opts.isFormData ? {} : { 'Content-Type': 'application/json' }),
            },
            body: opts.body,
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok || data.success === false) {
            throw new Error(data.message || `Request failed (${res.status})`);
        }
        return data;
    }

    function switchTab(tabName) {
        state.activeTab = tabName;
        $('tabBtnCutover')?.classList.toggle('active', tabName === 'cutover');
        $('tabBtnMigration')?.classList.toggle('active', tabName === 'migration');
        $('paneCutover')?.classList.toggle('is-hidden', tabName !== 'cutover');
        $('paneMigration')?.classList.toggle('is-hidden', tabName !== 'migration');
    }

    function renderKpis() {
        let draft = 0;
        let posted = 0;
        let reversed = 0;
        let postedValue = 0;

        for (const b of state.batches) {
            const st = String(b.status || '').toUpperCase();
            if (st === 'DRAFT') draft++;
            else if (st === 'POSTED') {
                posted++;
                postedValue += Number(b.total_value || 0);
            } else if (st === 'REVERSED') reversed++;
        }

        $('kpiDraftCount').textContent = String(draft);
        $('kpiPostedCount').textContent = String(posted);
        $('kpiPostedValue').textContent = fmtMoney(postedValue);
        $('kpiReversedCount').textContent = String(reversed);
    }

    function statusBadgeHtml(status) {
        const st = String(status || 'DRAFT').toUpperCase();
        const cls = st === 'POSTED'
            ? 'ob-badge-posted'
            : st === 'REVERSED'
                ? 'ob-badge-reversed'
                : st === 'CANCELLED'
                    ? 'ob-badge-cancelled'
                    : 'ob-badge-draft';
        return `<span class="ob-badge ${cls}">${esc(st)}</span>`;
    }

    function renderBatchesTable() {
        const tbody = $('batchesTableBody');
        if (!tbody) return;

        const q = ($('filterBatchSearch')?.value || '').trim().toLowerCase();
        const stFilter = ($('filterBatchStatus')?.value || '').trim().toUpperCase();

        const filtered = state.batches.filter((b) => {
            if (stFilter && String(b.status || '').toUpperCase() !== stFilter) return false;
            if (!q) return true;
            const hay = `${b.batch_number} ${b.warehouse_name || ''} ${b.gl_journal_number || ''} ${b.reversal_doc_no || ''} ${b.notes || ''}`.toLowerCase();
            return hay.includes(q);
        });

        if (filtered.length === 0) {
            tbody.innerHTML = '<tr><td colspan="10" style="text-align:center;padding:24px;color:var(--text-secondary);">No opening stock cutover batches match the current filters.</td></tr>';
            return;
        }

        tbody.innerHTML = filtered.map((b) => {
            const st = String(b.status || '').toUpperCase();
            const glLabel = st === 'REVERSED' && b.reversal_doc_no
                ? `<div><strong>${esc(b.reversal_doc_no)}</strong></div><div style="font-size:0.72rem;color:var(--text-secondary);">${esc(b.gl_journal_number || 'No GL')}</div>`
                : esc(b.gl_journal_number || '—');
            const offsetText = b.offset_gl_account_code
                ? `${esc(b.offset_gl_account_code)} — ${esc(b.offset_gl_account_name || '')}`
                : 'Default Clearing';

            let actions = `<button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" data-batch-action="view" data-batch-id="${b.id}">${st === 'DRAFT' ? 'Edit' : 'View'}</button>`;
            if (st === 'DRAFT') {
                actions += ` <button type="button" class="hr-btn hr-btn-primary hr-btn-sm" data-batch-action="post" data-batch-id="${b.id}">Post</button>`;
                actions += ` <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" data-batch-action="cancel" data-batch-id="${b.id}">Cancel</button>`;
            } else if (st === 'POSTED') {
                actions += ` <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" data-batch-action="reverse" data-batch-id="${b.id}">Reverse</button>`;
            }

            return `
                <tr>
                    <td><strong>${esc(b.batch_number)}</strong></td>
                    <td>${esc(b.cutover_date || '—')}</td>
                    <td>${esc(b.warehouse_name || 'Default Warehouse')}</td>
                    <td>${offsetText}</td>
                    <td class="ob-num">${Number(b.total_lines || 0)}</td>
                    <td class="ob-num">${fmtNum(b.total_quantity)}</td>
                    <td class="ob-num"><strong>${fmtMoney(b.total_value)}</strong></td>
                    <td>${statusBadgeHtml(st)}</td>
                    <td>${glLabel}</td>
                    <td class="ob-num"><div class="ob-actions-row">${actions}</div></td>
                </tr>
            `;
        }).join('');
    }

    function populateSelectors() {
        const whOpts = ['<option value="">Default Branch Warehouse</option>'].concat(
            state.warehouses.map((w) => `<option value="${esc(w.warehouse_id)}">${esc(w.warehouse_code)} — ${esc(w.warehouse_name)}</option>`)
        ).join('');

        if ($('batchWarehouseId')) $('batchWarehouseId').innerHTML = whOpts;
        if ($('migWarehouseId')) {
            $('migWarehouseId').innerHTML = '<option value="">Resolve from CSV warehouse_code</option>' +
                state.warehouses.map((w) => `<option value="${esc(w.warehouse_id)}">${esc(w.warehouse_code)} — ${esc(w.warehouse_name)}</option>`).join('');
        }

        const acctOpts = state.offsetAccounts.length > 0
            ? state.offsetAccounts.map((a) => `<option value="${esc(a.account_id)}">${esc(a.account_code)} — ${esc(a.account_name)}</option>`).join('')
            : '<option value="">Auto Clearing (3900 / Non-GL Setup)</option>';

        if ($('batchOffsetAccountId')) {
            $('batchOffsetAccountId').innerHTML = acctOpts;
            if (state.defaultOffsetAccountId) $('batchOffsetAccountId').value = state.defaultOffsetAccountId;
        }
        if ($('migOffsetAccountId')) {
            $('migOffsetAccountId').innerHTML = acctOpts;
            if (state.defaultOffsetAccountId) $('migOffsetAccountId').value = state.defaultOffsetAccountId;
        }

        if ($('lineItemId')) {
            $('lineItemId').innerHTML = '<option value="">Select stocked item...</option>' +
                state.items.map((i) => `<option value="${i.id}" data-cost="${Number(i.cost_price || 0)}" data-uom="${esc(i.uom || 'PCS')}" data-sku="${esc(i.sku)}" data-name="${esc(i.name)}">[${esc(i.sku)}] ${esc(i.name)} (${esc(i.uom || 'PCS')})</option>`).join('');
        }

        refreshLocationDropdown();
    }

    function refreshLocationDropdown() {
        const whId = $('batchWarehouseId')?.value || '';
        const filteredLocs = whId
            ? state.locations.filter((l) => l.warehouse_id === whId)
            : state.locations;
        if ($('lineLocationId')) {
            $('lineLocationId').innerHTML = '<option value="">Default Bin</option>' +
                filteredLocs.map((l) => `<option value="${esc(l.location_id)}" data-code="${esc(l.location_code)}">${esc(l.location_code)} — ${esc(l.location_name || 'Bin')}</option>`).join('');
        }
    }

    function openBatchModal(batch = null) {
        state.editingBatchId = batch ? batch.id : null;
        const st = batch ? String(batch.status || 'DRAFT').toUpperCase() : 'DRAFT';
        state.editingReadOnly = batch !== null && st !== 'DRAFT';

        $('openingBatchModalTitle').textContent = batch
            ? `${state.editingReadOnly ? 'View' : 'Edit'} Opening Stock Batch: ${batch.batch_number}`
            : 'New Opening Stock Cutover Batch';
        $('openingBatchModalSub').textContent = batch
            ? `Status: ${st}${batch.gl_journal_number ? ' | GL: ' + batch.gl_journal_number : ''}${batch.reversal_doc_no ? ' | Reversal: ' + batch.reversal_doc_no : ''}`
            : 'System assigns permanent OB-YYYY-NNNNN sequentially upon posting.';

        $('batchWarehouseId').value = batch?.warehouse_id || '';
        $('batchCutoverDate').value = batch?.cutover_date || new Date().toISOString().slice(0, 10);
        if ($('batchOffsetAccountId') && (batch?.offset_gl_account_id || state.defaultOffsetAccountId)) {
            $('batchOffsetAccountId').value = batch?.offset_gl_account_id || state.defaultOffsetAccountId;
        }
        $('batchNotes').value = batch?.notes || '';

        $('batchWarehouseId').disabled = state.editingReadOnly;
        $('batchCutoverDate').disabled = state.editingReadOnly;
        $('batchOffsetAccountId').disabled = state.editingReadOnly;
        $('batchNotes').disabled = state.editingReadOnly;

        $('batchLineBuilderPanel').classList.toggle('is-hidden', state.editingReadOnly);
        $('btnSaveDraftBatch').classList.toggle('is-hidden', state.editingReadOnly);
        $('btnSaveAndPostBatch').classList.toggle('is-hidden', state.editingReadOnly);

        state.modalLines = batch && Array.isArray(batch.lines)
            ? batch.lines.map((l) => ({ ...l }))
            : [];

        refreshLocationDropdown();
        renderModalLines();
        $('openingBatchModal').classList.remove('is-hidden');
    }

    function renderModalLines() {
        const tbody = $('batchLinesBody');
        if (!tbody) return;

        if (state.modalLines.length === 0) {
            tbody.innerHTML = '<tr><td colspan="7" style="text-align:center;padding:18px;color:var(--text-secondary);">No lines added yet.</td></tr>';
        } else {
            tbody.innerHTML = state.modalLines.map((l, idx) => {
                const lineVal = Number(l.quantity || 0) * Number(l.unit_cost || 0);
                const trace = [l.batch_lot_no ? `Lot: ${esc(l.batch_lot_no)}` : '', l.serial_no ? `SN: ${esc(l.serial_no)}` : '', l.expiry_date ? `Exp: ${esc(l.expiry_date)}` : '']
                    .filter(Boolean).join(' · ') || '—';
                const removeBtn = state.editingReadOnly
                    ? '—'
                    : `<button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" data-remove-line="${idx}">Remove</button>`;

                return `
                    <tr>
                        <td><strong>${esc(l.sku)}</strong><div>${esc(l.item_name)}</div></td>
                        <td>${esc(l.location_code || 'Default Bin')}</td>
                        <td style="font-size:0.76rem;">${trace}</td>
                        <td class="ob-num">${fmtNum(l.quantity)} ${esc(l.uom || 'PCS')}</td>
                        <td class="ob-num">${fmtMoney(l.unit_cost)}</td>
                        <td class="ob-num"><strong>${fmtMoney(lineVal)}</strong></td>
                        <td class="ob-num">${removeBtn}</td>
                    </tr>
                `;
            }).join('');
        }

        const totQty = state.modalLines.reduce((acc, l) => acc + Number(l.quantity || 0), 0);
        const totVal = state.modalLines.reduce((acc, l) => acc + (Number(l.quantity || 0) * Number(l.unit_cost || 0)), 0);
        $('batchTotalQty').textContent = fmtNum(totQty);
        $('glPreviewDebit').textContent = fmtMoney(totVal);
        $('glPreviewCredit').textContent = fmtMoney(totVal);

        const sel = $('batchOffsetAccountId');
        $('glPreviewOffsetLabel').textContent = sel && sel.selectedIndex >= 0
            ? sel.options[sel.selectedIndex].text
            : 'Opening Balance Clearing';
    }

    function addLineFromBuilder() {
        const itemSel = $('lineItemId');
        const opt = itemSel?.options[itemSel.selectedIndex];
        const itemId = Number(itemSel?.value || 0);
        const qty = Number($('lineQuantity')?.value || 0);
        const cost = Number($('lineUnitCost')?.value || 0);

        if (!itemId || !opt) {
            showToast('Select an item first.', 'error');
            return;
        }
        if (!(qty > 0)) {
            showToast('Opening quantity must be greater than zero.', 'error');
            return;
        }
        if (cost < 0) {
            showToast('Historical unit cost cannot be negative.', 'error');
            return;
        }

        const locSel = $('lineLocationId');
        const locOpt = locSel && locSel.selectedIndex >= 0 ? locSel.options[locSel.selectedIndex] : null;

        state.modalLines.push({
            inventory_item_id: itemId,
            sku: opt.dataset.sku || '',
            item_name: opt.dataset.name || '',
            uom: opt.dataset.uom || 'PCS',
            location_id: locSel?.value || null,
            location_code: locOpt?.dataset?.code || null,
            batch_lot_no: ($('lineBatchLotNo')?.value || '').trim() || null,
            serial_no: ($('lineSerialNo')?.value || '').trim() || null,
            expiry_date: ($('lineExpiryDate')?.value || '').trim() || null,
            quantity: qty,
            unit_cost: cost,
            notes: ($('lineNote')?.value || '').trim() || null,
        });

        $('lineItemId').value = '';
        $('lineQuantity').value = '';
        $('lineUnitCost').value = '';
        $('lineBatchLotNo').value = '';
        $('lineSerialNo').value = '';
        $('lineExpiryDate').value = '';
        $('lineNote').value = '';
        renderModalLines();
    }

    async function refreshBatches() {
        const data = await apiJson(routes.batchesIndex);
        state.batches = data.batches || [];
        renderKpis();
        renderBatchesTable();
    }

    async function saveModalBatch(andPost = false) {
        if (state.modalLines.length === 0) {
            showToast('Add at least one item line before saving.', 'error');
            return;
        }

        const btn = andPost ? $('btnSaveAndPostBatch') : $('btnSaveDraftBatch');
        btn.disabled = true;
        try {
            const saved = await apiJson(routes.saveDraft, {
                method: 'POST',
                body: JSON.stringify({
                    id: state.editingBatchId,
                    warehouse_id: $('batchWarehouseId').value || null,
                    cutover_date: $('batchCutoverDate').value,
                    offset_gl_account_id: $('batchOffsetAccountId').value || null,
                    notes: $('batchNotes').value || null,
                    lines: state.modalLines,
                }),
            });

            if (andPost && saved.batch?.id) {
                const postUrl = routes.postBatch.replace('__ID__', String(saved.batch.id));
                const posted = await apiJson(postUrl, { method: 'POST', body: '{}' });
                showToast(posted.message || 'Opening stock batch posted.', 'success');
            } else {
                showToast(saved.message || 'Opening stock draft saved.', 'success');
            }

            $('openingBatchModal').classList.add('is-hidden');
            await refreshBatches();
        } catch (err) {
            showToast(err.message, 'error');
        } finally {
            btn.disabled = false;
        }
    }

    async function handleBatchAction(action, batchId) {
        const batch = state.batches.find((b) => Number(b.id) === Number(batchId));
        if (!batch) return;

        if (action === 'view') {
            openBatchModal(batch);
            return;
        }

        if (action === 'reverse') {
            state.reversingBatchId = batch.id;
            $('reverseModalBatchLabel').textContent = `Reversing ${batch.batch_number} generates REV-${batch.batch_number} ledger, FIFO layer, and GL reversals.`;
            $('reverseReasonInput').value = '';
            $('reverseBatchModal').classList.remove('is-hidden');
            return;
        }

        try {
            const url = (action === 'post' ? routes.postBatch : routes.cancelBatch).replace('__ID__', String(batch.id));
            const res = await apiJson(url, { method: 'POST', body: '{}' });
            showToast(res.message || 'Batch updated.', 'success');
            await refreshBatches();
        } catch (err) {
            showToast(err.message, 'error');
        }
    }

    async function confirmReverseBatch() {
        if (!state.reversingBatchId) return;
        const reason = ($('reverseReasonInput')?.value || '').trim();
        if (!reason) {
            showToast('Enter a reversal reason before confirming.', 'error');
            return;
        }

        const btn = $('btnConfirmReverseBatch');
        btn.disabled = true;
        try {
            const url = routes.reverseBatch.replace('__ID__', String(state.reversingBatchId));
            const res = await apiJson(url, {
                method: 'POST',
                body: JSON.stringify({
                    reason,
                    reversal_date: $('reverseDateInput')?.value || null,
                }),
            });
            showToast(res.message || 'Opening stock batch reversed.', 'success');
            $('reverseBatchModal').classList.add('is-hidden');
            state.reversingBatchId = null;
            await refreshBatches();
        } catch (err) {
            showToast(err.message, 'error');
        } finally {
            btn.disabled = false;
        }
    }

    // ------------------------------------------------------------------
    // MASTER DATA IMPORT CENTER
    // ------------------------------------------------------------------
    function renderEntities() {
        const wrap = $('migrationEntityButtons');
        if (!wrap) return;

        wrap.innerHTML = state.entities.map((ent) => `
            <button type="button" class="ob-entity-btn ${ent.key === state.selectedEntity ? 'is-active' : ''}" data-entity-key="${esc(ent.key)}">
                <span>${esc(ent.label)}</span>
            </button>
        `).join('');

        const active = state.entities.find((e) => e.key === state.selectedEntity) || state.entities[0];
        if (active) {
            $('migrationEntityDesc').textContent = active.description;
            $('migrationExpectedCols').innerHTML = (active.columns || [])
                .map((c) => `<span class="ob-col-chip">${esc(c)}</span>`)
                .join('');
            $('migrationOpeningOptions').classList.toggle('is-hidden', active.key !== 'opening_stock');
        }
    }

    function renderMigrationLogs() {
        const tbody = $('migrationLogsBody');
        if (!tbody) return;
        if (state.logs.length === 0) {
            tbody.innerHTML = '<tr><td colspan="9" style="text-align:center;padding:18px;color:var(--text-secondary);">No CSV imports recorded yet.</td></tr>';
            return;
        }

        tbody.innerHTML = state.logs.map((l) => `
            <tr>
                <td>${esc((l.created_at || '').slice(0, 19).replace('T', ' '))}</td>
                <td><strong>${esc(l.entity_type)}</strong></td>
                <td>${esc(l.file_name || '—')}</td>
                <td class="ob-num">${Number(l.total_rows || 0)}</td>
                <td class="ob-num">${Number(l.created_count || 0)}</td>
                <td class="ob-num">${Number(l.updated_count || 0)}</td>
                <td class="ob-num">${Number(l.error_count || 0)}</td>
                <td><span class="ob-badge ${l.error_count > 0 ? 'ob-badge-draft' : 'ob-badge-posted'}">${esc(l.status)}</span></td>
                <td>${esc(l.imported_by || 'System')}</td>
            </tr>
        `).join('');
    }

    async function runMigrationImport(commit = false) {
        const csvText = ($('migrationCsvTextarea')?.value || '').trim();
        if (!state.selectedFile && !csvText) {
            showToast('Select a CSV file or paste CSV rows first.', 'error');
            return;
        }

        const btn = commit ? $('btnCommitImport') : $('btnDryRunImport');
        btn.disabled = true;

        try {
            const fd = new FormData();
            fd.append('entity', state.selectedEntity);
            if (state.selectedFile) fd.append('file', state.selectedFile);
            if (csvText) fd.append('csv_text', csvText);
            if ($('chkSkipImportErrors')?.checked) fd.append('skip_errors', '1');
            if (state.selectedEntity === 'opening_stock') {
                if ($('migCutoverDate')?.value) fd.append('cutover_date', $('migCutoverDate').value);
                if ($('migWarehouseId')?.value) fd.append('warehouse_id', $('migWarehouseId').value);
                if ($('migOffsetAccountId')?.value) fd.append('offset_gl_account_id', $('migOffsetAccountId').value);
            }

            const data = await apiJson(commit ? routes.commitImport : routes.previewImport, {
                method: 'POST',
                isFormData: true,
                body: fd,
            });

            const res = data.result || {};
            $('migrationPreviewPanel').classList.remove('is-hidden');
            $('migrationPreviewTitle').textContent = `${res.entity_label || state.selectedEntity} — ${commit ? 'Commit Summary' : 'Dry-Run Validation'}`;
            $('migrationPreviewStats').textContent = commit
                ? `Rows: ${res.total_rows} | Created: ${res.created_count} | Updated: ${res.updated_count} | Skipped/Errors: ${res.error_count}`
                : `Rows: ${res.total_rows} | Valid: ${res.valid_count} (Create: ${res.will_create}, Update: ${res.will_update}) | Errors: ${res.error_count}`;

            const rows = res.preview_rows || [];
            $('migrationPreviewBody').innerHTML = rows.map((r) => `
                <tr>
                    <td>#${r.row_number}</td>
                    <td><span class="ob-badge ${r.status === 'VALID' ? 'ob-badge-posted' : 'ob-badge-reversed'}">${esc(r.status)}</span></td>
                    <td>${esc(r.action)}</td>
                    <td>${esc(r.message)}</td>
                </tr>
            `).join('');

            if (commit) {
                showToast(`Import completed (${res.created_count} created, ${res.updated_count} updated).`, 'success');
                const logsData = await apiJson(routes.migrationLogs);
                state.logs = logsData.logs || [];
                renderMigrationLogs();
                if (res.staged_batch) {
                    await refreshBatches();
                    showToast(`Staged Draft Opening Batch ${res.staged_batch.batch_number}.`, 'success');
                }
            } else {
                showToast(res.error_count > 0 ? `Dry-run detected ${res.error_count} error(s).` : 'Dry-run passed cleanly!', res.error_count > 0 ? 'error' : 'success');
            }
        } catch (err) {
            showToast(err.message, 'error');
        } finally {
            btn.disabled = false;
        }
    }

    function bindEvents() {
        $('tabBtnCutover')?.addEventListener('click', () => switchTab('cutover'));
        $('tabBtnMigration')?.addEventListener('click', () => switchTab('migration'));
        $('btnSwitchToMigrationTop')?.addEventListener('click', () => switchTab('migration'));

        $('btnNewOpeningBatch')?.addEventListener('click', () => openBatchModal(null));
        $('btnCloseBatchModal')?.addEventListener('click', () => $('openingBatchModal').classList.add('is-hidden'));
        $('btnRefreshBatches')?.addEventListener('click', () => refreshBatches().catch((e) => showToast(e.message, 'error')));
        $('filterBatchSearch')?.addEventListener('input', renderBatchesTable);
        $('filterBatchStatus')?.addEventListener('change', renderBatchesTable);

        $('batchWarehouseId')?.addEventListener('change', refreshLocationDropdown);
        $('batchOffsetAccountId')?.addEventListener('change', renderModalLines);
        $('lineItemId')?.addEventListener('change', (e) => {
            const opt = e.target.options[e.target.selectedIndex];
            if (opt && opt.dataset.cost !== undefined && $('lineUnitCost').value === '') {
                $('lineUnitCost').value = opt.dataset.cost;
            }
        });
        $('btnAddOpeningLine')?.addEventListener('click', addLineFromBuilder);

        $('batchLinesBody')?.addEventListener('click', (e) => {
            const btn = e.target.closest('[data-remove-line]');
            if (!btn) return;
            state.modalLines.splice(Number(btn.dataset.removeLine), 1);
            renderModalLines();
        });

        $('btnSaveDraftBatch')?.addEventListener('click', () => saveModalBatch(false));
        $('btnSaveAndPostBatch')?.addEventListener('click', () => saveModalBatch(true));

        $('batchesTableBody')?.addEventListener('click', (e) => {
            const btn = e.target.closest('[data-batch-action]');
            if (!btn) return;
            handleBatchAction(btn.dataset.batchAction, btn.dataset.batchId);
        });

        $('btnCloseReverseModal')?.addEventListener('click', () => $('reverseBatchModal').classList.add('is-hidden'));
        $('btnCancelReverseModal')?.addEventListener('click', () => $('reverseBatchModal').classList.add('is-hidden'));
        $('btnConfirmReverseBatch')?.addEventListener('click', confirmReverseBatch);

        $('migrationEntityButtons')?.addEventListener('click', (e) => {
            const btn = e.target.closest('[data-entity-key]');
            if (!btn) return;
            state.selectedEntity = btn.dataset.entityKey;
            renderEntities();
        });

        $('btnDownloadCsvTemplate')?.addEventListener('click', () => {
            window.location.href = routes.templateUrl.replace('__ENTITY__', encodeURIComponent(state.selectedEntity));
        });

        $('btnPickMigrationCsv')?.addEventListener('click', () => $('migrationCsvFileInput')?.click());
        $('migrationCsvFileInput')?.addEventListener('change', (e) => {
            const file = e.target.files?.[0] || null;
            state.selectedFile = file;
            $('migrationPickedFileName').textContent = file ? `Selected: ${file.name}` : 'Choose CSV File to Upload & Validate';
        });

        $('btnDryRunImport')?.addEventListener('click', () => runMigrationImport(false));
        $('btnCommitImport')?.addEventListener('click', () => runMigrationImport(true));
    }

    document.addEventListener('DOMContentLoaded', () => {
        populateSelectors();
        renderKpis();
        renderBatchesTable();
        renderEntities();
        renderMigrationLogs();
        bindEvents();
    });
})();

