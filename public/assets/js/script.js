/**
 * Global Top-Layer Portal Utility for Dropdowns & Popovers
 * Moves floating popovers to document.body at fixed coordinates so parent
 * overflow:hidden or sticky stacking contexts never clip or obscure them.
 */
window.RmsTopLayer = (function () {
    function computePosition(el, triggerEl, opts = {}) {
        if (!el || !triggerEl) return;
        const rect = triggerEl.getBoundingClientRect();
        if (!triggerEl.isConnected || (rect.width === 0 && rect.height === 0)) return;
        const align = opts.align || 'left';
        const gap = Number.isFinite(opts.gap) ? opts.gap : 6;
        const minW = Number(opts.minWidth || 260);
        const maxW = Number(opts.maxWidth || 460);
        const width = Math.min(Math.max(minW, rect.width), maxW, Math.max(220, window.innerWidth - 16));
        const maxH = Number(opts.maxHeight || 340);
        const measuredH = Math.min(maxH, Math.max(180, el.offsetHeight || maxH));
        const spaceBelow = window.innerHeight - rect.bottom;
        const top = (spaceBelow < measuredH && rect.top > spaceBelow)
            ? Math.max(8, rect.top - measuredH - gap)
            : Math.max(8, Math.min(window.innerHeight - measuredH - 8, rect.bottom + gap));
        let left = align === 'right' ? (rect.right - width) : rect.left;
        left = Math.max(8, Math.min(left, window.innerWidth - width - 8));

        el.style.position = 'fixed';
        el.style.top = `${top}px`;
        el.style.left = `${left}px`;
        el.style.right = 'auto';
        el.style.bottom = 'auto';
        el.style.width = `${width}px`;
        el.style.zIndex = '2147483000';
    }

    return {
        attach(el, triggerEl, opts = {}) {
            if (!el || !triggerEl) return;
            if (!el._rmsOrigParent && el.parentElement && el.parentElement !== document.body) {
                el._rmsOrigParent = el.parentElement;
                el._rmsOrigNextSibling = el.nextSibling;
            }
            if (el.parentElement !== document.body) {
                document.body.appendChild(el);
            }
            computePosition(el, triggerEl, opts);
            if (typeof window.requestAnimationFrame === 'function') {
                window.requestAnimationFrame(() => computePosition(el, triggerEl, opts));
            }
        },
        reposition(el, triggerEl, opts = {}) {
            computePosition(el, triggerEl, opts);
        },
        detach(el) {
            if (!el) return;
            el.style.position = '';
            el.style.top = '';
            el.style.left = '';
            el.style.right = '';
            el.style.bottom = '';
            el.style.width = '';
            el.style.zIndex = '';
            if (el._rmsOrigParent && el._rmsOrigParent.isConnected) {
                if (el._rmsOrigNextSibling && el._rmsOrigNextSibling.parentElement === el._rmsOrigParent) {
                    el._rmsOrigParent.insertBefore(el, el._rmsOrigNextSibling);
                } else {
                    el._rmsOrigParent.appendChild(el);
                }
            }
        }
    };
})();

