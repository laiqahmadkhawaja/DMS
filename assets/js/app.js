/**
 * DMS - Distribution Management System
 * Core Client-Side Application Script
 * Keyboard shortcuts, Non-modal UI, AJAX handlers
 */

(function () {
    'use strict';

    // 1. Toast Notification System
    window.showToast = function (message, type = 'success') {
        let container = document.getElementById('dms-toast-container');
        if (!container) {
            container = document.createElement('div');
            container.id = 'dms-toast-container';
            container.className = 'dms-toast-container';
            document.body.appendChild(container);
        }

        const toast = document.createElement('div');
        toast.className = `dms-toast dms-toast-${type}`;
        toast.innerHTML = `
            <div>${message}</div>
            <button type="button" class="btn-close btn-close-white ms-2" style="font-size:0.65rem;" onclick="this.parentElement.remove()"></button>
        `;
        container.appendChild(toast);

        setTimeout(() => {
            if (toast.parentElement) {
                toast.style.opacity = '0';
                toast.style.transition = 'opacity 0.3s ease-out';
                setTimeout(() => toast.remove(), 300);
            }
        }, 4000);
    };

    // 2. Non-Modal Drawer System with Stacking Support
    window.drawerStack = window.drawerStack || [];

    window.openDrawer = function (drawerId) {
        const drawer = document.getElementById(drawerId);
        if (!drawer) return;

        let backdrop = document.getElementById('dms-drawer-backdrop');
        if (!backdrop) {
            backdrop = document.createElement('div');
            backdrop.id = 'dms-drawer-backdrop';
            backdrop.className = 'dms-drawer-backdrop';
            backdrop.onclick = function() { window.closeDrawer(); };
            document.body.appendChild(backdrop);
        }

        // Maintain active drawer stack
        if (!window.drawerStack.includes(drawerId)) {
            window.drawerStack.push(drawerId);
        }

        const stackLevel = window.drawerStack.indexOf(drawerId);
        const zIndex = 1050 + (stackLevel * 20); // 1050, 1070, 1090...
        drawer.style.zIndex = zIndex;

        backdrop.style.zIndex = Math.max(1040, zIndex - 5);
        backdrop.style.display = 'block';

        drawer.classList.add('open');
        const firstInput = drawer.querySelector('input:not([type=hidden]):not([disabled]), select:not([disabled]), textarea:not([disabled])');
        if (firstInput) {
            setTimeout(() => firstInput.focus(), 250);
        }
    };

    window.closeDrawer = function (drawerId) {
        window.drawerStack = window.drawerStack || [];

        if (drawerId) {
            const drawer = document.getElementById(drawerId);
            if (drawer) {
                drawer.classList.remove('open');
                drawer.style.zIndex = '';
            }
            window.drawerStack = window.drawerStack.filter(id => id !== drawerId);
        } else if (window.drawerStack.length > 0) {
            const topId = window.drawerStack.pop();
            const drawer = document.getElementById(topId);
            if (drawer) {
                drawer.classList.remove('open');
                drawer.style.zIndex = '';
            }
        } else {
            const openDrawers = document.querySelectorAll('.dms-drawer.open');
            openDrawers.forEach(d => {
                d.classList.remove('open');
                d.style.zIndex = '';
            });
            window.drawerStack = [];
        }

        const backdrop = document.getElementById('dms-drawer-backdrop');
        if (backdrop) {
            if (window.drawerStack.length > 0) {
                const topId = window.drawerStack[window.drawerStack.length - 1];
                const topDrawer = document.getElementById(topId);
                const currentZ = topDrawer && topDrawer.style.zIndex ? parseInt(topDrawer.style.zIndex, 10) : 1050;
                backdrop.style.zIndex = Math.max(1040, currentZ - 5);
                backdrop.style.display = 'block';
            } else {
                backdrop.style.display = 'none';
                backdrop.style.zIndex = '1040';
            }
        }
    };

    // 3. Non-Modal Inline Confirmation
    window.dmsConfirm = function (message, onConfirm) {
        if (window.confirm(message)) {
            onConfirm();
        }
    };

    // 3.1 Universal Multi-Token Smart Search Matcher
    // Matches search terms in any order, case-insensitive, ignoring punctuation/parentheses/brackets/dashes,
    // and normalizing unit spacing (e.g. '9mm' <-> '9 mm', '2kg' <-> '2 kg', '10gm' <-> '10 gm').
    window.dmsMatchSearchTokens = function (targetText, query) {
        if (!query) return true;
        if (!targetText) return false;

        const rawTarget = String(targetText).toLowerCase();
        // Clean punctuation/brackets/parentheses with spaces for flexible substring matching
        const cleanTarget = rawTarget.replace(/[\(\)\[\]\{\}\-_,\.\/\\*#]/g, ' ').replace(/\s+/g, ' ');

        // Extract all distinct search tokens
        const tokens = String(query).toLowerCase().trim().split(/\s+/).filter(Boolean);
        if (tokens.length === 0) return true;

        // Every token in query must be found somewhere in targetText
        return tokens.every(token => {
            const cleanToken = token.replace(/[\(\)\[\]\{\}\-_,\.\/\\*#]/g, '').trim();

            // 1. Direct substring in raw target
            if (rawTarget.includes(token)) return true;

            // 2. Cleaned substring without punctuation
            if (cleanToken && cleanTarget.includes(cleanToken)) return true;

            // 3. Unit spacing normalization: e.g. "9mm" matches "9 mm"
            const unitMatch = cleanToken.match(/^(\d+)(mm|kg|gm|g|l|ml|ctn|pcs|pack|s)$/);
            if (unitMatch) {
                const spaced = unitMatch[1] + ' ' + unitMatch[2];
                if (rawTarget.includes(spaced) || cleanTarget.includes(spaced)) return true;
            }

            // 4. Reverse unit spacing: e.g. "9 mm" matches "9mm"
            const reverseUnitMatch = token.match(/^(\d+)\s+(mm|kg|gm|g|l|ml|ctn|pcs|pack|s)$/);
            if (reverseUnitMatch) {
                const joined = reverseUnitMatch[1] + reverseUnitMatch[2];
                if (rawTarget.includes(joined) || cleanTarget.includes(joined)) return true;
            }

            return false;
        });
    };

    // 4. Centralized Fetch / AJAX Handler
    window.dmsFetch = async function (url, options = {}) {
        options.headers = options.headers || {};
        options.headers['X-Requested-With'] = 'XMLHttpRequest';

        try {
            const response = await fetch(url, options);
            const contentType = response.headers.get('content-type') || '';

            if (!contentType.includes('application/json')) {
                const text = await response.text();
                console.error("Non-JSON Server Output:", text);
                showToast("Server returned invalid response format. Check server logs.", "danger");
                return { success: false, message: "Invalid server response" };
            }

            const data = await response.json();
            if (!data.success && data.message) {
                showToast(data.message, "danger");
            }
            return data;
        } catch (err) {
            console.error("Fetch Exception:", err);
            showToast("Network request failed. Please check connection.", "danger");
            return { success: false, message: err.message };
        }
    };

    // 5. Global Keyboard Shortcuts Handler
    document.addEventListener('keydown', function (e) {
        // Do not intercept standard input typing unless function keys or Ctrl combos
        const tag = (e.target.tagName || '').toLowerCase();
        const isInput = (tag === 'input' || tag === 'textarea' || tag === 'select');

        // F1: Help / Shortcuts modal replacement
        if (e.key === 'F1') {
            e.preventDefault();
            const helpDrawer = document.getElementById('drawer-shortcuts-help');
            if (helpDrawer) openDrawer('drawer-shortcuts-help');
            return;
        }

        // F2: Focus main search input
        if (e.key === 'F2') {
            e.preventDefault();
            const searchInput = document.querySelector('.dms-search-input, input[type="search"]');
            if (searchInput) {
                searchInput.focus();
                searchInput.select();
            }
            return;
        }

        // F6: New Order Booking
        if (e.key === 'F6') {
            e.preventDefault();
            window.location.href = window.DMS_APP_URL + '/modules/orders/create.php';
            return;
        }

        // F7: New Sales Invoice
        if (e.key === 'F7') {
            e.preventDefault();
            window.location.href = window.DMS_APP_URL + '/modules/invoices/create.php';
            return;
        }

        // F8: Daily Route Settlement
        if (e.key === 'F8') {
            e.preventDefault();
            window.location.href = window.DMS_APP_URL + '/modules/settlements/create.php';
            return;
        }

        // F9 or Ctrl+S: Save current form
        if (e.key === 'F9' || (e.ctrlKey && e.key.toLowerCase() === 's')) {
            e.preventDefault();
            const submitBtn = document.querySelector('form button[type="submit"], form .btn-save-dms');
            if (submitBtn) {
                submitBtn.click();
            }
            return;
        }

        // F10: Print
        if (e.key === 'F10') {
            e.preventDefault();
            const printBtn = document.querySelector('.btn-print-dms');
            if (printBtn) {
                printBtn.click();
            } else {
                window.print();
            }
            return;
        }

        // Escape: Close drawer
        if (e.key === 'Escape') {
            window.closeDrawer();
        }
    });

    // Auto-dismiss server flash messages
    document.addEventListener('DOMContentLoaded', () => {
        const alerts = document.querySelectorAll('.alert-dismissible');
        alerts.forEach(alert => {
            setTimeout(() => {
                alert.style.transition = 'opacity 0.4s ease';
                alert.style.opacity = '0';
                setTimeout(() => alert.remove(), 400);
            }, 5000);
        });
    });

    // 6. Sidebar Scroll Preservation & Auto-scroll to Active Link
    function initSidebarScroll() {
        const sidebarMenu = document.querySelector('.dms-sidebar-menu');
        if (!sidebarMenu) return;

        const activeItem = sidebarMenu.querySelector('.dms-menu-item.active');
        const savedScroll = sessionStorage.getItem('dms_sidebar_scroll');

        let restored = false;
        if (savedScroll !== null) {
            const scrollVal = parseInt(savedScroll, 10);
            if (!isNaN(scrollVal)) {
                sidebarMenu.scrollTop = scrollVal;
                // Verify if active item is comfortably visible in the menu viewport
                if (activeItem) {
                    const menuRect = sidebarMenu.getBoundingClientRect();
                    const itemRect = activeItem.getBoundingClientRect();
                    if (itemRect.top >= menuRect.top + 10 && itemRect.bottom <= menuRect.bottom - 10) {
                        restored = true;
                    }
                } else {
                    restored = true;
                }
            }
        }

        // If not restored or active item is outside visible range, scroll it into view (centered)
        if (!restored && activeItem) {
            const menuRect = sidebarMenu.getBoundingClientRect();
            const itemRect = activeItem.getBoundingClientRect();
            const relativeTop = itemRect.top - menuRect.top + sidebarMenu.scrollTop;
            const targetScrollTop = relativeTop - (menuRect.height / 2) + (itemRect.height / 2);
            sidebarMenu.scrollTop = Math.max(0, targetScrollTop);
        }
    }

    // Capture sidebar scroll position whenever a user clicks any sidebar link
    document.addEventListener('click', function (e) {
        const link = e.target.closest('.dms-sidebar-menu a');
        if (link) {
            const sidebarMenu = document.querySelector('.dms-sidebar-menu');
            if (sidebarMenu) {
                sessionStorage.setItem('dms_sidebar_scroll', sidebarMenu.scrollTop);
            }
        }
    });

    // Also capture sidebar scroll before page unload
    window.addEventListener('beforeunload', function () {
        const sidebarMenu = document.querySelector('.dms-sidebar-menu');
        if (sidebarMenu) {
            sessionStorage.setItem('dms_sidebar_scroll', sidebarMenu.scrollTop);
        }
    });

    // 6b. Collapsible Sidebar Toggle & Persistence
    function initSidebarCollapse() {
        const html = document.documentElement;

        // Ensure dedicated mobile overlay backdrop element exists
        let mobileBackdrop = document.getElementById('dmsSidebarBackdrop');
        if (!mobileBackdrop) {
            mobileBackdrop = document.createElement('div');
            mobileBackdrop.id = 'dmsSidebarBackdrop';
            mobileBackdrop.className = 'dms-sidebar-backdrop';
            document.body.appendChild(mobileBackdrop);
        }

        function closeMobileSidebar() {
            html.classList.remove('dms-sidebar-open-mobile');
        }

        function toggleSidebar(forceState) {
            let isCollapsed;
            if (window.innerWidth < 768) {
                // Mobile behavior: toggle off-canvas drawer
                html.classList.toggle('dms-sidebar-open-mobile');
                return;
            }

            // If resizing or switching back to desktop while mobile sidebar was open, clean up
            html.classList.remove('dms-sidebar-open-mobile');

            if (typeof forceState === 'boolean') {
                isCollapsed = forceState;
                if (isCollapsed) {
                    html.classList.add('dms-sidebar-collapsed');
                } else {
                    html.classList.remove('dms-sidebar-collapsed');
                }
            } else {
                isCollapsed = html.classList.toggle('dms-sidebar-collapsed');
            }

            try {
                localStorage.setItem('dms_sidebar_collapsed', isCollapsed ? 'true' : 'false');
            } catch (e) {}

            // Trigger window resize so responsive tables / POS cards readjust smoothly
            setTimeout(() => {
                window.dispatchEvent(new Event('resize'));
            }, 250);
        }

        // Toggle button in topbar
        const topbarToggle = document.getElementById('dmsSidebarToggle');
        if (topbarToggle) {
            topbarToggle.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                toggleSidebar();
            });
        }

        // Desktop collapse button in sidebar header
        const brandCollapseBtn = document.getElementById('sidebarCollapseBtn');
        if (brandCollapseBtn) {
            brandCollapseBtn.addEventListener('click', function (e) {
                e.preventDefault();
                toggleSidebar();
            });
        }

        // Mobile close button in sidebar header
        const mobileCloseBtn = document.getElementById('sidebarCloseMobileBtn');
        if (mobileCloseBtn) {
            mobileCloseBtn.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                closeMobileSidebar();
            });
        }

        // Tap on backdrop closes mobile sidebar and prevents clicking underlying page
        mobileBackdrop.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            closeMobileSidebar();
        });

        // Close mobile sidebar on Escape key
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && html.classList.contains('dms-sidebar-open-mobile')) {
                closeMobileSidebar();
            }
        });

        // Auto-close mobile sidebar when clicking a destination menu link
        const navLinks = document.querySelectorAll('.dms-sidebar-menu a.dms-menu-item');
        navLinks.forEach(link => {
            link.addEventListener('click', () => {
                if (window.innerWidth < 768) {
                    closeMobileSidebar();
                }
            });
        });

        // Clean up mobile drawer state on desktop resize
        window.addEventListener('resize', () => {
            if (window.innerWidth >= 768 && html.classList.contains('dms-sidebar-open-mobile')) {
                closeMobileSidebar();
            }
        });

        // Global Keyboard Shortcut: Ctrl + B or Alt + S
        document.addEventListener('keydown', function (e) {
            if ((e.ctrlKey && (e.key === 'b' || e.key === 'B')) || (e.altKey && (e.key === 's' || e.key === 'S'))) {
                const tag = document.activeElement ? document.activeElement.tagName.toLowerCase() : '';
                if (tag !== 'input' && tag !== 'textarea' && !document.activeElement.isContentEditable) {
                    e.preventDefault();
                    toggleSidebar();
                }
            }
        });

        // Add title attribute to all menu links for native tooltips in collapsed state
        const menuItems = document.querySelectorAll('.dms-sidebar-menu .dms-menu-item');
        menuItems.forEach(item => {
            if (!item.hasAttribute('title')) {
                const text = item.textContent.trim().replace(/\s+/g, ' ');
                if (text) {
                    item.setAttribute('title', text);
                }
            }
        });

        const sectionToggles = document.querySelectorAll('.dms-sidebar-menu .dms-section-toggle');
        sectionToggles.forEach(btn => {
            if (!btn.hasAttribute('title')) {
                const text = btn.textContent.trim().replace(/\s+/g, ' ');
                if (text) {
                    btn.setAttribute('title', text);
                }
            }
        });
    }

    // 7. Universal Searchable Select Component (For Customer & Party Selects)
    window.initSearchableSelect = function (select) {
        if (!select || select.dataset.dmsSearchableInit === 'true') return;
        select.dataset.dmsSearchableInit = 'true';

        const isSmall = select.classList.contains('form-select-sm') || select.classList.contains('form-control-sm');
        const wasRequired = select.hasAttribute('required');
        if (wasRequired) {
            select.dataset.wasRequired = 'true';
            select.removeAttribute('required');
        }

        // Keep native select in DOM for form submission & scripts, but hide visually
        select.style.position = 'absolute';
        select.style.opacity = '0';
        select.style.pointerEvents = 'none';
        select.style.height = '0';
        select.style.width = '0';
        select.style.margin = '0';
        select.style.padding = '0';
        select.style.border = 'none';
        select.setAttribute('tabindex', '-1');
        select.setAttribute('aria-hidden', 'true');

        // Create container wrapper
        const wrapper = document.createElement('div');
        wrapper.className = 'dms-searchable-wrapper';
        if (select.parentElement && select.parentElement.classList.contains('input-group')) {
            wrapper.classList.add('flex-grow-1');
        }

        // Insert wrapper before select and move select inside wrapper
        select.parentNode.insertBefore(wrapper, select);
        wrapper.appendChild(select);

        // Create Display Control Element
        const control = document.createElement('div');
        control.className = `dms-searchable-control ${isSmall ? 'form-select-sm' : ''}`;
        control.setAttribute('tabindex', '0');
        control.setAttribute('role', 'combobox');
        control.setAttribute('aria-expanded', 'false');

        const label = document.createElement('span');
        label.className = 'dms-searchable-label';
        control.appendChild(label);

        const actions = document.createElement('div');
        actions.className = 'dms-searchable-actions';

        const clearBtn = document.createElement('button');
        clearBtn.type = 'button';
        clearBtn.className = 'dms-searchable-clear';
        clearBtn.innerHTML = '&times;';
        clearBtn.title = 'Clear selection';
        clearBtn.tabIndex = -1;
        clearBtn.style.display = 'none';
        actions.appendChild(clearBtn);

        const chevron = document.createElement('i');
        chevron.className = 'bi bi-chevron-down dms-searchable-chevron';
        actions.appendChild(chevron);

        control.appendChild(actions);
        wrapper.appendChild(control);

        // Create Dropdown Element
        const dropdown = document.createElement('div');
        dropdown.className = 'dms-searchable-dropdown shadow';

        const searchWrapper = document.createElement('div');
        searchWrapper.className = 'dms-searchable-search-wrapper';
        searchWrapper.innerHTML = `
            <div class="input-group input-group-sm">
                <span class="input-group-text bg-white text-muted border-end-0"><i class="bi bi-search"></i></span>
                <input type="text" class="form-control border-start-0 dms-searchable-search-input" placeholder="Type to search (shop, area, code)..." autocomplete="off" spellcheck="false">
                <button type="button" class="btn btn-outline-secondary dms-searchable-search-clear border-start-0" style="display:none;" tabindex="-1">&times;</button>
            </div>
        `;
        dropdown.appendChild(searchWrapper);

        const searchInput = searchWrapper.querySelector('.dms-searchable-search-input');
        const searchClear = searchWrapper.querySelector('.dms-searchable-search-clear');

        const meta = document.createElement('div');
        meta.className = 'dms-searchable-meta';
        meta.innerHTML = `
            <span class="dms-searchable-count">Loading...</span>
            <span class="text-muted d-none d-sm-inline">Use &uarr;&darr; keys &bull; Enter to select</span>
        `;
        dropdown.appendChild(meta);
        const countSpan = meta.querySelector('.dms-searchable-count');

        const menu = document.createElement('div');
        menu.className = 'dms-searchable-menu';
        menu.setAttribute('role', 'listbox');
        dropdown.appendChild(menu);

        wrapper.appendChild(dropdown);

        let optionsData = [];
        let focusedIndex = -1;

        function escapeHtml(str) {
            if (!str) return '';
            return String(str)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;');
        }

        function highlightMatch(text, query) {
            if (!query || !text) return escapeHtml(text);
            const safeQuery = query.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            const regex = new RegExp(`(${safeQuery})`, 'gi');
            return escapeHtml(text).replace(regex, '<span class="dms-searchable-highlight">$1</span>');
        }

        function buildOptionsData() {
            optionsData = [];
            const optElements = select.querySelectorAll('option');
            optElements.forEach((opt, idx) => {
                const val = opt.value;
                const rawText = opt.textContent.trim();
                const balanceAttr = opt.getAttribute('data-balance');
                const balance = balanceAttr !== null && balanceAttr !== '' ? parseFloat(balanceAttr) : null;
                const code = opt.getAttribute('data-code') || '';
                const area = opt.getAttribute('data-area') || '';
                const phone = opt.getAttribute('data-phone') || '';
                const owner = opt.getAttribute('data-owner') || '';

                let title = rawText;
                let subtitle = '';
                if (rawText.includes('(') && rawText.includes(')')) {
                    const match = rawText.match(/^(.*?)\s*\((.*?)\)(.*)$/);
                    if (match) {
                        title = match[1].trim();
                        subtitle = '(' + match[2].trim() + ')' + (match[3] ? ' ' + match[3].trim() : '');
                    }
                }

                const searchTokens = (rawText + ' ' + code + ' ' + area + ' ' + phone + ' ' + owner).toLowerCase();

                optionsData.push({
                    index: idx,
                    value: val,
                    rawText: rawText,
                    title: title,
                    subtitle: subtitle,
                    balance: balance,
                    code: code,
                    searchTokens: searchTokens
                });
            });
        }

        function renderMenu(query = '') {
            menu.innerHTML = '';
            const cleanQuery = query.trim().toLowerCase();
            let visibleCount = 0;

            optionsData.forEach((item) => {
                const matches = window.dmsMatchSearchTokens(item.searchTokens, query);
                if (!matches) return;

                visibleCount++;
                const isSelected = (select.value === item.value) && (item.value !== '' || select.selectedIndex === item.index);

                const itemEl = document.createElement('div');
                itemEl.className = `dms-searchable-item ${isSelected ? 'is-selected' : ''}`;
                itemEl.setAttribute('role', 'option');
                itemEl.setAttribute('data-value', item.value);
                itemEl.setAttribute('data-index', item.index);

                if (item.value === '') {
                    itemEl.innerHTML = `<div class="dms-item-main text-muted fst-italic">${escapeHtml(item.rawText)}</div>`;
                } else {
                    let badgeHtml = '';
                    if (item.balance !== null && !isNaN(item.balance)) {
                        if (item.balance > 0) {
                            badgeHtml = `<span class="dms-item-badge dms-item-badge-danger">Bal: Rs. ${item.balance.toLocaleString('en-US', {minimumFractionDigits: 0, maximumFractionDigits: 2})}</span>`;
                        } else if (item.balance < 0) {
                            badgeHtml = `<span class="dms-item-badge dms-item-badge-success">Adv: Rs. ${Math.abs(item.balance).toLocaleString('en-US', {minimumFractionDigits: 0, maximumFractionDigits: 2})}</span>`;
                        } else {
                            badgeHtml = `<span class="dms-item-badge dms-item-badge-secondary">Clear (0.00)</span>`;
                        }
                    }

                    itemEl.innerHTML = `
                        <div class="dms-item-main">
                            <div class="dms-item-title">${highlightMatch(item.title, cleanQuery)}</div>
                            ${item.subtitle ? `<div class="dms-item-sub">${highlightMatch(item.subtitle, cleanQuery)}</div>` : ''}
                        </div>
                        ${badgeHtml}
                    `;
                }

                itemEl.addEventListener('click', (e) => {
                    e.stopPropagation();
                    selectValue(item.value, true);
                    closeDropdown();
                    advanceFocusAfterSelection();
                });

                menu.appendChild(itemEl);
            });

            if (visibleCount === 0) {
                menu.innerHTML = `<div class="dms-searchable-empty"><i class="bi bi-search me-1"></i> No customer matching "<strong>${escapeHtml(query)}</strong>"</div>`;
                countSpan.textContent = '0 results';
            } else {
                countSpan.textContent = cleanQuery ? `${visibleCount} found` : `${visibleCount} customers`;
            }

            focusedIndex = -1;
        }

        function syncFromSelect() {
            const curVal = select.value;
            const curOpt = select.options[select.selectedIndex];
            if (curOpt && curVal) {
                label.textContent = curOpt.textContent.trim();
                label.classList.remove('placeholder');
                clearBtn.style.display = 'inline-flex';
                control.classList.remove('is-invalid');
            } else {
                const placeholder = curOpt ? curOpt.textContent.trim() : '-- Select Customer --';
                label.textContent = placeholder;
                label.classList.add('placeholder');
                clearBtn.style.display = 'none';
            }
        }

        function selectValue(val, triggerChange = true) {
            select.value = val;
            syncFromSelect();

            if (triggerChange) {
                if (typeof select.onchange === 'function') {
                    select.onchange.call(select, new Event('change'));
                }
                select.dispatchEvent(new Event('change', { bubbles: true }));
                select.dispatchEvent(new Event('input', { bubbles: true }));
            }
        }

        function openDropdown() {
            document.querySelectorAll('.dms-searchable-wrapper.is-open').forEach(w => {
                if (w !== wrapper) {
                    w.classList.remove('is-open');
                    const dd = w.querySelector('.dms-searchable-dropdown');
                    if (dd) dd.style.display = 'none';
                }
            });

            wrapper.classList.add('is-open');
            control.setAttribute('aria-expanded', 'true');
            dropdown.style.display = 'flex';
            renderMenu(searchInput.value);

            setTimeout(() => {
                searchInput.focus();
                searchInput.select();
            }, 30);
        }

        function closeDropdown() {
            wrapper.classList.remove('is-open');
            control.setAttribute('aria-expanded', 'false');
            dropdown.style.display = 'none';
            searchInput.value = '';
            searchClear.style.display = 'none';
            focusedIndex = -1;
        }

        function advanceFocusAfterSelection() {
            control.blur();
            const productSearch = document.getElementById('productSearch');
            if (productSearch) {
                setTimeout(() => {
                    productSearch.focus();
                    if (typeof productSearch.select === 'function') {
                        productSearch.select();
                    }
                }, 50);
                return;
            }
            const form = select.form;
            if (form) {
                const formElements = Array.from(form.querySelectorAll('input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled]), button[type="submit"]:not([disabled])'));
                const nextElem = formElements.find(el => el !== select && !wrapper.contains(el));
                if (nextElem) {
                    setTimeout(() => nextElem.focus(), 50);
                }
            }
        }

        // Toggle dropdown on control click
        control.addEventListener('click', (e) => {
            if (e.target === clearBtn || clearBtn.contains(e.target)) return;
            if (wrapper.classList.contains('is-open')) {
                closeDropdown();
            } else {
                openDropdown();
            }
        });

        // Clear button action
        clearBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            selectValue('', true);
            closeDropdown();
            control.blur();
        });

        // Control keyboard triggers: Only Enter or Space opens dropdown (Arrow keys do NOT open)
        control.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                openDropdown();
            }
        });

        // Search input typing
        searchInput.addEventListener('input', () => {
            const q = searchInput.value;
            searchClear.style.display = q ? 'inline-block' : 'none';
            renderMenu(q);
        });

        searchClear.addEventListener('click', () => {
            searchInput.value = '';
            searchClear.style.display = 'none';
            renderMenu('');
            searchInput.focus();
        });

        // Search input keyboard navigation
        searchInput.addEventListener('keydown', (e) => {
            const visibleItems = menu.querySelectorAll('.dms-searchable-item');
            if (visibleItems.length === 0) {
                if (e.key === 'Escape') {
                    e.preventDefault();
                    closeDropdown();
                    control.blur();
                }
                return;
            }

            if (e.key === 'ArrowDown') {
                e.preventDefault();
                focusedIndex++;
                if (focusedIndex >= visibleItems.length) focusedIndex = 0;
                updateFocusedItem(visibleItems);
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                focusedIndex--;
                if (focusedIndex < 0) focusedIndex = visibleItems.length - 1;
                updateFocusedItem(visibleItems);
            } else if (e.key === 'Enter') {
                e.preventDefault();
                if (focusedIndex >= 0 && focusedIndex < visibleItems.length) {
                    visibleItems[focusedIndex].click();
                } else if (visibleItems.length > 0) {
                    visibleItems[0].click();
                }
            } else if (e.key === 'Escape') {
                e.preventDefault();
                closeDropdown();
                control.blur();
            } else if (e.key === 'Tab') {
                closeDropdown();
            }
        });

        function updateFocusedItem(visibleItems) {
            visibleItems.forEach((el, i) => {
                if (i === focusedIndex) {
                    el.classList.add('is-focused');
                    el.scrollIntoView({ block: 'nearest' });
                } else {
                    el.classList.remove('is-focused');
                }
            });
        }

        // Close on clicking outside
        document.addEventListener('click', (e) => {
            if (!wrapper.contains(e.target)) {
                closeDropdown();
            }
        });

        // Handle external changes to select
        select.addEventListener('change', () => {
            syncFromSelect();
        });

        // Form submit validation for required selects
        const parentForm = select.form;
        if (parentForm && wasRequired) {
            parentForm.addEventListener('submit', (e) => {
                if (!select.value || select.value === '0') {
                    e.preventDefault();
                    e.stopPropagation();
                    control.classList.add('is-invalid');
                    openDropdown();
                    if (typeof window.showToast === 'function') {
                        window.showToast('Please select a customer before submitting.', 'warning');
                    }
                    return false;
                } else {
                    control.classList.remove('is-invalid');
                }
            });
        }

        // MutationObserver to auto-update when options change dynamically
        const observer = new MutationObserver(() => {
            buildOptionsData();
            syncFromSelect();
            if (wrapper.classList.contains('is-open')) {
                renderMenu(searchInput.value);
            }
        });
        observer.observe(select, { childList: true, subtree: true });

        // Initial setup
        buildOptionsData();
        syncFromSelect();

        // Transfer autofocus if present
        if (select.hasAttribute('autofocus')) {
            setTimeout(() => control.focus(), 60);
        }
    };

    window.refreshSearchableSelect = function (select) {
        if (select && select.dataset.dmsSearchableInit === 'true') {
            select.dispatchEvent(new Event('change'));
        }
    };

    function initAllCustomerSelects() {
        const customerSelects = document.querySelectorAll(
            'select[name="customer_id"], select#customerSelect, select.searchable-customer, select.searchable-select, select[data-searchable="customer"]'
        );
        customerSelects.forEach(s => window.initSearchableSelect(s));
    }

    function initDateRangeQuickButtons() {
        const fmtYmd = (d) => {
            const y = d.getFullYear();
            const m = String(d.getMonth() + 1).padStart(2, '0');
            const day = String(d.getDate()).padStart(2, '0');
            return `${y}-${m}-${day}`;
        };

        const now = new Date();
        const todayStr = fmtYmd(now);
        const yestDate = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1);
        const yesterdayStr = fmtYmd(yestDate);

        const datePairs = [
            ['from_date', 'to_date'],
            ['start_date', 'end_date'],
            ['date_from', 'date_to']
        ];

        const urlPeriod = new URLSearchParams(window.location.search).get('period') || '';

        document.querySelectorAll('form').forEach(form => {
            const method = (form.getAttribute('method') || 'get').toLowerCase();
            if (method !== 'get') return;
            if (form.dataset.quickDatesInit === '1' || form.hasAttribute('data-no-quick-dates')) return;
            if (form.querySelector('.dms-quick-dates, a[href*="yesterday"], button[data-quick-date="yesterday"]')) return;

            let fromInput = null;
            let toInput = null;
            let singleInput = null;

            for (const [fName, tName] of datePairs) {
                const fEl = form.querySelector(`input[type="date"][name="${fName}"]`);
                const tEl = form.querySelector(`input[type="date"][name="${tName}"]`);
                if (fEl && tEl) {
                    fromInput = fEl;
                    toInput = tEl;
                    break;
                }
            }

            if (!fromInput) {
                singleInput = form.querySelector('input[type="date"][name="date"]');
                if (!singleInput) return;
            }

            form.dataset.quickDatesInit = '1';

            const curFrom = fromInput ? fromInput.value : singleInput.value;
            const curTo = toInput ? toInput.value : singleInput.value;
            const isToday = !urlPeriod && curFrom === todayStr && curTo === todayStr;
            const isYesterday = !urlPeriod && curFrom === yesterdayStr && curTo === yesterdayStr;

            const bar = document.createElement('div');
            bar.className = (form.classList.contains('row') ? 'col-12 ' : 'w-100 ') +
                'd-flex flex-wrap align-items-center gap-2 mt-2 pt-2 border-top dms-quick-dates no-print';

            const label = document.createElement('span');
            label.className = 'text-muted small fw-semibold';
            label.innerHTML = '<i class="bi bi-calendar-event me-1"></i>Quick Date:';
            bar.appendChild(label);

            const applyQuickDate = (targetDate) => {
                if (fromInput && toInput) {
                    fromInput.value = targetDate;
                    toInput.value = targetDate;
                } else if (singleInput) {
                    singleInput.value = targetDate;
                }

                const periodInput = form.querySelector('input[name="period"]');
                if (periodInput) periodInput.value = '';

                const actionAttr = form.getAttribute('action');
                if (actionAttr && actionAttr.includes('period=')) {
                    try {
                        const u = new URL(actionAttr, window.location.href);
                        u.searchParams.delete('period');
                        form.setAttribute('action', u.pathname + u.search);
                    } catch (_) {}
                }

                form.submit();
            };

            const makeBtn = (text, targetDate, isActive) => {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'btn btn-sm ' + (isActive ? 'btn-primary fw-bold' : 'btn-outline-secondary');
                btn.style.cssText = 'padding: 2px 10px; font-size: 12px;';
                btn.dataset.quickDate = text.toLowerCase();
                btn.textContent = text;
                btn.addEventListener('click', () => applyQuickDate(targetDate));
                return btn;
            };

            bar.appendChild(makeBtn('Today', todayStr, isToday));
            bar.appendChild(makeBtn('Yesterday', yesterdayStr, isYesterday));

            form.appendChild(bar);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => {
            initSidebarCollapse();
            initSidebarScroll();
            initAllCustomerSelects();
            initDateRangeQuickButtons();
        });
    } else {
        initSidebarCollapse();
        initSidebarScroll();
        initAllCustomerSelects();
        initDateRangeQuickButtons();
    }
    requestAnimationFrame(initSidebarScroll);

})();
