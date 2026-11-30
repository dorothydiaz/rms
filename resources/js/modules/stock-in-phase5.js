(() => {
    const cfg = window.StockInConfig || {};
    const routes = cfg.routes || {};
    const data = cfg.data || {};
    const csrf = data.csrfToken || '';

    const state = {
        receipts: Array.isArray(data.initialReceipts) ? [...data.initialReceipts] : [],
        matchBoard: Array.isArray(data.initialMatchBoard) ? [...data.initialMatchBoard] : [],
        vouchers: Array.isArray(data.initialLandedCostVouchers) ? [...data.initialLandedCostVouchers] : [],
        rules: Array.isArray(data.initialPutawayRules) ? [...data.initialPutawayRules] : [],
        bins: Array.isArray(data.initialWarehouseBins) ? data.initialWarehouseBins : [],
        statusFilter: 'ALL',
        searchQuery: '',
        reverseTargetId: null,
    };

    const $ = (id) => document.getElementById(id);

    function fmtMoney(v) {
        return '₱' + Number(v || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function esc(s) {
        return String(s ?? '')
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
                'X-CSRF-TOKEN': csrf,
            },
            body: opts.body,
        });
        const json = await res.json().catch(() => ({}));
        if (!res.ok || json.success === false) {
            throw new Error(json.message || `Request failed (${res.status})`);
        }
        return json;
    }

    function notify(msg, isError = false) {
        if (typeof window.showGrnToast === 'function') {
            window.showGrnToast(msg, isError ? 'error' : 'success');
        } else {
            // Fallback lightweight toast inside Stock In root
            const root = $('grnToastContainer');
            if (!root) return;
            const d = document.createElement('div');
            d.className = `rfq-toast ${isError ? 'is-error' : 'is-success'}`;
            d.textContent = msg;
            root.appendChild(d);
            setTimeout(() => d.remove(), 4000);
        }
    }

    // Extend existing switchGrnMode without modifying stock-in.js
    const origSwitch = window.switchGrnMode;
    window.switchGrnMode = function (mode) {
        const phase5Ids = {
            grn_register: ['tabBtnGrnRegister', 'panelGrnRegister'],
            landed_costs: ['tabBtnLandedCosts', 'panelLandedCosts'],
            putaway_rules: ['tabBtnPutawayRules', 'panelPutawayRules'],
        };

        Object.values(phase5Ids).forEach(([btnId, paneId]) => {
            $(btnId)?.classList.remove('active');
            $(paneId)?.classList.add('is-hidden');
            $(paneId)?.classList.remove('active');
        });

        if (phase5Ids[mode]) {
            ['tabBtnOrdersQueue', 'tabBtnIntakeBuilder'].forEach((id) => $(id)?.classList.remove('active'));
            ['panelOrdersQueue', 'panelIntakeBuilder'].forEach((id) => {
                const el = $(id);
                if (el) el.style.display = 'none';
            });
            const [btnId, paneId] = phase5Ids[mode];
            $(btnId)?.classList.add('active');
            $(paneId)?.classList.remove('is-hidden');
            $(paneId)?.classList.add('active');
            if (mode === 'grn_register') renderGrnRegister();
            if (mode === 'landed_costs') renderLandedCostVouchers();
            if (mode === 'putaway_rules') renderPutawayRules();
            return;
        }

        if (typeof origSwitch === 'function') {
            origSwitch(mode);
        }
    };

    function renderReceiptStatusPill(st) {
        const up = String(st || 'COMPLETED').toUpperCase();
        if (up === 'DRAFT') {
            return '<span class="grn-semantic-pill grn-pill-draft">Draft GRN</span>';
        }
        if (up === 'REVERSED' || up === 'CANCELLED') {
            return `<span class="grn-semantic-pill grn-pill-reversed">${esc(up)}</span>`;
        }
        return '<span class="grn-semantic-pill grn-pill-posted">Posted</span>';
    }

    function renderMatchStatusPill(matchStatus) {
        const up = String(matchStatus || 'PENDING_BILL').toUpperCase();
        if (up === 'MATCHED') {
            return '<span class="grn-semantic-pill grn-pill-matched">3-Way Matched</span>';
        }
        if (up === 'DIRECT_NO_PO') {
            return '<span class="grn-semantic-pill grn-pill-direct">Direct Receipt</span>';
        }
        if (['OVER_BILLED', 'QTY_MISMATCH', 'PRICE_VARIANCE', 'VARIANCE'].includes(up)) {
            return `<span class="grn-semantic-pill grn-pill-variance">${esc(up.replace(/_/g, ' '))}</span>`;
        }
        return '<span class="grn-semantic-pill grn-pill-pending">Pending Bill</span>';
    }

    function isVarianceMatchStatus(matchStatus) {
        return ['OVER_BILLED', 'QTY_MISMATCH', 'PRICE_VARIANCE', 'VARIANCE'].includes(String(matchStatus || '').toUpperCase());
    }

    function renderGrnRegisterKpis(rows) {
        const total = rows.length;
        let matched = 0;
        let pending = 0;
        let variance = 0;
        rows.forEach((r) => {
            const m = String(r.three_way_match_status || 'PENDING_BILL').toUpperCase();
            if (m === 'MATCHED') matched++;
            else if (m === 'PENDING_BILL') pending++;
            else if (isVarianceMatchStatus(m)) variance++;
        });
        if ($('regKpiTotal')) $('regKpiTotal').textContent = String(total);
        if ($('regKpiMatched')) $('regKpiMatched').textContent = String(matched);
        if ($('regKpiPending')) $('regKpiPending').textContent = String(pending);
        if ($('regKpiVariance')) $('regKpiVariance').textContent = String(variance);
        if ($('badgeGrnRegisterCount')) $('badgeGrnRegisterCount').textContent = String(total);
    }

    function syncRegisterFilterUi() {
        document.querySelectorAll('[data-reg-filter]').forEach((btn) => {
            btn.classList.toggle('is-active', btn.dataset.regFilter === state.statusFilter);
        });
        document.querySelectorAll('[data-reg-kpi]').forEach((btn) => {
            btn.classList.toggle('is-selected', btn.dataset.regKpi === state.statusFilter);
        });
    }

    function renderGrnRegister() {
        const tbody = $('grnRegisterBody');
        if (!tbody) return;
        const allRows = state.matchBoard.length > 0 ? state.matchBoard : state.receipts;
        renderGrnRegisterKpis(allRows);
        syncRegisterFilterUi();

        const q = String(state.searchQuery || '').trim().toLowerCase();
        const rows = allRows.filter((r) => {
            const st = String(r.status || '').toUpperCase();
            const m = String(r.three_way_match_status || (r.po_number ? 'PENDING_BILL' : 'DIRECT_NO_PO')).toUpperCase();
            if (state.statusFilter === 'MATCHED' && m !== 'MATCHED') return false;
            if (state.statusFilter === 'PENDING_BILL' && m !== 'PENDING_BILL') return false;
            if (state.statusFilter === 'VARIANCE' && !isVarianceMatchStatus(m)) return false;
            if (state.statusFilter === 'DIRECT_NO_PO' && m !== 'DIRECT_NO_PO' && r.po_number) return false;
            if (state.statusFilter === 'REVERSED' && !['REVERSED', 'CANCELLED'].includes(st)) return false;

            if (q) {
                const hay = [r.grn_number, r.po_number, r.vendor_name, r.gl_journal_number, r.reversal_doc_no, r.delivery_location]
                    .filter(Boolean)
                    .join(' ')
                    .toLowerCase();
                if (!hay.includes(q)) return false;
            }
            return true;
        });

        if (rows.length === 0) {
            tbody.innerHTML = '<tr><td colspan="9" class="grn-reg-empty">No matching Goods Receipts found. Adjust filters or receive stock in the Intake Sheet.</td></tr>';
            return;
        }

        tbody.innerHTML = rows.map((r) => {
            const st = String(r.status || '').toUpperCase();
            const matchSt = r.three_way_match_status || (r.po_number ? 'PENDING_BILL' : 'DIRECT_NO_PO');
            let acts = '';
            if (r.po_number) {
                acts += `<button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" data-p5-match="${r.id}">Inspect 3-Way</button> `;
            }
            if (st === 'DRAFT') {
                acts += `<button type="button" class="hr-btn hr-btn-primary hr-btn-sm" data-p5-post-grn="${r.id}">Post GRN</button> `;
            } else if (!['CANCELLED', 'REVERSED'].includes(st)) {
                acts += `<button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" data-p5-reverse-grn="${r.id}">Reverse</button>`;
            }
            const dateStr = r.received_at ? String(r.received_at).slice(0, 16) : '';
            const poCell = r.po_number
                ? `<strong>${esc(r.po_number)}</strong>`
                : '<span class="grn-voucher-meta">Direct Inbound</span>';
            const glCell = r.reversal_doc_no
                ? `<span class="grn-semantic-pill grn-pill-reversed">${esc(r.reversal_doc_no)}</span>`
                : `<span class="grn-voucher-code">${esc(r.gl_journal_number || '—')}</span>`;

            return `
                <tr>
                    <td>
                        <div class="grn-voucher-cell">
                            <span class="grn-voucher-code">${esc(r.grn_number)}</span>
                            <span class="grn-voucher-meta">${esc(dateStr || 'Posted Receipt')}</span>
                        </div>
                    </td>
                    <td>${poCell}</td>
                    <td>
                        <div class="grn-voucher-cell">
                            <strong>${esc(r.vendor_name || '—')}</strong>
                            ${r.delivery_location ? `<span class="grn-voucher-meta">${esc(r.delivery_location)}</span>` : ''}
                        </div>
                    </td>
                    <td>${renderReceiptStatusPill(st)}</td>
                    <td>${renderMatchStatusPill(matchSt)}</td>
                    <td class="grn-td-num">${fmtMoney(r.items_subtotal)}</td>
                    <td class="grn-td-num">${fmtMoney(r.landed_cost_allocated_total)}</td>
                    <td>${glCell}</td>
                    <td class="grn-td-actions">${acts}</td>
                </tr>
            `;
        }).join('');
    }

    function renderLandedCostVouchers() {
        const tbody = $('landedCostVouchersBody');
        if (!tbody) return;
        if (state.vouchers.length === 0) {
            tbody.innerHTML = '<tr><td colspan="9" style="text-align:center;padding:22px;color:var(--text-secondary);">No landed cost vouchers allocated yet.</td></tr>';
            return;
        }

        tbody.innerHTML = state.vouchers.map((v) => {
            const st = String(v.status || 'POSTED').toUpperCase();
            const act = st === 'POSTED'
                ? `<button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" data-p5-rev-lcv="${v.id}">Reverse</button>`
                : esc(v.reversal_doc_no || st);
            return `
                <tr>
                    <td><strong>${esc(v.voucher_number)}</strong></td>
                    <td>${esc(v.grn_number)}</td>
                    <td>${esc((v.allocation_date || '').slice(0, 10))}</td>
                    <td>${esc(v.allocation_method)}</td>
                    <td style="text-align:right;font-variant-numeric:tabular-nums;"><strong>${fmtMoney(v.total_landed_cost)}</strong></td>
                    <td style="text-align:right;font-variant-numeric:tabular-nums;">${fmtMoney(v.allocated_to_inventory)}</td>
                    <td style="text-align:right;font-variant-numeric:tabular-nums;">${fmtMoney(v.allocated_to_cogs)}</td>
                    <td>${esc(st)} ${v.gl_journal_number ? '· ' + esc(v.gl_journal_number) : ''}</td>
                    <td style="text-align:right;">${act}</td>
                </tr>
            `;
        }).join('');
    }

    function renderPutawayRules() {
        const tbody = $('putawayRulesBody');
        if (!tbody) return;
        if (state.rules.length === 0) {
            tbody.innerHTML = '<tr><td colspan="7" style="text-align:center;padding:22px;color:var(--text-secondary);">No custom putaway rules configured yet. Incoming stock uses Warehouse Default Bins.</td></tr>';
            return;
        }

        tbody.innerHTML = state.rules.map((r) => {
            const crit = [r.match_category ? `Category: ${r.match_category}` : '', r.match_inventory_class ? `Class: ${r.match_inventory_class}` : '']
                .filter(Boolean).join(' · ') || 'All Items';
            return `
                <tr>
                    <td style="text-align:right;font-variant-numeric:tabular-nums;"><strong>${Number(r.priority || 10)}</strong></td>
                    <td><strong>${esc(r.rule_name)}</strong></td>
                    <td>${esc(crit)}</td>
                    <td><strong>${esc(r.target_location_code)}</strong> (${esc(r.target_location_name || '')})</td>
                    <td>${r.requires_cold_chain ? 'Cold Chain' : 'Standard'}</td>
                    <td>${r.is_active ? 'Active' : 'Inactive'}</td>
                    <td style="text-align:right;"><button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" data-p5-del-rule="${r.id}">Delete</button></td>
                </tr>
            `;
        }).join('');
    }

    function populateModals() {
        if ($('lcGrnId')) {
            const postedGrns = state.receipts.filter((r) => !['DRAFT', 'CANCELLED', 'REVERSED'].includes(String(r.status || '').toUpperCase()));
            $('lcGrnId').innerHTML = postedGrns.map((r) => `<option value="${r.id}">${esc(r.grn_number)} (${esc(r.vendor_name || 'Direct')} · ${fmtMoney(r.items_subtotal)})</option>`).join('');
        }
        if ($('prTargetBinId')) {
            const pickable = state.bins.filter((b) => !b.is_quarantine);
            $('prTargetBinId').innerHTML = pickable.map((b) => `<option value="${esc(b.location_id)}">${esc(b.location_code)} — ${esc(b.location_name || 'Bin')}</option>`).join('');
        }
    }

    async function refreshMatchBoard() {
        const res = await apiJson(routes.matchBoard);
        state.matchBoard = res.board || [];
        renderGrnRegister();
        return state.matchBoard;
    }

    function openReverseModal(grnId) {
        const grn = (state.matchBoard.length > 0 ? state.matchBoard : state.receipts).find((r) => Number(r.id) === Number(grnId));
        state.reverseTargetId = Number(grnId);
        if ($('grnReverseModalSubtitle')) {
            $('grnReverseModalSubtitle').textContent = grn
                ? `Reversing ${grn.grn_number} (${grn.vendor_name || 'Vendor'}) posts an immutable REV-GRN entry, backs out inventory & FIFO layers, and creates a reversing GL journal entry.`
                : 'This posts an immutable REV-GRN entry, backs out inventory stock & FIFO layers, and creates a reversing GL journal entry.';
        }
        if ($('grnReverseReasonInput')) $('grnReverseReasonInput').value = '';
        $('grnReverseModal')?.classList.remove('is-hidden');
        setTimeout(() => $('grnReverseReasonInput')?.focus(), 20);
    }

    function closeReverseModal() {
        state.reverseTargetId = null;
        $('grnReverseModal')?.classList.add('is-hidden');
    }

    document.addEventListener('DOMContentLoaded', () => {
        populateModals();
        renderGrnRegisterKpis(state.matchBoard.length > 0 ? state.matchBoard : state.receipts);

        $('btnRefreshGrnRegister')?.addEventListener('click', async () => {
            try {
                await refreshMatchBoard();
            } catch (e) {
                notify(e.message, true);
            }
        });

        $('grnRegSearchInput')?.addEventListener('input', (e) => {
            state.searchQuery = e.target.value || '';
            renderGrnRegister();
        });

        document.querySelectorAll('[data-reg-filter]').forEach((btn) => {
            btn.addEventListener('click', () => {
                state.statusFilter = btn.dataset.regFilter || 'ALL';
                renderGrnRegister();
            });
        });

        document.querySelectorAll('[data-reg-kpi]').forEach((btn) => {
            btn.addEventListener('click', () => {
                state.statusFilter = btn.dataset.regKpi || 'ALL';
                renderGrnRegister();
            });
        });

        $('btnCloseMatchReport')?.addEventListener('click', () => $('grnThreeWayMatchCard')?.classList.add('is-hidden'));
        $('btnCloseReverseGrnModal')?.addEventListener('click', closeReverseModal);
        $('btnCancelReverseGrnModal')?.addEventListener('click', closeReverseModal);
        $('btnConfirmReverseGrn')?.addEventListener('click', async () => {
            if (!state.reverseTargetId) return;
            const reason = String($('grnReverseReasonInput')?.value || '').trim();
            if (!reason) {
                notify('Please enter an audit reason before reversing this GRN.', true);
                $('grnReverseReasonInput')?.focus();
                return;
            }
            const btn = $('btnConfirmReverseGrn');
            if (btn) btn.disabled = true;
            try {
                const res = await apiJson(routes.reverseGrn.replace('__ID__', state.reverseTargetId), {
                    method: 'POST',
                    body: JSON.stringify({ reason }),
                });
                notify(res.message || 'GRN reversed atomically.');
                closeReverseModal();
                await refreshMatchBoard();
            } catch (err) {
                notify(err.message, true);
            } finally {
                if (btn) btn.disabled = false;
            }
        });

        window.addEventListener('rms:grn-posted', () => {
            refreshMatchBoard().catch(() => {});
        });

        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && !$('grnReverseModal')?.classList.contains('is-hidden')) {
                closeReverseModal();
            }
        });

        $('grnRegisterBody')?.addEventListener('click', async (e) => {
            const matchBtn = e.target.closest('[data-p5-match]');
            if (matchBtn) {
                try {
                    const res = await apiJson(routes.threeWayMatch.replace('__ID__', matchBtn.dataset.p5Match), { method: 'POST', body: '{}' });
                    const m = res.match || {};
                    const lines = Array.isArray(m.lines) ? m.lines : [];
                    $('grnThreeWayMatchCard')?.classList.remove('is-hidden');
                    $('matchReportTitle').textContent = `3-Way Match Breakdown: ${m.grn_number || ''}`;
                    if ($('matchReportBadge')) {
                        $('matchReportBadge').innerHTML = renderMatchStatusPill(m.match_status);
                    }
                    $('matchReportSub').textContent = `PO: ${m.po_number || 'Direct Receipt'} · Vendor: ${m.vendor_name || '—'} · Evaluated ${lines.length} line(s)`;

                    const poTotal = lines.reduce((acc, l) => acc + (Number(l.po_qty || 0) * Number(l.po_unit_price || 0)), 0);
                    const grnTotal = lines.reduce((acc, l) => acc + (Number(l.grn_accepted_qty || 0) * Number(l.po_unit_price || 0)), 0);
                    const billedTotal = lines.reduce((acc, l) => acc + (Number(l.billed_qty || 0) * Number(l.billed_unit_price || 0)), 0);
                    if ($('matchSummaryMetrics')) {
                        $('matchSummaryMetrics').innerHTML = `
                            <div class="grn-match-metric-box">
                                <div class="grn-match-metric-label">PO Contract Value</div>
                                <div class="grn-match-metric-val">${fmtMoney(poTotal)}</div>
                            </div>
                            <div class="grn-match-metric-box">
                                <div class="grn-match-metric-label">GRN Accepted Value</div>
                                <div class="grn-match-metric-val">${fmtMoney(grnTotal)}</div>
                            </div>
                            <div class="grn-match-metric-box">
                                <div class="grn-match-metric-label">Vendor Billed Value</div>
                                <div class="grn-match-metric-val">${fmtMoney(billedTotal)}</div>
                            </div>
                        `;
                    }

                    const billsBar = $('matchLinkedBills');
                    const bills = Array.isArray(m.vendor_bills) ? m.vendor_bills : [];
                    if (billsBar) {
                        if (bills.length > 0) {
                            billsBar.classList.remove('is-hidden');
                            billsBar.innerHTML = '<strong>Linked Vendor Bills:</strong> ' + bills.map((b) =>
                                `<span>${esc(b.vendor_bill_number)}${b.vendor_invoice_number ? ' (Inv ' + esc(b.vendor_invoice_number) + ')' : ''} — ${fmtMoney(b.bill_total_amount)} [${esc(b.status)}]</span>`
                            ).join(' · ');
                        } else {
                            billsBar.classList.add('is-hidden');
                            billsBar.innerHTML = '';
                        }
                    }

                    $('grnThreeWayMatchLinesBody').innerHTML = lines.map((l) => {
                        const qtyVar = Number(l.qty_variance || 0);
                        const priceVar = Number(l.price_variance || 0);
                        const qtyCls = Math.abs(qtyVar) > 0.0001 ? 'grn-var-alert' : 'grn-var-zero';
                        const priceCls = Math.abs(priceVar) > 0.01 ? 'grn-var-alert' : 'grn-var-zero';
                        return `
                            <tr>
                                <td><strong>${esc(l.sku)}</strong><div class="grn-voucher-meta">${esc(l.item_name)}</div></td>
                                <td class="grn-td-num">${Number(l.po_qty || 0).toFixed(2)}</td>
                                <td class="grn-td-num">${fmtMoney(l.po_unit_price)}</td>
                                <td class="grn-td-num">${Number(l.grn_accepted_qty || 0).toFixed(2)}</td>
                                <td class="grn-td-num">${Number(l.billed_qty || 0).toFixed(2)}</td>
                                <td class="grn-td-num">${fmtMoney(l.billed_unit_price)}</td>
                                <td class="grn-td-num ${qtyCls}">${qtyVar > 0 ? '+' : ''}${qtyVar.toFixed(2)}</td>
                                <td class="grn-td-num ${priceCls}">${priceVar > 0 ? '+' : ''}${fmtMoney(priceVar)}</td>
                                <td>${renderMatchStatusPill(l.line_status)}</td>
                            </tr>
                        `;
                    }).join('');
                    await refreshMatchBoard();
                } catch (err) {
                    notify(err.message, true);
                }
                return;
            }

            const postBtn = e.target.closest('[data-p5-post-grn]');
            if (postBtn) {
                try {
                    const res = await apiJson(routes.postGrnDraft.replace('__ID__', postBtn.dataset.p5PostGrn), { method: 'POST', body: '{}' });
                    notify(res.message || 'GRN posted.');
                    await refreshMatchBoard();
                } catch (err) {
                    notify(err.message, true);
                }
                return;
            }

            const revBtn = e.target.closest('[data-p5-reverse-grn]');
            if (revBtn) {
                openReverseModal(revBtn.dataset.p5ReverseGrn);
            }
        });

        $('btnOpenAllocateLandedCostModal')?.addEventListener('click', () => {
            populateModals();
            $('landedCostModal')?.classList.remove('is-hidden');
        });
        $('btnCloseLcModal')?.addEventListener('click', () => $('landedCostModal')?.classList.add('is-hidden'));
        $('btnCancelLcModal')?.addEventListener('click', () => $('landedCostModal')?.classList.add('is-hidden'));
        $('btnConfirmAllocateLc')?.addEventListener('click', async () => {
            try {
                const res = await apiJson(routes.allocateLandedCost, {
                    method: 'POST',
                    body: JSON.stringify({
                        goods_receipt_id: Number($('lcGrnId')?.value || 0),
                        allocation_date: $('lcDate')?.value,
                        allocation_method: $('lcMethod')?.value,
                        vendor_bill_ref: $('lcVendorBillRef')?.value || null,
                        freight_cost: Number($('lcFreight')?.value || 0),
                        customs_cost: Number($('lcCustoms')?.value || 0),
                        insurance_cost: Number($('lcInsurance')?.value || 0),
                        handling_cost: Number($('lcHandling')?.value || 0),
                    }),
                });
                notify(res.message || 'Landed cost allocated.');
                $('landedCostModal')?.classList.add('is-hidden');
                const lv = await apiJson(routes.landedCostsIndex);
                state.vouchers = lv.vouchers || [];
                renderLandedCostVouchers();
            } catch (err) {
                notify(err.message, true);
            }
        });

        $('landedCostVouchersBody')?.addEventListener('click', async (e) => {
            const rev = e.target.closest('[data-p5-rev-lcv]');
            if (!rev) return;
            const reason = window.prompt('Enter reversal reason for Landed Cost Voucher:');
            if (!reason) return;
            try {
                const res = await apiJson(routes.reverseLandedCost.replace('__ID__', rev.dataset.p5RevLcv), {
                    method: 'POST',
                    body: JSON.stringify({ reason }),
                });
                notify(res.message || 'Voucher reversed.');
                const lv = await apiJson(routes.landedCostsIndex);
                state.vouchers = lv.vouchers || [];
                renderLandedCostVouchers();
            } catch (err) {
                notify(err.message, true);
            }
        });

        $('btnOpenPutawayRuleModal')?.addEventListener('click', () => {
            populateModals();
            $('putawayRuleModal')?.classList.remove('is-hidden');
        });
        $('btnClosePrModal')?.addEventListener('click', () => $('putawayRuleModal')?.classList.add('is-hidden'));
        $('btnCancelPrModal')?.addEventListener('click', () => $('putawayRuleModal')?.classList.add('is-hidden'));
        $('btnConfirmSavePr')?.addEventListener('click', async () => {
            try {
                const res = await apiJson(routes.savePutawayRule, {
                    method: 'POST',
                    body: JSON.stringify({
                        rule_name: $('prName')?.value,
                        priority: Number($('prPriority')?.value || 10),
                        match_category: $('prMatchCategory')?.value || null,
                        target_location_id: $('prTargetBinId')?.value,
                        requires_cold_chain: Boolean($('prColdChain')?.checked),
                    }),
                });
                state.rules = res.rules || state.rules;
                notify(res.message || 'Putaway rule saved.');
                $('putawayRuleModal')?.classList.add('is-hidden');
                renderPutawayRules();
            } catch (err) {
                notify(err.message, true);
            }
        });

        $('putawayRulesBody')?.addEventListener('click', async (e) => {
            const del = e.target.closest('[data-p5-del-rule]');
            if (!del) return;
            try {
                const res = await apiJson(routes.deletePutawayRule.replace('__ID__', del.dataset.p5DelRule), { method: 'DELETE' });
                state.rules = res.rules || [];
                notify(res.message || 'Deleted.');
                renderPutawayRules();
            } catch (err) {
                notify(err.message, true);
            }
        });
    });
})();

