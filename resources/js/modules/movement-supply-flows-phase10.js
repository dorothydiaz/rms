(() => {
    const cfg = window.MovementFlowsConfig || {};
    const routes = cfg.routes || {};
    const csrf = cfg.csrfToken || '';

    const state = {
        scopes: Array.isArray(cfg.initialAclScopes) ? [...cfg.initialAclScopes] : [],
        users: Array.isArray(cfg.initialUsers) ? cfg.initialUsers : [],
        branches: Array.isArray(cfg.branches) ? cfg.branches : [],
        warehouses: Array.isArray(cfg.initialWarehouses) ? cfg.initialWarehouses : [],
        templates: Array.isArray(cfg.initialLabelTemplates) ? [...cfg.initialLabelTemplates] : [],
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
        if (typeof window.showMsfToast === 'function') {
            window.showMsfToast(msg, isError ? 'danger' : 'success');
            return;
        }
        alert(msg);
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

    const origSwitch = window.switchMsfTopTab;
    window.switchMsfTopTab = function (tab) {
        const isGov = tab === 'governance';
        const govPane = $('msfTopPaneGovernance');
        const govBtn = $('btnMsfTopTabGovernance');

        if (isGov) {
            ['msfTopPaneRoutes', 'msfTopPanePolicies'].forEach((id) => {
                const el = $(id);
                if (el) el.style.display = 'none';
            });
            ['btnMsfTopTabRoutes', 'btnMsfTopTabPolicies'].forEach((id) => $(id)?.classList.remove('active'));
            if (govPane) {
                govPane.classList.remove('is-hidden');
                govPane.style.display = '';
            }
            govBtn?.classList.add('active');
            renderAclScopes();
            renderZplTemplates();
            return;
        }

        if (govPane) {
            govPane.classList.add('is-hidden');
            govPane.style.display = 'none';
        }
        govBtn?.classList.remove('active');
        if (typeof origSwitch === 'function') {
            origSwitch(tab);
        }
    };

    function renderAclScopes() {
        const tbody = $('aclScopesBody');
        if (!tbody) return;
        if (!state.scopes.length) {
            tbody.innerHTML = '<tr><td colspan="6" style="text-align:center;padding:18px;color:#64748b;">No explicit Branch / Warehouse ACL rules defined yet.</td></tr>';
            return;
        }
        tbody.innerHTML = state.scopes.map((s) => {
            const uName = s.user?.full_name || s.user?.username || `User #${s.user_id}`;
            const bName = s.branch?.branch_name || (s.branch_id ? `Branch #${s.branch_id}` : 'All Branches');
            return `
                <tr>
                    <td><strong>${esc(uName)}</strong><div><small>${esc(s.user?.role || '')}</small></div></td>
                    <td>${esc(bName)}</td>
                    <td>${s.can_view ? 'Yes' : 'No'} / ${s.can_transact ? 'Yes' : 'No'}</td>
                    <td>${s.can_approve ? 'Yes' : 'No'}</td>
                    <td>${s.can_post_adjustment ? 'Yes' : 'No'}</td>
                    <td style="text-align:right;">
                        <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" data-acl-del="${s.id}">Revoke</button>
                    </td>
                </tr>
            `;
        }).join('');
    }

    function renderZplTemplates() {
        const tbody = $('zplTemplatesBody');
        if (!tbody) return;
        if (!state.templates.length) {
            tbody.innerHTML = '<tr><td colspan="5" style="text-align:center;padding:18px;color:#64748b;">No ZPL label templates loaded.</td></tr>';
            return;
        }
        tbody.innerHTML = state.templates.map((t) => `
            <tr>
                <td><strong>${esc(t.template_code)}</strong></td>
                <td>${esc(t.template_name)}</td>
                <td><span class="hr-badge hr-badge-purple">${esc(t.label_type)}</span></td>
                <td>${Number(t.width_mm)}mm × ${Number(t.height_mm)}mm (${Number(t.printer_dpi)} DPI)</td>
                <td style="text-align:right;">
                    <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" data-zpl-test="${esc(t.label_type)}" data-zpl-id="${t.id}">Preview ZPL</button>
                </td>
            </tr>
        `).join('');
    }

    document.addEventListener('DOMContentLoaded', () => {
        const uSel = $('aclUserId');
        if (uSel) {
            uSel.innerHTML = '<option value="">Select user...</option>' +
                state.users.map((u) => `<option value="${u.id}">${esc(u.full_name || u.username)} (${esc(u.role)})</option>`).join('');
        }
        const bSel = $('aclBranchId');
        if (bSel) {
            bSel.innerHTML = '<option value="">All Branches</option>' +
                state.branches.map((b) => `<option value="${b.branch_id}">${esc(b.branch_name)}</option>`).join('');
        }

        const eff = cfg.initialEffectivePolicy || {};
        if ($('govToggleSod')) $('govToggleSod').checked = Boolean(eff.enforce_segregation_of_duties);
        if ($('govToggleAcl')) $('govToggleAcl').checked = Boolean(eff.enforce_branch_warehouse_acl);

        $('btnSaveGovToggles')?.addEventListener('click', async () => {
            try {
                const res = await apiJson(routes.policiesSave, {
                    method: 'POST',
                    body: JSON.stringify({
                        scope_type: 'GLOBAL',
                        scope_label: 'Global Company Default',
                        allow_negative_stock: Boolean(eff.allow_negative_stock ?? false),
                        block_lot_serial_negative: Boolean(eff.block_lot_serial_negative ?? true),
                        negative_fallback_cost_mode: eff.negative_fallback_cost_mode || 'WEIGHTED_AVG',
                        default_valuation_method: eff.default_valuation_method || 'WEIGHTED_AVERAGE',
                        gl_posting_mode: eff.gl_posting_mode || 'AUTO_POST',
                        enforce_period_lock: Boolean(eff.enforce_period_lock ?? true),
                        enforce_segregation_of_duties: Boolean($('govToggleSod')?.checked),
                        enforce_branch_warehouse_acl: Boolean($('govToggleAcl')?.checked),
                        adjustment_approval_threshold: Number(eff.adjustment_approval_threshold ?? 5000),
                    }),
                });
                notify(res.message || 'Governance policy toggles saved.');
            } catch (err) {
                notify(err.message, true);
            }
        });

        $('btnSaveAclScope')?.addEventListener('click', async () => {
            try {
                const res = await apiJson(routes.aclScopesSave, {
                    method: 'POST',
                    body: JSON.stringify({
                        user_id: Number($('aclUserId')?.value || 0),
                        branch_id: $('aclBranchId')?.value ? Number($('aclBranchId').value) : null,
                        can_view: true,
                        can_transact: Boolean($('aclCanTransact')?.checked),
                        can_approve: Boolean($('aclCanApprove')?.checked),
                        can_post_adjustment: Boolean($('aclCanAdjust')?.checked),
                    }),
                });
                notify(res.message || 'Access scope saved.');
                const listRes = await apiJson(routes.aclScopesIndex);
                state.scopes = listRes.scopes || [];
                renderAclScopes();
            } catch (err) {
                notify(err.message, true);
            }
        });

        $('aclScopesBody')?.addEventListener('click', async (e) => {
            const btn = e.target.closest('[data-acl-del]');
            if (!btn) return;
            try {
                await apiJson(routes.aclScopesDelete.replace('__ID__', btn.dataset.aclDel), { method: 'DELETE' });
                notify('Access scope removed.');
                const listRes = await apiJson(routes.aclScopesIndex);
                state.scopes = listRes.scopes || [];
                renderAclScopes();
            } catch (err) {
                notify(err.message, true);
            }
        });

        $('zplTemplatesBody')?.addEventListener('click', async (e) => {
            const btn = e.target.closest('[data-zpl-test]');
            if (!btn) return;
            try {
                const res = await apiJson(routes.zplRender, {
                    method: 'POST',
                    body: JSON.stringify({
                        label_type: btn.dataset.zplTest,
                        template_id: Number(btn.dataset.zplId),
                        sku: 'SKU-SAMPLE-01',
                        item_name: 'Wagyu Ribeye Slab',
                        barcode: '4800011223344',
                        lot_number: 'LOT-2026-01',
                        expiry_date: '2026-12-31',
                        bin_code: 'CHILL-A1-R2',
                        qty: 10,
                        uom: 'Kg',
                        copies: 1,
                    }),
                });
                if ($('govZplPreviewBox')) {
                    $('govZplPreviewBox').textContent = res.label?.zpl || '';
                    $('govZplPreviewBox').classList.remove('is-hidden');
                }
                notify('Rendered ZPL II label test stream.');
            } catch (err) {
                notify(err.message, true);
            }
        });
    });
})();