document.addEventListener('DOMContentLoaded', () => {
    // One-time browser localStorage cleanup for legacy Inventory & Purchase mockup data
    try {
        if (!localStorage.getItem('rms_inv_purch_clean_slate_v1')) {
            [
                'rms_inventory_products', 'rms_product_categories', 'rms_category_info',
                'rms_category_nodes', 'rms_boms', 'rms_vendor_database_v6',
                'rms_vendor_database_v5', 'rms_vendor_database_v4', 'rms_vendor_database_v3',
                'rms_purchase_orders', 'rms_rfq_directory', 'rms_deleted_po_numbers',
                'rms_po_payments', 'rms_procurement_audit_trail', 'rms_inv_warehouses_v1',
                'rms_inv_storage_areas_v1', 'rms_inv_movement_types_v2', 'rms_warehouses_v1',
                'rms_storage_areas_v1', 'rms_movement_supply_flows_v1',
                'rms_grn_draft_v1', 'rms_stock_out_draft_v1'
            ].forEach(k => localStorage.removeItem(k));
            localStorage.setItem('rms_inv_purch_clean_slate_v1', '1');
        }
    } catch (e) {}

    // Mobile sidebar toggle
    const mobileMenuBtn = document.querySelector('.mobile-menu-btn');
    const sidebar = document.querySelector('.sidebar');
    const overlay = document.querySelector('.sidebar-overlay');

    if (!sidebar) return;

    function toggleSidebar() {
        sidebar.classList.toggle('open');
        if (overlay) overlay.classList.toggle('active');
    }

    if (mobileMenuBtn) {
        mobileMenuBtn.onclick = toggleSidebar;
    }
    if (overlay) {
        overlay.onclick = toggleSidebar;
    }

    // Synchronize Rail Active Indicators (Clean up active items when sidebar is collapsed on non-module pages like Account Settings)
    function syncRailActiveState() {
        if (!sidebar) return;
        const isCollapsed = sidebar.classList.contains('collapsed');
        const isSettingsPage = document.body.classList.contains('page-account-settings') || 
                               window.location.pathname.includes('/account-settings');
        const isHomePage = window.location.pathname.endsWith('index.php') || 
                           window.location.pathname.endsWith('/rms/') || 
                           window.location.pathname.endsWith('/rms') ||
                           window.location.pathname === '/' ||
                           (document.querySelector('.brand-logo') && !document.querySelector('.breadcrumb-list'));

        if (isCollapsed) {
            if (isSettingsPage) {
                // On Account Settings, when collapsed, no rail item or submenu should remain active
                document.querySelectorAll('.rail-item').forEach(ri => ri.classList.remove('active'));
                document.querySelectorAll('.submenu').forEach(menu => menu.classList.remove('active'));
            } else if (isHomePage) {
                // On Home page, when collapsed, only Home icon is active
                document.querySelectorAll('.rail-item[data-target]').forEach(ri => ri.classList.remove('active'));
                document.querySelectorAll('.submenu').forEach(menu => menu.classList.remove('active'));
                const homeRail = document.querySelector('.rail-item[data-title="Home"]');
                if (homeRail) homeRail.classList.add('active');
            }
        }
    }

    // Dynamic Sidebar Toggle Icon & Tooltip Synchronizer
    function updateSidebarToggleIcon() {
        const headerToggle = document.querySelector('.header-sidebar-toggle');
        if (!headerToggle) return;
        
        const isCollapsed = sidebar.classList.contains('collapsed');
        const icon = headerToggle.querySelector('i');
        
        if (isCollapsed) {
            // Closed/collapsed state -> show menu icon to expand
            if (icon && !icon.classList.contains('ph-list')) {
                icon.className = 'ph ph-list';
            }
            headerToggle.setAttribute('data-tooltip', 'Expand Sidebar');
            headerToggle.setAttribute('aria-expanded', 'false');
            headerToggle.classList.add('collapsed-state');
            syncRailActiveState();
        } else {
            // Open/expanded state -> show left caret to collapse
            if (icon && !icon.classList.contains('ph-caret-left')) {
                icon.className = 'ph ph-caret-left';
            }
            headerToggle.setAttribute('data-tooltip', 'Collapse Sidebar');
            headerToggle.setAttribute('aria-expanded', 'true');
            headerToggle.classList.remove('collapsed-state');
        }
    }

    // Desktop & Header Sidebar Collapse Toggle
    const toggleBtns = document.querySelectorAll('.sidebar-toggle-btn');
    toggleBtns.forEach(btn => {
        btn.onclick = (e) => {
            e.preventDefault();
            e.stopPropagation();
            const isNowCollapsed = sidebar.classList.toggle('collapsed');
            
            // If expanding and there is no active submenu, default to HR Operations
            if (!isNowCollapsed && !document.querySelector('.submenu.active')) {
                const firstSubmenu = document.getElementById('submenu-hr');
                if (firstSubmenu) firstSubmenu.classList.add('active');
                const firstRail = document.querySelector('.rail-item[data-target="submenu-hr"]');
                if (firstRail) firstRail.classList.add('active');
            } else if (isNowCollapsed) {
                syncRailActiveState();
            }

            try {
                localStorage.setItem('rms_sidebar_collapsed', isNowCollapsed ? 'true' : 'false');
            } catch (err) {}
            updateSidebarToggleIcon();
        };
    });

    // Observe sidebar class mutations for reliable state sync across any trigger
    const sidebarObserver = new MutationObserver((mutations) => {
        for (const mutation of mutations) {
            if (mutation.type === 'attributes' && mutation.attributeName === 'class') {
                updateSidebarToggleIcon();
                break;
            }
        }
    });
    sidebarObserver.observe(sidebar, { attributes: true, attributeFilter: ['class'] });

    // Initial sync on DOM ready
    updateSidebarToggleIcon();

    // Submenu switching
    const railItems = document.querySelectorAll('.rail-item[data-target]');
    const submenus = document.querySelectorAll('.submenu');

    railItems.forEach(item => {
        item.onclick = (e) => {
            e.preventDefault();
            
            // Uncollapse if collapsed
            if (sidebar.classList.contains('collapsed')) {
                sidebar.classList.remove('collapsed');
            }
            try {
                localStorage.setItem('rms_sidebar_collapsed', 'false');
            } catch (err) {}

            // Update active state on rail items
            document.querySelectorAll('.rail-item').forEach(ri => ri.classList.remove('active'));
            item.classList.add('active');

            // Switch submenus
            const targetId = item.getAttribute('data-target');
            if (targetId) {
                submenus.forEach(menu => menu.classList.remove('active'));
                const targetMenu = document.getElementById(targetId);
                if (targetMenu) {
                    targetMenu.classList.add('active');
                }
            }
        };
    });

    // Dropdown Toggles (Accordion expansion with persistence across page/tab switching)
    const dropdownGroups = document.querySelectorAll('.nav-item-group');
    
    function getExpandedAccordionIds() {
        try {
            const raw = localStorage.getItem('rms_expanded_accordions');
            const arr = raw ? JSON.parse(raw) : [];
            return Array.isArray(arr) ? arr : [];
        } catch (e) {
            return [];
        }
    }

    function saveExpandedAccordionIds(ids) {
        try {
            localStorage.setItem('rms_expanded_accordions', JSON.stringify(ids));
        } catch (e) {}
    }

    dropdownGroups.forEach(group => {
        const subNav = group.nextElementSibling;
        if (subNav && subNav.classList.contains('sub-nav')) {
            group.onclick = (e) => {
                e.preventDefault();
                const isNowExpanded = subNav.classList.toggle('expanded');
                
                const btnIcon = group.querySelector('.add-btn i');
                if (btnIcon) {
                    if (isNowExpanded) {
                        btnIcon.classList.remove('ph-plus', 'ph-caret-down');
                        btnIcon.classList.add('ph-minus', 'ph-caret-up');
                    } else {
                        btnIcon.classList.remove('ph-minus', 'ph-caret-up');
                        btnIcon.classList.add('ph-plus', 'ph-caret-down');
                    }
                }

                // Persist state to localStorage so non-active groups stay open across tab/page switches
                const groupId = group.getAttribute('data-group-id');
                if (groupId) {
                    let currentIds = getExpandedAccordionIds();
                    if (isNowExpanded) {
                        if (!currentIds.includes(groupId)) {
                            currentIds.push(groupId);
                        }
                    } else {
                        currentIds = currentIds.filter(id => id !== groupId);
                    }
                    saveExpandedAccordionIds(currentIds);
                }
            };
        }
    });

    // Breadcrumb Dropdown Navigation Switcher (Hover & Click Support)
    const dropdownContainers = document.querySelectorAll('.breadcrumb-dropdown-container');
    const dropdownTriggers = document.querySelectorAll('.breadcrumb-btn, .breadcrumb-dropdown-btn, .breadcrumb-dropdown-toggle');
    
    dropdownContainers.forEach(container => {
        let hoverTimer = null;

        // Hover support with grace period so moving mouse into menu is seamless
        container.addEventListener('mouseenter', () => {
            if (hoverTimer) clearTimeout(hoverTimer);
            // Close other open dropdowns
            dropdownContainers.forEach(other => {
                if (other !== container && other.classList.contains('open')) {
                    other.classList.remove('open');
                    const otherBtn = other.querySelector('.breadcrumb-btn, .breadcrumb-dropdown-btn, .breadcrumb-dropdown-toggle');
                    if (otherBtn) otherBtn.setAttribute('aria-expanded', 'false');
                }
            });
            container.classList.add('open');
            const btn = container.querySelector('.breadcrumb-btn, .breadcrumb-dropdown-btn, .breadcrumb-dropdown-toggle');
            if (btn) btn.setAttribute('aria-expanded', 'true');
        });

        container.addEventListener('mouseleave', () => {
            hoverTimer = setTimeout(() => {
                container.classList.remove('open');
                const btn = container.querySelector('.breadcrumb-btn, .breadcrumb-dropdown-btn, .breadcrumb-dropdown-toggle');
                if (btn) btn.setAttribute('aria-expanded', 'false');
            }, 250); // 250ms grace buffer allows smooth diagonal cursor movement
        });
    });

    dropdownTriggers.forEach(triggerBtn => {
        triggerBtn.addEventListener('click', (e) => {
            e.preventDefault();
            e.stopPropagation();
            const container = triggerBtn.closest('.breadcrumb-dropdown-container');
            if (!container) return;
            
            // If already open (e.g. from hover), keep it locked open
            const wasOpen = container.classList.contains('open');
            
            // Close any other open dropdowns first
            dropdownContainers.forEach(c => {
                if (c !== container) {
                    c.classList.remove('open');
                    const btn = c.querySelector('.breadcrumb-btn, .breadcrumb-dropdown-btn, .breadcrumb-dropdown-toggle');
                    if (btn) btn.setAttribute('aria-expanded', 'false');
                }
            });
            
            if (wasOpen) {
                // If it was already opened, a click locks it open (or user can click outside to close)
                container.classList.add('open');
                triggerBtn.setAttribute('aria-expanded', 'true');
            } else {
                container.classList.add('open');
                triggerBtn.setAttribute('aria-expanded', 'true');
            }
        });
    });

    // Close breadcrumb dropdowns on click outside or Escape
    function closeAllBreadcrumbDropdowns() {
        document.querySelectorAll('.breadcrumb-dropdown-container.open').forEach(c => {
            c.classList.remove('open');
            const btn = c.querySelector('.breadcrumb-btn, .breadcrumb-dropdown-btn, .breadcrumb-dropdown-toggle');
            if (btn) btn.setAttribute('aria-expanded', 'false');
        });
    }

    document.addEventListener('click', (e) => {
        if (!e.target.closest('.breadcrumb-dropdown-container')) {
            closeAllBreadcrumbDropdowns();
        }
    });

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            closeAllBreadcrumbDropdowns();
        }
    });

    // Ensure clicking breadcrumbs never opens or interacts with sidebar
    const breadcrumbNav = document.querySelector('.breadcrumb-nav');
    if (breadcrumbNav) {
        breadcrumbNav.addEventListener('click', (e) => {
            // Do not stop propagation if an anchor link is being clicked
            if (!e.target.closest('a')) {
                e.stopPropagation();
            }
            if (sidebar && sidebar.classList.contains('open')) {
                sidebar.classList.remove('open');
                if (overlay) overlay.classList.remove('active');
            }
        });
    }

    // Deterministic Navigation Handlers:
    // 1) Breadcrumbs navigation -> sidebar must remain closed (collapsed)
    // 2) Sidebar navigation -> sidebar must remain opened (uncollapsed)
    document.addEventListener('click', (e) => {
        // Breadcrumb navigation link clicked -> sidebar remains closed
        const breadcrumbLink = e.target.closest('.breadcrumb-nav a, .breadcrumb-dropdown-menu a');
        if (breadcrumbLink) {
            try {
                localStorage.setItem('rms_sidebar_collapsed', 'true');
            } catch (err) {}
            return;
        }

        // Sidebar navigation link clicked
        const sidebarLink = e.target.closest('.sidebar a[href]');
        if (sidebarLink) {
            const href = sidebarLink.getAttribute('href');
            if (href && href !== '#' && !href.startsWith('javascript:')) {
                // If navigating to Home / index.php or Account Settings, collapse sidebar panel
                if (href.includes('account-settings') || href.endsWith('index.php') || href.endsWith('/rms/') || href.endsWith('/rms') || href === '/') {
                    try {
                        localStorage.setItem('rms_sidebar_collapsed', 'true');
                    } catch (err) {}
                    if (sidebar) sidebar.classList.add('collapsed');
                } else {
                    try {
                        localStorage.setItem('rms_sidebar_collapsed', 'false');
                    } catch (err) {}
                }
            }
        }
    }, true);

    // Sync state on back/forward cache navigation
    window.addEventListener('pageshow', () => {
        try {
            const isHomePage = window.location.pathname.endsWith('index.php') || 
                               window.location.pathname.endsWith('/rms/') || 
                               window.location.pathname.endsWith('/rms') ||
                               window.location.pathname === '/';
            const isSettingsPage = window.location.pathname.includes('/account-settings');
            if (isHomePage || isSettingsPage) {
                if (sidebar) sidebar.classList.add('collapsed');
                try { localStorage.setItem('rms_sidebar_collapsed', 'true'); } catch (err) {}
                updateSidebarToggleIcon();
                return;
            }

            const state = localStorage.getItem('rms_sidebar_collapsed');
            if (sidebar && state !== null) {
                if (state === 'true') {
                    sidebar.classList.add('collapsed');
                } else if (state === 'false') {
                    sidebar.classList.remove('collapsed');
                }
            }
            updateSidebarToggleIcon();
        } catch (err) {}
    });

    // User Profile Pop-up Menu Toggle
    const userProfileToggle = document.getElementById('userProfileToggle');
    const userProfilePopup = document.getElementById('userProfilePopup');

    if (userProfileToggle && userProfilePopup) {
        userProfileToggle.addEventListener('click', (e) => {
            // Prevent event if clicked on logout button form
            if (e.target.closest('#sidebarLogoutForm')) {
                return;
            }
            e.stopPropagation();
            const isOpen = userProfilePopup.classList.toggle('show');
            userProfileToggle.classList.toggle('open', isOpen);
            userProfileToggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
        });

        // Close on click outside
        document.addEventListener('click', (e) => {
            if (!userProfilePopup.contains(e.target) && !userProfileToggle.contains(e.target)) {
                userProfilePopup.classList.remove('show');
                userProfileToggle.classList.remove('open');
                userProfileToggle.setAttribute('aria-expanded', 'false');
            }
        });

        // Close on Escape key
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && userProfilePopup.classList.contains('show')) {
                userProfilePopup.classList.remove('show');
                userProfileToggle.classList.remove('open');
                userProfileToggle.setAttribute('aria-expanded', 'false');
            }
        });
    }

    // Toggle System Administration Accordion inside User Profile Pop-up
    window.togglePopupAdminGroup = function(e) {
        if (e) {
            e.preventDefault();
            e.stopPropagation();
        }
        const group = document.getElementById('popupAdminGroup');
        if (group) {
            group.classList.toggle('open');
        }
    };

    // Sync current header date badge with user local date
    const headerDateSpan = document.getElementById('currentHeaderDate');
    if (headerDateSpan) {
        try {
            const today = new Date();
            const dateStr = today.toLocaleDateString('en-US', {
                weekday: 'short',
                month: 'short',
                day: '2-digit',
                year: 'numeric'
            });
            headerDateSpan.textContent = dateStr;
        } catch (e) {}
    }

    // ============================================================
    // UNIVERSAL CUSTOM GLASSMORPHIC CALENDAR (85% Transparency)
    // ============================================================
    function initCustomDatePickers() {
        const dateInputs = document.querySelectorAll('input[type="date"]:not(.no-custom-datepicker)');
        
        let calendarPopup = document.getElementById('hrGlobalCalendarPopup');
        if (!calendarPopup) {
            calendarPopup = document.createElement('div');
            calendarPopup.id = 'hrGlobalCalendarPopup';
            calendarPopup.className = 'hr-custom-calendar-popup';
            document.body.appendChild(calendarPopup);
        }

        let activeInput = null;
        let viewDate = new Date();
        let selectedDate = null;

        const monthNames = [
            'January', 'February', 'March', 'April', 'May', 'June',
            'July', 'August', 'September', 'October', 'November', 'December'
        ];

        function renderCalendar() {
            const year = viewDate.getFullYear();
            const month = viewDate.getMonth();

            const firstDayIndex = new Date(year, month, 1).getDay(); // 0 = Sun
            const lastDayDate = new Date(year, month + 1, 0).getDate();
            const prevMonthLastDate = new Date(year, month, 0).getDate();

            const today = new Date();
            const isCurrentMonthView = today.getFullYear() === year && today.getMonth() === month;

            let daysHtml = '';

            // Previous month filler days
            for (let i = firstDayIndex - 1; i >= 0; i--) {
                const dayNum = prevMonthLastDate - i;
                daysHtml += `<div class="hr-cal-day-cell other-month" data-action="prev-month-day" data-day="${dayNum}">${dayNum}</div>`;
            }

            // Current month days
            for (let d = 1; d <= lastDayDate; d++) {
                const isToday = isCurrentMonthView && today.getDate() === d;
                const isSelected = selectedDate && 
                                   selectedDate.getFullYear() === year && 
                                   selectedDate.getMonth() === month && 
                                   selectedDate.getDate() === d;

                const classes = ['hr-cal-day-cell', 'current-month'];
                if (isToday) classes.push('today');
                if (isSelected) classes.push('selected');

                daysHtml += `<div class="${classes.join(' ')}" data-day="${d}">${d}</div>`;
            }

            // Next month filler days (fill up to complete weeks)
            const totalRendered = firstDayIndex + lastDayDate;
            const nextMonthDays = (totalRendered % 7 === 0) ? 0 : 7 - (totalRendered % 7);
            for (let n = 1; n <= nextMonthDays; n++) {
                daysHtml += `<div class="hr-cal-day-cell other-month" data-action="next-month-day" data-day="${n}">${n}</div>`;
            }

            calendarPopup.innerHTML = `
                <div class="hr-cal-header">
                    <div class="hr-cal-title-wrap">
                        <span class="hr-cal-month">${monthNames[month]}</span>
                        <span class="hr-cal-year">${year}</span>
                        <i class="ph ph-caret-down" style="font-size: 11px; color: #8b5cf6;"></i>
                    </div>
                    <div class="hr-cal-nav">
                        <button type="button" class="hr-cal-nav-btn prev" title="Previous Month">
                            <i class="ph ph-arrow-up"></i>
                        </button>
                        <button type="button" class="hr-cal-nav-btn next" title="Next Month">
                            <i class="ph ph-arrow-down"></i>
                        </button>
                    </div>
                </div>
                <div class="hr-cal-weekdays">
                    <span>Su</span><span>Mo</span><span>Tu</span><span>We</span><span>Th</span><span>Fr</span><span>Sa</span>
                </div>
                <div class="hr-cal-days-grid">
                    ${daysHtml}
                </div>
                <div class="hr-cal-footer">
                    <button type="button" class="hr-cal-action-btn clear-btn">Clear</button>
                    <button type="button" class="hr-cal-action-btn today-btn">Today</button>
                </div>
            `;

            // Month navigation
            calendarPopup.querySelector('.hr-cal-nav-btn.prev').onclick = (e) => {
                e.stopPropagation();
                viewDate.setMonth(viewDate.getMonth() - 1);
                renderCalendar();
            };

            calendarPopup.querySelector('.hr-cal-nav-btn.next').onclick = (e) => {
                e.stopPropagation();
                viewDate.setMonth(viewDate.getMonth() + 1);
                renderCalendar();
            };

            calendarPopup.querySelector('.clear-btn').onclick = (e) => {
                e.stopPropagation();
                if (activeInput) {
                    activeInput.value = '';
                    activeInput.dispatchEvent(new Event('input', { bubbles: true }));
                    activeInput.dispatchEvent(new Event('change', { bubbles: true }));
                    if (typeof activeInput.onchange === 'function') {
                        activeInput.onchange();
                    }
                }
                closeCalendar();
            };

            calendarPopup.querySelector('.today-btn').onclick = (e) => {
                e.stopPropagation();
                const now = new Date();
                selectDateAndClose(now.getFullYear(), now.getMonth(), now.getDate());
            };

            calendarPopup.querySelectorAll('.hr-cal-day-cell').forEach(cell => {
                cell.onclick = (e) => {
                    e.stopPropagation();
                    const day = parseInt(cell.getAttribute('data-day'));
                    const action = cell.getAttribute('data-action');
                    if (action === 'prev-month-day') {
                        viewDate.setMonth(viewDate.getMonth() - 1);
                        selectDateAndClose(viewDate.getFullYear(), viewDate.getMonth(), day);
                    } else if (action === 'next-month-day') {
                        viewDate.setMonth(viewDate.getMonth() + 1);
                        selectDateAndClose(viewDate.getFullYear(), viewDate.getMonth(), day);
                    } else {
                        selectDateAndClose(year, month, day);
                    }
                };
            });
        }

        function selectDateAndClose(y, m, d) {
            if (!activeInput) return;
            const mm = String(m + 1).padStart(2, '0');
            const dd = String(d).padStart(2, '0');
            const valStr = `${y}-${mm}-${dd}`;

            activeInput.value = valStr;
            activeInput.dispatchEvent(new Event('input', { bubbles: true }));
            activeInput.dispatchEvent(new Event('change', { bubbles: true }));
            if (typeof activeInput.onchange === 'function') {
                activeInput.onchange();
            }
            closeCalendar();
        }

        function openCalendar(input) {
            activeInput = input;
            const currentVal = input.value;
            if (currentVal && /^\d{4}-\d{2}-\d{2}$/.test(currentVal)) {
                const parts = currentVal.split('-');
                selectedDate = new Date(parseInt(parts[0]), parseInt(parts[1]) - 1, parseInt(parts[2]));
                viewDate = new Date(selectedDate);
            } else {
                selectedDate = null;
                viewDate = new Date();
            }

            renderCalendar();

            // Position popup relative to input
            const rect = input.getBoundingClientRect();
            calendarPopup.classList.add('show');
            calendarPopup.style.position = 'fixed';
            calendarPopup.style.zIndex = '99999999';

            const popupWidth = 290;
            let left = rect.left;
            let top = rect.bottom + 6;

            if (left + popupWidth > window.innerWidth - 10) {
                left = window.innerWidth - popupWidth - 14;
            }
            if (left < 10) left = 10;

            const popupHeight = 310;
            if (top + popupHeight > window.innerHeight && rect.top > popupHeight) {
                top = rect.top - popupHeight - 6;
            }

            calendarPopup.style.left = `${left}px`;
            calendarPopup.style.top = `${top}px`;
        }

        function closeCalendar() {
            calendarPopup.classList.remove('show');
            activeInput = null;
        }

        dateInputs.forEach(input => {
            if (input.dataset.customPickerInit) return;
            input.dataset.customPickerInit = 'true';

            // Convert to text with readonly to prevent native OS calendar popup
            input.type = 'text';
            input.readOnly = true;
            input.style.cursor = 'pointer';

            const wrap = document.createElement('div');
            wrap.className = 'hr-custom-date-wrap';
            input.parentNode.insertBefore(wrap, input);
            wrap.appendChild(input);

            const calIcon = document.createElement('i');
            calIcon.className = 'ph ph-calendar-blank hr-custom-date-icon';
            wrap.appendChild(calIcon);

            wrap.addEventListener('click', (e) => {
                e.preventDefault();
                e.stopPropagation();
                if (activeInput === input && calendarPopup.classList.contains('show')) {
                    closeCalendar();
                } else {
                    openCalendar(input);
                }
            });
        });

        document.addEventListener('click', (e) => {
            if (!calendarPopup.contains(e.target) && (!activeInput || !activeInput.closest('.hr-custom-date-wrap') || !activeInput.closest('.hr-custom-date-wrap').contains(e.target))) {
                closeCalendar();
            }
        });

        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') {
                closeCalendar();
            }
        });
    }

    // ============================================================
    // UNIVERSAL CUSTOM GLASSMORPHIC DROPDOWN (85% Transparency)
    // ============================================================
    function initCustomSelects() {
        const selects = document.querySelectorAll('select.hr-select, select.form-select, .hr-filter-form select, .hr-per-page-select');

        selects.forEach(select => {
            if (select.dataset.customSelectInit) return;
            select.dataset.customSelectInit = 'true';

            // Hide native select from view but keep accessible in form
            select.style.position = 'absolute';
            select.style.opacity = '0';
            select.style.pointerEvents = 'none';
            select.style.width = '0';
            select.style.height = '0';
            select.style.margin = '0';
            select.style.padding = '0';
            select.style.border = 'none';

            // Create custom wrapper
            const wrap = document.createElement('div');
            wrap.className = 'hr-custom-select-wrap';
            select.parentNode.insertBefore(wrap, select);
            wrap.appendChild(select);

            // Trigger button
            const trigger = document.createElement('div');
            trigger.className = 'hr-custom-select-trigger';
            trigger.setAttribute('tabindex', '0');
            trigger.setAttribute('role', 'button');
            trigger.setAttribute('aria-haspopup', 'listbox');

            const triggerText = document.createElement('span');
            triggerText.className = 'hr-select-trigger-text';

            const chevron = document.createElement('i');
            chevron.className = 'ph ph-caret-down hr-select-chevron';

            trigger.appendChild(triggerText);
            trigger.appendChild(chevron);
            wrap.appendChild(trigger);

            // Custom Menu with Integrated Search Bar
            const menu = document.createElement('div');
            menu.className = 'hr-custom-select-menu';
            menu.setAttribute('role', 'listbox');
            wrap.appendChild(menu);

            // Search Bar Container & Elements
            const searchWrap = document.createElement('div');
            searchWrap.className = 'hr-select-search-wrap';

            const searchIcon = document.createElement('i');
            searchIcon.className = 'ph ph-magnifying-glass hr-select-search-icon';

            const searchInput = document.createElement('input');
            searchInput.type = 'text';
            searchInput.className = 'hr-select-search-input';
            searchInput.setAttribute('autocomplete', 'off');
            searchInput.setAttribute('spellcheck', 'false');

            const clearBtn = document.createElement('button');
            clearBtn.type = 'button';
            clearBtn.className = 'hr-select-search-clear';
            clearBtn.innerHTML = '<i class="ph ph-x"></i>';
            clearBtn.style.display = 'none';

            searchWrap.appendChild(searchIcon);
            searchWrap.appendChild(searchInput);
            searchWrap.appendChild(clearBtn);

            // Container for list of options
            const optionsList = document.createElement('div');
            optionsList.className = 'hr-custom-select-options-list';

            // Empty search state
            const emptyState = document.createElement('div');
            emptyState.className = 'hr-select-empty-msg';
            emptyState.textContent = 'No matching options found';
            emptyState.style.display = 'none';

            menu.appendChild(searchWrap);
            menu.appendChild(optionsList);
            optionsList.appendChild(emptyState);

            searchWrap.addEventListener('click', (e) => e.stopPropagation());
            searchWrap.addEventListener('mousedown', (e) => e.stopPropagation());

            function checkShouldHaveSearch(opts) {
                // Ignore placeholder options when counting selectable choices
                const selectableOpts = opts.filter(o => o.value !== '' && !/--\s*Select/i.test(o.text));
                // No search bar if 3 or fewer options
                if (selectableOpts.length <= 3 || opts.length <= 3) {
                    return false;
                }
                return opts.length >= 4;
            }

            function filterOptions() {
                const query = (searchInput.value || '').toLowerCase().trim();
                clearBtn.style.display = query ? 'flex' : 'none';

                let visibleCount = 0;
                const terms = query ? query.split(/\s+/).filter(Boolean) : [];
                const optEls = optionsList.querySelectorAll('.hr-custom-select-option');
                optEls.forEach((optEl) => {
                    const text = (optEl.textContent || '').toLowerCase();
                    const val = (optEl.getAttribute('data-value') || '').toLowerCase();
                    const isPlaceholder = optEl.getAttribute('data-is-placeholder') === 'true';

                    let matches = false;
                    if (!query) {
                        matches = true;
                    } else if (isPlaceholder) {
                        matches = false;
                    } else {
                        const hay = text + ' ' + val;
                        matches = terms.every(term => hay.includes(term));
                    }

                    optEl.classList.toggle('hr-select-hidden', !matches);
                    optEl.hidden = !matches;
                    optEl.style.setProperty('display', matches ? 'flex' : 'none', 'important');
                    if (matches) visibleCount++;
                });

                emptyState.style.display = visibleCount === 0 ? 'block' : 'none';
            }

            searchInput.addEventListener('input', filterOptions);
            searchInput.addEventListener('keyup', filterOptions);
            searchInput.addEventListener('paste', () => setTimeout(filterOptions, 10));

            searchInput.addEventListener('click', (e) => e.stopPropagation());
            searchInput.addEventListener('mousedown', (e) => e.stopPropagation());

            clearBtn.addEventListener('click', (e) => {
                e.stopPropagation();
                searchInput.value = '';
                filterOptions();
                searchInput.focus();
            });

            searchInput.addEventListener('keydown', (e) => {
                e.stopPropagation();
                if (e.key === 'Escape') {
                    closeMenu();
                } else if (e.key === 'Tab') {
                    closeMenu();
                } else if (e.key === 'Enter') {
                    e.preventDefault();
                    const visibleOpts = Array.from(optionsList.querySelectorAll('.hr-custom-select-option'))
                        .filter(el => !el.classList.contains('hr-select-hidden') && !el.hidden && el.style.display !== 'none');
                    if (visibleOpts.length > 0) {
                        const target = (visibleOpts.length > 1 && visibleOpts[0].getAttribute('data-is-placeholder') === 'true' && searchInput.value.trim()) ? visibleOpts[1] : visibleOpts[0];
                        target.click();
                    }
                } else if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    const firstVisible = Array.from(optionsList.querySelectorAll('.hr-custom-select-option'))
                        .find(el => !el.classList.contains('hr-select-hidden') && !el.hidden && el.style.display !== 'none');
                    if (firstVisible) firstVisible.focus();
                }
            });

            function positionMenu() {
                const rect = trigger.getBoundingClientRect();
                menu.style.position = 'fixed';
                menu.style.minWidth = `${rect.width}px`;
                menu.style.width = 'max-content';
                const maxAvailableWidth = Math.min(window.innerWidth - 32, Math.max(rect.width, 360));
                menu.style.maxWidth = `${maxAvailableWidth}px`;
                
                // Measure actual rendered width of menu (never smaller than trigger width)
                const menuWidth = Math.max(menu.offsetWidth || 0, rect.width);
                
                // Align left with the trigger by default.
                // If it overflows viewport on the right, align with the trigger's right edge instead.
                let left = rect.left;
                if (left + menuWidth > window.innerWidth - 16) {
                    left = rect.right - menuWidth;
                }
                // Keep within screen edges
                if (left < 16) {
                    left = 16;
                }
                if (left + menuWidth > window.innerWidth - 16) {
                    left = Math.max(16, window.innerWidth - menuWidth - 16);
                }

                menu.style.left = `${left}px`;
                menu.style.overflowX = 'hidden';
                menu.style.zIndex = '99999999';

                const spaceBelow = window.innerHeight - rect.bottom;
                const menuHeight = Math.min(menu.scrollHeight || 260, 300);

                if (spaceBelow < menuHeight + 10 && rect.top > menuHeight) {
                    menu.style.top = 'auto';
                    menu.style.bottom = `${window.innerHeight - rect.top + 4}px`;
                } else {
                    menu.style.top = `${rect.bottom + 4}px`;
                    menu.style.bottom = 'auto';
                }
            }

            function closeMenu() {
                wrap.classList.remove('open');
                if (menu.parentNode === document.body) {
                    document.body.removeChild(menu);
                    wrap.appendChild(menu);
                }
                if (searchInput) {
                    searchInput.value = '';
                    filterOptions();
                }
            }

            function openMenu() {
                // Close all other open custom selects
                document.querySelectorAll('.hr-custom-select-wrap.open').forEach(w => {
                    if (w !== wrap && typeof w._closeCustomSelect === 'function') {
                        w._closeCustomSelect();
                    }
                });

                // Sync trigger text with underlying select.selectedIndex if changed from outside
                const sel = select.options[select.selectedIndex];
                if (sel) {
                    triggerText.textContent = sel.text;
                }

                wrap.classList.add('open');
                document.body.appendChild(menu);
                positionMenu();

                // Reset search and auto-focus
                if (searchWrap.parentNode === menu && !searchWrap.hidden && searchWrap.style.display !== 'none') {
                    searchInput.value = '';
                    filterOptions();
                    setTimeout(() => {
                        searchInput.focus();
                    }, 40);
                }
            }

            wrap._closeCustomSelect = closeMenu;

            function updateOptions() {
                optionsList.innerHTML = '';
                optionsList.appendChild(emptyState);

                const options = Array.from(select.options);
                let selectedOpt = select.options[select.selectedIndex] || options[0];

                triggerText.textContent = selectedOpt ? selectedOpt.text : 'Select...';

                const hasSearch = checkShouldHaveSearch(options);
                if (hasSearch) {
                    if (searchWrap.parentNode !== menu) {
                        menu.insertBefore(searchWrap, optionsList);
                    }
                    searchWrap.classList.remove('is-hidden');
                    searchWrap.hidden = false;
                    searchWrap.style.setProperty('display', 'flex', 'important');
                } else {
                    if (searchWrap.parentNode === menu) {
                        menu.removeChild(searchWrap);
                    }
                    searchWrap.classList.add('is-hidden');
                    searchWrap.hidden = true;
                    searchWrap.style.setProperty('display', 'none', 'important');
                }

                if (hasSearch) {
                    let placeholderText = 'Search...';
                    if (options[0] && options[0].text && /--\s*Select/i.test(options[0].text)) {
                        const entityName = options[0].text.replace(/--/g, '').replace(/Select/i, '').trim();
                        if (entityName) placeholderText = `Search ${entityName.toLowerCase()}...`;
                    } else if (/employee|staff|member/i.test(select.name + ' ' + select.id)) {
                        placeholderText = 'Search employee...';
                    } else if (/department|dept/i.test(select.name + ' ' + select.id)) {
                        placeholderText = 'Search department...';
                    } else if (/branch/i.test(select.name + ' ' + select.id)) {
                        placeholderText = 'Search branch...';
                    } else if (/position|role|job/i.test(select.name + ' ' + select.id)) {
                        placeholderText = 'Search position...';
                    } else if (/company/i.test(select.name + ' ' + select.id)) {
                        placeholderText = 'Search company...';
                    }
                    searchInput.placeholder = placeholderText;
                }

                options.forEach((opt, idx) => {
                    const optEl = document.createElement('div');
                    optEl.className = 'hr-custom-select-option' + (opt.selected ? ' selected' : '');
                    optEl.setAttribute('role', 'option');
                    optEl.setAttribute('tabindex', '0');
                    optEl.setAttribute('data-value', opt.value);
                    if (idx === 0 && (!opt.value || /--\s*Select/i.test(opt.text))) {
                        optEl.setAttribute('data-is-placeholder', 'true');
                    }

                    const labelSpan = document.createElement('span');
                    labelSpan.textContent = opt.text;
                    optEl.appendChild(labelSpan);

                    if (opt.selected) {
                        const checkIcon = document.createElement('i');
                        checkIcon.className = 'ph ph-check hr-select-check';
                        optEl.appendChild(checkIcon);
                    }

                    optEl.onclick = (e) => {
                        e.stopPropagation();
                        select.selectedIndex = idx;
                        select.value = opt.value;
                        triggerText.textContent = opt.text;

                        optionsList.querySelectorAll('.hr-custom-select-option').forEach(el => {
                            el.classList.remove('selected');
                            const chk = el.querySelector('.hr-select-check');
                            if (chk) chk.remove();
                        });
                        optEl.classList.add('selected');
                        const chk = document.createElement('i');
                        chk.className = 'ph ph-check hr-select-check';
                        optEl.appendChild(chk);

                        closeMenu();

                        // Fire native change events
                        select.dispatchEvent(new Event('input', { bubbles: true }));
                        select.dispatchEvent(new Event('change', { bubbles: true }));
                        if (typeof select.onchange === 'function') {
                            select.onchange();
                        }
                    };

                    optEl.addEventListener('keydown', (e) => {
                        if (e.key === 'Enter' || e.key === ' ') {
                            e.preventDefault();
                            optEl.click();
                        } else if (e.key === 'ArrowDown') {
                            e.preventDefault();
                            let next = optEl.nextElementSibling;
                            while (next && (next.classList.contains('hr-select-hidden') || next.hidden || next.style.display === 'none')) {
                                next = next.nextElementSibling;
                            }
                            if (next && next.classList.contains('hr-custom-select-option')) {
                                next.focus();
                            }
                        } else if (e.key === 'ArrowUp') {
                            e.preventDefault();
                            let prev = optEl.previousElementSibling;
                            while (prev && (prev.classList.contains('hr-select-hidden') || prev.hidden || prev.style.display === 'none')) {
                                prev = prev.previousElementSibling;
                            }
                            if (prev && prev.classList.contains('hr-custom-select-option')) {
                                prev.focus();
                            } else if (hasSearch) {
                                searchInput.focus();
                            }
                        } else if (e.key === 'Escape') {
                            closeMenu();
                        }
                    });

                    optionsList.appendChild(optEl);
                });

                filterOptions();
            }

            updateOptions();

            // Observe direct option list changes in native select (coalesced via rAF for Low-Spec CPU)
            let selectRafId = null;
            const selectObserver = new MutationObserver(() => {
                if (selectRafId) cancelAnimationFrame(selectRafId);
                selectRafId = requestAnimationFrame(() => {
                    updateOptions();
                    selectRafId = null;
                });
            });
            selectObserver.observe(select, { childList: true });

            // Listen for external change events on native select to update trigger label
            select.addEventListener('change', () => {
                const cur = select.options[select.selectedIndex];
                if (cur) {
                    triggerText.textContent = cur.text;
                    optionsList.querySelectorAll('.hr-custom-select-option').forEach((el, idx) => {
                        if (idx === select.selectedIndex) {
                            el.classList.add('selected');
                            if (!el.querySelector('.hr-select-check')) {
                                const chk = document.createElement('i');
                                chk.className = 'ph ph-check hr-select-check';
                                el.appendChild(chk);
                            }
                        } else {
                            el.classList.remove('selected');
                            const chk = el.querySelector('.hr-select-check');
                            if (chk) chk.remove();
                        }
                    });
                }
            });

            // Toggle open
            trigger.onclick = (e) => {
                e.stopPropagation();
                if (wrap.classList.contains('open')) {
                    closeMenu();
                } else {
                    openMenu();
                }
            };

            // Keyboard navigation on trigger
            trigger.addEventListener('keydown', (e) => {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    trigger.click();
                } else if (e.key === 'Escape') {
                    closeMenu();
                } else if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    if (!wrap.classList.contains('open')) {
                        openMenu();
                    } else if (select.selectedIndex < select.options.length - 1) {
                        select.selectedIndex++;
                        updateOptions();
                        select.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                } else if (e.key === 'ArrowUp') {
                    e.preventDefault();
                    if (select.selectedIndex > 0) {
                        select.selectedIndex--;
                        updateOptions();
                        select.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                }
            });
        });

        // Close on click outside
        document.addEventListener('click', (e) => {
            if (!e.target.closest('.hr-custom-select-wrap') && !e.target.closest('.hr-custom-select-menu')) {
                document.querySelectorAll('.hr-custom-select-wrap.open').forEach(w => {
                    if (typeof w._closeCustomSelect === 'function') {
                        w._closeCustomSelect();
                    }
                });
            }
        });

        // Close on scroll so floating menu does not detach from trigger
        window.addEventListener('scroll', () => {
            document.querySelectorAll('.hr-custom-select-wrap.open').forEach(w => {
                if (typeof w._closeCustomSelect === 'function') {
                    w._closeCustomSelect();
                }
            });
        }, { passive: true });
    }

    // Initialize custom components
    initCustomDatePickers();
    initCustomSelects();

    window.initCustomDatePickers = initCustomDatePickers;
    window.initCustomSelects = initCustomSelects;

    // ============================================================
    // Universal Right Modal Controls (Click Outside & Escape Key)
    // ============================================================
    document.addEventListener('click', (e) => {
        if (e.target && e.target.classList.contains('hr-modal-overlay') && e.target.classList.contains('open')) {
            e.target.classList.remove('open');
        }
    });

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            const openModals = document.querySelectorAll('.hr-modal-overlay.open');
            openModals.forEach(m => m.classList.remove('open'));
        }
    });

    // Universal Modal Helper Functions
    window.openModal = function(id) {
        const m = document.getElementById(id);
        if (m) {
            m.classList.add('open');
            document.body.style.overflow = 'hidden';
            if (typeof initCustomSelects === 'function') {
                initCustomSelects();
            }
        }
    };
    window.closeModal = function(id) {
        const m = document.getElementById(id);
        if (m) {
            m.classList.remove('open');
            if (!document.querySelector('.hr-modal-overlay.open')) {
                document.body.style.overflow = '';
            }
        }
    };

    // -------------------------------------------------------------
    // Global SweetAlert2 Confirmation Dialog Helpers & Auto-Interceptor
    // -------------------------------------------------------------
    window.rmsConfirm = function(options = {}) {
        if (typeof Swal === 'undefined') {
            return Promise.resolve(confirm(options.text || options.title || 'Are you sure?'));
        }
        const isDanger = options.isDanger !== false;
        return Swal.fire({
            title: options.title || 'Are you sure?',
            html: options.html || options.text || '',
            icon: options.icon || (isDanger ? 'warning' : 'question'),
            showCancelButton: true,
            confirmButtonColor: options.confirmColor || (isDanger ? '#dc2626' : '#7c3aed'),
            cancelButtonColor: options.cancelColor || '#64748b',
            confirmButtonText: options.confirmText || (isDanger ? 'Yes, proceed' : 'Confirm'),
            cancelButtonText: options.cancelText || 'Cancel',
            reverseButtons: true,
            customClass: {
                popup: 'rms-swal-popup',
                confirmButton: isDanger ? 'swal2-danger' : ''
            }
        }).then(result => result.isConfirmed);
    };

    // Auto-upgrade native HTML forms with onsubmit="return confirm(...)"
    document.querySelectorAll('form[onsubmit*="confirm("]').forEach(function(form) {
        const onsubmitAttr = form.getAttribute('onsubmit') || '';
        const match = onsubmitAttr.match(/confirm\((?:'|")([^'"]+)(?:'|")\)/);
        if (match) {
            const promptMsg = match[1].replace(/\\'/g, "'").replace(/\\"/g, '"');
            form.removeAttribute('onsubmit');
            form.addEventListener('submit', function(e) {
                if (form.dataset.swalApproved === 'true') return;
                e.preventDefault();
                if (typeof Swal !== 'undefined') {
                    Swal.fire({
                        title: 'Are you sure?',
                        html: promptMsg,
                        icon: 'warning',
                        showCancelButton: true,
                        confirmButtonColor: '#dc2626',
                        cancelButtonColor: '#64748b',
                        confirmButtonText: 'Yes, Proceed',
                        cancelButtonText: 'Cancel',
                        reverseButtons: true,
                        customClass: {
                            confirmButton: 'swal2-danger'
                        }
                    }).then((result) => {
                        if (result.isConfirmed) {
                            form.dataset.swalApproved = 'true';
                            form.submit();
                        }
                    });
                } else if (confirm(promptMsg)) {
                    form.dataset.swalApproved = 'true';
                    form.submit();
                }
            });
        }
    });

    // Initialize Universal DataTables-style Table Sorter
    if (typeof window.initRmsTableSorting === 'function') {
        window.initRmsTableSorting();
    }
});

