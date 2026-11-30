(() => {
    const cfg = window.InventoryDashboardConfig || {};
    const routes = cfg.routes || {};
    const initial = cfg.data?.initialDashboard || {};
    const $ = (id) => document.getElementById(id);

    function esc(v) {
        return String(v ?? '')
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

    async function getJson(url) {
        const res = await fetch(url, { headers: { Accept: 'application/json' } });
        const json = await res.json().catch(() => ({}));
        if (!res.ok || json.success === false) {
            throw new Error(json.message || `Request failed (${res.status})`);
        }
        return json;
    }

    window.switchDashTab = function (tabId) {
        const tabs = [
            ['btnTabExecOverview', 'tab-exec-overview'],
            ['btnTabStockCard', 'tab-stock-card'],
            ['btnTabPointInTime', 'tab-point-in-time'],
            ['btnTabAgingStock', 'tab-aging-dead-stock'],
        ];
        tabs.forEach(([b, p]) => {
            const active = p === tabId;
            $(b)?.classList.toggle('active', active);
            $(p)?.classList.toggle('active', active);
            $(p)?.classList.toggle('is-hidden', !active);
        });
    };

    function renderExecutive(dash) {
        const k = dash.kpis || {};
        const board = dash.action_board || {};
        const alerts = dash.low_stock_alerts || [];

        if ($('kpiTotalValuation')) $('kpiTotalValuation').textContent = money(k.total_valuation);
        if ($('kpiValuationSub')) $('kpiValuationSub').textContent = `${num(k.total_on_hand_units)} units across ${k.active_skus_count || 0} SKUs`;
        if ($('kpiTurnoverRatio')) $('kpiTurnoverRatio').textContent = `${num(k.turnover_ratio)}x`;
        if ($('kpiTurnoverSub')) $('kpiTurnoverSub').textContent = `Annualized ${num(k.annualized_turnover)}x${k.days_inventory_outstanding !== null && k.days_inventory_outstanding !== undefined ? ` | DIO ${num(k.days_inventory_outstanding, 1)}d` : ''}`;
        if ($('kpiLowStockCount')) $('kpiLowStockCount').textContent = String(k.low_stock_count || 0);
        if ($('kpiOutStockSub')) $('kpiOutStockSub').textContent = `${k.out_of_stock_count || 0} out-of-stock | Reserved ${num(k.reserved_units)}`;
        if ($('kpiExpiringCount')) $('kpiExpiringCount').textContent = String((board.expiring_lots || []).length);
        if ($('kpiQuarantineSub')) $('kpiQuarantineSub').textContent = `Quarantine ${num(k.quarantined_units)} | In-Transit ${num(k.in_transit_units)}`;

        const lowBody = $('dashLowStockBody');
        if (lowBody) {
            lowBody.innerHTML = alerts.length
                ? alerts.map((a) => `
                    <tr>
                        <td><strong>${esc(a.sku)}</strong><div>${esc(a.item_name)}</div></td>
                        <td class="inv-num">${num(a.available_qty)} ${esc(a.uom)}</td>
                        <td class="inv-num">${num(a.min_stock)}</td>
                        <td><span class="hr-badge ${a.severity === 'OUT_OF_STOCK' ? 'hr-badge-red' : 'hr-badge-amber'}">${esc(a.severity)}</span></td>
                    </tr>
                `).join('')
                : '<tr><td colspan="4" style="text-align:center;padding:18px;color:var(--text-secondary);">All stocked SKUs are above reorder thresholds.</td></tr>';
        }

        const expBody = $('dashExpiringLotsBody');
        const lots = board.expiring_lots || [];
        if (expBody) {
            expBody.innerHTML = lots.length
                ? lots.map((l) => `
                    <tr>
                        <td><strong>${esc(l.sku)}</strong><div>${esc(l.item_name)}</div></td>
                        <td>${esc(l.batch_lot_no)}</td>
                        <td>${esc(l.expiry_date)}</td>
                        <td><span class="hr-badge ${l.risk_tier === 'EXPIRED' ? 'hr-badge-red' : 'hr-badge-amber'}">${l.days_remaining}d (${esc(l.risk_tier)})</span></td>
                    </tr>
                `).join('')
                : '<tr><td colspan="4" style="text-align:center;padding:18px;color:var(--text-secondary);">No expiring lots within 30 days.</td></tr>';
        }

        const recBody = $('dashPendingReceiptsBody');
        const recs = board.pending_receipts || [];
        if (recBody) {
            recBody.innerHTML = recs.length
                ? recs.map((r) => `
                    <tr>
                        <td><strong>${esc(r.po_number)}</strong></td>
                        <td>${esc(r.vendor_name)}</td>
                        <td>${esc(r.expected_delivery || 'TBD')}</td>
                        <td><span class="hr-badge ${r.is_overdue ? 'hr-badge-red' : 'hr-badge-purple'}">${r.is_overdue ? 'OVERDUE' : esc(r.status)}</span></td>
                    </tr>
                `).join('')
                : '<tr><td colspan="4" style="text-align:center;padding:18px;color:var(--text-secondary);">No open supplier Purchase Orders.</td></tr>';
        }

        const outBody = $('dashPendingMovementsBody');
        const ships = (board.pending_shipments || []).map((s) => ({
            doc: s.order_number,
            kind: 'Outbound',
            party: s.destination || 'Customer',
            status: s.is_overdue ? 'OVERDUE' : s.status,
            overdue: s.is_overdue,
        }));
        const trfs = (board.pending_transfers || []).map((t) => ({
            doc: t.transfer_number,
            kind: 'Branch STR',
            party: `${t.source_location || ''} → ${t.destination_location || ''}`,
            status: t.is_overdue ? 'OVERDUE' : t.status,
            overdue: t.is_overdue,
        }));
        const combined = [...ships, ...trfs];
        if (outBody) {
            outBody.innerHTML = combined.length
                ? combined.map((m) => `
                    <tr>
                        <td><strong>${esc(m.doc)}</strong><div>${esc(m.kind)}</div></td>
                        <td>${esc(m.party)}</td>
                        <td><span class="hr-badge ${m.overdue ? 'hr-badge-red' : 'hr-badge-amber'}">${esc(m.status)}</span></td>
                    </tr>
                `).join('')
                : '<tr><td colspan="3" style="text-align:center;padding:18px;color:var(--text-secondary);">No pending shipments or branch transfers.</td></tr>';
        }
    }

    async function runStockCard(exportCsv = false) {
        const itemId = $('scItemId')?.value;
        if (!itemId) return;
        const params = new URLSearchParams({ item_id: itemId });
        if ($('scFromDate')?.value) params.set('from_date', $('scFromDate').value);
        if ($('scToDate')?.value) params.set('to_date', $('scToDate').value);

        if (exportCsv) {
            params.set('format', 'csv');
            window.location.href = `${routes.stockCard}?${params.toString()}`;
            return;
        }

        const res = await getJson(`${routes.stockCard}?${params.toString()}`);
        const rep = res.report || {};
        if ($('scSummaryBar')) {
            $('scSummaryBar').textContent = `Opening: ${num(rep.opening_qty)} (${money(rep.opening_value)}) | In: +${num(rep.total_in_qty)} | Out: -${num(rep.total_out_qty)} | Closing: ${num(rep.closing_qty)} (${money(rep.closing_value)})`;
        }
        const tbody = $('scEntriesBody');
        if (tbody) {
            const rows = rep.entries || [];
            tbody.innerHTML = rows.length
                ? rows.map((e) => `
                    <tr>
                        <td>${esc(e.created_at)}</td>
                        <td><strong>${esc(e.reference_no)}</strong><div>${esc(e.transaction_type)}</div></td>
                        <td>${esc(e.storage_location || '—')}</td>
                        <td>${esc(e.performed_by || 'System')}</td>
                        <td class="inv-num">${e.qty_in > 0 ? `+${num(e.qty_in)}` : '—'}</td>
                        <td class="inv-num">${e.qty_out > 0 ? `-${num(e.qty_out)}` : '—'}</td>
                        <td class="inv-num">${money(e.unit_cost)}</td>
                        <td class="inv-num"><strong>${num(e.running_qty)}</strong></td>
                        <td class="inv-num"><strong>${money(e.running_value)}</strong></td>
                    </tr>
                `).join('')
                : '<tr><td colspan="9" style="text-align:center;padding:18px;color:var(--text-secondary);">No stock card ledger movements found for selected filters.</td></tr>';
        }
    }

    async function runPointInTime(exportCsv = false) {
        const params = new URLSearchParams();
        if ($('pitAsOfInput')?.value) params.set('as_of', $('pitAsOfInput').value);
        if ($('pitCategorySelect')?.value) params.set('category', $('pitCategorySelect').value);

        if (exportCsv) {
            params.set('format', 'csv');
            window.location.href = `${routes.pointInTime}?${params.toString()}`;
            return;
        }

        const res = await getJson(`${routes.pointInTime}?${params.toString()}`);
        const rep = res.report || {};
        const sum = rep.summary || {};
        const banner = $('pitReconBanner');
        if (banner) {
            const glText = sum.gl_inventory_balance !== null && sum.gl_inventory_balance !== undefined
                ? `GL Inventory Asset: ${money(sum.gl_inventory_balance)} | Variance: ${money(sum.gl_variance)} (${sum.is_reconciled ? 'MATCHED TO PENNY' : 'VARIANCE DETECTED'})`
                : 'GL Inventory Asset COA not configured for company.';
            banner.innerHTML = `<strong>As Of: ${esc(rep.as_of_datetime)} — Subledger Valuation: ${money(sum.total_valuation)} (${num(sum.total_qty)} units / ${sum.total_skus || 0} SKUs)</strong><span>${esc(glText)}</span>`;
        }

        const tbody = $('pitRowsBody');
        if (tbody) {
            const rows = rep.rows || [];
            tbody.innerHTML = rows.length
                ? rows.map((r) => `
                    <tr>
                        <td><strong>${esc(r.sku)}</strong><div>${esc(r.item_name)}</div></td>
                        <td>${esc(r.category)}</td>
                        <td class="inv-num">${num(r.qty_on_hand)} ${esc(r.uom)}</td>
                        <td class="inv-num">${money(r.effective_unit_cost)}</td>
                        <td class="inv-num"><strong>${money(r.valuation)}</strong></td>
                    </tr>
                `).join('')
                : '<tr><td colspan="5" style="text-align:center;padding:18px;color:var(--text-secondary);">No historical ledger balances existed on that cutoff date.</td></tr>';
        }
    }

    async function runAging(exportCsv = false) {
        const params = new URLSearchParams();
        if ($('agingAsOfInput')?.value) params.set('as_of_date', $('agingAsOfInput').value);
        if ($('agingCategorySelect')?.value) params.set('category', $('agingCategorySelect').value);

        if (exportCsv) {
            params.set('format', 'csv');
            window.location.href = `${routes.agingDeadStock}?${params.toString()}`;
            return;
        }

        const res = await getJson(`${routes.agingDeadStock}?${params.toString()}`);
        const rep = res.report || {};
        const buckets = rep.buckets || {};
        const grid = $('agingBucketsGrid');
        if (grid) {
            grid.innerHTML = Object.values(buckets).map((b) => `
                <div class="inv-dash-bucket-chip">
                    <span class="inv-dash-kpi-label">${esc(b.label)}</span>
                    <strong style="font-variant-numeric:tabular-nums;">${money(b.value)}</strong>
                    <span class="inv-dash-kpi-sub">${b.count} SKUs (${num(b.qty)} units)</span>
                </div>
            `).join('');
        }

        const tbody = $('agingRowsBody');
        if (tbody) {
            const rows = rep.rows || [];
            tbody.innerHTML = rows.length
                ? rows.map((r) => `
                    <tr>
                        <td><strong>${esc(r.sku)}</strong><div>${esc(r.item_name)}</div></td>
                        <td>${esc(r.category)}</td>
                        <td class="inv-num">${num(r.on_hand_qty)} ${esc(r.uom)}</td>
                        <td class="inv-num">${money(r.valuation)}</td>
                        <td class="inv-num">${r.days_idle}d</td>
                        <td><span class="hr-badge ${r.is_dead_stock ? 'hr-badge-red' : 'hr-badge-green'}">${esc(r.aging_bucket)}</span></td>
                    </tr>
                `).join('')
                : '<tr><td colspan="6" style="text-align:center;padding:18px;color:var(--text-secondary);">No stocked items found for aging calculation.</td></tr>';
        }
    }

    document.addEventListener('DOMContentLoaded', () => {
        renderExecutive(initial);

        $('dashPeriodSelect')?.addEventListener('change', async (e) => {
            const res = await getJson(`${routes.executiveDashboard}?period_days=${encodeURIComponent(e.target.value)}`);
            renderExecutive(res.dashboard || {});
        });
        $('btnSyncDashboard')?.addEventListener('click', async () => {
            const days = $('dashPeriodSelect')?.value || 30;
            const res = await getJson(`${routes.executiveDashboard}?period_days=${encodeURIComponent(days)}`);
            renderExecutive(res.dashboard || {});
        });

        $('btnRunStockCard')?.addEventListener('click', () => runStockCard(false));
        $('btnExportStockCardCsv')?.addEventListener('click', () => runStockCard(true));
        $('btnRunPitValuation')?.addEventListener('click', () => runPointInTime(false));
        $('btnExportPitCsv')?.addEventListener('click', () => runPointInTime(true));
        $('btnRunAgingReport')?.addEventListener('click', () => runAging(false));
        $('btnExportAgingCsv')?.addEventListener('click', () => runAging(true));
    });
})();

