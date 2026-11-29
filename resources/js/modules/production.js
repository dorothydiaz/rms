/**
 * Production & Manufacturing Module (Phase 1 Process & Multi-Output ERP)
 * Server-backed execution via /inventory/api/production endpoints.
 * Zero localStorage fallbacks; strictly aligned with production.blade.php,
 * production.css, window.UomRegistry, and window.RmsTopLayer.
 */

const ProductionState = {
    orders: [],
    boms: [],
    products: [],
    locations: [],
    vendors: [],
    recentLots: {},
    analytics: {},
    stats: {},
    activeTab: 'runs',
    statusFilter: 'ALL',
    expandedOrderIds: new Set(),

    // Builder draft state
    selectedBom: null,
    plannedQty: 1,
    allocationMethod: 'FIXED_PCT', // FIXED_PCT | WEIGHT | NRV | SHARED_GRADE
    components: [],
    outputs: [],
    autoGradeSuggestion: null,

    // Picker state
    pickerContext: null,
};

// =========================================================================
// BOOTSTRAP & HYDRATION
// =========================================================================
document.addEventListener('DOMContentLoaded', async () => {
    hydrateFromConfig();
    await ensureUomRegistryLoaded();
    initDefaultBuilderDates();
    renderAll();

    document.addEventListener('click', (e) => {
        const pop = document.getElementById('prdPickerPopover');
        if (!pop || pop.hidden) return;
        if (pop.contains(e.target)) return;
        if (e.target.closest('[data-picker-trigger="true"], .prd-picker-trigger')) return;
        closePrdPicker();
    });

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            closePrdPicker();
        }
    });
});

function hydrateFromConfig() {
    const cfg = window.ProductionConfig?.data || {};
    ProductionState.orders = Array.isArray(cfg.initialOrders) ? cfg.initialOrders : [];
    ProductionState.boms = Array.isArray(cfg.initialBoms) ? cfg.initialBoms : [];
    ProductionState.products = Array.isArray(cfg.initialProducts) ? cfg.initialProducts : [];
    ProductionState.locations = Array.isArray(cfg.initialLocations) ? cfg.initialLocations : [];
    ProductionState.vendors = Array.isArray(cfg.initialVendors) ? cfg.initialVendors : [];
    ProductionState.recentLots = cfg.recentLots && typeof cfg.recentLots === 'object' ? cfg.recentLots : {};
    ProductionState.analytics = cfg.initialAnalytics || {};
    ProductionState.stats = cfg.stats || {};
}

async function ensureUomRegistryLoaded() {
    if (window.UomRegistry && typeof window.UomRegistry.load === 'function') {
        try {
            if (!window.UomRegistry.isLoaded) {
                await window.UomRegistry.load();
            }
        } catch (err) {
            console.warn('[Production] Failed to load UomRegistry:', err);
        }
    }
}

function initDefaultBuilderDates() {
    const today = new Date().toISOString().split('T')[0];
    const pDate = document.getElementById('prdProductionDate');
    if (pDate && !pDate.value) pDate.value = today;

    const eDate = document.getElementById('prdExpiryDate');
    if (eDate && !eDate.value) {
        const d = new Date();
        d.setDate(d.getDate() + 7);
        eDate.value = d.toISOString().split('T')[0];
    }
}

window.fetchLiveProductionData = async function fetchLiveProductionData(silent = false) {
    try {
        const url = window.ProductionConfig?.routes?.productionData;
        if (!url) return;
        const res = await fetch(url, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });
        const json = await res.json();
        if (!res.ok) throw new Error(json.message || 'Failed to sync manufacturing data');

        const d = json.data || json;
        ProductionState.orders = Array.isArray(d.orders) ? d.orders : [];
        ProductionState.boms = Array.isArray(d.boms) ? d.boms : [];
        ProductionState.products = Array.isArray(d.products) ? d.products : [];
        ProductionState.locations = Array.isArray(d.locations) ? d.locations : [];
        ProductionState.vendors = Array.isArray(d.vendors) ? d.vendors : [];
        ProductionState.recentLots = d.recentLots && typeof d.recentLots === 'object' ? d.recentLots : {};
        ProductionState.analytics = d.analytics || {};
        ProductionState.stats = d.stats || {};

        renderAll();
        if (!silent) {
            showToast('Live manufacturing ledger synced from database.', 'success');
        }
    } catch (err) {
        if (!silent) showToast(err.message || 'Sync error', 'error');
    }
};

function renderAll() {
    updateHeaderBadgesAndKpis();
    renderProductionOrders();
    renderQcHoldQueues();
    renderAnalyticsTab();
    renderComponentRows();
    renderOutputRows();
    recalculateProductionAccounting();
}

// =========================================================================
// TAB NAVIGATION
// =========================================================================
window.switchPrdWorkspace = function switchPrdWorkspace(tab) {
    ProductionState.activeTab = tab;
    const map = {
        runs: { panel: 'prdTabRuns', btn: 'btnPrdTabRuns' },
        builder: { panel: 'prdTabBuilder', btn: 'btnPrdTabBuilder' },
        qc: { panel: 'prdTabQc', btn: 'btnPrdTabQc' },
        analytics: { panel: 'prdTabAnalytics', btn: 'btnPrdTabAnalytics' },
    };

    Object.entries(map).forEach(([key, ids]) => {
        const panel = document.getElementById(ids.panel);
        const btn = document.getElementById(ids.btn);
        const active = key === tab;
        if (panel) panel.style.display = active ? '' : 'none';
        if (btn) {
            btn.classList.toggle('active', active);
            btn.setAttribute('aria-selected', active ? 'true' : 'false');
        }
    });

    if (tab === 'builder' && !ProductionState.selectedBom && ProductionState.boms.length > 0) {
        selectBomById(ProductionState.boms[0].id);
    }
    closePrdPicker();
};

// =========================================================================
// TOP-LAYER SEARCHABLE PICKER (BOM, SUBSTITUTE ITEM, OUTPUT ITEM)
// =========================================================================
window.openPrdPicker = function openPrdPicker(context, triggerEl, event) {
    if (event) event.stopPropagation();
    const pop = document.getElementById('prdPickerPopover');
    const searchInput = document.getElementById('prdPickerSearchInput');
    if (!pop || !triggerEl) return;

    ProductionState.pickerContext = context;
    triggerEl.setAttribute('data-picker-trigger', 'true');
    triggerEl.setAttribute('aria-expanded', 'true');

    if (window.RmsTopLayer && typeof window.RmsTopLayer.attach === 'function') {
        window.RmsTopLayer.attach(pop, triggerEl, {
            minWidth: Math.max(330, triggerEl.getBoundingClientRect().width),
            maxHeight: 340,
            zIndex: 99999,
            offset: 6,
        });
    } else {
        document.body.appendChild(pop);
        const rect = triggerEl.getBoundingClientRect();
        pop.style.position = 'fixed';
        pop.style.top = `${rect.bottom + 6}px`;
        pop.style.left = `${rect.left}px`;
        pop.style.width = `${Math.max(330, rect.width)}px`;
        pop.style.zIndex = '99999';
    }

    pop.hidden = false;
    if (searchInput) {
        searchInput.value = '';
        renderPickerList('');
        setTimeout(() => searchInput.focus(), 20);
        searchInput.oninput = () => renderPickerList(searchInput.value);
    }
};

function closePrdPicker() {
    const pop = document.getElementById('prdPickerPopover');
    document.querySelectorAll('[data-picker-trigger="true"]').forEach((t) => {
        t.setAttribute('aria-expanded', 'false');
    });
    if (!pop || pop.hidden) return;
    pop.hidden = true;
    if (window.RmsTopLayer && typeof window.RmsTopLayer.detach === 'function') {
        window.RmsTopLayer.detach(pop);
    }
    ProductionState.pickerContext = null;
}

function renderPickerList(query) {
    const listEl = document.getElementById('prdPickerList');
    const ctx = ProductionState.pickerContext;
    if (!listEl || !ctx) return;

    const q = (query || '').trim().toLowerCase();

    if (ctx.target === 'bom') {
        const boms = ProductionState.boms.filter((b) => {
            if (!q) return true;
            return (
                (b.bom_code || '').toLowerCase().includes(q) ||
                (b.item_name || '').toLowerCase().includes(q) ||
                (b.sku || '').toLowerCase().includes(q)
            );
        });
        if (boms.length === 0) {
            listEl.innerHTML = `<div style="padding:14px;text-align:center;font-size:12px;color:#64748b;">No matching BOM recipes found.</div>`;
            return;
        }
        listEl.innerHTML = boms.map((b) => {
            const outsCount = Array.isArray(b.outputs) ? b.outputs.length : 1;
            const ingCount = Array.isArray(b.ingredients) ? b.ingredients.length : 0;
            const isSel = Number(ProductionState.selectedBom?.id) === Number(b.id);
            return `
                <button type="button" class="prd-picker-opt ${isSel ? 'is-selected' : ''}" onclick="handlePickBom(${Number(b.id)})">
                    <div class="prd-picker-opt-main">
                        <span class="prd-picker-opt-name">${esc(b.item_name)}</span>
                        <span class="prd-picker-opt-meta">${esc(b.bom_code)} &bull; ${ingCount} inputs &bull; ${outsCount} output(s)</span>
                    </div>
                    <div class="prd-picker-opt-right">
                        <span class="prd-picker-opt-uom">${esc(b.sku)}</span>
                    </div>
                </button>
            `;
        }).join('');
    } else {
        const items = ProductionState.products.filter((p) => {
            if (!q) return true;
            return (
                (p.sku || '').toLowerCase().includes(q) ||
                (p.name || '').toLowerCase().includes(q) ||
                (p.category || '').toLowerCase().includes(q)
            );
        }).slice(0, 60);

        if (items.length === 0) {
            listEl.innerHTML = `<div style="padding:14px;text-align:center;font-size:12px;color:#64748b;">No matching inventory SKUs found.</div>`;
            return;
        }

        listEl.innerHTML = items.map((p) => {
            const hasVars = Array.isArray(p.variants) && p.variants.length > 0;
            return `
                <button type="button" class="prd-picker-opt" onclick="handlePickItem(${Number(p.id)})">
                    <div class="prd-picker-opt-main">
                        <span class="prd-picker-opt-name">${esc(p.name)}</span>
                        <span class="prd-picker-opt-meta">${esc(p.sku)} &bull; Stock: ${fmtNum(p.current_stock)} ${esc(p.uom || 'PCS')} &bull; Cost: ₱${fmtMoney(p.cost_price)}${hasVars ? ` &bull; ${p.variants.length} variant(s)` : ''}</span>
                    </div>
                    <div class="prd-picker-opt-right">
                        <span class="prd-picker-opt-uom">${esc(p.uom || 'PCS')}</span>
                    </div>
                </button>
            `;
        }).join('');
    }
}

window.handlePickBom = function handlePickBom(bomId) {
    closePrdPicker();
    selectBomById(bomId);
};

window.handlePickItem = function handlePickItem(itemId) {
    const ctx = ProductionState.pickerContext;
    closePrdPicker();
    if (!ctx) return;

    const item = ProductionState.products.find((p) => Number(p.id) === Number(itemId));
    if (!item) return;

    if (ctx.target === 'substitute') {
        const row = ProductionState.components.find((c) => c.uid === ctx.rowId);
        if (!row) return;
        applyItemToComponentRow(row, item);
        renderComponentRows();
        recalculateProductionAccounting();
    } else if (ctx.target === 'output_item') {
        const out = ProductionState.outputs.find((o) => o.uid === ctx.rowId);
        if (!out) return;
        out.output_item_id = Number(item.id);
        out.sku = item.sku;
        out.item_name = item.name;
        out.base_uom = (item.uom || 'PCS').toUpperCase();
        out.uom = (item.uom || 'PCS').toUpperCase();
        out.selling_price = Number(item.selling_price || 0);
        renderOutputRows();
        recalculateProductionAccounting();
    }
};

