(() => {
    const cfg = window.MobileWmsConfig || {};
    const routes = cfg.routes || {};
    const csrf = cfg.csrfToken || '';
    const $ = (id) => document.getElementById(id);

    const state = {
        action: 'QUICK_RECEIVE',
        scannedItem: null,
        scanTimer: null,
        lastZpl: '',
    };

    function notify(msg, isError = false) {
        const box = $('wmsStatusBanner');
        if (!box) return;
        box.textContent = msg;
        box.style.borderColor = isError ? '#dc2626' : '#16a34a';
        box.style.background = isError ? '#fef2f2' : '#f0fdf4';
        box.style.color = isError ? '#991b1b' : '#166534';
        box.classList.remove('is-hidden');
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

    function setMode(mode) {
        state.action = mode;
        document.querySelectorAll('.wms-mode-btn').forEach((b) => {
            b.classList.toggle('active', b.dataset.wmsMode === mode);
        });
        $('wmsCycleSessionWrap')?.classList.toggle('is-hidden', mode !== 'CYCLE_COUNT_SCAN');
    }

    async function handleScan(code) {
        const clean = String(code || '').trim();
        if (!clean) return;
        try {
            const res = await apiJson(`${routes.scan}?code=${encodeURIComponent(clean)}`);
            const s = res.scan || {};
            if (s.match_type === 'BIN' && s.location) {
                if ($('wmsBinCode')) $('wmsBinCode').value = s.location.location_code;
                notify(`Scanned Bin: ${s.location.location_code} (${s.location.location_name})`);
            } else if (s.item) {
                state.scannedItem = s.item;
                if ($('wmsSkuInput')) $('wmsSkuInput').value = s.item.sku;
                if ($('wmsBinCode') && !$('wmsBinCode').value && s.item.storage_location) {
                    $('wmsBinCode').value = s.item.storage_location;
                }
                if ($('wmsScannedItemInfo')) {
                    $('wmsScannedItemInfo').textContent = `[${s.item.sku}] ${s.item.name} — On Hand: ${s.item.on_hand_qty} ${s.item.uom} (Avail: ${s.item.available_qty}) @ ${s.item.storage_location}`;
                }
                notify(`Matched [${s.item.sku}] ${s.item.name}`);
            }
            if ($('wmsBarcodeInput')) $('wmsBarcodeInput').value = '';
        } catch (err) {
            notify(err.message, true);
        }
    }

    document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll('.wms-mode-btn').forEach((btn) => {
            btn.addEventListener('click', () => setMode(btn.dataset.wmsMode));
        });

        const scanInp = $('wmsBarcodeInput');
        if (scanInp) {
            scanInp.focus();
            scanInp.addEventListener('keydown', (e) => {
                if (e.key === 'Enter' || e.keyCode === 13) {
                    e.preventDefault();
                    clearTimeout(state.scanTimer);
                    state.scanTimer = setTimeout(() => handleScan(scanInp.value), 100);
                }
            });
        }

        $('btnWmsLookup')?.addEventListener('click', () => handleScan($('wmsBarcodeInput')?.value));

        $('btnWmsExecute')?.addEventListener('click', async () => {
            const btn = $('btnWmsExecute');
            if (btn) btn.disabled = true;
            try {
                const res = await apiJson(routes.execute, {
                    method: 'POST',
                    body: JSON.stringify({
                        action: state.action,
                        inventory_item_id: state.scannedItem?.id || null,
                        sku: $('wmsSkuInput')?.value || '',
                        warehouse_id: $('wmsWarehouseSelect')?.value || null,
                        bin_code: $('wmsBinCode')?.value || null,
                        batch_lot_no: $('wmsLotNo')?.value || null,
                        expiry_date: $('wmsExpiryDate')?.value || null,
                        qty: Number($('wmsQtyInput')?.value || 0),
                        cycle_count_session_id: $('wmsCycleSessionId')?.value ? Number($('wmsCycleSessionId').value) : null,
                    }),
                });
                notify(res.message || 'Handheld transaction posted.');
                if (res.zpl_label?.zpl) {
                    state.lastZpl = res.zpl_label.zpl;
                    if ($('wmsZplOutput')) $('wmsZplOutput').textContent = res.zpl_label.zpl;
                    $('wmsZplPanel')?.classList.remove('is-hidden');
                }
                $('wmsBarcodeInput')?.focus();
            } catch (err) {
                notify(err.message, true);
            } finally {
                if (btn) btn.disabled = false;
            }
        });

        $('btnPrintZplLabel')?.addEventListener('click', async () => {
            try {
                const res = await apiJson(routes.renderZpl, {
                    method: 'POST',
                    body: JSON.stringify({
                        label_type: $('wmsLabelTypeSelect')?.value || 'ITEM',
                        sku: $('wmsSkuInput')?.value || state.scannedItem?.sku || 'SKU-SAMPLE',
                        item_name: state.scannedItem?.name || $('wmsSkuInput')?.value || 'Warehouse Item',
                        barcode: state.scannedItem?.barcode || $('wmsSkuInput')?.value || '48000001',
                        lot_number: $('wmsLotNo')?.value || '',
                        expiry_date: $('wmsExpiryDate')?.value || 'N/A',
                        bin_code: $('wmsBinCode')?.value || 'BIN-A1',
                        qty: Number($('wmsQtyInput')?.value || 1),
                        copies: Number($('wmsZplCopies')?.value || 1),
                    }),
                });
                state.lastZpl = res.label?.zpl || '';
                if ($('wmsZplOutput')) $('wmsZplOutput').textContent = state.lastZpl;
                $('wmsZplPanel')?.classList.remove('is-hidden');
                notify('Rendered Zebra ZPL II label payload.');
            } catch (err) {
                notify(err.message, true);
            }
        });
    });
})();