// =========================================================================
// Universal DataTables-Style Table Sorter for All RMS Tables
// =========================================================================
function initRmsTableSorting() {
    const tableSelectors = [
        'table.hr-table',
        'table.datatable',
        'table.table-sortable',
        'table.vendor-table',
        'table.rfq-table',
        'table.po-table',
        'table.stk-table',
        'table.bom-table',
        'table.inv-master-table',
        'table.hr-recent-table',
        'table.rms-table'
    ].join(', ');

    const tables = document.querySelectorAll(tableSelectors);

    tables.forEach(table => {
        // Skip tables explicitly marked as non-sortable or matrix grid schedules
        if (table.classList.contains('sched-matrix-table') || 
            table.classList.contains('no-sort') || 
            table.getAttribute('data-no-sort') === 'true' ||
            table.closest('.sched-matrix-wrapper') ||
            table.closest('.sched-matrix-container')) {
            return;
        }

        // Skip tables with their own custom sorting implementation
        if (table.getAttribute('data-custom-sort') === 'true' ||
            table.id === 'employeesDirectoryTable' ||
            table.id === 'companiesTable' ||
            table.id === 'documentsTable') {
            return;
        }

        const thead = table.querySelector('thead');
        const tbody = table.querySelector('tbody');
        if (!thead || !tbody) return;

        // Target last row of headers
        const headerRow = thead.querySelector('tr:last-child');
        if (!headerRow) return;

        const ths = Array.from(headerRow.querySelectorAll('th'));
        
        ths.forEach((th, colIndex) => {
            // Check if column is an action column or explicitly non-sortable
            const rawText = th.textContent.trim().toUpperCase();
            const actionLabels = ['ACTIONS', 'ACTION', 'WORKFLOW ACTIONS', 'MANUAL PUNCH', 'MANUAL', 'ADJUST', 'SELECT', 'ALL', '#', '', 'OPERATIONS', 'PREVIEW'];
            const isActionCol = th.classList.contains('no-sort') || 
                                th.classList.contains('non-sortable') ||
                                th.getAttribute('data-sortable') === 'false' ||
                                th.hasAttribute('onclick') ||
                                actionLabels.includes(rawText) ||
                                th.querySelector('input[type="checkbox"]');

            if (isActionCol) return;

            // Mark as sortable if not already
            if (!th.classList.contains('sortable')) {
                th.classList.add('sortable');
                th.setAttribute('title', `Click to sort by ${th.textContent.trim()} (Ascending / Descending)`);

                // If not already wrapped with sort-icon
                if (!th.querySelector('.sort-icon')) {
                    const currentHtml = th.innerHTML.trim();
                    th.innerHTML = `
                        <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px; width: 100%;">
                            <span>${currentHtml}</span>
                            <span style="display: inline-flex; align-items: center; flex-shrink: 0;">
                                <span class="sort-badge asc">ASC</span>
                                <span class="sort-badge desc">DESC</span>
                                <span class="sort-icon"><i class="ph ph-arrows-down-up"></i></span>
                            </span>
                        </div>
                    `;
                }
            }

            // Avoid attaching duplicate click listeners
            if (th.dataset.rmsSortBound === 'true') return;
            th.dataset.rmsSortBound = 'true';

            th.addEventListener('click', (e) => {
                // Don't trigger if clicked on an input, button, select, or link inside th
                if (e.target.closest('input, button, select, a, label')) return;

                // Cycle sort state: none -> asc -> desc -> none
                let currentDir = th.dataset.sortDir || 'none';
                let nextDir = 'asc';
                if (currentDir === 'asc') nextDir = 'desc';
                else if (currentDir === 'desc') nextDir = 'none';

                // Reset all other headers in this table
                ths.forEach(otherTh => {
                    otherTh.classList.remove('sorted-asc', 'sorted-desc');
                    otherTh.dataset.sortDir = 'none';
                    const icon = otherTh.querySelector('.sort-icon i');
                    if (icon) icon.className = 'ph ph-arrows-down-up';
                });

                if (nextDir !== 'none') {
                    th.classList.add(nextDir === 'asc' ? 'sorted-asc' : 'sorted-desc');
                    th.dataset.sortDir = nextDir;
                    const icon = th.querySelector('.sort-icon i');
                    if (icon) {
                        icon.className = nextDir === 'asc' ? 'ph ph-caret-up' : 'ph ph-caret-down';
                    }
                }

                // Perform sorting on tbody rows
                sortHtmlTable(table, tbody, colIndex, nextDir);
            });
        });
    });
}