// =========================================================================
// BOM SELECTION & SCALING
// =========================================================================
function selectBomById(bomId) {
    const bom = ProductionState.boms.find((b) => Number(b.id) === Number(bomId));
    if (!bom) return;

    ProductionState.selectedBom = bom;
    const baseYield = Math.max(0.01, Number(bom.yield_quantity || 1));
    ProductionState.plannedQty = baseYield;

    const hiddenId = document.getElementById('prdSelectedBomId');
    const lbl = document.getElementById('prdBomPickerLabel');
    const plannedEl = document.getElementById('prdPlannedQty');
    const uomChip = document.getElementById('prdPlannedUomChip');

    if (hiddenId) hiddenId.value = bom.id;
    if (lbl) {
        lbl.textContent = `${bom.item_name} (${bom.bom_code})`;
        lbl.classList.remove('is-placeholder');
    }
    if (plannedEl) plannedEl.value = baseYield;
    if (uomChip) uomChip.textContent = (bom.uom || 'PCS').toUpperCase();

    const strip = document.getElementById('prdBomSummaryStrip');
    if (strip) strip.hidden = false;
    setText('dispBomCode', bom.bom_code || '—');
    setText('dispBomYield', `${fmtNum(baseYield)} ${bom.uom || 'PCS'}`);
    setText('dispBatchMultiplier', '1.00x');
    setText('dispBomShelfLife', bom.shelf_life_days ? `${bom.shelf_life_days}d` : '—');
    setText('dispBomInstructions', bom.instructions || 'Standard SOP execution.');

    if (bom.shelf_life_days && Number(bom.shelf_life_days) > 0) {
        const pDate = document.getElementById('prdProductionDate')?.value || new Date().toISOString().split('T')[0];
        const dt = new Date(pDate);
        if (!isNaN(dt.getTime())) {
            dt.setDate(dt.getDate() + Number(bom.shelf_life_days));
            const eDate = document.getElementById('prdExpiryDate');
            if (eDate) eDate.value = dt.toISOString().split('T')[0];
        }
    }

    const lEl = document.getElementById('prdLaborCostOverride');
    const oEl = document.getElementById('prdOverheadCostOverride');
    if (lEl) lEl.value = Number(bom.labor_cost || 0).toFixed(2);
    if (oEl) oEl.value = Number(bom.overhead_cost || 0).toFixed(2);

    const ings = Array.isArray(bom.ingredients) ? bom.ingredients : [];
    ProductionState.components = ings.map((ing, idx) => {
        const prod = ProductionState.products.find((p) => Number(p.id) === Number(ing.raw_item_id || ing.rawItemId));
        const wastePct = Number(ing.waste_percentage || 0);
        const stdQty = Number(ing.quantity || 0);
        const reqQty = round4(stdQty * (1 + wastePct / 100));
        const baseUom = (prod?.uom || ing.base_uom || ing.uom || 'PCS').toUpperCase();
        const selectedUom = (ing.uom || baseUom).toUpperCase();

        const variants = Array.isArray(prod?.variants) ? prod.variants : [];
        let variantSku = ing.variant_sku || '';
        let variantName = ing.variant_name || '';
        let variantGroup = ing.variant_group || '';
        let baseCost = Number(prod?.cost_price ?? ing.unit_cost ?? 0);

        if (variantSku && variants.length) {
            const matchedV = variants.find((v) => (v.sku || '').toUpperCase() === variantSku.toUpperCase());
            if (matchedV) {
                variantName = variantName || matchedV.name || '';
                variantGroup = variantGroup || matchedV.group || '';
                if (Number(matchedV.costPrice) > 0) baseCost = Number(matchedV.costPrice);
            }
        }

        const comp = {
            uid: `cmp_${Date.now()}_${idx}_${Math.random().toString(36).slice(2, 6)}`,
            raw_item_id: Number(ing.raw_item_id || ing.rawItemId || prod?.id || 0),
            sku: prod?.sku || ing.sku || '—',
            item_name: prod?.name || ing.name || 'Raw Material',
            base_uom: baseUom,
            base_cost: baseCost,
            uom: selectedUom,
            bom_standard_qty: stdQty,
            required_qty: reqQty,
            actual_consumed_qty: reqQty,
            source_lot_number: suggestFefoLot(prod?.sku || ing.sku),
            variant_sku: variantSku,
            variant_name: variantName,
            variant_group: variantGroup,
            is_substitute: false,
            variants,
            available_stock: Number(prod?.current_stock || 0),
            notes: '',
        };
        recomputeComponentPricing(comp);
        return comp;
    });

    const bomOuts = Array.isArray(bom.outputs) ? bom.outputs : [];
    const outputs = [];
    const primaryItem = ProductionState.products.find((p) => Number(p.id) === Number(bom.finished_item_id));
    const hasPrimaryInBomOuts = bomOuts.some((o) => String(o.output_type || '').toUpperCase() === 'PRIMARY');

    if (bomOuts.length === 0 || !hasPrimaryInBomOuts) {
        outputs.push(makeOutputRow({
            output_type: 'PRIMARY',
            output_item_id: bom.finished_item_id,
            sku: bom.sku,
            item_name: bom.item_name,
            uom: (bom.uom || primaryItem?.uom || 'PCS').toUpperCase(),
            base_uom: (primaryItem?.uom || bom.uom || 'PCS').toUpperCase(),
            selling_price: Number(primaryItem?.selling_price || 0),
            grade_label: 'Grade A',
            expected_quantity: baseYield,
            output_quantity: baseYield,
            cost_allocation_pct: bomOuts.length === 0 ? 100 : 80,
            disposition: 'INVENTORY',
        }));
    }

    bomOuts.forEach((bo) => {
        const outProd = ProductionState.products.find((p) => Number(p.id) === Number(bo.output_item_id));
        const oType = String(bo.output_type || 'BY_PRODUCT').toUpperCase();
        const q = Number(bo.quantity || baseYield);
        outputs.push(makeOutputRow({
            output_type: oType,
            output_item_id: bo.output_item_id || bom.finished_item_id,
            sku: outProd?.sku || bo.sku || bom.sku,
            item_name: outProd?.name || bo.item_name || bom.item_name,
            uom: (bo.uom || outProd?.uom || bom.uom || 'PCS').toUpperCase(),
            base_uom: (outProd?.uom || bo.uom || bom.uom || 'PCS').toUpperCase(),
            selling_price: Number(outProd?.selling_price || 0),
            grade_label: bo.grade_label || (oType === 'PRIMARY' ? 'Grade A' : ''),
            expected_quantity: q,
            output_quantity: q,
            cost_allocation_pct: Number(bo.cost_allocation_pct ?? (oType === 'BY_PRODUCT' ? 0 : 20)),
            salvage_unit_value: Number(bo.salvage_unit_value || 0),
            disposition: oType === 'SCRAP' ? 'WASTE_DISPOSAL' : 'INVENTORY',
        }));
    });

    ProductionState.outputs = outputs;
    renderComponentRows();
    renderOutputRows();
    recalculateProductionAccounting();
}

function suggestFefoLot(sku) {
    if (!sku) return '';
    const lots = ProductionState.recentLots?.[sku];
    if (Array.isArray(lots) && lots.length > 0) {
        return lots[0].batch_lot_no || '';
    }
    return '';
}

window.handlePlannedQtyChanged = function handlePlannedQtyChanged() {
    const bom = ProductionState.selectedBom;
    const plannedEl = document.getElementById('prdPlannedQty');
    if (!bom || !plannedEl) return;

    const newQty = Math.max(0.01, Number(plannedEl.value || 1));
    const baseYield = Math.max(0.01, Number(bom.yield_quantity || 1));
    const prevPlanned = Math.max(0.01, Number(ProductionState.plannedQty || baseYield));
    const ratio = newQty / prevPlanned;
    const mult = newQty / baseYield;

    ProductionState.plannedQty = newQty;
    setText('dispBatchMultiplier', `${mult.toFixed(2)}x`);

    ProductionState.components.forEach((c) => {
        c.required_qty = round4(c.required_qty * ratio);
        c.actual_consumed_qty = round4(c.actual_consumed_qty * ratio);
    });

    ProductionState.outputs.forEach((o) => {
        o.expected_quantity = round4(o.expected_quantity * ratio);
        o.output_quantity = round4(o.output_quantity * ratio);
    });

    const lEl = document.getElementById('prdLaborCostOverride');
    const oEl = document.getElementById('prdOverheadCostOverride');
    if (lEl) lEl.value = (Number(bom.labor_cost || 0) * mult).toFixed(2);
    if (oEl) oEl.value = (Number(bom.overhead_cost || 0) * mult).toFixed(2);

    renderComponentRows();
    renderOutputRows();
    recalculateProductionAccounting();
};

window.handleExecutionModeChange = function handleExecutionModeChange() {
    recalculateProductionAccounting();
};

// =========================================================================
// COMPONENT ISSUANCE TABLE (WITH VARIANTS & UOM CONVERSION)
// =========================================================================
const UOM_FALLBACK_CATEGORIES = {
    WEIGHT: { KG: 1, KGS: 1, KILOGRAM: 1, KILOGRAMS: 1, G: 0.001, GRAM: 0.001, GRAMS: 0.001, GM: 0.001, GMS: 0.001, MG: 0.000001, MT: 1000, LB: 0.453592, OZ: 0.02835, SCK: 25, 'SACK-25': 25, BAG: 50 },
    VOLUME: { L: 1, LITER: 1, LITERS: 1, LTR: 1, ML: 0.001, MILLILITER: 0.001, MILLILITERS: 0.001, CL: 0.01, GAL: 3.785412, GALLON: 3.785412, CUP: 0.24, TBSP: 0.015, TSP: 0.005, FLOZ: 0.029574, 'FL-OZ': 0.029574, PINT: 0.473176, BTL: 0.75, CAN: 0.33, KEG: 50, DRM: 200 },
    COUNT: { PCS: 1, PC: 1, PIECE: 1, PIECES: 1, EA: 1, PACK: 1, PK: 1, PAIR: 2, PR: 2, BOX: 10, 'BOX-10': 10, BLST: 10, DOZEN: 12, DZN: 12, CS: 24, 'BOX-24': 24, TRAY: 30, 'TRAY-30': 30, CTN: 48, PAL: 1000 },
};

function resolveClientUomFactor(fromCode, toCode) {
    const f = (fromCode || '').toUpperCase().trim();
    const t = (toCode || '').toUpperCase().trim();
    if (!f || !t || f === t) return { linked: true, factor: 1 };

    if (window.UomRegistry && window.UomRegistry.isLoaded && typeof window.UomRegistry.convert === 'function') {
        const factor = window.UomRegistry.convert(1, f, t);
        if (typeof factor === 'number' && !Number.isNaN(factor) && factor > 0) {
            return { linked: true, factor };
        }
        if (factor && typeof factor === 'object' && factor.factor > 0) {
            return { linked: true, factor: Number(factor.factor) };
        }
        return { linked: false, factor: 1 };
    }

    // Fallback intra-category ratios when UomRegistry has not finished loading yet
    for (const ratios of Object.values(UOM_FALLBACK_CATEGORIES)) {
        if (ratios[f] && ratios[t]) {
            return { linked: true, factor: ratios[f] / ratios[t] };
        }
    }
    return { linked: false, factor: 1 };
}

