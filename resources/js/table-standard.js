/**
 * RMS Table Standard — universal ascending/descending column header sorting + column visibility settings across all app tables.
 * Works from the DOM header so it survives JS re-renders of <tbody>.
 * First and last (Actions) columns are locked visible in column settings.
 */
(function () {
    // Tables that already ship their own column visibility settings (RFQ / PO / UOM / Stock In / Products / Internal Transfer): still receive global column sorting unless data-rms-custom-sort="1".
    const OWN_SETTINGS_IDS = ['rfqDirectoryTable', 'poDirectoryTable', 'uomDirectoryTable', 'queueTable', 'trfQueueTable', 'masterProductTable', 'stocksOverviewTable', 'schedMatrixTable', 'whLocationsTable', 'apBillsRegisterTable', 'apVendorOpenBalancesTable'];
    const TABLE_SELECTOR = 'table.hr-table, table.vendor-table, table.prd-table, table.bom-table, table.rr-table, table.biz-table, table.org-dir-table, table.trf-table, table.out-table, table.wst-table, table.stk-table, table.uom-table, table.inv-master-table, table.rfq-table, table.po-table, .content-area table';
    const EXCLUDE = '.swal2-container, .inv-subtable, .rfq-subtable, .uom-subtable, .stk-subtable, .grn-items-table, #intakeTable, #wbItemsTable, #rfqTableContainer table, #poItemsTable, .sched-matrix-table, .mockup-table, [id*="print"], [data-rms-no-sort="1"]';
    let seq = 0;
    const STORE = 'rms_tbl_hidden_cols_v1:';
    let openDropdown = null;

    const esc = (s) => String(s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));

    function headers(table) {
        return Array.from(table.querySelectorAll('thead tr:first-child > th'));
    }

    function labelOf(th) {
        const c = th.cloneNode(true);
        c.querySelectorAll('[style*="display:none"], [style*="display: none"], .rms-col-gear').forEach((n) => n.remove());
        return (c.textContent || '').replace(/\s+/g, ' ').trim() || 'Column';
    }

    function loadHidden(id) {
        try { return new Set(JSON.parse(localStorage.getItem(STORE + id) || '[]')); } catch (e) { return new Set(); }
    }

    function saveHidden(id, set) {
        localStorage.setItem(STORE + id, JSON.stringify(Array.from(set)));
    }

    function applyHidden(table, hidden) {
        const id = table.id;
        let style = document.getElementById('rms-cols-' + id);
        if (!style) {
            style = document.createElement('style');
            style.id = 'rms-cols-' + id;
            document.head.appendChild(style);
        }
        style.textContent = Array.from(hidden)
            .map((i) => `#${id} thead tr > :nth-child(${i + 1}), #${id} tbody tr:not([colspan]) > :nth-child(${i + 1}) { display: none; }`)
            .join('\n');
    }

    function closeDropdown() {
        if (openDropdown) { openDropdown.remove(); openDropdown = null; }
    }

    function openSettings(table, btn) {
        closeDropdown();
        const ths = headers(table);
        const hidden = loadHidden(table.id);
        const dd = document.createElement('div');
        dd.className = 'rfq-table-settings-dropdown is-active';
        dd.style.display = 'block';
        dd.addEventListener('click', (e) => e.stopPropagation());

        const render = () => {
            const visible = ths.length - hidden.size;
            dd.innerHTML = `
                <div class="rfq-settings-dropdown-header">
                    <div class="rfq-settings-title-row">
                        <div class="rfq-settings-title"><i class="ph ph-gear-six"></i><span>Table Columns</span></div>
                        <span class="rfq-col-badge-default">${visible} of ${ths.length} visible</span>
                    </div>
                    <div class="rfq-settings-links-row">
                        <button type="button" class="rfq-settings-link-btn" data-act="reset">Reset to Default</button>
                        <button type="button" class="rfq-settings-link-btn" data-act="all">Select All</button>
                    </div>
                </div>
                <div class="rfq-settings-col-list">
                    ${ths.map((th, i) => {
                        const locked = i === 0 || i === ths.length - 1;
                        return `<div class="rfq-dropdown-col-item"><label class="rfq-col-item-label">
                            <div style="display:flex;align-items:center;gap:6px;min-width:0;">
                                <input type="checkbox" data-idx="${i}" ${hidden.has(i) ? '' : 'checked'} ${locked ? 'disabled' : ''}>
                                <span class="rfq-col-name">${esc(labelOf(th))}</span>
                            </div>
                            ${locked ? '<span style="font-size:0.65rem;color:#94a3b8;font-weight:600;">(Locked)</span>' : ''}
                        </label></div>`;
                    }).join('')}
                </div>`;
        };
        render();

        dd.addEventListener('change', (e) => {
            const cb = e.target.closest('input[data-idx]');
            if (!cb) return;
            const i = Number(cb.dataset.idx);
            cb.checked ? hidden.delete(i) : hidden.add(i);
            saveHidden(table.id, hidden);
            applyHidden(table, hidden);
            render();
        });
        dd.addEventListener('click', (e) => {
            const act = e.target.closest('[data-act]');
            if (!act) return;
            hidden.clear();
            saveHidden(table.id, hidden);
            applyHidden(table, hidden);
            render();
        });

        document.body.appendChild(dd);
        const r = btn.getBoundingClientRect();
        dd.style.top = Math.min(r.bottom + 6, window.innerHeight - 380) + 'px';
        dd.style.left = Math.max(8, Math.min(r.right - 370, window.innerWidth - 378)) + 'px';
        dd.style.zIndex = 10050;
        openDropdown = dd;
    }

    function isColumnSortable(th) {
        if (!th || th.dataset.noSort === 'true' || th.hasAttribute('onclick')) return false;
        if (th.querySelector('input[type="checkbox"], input[type="radio"], .rfq-th-settings-btn, .uom-th-settings-btn')) {
            // Allow if it has meaningful label text alongside no checkbox; skip checkbox-only or actions settings header
            if (th.querySelector('input[type="checkbox"], input[type="radio"]')) return false;
        }
        const txt = labelOf(th).replace(/[▲▼↕]/g, '').trim();
        if (!txt || txt === '#' || /^no\.?$/i.test(txt)) return false;
        if (/^(action|actions|delete|remove|manage|select)$/i.test(txt)) return false;
        return true;
    }

    function attachSortHeaders(table) {
        if (!table || table.dataset.rmsCustomSort === '1' || table.dataset.rmsNoSort === '1') return;
        const ths = headers(table);
        if (ths.length < 2) return;
        ths.forEach((th) => {
            if (!isColumnSortable(th)) return;
            if (!th.classList.contains('rms-sortable-th')) {
                th.classList.add('rms-sortable-th');
            }
            if (!th.hasAttribute('aria-sort')) {
                th.setAttribute('aria-sort', 'none');
            }
            if (!th.hasAttribute('tabindex')) {
                th.setAttribute('tabindex', '0');
            }
            if (!th.getAttribute('title')) {
                th.setAttribute('title', 'Click to sort ascending / descending');
            }
            if (!th.querySelector('.rms-sort-icon')) {
                const icon = document.createElement('span');
                icon.className = 'rms-sort-icon';
                icon.setAttribute('aria-hidden', 'true');
                th.appendChild(icon);
            }
        });
    }

    function parseSortableCellValue(cell) {
        if (!cell) return { empty: true, kind: 'str', val: '' };
        const explicit = cell.getAttribute('data-sort-value');
        let raw = explicit !== null ? explicit : (cell.textContent || '');
        raw = String(raw).replace(/\s+/g, ' ').trim();
        if (!raw || raw === '—' || raw === '-' || raw === '--' || /^n\/a$/i.test(raw)) {
            return { empty: true, kind: 'str', val: '' };
        }

        // Numeric / Currency / Percentage detection (e.g. ₱12,450.00, +5.20, -10%, 1,234.50)
        const numericCleaned = raw.replace(/[₱$€£,\s%+]/g, '');
        if (/^[+-]?(\d+(\.\d+)?|\.\d+)$/.test(numericCleaned)) {
            return { empty: false, kind: 'num', val: parseFloat(numericCleaned) };
        }

        // Leading number + unit (e.g. "25.00 kg", "12 Orders", "3 Days")
        const unitMatch = raw.match(/^([+-]?\d[\d,]*(?:\.\d+)?)\s*[a-zA-Z%]+$/);
        if (unitMatch) {
            return { empty: false, kind: 'num', val: parseFloat(unitMatch[1].replace(/,/g, '')) };
        }

        // Date / Timestamp detection
        if (/^\d{4}-\d{2}-\d{2}/.test(raw) || /^[A-Za-z]{3,9}\s+\d{1,2},\s+\d{4}/.test(raw) || /^\d{1,2}\/\d{1,2}\/\d{4}/.test(raw)) {
            const ts = Date.parse(raw.replace('•', ''));
            if (!isNaN(ts)) {
                return { empty: false, kind: 'num', val: ts };
            }
        }

        return { empty: false, kind: 'str', val: raw };
    }

    function sortTableByColumn(table, colIdx, forcedDir = null) {
        const tbody = table.tBodies && table.tBodies[0];
        if (!tbody) return;

        const ths = headers(table);
        const targetTh = ths[colIdx];
        if (!targetTh) return;

        const curSort = targetTh.getAttribute('aria-sort') || 'none';
        const dir = forcedDir || (curSort === 'ascending' ? 'descending' : 'ascending');

        ths.forEach((th, idx) => {
            if (th.classList.contains('rms-sortable-th')) {
                th.setAttribute('aria-sort', idx === colIdx ? dir : 'none');
            }
        });

        const rows = Array.from(tbody.rows);
        if (rows.length <= 1) return;

        // Skip empty-state or colspan summary rows cleanly
        const sortableRows = [];
        const pinnedRows = [];
        rows.forEach((row) => {
            if (row.cells.length <= 1 && row.cells[0]?.colSpan > 1) {
                pinnedRows.push(row);
            } else {
                sortableRows.push(row);
            }
        });
        if (sortableRows.length <= 1) return;

        const factor = dir === 'descending' ? -1 : 1;
        sortableRows.sort((rowA, rowB) => {
            const a = parseSortableCellValue(rowA.cells[colIdx]);
            const b = parseSortableCellValue(rowB.cells[colIdx]);
            if (a.empty && !b.empty) return 1;
            if (!a.empty && b.empty) return -1;
            if (a.empty && b.empty) return 0;

            if (a.kind === 'num' && b.kind === 'num') {
                return (a.val - b.val) * factor;
            }
            return String(a.val).localeCompare(String(b.val), undefined, { numeric: true, sensitivity: 'base' }) * factor;
        });

        const frag = document.createDocumentFragment();
        sortableRows.forEach((r) => frag.appendChild(r));
        pinnedRows.forEach((r) => frag.appendChild(r));
        tbody.appendChild(frag);
    }

    function handleSortableHeaderActivation(e) {
        const th = e.target.closest('th.rms-sortable-th');
        if (!th) return;
        if (e.target.closest('button, a, input, select, textarea, label, .rfq-col-resizer, .rfq-th-settings-btn, .uom-th-settings-btn, .rms-col-gear, .grn-th-filter-btn')) {
            return;
        }
        const table = th.closest('table');
        if (!table || table.dataset.rmsCustomSort === '1') return;
        const tr = th.parentElement;
        if (!tr) return;
        const colIdx = Array.from(tr.children).indexOf(th);
        if (colIdx >= 0) {
            sortTableByColumn(table, colIdx);
        }
    }

    function enhance(table) {
        attachSortHeaders(table);
        if (table.closest('[class*="modal"], dialog')) return;
        if (table.dataset.rmsStd) return;
        const ths = headers(table);
        if (!ths.length) return;
        table.dataset.rmsStd = '1';
        table.classList.add('rms-std-table');
        if (!table.id) table.id = 'rms-tbl-' + location.pathname.replace(/\W+/g, '_') + '-' + (++seq);
        const lastTxt = (ths[ths.length - 1].textContent || '').trim();
        if (/action/i.test(lastTxt)) table.classList.add('rms-std-has-actions');
        if (table.parentElement) table.parentElement.classList.add('rms-std-scroll');
        if (OWN_SETTINGS_IDS.includes(table.id) || ths.length < 4 || table.querySelector('.rfq-th-settings-btn, .uom-th-settings-btn, .rms-col-gear')) return;

        const last = ths[ths.length - 1];
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'rfq-th-settings-btn rms-col-gear';
        btn.title = 'Customize visible columns';
        btn.innerHTML = '<i class="ph ph-gear"></i>';
        btn.style.marginLeft = '6px';
        btn.addEventListener('click', (e) => { e.stopPropagation(); openSettings(table, btn); });
        last.appendChild(btn);

        applyHidden(table, loadHidden(table.id));
    }

    function scan() {
        document.querySelectorAll(TABLE_SELECTOR).forEach((t) => { if (!t.closest(EXCLUDE)) enhance(t); });
        OWN_SETTINGS_IDS.forEach((id) => {
            const t = document.getElementById(id);
            if (t) {
                attachSortHeaders(t);
                if (t.parentElement) {
                    t.classList.add('rms-std-table');
                    t.parentElement.classList.add('rms-std-scroll');
                }
            }
        });
    }

    let scanTimer = null;
    function scheduleScan() {
        clearTimeout(scanTimer);
        scanTimer = setTimeout(scan, 120);
    }

    function init() {
        scan();
        setTimeout(scan, 800); // pick up tables rendered after load
        document.addEventListener('click', (e) => {
            handleSortableHeaderActivation(e);
            closeDropdown();
        });
        document.addEventListener('keydown', (e) => {
            if ((e.key === 'Enter' || e.key === ' ') && document.activeElement?.classList?.contains('rms-sortable-th')) {
                e.preventDefault();
                handleSortableHeaderActivation({ target: document.activeElement });
            }
        });
        window.addEventListener('resize', closeDropdown);
        if (typeof MutationObserver !== 'undefined' && document.body) {
            const obs = new MutationObserver((mutations) => {
                for (const m of mutations) {
                    if (m.addedNodes && m.addedNodes.length > 0) {
                        scheduleScan();
                        break;
                    }
                }
            });
            obs.observe(document.body, { childList: true, subtree: true });
        }
    }

    window.RmsTableSort = {
        attach: attachSortHeaders,
        sort: sortTableByColumn,
        refresh: scan,
    };

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();

