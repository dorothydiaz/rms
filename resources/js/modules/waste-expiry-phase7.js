(() => {
    const cfg = window.WasteExpiryConfig || {};
    const routes = cfg.routes || {};
    const data = cfg.data || {};
    const csrf = data.csrfToken || '';

    const state = {
        returns: Array.isArray(data.initialReturns) ? [...data.initialReturns] : [],
        serials: Array.isArray(data.initialSerials) ? [...data.initialSerials] : [],
        products: Array.isArray(data.initialProducts) ? data.initialProducts : [],
        customers: Array.isArray(data.initialCustomers) ? data.initialCustomers : [],
        vendors: Array.isArray(data.initialVendors) ? data.initialVendors : [],
        activeRma: null,
        lastTrace: null,
    };

    const $ = (id) => document.getElementById(id);

    function esc(s) {
        return String(s ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function notify(msg, isError = false) {
        if (typeof window.showWstToast === 'function') {
            window.showWstToast(msg, isError ? 'error' : 'success');
            return;
        }
        let root = $('wstPhase7Toast');
        if (!root) {
            root = document.createElement('div');
            root.id = 'wstPhase7Toast';
            root.style.cssText = 'position:fixed;bottom:20px;right:20px;z-index:11000;display:grid;gap:8px;';
            document.body.appendChild(root);
        }
        const el = document.createElement('div');
        el.style.cssText = `padding:10px 14px;border-radius:10px;font-size:0.84rem;font-weight:600;color:#fff;background:${isError ? '#dc2626' : '#7e22ce'};box-shadow:0 8px 20px rgba(15,23,42,0.18);`;
        el.textContent = msg;
        root.appendChild(el);
        setTimeout(() => el.remove(), 4000);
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

    const origSwitch = window.switchTab;
    window.switchTab = function (tabId) {
        const phase7 = {
            'tab-returns': ['btnTabReturns', 'tab-returns'],
            'tab-traceability': ['btnTabTraceability', 'tab-traceability'],
        };

        Object.values(phase7).forEach(([btnId, paneId]) => {
            $(btnId)?.classList.remove('active');
            $(paneId)?.classList.remove('active');
            $(paneId)?.classList.add('is-hidden');
        });

        if (phase7[tabId]) {
            document.querySelectorAll('.tab-btn').forEach((b) => b.classList.remove('active'));
            document.querySelectorAll('.wst-tab-panel').forEach((p) => p.classList.remove('active'));
            const [btnId, paneId] = phase7[tabId];
            $(btnId)?.classList.add('active');
            $(paneId)?.classList.remove('is-hidden');
            $(paneId)?.classList.add('active');
            if (tabId === 'tab-returns') renderReturns();
            if (tabId === 'tab-traceability') renderSerials();
            return;
        }

        if (typeof origSwitch === 'function') {
            origSwitch(tabId);
        }
    };

    function renderReturns() {
        const tbody = $('returnsRegistryBody');
        const badge = $('badgeCountReturns');
        if (badge) badge.textContent = String(state.returns.length);
        if (!tbody) return;

        if (!state.returns.length) {
            tbody.innerHTML = '<tr><td colspan="7" style="text-align:center;padding:22px;color:#64748b;">No Customer RMA or Vendor RTV returns recorded yet.</td></tr>';
            return;
        }

        tbody.innerHTML = state.returns.map((r) => {
            const st = String(r.status || 'DRAFT').toUpperCase();
            const isRma = String(r.return_type || '') === 'CUSTOMER_RMA';
            const party = isRma ? (r.customer_name || 'Walk-In Customer') : (r.vendor_name || 'Supplier');
            const memo = r.accounting_memo_number ? `<div style="font-size:0.75rem;color:#6d28d9;">Memo: ${esc(r.accounting_memo_number)}</div>` : '';
            const act = (isRma && st === 'QUARANTINE')
                ? `<button type="button" class="hr-btn hr-btn-primary hr-btn-sm" data-rma-inspect="${r.id}">Inspect &amp; Dispose</button>`
                : '—';

            return `
                <tr>
                    <td><strong>${esc(r.return_number)}</strong>${memo}</td>
                    <td>${isRma ? 'Customer RMA' : 'Vendor RTV'}</td>
                    <td>${esc(party)}</td>
                    <td style="text-align:right;font-variant-numeric:tabular-nums;">${Number(r.total_qty || 0).toFixed(2)}</td>
                    <td style="text-align:right;font-variant-numeric:tabular-nums;">₱${Number(r.total_credit_debit_amount || 0).toFixed(2)}</td>
                    <td><strong>${esc(st)}</strong></td>
                    <td style="text-align:right;">${act}</td>
                </tr>
            `;
        }).join('');
    }

    function renderSerials() {
        const tbody = $('serialRegistryBody');
        const badge = $('badgeCountTraceability');
        if (badge) badge.textContent = String(state.serials.length);
        if (!tbody) return;

        if (!state.serials.length) {
            tbody.innerHTML = '<tr><td colspan="6" style="text-align:center;padding:22px;color:#64748b;">No serial numbers registered yet.</td></tr>';
            return;
        }

        tbody.innerHTML = state.serials.map((s) => {
            const recallTag = s.recall_flag ? ' <span class="hr-badge hr-badge-red">RECALLED</span>' : '';
            return `
                <tr>
                    <td><strong>${esc(s.serial_number)}</strong>${recallTag}</td>
                    <td><strong>${esc(s.sku)}</strong><div>${esc(s.item_name)}</div></td>
                    <td>${esc(s.batch_lot_no || '—')}</td>
                    <td>${esc(s.expiry_date ? String(s.expiry_date).slice(0, 10) : '—')}</td>
                    <td>${esc(s.status)}</td>
                    <td style="text-align:right;">
                        <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" data-trace-id="${esc(s.serial_number)}">Trace</button>
                    </td>
                </tr>
            `;
        }).join('');
    }

    function renderTraceResult(trace) {
        const box = $('recallTraceResultBox');
        if (!box || !trace) return;
        const sum = trace.impact_summary || {};
        const deliveries = (trace.customer_deliveries || []).map((d) =>
            `<li>${esc(d.order?.order_number || d.stock_out_order_id)} — ${esc(d.order?.customer_name || d.order?.destination_location || 'Customer')} (${Number(d.packed_qty || d.requested_qty || 0).toFixed(2)} ${esc(d.uom)})</li>`
        ).join('') || '<li>No outbound customer deliveries matched.</li>';

        const receipts = (trace.inbound_receipts || []).map((r) =>
            `<li>${esc(r.receipt?.grn_number || r.goods_receipt_id)} — ${esc(r.receipt?.supplier_name || 'Supplier')} (Lot: ${esc(r.lot_number)})</li>`
        ).join('') || '<li>No inbound supplier GRNs matched.</li>';

        box.innerHTML = `
            <div style="border:1px solid #e2e8f0;border-radius:10px;padding:14px;background:#faf5ff;">
                <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:8px;">
                    <strong>Recall Lineage for: ${esc(trace.query)}</strong>
                    <span style="font-size:0.8rem;color:#475569;">Serials: ${Number(sum.serials_count || 0)} | Recalled: ${Number(sum.recalled_serials_count || 0)} | Receipts: ${Number(sum.receipts_count || 0)} | Transfers: ${Number(sum.transfers_count || 0)} | Deliveries: ${Number(sum.deliveries_count || 0)}</span>
                </div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;font-size:0.82rem;">
                    <div><strong>Inbound Supplier Receipts:</strong><ul style="margin:4px 0 0 18px;">${receipts}</ul></div>
                    <div><strong>Customer Deliveries / Destinations:</strong><ul style="margin:4px 0 0 18px;">${deliveries}</ul></div>
                </div>
            </div>
        `;
    }

    function openInspectModal(rma) {
        state.activeRma = rma;
        $('inspectRmaTitle').textContent = `QC Inspect RMA: ${rma.return_number}`;
        $('inspectRmaLinesBody').innerHTML = (rma.lines || []).map((l) => `
            <tr>
                <td><strong>${esc(l.sku)}</strong><div>${esc(l.item_name)}</div></td>
                <td style="text-align:right;font-variant-numeric:tabular-nums;">${Number(l.return_qty || 0).toFixed(2)}</td>
                <td>
                    <select class="wst-form-control" data-rma-disp="${l.id}" aria-label="QC Disposition for ${esc(l.sku)}">
                        <option value="RESTOCK">RESTOCK (Release to Available)</option>
                        <option value="REPAIR">REPAIR (Keep in Repair Bay)</option>
                        <option value="SCRAP">SCRAP (Condemn &amp; Write Off)</option>
                    </select>
                </td>
            </tr>
        `).join('');
        $('inspectRmaModal')?.classList.remove('is-hidden');
    }

    document.addEventListener('DOMContentLoaded', () => {
        const itemOpts = '<option value="">Select stocked item...</option>' +
            state.products.map((p) => `<option value="${p.id}">[${esc(p.sku)}] ${esc(p.name)}</option>`).join('');
        ['rmaItemId', 'rtvItemId', 'serialItemId'].forEach((id) => {
            if ($(id)) $(id).innerHTML = itemOpts;
        });

        const vndSel = $('rtvVendorId');
        if (vndSel) {
            vndSel.innerHTML = '<option value="">Select supplier...</option>' +
                state.vendors.map((v) => `<option value="${v.id}">${esc(v.legal_name)} (${esc(v.vendor_code)})</option>`).join('');
        }

        $('btnOpenCreateRmaModal')?.addEventListener('click', () => $('createRmaModal')?.classList.remove('is-hidden'));
        $('btnCloseRmaModal')?.addEventListener('click', () => $('createRmaModal')?.classList.add('is-hidden'));
        $('btnCancelRmaModal')?.addEventListener('click', () => $('createRmaModal')?.classList.add('is-hidden'));

        $('btnConfirmCreateRma')?.addEventListener('click', async () => {
            try {
                const res = await apiJson(routes.createRma, {
                    method: 'POST',
                    body: JSON.stringify({
                        customer_name: $('rmaCustomerName')?.value || 'Walk-In Customer',
                        invoice_number: $('rmaInvoiceNo')?.value || null,
                        reason_summary: $('rmaReason')?.value || 'Customer Return for QC Inspection',
                        lines: [{
                            inventory_item_id: Number($('rmaItemId')?.value || 0),
                            return_qty: Number($('rmaQty')?.value || 0),
                            batch_lot_no: $('rmaLotNo')?.value || null,
                            serial_number: $('rmaSerialNo')?.value || null,
                        }],
                    }),
                });
                notify(res.message || 'Customer RMA received.');
                $('createRmaModal')?.classList.add('is-hidden');
                const rRes = await apiJson(routes.returnsIndex);
                state.returns = rRes.returns || [];
                renderReturns();
            } catch (err) {
                notify(err.message, true);
            }
        });

        $('returnsRegistryBody')?.addEventListener('click', (e) => {
            const btn = e.target.closest('[data-rma-inspect]');
            if (!btn) return;
            const rma = state.returns.find((x) => Number(x.id) === Number(btn.dataset.rmaInspect));
            if (rma) openInspectModal(rma);
        });

        $('btnCloseInspectRmaModal')?.addEventListener('click', () => $('inspectRmaModal')?.classList.add('is-hidden'));
        $('btnCancelInspectRmaModal')?.addEventListener('click', () => $('inspectRmaModal')?.classList.add('is-hidden'));
        $('btnConfirmInspectRma')?.addEventListener('click', async () => {
            if (!state.activeRma) return;
            const dispositions = Array.from(document.querySelectorAll('[data-rma-disp]')).map((sel) => ({
                line_id: Number(sel.dataset.rmaDisp),
                disposition: sel.value,
            }));
            try {
                const res = await apiJson(routes.inspectRma.replace('__ID__', String(state.activeRma.id)), {
                    method: 'POST',
                    body: JSON.stringify({
                        create_credit_note: Boolean($('inspectRmaCreditCheck')?.checked),
                        dispositions,
                    }),
                });
                notify(res.message || 'RMA inspected.');
                $('inspectRmaModal')?.classList.add('is-hidden');
                const rRes = await apiJson(routes.returnsIndex);
                state.returns = rRes.returns || [];
                renderReturns();
            } catch (err) {
                notify(err.message, true);
            }
        });

        $('btnOpenCreateRtvModal')?.addEventListener('click', () => $('createRtvModal')?.classList.remove('is-hidden'));
        $('btnCloseRtvModal')?.addEventListener('click', () => $('createRtvModal')?.classList.add('is-hidden'));
        $('btnCancelRtvModal')?.addEventListener('click', () => $('createRtvModal')?.classList.add('is-hidden'));
        $('btnConfirmCreateRtv')?.addEventListener('click', async () => {
            try {
                const res = await apiJson(routes.createRtv, {
                    method: 'POST',
                    body: JSON.stringify({
                        vendor_id: $('rtvVendorId')?.value ? Number($('rtvVendorId').value) : null,
                        grn_number: $('rtvGrnNo')?.value || null,
                        reason_summary: $('rtvReason')?.value || 'Defective Supplier Stock',
                        lines: [{
                            inventory_item_id: Number($('rtvItemId')?.value || 0),
                            return_qty: Number($('rtvQty')?.value || 0),
                            batch_lot_no: $('rtvLotNo')?.value || null,
                        }],
                    }),
                });
                notify(res.message || 'Vendor RTV posted.');
                $('createRtvModal')?.classList.add('is-hidden');
                const rRes = await apiJson(routes.returnsIndex);
                state.returns = rRes.returns || [];
                renderReturns();
            } catch (err) {
                notify(err.message, true);
            }
        });

        $('btnOpenRegisterSerialModal')?.addEventListener('click', () => $('registerSerialModal')?.classList.remove('is-hidden'));
        $('btnCloseSerialModal')?.addEventListener('click', () => $('registerSerialModal')?.classList.add('is-hidden'));
        $('btnCancelSerialModal')?.addEventListener('click', () => $('registerSerialModal')?.classList.add('is-hidden'));
        $('btnConfirmRegisterSerial')?.addEventListener('click', async () => {
            try {
                const res = await apiJson(routes.registerSerials, {
                    method: 'POST',
                    body: JSON.stringify({
                        inventory_item_id: Number($('serialItemId')?.value || 0),
                        serial_number: $('serialNumbersInput')?.value || '',
                        batch_lot_no: $('serialLotInput')?.value || null,
                        expiry_date: $('serialExpiryInput')?.value || null,
                    }),
                });
                notify(res.message || 'Serial numbers registered.');
                $('registerSerialModal')?.classList.add('is-hidden');
                const sRes = await apiJson(routes.serialsIndex);
                state.serials = sRes.serials || [];
                renderSerials();
            } catch (err) {
                notify(err.message, true);
            }
        });

        $('btnRunRecallTrace')?.addEventListener('click', async () => {
            const q = $('recallSearchInput')?.value || '';
            try {
                const res = await apiJson(`${routes.recallSearch}?q=${encodeURIComponent(q)}`);
                state.lastTrace = res.trace;
                renderTraceResult(res.trace);
            } catch (err) {
                notify(err.message, true);
            }
        });

        $('btnFlagRecallHold')?.addEventListener('click', async () => {
            const identifier = $('recallSearchInput')?.value || '';
            try {
                const res = await apiJson(routes.recallHold, {
                    method: 'POST',
                    body: JSON.stringify({ identifier, reason: 'QA Recall Hold Initiated' }),
                });
                notify(res.message || 'Recall hold applied.');
                renderTraceResult(res.recall?.trace);
                const sRes = await apiJson(routes.serialsIndex);
                state.serials = sRes.serials || [];
                renderSerials();
            } catch (err) {
                notify(err.message, true);
            }
        });

        $('serialRegistryBody')?.addEventListener('click', (e) => {
            const btn = e.target.closest('[data-trace-id]');
            if (!btn) return;
            if ($('recallSearchInput')) $('recallSearchInput').value = btn.dataset.traceId;
            $('btnRunRecallTrace')?.click();
        });
    });
})();