function recomputeComponentPricing(comp) {
    const prod = ProductionState.products.find((p) => Number(p.id) === Number(comp.raw_item_id));
    let baseCost = Number(prod?.cost_price ?? comp.base_cost ?? 0);

    if (comp.variant_sku && Array.isArray(comp.variants)) {
        const v = comp.variants.find((x) => (x.sku || '').toUpperCase() === comp.variant_sku.toUpperCase());
        if (v) {
            comp.variant_name = v.name || '';
            comp.variant_group = v.group || '';
            if (Number(v.costPrice) > 0) baseCost = Number(v.costPrice);
        }
    } else {
        comp.variant_name = '';
        comp.variant_group = '';
    }

    comp.base_cost = baseCost;
    const conv = resolveClientUomFactor(comp.uom, comp.base_uom);
    comp.conversion_linked = conv.linked;
    comp.factor = conv.factor;
    comp.converted_unit_cost = round4(baseCost * conv.factor);
    comp.consumed_base_qty = round4(Number(comp.actual_consumed_qty || 0) * conv.factor);
    comp.line_cost = round2(Number(comp.actual_consumed_qty || 0) * comp.converted_unit_cost);
    comp.variance_qty = round4(Number(comp.actual_consumed_qty || 0) - Number(comp.required_qty || 0));
    comp.is_shortage = comp.consumed_base_qty > (Number(comp.available_stock || 0) + 0.0001);
}

function applyItemToComponentRow(row, item) {
    row.raw_item_id = Number(item.id);
    row.sku = item.sku;
    row.item_name = item.name;
    row.base_uom = (item.uom || 'PCS').toUpperCase();
    row.uom = (item.uom || 'PCS').toUpperCase();
    row.base_cost = Number(item.cost_price || 0);
    row.variants = Array.isArray(item.variants) ? item.variants : [];
    row.variant_sku = '';
    row.variant_name = '';
    row.variant_group = '';
    row.available_stock = Number(item.current_stock || 0);
    row.source_lot_number = suggestFefoLot(item.sku);
    recomputeComponentPricing(row);
}

window.addSubstituteComponentRow = function addSubstituteComponentRow() {
    if (!ProductionState.selectedBom && ProductionState.products.length === 0) {
        showToast('Please select a BOM or ensure inventory items exist.', 'warning');
        return;
    }
    const defaultItem = ProductionState.products[0];
    if (!defaultItem) return;

    const row = {
        uid: `cmp_sub_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`,
        raw_item_id: Number(defaultItem.id),
        sku: defaultItem.sku,
        item_name: defaultItem.name,
        base_uom: (defaultItem.uom || 'PCS').toUpperCase(),
        base_cost: Number(defaultItem.cost_price || 0),
        uom: (defaultItem.uom || 'PCS').toUpperCase(),
        bom_standard_qty: 0,
        required_qty: 1,
        actual_consumed_qty: 1,
        source_lot_number: suggestFefoLot(defaultItem.sku),
        variant_sku: '',
        variant_name: '',
        variant_group: '',
        is_substitute: true,
        variants: Array.isArray(defaultItem.variants) ? defaultItem.variants : [],
        available_stock: Number(defaultItem.current_stock || 0),
        notes: 'Substitute material issued on floor',
    };
    recomputeComponentPricing(row);
    ProductionState.components.push(row);
    renderComponentRows();
    recalculateProductionAccounting();
};

function renderComponentRows() {
    const tbody = document.getElementById('prdComponentsTbody');
    const countBadge = document.getElementById('dispIngredientCountBadge');
    if (countBadge) countBadge.textContent = `${ProductionState.components.length} Components`;
    if (!tbody) return;

    const defBanner = document.getElementById('prdDeficitBanner');
    const defDesc = document.getElementById('prdDeficitDesc');

    if (ProductionState.components.length === 0) {
        tbody.innerHTML = `
            <tr>
                <td colspan="9" style="text-align: center; padding: 28px; color: #64748b;">
                    Select a BOM formula above to populate scaled raw materials, brand/pack variants, and FEFO lot suggestions.
                </td>
            </tr>
        `;
        if (defBanner) defBanner.classList.remove('is-visible');
        return;
    }

    const shortages = [];
    tbody.innerHTML = ProductionState.components.map((c) => {
        recomputeComponentPricing(c);
        if (c.is_shortage) shortages.push(c);

        const lots = Array.isArray(ProductionState.recentLots?.[c.sku]) ? ProductionState.recentLots[c.sku] : [];
        const lotListId = `lotList_${c.uid}`;
        const lotsDatalist = lots.length > 0
            ? `<datalist id="${lotListId}">${lots.map((l) => `<option value="${esc(l.batch_lot_no)}">${esc(l.batch_lot_no)} (Exp: ${esc(l.expiry_date || 'N/A')} | Bal: ${fmtNum(l.after_quantity)})</option>`).join('')}</datalist>`
            : '';

        const hasVariants = Array.isArray(c.variants) && c.variants.length > 0;
        const variantControl = hasVariants
            ? `<select class="prd-select prd-select-sm" style="margin-top:4px;font-size:11px;height:27px;" onchange="updateComponentVariant('${c.uid}', this.value)" title="Select Brand / Pack Variant">
                    <option value="">Standard (${esc(c.sku)})</option>
                    ${c.variants.map((v) => {
                        const sel = (c.variant_sku || '').toUpperCase() === (v.sku || '').toUpperCase() ? 'selected' : '';
                        const label = [v.group, v.name].filter(Boolean).join(': ') || v.sku;
                        return `<option value="${esc(v.sku)}" ${sel}>${esc(label)} (₱${fmtMoney(v.costPrice || c.base_cost)})</option>`;
                    }).join('')}
               </select>`
            : '';

        const unlinkedWarn = !c.conversion_linked
            ? `<span style="font-size:10px;font-weight:700;color:#b45309;display:block;margin-top:2px;" title="No UOM conversion link between ${esc(c.uom)} and ${esc(c.base_uom)}; defaulting 1:1"><i class="ph ph-warning"></i> 1:1 Unlinked</span>`
            : '';

        const varText = c.variance_qty === 0
            ? ''
            : `<div style="font-size:10px;font-weight:700;color:${c.variance_qty > 0 ? '#dc2626' : '#059669'};">Var ${c.variance_qty > 0 ? '+' : ''}${fmtNum(c.variance_qty)}</div>`;

        return `
            <tr style="${c.is_shortage ? 'background:#fff1f2;' : ''}" data-comp-uid="${c.uid}">
                <td>
                    <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:6px;">
                        <div style="min-width:0;flex:1 1 auto;">
                            <div style="font-weight:700;color:#0f172a;font-size:12.5px;" class="prd-truncate" title="${esc(c.item_name)}">
                                ${c.is_substitute ? '<span class="prd-variant-badge" style="margin-right:4px;">SUB</span>' : ''}${esc(c.item_name)}
                            </div>
                            <div style="font-size:11px;color:#64748b;font-family:ui-monospace,monospace;">
                                ${esc(c.variant_sku || c.sku)} &bull; Base ${esc(c.base_uom)}
                            </div>
                            ${variantControl}
                        </div>
                        <button type="button" data-picker-trigger="true"
                            onclick="openPrdPicker({ target: 'substitute', rowId: '${c.uid}' }, this, event)"
                            class="prd-chip-btn prd-chip-btn-secondary is-sm" style="height:26px;padding:0 7px;" title="Swap or substitute ingredient SKU">
                            <i class="ph ph-arrows-left-right" aria-hidden="true"></i>
                        </button>
                    </div>
                </td>
                <td class="prd-num" style="font-family:ui-monospace,monospace;color:#475569;font-weight:600;">
                    ${fmtNum(c.required_qty)}
                </td>
                <td class="prd-num">
                    <input type="number" step="0.0001" min="0" value="${c.actual_consumed_qty}"
                        oninput="updateComponentField('${c.uid}', 'actual_consumed_qty', this.value)"
                        class="prd-input prd-input-sm prd-num" style="font-weight:700;">
                    ${varText}
                </td>
                <td>
                    <select class="prd-uom-target-select" data-uom-select="comp:${c.uid}" data-placeholder="UOM"></select>
                    ${unlinkedWarn}
                </td>
                <td>
                    <input type="text" list="${lotListId}" value="${esc(c.source_lot_number || '')}"
                        oninput="updateComponentField('${c.uid}', 'source_lot_number', this.value)"
                        class="prd-input prd-input-sm" style="font-family:ui-monospace,monospace;" placeholder="FEFO Lot #">
                    ${lotsDatalist}
                </td>
                <td class="prd-num" style="font-family:ui-monospace,monospace;font-size:11.5px;color:${c.is_shortage ? '#dc2626' : '#047857'};font-weight:700;">
                    ${fmtNum(c.available_stock)} ${esc(c.base_uom)}
                    ${c.is_shortage ? `<div style="font-size:10px;">Need ${fmtNum(c.consumed_base_qty)}</div>` : ''}
                </td>
                <td class="prd-num">
                    <div class="prd-readonly-cost" title="View-only cost converted from Item Master / Selected Variant">
                        <span style="font-weight:700;color:#0f172a;font-size:12px;">₱${fmtMoney(c.converted_unit_cost)}</span>
                        <span style="font-size:10px;color:#64748b;">per ${esc(c.uom)}</span>
                    </div>
                </td>
                <td class="prd-num prd-comp-total-cell" style="font-family:ui-monospace,monospace;font-weight:700;color:#0f172a;">
                    ₱${fmtMoney(c.line_cost)}
                </td>
                <td style="text-align:center;">
                    <button type="button" onclick="removeComponentRow('${c.uid}')" class="prd-chip-btn prd-chip-btn-secondary is-sm" style="height:26px;padding:0 7px;color:#dc2626;" title="Remove component line">
                        <i class="ph ph-trash" aria-hidden="true"></i>
                    </button>
                </td>
            </tr>
        `;
    }).join('');

    ProductionState.components.forEach((c) => {
        const sel = tbody.querySelector(`select[data-uom-select="comp:${c.uid}"]`);
        if (sel && window.UomRegistry && typeof window.UomRegistry.createCustomDropdown === 'function') {
            window.UomRegistry.createCustomDropdown(sel, {
                value: c.uom,
                placeholder: 'UOM',
                onChange: (newUom) => {
                    c.uom = (newUom || c.base_uom).toUpperCase();
                    recomputeComponentPricing(c);
                    renderComponentRows();
                    recalculateProductionAccounting();
                },
            });
        }
    });

    if (defBanner && defDesc) {
        if (shortages.length > 0) {
            defBanner.classList.add('is-visible');
            defDesc.textContent = shortages.map((s) => `${s.item_name}: need ${fmtNum(s.consumed_base_qty)} ${s.base_uom}, on-hand ${fmtNum(s.available_stock)}`).join(' | ');
        } else {
            defBanner.classList.remove('is-visible');
        }
    }
}

window.updateComponentVariant = function updateComponentVariant(uid, variantSku) {
    const comp = ProductionState.components.find((c) => c.uid === uid);
    if (!comp) return;
    comp.variant_sku = variantSku || '';
    recomputeComponentPricing(comp);
    renderComponentRows();
    recalculateProductionAccounting();
};

window.updateComponentField = function updateComponentField(uid, field, val) {
    const comp = ProductionState.components.find((c) => c.uid === uid);
    if (!comp) return;
    if (field === 'actual_consumed_qty') {
        comp.actual_consumed_qty = Math.max(0, Number(val || 0));
        recomputeComponentPricing(comp);
        const tr = document.querySelector(`tr[data-comp-uid="${uid}"]`);
        if (tr) {
            const totCell = tr.querySelector('.prd-comp-total-cell');
            if (totCell) totCell.textContent = `₱${fmtMoney(comp.line_cost)}`;
        }
        recalculateProductionAccounting();
    } else {
        comp[field] = val;
    }
};

window.removeComponentRow = function removeComponentRow(uid) {
    ProductionState.components = ProductionState.components.filter((c) => c.uid !== uid);
    renderComponentRows();
    recalculateProductionAccounting();
};