window.initRmsTableSorting = initRmsTableSorting;

// Automatically run if script loads after DOM is ready
if (document.readyState === 'complete' || document.readyState === 'interactive') {
    setTimeout(initRmsTableSorting, 1);
}

function sortHtmlTable(table, tbody, colIndex, direction) {
    const allRows = Array.from(tbody.querySelectorAll('tr'));
    
    // Separate data rows from special empty/no-results rows
    const dataRows = [];
    const pinnedRows = [];

    allRows.forEach((row, idx) => {
        // Tag original index if not already
        if (typeof row._origSortIndex === 'undefined') {
            row._origSortIndex = idx;
        }

        const isPinned = row.classList.contains('no-results-row') ||
                         row.classList.contains('empty-row') ||
                         row.id === 'noEmpResultsRow' ||
                         row.querySelector('td[colspan]');

        if (isPinned) {
            pinnedRows.push(row);
        } else {
            dataRows.push(row);
        }
    });

    if (direction === 'none') {
        // Reset to original DOM order
        dataRows.sort((a, b) => a._origSortIndex - b._origSortIndex);
    } else {
        dataRows.sort((rowA, rowB) => {
            const cellA = rowA.children[colIndex];
            const cellB = rowB.children[colIndex];

            if (!cellA && !cellB) return 0;
            if (!cellA) return 1;
            if (!cellB) return -1;

            const valA = getCellSortValue(cellA);
            const valB = getCellSortValue(cellB);

            // Compare parsed values
            let cmp = 0;
            if (valA.type === 'number' && valB.type === 'number') {
                cmp = valA.value - valB.value;
            } else if (valA.type === 'date' && valB.type === 'date') {
                cmp = valA.value - valB.value;
            } else {
                cmp = String(valA.value).localeCompare(String(valB.value), undefined, { 
                    numeric: true, 
                    sensitivity: 'base' 
                });
            }

            return direction === 'asc' ? cmp : -cmp;
        });
    }

    // Re-append in sorted order
    dataRows.forEach(row => tbody.appendChild(row));
    pinnedRows.forEach(row => tbody.appendChild(row));

    // Dispatch custom event for views to listen to
    table.dispatchEvent(new CustomEvent('rmsTableSorted', {
        bubbles: true,
        detail: { table, tbody, colIndex, direction }
    }));

    // If table has custom filter / pagination callback, trigger it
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

function getCellSortValue(cell) {
    // 1. Check explicit data attributes
    const attrVal = cell.getAttribute('data-sort-value') || 
                    cell.getAttribute('data-sort') || 
                    cell.getAttribute('data-value') || 
                    cell.getAttribute('data-date') || 
                    cell.getAttribute('data-timestamp') || 
                    cell.getAttribute('data-id');
    if (attrVal !== null && attrVal !== '') {
        const num = Number(attrVal);
        if (!isNaN(num)) return { type: 'number', value: num };
        const d = Date.parse(attrVal);
        if (!isNaN(d)) return { type: 'date', value: d };
        return { type: 'text', value: attrVal.trim().toLowerCase() };
    }

    // 2. Check form inputs or selects inside cell
    const input = cell.querySelector('input, select');
    if (input && (input.type === 'text' || input.type === 'number' || input.tagName === 'SELECT')) {
        const v = (input.value || '').trim();
        const n = Number(v);
        if (!isNaN(n) && v !== '') return { type: 'number', value: n };
        return { type: 'text', value: v.toLowerCase() };
    }

    // 3. Extract plain text content
    let rawText = cell.innerText.trim();
    if (!rawText) return { type: 'text', value: '' };

    // Check for negative currency / accounting format: "(₱ 500.00)" or "(120.50)"
    let isNegative = false;
    if (/^\(.*\)$/.test(rawText)) {
        isNegative = true;
        rawText = rawText.replace(/^\(|\)$/g, '').trim();
    }

    // Check for currency or numeric with unit: e.g. "₱ 12,500.00", "8.5 hrs", "10%", "$45.00", "15 day(s)"
    const cleanedNumStr = rawText.replace(/[₱$,%\s]/g, '')
                                 .replace(/hrs?|days?|mins?|day\(s\)|hours?|staff|items?|pcs?|employees/gi, '')
                                 .trim();
    if (cleanedNumStr !== '' && !isNaN(Number(cleanedNumStr)) && /^[\d.-]+$/.test(cleanedNumStr)) {
        let val = parseFloat(cleanedNumStr);
        if (isNegative) val = -val;
        return { type: 'number', value: val };
    }

    // Check for date ranges or standard date formats: "2026-09-30", "Sep 30, 2026", "Sep 25 - Sep 30, 2026", "09/30/2026"
    const dateMatch = rawText.match(/\b([a-zA-Z]{3,9}\s+\d{1,2}(?:,\s+\d{4})?|\d{4}-\d{2}-\d{2}|\d{1,2}\/\d{1,2}\/\d{4})\b/);
    if (dateMatch) {
        const parsedDate = Date.parse(dateMatch[1]);
        if (!isNaN(parsedDate)) {
            return { type: 'date', value: parsedDate };
        }
    }

    // Check for time: e.g. "08:00 - 17:00", "10:30", "14:15:00", "08:00 AM"
    const timeMatch = rawText.match(/^(\d{1,2}):(\d{2})(?::\d{2})?(?:\s*(AM|PM))?/i);
    if (timeMatch && !rawText.includes('/')) {
        let hrs = parseInt(timeMatch[1], 10);
        const mins = parseInt(timeMatch[2], 10);
        const meridiem = timeMatch[3] ? timeMatch[3].toUpperCase() : null;
        if (meridiem === 'PM' && hrs < 12) hrs += 12;
        if (meridiem === 'AM' && hrs === 12) hrs = 0;
        return { type: 'number', value: hrs * 60 + mins };
    }

    return { type: 'text', value: rawText.toLowerCase() };
}

// =========================================================================
// Global 2-Digit Year Auto-Correction for Date & Datetime Inputs
// Maps 2-digit year entries (e.g. '01' to '10' -> 2001 to 2010, 00-99 -> 2000-2099)
// Automatically fixes browser native year interpretation ('0001' -> '2001')
// Supports typing formats like 10/21/01 or MMDDYY + Tab
// =========================================================================
(function() {
    const inputBuffers = new WeakMap();

    function autoCorrect2DigitYear(input) {
        if (!input) return;
        const val = input.value;
        if (!val) return;

        // 1. Browser native ISO date / datetime starting with 00XX-
        // e.g. 0001-10-21 or 0001-10-01T01:00 or 0010-05-15
        const isoMatch = val.match(/^00([0-9]{2})-(.*)$/);
        if (isoMatch) {
            const yy = parseInt(isoMatch[1], 10);
            if (yy >= 0 && yy <= 99) {
                const fullYear = 2000 + yy; // 01-10 -> 2001-2010
                input.value = `${fullYear}-${isoMatch[2]}`;
                input.dispatchEvent(new Event('input', { bubbles: true }));
                input.dispatchEvent(new Event('change', { bubbles: true }));
                return;
            }
        }

        // 2. Text input formats like 10/21/01 -> 10/21/2001
        if (input.type === 'text' || !input.type) {
            const textMatch = val.match(/^(\d{1,2})([\/\-\.])(\d{1,2})\2(\d{2})$/);
            if (textMatch) {
                const m = textMatch[1].padStart(2, '0');
                const sep = textMatch[2];
                const d = textMatch[3].padStart(2, '0');
                const yy = parseInt(textMatch[4], 10);
                if (yy >= 0 && yy <= 99) {
                    const fullYear = 2000 + yy;
                    input.value = `${m}${sep}${d}${sep}${fullYear}`;
                    input.dispatchEvent(new Event('input', { bubbles: true }));
                    input.dispatchEvent(new Event('change', { bubbles: true }));
                }
            }
        }
    }

    // Capture standard browser events
    ['input', 'change', 'keyup', 'blur'].forEach(evt => {
        document.addEventListener(evt, function(e) {
            const target = e.target;
            if (target && (target.type === 'date' || target.type === 'datetime-local' || (target.type === 'text' && target.name && target.name.includes('date')))) {
                autoCorrect2DigitYear(target);
                setTimeout(() => autoCorrect2DigitYear(target), 0);
            }
        }, true);
    });

    // Track keystrokes for Tab completion
    document.addEventListener('keydown', function(e) {
        const target = e.target;
        if (!target || (target.type !== 'date' && target.type !== 'datetime-local')) return;

        let buf = inputBuffers.get(target);
        if (!buf) {
            buf = { raw: '', digits: '' };
            inputBuffers.set(target, buf);
        }

        if ((e.key >= '0' && e.key <= '9') || e.key === '/' || e.key === '-' || e.key === '.') {
            buf.raw += e.key;
            if (e.key >= '0' && e.key <= '9') {
                buf.digits += e.key;
            }
            return;
        }

        if (e.key === 'Backspace' || e.key === 'Delete') {
            buf.raw = '';
            buf.digits = '';
            return;
        }

        if (e.key === 'Tab' || e.key === 'Enter') {
            autoCorrect2DigitYear(target);
            setTimeout(() => autoCorrect2DigitYear(target), 0);
            setTimeout(() => autoCorrect2DigitYear(target), 50);

            // Buffer parsing: slash/dash/dot format (e.g. 10/21/01)
            const slashMatch = buf.raw.match(/^(\d{1,2})[\/\-\.](\d{1,2})[\/\-\.](\d{1,4})(?:[T\s](\d{1,2})(?::(\d{1,2}))?)?$/);
            if (slashMatch) {
                const m = parseInt(slashMatch[1], 10);
                const d = parseInt(slashMatch[2], 10);
                let y = parseInt(slashMatch[3], 10);
                if (m >= 1 && m <= 12 && d >= 1 && d <= 31) {
                    if (y >= 0 && y <= 99) {
                        y = 2000 + y; // 01-10 -> 2001-2010
                    }
                    const datePart = `${y}-${String(m).padStart(2, '0')}-${String(d).padStart(2, '0')}`;
                    if (target.type === 'date') {
                        target.value = datePart;
                    } else if (target.type === 'datetime-local') {
                        let timePart = '00:00';
                        if (slashMatch[4]) {
                            const hh = String(parseInt(slashMatch[4], 10)).padStart(2, '0');
                            const mm = slashMatch[5] ? String(parseInt(slashMatch[5], 10)).padStart(2, '0') : '00';
                            timePart = `${hh}:${mm}`;
                        } else if (target.value && target.value.includes('T')) {
                            timePart = target.value.split('T')[1].substring(0, 5);
                        }
                        target.value = `${datePart}T${timePart}`;
                    }
                    target.dispatchEvent(new Event('input', { bubbles: true }));
                    target.dispatchEvent(new Event('change', { bubbles: true }));
                }
            } else if (buf.digits.length === 6) {
                // 6 digits: MMDDYY (e.g. 102101 -> 2001-10-21)
                const m = parseInt(buf.digits.substring(0, 2), 10);
                const d = parseInt(buf.digits.substring(2, 4), 10);
                let y = parseInt(buf.digits.substring(4, 6), 10);
                if (m >= 1 && m <= 12 && d >= 1 && d <= 31) {
                    if (y >= 0 && y <= 99) y = 2000 + y;
                    const datePart = `${y}-${String(m).padStart(2, '0')}-${String(d).padStart(2, '0')}`;
                    if (target.type === 'date') {
                        target.value = datePart;
                    } else if (target.type === 'datetime-local') {
                        let timePart = '00:00';
                        if (target.value && target.value.includes('T')) {
                            timePart = target.value.split('T')[1].substring(0, 5);
                        }
                        target.value = `${datePart}T${timePart}`;
                    }
                    target.dispatchEvent(new Event('input', { bubbles: true }));
                    target.dispatchEvent(new Event('change', { bubbles: true }));
                }
            }

            buf.raw = '';
            buf.digits = '';
        }
    }, true);
})();

/* ==========================================================================
   Universal HR Operations Form Validator (Emails, Phones, Required Fields)
   ========================================================================== */
(function() {
    'use strict';

    const EMAIL_REGEX = /^[a-zA-Z0-9.!#$%&'*+/=?^_`{|}~-]+@[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?(?:\.[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)+$/;
    const PHONE_ALLOWED_CHARS = /^[0-9+\s\-()]*$/;

    function isPhoneField(el) {
        if (!el || el.tagName !== 'INPUT') return false;
        const type = (el.type || '').toLowerCase();
        const name = (el.name || '').toLowerCase();
        const id = (el.id || '').toLowerCase();
        return type === 'tel' || 
               name.includes('phone') || 
               name.includes('mobile') || 
               name.includes('contact_no') ||
               name.includes('contact_number') ||
               name.includes('contact_num') ||
               name.includes('telephone') ||
               id.includes('phone') || 
               id.includes('mobile') ||
               id.includes('telephone');
    }

    function isEmailField(el) {
        if (!el || el.tagName !== 'INPUT') return false;
        const type = (el.type || '').toLowerCase();
        const name = (el.name || '').toLowerCase();
        const id = (el.id || '').toLowerCase();
        return type === 'email' || name.includes('email') || id.includes('email');
    }

    function validatePhone(val) {
        if (!val) return { valid: true };
        const clean = val.trim();
        if (!PHONE_ALLOWED_CHARS.test(clean)) {
            return { valid: false, message: 'Phone number can only contain digits, +, -, ( ), and spaces.' };
        }
        const digitCount = (clean.match(/\d/g) || []).length;
        if (digitCount < 7) {
            return { valid: false, message: 'Phone number must have at least 7 digits (e.g. 0917-123-4567 or (02) 8888-1234).' };
        }
        if (digitCount > 15) {
            return { valid: false, message: 'Phone number cannot exceed 15 digits.' };
        }
        return { valid: true };
    }

    function validateEmail(val) {
        if (!val) return { valid: true };
        const clean = val.trim();
        if (!EMAIL_REGEX.test(clean)) {
            return { valid: false, message: 'Please enter a valid email address (e.g. name@domain.com).' };
        }
        return { valid: true };
    }

    function showFieldError(input, message) {
        clearFieldError(input);
        input.classList.add('hr-input-invalid');
        const err = document.createElement('div');
        err.className = 'hr-field-error-msg';
        err.innerHTML = `<i class="ph ph-warning-circle" style="font-size: 13px; flex-shrink: 0;"></i> <span>${message}</span>`;
        input.parentNode.appendChild(err);
    }

    function clearFieldError(input) {
        input.classList.remove('hr-input-invalid');
        const existing = input.parentNode ? input.parentNode.querySelector('.hr-field-error-msg') : null;
        if (existing) existing.remove();
    }

    // Real-time listener for all phone and email fields
    document.addEventListener('input', (e) => {
        const target = e.target;
        if (isPhoneField(target) || isEmailField(target)) {
            clearFieldError(target);
        }
    });

    document.addEventListener('blur', (e) => {
        const target = e.target;
        if (isEmailField(target) && target.value.trim() !== '') {
            const res = validateEmail(target.value);
            if (!res.valid) showFieldError(target, res.message);
        } else if (isPhoneField(target) && target.value.trim() !== '') {
            const res = validatePhone(target.value);
            if (!res.valid) showFieldError(target, res.message);
        }
    }, true);

    // Global form submit interceptor for HR Operations forms
    document.addEventListener('submit', (e) => {
        const form = e.target;
        if (!form || form.tagName !== 'FORM') return;

        // Skip search filter forms or delete confirmation forms that only submit CSRF
        const isDeleteOrGet = (form.method || '').toUpperCase() === 'GET' || form.querySelector('input[name="_method"][value="DELETE"]');
        if (isDeleteOrGet && !form.querySelector('input[type="tel"], input[type="email"], input[name*="email"], input[name*="phone"], input[name*="mobile"], input[name*="contact"]')) {
            return;
        }

        let firstInvalid = null;
        let errorMessages = [];

        const allInputs = form.querySelectorAll('input');
        allInputs.forEach(input => {
            const val = input.value ? input.value.trim() : '';

            // Email check
            if (isEmailField(input)) {
                if (input.required && !val) {
                    showFieldError(input, 'Email address is required.');
                    if (!firstInvalid) firstInvalid = input;
                    errorMessages.push('Email is required');
                } else if (val) {
                    const res = validateEmail(val);
                    if (!res.valid) {
                        showFieldError(input, res.message);
                        if (!firstInvalid) firstInvalid = input;
                        errorMessages.push(res.message);
                    }
                }
            }

            // Phone check
            if (isPhoneField(input)) {
                if (input.required && !val) {
                    showFieldError(input, 'Phone number is required.');
                    if (!firstInvalid) firstInvalid = input;
                    errorMessages.push('Phone number is required');
                } else if (val) {
                    const res = validatePhone(val);
                    if (!res.valid) {
                        showFieldError(input, res.message);
                        if (!firstInvalid) firstInvalid = input;
                        errorMessages.push(res.message);
                    }
                }
            }
        });

        // If errors found, prevent submit and highlight first field
        if (firstInvalid) {
            e.preventDefault();
            e.stopPropagation();
            firstInvalid.focus();
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    icon: 'warning',
                    title: 'Form Validation Error',
                    text: errorMessages[0] || 'Please correct the highlighted errors before submitting.',
                    confirmButtonColor: '#7c3aed',
                    confirmButtonText: 'Review Form',
                    timer: 4000,
                    timerProgressBar: true
                });
            }
            return false;
        }
    }, true);
})();

