/**
 * RMS Table Standard — universal ascending/descending column header sorting + column visibility settings across all app tables.
 * Works from the DOM header so it survives JS re-renders of <tbody>.
 * First and last (Actions) columns are locked visible in column settings.
 */
(function () {
    // Tables that already ship their own column visibility settings (RFQ / PO / UOM / Stock In / Products / Internal Transfer): still receive global column sorting unless data-rms-custom-sort="1".
    const OWN_SETTINGS_IDS = ['rfqDirectoryTable', 'poDirectoryTable', 'uomDirectoryTable', 'queueTable', 'trfQueueTable', 'masterProductTable', 'stocksOverviewTable', 'schedMatrixTable', 'whLocationsTable', 'apBillsRegisterTable', 'apVendorOpenBalancesTable'];
    const TABLE_SELECTOR = 'table.hr-table, table.vendor-table, table.prd-table, table.bom-table, table.rr-table, table.biz-table, table.org-dir-table, table.trf-table, table.out-table, table.wst-table, table.stk-table, table.uom-table, table.inv-master-table, table.rfq-table, table.po-table, table.acct-table, table.adj-table, table.ob-table, table.ess-table, table.datatable, table.table-sortable, table.rms-table, .content-area table';
    const EXCLUDE = '.swal2-container, .inv-subtable, .rfq-subtable, .uom-subtable, .stk-subtable, .grn-items-table, .acct-lines-table, .bom-lines-table, #intakeTable, #wbItemsTable, #rfqTableContainer table, #poItemsTable, #outBuilderTable, #bomIngredientsTable, #bomOutputsTable, #jeLinesTable, #apBillLinesTable, #arInvoiceLinesTable, #apPmtAllocationsTable, #arRcpAllocationsTable, #cbLiqItemsTable, .ap-vendor-pos-subtable, .sched-matrix-table, .mockup-table, .no-sort, [id*="print"], [data-no-sort="true"], [data-rms-no-sort="1"]';
    const CUSTOM_SORT_TABLE_IDS = new Set([
        'employeesDirectoryTable',
        'companiesTable',
        'documentsTable',
        'employeePermissionsTable',
        'empSelectionTable',
    ]);
    let seq = 0;
    const STORE = 'rms_tbl_hidden_cols_v1:';
    let openDropdown = null;

    const esc = (s) => String(s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));

    function isTableSortDisabled(table) {
        if (!table) return true;
        if (table.dataset.rmsCustomSort === '1' || table.dataset.rmsNoSort === '1') return true;
        if (table.getAttribute('data-custom-sort') === 'true' || table.getAttribute('data-no-sort') === 'true') return true;
        if (table.classList.contains('no-sort') || table.classList.contains('sched-matrix-table')) return true;
        if (table.closest('.sched-matrix-wrapper, .sched-matrix-container')) return true;
        if (CUSTOM_SORT_TABLE_IDS.has(table.id)) return true;
        return false;
    }

    function headers(table) {
        const trs = table.querySelectorAll('thead tr');
        if (!trs.length) return [];
        return Array.from(trs[trs.length - 1].children).filter((el) => el.tagName === 'TH');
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
        if (!th || th.colSpan > 1 || th.dataset.noSort === 'true' || th.getAttribute('data-sortable') === 'false' || th.hasAttribute('onclick')) {
            return false;
        }
        if (
            th.classList.contains('no-sort') ||
            th.classList.contains('non-sortable') ||
            th.classList.contains('modal-sort-th') ||
            th.classList.contains('th-actions-sticky') ||
            th.classList.contains('th-action') ||
            th.classList.contains('wh-th-actions')
        ) {
            return false;
        }
        const colId = (th.dataset.colId || '').toLowerCase();
        if (colId === 'actions' || colId === 'action' || colId === 'select' || colId === 'checkbox') {
            return false;
        }
        if (th.querySelector('input[type="checkbox"], input[type="radio"], .rfq-th-settings-btn, .uom-th-settings-btn, .rms-col-gear')) {
            return false;
        }
        const titleEl = th.querySelector('.rfq-th-title, .uom-th-title, .wh-th-title-txt, .th-content-label');
        const txt = (titleEl ? titleEl.textContent : labelOf(th)).replace(/[▲▼↕]/g, '').replace(/\s+/g, ' ').trim();
        if (!txt || txt === '#' || /^no\.?$/i.test(txt)) return false;
        if (/^(action|actions|workflow actions|manual punch|manual|adjust|delete|remove|manage|select|all|operations|preview)$/i.test(txt)) {
            return false;
        }
        return true;
    }

    function attachSortHeaders(table) {
        if (isTableSortDisabled(table)) return;
        const ths = headers(table);
        if (ths.length < 2) return;
        ths.forEach((th) => {
            th.querySelectorAll('.rms-sort-icon').forEach((n) => n.remove());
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
        });
    }

    function tryParseScalar(rawStr) {
        const str = String(rawStr || '').replace(/\s+/g, ' ').trim();
        if (!str || str === '—' || str === '-' || str === '--' || /^(?:n\/a|none)$/i.test(str)) {
            return null;
        }

        // Accounting negatives: "(₱ 500.00)" or "(120.50)"
        let negativeParen = false;
        let work = str;
        if (/^\(.*\)$/.test(work)) {
            negativeParen = true;
            work = work.slice(1, -1).trim();
        }

        // Currency / numeric / percentage: e.g. "₱12,450.00", "PHP 1,200", "$50.5", "+5.20", "-10%"
        const numericCleaned = work.replace(/php/gi, '').replace(/[₱$€£,\s%+]/g, '');
        if (/^[+-]?(?:\d+(?:\.\d+)?|\.\d+)$/.test(numericCleaned)) {
            let num = parseFloat(numericCleaned);
            if (negativeParen) num = -Math.abs(num);
            return { empty: false, kind: 'num', val: num };
        }

        // Leading number + unit: e.g. "25.00 kg", "12 Orders", "3 Days"
        const unitMatch = work.match(/^([+-]?\d[\d,]*(?:\.\d+)?)\s*(?:hrs?|hours?|days?|day\(s\)|mins?|minutes?|secs?|kg|g|mg|l|ml|pcs?|packs?|boxes?|units?|items?|orders?|staff|employees|lines?|%|[a-zA-Z]{1,6})$/i);
        if (unitMatch) {
            let num = parseFloat(unitMatch[1].replace(/,/g, ''));
            if (negativeParen) num = -Math.abs(num);
            return { empty: false, kind: 'num', val: num };
        }

        // Date / Timestamp detection
        if (/^\d{4}-\d{2}-\d{2}/.test(work) || /^[A-Za-z]{3,9}\s+\d{1,2}(?:,\s*\d{4})?/.test(work) || /^\d{1,2}\/\d{1,2}\/\d{4}/.test(work)) {
            const ts = Date.parse(work.replace(/[•|]/g, ' '));
            if (!isNaN(ts)) {
                return { empty: false, kind: 'num', val: ts };
            }
        }

        // Time detection: e.g. "08:30 AM", "14:15:00"
        const timeMatch = work.match(/^(\d{1,2}):(\d{2})(?::(\d{2}))?(?:\s*(AM|PM))?$/i);
        if (timeMatch && !work.includes('/')) {
            let hrs = parseInt(timeMatch[1], 10);
            const mins = parseInt(timeMatch[2], 10);
            const secs = timeMatch[3] ? parseInt(timeMatch[3], 10) : 0;
            const meridiem = timeMatch[4] ? timeMatch[4].toUpperCase() : null;
            if (meridiem === 'PM' && hrs < 12) hrs += 12;
            if (meridiem === 'AM' && hrs === 12) hrs = 0;
            return { empty: false, kind: 'num', val: hrs * 3600 + mins * 60 + secs };
        }

        return null;
    }

    function parseSortableCellValue(cell) {
        if (!cell) return { empty: true, kind: 'str', val: '' };

        const explicit =
            cell.getAttribute('data-sort-value') ??
            cell.getAttribute('data-sort') ??
            cell.getAttribute('data-value') ??
            cell.getAttribute('data-date') ??
            cell.getAttribute('data-timestamp');

        if (explicit !== null && explicit !== '') {
            const cleanedExplicit = String(explicit).replace(/\s+/g, ' ').trim();
            if (!cleanedExplicit || cleanedExplicit === '—' || cleanedExplicit === '-' || cleanedExplicit === '--' || /^(?:n\/a|none)$/i.test(cleanedExplicit)) {
                return { empty: true, kind: 'str', val: '' };
            }
            const parsedExplicit = tryParseScalar(cleanedExplicit);
            if (parsedExplicit) return parsedExplicit;
            return { empty: false, kind: 'str', val: cleanedExplicit };
        }

        const input = cell.querySelector('input, select');
        const visibleText = typeof cell.innerText === 'string' ? cell.innerText : (cell.textContent || '');
        if (input && !visibleText.replace(/\s+/g, '').length) {
            const v = String(input.value || '').trim();
            if (!v) return { empty: true, kind: 'str', val: '' };
            const parsedInput = tryParseScalar(v);
            return parsedInput || { empty: false, kind: 'str', val: v };
        }

        const rawLines = String(visibleText)
            .split(/\r?\n/)
            .map((l) => l.replace(/\s+/g, ' ').trim())
            .filter(Boolean);

        if (!rawLines.length) {
            return { empty: true, kind: 'str', val: '' };
        }

        const firstLine = rawLines[0];
        if (rawLines.length === 1 && (firstLine === '—' || firstLine === '-' || firstLine === '--' || /^(?:n\/a|none)$/i.test(firstLine))) {
            return { empty: true, kind: 'str', val: '' };
        }

        // Test first line first so multi-line cells (e.g. "₱ 12,450.00\n3 items") sort by primary value
        const parsedFirst = tryParseScalar(firstLine);
        if (parsedFirst) return parsedFirst;

        const joined = rawLines.join(' ');
        const parsedJoined = tryParseScalar(joined);
        if (parsedJoined) return parsedJoined;

        return { empty: false, kind: 'str', val: joined };
    }

    function isPinnedRow(row) {
        if (!row) return false;
        if (
            row.classList.contains('no-results-row') ||
            row.classList.contains('empty-row') ||
            row.classList.contains('total-row') ||
            row.classList.contains('summary-row') ||
            row.id === 'noEmpResultsRow'
        ) {
            return true;
        }
        return false;
    }

    function isChildDetailRow(row) {
        if (!row) return false;
        if (row.hasAttribute('data-parent') || row.hasAttribute('data-parent-id')) return true;
        const cls = row.className || '';
        if (/(?:expand|detail|sub-row|child-row)/i.test(cls)) return true;
        if (row.cells && row.cells.length <= 1 && row.cells[0] && row.cells[0].colSpan > 1 && !isPinnedRow(row)) {
            return true;
        }
        return false;
    }

    function sortTableByColumn(table, colIdx, forcedDir = null) {
        if (isTableSortDisabled(table)) return;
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

        const groups = [];
        const pinnedRows = [];
        let lastGroup = null;

        rows.forEach((row, idx) => {
            if (typeof row._rmsOrigIdx === 'undefined') {
                row._rmsOrigIdx = idx;
            }
            if (isPinnedRow(row)) {
                pinnedRows.push(row);
                lastGroup = null;
                return;
            }
            if (isChildDetailRow(row)) {
                if (lastGroup) {
                    lastGroup.extras.push(row);
                } else {
                    pinnedRows.push(row);
                }
                return;
            }
            const group = { main: row, extras: [], origIdx: row._rmsOrigIdx };
            groups.push(group);
            lastGroup = group;
        });

        if (groups.length <= 1) return;

        const factor = dir === 'descending' ? -1 : 1;
        groups.sort((grpA, grpB) => {
            const a = parseSortableCellValue(grpA.main.cells[colIdx]);
            const b = parseSortableCellValue(grpB.main.cells[colIdx]);
            if (a.empty && !b.empty) return 1;
            if (!a.empty && b.empty) return -1;
            if (!a.empty && !b.empty) {
                let cmp = 0;
                if (a.kind === 'num' && b.kind === 'num') {
                    cmp = a.val - b.val;
                } else {
                    cmp = String(a.val).localeCompare(String(b.val), undefined, { numeric: true, sensitivity: 'base' });
                }
                if (cmp !== 0) return cmp * factor;
            }
            return grpA.origIdx - grpB.origIdx;
        });

        const frag = document.createDocumentFragment();
        groups.forEach((g) => {
            frag.appendChild(g.main);
            g.extras.forEach((ex) => frag.appendChild(ex));
        });
        pinnedRows.forEach((r) => frag.appendChild(r));
        tbody.appendChild(frag);

        table.dispatchEvent(new CustomEvent('rmsTableSorted', {
            bubbles: true,
            detail: { table, tbody, colIndex: colIdx, direction: dir === 'ascending' ? 'asc' : 'desc' },
        }));

        if (typeof window.filterTimekeepingRows === 'function' && table.querySelector('.timekeeping-row')) {
            window.filterTimekeepingRows();
        }
        if (typeof window.filterDeptsTable === 'function' && table.querySelector('.dept-row')) {
            window.filterDeptsTable();
        }
        if (typeof window.refreshBranchPage === 'function' && table.querySelector('.branch-row')) {
            window.refreshBranchPage();
        }
        if (typeof window.refreshPosPage === 'function' && table.querySelector('.pos-row')) {
            window.refreshPosPage();
        }
        if (typeof window.refreshUsersPage === 'function' && table.querySelector('.user-row')) {
            window.refreshUsersPage();
        }
        if (typeof window.refreshLogsPage === 'function' && table.querySelector('.log-row')) {
            window.refreshLogsPage();
        }
    }

    function handleSortableHeaderActivation(e) {
        const th = e.target.closest('th.rms-sortable-th');
        if (!th) return;
        if (e.target.closest('button, a, input, select, textarea, label, [class*="col-resizer"], .rfq-th-settings-btn, .uom-th-settings-btn, .rms-col-gear, .grn-th-filter-btn, .po-th-funnel-btn, .rfq-th-funnel-btn, .wh-th-info-btn')) {
            return;
        }
        const table = th.closest('table');
        if (isTableSortDisabled(table)) return;
        const colIdx = headers(table).indexOf(th);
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