// =========================================================================
// MULTI-OUTPUT, GRADING, CO-PRODUCTS, BY-PRODUCTS & SCRAP
// =========================================================================
function makeOutputRow(overrides = {}) {
    const bom = ProductionState.selectedBom;
    const defProd = ProductionState.products[0];
    const outputType = String(overrides.output_type || 'QUALITY_GRADE').toUpperCase();
    return {
        uid: `out_${Date.now()}_${Math.random().toString(36).slice(2, 7)}`,
        output_type: outputType,
        output_item_id: overrides.output_item_id || bom?.finished_item_id || defProd?.id || null,
        sku: overrides.sku || bom?.sku || defProd?.sku || 'SKU',
        item_name: overrides.item_name || bom?.item_name || defProd?.name || 'Output Item',
        grade_label: overrides.grade_label ?? (outputType === 'QUALITY_GRADE' ? 'Grade B' : (outputType === 'PRIMARY' ? 'Grade A' : '')),
        uom: (overrides.uom || bom?.uom || defProd?.uom || 'KG').toUpperCase(),
        base_uom: (overrides.base_uom || bom?.uom || defProd?.uom || 'KG').toUpperCase(),
        selling_price: Number(overrides.selling_price || 0),
        expected_quantity: Number(overrides.expected_quantity ?? 0),
        output_quantity: Number(overrides.output_quantity ?? 0),
        cost_allocation_pct: Number(overrides.cost_allocation_pct ?? (outputType === 'BY_PRODUCT' || outputType === 'SCRAP' ? 0 : 20)),
        salvage_unit_value: Number(overrides.salvage_unit_value ?? 0),
        disposal_cost: Number(overrides.disposal_cost ?? 0),
        disposition: overrides.disposition || (outputType === 'SCRAP' ? 'WASTE_DISPOSAL' : 'INVENTORY'),
        scrap_reason_code: overrides.scrap_reason_code || (outputType === 'SCRAP' ? 'SHRINKAGE' : ''),
        catch_weight_kg: overrides.catch_weight_kg ?? '',
        allocated_total_cost: 0,
        unit_cost: 0,
    };
}

window.addProductionOutputRow = function addProductionOutputRow(defaults = {}) {
    ProductionState.outputs.push(makeOutputRow(defaults));
    renderOutputRows();
    recalculateProductionAccounting();
};

window.setAllocationMethod = function setAllocationMethod(method) {
    ProductionState.allocationMethod = method;
    document.querySelectorAll('.prd-alloc-btn').forEach((btn) => {
        btn.classList.toggle('is-active', btn.dataset.alloc === method);
    });
    renderOutputRows();
    recalculateProductionAccounting();
};

function renderOutputRows() {
    const tbody = document.getElementById('prdOutputsTbody');
    if (!tbody) return;

    if (ProductionState.outputs.length === 0) {
        tbody.innerHTML = `
            <tr>
                <td colspan="8" style="text-align: center; padding: 24px; color: #64748b;">
                    Select a BOM above to auto-load Primary, Quality Grade, Co-Product &amp; By-Product lines.
                </td>
            </tr>
        `;
        return;
    }

    tbody.innerHTML = ProductionState.outputs.map((o) => {
        const isScrap = o.output_type === 'SCRAP';
        const isByProd = o.output_type === 'BY_PRODUCT';
        const showAllocPct = ProductionState.allocationMethod === 'FIXED_PCT' && !isScrap && !isByProd;

        const extraCostControl = isByProd
            ? `<input type="number" step="0.01" min="0" value="${o.salvage_unit_value}"
                    oninput="updateOutputField('${o.uid}', 'salvage_unit_value', this.value)"
                    class="prd-input prd-input-sm prd-num" title="Salvage Credit per Unit">
               <div style="font-size:10px;color:#047857;font-weight:700;text-align:right;">Salvage ₱/u</div>`
            : (o.disposition === 'WASTE_DISPOSAL'
                ? `<input type="number" step="0.01" min="0" value="${o.disposal_cost}"
                        oninput="updateOutputField('${o.uid}', 'disposal_cost', this.value)"
                        class="prd-input prd-input-sm prd-num" title="Disposal Cost">
                   <div style="font-size:10px;color:#b91c1c;font-weight:700;text-align:right;">Disposal ₱</div>`
                : `<input type="number" step="0.1" min="0" max="100" value="${o.cost_allocation_pct}"
                        oninput="updateOutputField('${o.uid}', 'cost_allocation_pct', this.value)"
                        ${showAllocPct ? '' : 'disabled'}
                        class="prd-input prd-input-sm prd-num"
                        style="${showAllocPct ? '' : 'opacity:0.5;background:#f1f5f9;'}"
                        title="Fixed Cost Allocation %">`);

        const dispSelect = `<select class="prd-select prd-select-sm" onchange="updateOutputField('${o.uid}', 'disposition', this.value)">
            ${isScrap
                ? `<option value="WASTE_DISPOSAL" ${o.disposition === 'WASTE_DISPOSAL' ? 'selected' : ''}>Waste Disposal</option>
                   <option value="RECYCLE" ${o.disposition === 'RECYCLE' ? 'selected' : ''}>Compost / Recycle</option>`
                : `<option value="INVENTORY" ${o.disposition === 'INVENTORY' ? 'selected' : ''}>Receive to Stock</option>
                   <option value="QC_HOLD" ${o.disposition === 'QC_HOLD' ? 'selected' : ''}>Route to QC Hold</option>
                   <option value="RECYCLE" ${o.disposition === 'RECYCLE' ? 'selected' : ''}>Recycle / Feed</option>
                   <option value="WASTE_DISPOSAL" ${o.disposition === 'WASTE_DISPOSAL' ? 'selected' : ''}>Waste Disposal</option>`}
        </select>`;

        const reasonSelect = isScrap
            ? `<select class="prd-select prd-select-sm" style="margin-top:4px;height:26px;font-size:11px;" onchange="updateOutputField('${o.uid}', 'scrap_reason_code', this.value)">
                    <option value="SHRINKAGE" ${o.scrap_reason_code === 'SHRINKAGE' ? 'selected' : ''}>Shrinkage / Loss</option>
                    <option value="SPOILAGE" ${o.scrap_reason_code === 'SPOILAGE' ? 'selected' : ''}>Spoilage / Rot</option>
                    <option value="TRIM_LOSS" ${o.scrap_reason_code === 'TRIM_LOSS' ? 'selected' : ''}>Trim / Peel Loss</option>
                    <option value="DEFECT" ${o.scrap_reason_code === 'DEFECT' ? 'selected' : ''}>Process Defect</option>
               </select>`
            : '';

        return `
            <tr data-out-uid="${o.uid}">
                <td>
                    <select class="prd-select prd-select-sm" style="font-weight:600;" onchange="updateOutputField('${o.uid}', 'output_type', this.value)">
                        <option value="PRIMARY" ${o.output_type === 'PRIMARY' ? 'selected' : ''}>Primary Output</option>
                        <option value="QUALITY_GRADE" ${o.output_type === 'QUALITY_GRADE' ? 'selected' : ''}>Quality Grade</option>
                        <option value="CO_PRODUCT" ${o.output_type === 'CO_PRODUCT' ? 'selected' : ''}>Co-Product</option>
                        <option value="BY_PRODUCT" ${o.output_type === 'BY_PRODUCT' ? 'selected' : ''}>By-Product (Credit)</option>
                        <option value="SCRAP" ${o.output_type === 'SCRAP' ? 'selected' : ''}>Scrap / Loss</option>
                    </select>
                </td>
                <td>
                    <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:6px;">
                        <div style="min-width:0;flex:1 1 auto;">
                            <div style="font-weight:700;color:#0f172a;font-size:12px;" class="prd-truncate" title="${esc(o.item_name)}">${esc(o.item_name)}</div>
                            <div style="font-size:10px;font-family:ui-monospace,monospace;color:#64748b;">${esc(o.sku)}</div>
                            ${!isScrap ? `<input type="text" value="${esc(o.grade_label || '')}" oninput="updateOutputField('${o.uid}', 'grade_label', this.value)" class="prd-input prd-input-sm" style="margin-top:4px;height:26px;font-size:11px;" placeholder="Grade Tag (e.g. Grade A)">` : ''}
                        </div>
                        <button type="button" data-picker-trigger="true"
                            onclick="openPrdPicker({ target: 'output_item', rowId: '${o.uid}' }, this, event)"
                            class="prd-chip-btn prd-chip-btn-secondary is-sm" style="height:26px;padding:0 7px;" title="Choose output SKU">
                            <i class="ph ph-magnifying-glass" aria-hidden="true"></i>
                        </button>
                    </div>
                </td>
                <td class="prd-num">
                    <input type="number" step="0.01" min="0" value="${o.output_quantity}"
                        oninput="updateOutputField('${o.uid}', 'output_quantity', this.value)"
                        class="prd-input prd-input-sm prd-num" style="font-weight:700;">
                </td>
                <td>
                    <select class="prd-uom-target-select" data-uom-select="out:${o.uid}" data-placeholder="UOM"></select>
                </td>
                <td class="prd-num">${extraCostControl}</td>
                <td>${dispSelect}${reasonSelect}</td>
                <td class="prd-num prd-out-cost-cell">
                    <div class="prd-readonly-cost">
                        <span style="font-weight:700;color:#0f172a;font-size:12px;">₱${fmtMoney(o.unit_cost)}</span>
                        <span style="font-size:10px;color:#64748b;">Tot ₱${fmtMoney(o.allocated_total_cost)}</span>
                    </div>
                </td>
                <td style="text-align:center;">
                    <button type="button" onclick="removeOutputRow('${o.uid}')" class="prd-chip-btn prd-chip-btn-secondary is-sm" style="height:26px;padding:0 7px;color:#dc2626;" title="Remove output row">
                        <i class="ph ph-trash" aria-hidden="true"></i>
                    </button>
                </td>
            </tr>
        `;
    }).join('');

    ProductionState.outputs.forEach((o) => {
        const sel = tbody.querySelector(`select[data-uom-select="out:${o.uid}"]`);
        if (sel && window.UomRegistry && typeof window.UomRegistry.createCustomDropdown === 'function') {
            window.UomRegistry.createCustomDropdown(sel, {
                value: o.uom,
                placeholder: 'UOM',
                onChange: (newUom) => {
                    o.uom = (newUom || o.base_uom).toUpperCase();
                    recalculateProductionAccounting();
                },
            });
        }
    });
}

window.updateOutputField = function updateOutputField(uid, field, val) {
    const out = ProductionState.outputs.find((o) => o.uid === uid);
    if (!out) return;

    if (['output_quantity', 'expected_quantity', 'cost_allocation_pct', 'salvage_unit_value', 'disposal_cost'].includes(field)) {
        out[field] = Math.max(0, Number(val || 0));
        recalculateProductionAccounting();
        return;
    }

    out[field] = val;
    if (field === 'output_type') {
        if (val === 'SCRAP') {
            out.disposition = 'WASTE_DISPOSAL';
            out.cost_allocation_pct = 0;
            out.scrap_reason_code = out.scrap_reason_code || 'SHRINKAGE';
        } else if (val === 'BY_PRODUCT') {
            out.disposition = 'INVENTORY';
            out.cost_allocation_pct = 0;
        } else if (out.disposition === 'WASTE_DISPOSAL') {
            out.disposition = 'INVENTORY';
        }
        renderOutputRows();
        recalculateProductionAccounting();
    } else if (field === 'disposition') {
        renderOutputRows();
        recalculateProductionAccounting();
    }
};

window.removeOutputRow = function removeOutputRow(uid) {
    ProductionState.outputs = ProductionState.outputs.filter((o) => o.uid !== uid);
    renderOutputRows();
    recalculateProductionAccounting();
};