/**
 * ==========================================================================
 * UNIVERSAL FILTER BAR SCROLLER ENGINE
 * Enforces single-row non-expanding filter bars with caret-left and caret-right navigation
 * ==========================================================================
 */
(function() {
    function initUniversalFilterBarScrollers() {
        const filterSelectors = [
            '.hr-filter-bar',
            '.inv-filter-bar',
            '.bom-filter-bar',
            '.trf-filter-bar',
            '.prd-filter-bar',
            '.out-filter-bar',
            '.wst-filter-bar',
            '.grn-filter-bar',
            '.po-filter-pills-bar',
            '.rfq-filter-pills-bar',
            '[data-filter-bar]',
            '.filter-bar-scroll-track'
        ];

        const bars = document.querySelectorAll(filterSelectors.join(', '));
        if (!bars || bars.length === 0) return;

        bars.forEach((bar) => {
            // If already initialized, update caret visibility and return
            if (bar.dataset.scrollerInitialized === 'true') {
                if (typeof bar._updateCaretControls === 'function') {
                    bar._updateCaretControls();
                }
                return;
            }

            // Ensure the bar does not wrap
            bar.classList.add('filter-bar-scroll-track');

            let wrapper = bar.closest('.filter-bar-wrapper');
            let leftBtn, rightBtn;

            if (!wrapper) {
                // If not inside a wrapper, create one dynamically
                wrapper = document.createElement('div');
                wrapper.className = 'filter-bar-wrapper';

                // Preserve margin-bottom from bar onto wrapper if needed
                const computedMargin = window.getComputedStyle(bar).marginBottom;
                if (computedMargin && computedMargin !== '0px') {
                    wrapper.style.marginBottom = computedMargin;
                }

                // Insert wrapper and move bar inside
                bar.parentNode.insertBefore(wrapper, bar);

                // Create Left Caret Button
                leftBtn = document.createElement('button');
                leftBtn.type = 'button';
                leftBtn.className = 'filter-bar-scroll-btn filter-scroll-left is-hidden';
                leftBtn.setAttribute('aria-label', 'Scroll filter bar left');
                leftBtn.innerHTML = '<i class="ph ph-caret-left"></i>';

                // Create Right Caret Button
                rightBtn = document.createElement('button');
                rightBtn.type = 'button';
                rightBtn.className = 'filter-bar-scroll-btn filter-scroll-right is-hidden';
                rightBtn.setAttribute('aria-label', 'Scroll filter bar right');
                rightBtn.innerHTML = '<i class="ph ph-caret-right"></i>';

                wrapper.appendChild(leftBtn);
                wrapper.appendChild(bar);
                wrapper.appendChild(rightBtn);
            } else {
                leftBtn = wrapper.querySelector('.filter-scroll-left');
                rightBtn = wrapper.querySelector('.filter-scroll-right');

                if (!leftBtn) {
                    leftBtn = document.createElement('button');
                    leftBtn.type = 'button';
                    leftBtn.className = 'filter-bar-scroll-btn filter-scroll-left is-hidden';
                    leftBtn.setAttribute('aria-label', 'Scroll filter bar left');
                    leftBtn.innerHTML = '<i class="ph ph-caret-left"></i>';
                    wrapper.insertBefore(leftBtn, bar);
                }

                if (!rightBtn) {
                    rightBtn = document.createElement('button');
                    rightBtn.type = 'button';
                    rightBtn.className = 'filter-bar-scroll-btn filter-scroll-right is-hidden';
                    rightBtn.setAttribute('aria-label', 'Scroll filter bar right');
                    rightBtn.innerHTML = '<i class="ph ph-caret-right"></i>';
                    wrapper.appendChild(rightBtn);
                }
            }

            bar.dataset.scrollerInitialized = 'true';

            // Function to evaluate overflow and toggle caret buttons
            const updateCaretControls = () => {
                const hasOverflow = bar.scrollWidth > bar.clientWidth + 4;
                if (!hasOverflow) {
                    if (leftBtn) leftBtn.classList.add('is-hidden');
                    if (rightBtn) rightBtn.classList.add('is-hidden');
                    return;
                }

                // Left Caret button visibility
                if (leftBtn) {
                    if (bar.scrollLeft > 6) {
                        leftBtn.classList.remove('is-hidden');
                    } else {
                        leftBtn.classList.add('is-hidden');
                    }
                }

                // Right Caret button visibility
                if (rightBtn) {
                    if (bar.scrollLeft + bar.clientWidth < bar.scrollWidth - 6) {
                        rightBtn.classList.remove('is-hidden');
                    } else {
                        rightBtn.classList.add('is-hidden');
                    }
                }
            };

            bar._updateCaretControls = updateCaretControls;

            // Wire up click handlers with smooth scrolling
            if (leftBtn && !leftBtn._hasScrollHandler) {
                leftBtn._hasScrollHandler = true;
                leftBtn.addEventListener('click', (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    const step = Math.max(220, Math.floor(bar.clientWidth * 0.65));
                    bar.scrollBy({ left: -step, behavior: 'smooth' });
                    setTimeout(updateCaretControls, 280);
                });
            }

            if (rightBtn && !rightBtn._hasScrollHandler) {
                rightBtn._hasScrollHandler = true;
                rightBtn.addEventListener('click', (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    const step = Math.max(220, Math.floor(bar.clientWidth * 0.65));
                    bar.scrollBy({ left: step, behavior: 'smooth' });
                    setTimeout(updateCaretControls, 280);
                });
            }

            // Scroll listener with requestAnimationFrame throttling
            let isTicking = false;
            bar.addEventListener('scroll', () => {
                if (!isTicking) {
                    window.requestAnimationFrame(() => {
                        updateCaretControls();
                        isTicking = false;
                    });
                    isTicking = true;
                }
            }, { passive: true });

            // Wheel listener: allow horizontal scroll with mouse wheel over overflowing bar
            bar.addEventListener('wheel', (e) => {
                if (Math.abs(e.deltaY) > Math.abs(e.deltaX) && bar.scrollWidth > bar.clientWidth) {
                    e.preventDefault();
                    bar.scrollLeft += e.deltaY;
                    updateCaretControls();
                }
            }, { passive: false });

            // ResizeObserver to detect layout / screen resize
            if (window.ResizeObserver) {
                const ro = new ResizeObserver(() => {
                    updateCaretControls();
                });
                ro.observe(bar);
                ro.observe(wrapper);
            }

            // Initial checks after layout and webfonts resolve
            updateCaretControls();
            setTimeout(updateCaretControls, 150);
            setTimeout(updateCaretControls, 500);
        });
    }

    // Expose globally so dynamic views can re-initialize
    window.initUniversalFilterBarScrollers = initUniversalFilterBarScrollers;

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initUniversalFilterBarScrollers);
    } else {
        initUniversalFilterBarScrollers();
    }

    // Re-check on window resize (rAF-throttled for low-end CPU smooth resizing)
    let filterResizeRaf = false;
    window.addEventListener('resize', () => {
        if (filterResizeRaf) return;
        filterResizeRaf = true;
        window.requestAnimationFrame(() => {
            filterResizeRaf = false;
            if (window.initUniversalFilterBarScrollers) {
                window.initUniversalFilterBarScrollers();
            }
        });
    }, { passive: true });
})();

