(function () {
    'use strict';

    // =========================================================================
    // 1. STATE STORE & CATALOG INDEXING O(1)
    // =========================================================================
    const cfg = window.RecipeManagementConfig || {};
    const cfgRoutes = cfg.routes || {};
    const cfgData = cfg.data || {};

    const initialProducts = Array.isArray(cfgData.products) ? cfgData.products : [];
    const initialBoms = Array.isArray(cfgData.initialBoms) ? cfgData.initialBoms : [];
    const initialCategories = Array.isArray(cfgData.categories) ? cfgData.categories : [];

    const productById = new Map();
    initialProducts.forEach(p => productById.set(Number(p.id), p));

    const derivedCatNames = new Set();
    initialCategories.forEach(c => { if (c && c.name) derivedCatNames.add(String(c.name)); });
    initialProducts.forEach(p => { if (p && p.category) derivedCatNames.add(String(p.category)); });
    initialBoms.forEach(b => { if (b && b.category) derivedCatNames.add(String(b.category)); });

    window.BomStore = {
        products: initialProducts,
        productById,
        boms: initialBoms,
        categories: Array.from(derivedCatNames).sort((a, b) => a.localeCompare(b)),
        searchQuery: '',
        categoryFilter: 'ALL',
        statusFilter: 'ALL',
        expandedBomIds: new Set(),
        activeWorkspace: 'directory',
        editingBomId: null,
        hasAnyUomWarning: false,
    };

    // Active Floating Picker Target State
    let pickerState = {
        target: null, // 'primary' | 'ingredient' | 'output'
        rowId: null,
        triggerEl: null,
        focusedIndex: -1,
    };

    // Cached DOM References
    const dom = {
        workspaceDir: document.getElementById('bomWorkspaceDirectory'),
        workspaceCfg: document.getElementById('bomWorkspaceConfigure'),
        tabBtnDir: document.getElementById('btnBomTabDirectory'),
        tabBtnCfg: document.getElementById('btnBomTabConfigure'),
        tabDirCount: document.getElementById('bomTabDirectoryCount'),
        tabCfgLabel: document.getElementById('bomTabConfigureLabel'),
        tabCfgBadge: document.getElementById('bomTabConfigureModeBadge'),
        tbody: document.getElementById('bomMasterTbody'),
        searchInput: document.getElementById('bomSearchInput'),
        categoryFilter: document.getElementById('bomCategoryFilter'),
        statusFilter: document.getElementById('bomStatusFilter'),
        countPill: document.getElementById('bomDirectoryCountPill'),
        editingId: document.getElementById('bomEditingId'),
        primaryItemId: document.getElementById('bomPrimaryItemId'),
        primaryItemTrigger: document.getElementById('bomPrimaryItemTrigger'),
        primaryItemLabel: document.getElementById('bomPrimaryItemLabel'),
        primarySummaryChip: document.getElementById('bomPrimarySummaryChip'),
        batchYield: document.getElementById('bomBatchYield'),
        yieldUom: document.getElementById('bomYieldUom'),
        yieldUomWarn: document.getElementById('bomYieldUomWarn'),
        laborCost: document.getElementById('bomLaborCost'),
        overheadCost: document.getElementById('bomOverheadCost'),
        sellingPrice: document.getElementById('bomSellingPrice'),
        prepMinutes: document.getElementById('bomPrepMinutes'),
        shelfLifeDays: document.getElementById('bomShelfLifeDays'),
        explodeOnSale: document.getElementById('bomExplodeOnSale'),
        instructions: document.getElementById('bomInstructions'),
        ingredientContainer: document.getElementById('bomIngredientRowsContainer'),
        outputContainer: document.getElementById('bomOutputRowsContainer'),
        configTitle: document.getElementById('configBomTitle'),
        configSub: document.getElementById('configBomSubtitle'),
        btnCloneBom: document.getElementById('btnCloneBomAction'),
        btnSaveBom: document.getElementById('btnSaveBom'),
        btnSaveBomText: document.getElementById('btnSaveBomText'),
        footerStatusText: document.getElementById('bomFooterStatusText'),
        pickerDropdown: document.getElementById('bomItemPickerDropdown'),
        pickerSearch: document.getElementById('bomItemPickerSearch'),
        pickerList: document.getElementById('bomItemPickerList'),
        toastContainer: document.getElementById('bomToastContainer'),
    };

    // =========================================================================
    // 2. FORMATTING, ESCAPING & NON-BLOCKING NOTIFICATIONS
    // =========================================================================
    function escapeHtml(val) {
        if (val === null || val === undefined) return '';
        return String(val)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function formatPHP(amount) {
        const num = Number(amount);
        if (Number.isNaN(num)) return '\u20B10.00';
        const neg = num < 0;
        const formatted = Math.abs(num).toLocaleString('en-PH', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        });
        return (neg ? '-\u20B1' : '\u20B1') + formatted;
    }

    function formatUnitCostPHP(amount) {
        const num = Number(amount);
        if (Number.isNaN(num) || num === 0) return '\u20B10.00';
        const neg = num < 0;
        const abs = Math.abs(num);
        if (abs >= 1) {
            return formatPHP(num);
        }
        let dec = abs.toFixed(4).replace(/0+$/, '');
        const parts = dec.split('.');
        if (parts[1].length < 2) {
            dec = abs.toFixed(2);
        }
        return (neg ? '-\u20B1' : '\u20B1') + dec;
    }

    function formatQty(val) {
        const num = Number(val);
        if (Number.isNaN(num)) return '0';
        if (Math.abs(num - Math.round(num)) < 0.0001) return String(Math.round(num));
        return num.toFixed(4).replace(/\.?0+$/, '');
    }

    /**
     * Show non-blocking soft toast ('success' | 'warning' | 'error')
     */
    function showBomToast(message, level = 'success') {
        if (!dom.toastContainer) return;
        const toast = document.createElement('div');
        const cls = level === 'warning' ? 'is-warning' : (level === 'error' ? 'is-error' : 'is-success');
        const icon = level === 'warning'
            ? 'ph-warning'
            : (level === 'error' ? 'ph-x-circle' : 'ph-check-circle');
        toast.className = `bom-toast ${cls}`;
        toast.innerHTML = `
            <i class="ph ${icon}" style="font-size: 16px; flex-shrink: 0; margin-top: 1px;" aria-hidden="true"></i>
            <span>${escapeHtml(message)}</span>
        `;
        dom.toastContainer.appendChild(toast);

        const duration = level === 'warning' ? 5000 : 3400;
        setTimeout(() => {
            toast.style.opacity = '0';
            toast.style.transition = 'opacity 0.2s ease';
            setTimeout(() => toast.remove(), 220);
        }, duration);
    }

    // =========================================================================
    // 3. CUSTOM UOM DROPDOWN + NON-BLOCKING CONVERSION CHECK
    // =========================================================================
    function mountBomUomSelect(selectEl, initialCode, onChangeCallback) {
        if (!selectEl) return;
        const codeUpper = String(initialCode || 'PCS').trim().toUpperCase();
        selectEl.value = codeUpper;
        selectEl.setAttribute('data-uom-current', codeUpper);

        const doMount = () => {
            if (!window.UomRegistry || typeof window.UomRegistry.createCustomDropdown !== 'function') {
                return;
            }
            window.UomRegistry.createCustomDropdown(selectEl, {
                value: codeUpper,
                placeholder: 'UOM',
                onChange: (newCode) => {
                    if (typeof onChangeCallback === 'function') {
                        onChangeCallback(newCode);
                    }
                },
            });
        };

        if (window.UomRegistry) {
            if (window.UomRegistry.isLoaded) {
                doMount();
            } else if (typeof window.UomRegistry.load === 'function') {
                window.UomRegistry.load().then(doMount);
            }
        }
    }

    /**
     * Evaluate whether selectedUom links cleanly to itemBaseUom.
     * NEVER blocks selection or saving; warns with non-blocking toast + inline badge.
     */
    function checkUomConversionLink(selectedUom, baseUom, contextLabel, notifyUser = false) {
        const sel = String(selectedUom || '').trim().toUpperCase();
        const base = String(baseUom || '').trim().toUpperCase();
        if (!sel || !base || sel === base) {
            return { linked: true, factor: 1, reason: '' };
        }

        if (window.UomRegistry && window.UomRegistry.isLoaded) {
            const fromUnit = window.UomRegistry.get(sel);
            const toUnit = window.UomRegistry.get(base);
            const factor = window.UomRegistry.convert(1, sel, base);
            if (factor !== null && !Number.isNaN(factor) && factor > 0) {
                return { linked: true, factor, reason: '' };
            }
            const fromCat = fromUnit?.uom_category || 'UNKNOWN';
            const toCat = toUnit?.uom_category || 'UNKNOWN';
            const reason = `No conversion link (${sel} [${fromCat}] vs base ${base} [${toCat}])`;
            if (notifyUser) {
                showBomToast(
                    `No UOM conversion link between ${sel} and ${contextLabel || 'item'}'s base unit (${base}). Kept selection — 1:1 fallback will be used.`,
                    'warning'
                );
            }
            return { linked: false, factor: 1, reason };
        }

        // Offline fallback before UomRegistry finishes loading
        return { linked: true, factor: 1, reason: '' };
    }

    function applyWarnBadge(badgeEl, checkResult) {
        if (!badgeEl) return;
        if (checkResult && !checkResult.linked) {
            badgeEl.hidden = false;
            badgeEl.title = checkResult.reason;
        } else {
            badgeEl.hidden = true;
            badgeEl.title = '';
        }
    }

    // =========================================================================
    // 4. WORKSPACE TABS CONTROLLER (Directory <-> BOM Configuration)
    // =========================================================================
    function syncCategoryDropdown() {
        if (!dom.categoryFilter) return;
        const current = dom.categoryFilter.value || 'ALL';
        dom.categoryFilter.innerHTML = '<option value="ALL">All Categories</option>' +
            window.BomStore.categories.map(c => `<option value="${escapeHtml(c)}">${escapeHtml(c)}</option>`).join('');
        dom.categoryFilter.value = window.BomStore.categories.includes(current) ? current : 'ALL';
    }

    window.switchBomWorkspace = function (workspace) {
        const target = workspace === 'configure' ? 'configure' : 'directory';
        window.BomStore.activeWorkspace = target;

        if (dom.workspaceDir) dom.workspaceDir.style.display = target === 'directory' ? '' : 'none';
        if (dom.workspaceCfg) dom.workspaceCfg.style.display = target === 'configure' ? '' : 'none';

        if (dom.tabBtnDir) dom.tabBtnDir.classList.toggle('active', target === 'directory');
        if (dom.tabBtnCfg) dom.tabBtnCfg.classList.toggle('active', target === 'configure');

        closeBomItemPicker();
    };

    function updatePrimarySummaryChip(product) {
        if (!dom.primarySummaryChip) return;
        if (!product) {
            dom.primarySummaryChip.hidden = true;
            if (dom.primaryItemLabel) {
                dom.primaryItemLabel.textContent = 'Select finished product...';
                dom.primaryItemLabel.classList.add('is-placeholder');
            }
            return;
        }

        if (dom.primaryItemLabel) {
            dom.primaryItemLabel.textContent = `${product.name} (${product.sku})`;
            dom.primaryItemLabel.classList.remove('is-placeholder');
        }

        const trackMap = {
            lots: 'By Lots',
            quantity: 'By Quantity',
            serial: 'By Serial Number',
        };
        const trackLabel = trackMap[String(product.tracking_by || 'lots').toLowerCase()] || 'By Lots';

        document.getElementById('chipPrimarySku').textContent = product.sku || '—';
        document.getElementById('chipPrimaryCategory').textContent = product.category || 'Uncategorized';
        document.getElementById('chipPrimaryBaseUom').textContent = product.uom || 'PCS';
        document.getElementById('chipPrimaryTracking').textContent = trackLabel;
        document.getElementById('chipPrimaryPrice').textContent = formatPHP(product.selling_price || 0);
        dom.primarySummaryChip.hidden = false;
    }

    window.openBomConfigure = function (idOrMode) {
        if (idOrMode === 'new' || !idOrMode) {
            window.BomStore.editingBomId = null;
            if (dom.editingId) dom.editingId.value = '';
            if (dom.primaryItemId) dom.primaryItemId.value = '';
            if (dom.configTitle) dom.configTitle.textContent = 'Create BOM Configuration';
            if (dom.configSub) dom.configSub.textContent = 'Select a finished product, add raw ingredients, and optionally link quality grades or by-products.';
            if (dom.tabCfgLabel) dom.tabCfgLabel.textContent = 'BOM Configuration';
            if (dom.tabCfgBadge) dom.tabCfgBadge.textContent = 'New';
            if (dom.btnSaveBomText) dom.btnSaveBomText.textContent = 'Save BOM Configuration';
            if (dom.btnCloneBom) dom.btnCloneBom.style.display = 'none';

            updatePrimarySummaryChip(null);
            if (dom.batchYield) dom.batchYield.value = '1';
            if (dom.laborCost) dom.laborCost.value = '0.00';
            if (dom.overheadCost) dom.overheadCost.value = '0.00';
            if (dom.sellingPrice) dom.sellingPrice.value = '';
            if (dom.prepMinutes) dom.prepMinutes.value = '30';
            if (dom.shelfLifeDays) dom.shelfLifeDays.value = '7';
            if (dom.explodeOnSale) dom.explodeOnSale.checked = true;
            if (dom.instructions) dom.instructions.value = '';
            applyWarnBadge(dom.yieldUomWarn, { linked: true });
            mountBomUomSelect(dom.yieldUom, 'PCS', handlePrimaryUomChange);

            if (dom.ingredientContainer) dom.ingredientContainer.innerHTML = '';
            if (dom.outputContainer) dom.outputContainer.innerHTML = '';
            addBomIngredientRow();

            recalculateBomFinancials();
            switchBomWorkspace('configure');
            return;
        }

        const bom = window.BomStore.boms.find(b => Number(b.id) === Number(idOrMode));
        if (!bom) {
            showBomToast('BOM record not found.', 'error');
            return;
        }

        window.BomStore.editingBomId = Number(bom.id);
        if (dom.editingId) dom.editingId.value = String(bom.id);
        if (dom.primaryItemId) dom.primaryItemId.value = String(bom.finished_item_id || '');

        const primaryProd = window.BomStore.productById.get(Number(bom.finished_item_id)) || {
            id: bom.finished_item_id,
            sku: bom.sku,
            name: bom.item_name,
            category: bom.category,
            uom: bom.base_uom || bom.uom,
            selling_price: bom.selling_price,
            tracking_by: 'lots',
        };

        if (dom.configTitle) dom.configTitle.textContent = `Configure BOM: ${bom.item_name}`;
        if (dom.configSub) dom.configSub.textContent = `${bom.bom_code} \u2022 SKU: ${bom.sku} \u2022 Edit ingredients, quality grades & by-products`;
        if (dom.tabCfgLabel) dom.tabCfgLabel.textContent = bom.item_name;
        if (dom.tabCfgBadge) dom.tabCfgBadge.textContent = 'Editing';
        if (dom.btnSaveBomText) dom.btnSaveBomText.textContent = 'Update BOM Configuration';
        if (dom.btnCloneBom) dom.btnCloneBom.style.display = 'inline-flex';

        updatePrimarySummaryChip(primaryProd);
        if (dom.batchYield) dom.batchYield.value = formatQty(bom.yield_quantity || 1);
        if (dom.laborCost) dom.laborCost.value = Number(bom.labor_cost || 0).toFixed(2);
        if (dom.overheadCost) dom.overheadCost.value = Number(bom.overhead_cost || 0).toFixed(2);
        if (dom.sellingPrice) dom.sellingPrice.value = Number(bom.selling_price || 0).toFixed(2);
        if (dom.prepMinutes) dom.prepMinutes.value = String(bom.prep_time_minutes ?? 30);
        if (dom.shelfLifeDays) dom.shelfLifeDays.value = String(bom.shelf_life_days ?? 7);
        if (dom.explodeOnSale) dom.explodeOnSale.checked = bom.explode_on_sale !== false;
        if (dom.instructions) dom.instructions.value = bom.instructions || '';

        const yieldUomCode = String(bom.uom || primaryProd.uom || 'PCS').toUpperCase();
        mountBomUomSelect(dom.yieldUom, yieldUomCode, handlePrimaryUomChange);
        const yCheck = checkUomConversionLink(yieldUomCode, primaryProd.uom || yieldUomCode, primaryProd.name, false);
        applyWarnBadge(dom.yieldUomWarn, yCheck);

        if (dom.ingredientContainer) dom.ingredientContainer.innerHTML = '';
        if (Array.isArray(bom.ingredients) && bom.ingredients.length > 0) {
            bom.ingredients.forEach(ing => addBomIngredientRow(ing));
        } else {
            addBomIngredientRow();
        }

        if (dom.outputContainer) dom.outputContainer.innerHTML = '';
        if (Array.isArray(bom.outputs) && bom.outputs.length > 0) {
            bom.outputs.forEach(out => addBomOutputRow(out));
        }

        recalculateBomFinancials();
        switchBomWorkspace('configure');
    };

    /**
     * Clone an existing BOM (same ingredients & quantities) onto a different Finished Product
     * (e.g. Premium Waffles -> Good Waffles) and immediately open the Product Picker.
     */
    window.cloneBomToProduct = function (bomId) {
        const bom = window.BomStore.boms.find(b => Number(b.id) === Number(bomId));
        if (!bom) return;

        window.BomStore.editingBomId = null;
        if (dom.editingId) dom.editingId.value = '';
        if (dom.primaryItemId) dom.primaryItemId.value = '';

        if (dom.configTitle) dom.configTitle.textContent = `Clone Recipe from "${bom.item_name}"`;
        if (dom.configSub) dom.configSub.textContent = 'Ingredients & batch quantities copied. Pick the target product (e.g. Good Waffles) and save.';
        if (dom.tabCfgLabel) dom.tabCfgLabel.textContent = 'Cloned Recipe';
        if (dom.tabCfgBadge) dom.tabCfgBadge.textContent = 'Clone';
        if (dom.btnSaveBomText) dom.btnSaveBomText.textContent = 'Save Cloned BOM';
        if (dom.btnCloneBom) dom.btnCloneBom.style.display = 'none';

        updatePrimarySummaryChip(null);
        if (dom.batchYield) dom.batchYield.value = formatQty(bom.yield_quantity || 1);
        if (dom.laborCost) dom.laborCost.value = Number(bom.labor_cost || 0).toFixed(2);
        if (dom.overheadCost) dom.overheadCost.value = Number(bom.overhead_cost || 0).toFixed(2);
        if (dom.sellingPrice) dom.sellingPrice.value = '';
        if (dom.prepMinutes) dom.prepMinutes.value = String(bom.prep_time_minutes ?? 30);
        if (dom.shelfLifeDays) dom.shelfLifeDays.value = String(bom.shelf_life_days ?? 7);
        if (dom.explodeOnSale) dom.explodeOnSale.checked = bom.explode_on_sale !== false;
        if (dom.instructions) dom.instructions.value = bom.instructions || '';
        applyWarnBadge(dom.yieldUomWarn, { linked: true });
        mountBomUomSelect(dom.yieldUom, bom.uom || 'PCS', handlePrimaryUomChange);

        if (dom.ingredientContainer) dom.ingredientContainer.innerHTML = '';
        (bom.ingredients || []).forEach(ing => addBomIngredientRow(ing));
        if (!bom.ingredients || bom.ingredients.length === 0) addBomIngredientRow();

        if (dom.outputContainer) dom.outputContainer.innerHTML = '';
        recalculateBomFinancials();
        switchBomWorkspace('configure');

        showBomToast(`Copied ${bom.item_name}'s recipe! Select your target product now.`, 'success');
        setTimeout(() => {
            if (dom.primaryItemTrigger) {
                openBomItemPicker({ target: 'primary' }, dom.primaryItemTrigger);
            }
        }, 120);
    };

    window.cloneActiveBomToProduct = function () {
        if (window.BomStore.editingBomId) {
            window.cloneBomToProduct(window.BomStore.editingBomId);
        }
    };

    // =========================================================================
    // 5. STOCK-IN STYLE SEARCHABLE ITEM PICKER POPOVER
    // =========================================================================
    function positionFloatingPopover(triggerEl, popoverEl, preferredWidth = 350) {
        if (!triggerEl || !popoverEl) return;
        const rect = triggerEl.getBoundingClientRect();
        const width = Math.min(Math.max(preferredWidth, rect.width), window.innerWidth - 16);
        const estimatedHeight = 320;
        const spaceBelow = window.innerHeight - rect.bottom;
        const top = (spaceBelow < estimatedHeight && rect.top > estimatedHeight)
            ? Math.max(8, rect.top - estimatedHeight - 6)
            : Math.min(window.innerHeight - 80, rect.bottom + 6);
        const left = Math.max(8, Math.min(rect.left, window.innerWidth - width - 8));

        popoverEl.style.width = `${width}px`;
        popoverEl.style.top = `${top}px`;
        popoverEl.style.left = `${left}px`;
    }

    function renderBomItemPickerList(query = '') {
        if (!dom.pickerList) return;
        const q = String(query || '').trim().toLowerCase();
        const products = window.BomStore.products;

        let currentSelectedId = null;
        if (pickerState.target === 'primary') {
            currentSelectedId = Number(dom.primaryItemId?.value || 0);
        } else if (pickerState.target === 'ingredient' && pickerState.rowId) {
            const row = document.getElementById(pickerState.rowId);
            currentSelectedId = Number(row?.dataset.itemId || 0);
        } else if (pickerState.target === 'output' && pickerState.rowId) {
            const row = document.getElementById(pickerState.rowId);
            currentSelectedId = Number(row?.dataset.itemId || 0);
        }

        const filtered = q
            ? products.filter(p => {
                const name = String(p.name || '').toLowerCase();
                const sku = String(p.sku || '').toLowerCase();
                const cat = String(p.category || '').toLowerCase();
                return name.includes(q) || sku.includes(q) || cat.includes(q);
            })
            : products;

        if (filtered.length === 0) {
            dom.pickerList.innerHTML = `
                <div style="padding: 18px 12px; text-align: center; font-size: 12px; color: #64748b;">
                    No items found in Item Master${q ? ` matching "${escapeHtml(q)}"` : ''}. Create items in Item Master first.
                </div>
            `;
            pickerState.focusedIndex = -1;
            return;
        }

        dom.pickerList.innerHTML = filtered.slice(0, 80).map((p, idx) => {
            const isSel = currentSelectedId && Number(p.id) === currentSelectedId;
            const priceLabel = pickerState.target === 'ingredient'
                ? formatPHP(p.cost_price || 0)
                : formatPHP(p.selling_price || p.cost_price || 0);
            return `
                <button type="button"
                        class="bom-picker-opt ${isSel ? 'is-selected' : ''}"
                        data-item-id="${p.id}"
                        data-opt-index="${idx}"
                        role="option"
                        aria-selected="${isSel ? 'true' : 'false'}"
                        onclick="selectBomItemFromPicker(${p.id})">
                    <span class="bom-picker-opt-main">
                        <span class="bom-picker-opt-name">${escapeHtml(p.name)}</span>
                        <span class="bom-picker-opt-meta">${escapeHtml(p.sku)} \u2022 ${escapeHtml(p.category || 'Uncategorized')}</span>
                    </span>
                    <span class="bom-picker-opt-right">
                        <span class="bom-picker-opt-uom">${escapeHtml(p.uom || 'PCS')}</span>
                        <span class="bom-picker-opt-price">${priceLabel}</span>
                    </span>
                </button>
            `;
        }).join('');
        pickerState.focusedIndex = -1;
    }

    window.closeBomItemPicker = function () {
        if (dom.pickerDropdown) dom.pickerDropdown.hidden = true;
        if (pickerState.triggerEl) {
            pickerState.triggerEl.setAttribute('aria-expanded', 'false');
        }
        pickerState = { target: null, rowId: null, triggerEl: null, focusedIndex: -1 };
    };

    window.openBomItemPicker = function (targetSpec, triggerEl, event) {
        if (event) event.stopPropagation();
        if (!dom.pickerDropdown) return;

        const isSameTrigger = !dom.pickerDropdown.hidden && pickerState.triggerEl === triggerEl;
        closeBomItemPicker();
        if (isSameTrigger) return;

        pickerState = {
            target: targetSpec.target,
            rowId: targetSpec.rowId || null,
            triggerEl: triggerEl || null,
            focusedIndex: -1,
        };

        if (dom.pickerDropdown.parentElement !== document.body) {
            document.body.appendChild(dom.pickerDropdown);
        }
        dom.pickerDropdown.style.zIndex = '2147483000';
        if (triggerEl) triggerEl.setAttribute('aria-expanded', 'true');
        dom.pickerDropdown.hidden = false;
        if (dom.pickerSearch) dom.pickerSearch.value = '';
        renderBomItemPickerList('');
        positionFloatingPopover(triggerEl, dom.pickerDropdown, 360);
        setTimeout(() => dom.pickerSearch?.focus(), 20);
    };

    window.selectBomItemFromPicker = function (itemId) {
        const prod = window.BomStore.productById.get(Number(itemId));
        if (!prod) {
            closeBomItemPicker();
            return;
        }

        const currentTarget = pickerState.target;
        const currentRowId = pickerState.rowId;
        closeBomItemPicker();

        if (currentTarget === 'primary') {
            if (dom.primaryItemId) dom.primaryItemId.value = String(prod.id);
            updatePrimarySummaryChip(prod);
            if (dom.sellingPrice) dom.sellingPrice.value = Number(prod.selling_price || 0).toFixed(2);
            const baseUom = String(prod.uom || 'PCS').toUpperCase();
            mountBomUomSelect(dom.yieldUom, baseUom, handlePrimaryUomChange);
            applyWarnBadge(dom.yieldUomWarn, { linked: true });
            recalculateBomFinancials();
            return;
        }

        if (currentTarget === 'ingredient' && currentRowId) {
            const row = document.getElementById(currentRowId);
            if (!row) return;
            row.dataset.itemId = String(prod.id);
            row.dataset.baseUom = String(prod.uom || 'PCS').toUpperCase();
            row.dataset.baseCost = String(Number(prod.cost_price || 0));
            row.dataset.itemName = String(prod.name || '');

            const labelEl = row.querySelector('.bom-item-picker-text');
            if (labelEl) {
                labelEl.textContent = `${prod.name} (${prod.sku})`;
                labelEl.classList.remove('is-placeholder');
            }

            const uomSel = row.querySelector('.ing-uom-select');
            const baseUom = String(prod.uom || 'PCS').toUpperCase();
            mountBomUomSelect(uomSel, baseUom, (newUom) => onIngredientUomChanged(currentRowId, newUom, true));
            applyWarnBadge(row.querySelector('.bom-uom-warn-badge'), { linked: true });
            recalculateBomFinancials();
            return;
        }

        if (currentTarget === 'output' && currentRowId) {
            const row = document.getElementById(currentRowId);
            if (!row) return;
            row.dataset.itemId = String(prod.id);
            row.dataset.baseUom = String(prod.uom || 'PCS').toUpperCase();
            row.dataset.itemName = String(prod.name || '');

            const labelEl = row.querySelector('.bom-item-picker-text');
            if (labelEl) {
                labelEl.textContent = `${prod.name} (${prod.sku})`;
                labelEl.classList.remove('is-placeholder');
            }
            const uomSel = row.querySelector('.out-uom-select');
            const baseUom = String(prod.uom || 'PCS').toUpperCase();
            mountBomUomSelect(uomSel, baseUom, (newUom) => onOutputUomChanged(currentRowId, newUom, true));
            applyWarnBadge(row.querySelector('.bom-uom-warn-badge'), { linked: true });

            const roleSel = row.querySelector('.out-role-select');
            if (roleSel && roleSel.value === 'QUALITY_GRADE') {
                const qtyInput = row.querySelector('.out-qty-input');
                if (qtyInput) qtyInput.value = formatQty(dom.batchYield?.value || 1);
            }
            recalculateBomFinancials();
        }
    };

    // =========================================================================
    // 6. PRIMARY, INGREDIENT & MULTI-OUTPUT ROW HANDLERS
    // =========================================================================
    window.handlePrimaryUomChange = function (selectedUom) {
        const pId = Number(dom.primaryItemId?.value || 0);
        const prod = window.BomStore.productById.get(pId);
        if (!prod) return;
        const res = checkUomConversionLink(selectedUom, prod.uom, prod.name, true);
        applyWarnBadge(dom.yieldUomWarn, res);
        recalculateBomFinancials();
    };

    window.handlePrimaryYieldChange = function () {
        const yieldQty = dom.batchYield?.value || '1';
        if (dom.outputContainer) {
            dom.outputContainer.querySelectorAll('tr').forEach(row => {
                const roleSel = row.querySelector('.out-role-select');
                const qtyInput = row.querySelector('.out-qty-input');
                if (roleSel && roleSel.value === 'QUALITY_GRADE' && qtyInput) {
                    qtyInput.value = yieldQty;
                }
            });
        }
        recalculateBomFinancials();
    };

    function onIngredientUomChanged(rowId, newUom, notifyUser) {
        const row = document.getElementById(rowId);
        if (!row) return;
        const baseUom = row.dataset.baseUom || '';
        const name = row.dataset.itemName || 'Ingredient';
        const res = checkUomConversionLink(newUom, baseUom, name, notifyUser);
        applyWarnBadge(row.querySelector('.bom-uom-warn-badge'), res);
        recalculateBomFinancials();
    }

    function onOutputUomChanged(rowId, newUom, notifyUser) {
        const row = document.getElementById(rowId);
        if (!row) return;
        const baseUom = row.dataset.baseUom || '';
        const name = row.dataset.itemName || 'Output Item';
        const res = checkUomConversionLink(newUom, baseUom, name, notifyUser);
        applyWarnBadge(row.querySelector('.bom-uom-warn-badge'), res);
        recalculateBomFinancials();
    }

    window.addBomIngredientRow = function (data = null) {
        if (!dom.ingredientContainer) return;
        const rowId = 'ing-' + Date.now() + '-' + Math.floor(Math.random() * 10000);
        const itemId = data ? Number(data.raw_item_id || 0) : 0;
        const prod = itemId ? window.BomStore.productById.get(itemId) : null;

        const displayLabel = prod
            ? `${prod.name} (${prod.sku})`
            : (data?.name ? `${data.name} (${data.sku || ''})` : 'Select ingredient...');
        const hasItem = Boolean(prod || data?.name);
        const baseUom = String(prod?.uom || data?.base_uom || data?.uom || 'PCS').toUpperCase();
        const selectedUom = String(data?.uom || baseUom || 'PCS').toUpperCase();
        const qty = data?.quantity !== undefined ? formatQty(data.quantity) : '1';
        const wastePct = data?.waste_percentage !== undefined ? Number(data.waste_percentage) : 0;
        const baseCost = prod ? Number(prod.cost_price || 0) : Number(data?.base_cost ?? data?.unit_cost ?? 0);

        const tr = document.createElement('tr');
        tr.id = rowId;
        tr.dataset.itemId = itemId ? String(itemId) : '';
        tr.dataset.baseUom = baseUom;
        tr.dataset.baseCost = String(baseCost);
        tr.dataset.itemName = prod?.name || data?.name || '';

        tr.innerHTML = `
            <td>
                <button type="button"
                        class="bom-item-picker-trigger is-compact"
                        aria-haspopup="listbox"
                        aria-expanded="false"
                        onclick="openBomItemPicker({ target: 'ingredient', rowId: '${rowId}' }, this, event)">
                    <span class="bom-item-picker-text ${hasItem ? '' : 'is-placeholder'}">${escapeHtml(displayLabel)}</span>
                    <i class="ph ph-caret-down" aria-hidden="true"></i>
                </button>
            </td>
            <td>
                <input type="number" step="0.0001" min="0.0001" class="bom-input bom-input-sm bom-input-num ing-qty-input" value="${escapeHtml(qty)}" oninput="recalculateBomFinancials()" aria-label="Ingredient quantity">
            </td>
            <td>
                <div class="bom-uom-cell-wrap">
                    <select class="ing-uom-select" data-uom-select data-uom-placeholder="UOM" aria-label="Ingredient UOM">
                        <option value="${escapeHtml(selectedUom)}" selected>${escapeHtml(selectedUom)}</option>
                    </select>
                    <span class="bom-uom-warn-badge" hidden>
                        <i class="ph ph-warning" aria-hidden="true"></i>
                        <span>No link</span>
                    </span>
                </div>
            </td>
            <td>
                <input type="number" step="0.1" min="0" max="100" class="bom-input bom-input-sm bom-input-num ing-waste-input" value="${wastePct}" oninput="recalculateBomFinancials()" aria-label="Waste percentage">
            </td>
            <td style="text-align: right;">
                <div class="bom-readonly-cost" title="View-only: Auto-synced from Item Master and converted by UOM">
                    <span class="ing-unit-cost-display">${formatUnitCostPHP(baseCost)}</span>
                    <span class="ing-unit-cost-uom">/ ${escapeHtml(selectedUom)}</span>
                </div>
            </td>
            <td style="text-align: right; font-weight: 700; font-variant-numeric: tabular-nums;">
                <span class="ing-line-total">${formatPHP(0)}</span>
            </td>
            <td style="text-align: center;">
                <button type="button" class="bom-icon-action-btn is-danger" onclick="removeBomRow('${rowId}')" title="Remove ingredient">
                    <i class="ph ph-trash" aria-hidden="true"></i>
                </button>
            </td>
        `;

        dom.ingredientContainer.appendChild(tr);

        const uomSel = tr.querySelector('.ing-uom-select');
        mountBomUomSelect(uomSel, selectedUom, (newUom) => onIngredientUomChanged(rowId, newUom, true));
        if (hasItem) {
            applyWarnBadge(tr.querySelector('.bom-uom-warn-badge'), checkUomConversionLink(selectedUom, baseUom, tr.dataset.itemName, false));
        }
        recalculateBomFinancials();
    };

    window.addBomOutputRow = function (data = {}) {
        if (!dom.outputContainer) return;
        const rowId = 'out-' + Date.now() + '-' + Math.floor(Math.random() * 10000);
        const role = data.output_type || 'BY_PRODUCT';
        const itemId = data.output_item_id ? Number(data.output_item_id) : 0;
        const prod = itemId ? window.BomStore.productById.get(itemId) : null;

        const displayLabel = prod
            ? `${prod.name} (${prod.sku})`
            : (data.name ? `${data.name} (${data.sku || ''})` : 'Select output item...');
        const hasItem = Boolean(prod || data.name);
        const defaultYield = role === 'QUALITY_GRADE' ? (dom.batchYield?.value || '1') : '1';
        const expectedQty = data.expected_quantity !== undefined ? formatQty(data.expected_quantity) : defaultYield;
        const baseUom = String(prod?.uom || data.base_uom || data.uom || dom.yieldUom?.value || 'PCS').toUpperCase();
        const selectedUom = String(data.uom || baseUom || 'PCS').toUpperCase();
        const allocPct = data.cost_allocation_pct !== undefined
            ? Number(data.cost_allocation_pct)
            : (role === 'CO_PRODUCT' ? 20 : 0);

        const tr = document.createElement('tr');
        tr.id = rowId;
        tr.dataset.itemId = itemId ? String(itemId) : '';
        tr.dataset.baseUom = baseUom;
        tr.dataset.itemName = prod?.name || data.name || '';

        tr.innerHTML = `
            <td>
                <select class="bom-input bom-input-sm out-role-select" onchange="onOutputRoleChanged('${rowId}')" aria-label="Output role">
                    <option value="QUALITY_GRADE" ${role === 'QUALITY_GRADE' ? 'selected' : ''}>Quality Grade (Same Recipe)</option>
                    <option value="CO_PRODUCT" ${role === 'CO_PRODUCT' ? 'selected' : ''}>Co-Product (Cost Split)</option>
                    <option value="BY_PRODUCT" ${role === 'BY_PRODUCT' ? 'selected' : ''}>By-Product (Secondary)</option>
                </select>
            </td>
            <td>
                <button type="button"
                        class="bom-item-picker-trigger is-compact"
                        aria-haspopup="listbox"
                        aria-expanded="false"
                        onclick="openBomItemPicker({ target: 'output', rowId: '${rowId}' }, this, event)">
                    <span class="bom-item-picker-text ${hasItem ? '' : 'is-placeholder'}">${escapeHtml(displayLabel)}</span>
                    <i class="ph ph-caret-down" aria-hidden="true"></i>
                </button>
            </td>
            <td>
                <input type="number" step="0.0001" min="0.0001" class="bom-input bom-input-sm bom-input-num out-qty-input" value="${escapeHtml(expectedQty)}" oninput="recalculateBomFinancials()" aria-label="Expected output quantity">
            </td>
            <td>
                <div class="bom-uom-cell-wrap">
                    <select class="out-uom-select" data-uom-select data-uom-placeholder="UOM" aria-label="Output UOM">
                        <option value="${escapeHtml(selectedUom)}" selected>${escapeHtml(selectedUom)}</option>
                    </select>
                    <span class="bom-uom-warn-badge" hidden>
                        <i class="ph ph-warning" aria-hidden="true"></i>
                        <span>No link</span>
                    </span>
                </div>
            </td>
            <td>
                <input type="number" step="0.5" min="0" max="100" class="bom-input bom-input-sm bom-input-num out-alloc-input" value="${allocPct}" oninput="recalculateBomFinancials()" aria-label="Cost allocation percentage" ${role === 'QUALITY_GRADE' ? 'disabled' : ''}>
            </td>
            <td style="text-align: right; font-weight: 700; font-variant-numeric: tabular-nums;">
                <span class="out-unit-cost">${formatPHP(0)}</span>
            </td>
            <td style="text-align: center;">
                <button type="button" class="bom-icon-action-btn is-danger" onclick="removeBomRow('${rowId}')" title="Remove output">
                    <i class="ph ph-trash" aria-hidden="true"></i>
                </button>
            </td>
        `;

        dom.outputContainer.appendChild(tr);

        const uomSel = tr.querySelector('.out-uom-select');
        mountBomUomSelect(uomSel, selectedUom, (newUom) => onOutputUomChanged(rowId, newUom, true));
        if (hasItem) {
            applyWarnBadge(tr.querySelector('.bom-uom-warn-badge'), checkUomConversionLink(selectedUom, baseUom, tr.dataset.itemName, false));
        }
        recalculateBomFinancials();
    };

    window.onOutputRoleChanged = function (rowId) {
        const row = document.getElementById(rowId);
        if (!row) return;
        const role = row.querySelector('.out-role-select')?.value || 'BY_PRODUCT';
        const allocInput = row.querySelector('.out-alloc-input');
        const qtyInput = row.querySelector('.out-qty-input');

        if (role === 'QUALITY_GRADE') {
            if (allocInput) {
                allocInput.value = '0';
                allocInput.disabled = true;
            }
            if (qtyInput && dom.batchYield) {
                qtyInput.value = dom.batchYield.value || '1';
            }
        } else if (role === 'CO_PRODUCT') {
            if (allocInput) {
                allocInput.disabled = false;
                if (Number(allocInput.value) === 0) allocInput.value = '25';
            }
        } else {
            if (allocInput) {
                allocInput.disabled = false;
                allocInput.value = '0';
            }
        }
        recalculateBomFinancials();
    };

    window.removeBomRow = function (rowId) {
        const el = document.getElementById(rowId);
        if (el) {
            el.remove();
            recalculateBomFinancials();
        }
    };

    // =========================================================================
    // 7. LIVE FINANCIAL RADAR & COST ALLOCATION ENGINE
    // =========================================================================
    window.recalculateBomFinancials = function () {
        let totalRawCost = 0;
        let hasUomWarning = false;

        // Check Primary Yield UOM link
        const pId = Number(dom.primaryItemId?.value || 0);
        const primaryProd = window.BomStore.productById.get(pId);
        if (primaryProd && dom.yieldUom) {
            const yCheck = checkUomConversionLink(dom.yieldUom.value, primaryProd.uom, primaryProd.name, false);
            applyWarnBadge(dom.yieldUomWarn, yCheck);
            if (!yCheck.linked) hasUomWarning = true;
        }

        // Compute ingredient rows (View-Only unit cost derived live from Item Master + UOM ratio)
        if (dom.ingredientContainer) {
            dom.ingredientContainer.querySelectorAll('tr').forEach(row => {
                const qty = Math.max(0, parseFloat(row.querySelector('.ing-qty-input')?.value) || 0);
                const wastePct = Math.max(0, Math.min(100, parseFloat(row.querySelector('.ing-waste-input')?.value) || 0));
                const liveProd = row.dataset.itemId ? window.BomStore.productById.get(Number(row.dataset.itemId)) : null;
                if (liveProd) {
                    row.dataset.baseCost = String(Number(liveProd.cost_price || 0));
                    row.dataset.baseUom = String(liveProd.uom || row.dataset.baseUom || 'PCS').toUpperCase();
                    row.dataset.itemName = String(liveProd.name || row.dataset.itemName || '');
                }
                const baseCost = Math.max(0, parseFloat(row.dataset.baseCost) || 0);
                const selectedUom = String(row.querySelector('.ing-uom-select')?.value || '').toUpperCase();
                const baseUom = String(row.dataset.baseUom || '').toUpperCase();

                let factor = 1;
                let linkCheck = { linked: true, factor: 1, reason: '' };
                if (row.dataset.itemId) {
                    linkCheck = checkUomConversionLink(selectedUom, baseUom, row.dataset.itemName, false);
                    applyWarnBadge(row.querySelector('.bom-uom-warn-badge'), linkCheck);
                    factor = linkCheck.factor;
                    if (!linkCheck.linked) hasUomWarning = true;
                }

                const convertedUnitCost = baseCost * factor;
                const costBox = row.querySelector('.bom-readonly-cost');
                const costValEl = row.querySelector('.ing-unit-cost-display');
                const costUomEl = row.querySelector('.ing-unit-cost-uom');
                if (costValEl) costValEl.textContent = formatUnitCostPHP(convertedUnitCost);
                if (costUomEl) costUomEl.textContent = `/ ${selectedUom || baseUom || 'PCS'}`;
                if (costBox && row.dataset.itemId) {
                    costBox.title = linkCheck.linked && selectedUom && baseUom && selectedUom !== baseUom
                        ? `View-only: ${formatPHP(baseCost)} / ${baseUom} \u2192 ${formatUnitCostPHP(convertedUnitCost)} / ${selectedUom}`
                        : `View-only: ${formatPHP(baseCost)} / ${baseUom || selectedUom || 'PCS'} (Item Master)`;
                }

                const lineTotal = qty * (1 + wastePct / 100) * convertedUnitCost;
                const totalSpan = row.querySelector('.ing-line-total');
                if (totalSpan) totalSpan.textContent = formatPHP(lineTotal);
                totalRawCost += lineTotal;
            });
        }

        const labor = Math.max(0, parseFloat(dom.laborCost?.value) || 0);
        const overhead = Math.max(0, parseFloat(dom.overheadCost?.value) || 0);
        const totalBatchCost = totalRawCost + labor + overhead;
        const yieldQty = Math.max(0.0001, parseFloat(dom.batchYield?.value) || 1);

        // Compute Co-Product / By-Product allocation %
        let otherAllocPct = 0;
        const qualityGrades = [];
        const byProducts = [];

        if (dom.outputContainer) {
            dom.outputContainer.querySelectorAll('tr').forEach(row => {
                const role = row.querySelector('.out-role-select')?.value || 'BY_PRODUCT';
                const allocInput = row.querySelector('.out-alloc-input');
                const allocPct = (role === 'CO_PRODUCT' || role === 'BY_PRODUCT')
                    ? Math.max(0, Math.min(100, parseFloat(allocInput?.value) || 0))
                    : 0;
                otherAllocPct += allocPct;

                const selectedUom = row.querySelector('.out-uom-select')?.value || '';
                const baseUom = row.dataset.baseUom || '';
                if (row.dataset.itemId) {
                    const linkCheck = checkUomConversionLink(selectedUom, baseUom, row.dataset.itemName, false);
                    applyWarnBadge(row.querySelector('.bom-uom-warn-badge'), linkCheck);
                    if (!linkCheck.linked) hasUomWarning = true;
                }
            });
        }

        const clampedOther = Math.min(100, otherAllocPct);
        const primaryAllocPct = Math.max(0, 100 - clampedOther);
        const primaryBatchCost = totalBatchCost * (primaryAllocPct / 100);
        const primaryUnitCost = primaryBatchCost / yieldQty;

        // Update each output row estimated unit cost display
        if (dom.outputContainer) {
            dom.outputContainer.querySelectorAll('tr').forEach(row => {
                const role = row.querySelector('.out-role-select')?.value || 'BY_PRODUCT';
                const expQty = Math.max(0.0001, parseFloat(row.querySelector('.out-qty-input')?.value) || 1);
                const allocPct = Math.max(0, Math.min(100, parseFloat(row.querySelector('.out-alloc-input')?.value) || 0));
                const costEl = row.querySelector('.out-unit-cost');
                const name = row.dataset.itemName || 'Unselected item';

                if (role === 'QUALITY_GRADE') {
                    if (costEl) costEl.textContent = formatPHP(primaryUnitCost);
                    if (row.dataset.itemId) qualityGrades.push(name);
                } else {
                    const rowUnitCost = (totalBatchCost * (allocPct / 100)) / expQty;
                    if (costEl) costEl.textContent = formatPHP(rowUnitCost);
                    if (row.dataset.itemId) byProducts.push(name);
                }
            });
        }

        window.BomStore.hasAnyUomWarning = hasUomWarning;

        const sellingPrice = Math.max(0, parseFloat(dom.sellingPrice?.value) || 0);
        const profit = sellingPrice - primaryUnitCost;
        let marginPct = 0;
        if (sellingPrice > 0) {
            marginPct = (profit / sellingPrice) * 100;
        } else if (primaryUnitCost > 0) {
            marginPct = -100;
        }

        // Update Radar UI
        const setEl = (id, text) => { const el = document.getElementById(id); if (el) el.textContent = text; };
        setEl('radarRawCost', formatPHP(totalRawCost));
        setEl('radarBatchCost', formatPHP(totalBatchCost));
        setEl('radarTotalCost', formatPHP(primaryUnitCost));
        setEl('radarSellingPrice', formatPHP(sellingPrice));

        const grossProfitEl = document.getElementById('radarGrossProfit');
        const profitMarginEl = document.getElementById('radarProfitMargin');
        const healthTag = document.getElementById('radarHealthTag');
        const banner = document.getElementById('radarBanner');
        const bannerIcon = document.getElementById('radarBannerIcon');
        const bannerText = document.getElementById('radarBannerText');

        if (grossProfitEl) grossProfitEl.textContent = (profit >= 0 ? '+' : '') + formatPHP(profit);
        if (profitMarginEl) profitMarginEl.textContent = `${marginPct >= 0 ? '+' : ''}${marginPct.toFixed(1)}%`;

        // Allocation bar
        setEl('radarAllocLabel', `${primaryAllocPct.toFixed(0)}% Primary${otherAllocPct > 0 ? ` / ${otherAllocPct.toFixed(0)}% Split` : ''}`);
        const barPrimary = document.getElementById('radarAllocPrimaryBar');
        const barOther = document.getElementById('radarAllocOtherBar');
        if (barPrimary) barPrimary.style.width = `${primaryAllocPct}%`;
        if (barOther) barOther.style.width = `${clampedOther}%`;

        const gradesSummaryEl = document.getElementById('radarGradesSummary');
        if (gradesSummaryEl) {
            const notes = [];
            if (qualityGrades.length > 0) {
                notes.push(`Shared-recipe grade(s): ${qualityGrades.join(', ')}`);
            }
            if (byProducts.length > 0) {
                notes.push(`Co/By-product(s): ${byProducts.join(', ')}`);
            }
            gradesSummaryEl.textContent = notes.join(' \u2022 ');
        }

        if (otherAllocPct > 100) {
            if (healthTag) {
                healthTag.className = 'bom-profit-pill unprofitable';
                healthTag.textContent = 'Alloc > 100%';
            }
            if (banner) banner.className = 'bom-radar-banner is-deficit';
            if (bannerIcon) bannerIcon.className = 'ph ph-warning-circle';
            if (bannerText) bannerText.textContent = `Co-Product / By-Product allocation sums to ${otherAllocPct.toFixed(1)}%, exceeding 100%.`;
        } else if (sellingPrice === 0) {
            if (grossProfitEl) grossProfitEl.style.color = '#64748b';
            if (profitMarginEl) profitMarginEl.style.color = '#64748b';
            if (healthTag) {
                healthTag.className = 'bom-profit-pill';
                healthTag.style.background = '#e2e8f0';
                healthTag.style.color = '#475569';
                healthTag.textContent = 'No Price';
            }
            if (banner) banner.className = 'bom-radar-banner is-neutral';
            if (bannerIcon) bannerIcon.className = 'ph ph-info';
            if (bannerText) bannerText.textContent = `Unit recipe cost is ${formatPHP(primaryUnitCost)}. Set a selling price in Item Master or Optional Parameters.`;
        } else if (profit >= 0 && marginPct >= 20) {
            if (grossProfitEl) grossProfitEl.style.color = '#059669';
            if (profitMarginEl) profitMarginEl.style.color = '#059669';
            if (healthTag) {
                healthTag.className = 'bom-profit-pill profitable';
                healthTag.style.background = '';
                healthTag.style.color = '';
                healthTag.textContent = 'Healthy Margin';
            }
            if (banner) banner.className = 'bom-radar-banner is-profit';
            if (bannerIcon) bannerIcon.className = 'ph ph-trend-up';
            if (bannerText) bannerText.textContent = `Profitable: Earning ${formatPHP(profit)} (${marginPct.toFixed(1)}%) per unit.`;
        } else if (profit >= 0) {
            if (grossProfitEl) grossProfitEl.style.color = '#d97706';
            if (profitMarginEl) profitMarginEl.style.color = '#d97706';
            if (healthTag) {
                healthTag.className = 'bom-profit-pill low-margin';
                healthTag.style.background = '';
                healthTag.style.color = '';
                healthTag.textContent = 'Low Margin';
            }
            if (banner) banner.className = 'bom-radar-banner is-warning';
            if (bannerIcon) bannerIcon.className = 'ph ph-warning';
            if (bannerText) bannerText.textContent = `Tight Margin: Only ${formatPHP(profit)} (${marginPct.toFixed(1)}%) per unit.`;
        } else {
            if (grossProfitEl) grossProfitEl.style.color = '#dc2626';
            if (profitMarginEl) profitMarginEl.style.color = '#dc2626';
            if (healthTag) {
                healthTag.className = 'bom-profit-pill unprofitable';
                healthTag.style.background = '';
                healthTag.style.color = '';
                healthTag.textContent = 'At Deficit';
            }
            if (banner) banner.className = 'bom-radar-banner is-deficit';
            if (bannerIcon) bannerIcon.className = 'ph ph-warning-circle';
            if (bannerText) bannerText.textContent = `Deficit: Cost (${formatPHP(primaryUnitCost)}) exceeds price (${formatPHP(sellingPrice)}).`;
        }

        if (dom.footerStatusText) {
            dom.footerStatusText.textContent = hasUomWarning
                ? 'Notice: One or more UOMs have no direct conversion link (1:1 fallback applied). You can still save.'
                : 'Ready to save BOM configuration to database.';
        }
    };

    // =========================================================================
    // 8. DIRECTORY RENDERING & KPI UPDATES
    // =========================================================================
    function updateKpis(allBoms) {
        const total = allBoms.length;
        let marginSum = 0;
        let pricedCount = 0;
        let multiOutputCount = 0;
        let alertCount = 0;

        allBoms.forEach(b => {
            const sp = Number(b.selling_price || 0);
            const margin = Number(b.margin_percentage || 0);
            if (sp > 0) {
                marginSum += margin;
                pricedCount++;
            }
            if (Array.isArray(b.outputs) && b.outputs.length > 0) {
                multiOutputCount++;
            }
            if (b.has_uom_warning || (sp > 0 && margin < 20)) {
                alertCount++;
            }
        });

        const avgMargin = pricedCount > 0 ? (marginSum / pricedCount) : 0;

        const setEl = (id, text) => { const el = document.getElementById(id); if (el) el.textContent = text; };
        setEl('kpiTotalBoms', String(total));
        setEl('kpiAvgMargin', `${avgMargin.toFixed(1)}%`);
        setEl('kpiMultiOutputBoms', String(multiOutputCount));
        setEl('kpiAlertCount', String(alertCount));
        if (dom.tabDirCount) dom.tabDirCount.textContent = String(total);

        document.getElementById('kpiCardTotal')?.classList.toggle('is-active-filter', window.BomStore.statusFilter === 'ALL');
        document.getElementById('kpiCardMargin')?.classList.toggle('is-active-filter', window.BomStore.statusFilter === 'HEALTHY');
        document.getElementById('kpiCardMulti')?.classList.toggle('is-active-filter', window.BomStore.statusFilter === 'MULTI_OUTPUT');
        document.getElementById('kpiCardAlerts')?.classList.toggle('is-active-filter', window.BomStore.statusFilter === 'ALERT');
    }

    window.renderBomDirectory = function () {
        if (!dom.tbody) return;
        const boms = window.BomStore.boms || [];
        updateKpis(boms);

        const q = String(window.BomStore.searchQuery || '').trim().toLowerCase();
        const catFilter = window.BomStore.categoryFilter || 'ALL';
        const statusFilter = window.BomStore.statusFilter || 'ALL';

        const filtered = boms.filter(b => {
            if (catFilter !== 'ALL' && b.category !== catFilter) return false;

            const sp = Number(b.selling_price || 0);
            const margin = Number(b.margin_percentage || 0);
            const hasOutputs = Array.isArray(b.outputs) && b.outputs.length > 0;
            const hasAlert = Boolean(b.has_uom_warning) || (sp > 0 && margin < 20);

            if (statusFilter === 'HEALTHY' && !(sp > 0 && margin >= 20)) return false;
            if (statusFilter === 'MULTI_OUTPUT' && !hasOutputs) return false;
            if (statusFilter === 'ALERT' && !hasAlert) return false;

            if (!q) return true;
            const hay = [
                b.item_name,
                b.sku,
                b.bom_code,
                b.category,
                ...(b.outputs || []).map(o => `${o.name} ${o.sku}`),
            ].join(' ').toLowerCase();
            return hay.includes(q);
        });

        if (dom.countPill) {
            dom.countPill.textContent = `${filtered.length} ${filtered.length === 1 ? 'recipe' : 'recipes'}`;
        }

        if (filtered.length === 0) {
            dom.tbody.innerHTML = `
                <tr>
                    <td colspan="8" style="text-align: center; padding: 38px 18px; color: #64748b;">
                        <div style="display: flex; flex-direction: column; align-items: center; gap: 8px;">
                            <i class="ph ph-cooking-pot" style="font-size: 30px; color: #94a3b8;" aria-hidden="true"></i>
                            <div style="font-size: 14px; font-weight: 700; color: #0f172a;">No BOM configurations found</div>
                            <div style="font-size: 12.5px; max-width: 380px;">
                                Click <strong>New BOM</strong> to create a recipe blueprint for your finished goods, quality grades, or by-products.
                            </div>
                        </div>
                    </td>
                </tr>
            `;
            return;
        }

        let html = '';
        filtered.forEach(bom => {
            const isExpanded = window.BomStore.expandedBomIds.has(Number(bom.id));
            const sp = Number(bom.selling_price || 0);
            const uc = Number(bom.unit_cost || 0);
            const margin = Number(bom.margin_percentage || 0);
            const outputs = Array.isArray(bom.outputs) ? bom.outputs : [];
            const gradeCount = outputs.filter(o => o.output_type === 'QUALITY_GRADE').length;
            const byProdCount = outputs.filter(o => o.output_type !== 'QUALITY_GRADE').length;

            let marginPill = '';
            if (sp === 0) {
                marginPill = `<span class="bom-profit-pill" style="background: #f1f5f9; color: #475569;">No Price</span>`;
            } else if (margin >= 20) {
                marginPill = `<span class="bom-profit-pill profitable">+${margin.toFixed(1)}% Healthy</span>`;
            } else if (margin >= 0) {
                marginPill = `<span class="bom-profit-pill low-margin">+${margin.toFixed(1)}% Low</span>`;
            } else {
                marginPill = `<span class="bom-profit-pill unprofitable">${margin.toFixed(1)}% Deficit</span>`;
            }

            const uomBadge = bom.has_uom_warning
                ? `<span class="bom-uom-warn-badge" title="Contains unlinked UOM conversion (1:1 fallback)"><i class="ph ph-warning" aria-hidden="true"></i> UOM Link</span>`
                : '';

            html += `
                <tr class="bom-row">
                    <td>
                        <button type="button" class="bom-expand-btn ${isExpanded ? 'is-expanded' : ''}" onclick="toggleBomBreakdown(${bom.id})" title="Toggle breakdown">
                            <i class="ph ph-caret-down" aria-hidden="true"></i>
                        </button>
                    </td>
                    <td>
                        <div class="bom-product-title-group">
                            <div class="bom-product-icon"><i class="ph ph-cooking-pot" aria-hidden="true"></i></div>
                            <div style="min-width: 0;">
                                <div class="bom-product-name" title="${escapeHtml(bom.item_name)}">${escapeHtml(bom.item_name)}</div>
                                <div class="bom-product-meta">
                                    <span class="bom-product-sku">${escapeHtml(bom.sku)}</span>
                                    <span class="bom-product-sku">${escapeHtml(bom.bom_code)}</span>
                                    ${gradeCount > 0 ? `<span class="bom-role-pill is-grade">+${gradeCount} Grade${gradeCount > 1 ? 's' : ''}</span>` : ''}
                                    ${byProdCount > 0 ? `<span class="bom-role-pill is-byproduct">+${byProdCount} Output${byProdCount > 1 ? 's' : ''}</span>` : ''}
                                    ${uomBadge}
                                </div>
                            </div>
                        </div>
                    </td>
                    <td>${escapeHtml(bom.category || 'House Recipe')}</td>
                    <td><strong>${formatQty(bom.yield_quantity || 1)}</strong> ${escapeHtml(bom.uom || 'PCS')}</td>
                    <td class="td-right"><strong>${formatPHP(uc)}</strong></td>
                    <td class="td-right">${formatPHP(sp)}</td>
                    <td>${marginPill}</td>
                    <td class="td-right">
                        <div class="bom-row-actions">
                            <button type="button" class="bom-icon-action-btn" onclick="openBomConfigure(${bom.id})" title="Configure BOM">
                                <i class="ph ph-sliders-horizontal" aria-hidden="true"></i>
                            </button>
                            <button type="button" class="bom-icon-action-btn" onclick="cloneBomToProduct(${bom.id})" title="Clone recipe to another product">
                                <i class="ph ph-copy" aria-hidden="true"></i>
                            </button>
                            <button type="button" class="bom-icon-action-btn is-danger" onclick="handleDeleteBom(${bom.id})" title="Delete BOM">
                                <i class="ph ph-trash" aria-hidden="true"></i>
                            </button>
                        </div>
                    </td>
                </tr>
                <tr class="bom-breakdown-row ${isExpanded ? '' : 'is-hidden'}">
                    <td colspan="8" style="padding: 0;">
                        <div class="bom-breakdown-box">
                            <div>
                                <div class="bom-breakdown-header">
                                    <span class="bom-breakdown-title"><i class="ph ph-flask" aria-hidden="true"></i> Raw Materials (${(bom.ingredients || []).length})</span>
                                    <span style="font-size: 11.5px; color: #64748b;">Batch Cost: <strong>${formatPHP(bom.total_cost || 0)}</strong> (Labor: ${formatPHP(bom.labor_cost || 0)} + Overhead: ${formatPHP(bom.overhead_cost || 0)})</span>
                                </div>
                                <table class="bom-subtable">
                                    <thead>
                                        <tr>
                                            <th>Ingredient</th>
                                            <th>SKU</th>
                                            <th>Qty</th>
                                            <th>UOM</th>
                                            <th>Waste %</th>
                                            <th style="text-align: right;">Unit Cost</th>
                                            <th style="text-align: right;">Line Cost</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        ${(bom.ingredients || []).map(ing => `
                                            <tr>
                                                <td><strong>${escapeHtml(ing.name)}</strong></td>
                                                <td><code>${escapeHtml(ing.sku)}</code></td>
                                                <td>${formatQty(ing.quantity)}</td>
                                                <td>${escapeHtml(ing.uom)}</td>
                                                <td>${Number(ing.waste_percentage || 0).toFixed(1)}%</td>
                                                <td style="text-align: right;">${formatUnitCostPHP(ing.unit_cost)} <span style="color:#64748b;font-size:10.5px;">/${escapeHtml(ing.uom)}</span></td>
                                                <td style="text-align: right;"><strong>${formatPHP(ing.total_cost)}</strong></td>
                                            </tr>
                                        `).join('')}
                                    </tbody>
                                </table>
                            </div>
                            ${outputs.length > 0 ? `
                                <div>
                                    <div class="bom-breakdown-header">
                                        <span class="bom-breakdown-title"><i class="ph ph-git-branch" aria-hidden="true"></i> Linked Quality Grades, Co-Products &amp; By-Products (${outputs.length})</span>
                                    </div>
                                    <table class="bom-subtable">
                                        <thead>
                                            <tr>
                                                <th>Role</th>
                                                <th>Output Item</th>
                                                <th>SKU</th>
                                                <th>Expected Qty</th>
                                                <th>UOM</th>
                                                <th style="text-align: right;">Cost Rule</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            ${outputs.map(out => {
                                                const rolePill = out.output_type === 'QUALITY_GRADE'
                                                    ? `<span class="bom-role-pill is-grade">Quality Grade (Same Recipe)</span>`
                                                    : (out.output_type === 'CO_PRODUCT'
                                                        ? `<span class="bom-role-pill is-coproduct">Co-Product</span>`
                                                        : `<span class="bom-role-pill is-byproduct">By-Product</span>`);
                                                const ruleText = out.output_type === 'QUALITY_GRADE'
                                                    ? `Same Unit Cost (${formatPHP(uc)})`
                                                    : `${Number(out.cost_allocation_pct || 0).toFixed(1)}% Batch Cost`;
                                                return `
                                                    <tr>
                                                        <td>${rolePill}</td>
                                                        <td><strong>${escapeHtml(out.name)}</strong></td>
                                                        <td><code>${escapeHtml(out.sku)}</code></td>
                                                        <td>${formatQty(out.expected_quantity)}</td>
                                                        <td>${escapeHtml(out.uom)}</td>
                                                        <td style="text-align: right;">${ruleText}</td>
                                                    </tr>
                                                `;
                                            }).join('')}
                                        </tbody>
                                    </table>
                                </div>
                            ` : ''}
                        </div>
                    </td>
                </tr>
            `;
        });

        dom.tbody.innerHTML = html;
    };

    window.toggleBomBreakdown = function (bomId) {
        const id = Number(bomId);
        if (window.BomStore.expandedBomIds.has(id)) {
            window.BomStore.expandedBomIds.delete(id);
        } else {
            window.BomStore.expandedBomIds.add(id);
        }
        renderBomDirectory();
    };

    window.toggleAllBomBreakdowns = function () {
        const allIds = window.BomStore.boms.map(b => Number(b.id));
        const anyCollapsed = allIds.some(id => !window.BomStore.expandedBomIds.has(id));
        const icon = document.getElementById('iconExpandAllBoms');
        const label = document.getElementById('textExpandAllBoms');

        if (anyCollapsed) {
            allIds.forEach(id => window.BomStore.expandedBomIds.add(id));
            if (icon) icon.className = 'ph ph-arrows-in-line-vertical';
            if (label) label.textContent = 'Collapse All';
        } else {
            window.BomStore.expandedBomIds.clear();
            if (icon) icon.className = 'ph ph-arrows-out-line-vertical';
            if (label) label.textContent = 'Expand All';
        }
        renderBomDirectory();
    };

    window.handleBomCategoryFilter = function (val) {
        window.BomStore.categoryFilter = val || 'ALL';
        renderBomDirectory();
    };

    window.handleBomStatusFilter = function (val) {
        window.BomStore.statusFilter = val || 'ALL';
        if (dom.statusFilter && dom.statusFilter.value !== window.BomStore.statusFilter) {
            dom.statusFilter.value = window.BomStore.statusFilter;
        }
        renderBomDirectory();
    };

    // =========================================================================
    // 9. ASYNC DB SAVE & DELETE (Pessimistic Locking)
    // =========================================================================
    window.handleSaveBom = async function (event) {
        event.preventDefault();

        const finishedItemId = Number(dom.primaryItemId?.value || 0);
        if (!finishedItemId) {
            showBomToast('Please select a Finished Product using the Item Picker.', 'error');
            dom.primaryItemTrigger?.focus();
            return;
        }

        const yieldQty = parseFloat(dom.batchYield?.value);
        if (!yieldQty || yieldQty <= 0) {
            showBomToast('Batch Yield Qty must be greater than 0.', 'error');
            dom.batchYield?.focus();
            return;
        }

        const ingredients = [];
        let invalidIngredient = false;
        dom.ingredientContainer?.querySelectorAll('tr').forEach(row => {
            const rawItemId = Number(row.dataset.itemId || 0);
            const qty = parseFloat(row.querySelector('.ing-qty-input')?.value);
            const uom = String(row.querySelector('.ing-uom-select')?.value || 'PCS').toUpperCase();
            const wastePct = parseFloat(row.querySelector('.ing-waste-input')?.value) || 0;

            if (!rawItemId || !qty || qty <= 0) {
                invalidIngredient = true;
                return;
            }
            ingredients.push({
                raw_item_id: rawItemId,
                quantity: qty,
                uom,
                waste_percentage: wastePct,
            });
        });

        if (ingredients.length === 0 || invalidIngredient) {
            showBomToast('Please select valid catalog items and quantities (> 0) for every ingredient row.', 'error');
            return;
        }

        const outputs = [];
        let invalidOutput = false;
        let coProductAllocSum = 0;
        dom.outputContainer?.querySelectorAll('tr').forEach(row => {
            const role = row.querySelector('.out-role-select')?.value || 'BY_PRODUCT';
            const outItemId = Number(row.dataset.itemId || 0);
            const expQty = parseFloat(row.querySelector('.out-qty-input')?.value);
            const uom = String(row.querySelector('.out-uom-select')?.value || 'PCS').toUpperCase();
            const allocPct = role === 'QUALITY_GRADE'
                ? 0
                : (parseFloat(row.querySelector('.out-alloc-input')?.value) || 0);

            if (!outItemId || !expQty || expQty <= 0) {
                invalidOutput = true;
                return;
            }
            if (role === 'CO_PRODUCT') coProductAllocSum += allocPct;

            outputs.push({
                output_type: role,
                output_item_id: outItemId,
                expected_quantity: expQty,
                uom,
                cost_allocation_pct: allocPct,
                shares_same_recipe: role === 'QUALITY_GRADE',
            });
        });

        if (invalidOutput) {
            showBomToast('Please select an Output Item and valid Expected Qty (> 0) for each additional output row, or remove unused rows.', 'error');
            return;
        }
        if (coProductAllocSum > 100.0001) {
            showBomToast('Co-Product Cost Allocation % cannot exceed 100%.', 'error');
            return;
        }

        const payload = {
            id: window.BomStore.editingBomId || null,
            finished_item_id: finishedItemId,
            uom: String(dom.yieldUom?.value || 'PCS').toUpperCase(),
            yield_quantity: yieldQty,
            labor_cost: parseFloat(dom.laborCost?.value) || 0,
            overhead_cost: parseFloat(dom.overheadCost?.value) || 0,
            selling_price: dom.sellingPrice?.value !== '' ? (parseFloat(dom.sellingPrice.value) || 0) : null,
            prep_time_minutes: parseInt(dom.prepMinutes?.value, 10) || 30,
            shelf_life_days: parseInt(dom.shelfLifeDays?.value, 10) || 7,
            explode_on_sale: Boolean(dom.explodeOnSale?.checked),
            instructions: dom.instructions?.value || null,
            has_uom_warning: Boolean(window.BomStore.hasAnyUomWarning),
            ingredients,
            outputs,
        };

        // Pessimistic Lock
        const origText = dom.btnSaveBomText ? dom.btnSaveBomText.textContent : 'Save BOM Configuration';
        if (dom.btnSaveBom) dom.btnSaveBom.disabled = true;
        if (dom.btnSaveBomText) dom.btnSaveBomText.textContent = 'Saving...';

        try {
            const resp = await fetch(cfgRoutes.save || '/inventory/api/boms', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': cfg.csrfToken || document.querySelector('meta[name="csrf-token"]')?.content || '',
                },
                body: JSON.stringify(payload),
            });
            const data = await resp.json();
            if (!resp.ok || !data.success) {
                throw new Error(data.message || 'Failed to save BOM configuration.');
            }

            const savedBom = data.bom;
            const existingIdx = window.BomStore.boms.findIndex(b => Number(b.id) === Number(savedBom.id));
            if (existingIdx !== -1) {
                window.BomStore.boms[existingIdx] = savedBom;
            } else {
                window.BomStore.boms.unshift(savedBom);
            }
            window.BomStore.expandedBomIds.add(Number(savedBom.id));

            showBomToast(data.message || 'BOM configuration saved!', 'success');
            if (window.BomStore.hasAnyUomWarning) {
                showBomToast('Saved with unlinked UOM notice (1:1 fallback applied).', 'warning');
            }

            renderBomDirectory();
            switchBomWorkspace('directory');
        } catch (err) {
            showBomToast(err.message || 'Network error saving BOM.', 'error');
        } finally {
            if (dom.btnSaveBom) dom.btnSaveBom.disabled = false;
            if (dom.btnSaveBomText) dom.btnSaveBomText.textContent = origText;
        }
    };

    window.handleDeleteBom = async function (bomId) {
        const bom = window.BomStore.boms.find(b => Number(b.id) === Number(bomId));
        if (!bom) return;
        if (!window.confirm(`Delete BOM configuration "${bom.item_name}" (${bom.bom_code})?`)) {
            return;
        }

        try {
            const base = (cfgRoutes.deleteBase || '/inventory/api/boms').replace(/\/$/, '');
            const resp = await fetch(`${base}/${bomId}`, {
                method: 'DELETE',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': cfg.csrfToken || document.querySelector('meta[name="csrf-token"]')?.content || '',
                },
            });
            const data = await resp.json();
            if (!resp.ok || !data.success) {
                throw new Error(data.message || 'Unable to delete BOM.');
            }
            window.BomStore.boms = window.BomStore.boms.filter(b => Number(b.id) !== Number(bomId));
            window.BomStore.expandedBomIds.delete(Number(bomId));
            renderBomDirectory();
            showBomToast(`Deleted BOM "${bom.item_name}".`, 'success');
        } catch (err) {
            showBomToast(err.message || 'Failed to delete BOM.', 'error');
        }
    };

    // =========================================================================
    // 10. GLOBAL LISTENERS (Search, Picker Outside Click, Fixed UOM Menu, F2)
    // =========================================================================
    if (dom.searchInput) {
        dom.searchInput.addEventListener('input', (e) => {
            window.BomStore.searchQuery = e.target.value;
            renderBomDirectory();
        });
    }

    if (dom.pickerSearch) {
        dom.pickerSearch.addEventListener('input', (e) => {
            renderBomItemPickerList(e.target.value);
        });
        dom.pickerSearch.addEventListener('keydown', (e) => {
            const opts = dom.pickerList?.querySelectorAll('.bom-picker-opt') || [];
            if (e.key === 'Escape') {
                e.preventDefault();
                closeBomItemPicker();
                return;
            }
            if (opts.length === 0) return;
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                pickerState.focusedIndex = (pickerState.focusedIndex + 1) % opts.length;
                opts.forEach((o, i) => o.classList.toggle('is-focused', i === pickerState.focusedIndex));
                opts[pickerState.focusedIndex]?.scrollIntoView({ block: 'nearest' });
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                pickerState.focusedIndex = (pickerState.focusedIndex - 1 + opts.length) % opts.length;
                opts.forEach((o, i) => o.classList.toggle('is-focused', i === pickerState.focusedIndex));
                opts[pickerState.focusedIndex]?.scrollIntoView({ block: 'nearest' });
            } else if (e.key === 'Enter') {
                e.preventDefault();
                const activeOpt = opts[pickerState.focusedIndex >= 0 ? pickerState.focusedIndex : 0];
                const id = activeOpt?.getAttribute('data-item-id');
                if (id) selectBomItemFromPicker(Number(id));
            }
        });
    }

    document.addEventListener('click', (e) => {
        if (dom.pickerDropdown && !dom.pickerDropdown.hidden) {
            if (!dom.pickerDropdown.contains(e.target) && !e.target.closest?.('.bom-item-picker-trigger')) {
                closeBomItemPicker();
            }
        }
    });

    window.addEventListener('resize', () => closeBomItemPicker());
    document.addEventListener('keydown', (e) => {
        if (e.key === 'F2') {
            e.preventDefault();
            openBomConfigure('new');
        }
    });

    let lastPriceSyncMs = 0;
    async function syncLiveBomCatalogPrices() {
        const now = Date.now();
        if (now - lastPriceSyncMs < 3000) return;
        lastPriceSyncMs = now;
        try {
            const resp = await fetch(cfgRoutes.list || '/inventory/api/boms', {
                headers: { 'Accept': 'application/json' },
            });
            if (!resp.ok) return;
            const data = await resp.json();
            if (!data.success) return;

            if (Array.isArray(data.products)) {
                window.BomStore.products = data.products;
                window.BomStore.productById.clear();
                data.products.forEach(p => window.BomStore.productById.set(Number(p.id), p));
            }
            if (Array.isArray(data.boms)) {
                window.BomStore.boms = data.boms;
            }

            if (window.BomStore.activeWorkspace === 'configure') {
                const pId = Number(dom.primaryItemId?.value || 0);
                const livePrimary = pId ? window.BomStore.productById.get(pId) : null;
                if (livePrimary) {
                    updatePrimarySummaryChip(livePrimary);
                }
                recalculateBomFinancials();
            } else {
                renderBomDirectory();
            }
        } catch (err) {
            // Silent background refresh
        }
    }

    window.addEventListener('focus', syncLiveBomCatalogPrices);
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') syncLiveBomCatalogPrices();
    });

    // Initialize
    syncCategoryDropdown();
    renderBomDirectory();
    mountBomUomSelect(dom.yieldUom, 'PCS', handlePrimaryUomChange);
    if (window.UomRegistry && typeof window.UomRegistry.load === 'function') {
        window.UomRegistry.load().then(() => {
            if (window.BomStore.activeWorkspace === 'configure') {
                recalculateBomFinancials();
            }
        });
    }
})();