// =========================================================================
// RULE-BASED AUTO-GRADING & JOINT COST ALLOCATION + MASS BALANCE
// =========================================================================
window.evaluateAutoGrade = function evaluateAutoGrade() {
    const defectRaw = document.getElementById('qcDefectPct')?.value;
    const brixRaw = document.getElementById('qcBrix')?.value;
    const moistRaw = document.getElementById('qcMoisturePct')?.value;

    const pill = document.getElementById('dispAutoGradePill');
    const reasonEl = document.getElementById('dispAutoGradeReason');

    if ((defectRaw === '' || defectRaw == null) && (brixRaw === '' || brixRaw == null) && (moistRaw === '' || moistRaw == null)) {
        ProductionState.autoGradeSuggestion = null;
        if (pill) {
            pill.textContent = 'Awaiting QC Reading';
            pill.className = 'prd-pill';
        }
        if (reasonEl) reasonEl.textContent = 'Enter Defect %, Brix, or Moisture to trigger auto-grading.';
        return;
    }

    const defect = defectRaw !== '' ? Number(defectRaw) : 0;
    const brix = brixRaw !== '' ? Number(brixRaw) : null;
    const moisture = moistRaw !== '' ? Number(moistRaw) : null;

    let res;
    if (defect > 15 || (brix !== null && brix < 8)) {
        res = { grade: 'Reject / Scrap', code: 'REJECT', reason: 'Defect % > 15% or Brix below 8.0° minimum.', cls: 'is-scrap' };
    } else if (defect <= 3 && (brix === null || brix >= 14) && (moisture === null || moisture <= 82)) {
        res = { grade: 'Grade A (Export)', code: 'GRADE_A', reason: 'Defect ≤ 3%, high Brix (≥ 14°), optimal moisture.', cls: 'is-completed' };
    } else if (defect <= 8 && (brix === null || brix >= 11)) {
        res = { grade: 'Grade B (Local)', code: 'GRADE_B', reason: 'Defect ≤ 8%, standard Brix (≥ 11°).', cls: 'is-planned' };
    } else {
        res = { grade: 'Grade C (Processing)', code: 'GRADE_C', reason: 'Cosmetic tolerance suited for puree or processing.', cls: 'is-hold' };
    }

    ProductionState.autoGradeSuggestion = res;
    if (pill) {
        pill.textContent = res.grade;
        pill.className = `prd-pill ${res.cls}`;
    }
    if (reasonEl) reasonEl.textContent = res.reason;
};

window.applyAutoGradeToPrimary = function applyAutoGradeToPrimary() {
    evaluateAutoGrade();
    if (!ProductionState.autoGradeSuggestion) {
        showToast('Enter QC parameters (Defect %, Brix, or Moisture) first.', 'warning');
        return;
    }
    const primary = ProductionState.outputs.find((o) => o.output_type === 'PRIMARY' || o.output_type === 'QUALITY_GRADE');
    if (!primary) {
        showToast('No primary or quality grade output row found.', 'warning');
        return;
    }
    primary.grade_label = ProductionState.autoGradeSuggestion.grade;
    if (ProductionState.autoGradeSuggestion.code === 'REJECT') {
        primary.output_type = 'SCRAP';
        primary.disposition = 'WASTE_DISPOSAL';
    }
    renderOutputRows();
    recalculateProductionAccounting();
    showToast(`Applied ${ProductionState.autoGradeSuggestion.grade} to primary output.`, 'success');
};

window.recalculateProductionAccounting = function recalculateProductionAccounting() {
    let rawTotal = 0;
    ProductionState.components.forEach((c) => {
        recomputeComponentPricing(c);
        rawTotal += Number(c.line_cost || 0);
    });
    rawTotal = round2(rawTotal);

    const labor = Number(document.getElementById('prdLaborCostOverride')?.value || 0);
    const overhead = Number(document.getElementById('prdOverheadCostOverride')?.value || 0);

    let byProdCredit = 0;
    let disposalCost = 0;
    let primaryAndGradeMass = 0;
    let coProdMass = 0;
    let byProdMass = 0;
    let scrapMass = 0;

    ProductionState.outputs.forEach((o) => {
        const q = Number(o.output_quantity || 0);
        if (o.output_type === 'BY_PRODUCT' && ['INVENTORY', 'RECYCLE', 'QC_HOLD'].includes(o.disposition)) {
            byProdCredit += round2(q * Number(o.salvage_unit_value || 0));
            byProdMass += q;
        } else if (o.output_type === 'SCRAP') {
            scrapMass += q;
        } else if (o.output_type === 'CO_PRODUCT') {
            coProdMass += q;
        } else {
            primaryAndGradeMass += q;
        }

        if (o.disposition === 'WASTE_DISPOSAL') {
            disposalCost += Number(o.disposal_cost || 0);
        }
    });

    const netBatchCost = round2(Math.max(0, rawTotal + labor + overhead + disposalCost - byProdCredit));

    const allocatable = ProductionState.outputs.filter((o) => !['BY_PRODUCT', 'SCRAP'].includes(o.output_type) && Number(o.output_quantity) > 0);
    const method = ProductionState.allocationMethod;

    ProductionState.outputs.forEach((o) => {
        if (o.output_type === 'BY_PRODUCT') {
            o.unit_cost = Number(o.salvage_unit_value || 0);
            o.allocated_total_cost = round2(Number(o.output_quantity || 0) * o.unit_cost);
        } else {
            o.unit_cost = 0;
            o.allocated_total_cost = 0;
        }
    });

    if (allocatable.length > 0 && netBatchCost > 0) {
        if (method === 'SHARED_GRADE') {
            const totalUnits = allocatable.reduce((s, o) => s + Number(o.output_quantity || 0), 0);
            const sharedUnit = totalUnits > 0 ? round4(netBatchCost / totalUnits) : 0;
            allocatable.forEach((o) => {
                o.unit_cost = sharedUnit;
                o.allocated_total_cost = round2(Number(o.output_quantity) * sharedUnit);
            });
        } else if (method === 'NRV') {
            const weights = allocatable.map((o) => Math.max(0.01, Number(o.selling_price || 1)) * Number(o.output_quantity || 0));
            const sumW = weights.reduce((s, w) => s + w, 0) || 1;
            allocatable.forEach((o, i) => {
                const share = weights[i] / sumW;
                o.allocated_total_cost = round2(netBatchCost * share);
                o.unit_cost = Number(o.output_quantity) > 0 ? round4(o.allocated_total_cost / Number(o.output_quantity)) : 0;
            });
        } else if (method === 'FIXED_PCT') {
            const pctSum = allocatable.reduce((s, o) => s + Math.max(0, Number(o.cost_allocation_pct || 0)), 0);
            allocatable.forEach((o) => {
                const share = pctSum > 0 ? (Math.max(0, Number(o.cost_allocation_pct || 0)) / pctSum) : (1 / allocatable.length);
                o.allocated_total_cost = round2(netBatchCost * share);
                o.unit_cost = Number(o.output_quantity) > 0 ? round4(o.allocated_total_cost / Number(o.output_quantity)) : 0;
            });
        } else {
            const totalQty = allocatable.reduce((s, o) => s + Number(o.output_quantity || 0), 0) || 1;
            allocatable.forEach((o) => {
                const share = Number(o.output_quantity) / totalQty;
                o.allocated_total_cost = round2(netBatchCost * share);
                o.unit_cost = Number(o.output_quantity) > 0 ? round4(o.allocated_total_cost / Number(o.output_quantity)) : 0;
            });
        }
    }

    ProductionState.outputs.forEach((o) => {
        const cell = document.querySelector(`tr[data-out-uid="${o.uid}"] .prd-out-cost-cell`);
        if (cell) {
            cell.innerHTML = `<div class="prd-readonly-cost"><span style="font-weight:700;color:#0f172a;font-size:12px;">₱${fmtMoney(o.unit_cost)}</span><span style="font-size:10px;color:#64748b;">Tot ₱${fmtMoney(o.allocated_total_cost)}</span></div>`;
        }
    });

    const planned = Math.max(0.01, Number(ProductionState.plannedQty || 1));
    const reportedMain = primaryAndGradeMass > 0 ? primaryAndGradeMass : (primaryAndGradeMass + coProdMass);
    const yieldPct = round2((reportedMain / planned) * 100);
    setText('dispYieldEfficiency', `${yieldPct.toFixed(1)}% Yield`);

    setText('dispTotalRawCost', `₱${fmtMoney(rawTotal)}`);
    setText('dispLaborOverheadCost', `₱${fmtMoney(labor + overhead + disposalCost)}`);
    setText('dispByproductCredit', `-₱${fmtMoney(byProdCredit)}`);
    setText('dispNetBatchCost', `₱${fmtMoney(netBatchCost)}`);

    const totalMass = primaryAndGradeMass + coProdMass + byProdMass + scrapMass;
    setText('dispMassSummary', `${fmtNum(totalMass)} total output`);
    const bar = document.getElementById('dispMassBarTrack');
    if (bar) {
        if (totalMass <= 0) {
            bar.innerHTML = '<div style="width:100%;background:#e2e8f0;"></div>';
        } else {
            const pPct = (primaryAndGradeMass / totalMass) * 100;
            const cPct = (coProdMass / totalMass) * 100;
            const bPct = (byProdMass / totalMass) * 100;
            const sPct = (scrapMass / totalMass) * 100;
            bar.innerHTML = `
                <div style="width:${pPct}%;background:#7c3aed" title="Primary/Grade: ${pPct.toFixed(1)}%"></div>
                <div style="width:${cPct}%;background:#3b82f6" title="Co-Product: ${cPct.toFixed(1)}%"></div>
                <div style="width:${bPct}%;background:#10b981" title="By-Product: ${bPct.toFixed(1)}%"></div>
                <div style="width:${sPct}%;background:#ef4444" title="Scrap/Loss: ${sPct.toFixed(1)}%"></div>
            `;
        }
    }

    const perOutList = document.getElementById('dispPerOutputCostList');
    if (perOutList) {
        perOutList.innerHTML = ProductionState.outputs.map((o) => `
            <div style="display:flex;justify-content:space-between;align-items:center;padding:5px 0;border-bottom:1px solid #f1f5f9;font-size:11.5px;">
                <div style="min-width:0;flex:1;">
                    <div style="font-weight:700;color:#1e293b;" class="prd-truncate">${esc(o.grade_label || o.item_name)}</div>
                    <div style="font-size:10px;color:#64748b;">${esc(o.output_type)} &bull; ${fmtNum(o.output_quantity)} ${esc(o.uom)}</div>
                </div>
                <div style="font-family:ui-monospace,monospace;font-weight:700;color:#0f172a;flex-shrink:0;">₱${fmtMoney(o.unit_cost)}/${esc(o.uom)}</div>
            </div>
        `).join('');
    }
};

// =========================================================================
// CREATE / EXECUTE PRODUCTION BATCH
// =========================================================================
window.resetBuilderForm = function resetBuilderForm() {
    ProductionState.selectedBom = null;
    ProductionState.components = [];
    ProductionState.outputs = [];
    ProductionState.autoGradeSuggestion = null;
    const lbl = document.getElementById('prdBomPickerLabel');
    if (lbl) {
        lbl.textContent = 'Select BOM recipe...';
        lbl.classList.add('is-placeholder');
    }
    const hiddenId = document.getElementById('prdSelectedBomId');
    if (hiddenId) hiddenId.value = '';
    const strip = document.getElementById('prdBomSummaryStrip');
    if (strip) strip.hidden = true;
    const override = document.getElementById('prdAllowShortageOverride');
    if (override) override.checked = false;
    renderComponentRows();
    renderOutputRows();
    recalculateProductionAccounting();
};

