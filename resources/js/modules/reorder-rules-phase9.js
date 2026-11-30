(() => {
    const cfg = window.ReorderRulesConfig || {};
    const routes = cfg.routes || {};
    const csrf = cfg.csrfToken || '';

    const state = {
        priceLists: Array.isArray(cfg.initialPriceLists) ? [...cfg.initialPriceLists] : [],
        forecastRuns: Array.isArray(cfg.initialForecastRuns) ? [...cfg.initialForecastRuns] : [],
        items: Array.isArray(cfg.items) ? cfg.items : [],
        vendors: Array.isArray(cfg.vendors) ? cfg.vendors : [],
        lastForecast: null,
    };

    const $ = (id) => document.getElementById(id);

    function esc(s) {
        return String(s ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function money(n) {
        return '₱' + Number(n || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function num(n, dec = 2) {
        return Number(n || 0).toLocaleString('en-PH', { minimumFractionDigits: dec, maximumFractionDigits: dec });
    }

    function notify(msg, isError = false) {
        const root = $('rrToastContainer');
        if (!root) return;
        const d = document.createElement('div');
        d.className = 'rr-toast';
        d.innerHTML = `<i class="ph ${isError ? 'ph-x-circle' : 'ph-check-circle'}" style="font-size:1.15rem;color:${isError ? '#f87171' : '#4ade80'};"></i><span>${esc(msg)}</span>`;
        root.appendChild(d);
        setTimeout(() => d.remove(), 3500);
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

    const origSwitch = window.switchRrTab;
    window.switchRrTab = function (tabName) {
        ['pane-vpl', 'pane-mrp'].forEach((id) => {
            $(id)?.classList.add('is-hidden');
            $(id)?.classList.remove('active');
        });

        if (typeof origSwitch === 'function') {
            origSwitch(tabName);
        }

        if (tabName === 'vpl') {
            $('pane-vpl')?.classList.remove('is-hidden');
            $('pane-vpl')?.classList.add('active');
            renderPriceLists();
        } else if (tabName === 'mrp') {
            $('pane-mrp')?.classList.remove('is-hidden');
            $('pane-mrp')?.classList.add('active');
        }
    };

    function renderPriceLists() {
        const tbody = $('vplRegistryBody');
        const badge = $('tabBadgeVpl');
        if (badge) badge.textContent = String(state.priceLists.length);
        if (!tbody) return;

        if (!state.priceLists.length) {
            tbody.innerHTML = '<tr><td colspan="7" style="text-align:center;padding:22px;color:#64748b;">No vendor price list entries configured yet.</td></tr>';
            return;
        }

        tbody.innerHTML = state.priceLists.map((v) => {
            const tiers = Array.isArray(v.price_tiers) && v.price_tiers.length
                ? v.price_tiers.map((t) => `${num(t.min_qty, 0)}+ → ${money(t.unit_price)}`).join(' | ')
                : 'Flat rate';
            return `
                <tr>
                    <td><strong>${esc(v.sku)}</strong><div>${esc(v.uom)}</div></td>
                    <td><strong>#${Number(v.rank_priority || 1)}</strong> — ${esc(v.vendor_name)}<div><small>${esc(v.vendor_code)}</small></div></td>
                    <td class="num"><strong>${money(v.unit_price)}</strong></td>
                    <td><small>${esc(tiers)}</small></td>
                    <td class="num">${num(v.moq, 0)}</td>
                    <td class="num">${Number(v.lead_time_days || 3)}d (±${num(v.lead_time_std_days || 0, 1)}d)</td>
                    <td style="text-align:right;">
                        <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" data-vpl-del="${v.id}">Remove</button>
                    </td>
                </tr>
            `;
        }).join('');
    }

    function renderForecastResult(forecast) {
        state.lastForecast = forecast;
        const sum = forecast.summary || {};
        const banner = $('mrpSummaryBanner');
        if (banner) {
            banner.innerHTML = `<strong>Run ${esc(sum.run_number || '')}:</strong> Analyzed ${Number(sum.total_skus_analyzed || 0)} active SKUs | BOM Raw Materials Required: ${Number(sum.bom_raw_materials_count || 0)} | Estimated Total PO Spend: <strong>${money(sum.total_suggested_purchase_value)}</strong>`;
        }

        const fgBody = $('mrpForecastBody');
        const fg = forecast.finished_goods_forecast || [];
        if (fgBody) {
            fgBody.innerHTML = fg.length
                ? fg.map((f) => `
                    <tr>
                        <td><strong>${esc(f.sku)}</strong><div>${esc(f.item_name)}</div></td>
                        <td class="num">${num(f.avg_daily_demand)}/d</td>
                        <td class="num">${num(f.safety_stock)}</td>
                        <td class="num">${num(f.reorder_point)}</td>
                        <td class="num">${num(f.current_atp)}</td>
                        <td class="num"><strong>${num(f.suggested_order_qty)}</strong></td>
                        <td>${esc(f.preferred_vendor_name)}<div><small>${money(f.unit_price)} / ${esc(f.uom)}</small></div></td>
                    </tr>
                `).join('')
                : '<tr><td colspan="7" style="text-align:center;padding:18px;color:#64748b;">No historical outbound consumption data in selected lookback window.</td></tr>';
        }

        const rmBody = $('mrpRawMaterialsBody');
        const rms = forecast.mrp_raw_material_requirements || [];
        if (rmBody) {
            rmBody.innerHTML = rms.length
                ? rms.map((r) => `
                    <tr>
                        <td><strong>${esc(r.sku)}</strong><div>${esc(r.item_name)}</div></td>
                        <td><small>${esc((r.sources || []).join(', '))}</small></td>
                        <td class="num">${num(r.gross_requirement)}</td>
                        <td class="num">${num(r.current_atp)}</td>
                        <td class="num"><strong>${num(r.suggested_order_qty)}</strong></td>
                        <td>${esc(r.preferred_vendor_name)}</td>
                        <td class="num"><strong>${money(r.estimated_purchase_value)}</strong></td>
                    </tr>
                `).join('')
                : '<tr><td colspan="7" style="text-align:center;padding:18px;color:#64748b;">Zero BOM raw-material shortages detected.</td></tr>';
        }
    }

    document.addEventListener('DOMContentLoaded', () => {
        const itemSel = $('vplItemId');
        if (itemSel) {
            itemSel.innerHTML = '<option value="">Select SKU...</option>' +
                state.items.map((i) => `<option value="${i.id}">[${esc(i.sku)}] ${esc(i.name)} (${esc(i.uom)})</option>`).join('');
        }
        const vndSel = $('vplVendorId');
        if (vndSel) {
            vndSel.innerHTML = '<option value="">Select vendor...</option>' +
                state.vendors.map((v) => `<option value="${v.id}">${esc(v.legal_name)} (${esc(v.vendor_code)})</option>`).join('');
        }

        $('btnOpenVplModal')?.addEventListener('click', () => $('vplModal')?.classList.remove('is-hidden'));
        $('btnCloseVplModal')?.addEventListener('click', () => $('vplModal')?.classList.add('is-hidden'));
        $('btnCancelVplModal')?.addEventListener('click', () => $('vplModal')?.classList.add('is-hidden'));

        $('btnConfirmSaveVpl')?.addEventListener('click', async () => {
            const tierMin = Number($('vplTierMinQty')?.value || 0);
            const tierPrice = Number($('vplTierPrice')?.value || 0);
            const tiers = (tierMin > 0 && tierPrice > 0) ? [{ min_qty: tierMin, unit_price: tierPrice }] : [];
            try {
                const res = await apiJson(routes.vplSave, {
                    method: 'POST',
                    body: JSON.stringify({
                        inventory_item_id: Number($('vplItemId')?.value || 0),
                        vendor_id: Number($('vplVendorId')?.value || 0),
                        rank_priority: Number($('vplRankInput')?.value || 1),
                        unit_price: Number($('vplUnitPriceInput')?.value || 0),
                        moq: Number($('vplMoqInput')?.value || 1),
                        lead_time_days: Number($('vplLeadDaysInput')?.value || 3),
                        lead_time_std_days: Number($('vplLeadStdInput')?.value || 0),
                        price_tiers: tiers,
                    }),
                });
                notify(res.message || 'Price list saved.');
                $('vplModal')?.classList.add('is-hidden');
                const lRes = await apiJson(routes.vplIndex);
                state.priceLists = lRes.price_lists || [];
                renderPriceLists();
            } catch (err) {
                notify(err.message, true);
            }
        });

        $('vplRegistryBody')?.addEventListener('click', async (e) => {
            const btn = e.target.closest('[data-vpl-del]');
            if (!btn) return;
            try {
                await apiJson(routes.vplDelete.replace('__ID__', btn.dataset.vplDel), { method: 'DELETE' });
                notify('Vendor price list deleted.');
                const lRes = await apiJson(routes.vplIndex);
                state.priceLists = lRes.price_lists || [];
                renderPriceLists();
            } catch (err) {
                notify(err.message, true);
            }
        });

        $('btnRunMrpForecast')?.addEventListener('click', async () => {
            try {
                const res = await apiJson(routes.mrpForecastRun, {
                    method: 'POST',
                    body: JSON.stringify({
                        lookback_days: Number($('mrpLookbackDays')?.value || 90),
                        horizon_days: Number($('mrpHorizonDays')?.value || 30),
                        seasonality_factor: Number($('mrpSeasonality')?.value || 1.0),
                        service_level_z: Number($('mrpZScore')?.value || 1.65),
                    }),
                });
                notify(res.message || 'Forecast & MRP completed.');
                renderForecastResult(res.forecast || {});
            } catch (err) {
                notify(err.message, true);
            }
        });

        $('btnApplySafetyStock')?.addEventListener('click', async () => {
            const items = state.lastForecast?.finished_goods_forecast || [];
            if (!items.length) return notify('Run Forecast & MRP first.', true);
            try {
                const res = await apiJson(routes.mrpApplySafetyStock, {
                    method: 'POST',
                    body: JSON.stringify({ items }),
                });
                notify(res.message || 'Safety stock applied.');
            } catch (err) {
                notify(err.message, true);
            }
        });

        $('btnConvertMrpPo')?.addEventListener('click', async () => {
            const rms = (state.lastForecast?.mrp_raw_material_requirements || []).filter((r) => Number(r.suggested_order_qty) > 0);
            const direct = (state.lastForecast?.finished_goods_forecast || []).filter((f) => !f.has_bom && Number(f.suggested_order_qty) > 0);
            const lines = [...rms, ...direct].map((x) => ({
                inventory_item_id: x.inventory_item_id,
                sku: x.sku,
                order_qty: x.suggested_order_qty,
                vendor_id: x.preferred_vendor_id,
            }));
            if (!lines.length) return notify('No net MRP purchase requirements > 0 to convert.', true);
            try {
                const res = await apiJson(routes.mrpConvertPo, {
                    method: 'POST',
                    body: JSON.stringify({ lines }),
                });
                notify(res.message || 'Draft POs created.');
            } catch (err) {
                notify(err.message, true);
            }
        });
    });
})();

