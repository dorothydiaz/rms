(() => {
    const cfg = window.StockAdjustmentConfig || {};
    const routes = cfg.routes || {};
    const csrfToken = cfg.csrfToken || '';

    const state = {
        activeTab: 'adjustments',
        adjustments: Array.isArray(cfg.initialAdjustments) ? [...cfg.initialAdjustments] : [],
        reasons: Array.isArray(cfg.initialReasonCodes) ? [...cfg.initialReasonCodes] : [],
        cycleCounts: Array.isArray(cfg.initialCycleCounts) ? [...cfg.initialCycleCounts] : [],
        items: Array.isArray(cfg.initialItems) ? cfg.initialItems : [],
        warehouses: Array.isArray(cfg.initialWarehouses) ? cfg.initialWarehouses : [],
        locations: Array.isArray(cfg.initialLocations) ? cfg.initialLocations : [],
        glAccounts: Array.isArray(cfg.initialGlAccounts) ? cfg.initialGlAccounts : [],
        threshold: Number(cfg.approvalThreshold ?? 5000),
        abcSummary: cfg.abcSummary || { A: 0, B: 0, C: 0, unclassified: 0 },
        editingAdjId: null,
        editingAdjReadOnly: false,
        modalLines: [],
        activeSheetSession: null,
        editingReasonId: null,
        promptMode: null,
        promptAdjId: null,
    };

    const $ = (id) => document.getElementById(id);

    function showToast(message, type = 'info') {
        const stack = $('adjToastStack');
        if (!stack) return;
        const el = document.createElement('div');
        el.className = `adj-toast ${type === 'error' ? 'is-error' : (type === 'success' ? 'is-success' : '')}`;
        el.textContent = message;
        stack.appendChild(el);
        setTimeout(() => el.remove(), 4500);
    }

    function fmtMoney(v) {
        return '₱' + Number(v || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function fmtNum(v) {
        return Number(v || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 4 });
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
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken,
            },
            body: opts.body,
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok || data.success === false) {
            throw new Error(data.message || `Request failed (${res.status})`);
        }
        return data;
    }

    function switchTab(tab) {
        state.activeTab = tab;
        $('tabBtnAdjustments')?.classList.toggle('active', tab === 'adjustments');
        $('tabBtnCycleCounts')?.classList.toggle('active', tab === 'cycle_counts');
        $('tabBtnReasons')?.classList.toggle('active', tab === 'reasons');

        $('paneAdjustments')?.classList.toggle('is-hidden', tab !== 'adjustments');
        $('paneCycleCounts')?.classList.toggle('is-hidden', tab !== 'cycle_counts');
        $('paneReasons')?.classList.toggle('is-hidden', tab !== 'reasons');
    }

    function statusBadge(st) {
        const upper = String(st || 'DRAFT').toUpperCase();
        const cls = upper === 'POSTED' || upper === 'APPROVED_POSTED' || upper === 'APPROVED'
            ? 'adj-badge-posted'
            : upper === 'PENDING_APPROVAL' || upper === 'IN_PROGRESS' || upper === 'SUBMITTED'
                ? 'adj-badge-pending'
                : upper === 'REVERSED' || upper === 'REJECTED' || upper === 'CANCELLED'
                    ? 'adj-badge-reversed'
                    : 'adj-badge-draft';
        return `<span class="adj-badge ${cls}">${esc(upper)}</span>`;
    }

    function renderKpis() {
        let pending = 0;
        let posted = 0;
        let netImpact = 0;

        for (const a of state.adjustments) {
            const st = String(a.status || '').toUpperCase();
            if (st === 'PENDING_APPROVAL') pending++;
            if (st === 'POSTED') {
                posted++;
                netImpact += Number(a.net_value_impact || 0);
            }
        }

        const frozen = state.locations.filter((l) => Boolean(l.is_count_frozen)).length;
        $('kpiPendingApproval').textContent = String(pending);
        $('kpiPostedAdj').textContent = String(posted);
        $('kpiNetImpact').textContent = fmtMoney(netImpact);
        $('kpiFrozenBins').textContent = String(frozen);

        $('kpiAbcA').textContent = String(state.abcSummary.A || 0);
        $('kpiAbcB').textContent = String(state.abcSummary.B || 0);
        $('kpiAbcC').textContent = String(state.abcSummary.C || 0);
        $('kpiActiveCounts').textContent = String(
            state.cycleCounts.filter((c) => ['DRAFT', 'IN_PROGRESS', 'SUBMITTED'].includes(String(c.status || '').toUpperCase())).length
        );
    }

    function renderAdjustmentsTable() {
        const tbody = $('adjustmentsTableBody');
        if (!tbody) return;
        const q = ($('filterAdjSearch')?.value || '').trim().toLowerCase();
        const stF = ($('filterAdjStatus')?.value || '').trim().toUpperCase();

        const rows = state.adjustments.filter((a) => {
            if (stF && String(a.status || '').toUpperCase() !== stF) return false;
            if (!q) return true;
            return `${a.adjustment_number} ${a.reason_code} ${a.reason_name} ${a.gl_journal_number || ''} ${a.notes || ''}`.toLowerCase().includes(q);
        });

        if (rows.length === 0) {
            tbody.innerHTML = '<tr><td colspan="10" style="text-align:center;padding:24px;color:var(--text-secondary);">No stock adjustments match the current filters.</td></tr>';
            return;
        }

        tbody.innerHTML = rows.map((a) => {
            const st = String(a.status || 'DRAFT').toUpperCase();
            let acts = `<button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" data-adj-act="view" data-adj-id="${a.id}">${['DRAFT', 'REJECTED'].includes(st) ? 'Edit' : 'View'}</button>`;
            if (['DRAFT', 'REJECTED'].includes(st)) {
                if (a.requires_approval) {
                    acts += ` <button type="button" class="hr-btn hr-btn-primary hr-btn-sm" data-adj-act="submit" data-adj-id="${a.id}">Submit Approval</button>`;
                } else {
                    acts += ` <button type="button" class="hr-btn hr-btn-primary hr-btn-sm" data-adj-act="post" data-adj-id="${a.id}">Post</button>`;
                }
            } else if (st === 'PENDING_APPROVAL') {
                acts += ` <button type="button" class="hr-btn hr-btn-primary hr-btn-sm" data-adj-act="approve" data-adj-id="${a.id}">Approve</button>`;
                acts += ` <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" data-adj-act="reject" data-adj-id="${a.id}">Reject</button>`;
            } else if (st === 'APPROVED') {
                acts += ` <button type="button" class="hr-btn hr-btn-primary hr-btn-sm" data-adj-act="post" data-adj-id="${a.id}">Post</button>`;
            } else if (st === 'POSTED') {
                acts += ` <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" data-adj-act="reverse" data-adj-id="${a.id}">Reverse</button>`;
            }

            const glTxt = a.reversal_doc_no
                ? `<strong>${esc(a.reversal_doc_no)}</strong><div>${esc(a.gl_journal_number || '')}</div>`
                : esc(a.gl_journal_number || '—');

            return `
                <tr>
                    <td><strong>${esc(a.adjustment_number)}</strong></td>
                    <td>${esc(a.adjustment_date || '—')}</td>
                    <td>${esc(a.warehouse_name || 'Default Warehouse')}</td>
                    <td><strong>${esc(a.reason_code)}</strong><div>${esc(a.offset_gl_account_code || '—')} ${esc(a.offset_gl_account_name || '')}</div></td>
                    <td class="adj-num">${Number(a.total_lines || 0)}</td>
                    <td class="adj-num">${fmtMoney(a.total_abs_value)}</td>
                    <td class="adj-num"><strong>${fmtMoney(a.net_value_impact)}</strong></td>
                    <td>${statusBadge(st)}</td>
                    <td>${glTxt}</td>
                    <td class="adj-num"><div class="adj-actions-row">${acts}</div></td>
                </tr>
            `;
        }).join('');
    }

    function renderCycleCountsTable() {
        const tbody = $('cycleCountsTableBody');
        if (!tbody) return;
        if (state.cycleCounts.length === 0) {
            tbody.innerHTML = '<tr><td colspan="10" style="text-align:center;padding:24px;color:var(--text-secondary);">No cycle count audits scheduled yet.</td></tr>';
            return;
        }

        tbody.innerHTML = state.cycleCounts.map((s) => {
            const st = String(s.status || 'DRAFT').toUpperCase();
            let acts = '';
            if (st === 'DRAFT') {
                acts += `<button type="button" class="hr-btn hr-btn-primary hr-btn-sm" data-cc-act="start" data-cc-id="${s.id}">Start &amp; Freeze</button>`;
                acts += ` <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" data-cc-act="cancel" data-cc-id="${s.id}">Cancel</button>`;
            } else if (st === 'IN_PROGRESS') {
                acts += `<button type="button" class="hr-btn hr-btn-primary hr-btn-sm" data-cc-act="sheet" data-cc-id="${s.id}">Enter Blind Counts</button>`;
                acts += ` <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" data-cc-act="cancel" data-cc-id="${s.id}">Cancel</button>`;
            } else {
                acts += `<button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" data-cc-act="sheet" data-cc-id="${s.id}">${st === 'SUBMITTED' ? 'Review & Approve' : 'View Audit'}</button>`;
            }

            const varCell = s.blind_masked
                ? '<span style="color:var(--text-secondary);">Hidden (Blind)</span>'
                : `<strong>${fmtMoney(s.total_variance_value)}</strong>`;

            return `
                <tr>
                    <td><strong>${esc(s.count_number)}</strong></td>
                    <td>${esc(s.count_date || '—')}</td>
                    <td>${esc(s.warehouse_name || 'Default Warehouse')}</td>
                    <td>${esc(s.count_type)} · ABC: <strong>${esc(s.abc_filter || 'ALL')}</strong></td>
                    <td>${s.is_blind_count ? 'Blind' : 'Open'} / ${s.freeze_inventory ? 'Frozen' : 'Unfrozen'}</td>
                    <td class="adj-num">${Number(s.counted_items || 0)} / ${Number(s.total_items || 0)}</td>
                    <td class="adj-num">${varCell}</td>
                    <td>${statusBadge(st)}</td>
                    <td>${esc(s.generated_adjustment_no || '—')}</td>
                    <td class="adj-num"><div class="adj-actions-row">${acts}</div></td>
                </tr>
            `;
        }).join('');
    }

    function renderReasonsTable() {
        const tbody = $('reasonsTableBody');
        if (!tbody) return;
        tbody.innerHTML = state.reasons.map((r) => `
            <tr>
                <td><strong>${esc(r.reason_code)}</strong></td>
                <td>${esc(r.reason_name)}</td>
                <td>${esc(r.direction_mode)}</td>
                <td>${r.gl_account_code ? `${esc(r.gl_account_code)} — ${esc(r.gl_account_name || '')}` : 'Unmapped (Non-GL)'}</td>
                <td>${r.requires_notes ? 'Mandatory' : 'Optional'}</td>
                <td>${statusBadge(r.is_active ? 'APPROVED' : 'CANCELLED')}</td>
                <td class="adj-num"><button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" data-reason-edit="${r.id}">Edit</button></td>
            </tr>
        `).join('');
    }

    function populateSelectors() {
        const whOpts = ['<option value="">Default Branch Warehouse</option>'].concat(
            state.warehouses.map((w) => `<option value="${esc(w.warehouse_id)}">${esc(w.warehouse_code)} — ${esc(w.warehouse_name)}</option>`)
        ).join('');
        if ($('adjWarehouseId')) $('adjWarehouseId').innerHTML = whOpts;
        if ($('ccWarehouseId')) $('ccWarehouseId').innerHTML = whOpts;

        if ($('adjReasonCode')) {
            $('adjReasonCode').innerHTML = state.reasons.filter((r) => r.is_active)
                .map((r) => `<option value="${esc(r.reason_code)}">[${esc(r.reason_code)}] ${esc(r.reason_name)} (${esc(r.direction_mode)})</option>`)
                .join('');
        }

        if ($('adjLineItemId')) {
            $('adjLineItemId').innerHTML = '<option value="">Select stocked item...</option>' +
                state.items.map((i) => `<option value="${i.id}" data-sku="${esc(i.sku)}" data-name="${esc(i.name)}" data-uom="${esc(i.uom || 'PCS')}" data-stock="${Number(i.current_stock || 0)}" data-cost="${Number(i.cost_price || 0)}">[${esc(i.sku)}] ${esc(i.name)} (Stock: ${fmtNum(i.current_stock)})</option>`).join('');
        }

        if ($('reasonGlAccountId')) {
            $('reasonGlAccountId').innerHTML = '<option value="">None / Auto Fallback</option>' +
                state.glAccounts.map((g) => `<option value="${esc(g.account_id)}">${esc(g.account_code)} — ${esc(g.account_name)}</option>`).join('');
        }

        refreshAdjLocationSelect();
    }

    function refreshAdjLocationSelect() {
        const whId = $('adjWarehouseId')?.value || '';
        const list = whId ? state.locations.filter((l) => l.warehouse_id === whId) : state.locations;
        if ($('adjLineLocationId')) {
            $('adjLineLocationId').innerHTML = '<option value="">Default Bin</option>' +
                list.map((l) => `<option value="${esc(l.location_id)}" data-code="${esc(l.location_code)}">${esc(l.location_code)}${l.is_count_frozen ? ' (FROZEN)' : ''}</option>`).join('');
        }
    }

    function openAdjustmentModal(adj = null) {
        state.editingAdjId = adj ? adj.id : null;
        const st = adj ? String(adj.status || 'DRAFT').toUpperCase() : 'DRAFT';
        state.editingAdjReadOnly = adj !== null && !['DRAFT', 'REJECTED'].includes(st);

        $('adjustmentModalTitle').textContent = adj
            ? `${state.editingAdjReadOnly ? 'View' : 'Edit'} Stock Adjustment: ${adj.adjustment_number}`
            : 'New Stock Adjustment';
        $('adjustmentModalSub').textContent = adj
            ? `Status: ${st}${adj.gl_journal_number ? ' | GL: ' + adj.gl_journal_number : ''}${adj.rejected_reason ? ' | Rejected: ' + adj.rejected_reason : ''}`
            : 'Assigns ADJ-YYYY-NNNNN sequentially upon posting.';

        $('adjWarehouseId').value = adj?.warehouse_id || '';
        $('adjDate').value = adj?.adjustment_date || new Date().toISOString().slice(0, 10);
        if (adj?.reason_code && $('adjReasonCode')) $('adjReasonCode').value = adj.reason_code;
        $('adjNotes').value = adj?.notes || '';

        $('adjWarehouseId').disabled = state.editingAdjReadOnly;
        $('adjDate').disabled = state.editingAdjReadOnly;
        $('adjReasonCode').disabled = state.editingAdjReadOnly;
        $('adjNotes').disabled = state.editingAdjReadOnly;

        $('adjLineBuilder').classList.toggle('is-hidden', state.editingAdjReadOnly);
        $('btnSaveAdjDraft').classList.toggle('is-hidden', state.editingAdjReadOnly);

        state.modalLines = adj && Array.isArray(adj.lines) ? adj.lines.map((l) => ({ ...l })) : [];
        refreshAdjLocationSelect();
        renderAdjModalLines();
        $('adjustmentModal').classList.remove('is-hidden');
    }

    function renderAdjModalLines() {
        const tbody = $('adjLinesBody');
        if (!tbody) return;
        if (state.modalLines.length === 0) {
            tbody.innerHTML = '<tr><td colspan="7" style="text-align:center;padding:18px;color:var(--text-secondary);">No adjustment lines added yet.</td></tr>';
        } else {
            tbody.innerHTML = state.modalLines.map((l, idx) => {
                const absVal = Math.abs(Number(l.qty_delta || 0)) * Number(l.unit_cost || 0);
                const removeBtn = state.editingAdjReadOnly
                    ? '—'
                    : `<button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" data-remove-adj-line="${idx}">Remove</button>`;
                return `
                    <tr>
                        <td><strong>${esc(l.sku)}</strong><div>${esc(l.item_name)}</div></td>
                        <td>${esc(l.location_code || 'Default Bin')}</td>
                        <td class="adj-num">${fmtNum(l.system_qty_snapshot)}</td>
                        <td class="adj-num"><strong>${Number(l.qty_delta) > 0 ? '+' : ''}${fmtNum(l.qty_delta)} ${esc(l.uom || 'PCS')}</strong></td>
                        <td class="adj-num">${fmtMoney(l.unit_cost)}</td>
                        <td class="adj-num"><strong>${fmtMoney(absVal)}</strong></td>
                        <td class="adj-num">${removeBtn}</td>
                    </tr>
                `;
            }).join('');
        }

        const absTotal = state.modalLines.reduce((acc, l) => acc + (Math.abs(Number(l.qty_delta || 0)) * Number(l.unit_cost || 0)), 0);
        const netTotal = state.modalLines.reduce((acc, l) => acc + (Number(l.qty_delta || 0) * Number(l.unit_cost || 0)), 0);
        $('adjTotalAbsValue').textContent = fmtMoney(absTotal);
        $('adjNetImpactValue').textContent = fmtMoney(netTotal);

        const reason = state.reasons.find((r) => r.reason_code === ($('adjReasonCode')?.value || ''));
        $('adjGlAccountLabel').textContent = reason && reason.gl_account_code
            ? `${reason.gl_account_code} — ${reason.gl_account_name}`
            : 'Default / Non-GL';

        const exceeds = absTotal > state.threshold;
        $('adjThresholdAlert').classList.toggle('is-hidden', !exceeds);
        $('adjThresholdAlertText').textContent = `Monetary Gate Active: Value (${fmtMoney(absTotal)}) exceeds policy threshold (${fmtMoney(state.threshold)}). Submission & Approval required before Posting.`;

        if (!state.editingAdjReadOnly) {
            $('btnSubmitAdjForApproval').classList.toggle('is-hidden', !exceeds);
            $('btnPostAdjDirect').classList.toggle('is-hidden', exceeds);
        } else {
            $('btnSubmitAdjForApproval').classList.add('is-hidden');
            $('btnPostAdjDirect').classList.add('is-hidden');
        }
    }

    function addAdjLine() {
        const sel = $('adjLineItemId');
        const opt = sel?.options[sel.selectedIndex];
        const itemId = Number(sel?.value || 0);
        const delta = Number($('adjLineQtyDelta')?.value || 0);
        const cost = Number($('adjLineUnitCost')?.value || 0);

        if (!itemId || !opt) {
            showToast('Select an item first.', 'error');
            return;
        }
        if (delta === 0) {
            showToast('Quantity delta cannot be zero.', 'error');
            return;
        }

        const locSel = $('adjLineLocationId');
        const locOpt = locSel && locSel.selectedIndex >= 0 ? locSel.options[locSel.selectedIndex] : null;
        state.modalLines.push({
            inventory_item_id: itemId,
            sku: opt.dataset.sku || '',
            item_name: opt.dataset.name || '',
            uom: opt.dataset.uom || 'PCS',
            system_qty_snapshot: Number(opt.dataset.stock || 0),
            location_id: locSel?.value || null,
            location_code: locOpt?.dataset?.code || null,
            qty_delta: delta,
            unit_cost: cost,
        });

        $('adjLineItemId').value = '';
        $('adjLineQtyDelta').value = '';
        $('adjLineUnitCost').value = '';
        renderAdjModalLines();
    }

    async function refreshAdjustments() {
        const data = await apiJson(routes.adjustmentsIndex);
        state.adjustments = data.adjustments || [];
        renderKpis();
        renderAdjustmentsTable();
    }

    async function saveAdjustment(mode) {
        if (state.modalLines.length === 0) {
            showToast('Add at least one line first.', 'error');
            return;
        }
        try {
            const saved = await apiJson(routes.saveDraft, {
                method: 'POST',
                body: JSON.stringify({
                    id: state.editingAdjId,
                    warehouse_id: $('adjWarehouseId').value || null,
                    adjustment_date: $('adjDate').value,
                    reason_code: $('adjReasonCode').value,
                    notes: $('adjNotes').value || null,
                    lines: state.modalLines,
                }),
            });

            const adjId = saved.adjustment?.id;
            if (mode === 'submit' && adjId) {
                const sub = await apiJson(routes.submitAdj.replace('__ID__', String(adjId)), { method: 'POST', body: '{}' });
                showToast(sub.message || 'Submitted for approval.', 'success');
            } else if (mode === 'post' && adjId) {
                const post = await apiJson(routes.postAdj.replace('__ID__', String(adjId)), { method: 'POST', body: '{}' });
                showToast(post.message || 'Adjustment posted.', 'success');
            } else {
                showToast(saved.message || 'Draft saved.', 'success');
            }
            $('adjustmentModal').classList.add('is-hidden');
            await refreshAdjustments();
        } catch (err) {
            showToast(err.message, 'error');
        }
    }

    function openSheetModal(session) {
        state.activeSheetSession = session;
        const st = String(session.status || '').toUpperCase();
        const isEditable = st === 'IN_PROGRESS';
        const isSubmitted = st === 'SUBMITTED';

        $('ccSheetTitle').textContent = `Cycle Count: ${session.count_number}`;
        $('ccSheetSub').textContent = `Status: ${st} | Warehouse: ${session.warehouse_name || 'Default'} | Scope: ${session.abc_filter || 'ALL'}`;
        $('ccBlindBanner').classList.toggle('is-hidden', !session.blind_masked);

        const tbody = $('ccSheetLinesBody');
        tbody.innerHTML = (session.lines || []).map((l) => {
            const sysCell = l.blind_masked ? '<span style="color:var(--text-secondary);">Blind</span>' : fmtNum(l.system_qty);
            const varCell = l.blind_masked ? '—' : `<strong>${Number(l.variance_qty) > 0 ? '+' : ''}${fmtNum(l.variance_qty)}</strong> (${fmtMoney(l.variance_value)})`;
            const countCell = isEditable
                ? `<input type="number" step="0.0001" min="0" class="hr-input adj-num" style="max-width:120px;" data-cc-line-input="${l.id}" aria-label="Counted quantity for ${esc(l.sku)}" value="${l.counted_qty ?? ''}">`
                : fmtNum(l.counted_qty ?? 0);

            return `
                <tr>
                    <td><strong>${esc(l.sku)}</strong><div>${esc(l.item_name)}</div></td>
                    <td>${esc(l.abc_class || '—')}</td>
                    <td>${esc(l.location_code || 'Default Bin')}</td>
                    <td class="adj-num">${sysCell}</td>
                    <td class="adj-num">${countCell}</td>
                    <td class="adj-num">${varCell}</td>
                </tr>
            `;
        }).join('');

        $('btnSaveBlindCounts').classList.toggle('is-hidden', !isEditable);
        $('btnSubmitBlindCounts').classList.toggle('is-hidden', !isEditable);
        $('btnApproveAutoPostCc').classList.toggle('is-hidden', !isSubmitted);
        $('cycleCountSheetModal').classList.remove('is-hidden');
    }

    async function refreshCycleCounts() {
        const data = await apiJson(routes.cycleCountsIndex);
        state.cycleCounts = data.sessions || [];
        if (data.abc_summary) state.abcSummary = data.abc_summary;
        renderKpis();
        renderCycleCountsTable();
    }

    async function saveAndMaybeSubmitCounts(andSubmit = false) {
        if (!state.activeSheetSession) return;
        const inputs = Array.from(document.querySelectorAll('[data-cc-line-input]'));
        const counts = inputs.map((inp) => ({
            line_id: Number(inp.dataset.ccLineInput),
            counted_qty: inp.value === '' ? null : Number(inp.value),
        }));

        try {
            const rec = await apiJson(routes.recordCycleCount.replace('__ID__', String(state.activeSheetSession.id)), {
                method: 'POST',
                body: JSON.stringify({ counts }),
            });
            state.activeSheetSession = rec.session;
            if (andSubmit) {
                const sub = await apiJson(routes.submitCycleCount.replace('__ID__', String(state.activeSheetSession.id)), { method: 'POST', body: '{}' });
                state.activeSheetSession = sub.session;
                showToast(sub.message || 'Cycle count submitted.', 'success');
                openSheetModal(sub.session);
            } else {
                showToast(rec.message || 'Counts saved.', 'success');
            }
            await refreshCycleCounts();
        } catch (err) {
            showToast(err.message, 'error');
        }
    }

    function bindEvents() {
        $('tabBtnAdjustments')?.addEventListener('click', () => switchTab('adjustments'));
        $('tabBtnCycleCounts')?.addEventListener('click', () => switchTab('cycle_counts'));
        $('tabBtnReasons')?.addEventListener('click', () => switchTab('reasons'));

        $('btnNewAdjustmentTop')?.addEventListener('click', () => openAdjustmentModal(null));
        $('btnCloseAdjModal')?.addEventListener('click', () => $('adjustmentModal').classList.add('is-hidden'));
        $('btnRefreshAdjustments')?.addEventListener('click', () => refreshAdjustments().catch((e) => showToast(e.message, 'error')));
        $('filterAdjSearch')?.addEventListener('input', renderAdjustmentsTable);
        $('filterAdjStatus')?.addEventListener('change', renderAdjustmentsTable);

        $('adjWarehouseId')?.addEventListener('change', refreshAdjLocationSelect);
        $('adjReasonCode')?.addEventListener('change', renderAdjModalLines);
        $('adjLineItemId')?.addEventListener('change', (e) => {
            const opt = e.target.options[e.target.selectedIndex];
            if (opt && opt.dataset.cost !== undefined && $('adjLineUnitCost').value === '') {
                $('adjLineUnitCost').value = opt.dataset.cost;
            }
        });
        $('btnAddAdjLine')?.addEventListener('click', addAdjLine);
        $('adjLinesBody')?.addEventListener('click', (e) => {
            const btn = e.target.closest('[data-remove-adj-line]');
            if (!btn) return;
            state.modalLines.splice(Number(btn.dataset.removeAdjLine), 1);
            renderAdjModalLines();
        });

        $('btnSaveAdjDraft')?.addEventListener('click', () => saveAdjustment('draft'));
        $('btnSubmitAdjForApproval')?.addEventListener('click', () => saveAdjustment('submit'));
        $('btnPostAdjDirect')?.addEventListener('click', () => saveAdjustment('post'));

        $('adjustmentsTableBody')?.addEventListener('click', async (e) => {
            const btn = e.target.closest('[data-adj-act]');
            if (!btn) return;
            const act = btn.dataset.adjAct;
            const id = Number(btn.dataset.adjId);
            const adj = state.adjustments.find((x) => Number(x.id) === id);
            if (!adj) return;

            if (act === 'view') return openAdjustmentModal(adj);
            if (act === 'reject' || act === 'reverse') {
                state.promptMode = act;
                state.promptAdjId = id;
                $('adjPromptTitle').textContent = act === 'reverse' ? `Reverse ${adj.adjustment_number}` : `Reject ${adj.adjustment_number}`;
                $('adjPromptSub').textContent = act === 'reverse'
                    ? 'Generates REV-ADJ ledger & FIFO/WAVG layer restoration + GL reversal.'
                    : 'Returns adjustment to REJECTED state for correction.';
                $('adjPromptDateWrap').classList.toggle('is-hidden', act !== 'reverse');
                $('adjPromptReason').value = '';
                $('adjActionPromptModal').classList.remove('is-hidden');
                return;
            }

            try {
                const map = { submit: routes.submitAdj, approve: routes.approveAdj, post: routes.postAdj };
                const res = await apiJson(map[act].replace('__ID__', String(id)), { method: 'POST', body: '{}' });
                showToast(res.message || 'Done.', 'success');
                await refreshAdjustments();
            } catch (err) {
                showToast(err.message, 'error');
            }
        });

        $('btnClosePromptModal')?.addEventListener('click', () => $('adjActionPromptModal').classList.add('is-hidden'));
        $('btnCancelPromptModal')?.addEventListener('click', () => $('adjActionPromptModal').classList.add('is-hidden'));
        $('btnConfirmPromptModal')?.addEventListener('click', async () => {
            const reason = ($('adjPromptReason')?.value || '').trim();
            if (!reason) return showToast('Reason is required.', 'error');
            try {
                const url = (state.promptMode === 'reverse' ? routes.reverseAdj : routes.rejectAdj).replace('__ID__', String(state.promptAdjId));
                const res = await apiJson(url, {
                    method: 'POST',
                    body: JSON.stringify({ reason, reversal_date: $('adjPromptDate')?.value || null }),
                });
                showToast(res.message || 'Done.', 'success');
                $('adjActionPromptModal').classList.add('is-hidden');
                await refreshAdjustments();
            } catch (err) {
                showToast(err.message, 'error');
            }
        });

        // Cycle Count triggers
        const openNewCc = () => {
            switchTab('cycle_counts');
            $('createCycleCountModal').classList.remove('is-hidden');
        };
        $('btnNewCycleCountTop')?.addEventListener('click', openNewCc);
        $('btnNewCycleCountTab')?.addEventListener('click', openNewCc);
        $('btnCloseCreateCcModal')?.addEventListener('click', () => $('createCycleCountModal').classList.add('is-hidden'));
        $('btnCancelCreateCcModal')?.addEventListener('click', () => $('createCycleCountModal').classList.add('is-hidden'));
        $('btnConfirmCreateCc')?.addEventListener('click', async () => {
            try {
                const res = await apiJson(routes.createCycleCount, {
                    method: 'POST',
                    body: JSON.stringify({
                        warehouse_id: $('ccWarehouseId').value || null,
                        count_date: $('ccDate').value,
                        abc_filter: $('ccAbcFilter').value,
                        is_blind_count: $('ccBlindToggle').checked,
                        freeze_inventory: $('ccFreezeToggle').checked,
                        notes: $('ccNotes').value || null,
                    }),
                });
                showToast(res.message || 'Cycle count scheduled.', 'success');
                $('createCycleCountModal').classList.add('is-hidden');
                await refreshCycleCounts();
            } catch (err) {
                showToast(err.message, 'error');
            }
        });

        $('btnRecomputeAbc')?.addEventListener('click', async () => {
            try {
                const res = await apiJson(routes.recomputeAbc, { method: 'POST', body: '{}' });
                state.abcSummary = res.abc_summary || state.abcSummary;
                showToast(res.message || 'ABC classes recomputed.', 'success');
                renderKpis();
            } catch (err) {
                showToast(err.message, 'error');
            }
        });

        $('cycleCountsTableBody')?.addEventListener('click', async (e) => {
            const btn = e.target.closest('[data-cc-act]');
            if (!btn) return;
            const act = btn.dataset.ccAct;
            const id = Number(btn.dataset.ccId);
            const sess = state.cycleCounts.find((s) => Number(s.id) === id);
            if (!sess) return;

            if (act === 'sheet') return openSheetModal(sess);

            try {
                const url = (act === 'start' ? routes.startCycleCount : routes.cancelCycleCount).replace('__ID__', String(id));
                const res = await apiJson(url, { method: 'POST', body: '{}' });
                showToast(res.message || 'Session updated.', 'success');
                await refreshCycleCounts();
            } catch (err) {
                showToast(err.message, 'error');
            }
        });

        $('btnCloseCcSheetModal')?.addEventListener('click', () => $('cycleCountSheetModal').classList.add('is-hidden'));
        $('btnSaveBlindCounts')?.addEventListener('click', () => saveAndMaybeSubmitCounts(false));
        $('btnSubmitBlindCounts')?.addEventListener('click', () => saveAndMaybeSubmitCounts(true));
        $('btnApproveAutoPostCc')?.addEventListener('click', async () => {
            if (!state.activeSheetSession) return;
            try {
                const res = await apiJson(routes.approvePostCycleCount.replace('__ID__', String(state.activeSheetSession.id)), {
                    method: 'POST',
                    body: '{}',
                });
                showToast(res.message || 'Cycle count approved.', 'success');
                $('cycleCountSheetModal').classList.add('is-hidden');
                await refreshCycleCounts();
                await refreshAdjustments();
            } catch (err) {
                showToast(err.message, 'error');
            }
        });

        // Reason Codes
        $('btnNewReasonCode')?.addEventListener('click', () => {
            state.editingReasonId = null;
            $('reasonCodeInput').value = '';
            $('reasonNameInput').value = '';
            $('reasonDirectionInput').value = 'DECREASE';
            $('reasonGlAccountId').value = '';
            $('reasonRequiresNotes').checked = false;
            $('reasonModal').classList.remove('is-hidden');
        });
        $('reasonsTableBody')?.addEventListener('click', (e) => {
            const btn = e.target.closest('[data-reason-edit]');
            if (!btn) return;
            const r = state.reasons.find((x) => Number(x.id) === Number(btn.dataset.reasonEdit));
            if (!r) return;
            state.editingReasonId = r.id;
            $('reasonCodeInput').value = r.reason_code;
            $('reasonNameInput').value = r.reason_name;
            $('reasonDirectionInput').value = r.direction_mode;
            $('reasonGlAccountId').value = r.gl_account_id || '';
            $('reasonRequiresNotes').checked = Boolean(r.requires_notes);
            $('reasonModal').classList.remove('is-hidden');
        });
        $('btnCloseReasonModal')?.addEventListener('click', () => $('reasonModal').classList.add('is-hidden'));
        $('btnCancelReasonModal')?.addEventListener('click', () => $('reasonModal').classList.add('is-hidden'));
        $('btnConfirmSaveReason')?.addEventListener('click', async () => {
            try {
                const res = await apiJson(routes.saveReason, {
                    method: 'POST',
                    body: JSON.stringify({
                        id: state.editingReasonId,
                        reason_code: $('reasonCodeInput').value,
                        reason_name: $('reasonNameInput').value,
                        direction_mode: $('reasonDirectionInput').value,
                        gl_account_id: $('reasonGlAccountId').value || null,
                        requires_notes: $('reasonRequiresNotes').checked,
                        is_active: true,
                    }),
                });
                state.reasons = res.reasons || state.reasons;
                showToast(res.message || 'Reason code saved.', 'success');
                $('reasonModal').classList.add('is-hidden');
                populateSelectors();
                renderReasonsTable();
            } catch (err) {
                showToast(err.message, 'error');
            }
        });
    }

    document.addEventListener('DOMContentLoaded', () => {
        populateSelectors();
        renderKpis();
        renderAdjustmentsTable();
        renderCycleCountsTable();
        renderReasonsTable();
        bindEvents();
    });
})();