window.submitProductionBatch = async function submitProductionBatch() {
    if (!ProductionState.selectedBom) {
        showToast('Please select a Bill of Materials recipe first.', 'warning');
        return;
    }
    if (ProductionState.outputs.length === 0) {
        showToast('Add at least one production output row.', 'warning');
        return;
    }

    const btn = document.getElementById('btnProduceBatch');
    const btnTxt = document.getElementById('btnProduceBatchText');
    const targetStatus = document.getElementById('prdTargetStatus')?.value || 'COMPLETED';
    const allowShortage = Boolean(document.getElementById('prdAllowShortageOverride')?.checked);

    const payload = {
        bill_of_materials_id: Number(ProductionState.selectedBom.id),
        planned_quantity: Number(document.getElementById('prdPlannedQty')?.value || ProductionState.plannedQty || 1),
        target_status: targetStatus,
        qc_hold_required: targetStatus === 'QC_HOLD',
        allocation_method: ProductionState.allocationMethod,
        execution_mode: document.getElementById('prdExecutionMode')?.value || 'BACKFLUSH',
        kitchen_station: document.getElementById('prdKitchenStation')?.value || 'Central Commissary - Line 1',
        work_center: document.getElementById('prdKitchenStation')?.value || 'Central Commissary - Line 1',
        production_date: document.getElementById('prdProductionDate')?.value || new Date().toISOString().split('T')[0],
        expiry_date: document.getElementById('prdExpiryDate')?.value || null,
        destination_location_id: document.getElementById('prdDestinationLocation')?.value || null,
        subcontractor_vendor_id: document.getElementById('prdSubcontractorId')?.value || null,
        downtime_minutes: Number(document.getElementById('prdDowntimeMinutes')?.value || 0),
        downtime_reason: document.getElementById('prdDowntimeReason')?.value || null,
        produced_by: document.getElementById('prdProducedBy')?.value?.trim() || 'Lead Operator',
        verified_by: document.getElementById('prdVerifiedBy')?.value?.trim() || null,
        labor_cost: Number(document.getElementById('prdLaborCostOverride')?.value || 0),
        overhead_cost: Number(document.getElementById('prdOverheadCostOverride')?.value || 0),
        quality_notes: document.getElementById('prdQualityNotes')?.value || null,
        proceed_with_shortage: allowShortage,
        qc_metrics: {
            defect_pct: document.getElementById('qcDefectPct')?.value || null,
            brix: document.getElementById('qcBrix')?.value || null,
            moisture_pct: document.getElementById('qcMoisturePct')?.value || null,
        },
        components: ProductionState.components.map((c) => ({
            raw_item_id: Number(c.raw_item_id),
            uom: c.uom,
            bom_standard_qty: Number(c.bom_standard_qty || 0),
            required_qty: Number(c.required_qty || 0),
            actual_consumed_qty: Number(c.actual_consumed_qty || 0),
            source_lot_number: c.source_lot_number || null,
            variant_sku: c.variant_sku || null,
            variant_name: c.variant_name || null,
            variant_group: c.variant_group || null,
            is_substitute: Boolean(c.is_substitute),
            notes: c.notes || null,
        })),
        outputs: ProductionState.outputs.map((o) => ({
            output_type: o.output_type,
            output_item_id: o.output_item_id ? Number(o.output_item_id) : null,
            grade_label: o.grade_label || null,
            uom: o.uom,
            expected_quantity: Number(o.expected_quantity || o.output_quantity || 0),
            output_quantity: Number(o.output_quantity || 0),
            cost_allocation_pct: Number(o.cost_allocation_pct || 0),
            salvage_unit_value: Number(o.salvage_unit_value || 0),
            disposal_cost: Number(o.disposal_cost || 0),
            disposition: o.disposition || 'INVENTORY',
            scrap_reason_code: o.scrap_reason_code || null,
            catch_weight_kg: o.catch_weight_kg !== '' && o.catch_weight_kg != null ? Number(o.catch_weight_kg) : null,
        })),
    };

    try {
        if (btn) btn.disabled = true;
        if (btnTxt) btnTxt.textContent = 'Posting Work Order...';

        const res = await fetch(window.ProductionConfig.routes.createProductionBatch, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': window.ProductionConfig.csrfToken,
            },
            credentials: 'same-origin',
            body: JSON.stringify(payload),
        });

        const json = await res.json();
        if (res.status === 422 && json.has_shortage) {
            const box = document.getElementById('prdAllowShortageOverride');
            if (box) box.focus();
            showToast(json.message || 'Stock shortage detected. Enable shortage override if permitted.', 'error');
            return;
        }
        if (!res.ok) {
            throw new Error(json.message || 'Failed to save work order batch.');
        }

        await fetchLiveProductionData(true);
        showToast(json.message || 'Work Order recorded.', 'success');
        switchPrdWorkspace('runs');
    } catch (err) {
        showToast(err.message || 'Execution error', 'error');
    } finally {
        if (btn) btn.disabled = false;
        if (btnTxt) btnTxt.textContent = 'Post Manufacturing Batch';
    }
};

// =========================================================================
// WORK ORDERS REGISTER, LIFECYCLE TRANSITIONS & TICKET MODAL
// =========================================================================
function updateHeaderBadgesAndKpis() {
    const orders = ProductionState.orders;
    const stats = ProductionState.stats || {};
    const analytics = ProductionState.analytics || {};

    setText('badgeOrderCount', String(orders.length));
    const qcHoldCount = Number(stats.qcHoldCount ?? analytics.qc_hold_count ?? orders.filter((o) => o.status === 'QC_HOLD').length);
    const qcBadge = document.getElementById('badgeQcHoldCount');
    if (qcBadge) {
        qcBadge.textContent = `${qcHoldCount} Hold`;
        qcBadge.style.display = qcHoldCount > 0 ? '' : 'none';
    }

    setText('kpiCompletedRuns', String(stats.completedBatches ?? analytics.completed_count ?? 0));
    setText('kpiYieldEff', `${Number(stats.avgYieldEfficiency ?? 100).toFixed(1)}%`);
    setText('kpiQcHold', String(qcHoldCount));
    setText('kpiNetValuation', `₱${fmtMoney(stats.totalProductionValuation ?? 0)}`);
}

window.filterOrdersByStatus = function filterOrdersByStatus(status) {
    ProductionState.statusFilter = status;
    const sel = document.getElementById('prdStatusFilter');
    if (sel) sel.value = status;
    renderProductionOrders();
};

window.renderProductionOrders = function renderProductionOrders() {
    const tbody = document.getElementById('prdOrdersTbody');
    if (!tbody) return;

    const q = (document.getElementById('prdSearchInput')?.value || '').trim().toLowerCase();
    const selFilter = document.getElementById('prdStatusFilter')?.value || ProductionState.statusFilter || 'ALL';
    ProductionState.statusFilter = selFilter;

    const filtered = ProductionState.orders.filter((o) => {
        if (selFilter !== 'ALL' && o.status !== selFilter) return false;
        if (!q) return true;
        return (
            (o.production_number || '').toLowerCase().includes(q) ||
            (o.batch_lot_number || '').toLowerCase().includes(q) ||
            (o.item_name || '').toLowerCase().includes(q) ||
            (o.sku || '').toLowerCase().includes(q)
        );
    });

    if (filtered.length === 0) {
        tbody.innerHTML = `
            <tr>
                <td colspan="10" style="padding: 36px; text-align: center; color: #64748b;">
                    No production runs match your filter. Click <strong>New Batch Run</strong> to create one.
                </td>
            </tr>
        `;
        return;
    }

    tbody.innerHTML = filtered.map((o) => {
        const isExpanded = ProductionState.expandedOrderIds.has(Number(o.id));
        const outs = Array.isArray(o.outputs) ? o.outputs : [];
        const comps = Array.isArray(o.items) ? o.items : (Array.isArray(o.components) ? o.components : []);
        const eff = Number(o.yield_efficiency_percent ?? o.efficiency_percent ?? 100);
        const effColor = eff >= 95 ? '#047857' : (eff >= 85 ? '#b45309' : '#dc2626');
        const scrapQty = Number(o.scrap_quantity || 0);

        const statusBadge = renderStatusPill(o.status);
        const qcBadge = o.qc_status === 'PENDING'
            ? `<span class="prd-pill is-hold" style="margin-top:3px;">QC Hold</span>`
            : (o.qc_status ? `<span class="prd-pill is-completed" style="margin-top:3px;">QC ${esc(o.qc_status)}</span>` : '');

        const actionBtns = buildOrderActionButtons(o);

        const mainRow = `
            <tr style="cursor:pointer;" onclick="toggleOrderExpand(${Number(o.id)})">
                <td style="text-align:center;color:#64748b;">
                    <i class="ph ph-caret-${isExpanded ? 'down' : 'right'}" aria-hidden="true"></i>
                </td>
                <td>
                    <div style="font-family:ui-monospace,monospace;font-weight:700;color:#0f172a;font-size:12px;">${esc(o.production_number)}</div>
                    <div style="font-size:11px;font-family:ui-monospace,monospace;color:#7c3aed;">${esc(o.batch_lot_number || '—')}</div>
                    <div style="font-size:10px;color:#64748b;">${esc(o.production_date || '')}</div>
                </td>
                <td>
                    <div style="font-weight:700;color:#0f172a;font-size:12.5px;">${esc(o.item_name)}</div>
                    <div style="font-size:11px;color:#64748b;">${esc(o.sku)} &bull; ${outs.length} output(s), ${comps.length} input(s)</div>
                </td>
                <td>
                    <div style="font-size:12px;font-weight:600;color:#334155;">${esc(o.work_center || o.kitchen_station || 'Main Line')}</div>
                    <div style="font-size:10.5px;color:#64748b;">Alloc: ${esc(o.allocation_method || 'FIXED_PCT')}</div>
                </td>
                <td class="prd-num" style="font-family:ui-monospace,monospace;font-weight:600;">${fmtNum(o.planned_quantity)}</td>
                <td class="prd-num" style="font-family:ui-monospace,monospace;">
                    <div style="font-weight:700;color:#0f172a;">${fmtNum(o.actual_quantity)}</div>
                    ${scrapQty > 0 ? `<div style="font-size:10px;color:#dc2626;">Scrap: ${fmtNum(scrapQty)}</div>` : ''}
                </td>
                <td style="text-align:center;font-family:ui-monospace,monospace;font-weight:700;color:${effColor};">${eff.toFixed(1)}%</td>
                <td class="prd-num" style="font-family:ui-monospace,monospace;">
                    <div style="font-weight:700;color:#0f172a;">₱${fmtMoney(o.net_production_cost ?? o.total_production_cost)}</div>
                    <div style="font-size:10px;color:#047857;">Credit: -₱${fmtMoney(o.byproduct_credit_total || 0)}</div>
                </td>
                <td>
                    <div style="display:flex;flex-direction:column;align-items:flex-start;">
                        ${statusBadge}${qcBadge}
                    </div>
                </td>
                <td style="text-align:right;" onclick="event.stopPropagation()">
                    <div style="display:inline-flex;align-items:center;gap:4px;">${actionBtns}</div>
                </td>
            </tr>
        `;

        if (!isExpanded) return mainRow;

        const detailRow = `
            <tr style="background:#f8fafc;">
                <td colspan="10" style="padding:14px;">
                    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:12px;">
                        <div style="background:#ffffff;border:1px solid #e2e8f0;border-radius:10px;padding:12px;">
                            <div style="font-size:11px;font-weight:700;text-transform:uppercase;color:#64748b;margin-bottom:8px;">Issued Components &amp; Variants</div>
                            <div style="display:flex;flex-direction:column;gap:6px;font-size:12px;">
                                ${comps.map((c) => `
                                    <div style="display:flex;justify-content:space-between;border-bottom:1px solid #f1f5f9;padding-bottom:4px;">
                                        <div>
                                            <strong>${esc(c.item_name)}</strong>
                                            ${c.variant_name ? `<span class="prd-variant-badge" style="margin-left:4px;">${esc(c.variant_name)}</span>` : ''}
                                            <div style="font-size:10px;font-family:ui-monospace,monospace;color:#64748b;">${esc(c.variant_sku || c.sku)} &bull; Lot: ${esc(c.source_lot_number || 'N/A')}</div>
                                        </div>
                                        <div style="text-align:right;font-family:ui-monospace,monospace;">
                                            <div>${fmtNum(c.actual_consumed_qty)} ${esc(c.uom)} (Var: ${fmtNum(c.variance_qty || 0)})</div>
                                            <div style="font-size:10px;color:#64748b;">₱${fmtMoney(c.total_cost)}</div>
                                        </div>
                                    </div>
                                `).join('')}
                            </div>
                        </div>
                        <div style="background:#ffffff;border:1px solid #e2e8f0;border-radius:10px;padding:12px;">
                            <div style="font-size:11px;font-weight:700;text-transform:uppercase;color:#64748b;margin-bottom:8px;">Outputs, Quality Grades &amp; Scrap</div>
                            <div style="display:flex;flex-direction:column;gap:6px;font-size:12px;">
                                ${outs.map((out) => `
                                    <div style="display:flex;justify-content:space-between;border-bottom:1px solid #f1f5f9;padding-bottom:4px;">
                                        <div>
                                            <strong>${esc(out.item_name)}</strong>
                                            ${out.grade_label ? `<span class="prd-pill is-grade" style="margin-left:4px;">${esc(out.grade_label)}</span>` : ''}
                                            <div style="font-size:10px;color:#64748b;">${esc(out.output_type)} &bull; ${esc(out.disposition)} &bull; Lot: ${esc(out.produced_lot_number || '—')}</div>
                                        </div>
                                        <div style="text-align:right;font-family:ui-monospace,monospace;">
                                            <div style="font-weight:700;">${fmtNum(out.output_quantity)} ${esc(out.base_uom_code)}</div>
                                            <div style="font-size:10px;color:#64748b;">₱${fmtMoney(out.output_unit_cost)}/unit &bull; ₱${fmtMoney(out.allocated_total_cost)}</div>
                                        </div>
                                    </div>
                                `).join('')}
                            </div>
                        </div>
                    </div>
                </td>
            </tr>
        `;
        return mainRow + detailRow;
    }).join('');
};

