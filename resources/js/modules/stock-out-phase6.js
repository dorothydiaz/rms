(() => {
    const cfg = window.StockOutConfig || {};
    const routes = cfg.routes || {};
    const data = cfg.data || {};
    const csrf = data.csrfToken || '';

    const state = {
        waves: Array.isArray(data.initialWaves) ? [...data.initialWaves] : [],
        reservations: Array.isArray(data.initialReservations) ? [...data.initialReservations] : [],
        orders: Array.isArray(data.initialOrders) ? [...data.initialOrders] : [],
        products: Array.isArray(data.initialProducts) ? data.initialProducts : [],
        activeWave: null,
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
        if (typeof window.showOutToast === 'function') {
            window.showOutToast(msg, isError ? 'error' : 'success');
            return;
        }
        const root = $('outToastContainer');
        if (!root) return;
        const d = document.createElement('div');
        d.className = `rfq-toast ${isError ? 'is-error' : 'is-success'}`;
        d.textContent = msg;
        root.appendChild(d);
        setTimeout(() => d.remove(), 4000);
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

    const origSwitch = window.switchOutTab;
    window.switchOutTab = function (tabId) {
        const phase6 = {
            'tab-out-waves': ['tabBtnWaves', 'tab-out-waves'],
            'tab-out-reservations': ['tabBtnReservations', 'tab-out-reservations'],
        };

        Object.values(phase6).forEach(([b, p]) => {
            $(b)?.classList.remove('active');
            $(p)?.classList.add('is-hidden');
            $(p)?.classList.remove('active');
        });

        if (phase6[tabId]) {
            ['tabBtnList', 'tabBtnPickPackShip'].forEach((id) => $(id)?.classList.remove('active'));
            ['tab-out-list', 'tab-pick-pack-ship'].forEach((id) => {
                const el = $(id);
                if (el) {
                    el.classList.remove('active');
                    el.style.display = 'none';
                }
            });
            const [btnId, paneId] = phase6[tabId];
            $(btnId)?.classList.add('active');
            $(paneId)?.classList.remove('is-hidden');
            $(paneId)?.classList.add('active');
            if (tabId === 'tab-out-waves') renderWaves();
            if (tabId === 'tab-out-reservations') renderReservations();
            return;
        }

        if (typeof origSwitch === 'function') {
            origSwitch(tabId);
        }
    };

    function renderWaves() {
        const tbody = $('outWavesBody');
        if (!tbody) return;
        if (state.waves.length === 0) {
            tbody.innerHTML = '<tr><td colspan="7" style="text-align:center;padding:22px;color:var(--text-secondary);">No pick waves created yet.</td></tr>';
            return;
        }

        tbody.innerHTML = state.waves.map((w) => {
            const st = String(w.status || 'DRAFT').toUpperCase();
            let acts = '';
            if (st === 'DRAFT') {
                acts += `<button type="button" class="hr-btn hr-btn-primary hr-btn-sm" data-wave-act="release" data-wave-id="${w.id}">Release Wave</button> `;
                acts += `<button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" data-wave-act="cancel" data-wave-id="${w.id}">Cancel</button>`;
            } else if (st === 'RELEASED' || st === 'PICKING') {
                acts += `<button type="button" class="hr-btn hr-btn-primary hr-btn-sm" data-wave-act="pick" data-wave-id="${w.id}">Pick Tasks</button> `;
                acts += `<button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" data-wave-act="cancel" data-wave-id="${w.id}">Cancel</button>`;
            } else {
                acts += `<button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" data-wave-act="pick" data-wave-id="${w.id}">View Tasks</button>`;
            }

            return `
                <tr>
                    <td><strong>${esc(w.wave_number)}</strong><div>${esc(w.wave_name)}</div></td>
                    <td>${esc(w.pick_strategy)}</td>
                    <td>${esc(w.assigned_picker || 'Unassigned')}</td>
                    <td style="text-align:right;font-variant-numeric:tabular-nums;">${Number(w.total_orders || 0)}</td>
                    <td style="text-align:right;font-variant-numeric:tabular-nums;">${Number(w.total_picked_qty || 0).toFixed(2)} / ${Number(w.total_requested_qty || 0).toFixed(2)}</td>
                    <td><strong>${esc(st)}</strong></td>
                    <td style="text-align:right;">${acts}</td>
                </tr>
            `;
        }).join('');
    }

    function renderReservations() {
        const tbody = $('outReservationsBody');
        if (!tbody) return;
        if (state.reservations.length === 0) {
            tbody.innerHTML = '<tr><td colspan="7" style="text-align:center;padding:22px;color:var(--text-secondary);">No stock reservations recorded yet.</td></tr>';
            return;
        }

        tbody.innerHTML = state.reservations.map((r) => {
            const st = String(r.status || 'ACTIVE').toUpperCase();
            let acts = '—';
            if (st === 'ACTIVE') {
                acts = '';
                if (String(r.reservation_type).toUpperCase() === 'SOFT') {
                    acts += `<button type="button" class="hr-btn hr-btn-primary hr-btn-sm" data-rsv-act="promote" data-rsv-id="${r.id}">Promote HARD</button> `;
                }
                acts += `<button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" data-rsv-act="release" data-rsv-id="${r.id}">Release</button>`;
            }

            return `
                <tr>
                    <td><strong>${esc(r.reservation_number)}</strong></td>
                    <td><strong>${esc(r.sku)}</strong><div>${esc(r.item_name)}</div></td>
                    <td><strong>${esc(r.reservation_type)}</strong></td>
                    <td>${esc(r.reference_no || r.reference_type)}</td>
                    <td style="text-align:right;font-variant-numeric:tabular-nums;">${Number(r.reserved_qty || 0).toFixed(2)}</td>
                    <td>${esc(st)}</td>
                    <td style="text-align:right;">${acts}</td>
                </tr>
            `;
        }).join('');
    }

    function openWaveTasksModal(wave) {
        state.activeWave = wave;
        const st = String(wave.status || '').toUpperCase();
        const editable = ['DRAFT', 'RELEASED', 'PICKING'].includes(st);
        $('waveTasksTitle').textContent = `Pick Wave: ${wave.wave_number} (${st})`;
        $('waveTasksBody').innerHTML = (wave.tasks || []).map((t) => {
            const inp = editable
                ? `<input type="number" step="0.0001" min="0" class="hr-input" style="max-width:110px;text-align:right;" data-wave-pick-input="${t.id}" aria-label="Picked quantity for ${esc(t.sku)}" value="${Number(t.picked_qty || t.requested_qty)}">`
                : Number(t.picked_qty || 0).toFixed(2);
            return `
                <tr>
                    <td>${esc(t.storage_location || 'Main Storage')}</td>
                    <td><strong>${esc(t.sku)}</strong><div>${esc(t.item_name)}</div></td>
                    <td style="text-align:right;font-variant-numeric:tabular-nums;">${Number(t.requested_qty || 0).toFixed(2)} ${esc(t.uom)}</td>
                    <td style="text-align:right;">${inp}</td>
                    <td>${esc(t.status)}</td>
                </tr>
            `;
        }).join('');
        $('btnConfirmWavePicks').classList.toggle('is-hidden', !editable);
        $('waveTasksModal')?.classList.remove('is-hidden');
    }

    document.addEventListener('DOMContentLoaded', () => {
        const resSel = $('rsvItemId');
        if (resSel) {
            resSel.innerHTML = '<option value="">Select stocked item...</option>' +
                state.products.map((p) => `<option value="${p.id}">[${esc(p.sku)}] ${esc(p.name)} (Stock: ${Number(p.current_stock || 0)})</option>`).join('');
        }

        $('btnOpenCreateWaveModal')?.addEventListener('click', () => {
            const box = $('waveOrdersChecklist');
            const eligible = state.orders.filter((o) => !['SHIPPED', 'CANCELLED'].includes(String(o.status || '').toUpperCase()) && !o.pick_wave_id);
            if (box) {
                box.innerHTML = eligible.length
                    ? eligible.map((o) => `<label style="display:flex;align-items:center;gap:8px;font-size:0.82rem;padding:4px 0;"><input type="checkbox" name="waveOrderIds" value="${o.id}"> <span><strong>${esc(o.order_number)}</strong> — ${esc(o.destination_location || o.order_type)} (${esc(o.status)})</span></label>`).join('')
                    : '<p style="font-size:0.8rem;color:var(--text-secondary);margin:0;">No un-waved Draft/Picking orders available.</p>';
            }
            $('createWaveModal')?.classList.remove('is-hidden');
        });
        $('btnCloseCreateWaveModal')?.addEventListener('click', () => $('createWaveModal')?.classList.add('is-hidden'));
        $('btnCancelCreateWaveModal')?.addEventListener('click', () => $('createWaveModal')?.classList.add('is-hidden'));
        $('btnConfirmCreateWave')?.addEventListener('click', async () => {
            const ids = Array.from(document.querySelectorAll('input[name="waveOrderIds"]:checked')).map((c) => Number(c.value));
            try {
                const res = await apiJson(routes.createWave, {
                    method: 'POST',
                    body: JSON.stringify({
                        wave_name: $('waveNameInput')?.value || null,
                        pick_strategy: $('waveStrategyInput')?.value || 'ZONE_BIN',
                        assigned_picker: $('wavePickerInput')?.value || null,
                        stock_out_order_ids: ids,
                    }),
                });
                notify(res.message || 'Pick wave created.');
                $('createWaveModal')?.classList.add('is-hidden');
                const wRes = await apiJson(routes.wavesIndex);
                state.waves = wRes.waves || [];
                renderWaves();
            } catch (err) {
                notify(err.message, true);
            }
        });

        $('outWavesBody')?.addEventListener('click', async (e) => {
            const btn = e.target.closest('[data-wave-act]');
            if (!btn) return;
            const act = btn.dataset.waveAct;
            const id = Number(btn.dataset.waveId);
            const wave = state.waves.find((x) => Number(x.id) === id);
            if (!wave) return;

            if (act === 'pick') return openWaveTasksModal(wave);
            try {
                const url = (act === 'release' ? routes.releaseWave : routes.cancelWave).replace('__ID__', String(id));
                const res = await apiJson(url, { method: 'POST', body: JSON.stringify({ reserve_hard: true }) });
                notify(res.message || 'Wave updated.');
                const wRes = await apiJson(routes.wavesIndex);
                state.waves = wRes.waves || [];
                renderWaves();
            } catch (err) {
                notify(err.message, true);
            }
        });

        $('btnCloseWaveTasksModal')?.addEventListener('click', () => $('waveTasksModal')?.classList.add('is-hidden'));
        $('btnConfirmWavePicks')?.addEventListener('click', async () => {
            if (!state.activeWave) return;
            const picks = Array.from(document.querySelectorAll('[data-wave-pick-input]')).map((inp) => ({
                task_id: Number(inp.dataset.wavePickInput),
                picked_qty: Number(inp.value || 0),
            }));
            try {
                const res = await apiJson(routes.confirmWavePicks.replace('__ID__', String(state.activeWave.id)), {
                    method: 'POST',
                    body: JSON.stringify({ picks }),
                });
                notify(res.message || 'Wave picks confirmed.');
                $('waveTasksModal')?.classList.add('is-hidden');
                const wRes = await apiJson(routes.wavesIndex);
                state.waves = wRes.waves || [];
                renderWaves();
            } catch (err) {
                notify(err.message, true);
            }
        });

        $('btnOpenCreateReservationModal')?.addEventListener('click', () => $('createReservationModal')?.classList.remove('is-hidden'));
        $('btnCloseRsvModal')?.addEventListener('click', () => $('createReservationModal')?.classList.add('is-hidden'));
        $('btnCancelRsvModal')?.addEventListener('click', () => $('createReservationModal')?.classList.add('is-hidden'));
        $('btnConfirmCreateRsv')?.addEventListener('click', async () => {
            try {
                const res = await apiJson(routes.createReservation, {
                    method: 'POST',
                    body: JSON.stringify({
                        inventory_item_id: Number($('rsvItemId')?.value || 0),
                        reservation_type: $('rsvType')?.value || 'HARD',
                        reserved_qty: Number($('rsvQty')?.value || 0),
                        reference_no: $('rsvRefNo')?.value || null,
                    }),
                });
                notify(res.message || 'Reservation created.');
                $('createReservationModal')?.classList.add('is-hidden');
                const rRes = await apiJson(routes.reservationsIndex);
                state.reservations = rRes.reservations || [];
                renderReservations();
            } catch (err) {
                notify(err.message, true);
            }
        });

        $('outReservationsBody')?.addEventListener('click', async (e) => {
            const btn = e.target.closest('[data-rsv-act]');
            if (!btn) return;
            const act = btn.dataset.rsvAct;
            const id = btn.dataset.rsvId;
            try {
                const url = (act === 'promote' ? routes.promoteReservation : routes.releaseReservation).replace('__ID__', id);
                const res = await apiJson(url, { method: 'POST', body: '{}' });
                notify(res.message || 'Reservation updated.');
                const rRes = await apiJson(routes.reservationsIndex);
                state.reservations = rRes.reservations || [];
                renderReservations();
            } catch (err) {
                notify(err.message, true);
            }
        });
    });
})();