/* =========================================================================
   INSTANT TAB NAVIGATION + GLOBAL BOTTOM-RIGHT TOAST LOADER
   ========================================================================= */
(function () {
    const NAV_SELECTOR = '.sidebar a[href], .hr-tabs-wrapper a[href], .breadcrumb-nav a[href]';
    const CLICK_NAV_SELECTOR = '.sidebar a[href], .hr-tabs-wrapper a[href], .breadcrumb-nav a[href], .pagination a[href]';
    const prefetchedUrls = new Set();
    let hoverTimer = null;
    let progressBar = null;
    let toastEl = null;
    let toastTitleEl = null;
    let toastSubEl = null;
    let toastGlyphEl = null;
    let autoHideTimer = null;
    let isNavigating = false;
    let activeMutations = 0;
    let activeSlowGets = 0;

    function ensureToastElement() {
        if (toastEl || !document.body) return toastEl;
        toastEl = document.createElement('div');
        toastEl.id = 'rms-toast-loader';
        toastEl.className = 'rms-toast-loader';
        toastEl.setAttribute('role', 'status');
        toastEl.setAttribute('aria-live', 'polite');
        toastEl.innerHTML =
            '<div class="rms-toast-loader__icon" aria-hidden="true">' +
                '<span class="rms-toast-loader__spinner"></span>' +
                '<i class="ph ph-check-circle rms-toast-loader__glyph"></i>' +
            '</div>' +
            '<div class="rms-toast-loader__content">' +
                '<span class="rms-toast-loader__title">Loading...</span>' +
                '<span class="rms-toast-loader__sub">Please wait a moment</span>' +
            '</div>';
        document.body.appendChild(toastEl);
        toastTitleEl = toastEl.querySelector('.rms-toast-loader__title');
        toastSubEl = toastEl.querySelector('.rms-toast-loader__sub');
        toastGlyphEl = toastEl.querySelector('.rms-toast-loader__glyph');
        return toastEl;
    }

    function setToastContent(title, subtitle, state) {
        if (!ensureToastElement()) return;
        if (autoHideTimer) {
            clearTimeout(autoHideTimer);
            autoHideTimer = null;
        }
        toastEl.classList.remove('is-success', 'is-error');
        if (state === 'success') {
            toastEl.classList.add('is-success');
            if (toastGlyphEl) toastGlyphEl.className = 'ph ph-check-circle rms-toast-loader__glyph';
        } else if (state === 'error') {
            toastEl.classList.add('is-error');
            if (toastGlyphEl) toastGlyphEl.className = 'ph ph-warning-circle rms-toast-loader__glyph';
        }
        if (toastTitleEl) toastTitleEl.textContent = title || 'Loading...';
        if (toastSubEl) {
            if (subtitle) {
                toastSubEl.textContent = subtitle;
                toastSubEl.style.display = 'block';
            } else {
                toastSubEl.style.display = 'none';
            }
        }
        toastEl.classList.add('is-visible');
    }

    const RMSToastLoader = {
        show(title = 'Loading...', subtitle = 'Please wait a moment', mode = 'loading') {
            const defaultSub = mode === 'saving' ? 'Please wait, do not close' : 'Please wait a moment';
            setToastContent(title, subtitle || defaultSub, 'loading');
        },
        success(title = 'Saved', subtitle = 'Changes applied', duration = 1100) {
            setToastContent(title, subtitle, 'success');
            if (duration > 0) {
                autoHideTimer = setTimeout(() => {
                    if (!isNavigating && activeMutations === 0 && activeSlowGets === 0) {
                        this.hide();
                    }
                }, duration);
            }
        },
        error(title = 'Request failed', subtitle = 'Please check and try again', duration = 2200) {
            setToastContent(title, subtitle, 'error');
            if (duration > 0) {
                autoHideTimer = setTimeout(() => {
                    if (!isNavigating && activeMutations === 0 && activeSlowGets === 0) {
                        this.hide();
                    }
                }, duration);
            }
        },
        hide() {
            if (autoHideTimer) {
                clearTimeout(autoHideTimer);
                autoHideTimer = null;
            }
            if (toastEl) {
                toastEl.classList.remove('is-visible', 'is-success', 'is-error');
            }
        },
    };

    window.RMSToastLoader = RMSToastLoader;

    function isPrefetchableUrl(anchor) {
        if (!anchor || !anchor.href) return false;
        const rawHref = anchor.getAttribute('href') || '';
        if (!rawHref || rawHref.startsWith('#') || rawHref.startsWith('javascript:') || rawHref.startsWith('mailto:') || rawHref.startsWith('tel:')) {
            return false;
        }
        if (anchor.hasAttribute('download') || anchor.getAttribute('target') === '_blank') {
            return false;
        }
        try {
            const url = new URL(anchor.href, window.location.href);
            if (url.origin !== window.location.origin) return false;
            if (url.href === window.location.href) return false;
            const pathLower = url.pathname.toLowerCase();
            if (pathLower.includes('logout') || pathLower.includes('export') || pathLower.includes('download') || pathLower.includes('delete')) {
                return false;
            }
            return url.href;
        } catch (e) {
            return false;
        }
    }

    function getNavToastTitle(anchor) {
        if (!anchor) return 'Loading page...';
        if (anchor.closest('.pagination')) return 'Loading page...';
        const label = (anchor.getAttribute('data-title') || anchor.getAttribute('title') || anchor.textContent || '')
            .replace(/\s+/g, ' ')
            .trim();
        if (!label || label.length > 36) return 'Loading view...';
        return 'Loading ' + label + '...';
    }

    function prefetchUrl(href) {
        if (!href || prefetchedUrls.has(href)) return;
        prefetchedUrls.add(href);
        const link = document.createElement('link');
        link.rel = 'prefetch';
        link.as = 'document';
        link.href = href;
        document.head.appendChild(link);
    }

    function showNavProgress() {
        if (!progressBar && document.body) {
            progressBar = document.createElement('div');
            progressBar.id = 'rms-nav-progress';
            progressBar.style.cssText = 'position:fixed;top:0;left:0;height:2.5px;width:0;z-index:999999;pointer-events:none;background:linear-gradient(90deg,var(--brand-primary,#6d28d9),#a855f7);transition:width 0.35s cubic-bezier(0.22,1,0.36,1),opacity 0.15s ease;';
            document.body.appendChild(progressBar);
        }
        if (!progressBar) return;
        progressBar.style.opacity = '1';
        progressBar.style.width = '35%';
        window.requestAnimationFrame(() => {
            if (progressBar) progressBar.style.width = '78%';
        });
    }

    function applyOptimisticActiveState(anchor) {
        if (anchor.classList.contains('hr-tab-item')) {
            const row = anchor.closest('.hr-tabs-bar');
            if (row) row.querySelectorAll('.hr-tab-item.active').forEach((el) => el.classList.remove('active'));
            anchor.classList.add('active');
        } else if (anchor.classList.contains('hr-subtab-item')) {
            const subRow = anchor.closest('.hr-subtabs-bar');
            if (subRow) subRow.querySelectorAll('.hr-subtab-item.active').forEach((el) => el.classList.remove('active'));
            anchor.classList.add('active');
        } else if (anchor.classList.contains('submenu-item')) {
            const panel = anchor.closest('.sidebar-panel');
            if (panel) panel.querySelectorAll('.submenu-item.active').forEach((el) => el.classList.remove('active'));
            anchor.classList.add('active');
        } else if (anchor.classList.contains('rail-item')) {
            const rail = anchor.closest('.sidebar-rail');
            if (rail) rail.querySelectorAll('.rail-item.active').forEach((el) => el.classList.remove('active'));
            anchor.classList.add('active');
        }
    }

    function resolveRequestUrl(rawUrl) {
        if (!rawUrl || typeof rawUrl !== 'string') return null;
        try {
            const parsed = new URL(rawUrl, window.location.href);
            return parsed.origin === window.location.origin ? parsed : null;
        } catch (e) {
            return null;
        }
    }

    function startTrackedRequest(method, urlStr) {
        if (!resolveRequestUrl(urlStr)) return null;
        const m = String(method || 'GET').toUpperCase();
        const isMutation = m === 'POST' || m === 'PUT' || m === 'PATCH' || m === 'DELETE';
        let slowTimer = null;
        let showedToast = false;
        let finished = false;

        if (isMutation) {
            activeMutations++;
            showedToast = true;
            RMSToastLoader.show('Saving changes...', 'Syncing with server', 'saving');
        } else if (m === 'GET') {
            slowTimer = setTimeout(() => {
                if (finished || isNavigating) return;
                showedToast = true;
                activeSlowGets++;
                if (activeMutations === 0) {
                    RMSToastLoader.show('Loading data...', 'Fetching records', 'loading');
                }
            }, 220);
        }

        return function finishRequest(ok, wasAborted) {
            if (finished) return;
            finished = true;
            if (slowTimer) {
                clearTimeout(slowTimer);
                slowTimer = null;
            }
            if (isMutation) {
                activeMutations = Math.max(0, activeMutations - 1);
                if (isNavigating) return;
                if (activeMutations === 0) {
                    if (wasAborted) {
                        RMSToastLoader.hide();
                    } else if (ok) {
                        RMSToastLoader.success('Saved', 'Changes applied', 1100);
                    } else {
                        RMSToastLoader.error('Request failed', 'Please check and try again', 2200);
                    }
                }
            } else if (showedToast) {
                activeSlowGets = Math.max(0, activeSlowGets - 1);
                if (!isNavigating && activeMutations === 0 && activeSlowGets === 0) {
                    RMSToastLoader.hide();
                }
            }
        };
    }

    function installNetworkToastInterceptors() {
        if (window.__rmsToastNetworkPatched) return;
        window.__rmsToastNetworkPatched = true;

        if (typeof window.fetch === 'function') {
            const nativeFetch = window.fetch;
            window.fetch = function (input, init) {
                const urlStr = typeof input === 'string'
                    ? input
                    : (input && typeof input.url === 'string' ? input.url : '');
                const method = (init && init.method)
                    || (input && typeof input === 'object' && input.method)
                    || 'GET';
                const done = startTrackedRequest(method, urlStr);
                return nativeFetch.apply(this, arguments).then(
                    (response) => {
                        if (done) done(response ? response.ok : true, false);
                        return response;
                    },
                    (err) => {
                        if (done) done(false, err && err.name === 'AbortError');
                        throw err;
                    }
                );
            };
        }

        if (window.XMLHttpRequest && window.XMLHttpRequest.prototype) {
            const origOpen = window.XMLHttpRequest.prototype.open;
            const origSend = window.XMLHttpRequest.prototype.send;

            window.XMLHttpRequest.prototype.open = function (method, url) {
                this.__rmsMethod = method || 'GET';
                this.__rmsUrl = typeof url === 'string' ? url : '';
                return origOpen.apply(this, arguments);
            };

            window.XMLHttpRequest.prototype.send = function () {
                const done = startTrackedRequest(this.__rmsMethod, this.__rmsUrl);
                if (done) {
                    this.addEventListener('loadend', () => {
                        const wasAborted = this.status === 0;
                        done(this.status >= 200 && this.status < 400, wasAborted);
                    }, { once: true });
                }
                return origSend.apply(this, arguments);
            };
        }
    }

    function getFormSubmitToast(form, submitter) {
        const methodAttr = (form.getAttribute('method') || 'GET').toUpperCase();
        const spoofInput = form.querySelector('input[name="_method"]');
        const method = spoofInput ? String(spoofInput.value || methodAttr).toUpperCase() : methodAttr;

        if (method === 'GET') {
            return ['Filtering records...', 'Updating view', 'loading'];
        }
        const rawLabel = submitter
            ? (submitter.textContent || submitter.value || '')
            : '';
        const textLower = rawLabel.toLowerCase();
        if (method === 'DELETE' || textLower.includes('delete') || textLower.includes('remove')) {
            return ['Deleting...', 'Please wait, do not close', 'saving'];
        }
        if (textLower.includes('approv')) {
            return ['Approving...', 'Please wait, do not close', 'saving'];
        }
        if (textLower.includes('generat')) {
            return ['Generating...', 'Please wait, do not close', 'saving'];
        }
        return ['Saving changes...', 'Please wait, do not close', 'saving'];
    }

    function initInstantTabNavigation() {
        if (window.__rmsInstantNavInitialized) return;
        window.__rmsInstantNavInitialized = true;

        ensureToastElement();
        installNetworkToastInterceptors();

        document.addEventListener('mouseover', (e) => {
            const anchor = e.target && e.target.closest ? e.target.closest(NAV_SELECTOR) : null;
            if (!anchor) return;
            const targetHref = isPrefetchableUrl(anchor);
            if (!targetHref || prefetchedUrls.has(targetHref)) return;
            if (hoverTimer) clearTimeout(hoverTimer);
            hoverTimer = setTimeout(() => prefetchUrl(targetHref), 60);
        }, { passive: true });

        document.addEventListener('mouseout', (e) => {
            if (hoverTimer && e.target && e.target.closest && e.target.closest(NAV_SELECTOR)) {
                clearTimeout(hoverTimer);
                hoverTimer = null;
            }
        }, { passive: true });

        const primeOnPress = (e) => {
            const anchor = e.target && e.target.closest ? e.target.closest(NAV_SELECTOR) : null;
            if (!anchor) return;
            const targetHref = isPrefetchableUrl(anchor);
            if (targetHref) prefetchUrl(targetHref);
        };

        document.addEventListener('mousedown', primeOnPress, { passive: true });
        document.addEventListener('touchstart', primeOnPress, { passive: true });

        document.addEventListener('click', (e) => {
            if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
            const anchor = e.target && e.target.closest ? e.target.closest(CLICK_NAV_SELECTOR) : null;
            if (!anchor) return;
            const targetHref = isPrefetchableUrl(anchor);
            if (!targetHref) return;
            isNavigating = true;
            applyOptimisticActiveState(anchor);
            showNavProgress();
            RMSToastLoader.show(getNavToastTitle(anchor), 'Please wait a moment', 'loading');
        });

        document.addEventListener('submit', (e) => {
            if (e.defaultPrevented) return;
            const form = e.target;
            if (!form || form.tagName !== 'FORM' || form.getAttribute('target') === '_blank') return;
            isNavigating = true;
            showNavProgress();
            const [title, sub, mode] = getFormSubmitToast(form, e.submitter);
            RMSToastLoader.show(title, sub, mode);
        });

        window.addEventListener('pageshow', () => {
            isNavigating = false;
            activeMutations = 0;
            activeSlowGets = 0;
            if (progressBar) {
                progressBar.style.opacity = '0';
                progressBar.style.width = '0';
            }
            RMSToastLoader.hide();
        });
    }

    window.initInstantTabNavigation = initInstantTabNavigation;

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initInstantTabNavigation);
    } else {
        initInstantTabNavigation();
    }
})();