function renderStatusPill(status) {
    const map = {
        COMPLETED: { cls: 'is-completed', label: 'Completed' },
        QC_HOLD: { cls: 'is-hold', label: 'QC Hold' },
        IN_PROGRESS: { cls: 'is-progress', label: 'In Progress' },
        PLANNED: { cls: 'is-planned', label: 'Planned' },
        CANCELLED: { cls: 'is-cancelled', label: 'Cancelled' },
    };
    const info = map[status] || { cls: 'is-planned', label: status };
    return `<span class="prd-pill ${info.cls}">${info.label}</span>`;
}

function buildOrderActionButtons(o) {
    const btns = [];
    if (o.status === 'PLANNED') {
        btns.push(`<button type="button" onclick="transitionOrder(${o.id}, 'START')" class="prd-chip-btn prd-chip-btn-secondary is-sm" title="Start Shop Floor Run"><i class="ph ph-play"></i></button>`);
        btns.push(`<button type="button" onclick="transitionOrder(${o.id}, 'COMPLETE')" class="prd-chip-btn prd-chip-btn-secondary is-sm" title="Complete &amp; Post"><i class="ph ph-check"></i></button>`);
    } else if (o.status === 'IN_PROGRESS') {
        btns.push(`<button type="button" onclick="transitionOrder(${o.id}, 'COMPLETE')" class="prd-chip-btn prd-chip-btn-secondary is-sm" title="Complete &amp; Post"><i class="ph ph-check"></i></button>`);
    } else if (o.status === 'QC_HOLD') {
        btns.push(`<button type="button" onclick="openQcReleaseModal(${o.id})" class="prd-chip-btn prd-chip-btn-secondary is-sm" style="color:#b45309;" title="Inspect &amp; Release QC Hold"><i class="ph ph-flask"></i></button>`);
    }
    btns.push(`<button type="button" onclick="openOrderTicketModal(${o.id})" class="prd-chip-btn prd-chip-btn-secondary is-sm" title="View Multi-Output Batch Ticket"><i class="ph ph-receipt"></i></button>`);
    if (o.status !== 'CANCELLED') {
        btns.push(`<button type="button" onclick="transitionOrder(${o.id}, 'CANCEL')" class="prd-chip-btn prd-chip-btn-secondary is-sm" style="color:#dc2626;" title="Cancel &amp; Reverse Stock"><i class="ph ph-prohibit"></i></button>`);
    }
    return btns.join('');
}

window.toggleOrderExpand = function toggleOrderExpand(id) {
    if (ProductionState.expandedOrderIds.has(id)) {
        ProductionState.expandedOrderIds.delete(id);
    } else {
        ProductionState.expandedOrderIds.add(id);
    }
    renderProductionOrders();
};

window.transitionOrder = async function transitionOrder(orderId, action, extraPayload = {}) {
    if (action === 'CANCEL' && !confirm('Cancel this work order and reverse any posted stock movements?')) {
        return;
    }
    try {
        const base = window.ProductionConfig.routes.transitionBase;
        const res = await fetch(`${base}/${orderId}/transition`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': window.ProductionConfig.csrfToken,
            },
            credentials: 'same-origin',
            body: JSON.stringify({ action, ...extraPayload }),
        });
        const json = await res.json();
        if (!res.ok) throw new Error(json.message || `Action ${action} failed`);
        await fetchLiveProductionData(true);
        showToast(json.message || `Work order ${action} completed.`, 'success');
    } catch (err) {
        showToast(err.message || 'Transition error', 'error');
    }
};

window.openOrderTicketModal = function openOrderTicketModal(orderId) {
    const o = ProductionState.orders.find((x) => Number(x.id) === Number(orderId));
    if (!o) return;
    setText('modalTicketTitle', `${o.item_name} — Batch Ticket`);
    setText('modalTicketBatchNo', `${o.production_number} | Lot: ${o.batch_lot_number || 'N/A'}`);

    const comps = Array.isArray(o.items) ? o.items : (Array.isArray(o.components) ? o.components : []);
    const outs = Array.isArray(o.outputs) ? o.outputs : [];
    const body = document.getElementById('modalTicketBody');
    if (body) {
        body.innerHTML = `
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px;background:#f8fafc;padding:10px 12px;border-radius:10px;border:1px solid #e2e8f0;font-size:12px;">
                <div><div style="color:#64748b;font-size:11px;">Status</div><div style="font-weight:700;">${esc(o.status)}</div></div>
                <div><div style="color:#64748b;font-size:11px;">Yield</div><div style="font-weight:700;font-family:ui-monospace,monospace;">${fmtNum(o.actual_quantity)} / ${fmtNum(o.planned_quantity)} (${Number(o.yield_efficiency_percent ?? o.efficiency_percent ?? 100).toFixed(1)}%)</div></div>
                <div><div style="color:#64748b;font-size:11px;">By-Product Credit</div><div style="font-weight:700;font-family:ui-monospace,monospace;color:#047857;">-₱${fmtMoney(o.byproduct_credit_total || 0)}</div></div>
                <div><div style="color:#64748b;font-size:11px;">Net Batch Cost</div><div style="font-weight:700;font-family:ui-monospace,monospace;color:#7c3aed;">₱${fmtMoney(o.net_production_cost ?? o.total_production_cost)}</div></div>
            </div>
            <div>
                <h4 style="font-size:11.5px;font-weight:700;text-transform:uppercase;color:#64748b;margin:0 0 6px;">Issued Materials (${comps.length})</h4>
                <div style="border:1px solid #e2e8f0;border-radius:10px;font-size:12px;">
                    ${comps.map((c) => `
                        <div style="display:flex;justify-content:space-between;padding:8px 10px;border-bottom:1px solid #f1f5f9;">
                            <div><strong>${esc(c.item_name)}</strong> ${c.variant_name ? `(${esc(c.variant_name)})` : ''} <span style="color:#64748b;font-family:ui-monospace,monospace;">Lot: ${esc(c.source_lot_number || 'N/A')}</span></div>
                            <div style="font-family:ui-monospace,monospace;">${fmtNum(c.actual_consumed_qty)} ${esc(c.uom)} &bull; ₱${fmtMoney(c.total_cost)}</div>
                        </div>
                    `).join('')}
                </div>
            </div>
            <div>
                <h4 style="font-size:11.5px;font-weight:700;text-transform:uppercase;color:#64748b;margin:0 0 6px;">Outputs &amp; Grades (${outs.length})</h4>
                <div style="border:1px solid #e2e8f0;border-radius:10px;font-size:12px;">
                    ${outs.map((out) => `
                        <div style="display:flex;justify-content:space-between;padding:8px 10px;border-bottom:1px solid #f1f5f9;">
                            <div><strong>${esc(out.item_name)}</strong> [${esc(out.output_type)}] ${out.grade_label ? `— ${esc(out.grade_label)}` : ''}</div>
                            <div style="font-family:ui-monospace,monospace;">${fmtNum(out.output_quantity)} ${esc(out.base_uom_code)} &bull; ₱${fmtMoney(out.output_unit_cost)}/unit</div>
                        </div>
                    `).join('')}
                </div>
            </div>
        `;
    }
    const modal = document.getElementById('prdTicketModal');
    if (modal) modal.classList.add('open');
};

window.closePrdTicketModal = function closePrdTicketModal() {
    closePrdModal('prdTicketModal');
};

window.closePrdModal = function closePrdModal(id) {
    const el = document.getElementById(id);
    if (el) el.classList.remove('open');
};

// =========================================================================
// QC HOLD RELEASE & RE-GRADING QUEUES
// =========================================================================
function renderQcHoldQueues() {
    const qcTbody = document.getElementById('prdQcHoldTbody');
    const rgTbody = document.getElementById('prdRegradeTbody');

    if (qcTbody) {
        const holds = ProductionState.orders.filter((o) => o.status === 'QC_HOLD');
        if (holds.length === 0) {
            qcTbody.innerHTML = `<tr><td colspan="6" style="padding:28px;text-align:center;color:#64748b;">No batches currently quarantined in QC Hold.</td></tr>`;
        } else {
            qcTbody.innerHTML = holds.map((o) => `
                <tr>
                    <td style="font-family:ui-monospace,monospace;font-weight:700;font-size:12px;">${esc(o.production_number)}</td>
                    <td style="font-size:12px;font-weight:600;">${esc(o.item_name)}</td>
                    <td style="font-family:ui-monospace,monospace;font-size:12px;color:#7c3aed;">${esc(o.batch_lot_number || '—')}</td>
                    <td class="prd-num" style="font-family:ui-monospace,monospace;font-weight:700;">${fmtNum(o.actual_quantity)}</td>
                    <td><span class="prd-pill is-hold">${esc(o.qc_status || 'PENDING')}</span></td>
                    <td style="text-align:right;">
                        <button type="button" onclick="openQcReleaseModal(${o.id})" class="prd-chip-btn prd-chip-btn-primary is-sm">
                            <i class="ph ph-flask" aria-hidden="true"></i>
                            <span>Inspect &amp; Release</span>
                        </button>
                    </td>
                </tr>
            `).join('');
        }
    }

    if (rgTbody) {
        const rows = [];
        ProductionState.orders.filter((o) => o.status === 'COMPLETED').forEach((o) => {
            (o.outputs || []).forEach((out) => {
                if (out.output_type !== 'SCRAP' && Number(out.output_quantity) > 0) {
                    rows.push({ order: o, out });
                }
            });
        });

        if (rows.length === 0) {
            rgTbody.innerHTML = `<tr><td colspan="7" style="padding:28px;text-align:center;color:#64748b;">No completed output lots available for re-grading.</td></tr>`;
        } else {
            rgTbody.innerHTML = rows.slice(0, 40).map(({ order, out }) => `
                <tr>
                    <td style="font-family:ui-monospace,monospace;font-size:12px;">${esc(order.production_number)}</td>
                    <td style="font-size:12px;font-weight:600;">${esc(out.item_name)} <span style="color:#64748b;">(${esc(out.sku)})</span></td>
                    <td style="font-family:ui-monospace,monospace;font-size:12px;color:#7c3aed;">${esc(out.produced_lot_number || order.batch_lot_number || '—')}</td>
                    <td><span class="prd-pill is-grade">${esc(out.grade_label || out.output_type)}</span></td>
                    <td class="prd-num" style="font-family:ui-monospace,monospace;font-weight:700;">${fmtNum(out.output_quantity)} ${esc(out.base_uom_code)}</td>
                    <td class="prd-num" style="font-family:ui-monospace,monospace;">₱${fmtMoney(out.output_unit_cost)}</td>
                    <td style="text-align:right;">
                        <button type="button" onclick="openRegradeModal(${order.id}, '${esc(out.work_order_output_id)}')" class="prd-chip-btn prd-chip-btn-secondary is-sm">
                            <i class="ph ph-arrows-down-up" aria-hidden="true"></i>
                            <span>Re-Grade</span>
                        </button>
                    </td>
                </tr>
            `).join('');
        }
    }
}

window.openQcReleaseModal = function openQcReleaseModal(orderId) {
    const o = ProductionState.orders.find((x) => Number(x.id) === Number(orderId));
    if (!o) return;
    document.getElementById('qcReleaseOrderId').value = o.id;
    document.getElementById('qcRelDefect').value = o.qc_metrics?.defect_pct ?? 2.0;
    document.getElementById('qcRelBrix').value = o.qc_metrics?.brix ?? 14.5;
    document.getElementById('qcRelMoisture').value = o.qc_metrics?.moisture_pct ?? 80.0;
    document.getElementById('qcRelVerifiedBy').value = o.verified_by || document.getElementById('qcRelVerifiedBy').value || 'QA Inspector';
    document.getElementById('qcRelNotes').value = o.quality_notes || '';
    document.getElementById('prdQcReleaseModal')?.classList.add('open');
};

window.submitQcRelease = async function submitQcRelease(e) {
    if (e) e.preventDefault();
    const orderId = Number(document.getElementById('qcReleaseOrderId').value);
    await window.transitionOrder(orderId, 'RELEASE_QC', {
        verified_by: document.getElementById('qcRelVerifiedBy')?.value || null,
        quality_notes: document.getElementById('qcRelNotes')?.value || null,
        qc_metrics: {
            defect_pct: document.getElementById('qcRelDefect')?.value || null,
            brix: document.getElementById('qcRelBrix')?.value || null,
            moisture_pct: document.getElementById('qcRelMoisture')?.value || null,
        },
    });
    closePrdModal('prdQcReleaseModal');
};

window.openRegradeModal = function openRegradeModal(orderId, outputId) {
    const o = ProductionState.orders.find((x) => Number(x.id) === Number(orderId));
    const out = (o?.outputs || []).find((x) => String(x.work_order_output_id) === String(outputId));
    if (!o || !out) return;

    document.getElementById('regradeOrderId').value = o.id;
    document.getElementById('regradeSourceOutputId').value = out.work_order_output_id;
    setText('regradeSourceSummary', `${out.item_name} | Lot ${out.produced_lot_number || o.batch_lot_number} | Avail: ${fmtNum(out.output_quantity)} ${out.base_uom_code} | Cost: ₱${fmtMoney(out.output_unit_cost)}`);

    const qtyEl = document.getElementById('regradeQty');
    qtyEl.value = out.output_quantity;
    qtyEl.max = out.output_quantity;
    document.getElementById('regradeGradeLabel').value = 'Grade B (Local)';
    document.getElementById('regradeUnitCost').value = Number(out.output_unit_cost || 0).toFixed(2);

    const tgtSel = document.getElementById('regradeTargetItemId');
    if (tgtSel) {
        tgtSel.innerHTML = ProductionState.products.map((p) =>
            `<option value="${p.id}" ${Number(p.id) === Number(out.output_item_id) ? 'selected' : ''}>${esc(p.name)} (${esc(p.sku)})</option>`
        ).join('');
    }
    document.getElementById('prdRegradeModal')?.classList.add('open');
};

window.submitRegradeOutput = async function submitRegradeOutput(e) {
    if (e) e.preventDefault();
    const orderId = Number(document.getElementById('regradeOrderId').value);
    await window.transitionOrder(orderId, 'REGRADE_OUTPUT', {
        source_output_id: document.getElementById('regradeSourceOutputId').value,
        regrade_quantity: Number(document.getElementById('regradeQty').value || 0),
        target_grade_label: document.getElementById('regradeGradeLabel').value,
        target_item_id: Number(document.getElementById('regradeTargetItemId').value || 0),
        target_unit_cost: Number(document.getElementById('regradeUnitCost').value || 0),
    });
    closePrdModal('prdRegradeModal');
};

// =========================================================================
// ANALYTICS & BIDIRECTIONAL LOT TRACEABILITY
// =========================================================================
function renderAnalyticsTab() {
    const an = ProductionState.analytics || {};
    const oee = an.oee || {};
    setText('anOeePct', `${Number(oee.oee_pct ?? 100).toFixed(1)}%`);
    setText('anAvailPct', `${Number(oee.availability_pct ?? 100).toFixed(1)}%`);
    setText('anDowntimeSub', `${Number(an.total_downtime_minutes || 0)} mins logged downtime`);
    setText('anPerfPct', `${Number(oee.performance_pct ?? 100).toFixed(1)}%`);
    setText('anQualPct', `${Number(oee.quality_pct ?? 100).toFixed(1)}%`);

    const distCont = document.getElementById('anGradeDistContainer');
    if (distCont) {
        const dist = an.grade_distribution || {};
        const colors = { PRIMARY: '#7c3aed', QUALITY_GRADE: '#6366f1', CO_PRODUCT: '#3b82f6', BY_PRODUCT: '#10b981', SCRAP: '#ef4444' };
        distCont.innerHTML = Object.entries(dist).map(([type, info]) => `
            <div>
                <div style="display:flex;justify-content:space-between;font-size:12px;margin-bottom:4px;">
                    <span style="font-weight:700;color:#334155;">${esc(type.replace('_', ' '))}</span>
                    <span style="font-family:ui-monospace,monospace;color:#475569;">${fmtNum(info.qty)} (${Number(info.pct || 0).toFixed(1)}%)</span>
                </div>
                <div class="prd-mass-bar-track" style="height:8px;">
                    <div style="width:${Number(info.pct || 0)}%;background:${colors[type] || '#64748b'}"></div>
                </div>
            </div>
        `).join('') || '<div style="font-size:12px;color:#64748b;">No production output distribution recorded yet.</div>';
    }

    const costTbody = document.getElementById('anCostByGradeTbody');
    if (costTbody) {
        const rows = Array.isArray(an.cost_by_grade) ? an.cost_by_grade : [];
        if (rows.length === 0) {
            costTbody.innerHTML = `<tr><td colspan="4" style="padding:24px;text-align:center;color:#64748b;">No completed grade valuations yet.</td></tr>`;
        } else {
            costTbody.innerHTML = rows.map((r) => `
                <tr>
                    <td style="font-size:12px;font-weight:600;">${esc(r.item_name)} <span style="color:#64748b;">(${esc(r.sku)})</span></td>
                    <td><span class="prd-pill is-grade">${esc(r.grade_label)}</span></td>
                    <td class="prd-num" style="font-family:ui-monospace,monospace;">${fmtNum(r.total_qty)} ${esc(r.uom)}</td>
                    <td class="prd-num" style="font-family:ui-monospace,monospace;font-weight:700;">₱${fmtMoney(r.avg_unit_cost)}</td>
                </tr>
            `).join('');
        }
    }
}

window.runLotTraceabilitySearch = async function runLotTraceabilitySearch() {
    const q = (document.getElementById('prdTraceLotInput')?.value || '').trim();
    const cont = document.getElementById('prdTraceResultContainer');
    if (!cont) return;
    if (!q) {
        cont.innerHTML = 'Enter any raw material supplier lot number or finished grade lot number to trace backward to ingredients or forward to finished batches &amp; ledger entries.';
        return;
    }

    cont.innerHTML = '<div style="padding:10px 0;color:#64748b;">Tracing lineage...</div>';
    try {
        const base = window.ProductionConfig.routes.traceLot;
        const res = await fetch(`${base}?lot=${encodeURIComponent(q)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const json = await res.json();
        if (!res.ok) throw new Error(json.message || 'Trace failed');

        const d = json.data || json;
        const orders = Array.isArray(d.orders) ? d.orders : [];
        const ledger = Array.isArray(d.ledger) ? d.ledger : [];

        if (orders.length === 0 && ledger.length === 0) {
            cont.innerHTML = `<div style="padding:10px 0;color:#64748b;">No work orders or stock ledger entries matched <strong>${esc(q)}</strong>.</div>`;
            return;
        }

        cont.innerHTML = `
            <div style="display:flex;flex-direction:column;gap:10px;">
                ${orders.map((o) => `
                    <div style="border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px;background:#f8fafc;font-size:12px;">
                        <div style="display:flex;justify-content:space-between;font-weight:700;color:#0f172a;margin-bottom:4px;">
                            <span>${esc(o.production_number)} — ${esc(o.item_name)}</span>
                            <span style="font-family:ui-monospace,monospace;color:#7c3aed;">Batch Lot: ${esc(o.batch_lot_number || 'N/A')}</span>
                        </div>
                        <div style="color:#475569;">
                            Inputs: ${(o.items || []).map((i) => `${i.item_name} [Lot: ${i.source_lot_number || 'N/A'}]`).join(', ') || 'None'}
                        </div>
                        <div style="color:#334155;margin-top:3px;">
                            Outputs: ${(o.outputs || []).map((out) => `${out.item_name} (${out.grade_label || out.output_type}) [Lot: ${out.produced_lot_number || 'N/A'}]`).join(', ') || 'None'}
                        </div>
                    </div>
                `).join('')}
                ${ledger.length > 0 ? `
                    <div style="font-size:11px;font-weight:700;text-transform:uppercase;color:#64748b;margin-top:4px;">Matching Stock Ledger Audit Trail (${ledger.length})</div>
                    <div style="border:1px solid #e2e8f0;border-radius:10px;background:#ffffff;font-size:12px;">
                        ${ledger.slice(0, 15).map((l) => `
                            <div style="display:flex;justify-content:space-between;padding:8px 10px;border-bottom:1px solid #f1f5f9;">
                                <div><span style="font-family:ui-monospace,monospace;font-weight:700;">${esc(l.transaction_type)}</span> &bull; ${esc(l.item_name)} (${esc(l.sku)}) &bull; Lot: ${esc(l.batch_lot_no || '—')}</div>
                                <div style="font-family:ui-monospace,monospace;color:${Number(l.quantity_change) >= 0 ? '#047857' : '#dc2626'};">${Number(l.quantity_change) >= 0 ? '+' : ''}${fmtNum(l.quantity_change)} (Bal: ${fmtNum(l.after_quantity)})</div>
                            </div>
                        `).join('')}
                    </div>
                ` : ''}
            </div>
        `;
    } catch (err) {
        cont.innerHTML = `<div style="padding:10px 0;color:#dc2626;">${esc(err.message)}</div>`;
    }
};

// =========================================================================
// UTILITIES & TOASTS
// =========================================================================
function setText(id, val) {
    const el = document.getElementById(id);
    if (el) el.textContent = val;
}

function round2(n) { return Math.round((Number(n) + Number.EPSILON) * 100) / 100; }
function round4(n) { return Math.round((Number(n) + Number.EPSILON) * 10000) / 10000; }
function fmtNum(n) {
    const v = Number(n || 0);
    return Number.isInteger(v) ? String(v) : v.toLocaleString('en-US', { maximumFractionDigits: 4 });
}
function fmtMoney(n) {
    return Number(n || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}
function esc(s) {
    return String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

function showToast(msg, type = 'success') {
    const cont = document.getElementById('prdToastContainer');
    if (!cont) return;
    const cls = type === 'error' ? 'is-error' : (type === 'warning' ? 'is-warning' : 'is-success');
    const toast = document.createElement('div');
    toast.className = `prd-toast ${cls}`;
    toast.innerHTML = `<span style="flex:1;">${esc(msg)}</span><button type="button" style="border:none;background:transparent;color:inherit;cursor:pointer;font-weight:700;" onclick="this.parentElement.remove()">&times;</button>`;
    cont.appendChild(toast);
    setTimeout(() => { if (toast.parentElement) toast.remove(); }, 4500);
}
