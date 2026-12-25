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

    // 3.05 Low Stock Pre-Submit Confirmation for Sales Invoices
    function formatStockBreakdown(totalPieces, packsPerCtn, pcsPerPack) {
        packsPerCtn = packsPerCtn > 0 ? packsPerCtn : 1;
        pcsPerPack  = pcsPerPack > 0 ? pcsPerPack : 1;
        const pcsPerCtn = packsPerCtn * pcsPerPack;

        const isNeg = totalPieces < 0;
        const absPcs = Math.abs(totalPieces);

        let cartons = Math.floor(absPcs / pcsPerCtn);
        const rem = absPcs - (cartons * pcsPerCtn);
        let packs = 0;
        let pieces = rem;
        if (pcsPerPack > 1) {
            packs = Math.floor(rem / pcsPerPack);
            pieces = rem - (packs * pcsPerPack);
        }

        let roundedPieces = Math.round(pieces);
        if (pcsPerPack > 1 && roundedPieces >= Math.round(pcsPerPack)) {
            packs += Math.floor(roundedPieces / pcsPerPack);
            roundedPieces = roundedPieces % Math.round(pcsPerPack);
        }
        if (packsPerCtn > 0 && packs >= Math.round(packsPerCtn)) {
            cartons += Math.floor(packs / packsPerCtn);
            packs = packs % Math.round(packsPerCtn);
        }

        const parts = [];
        if (cartons > 0) parts.push(`${cartons} ${cartons === 1 ? 'Ctn' : 'Ctns'}`);
        if (packs > 0) parts.push(`${packs} ${packs === 1 ? 'Pck' : 'Pcks'}`);
        if (roundedPieces > 0 || parts.length === 0) parts.push(`${roundedPieces} Pcs`);

        const sign = isNeg ? '-' : '';
        const unitsLabel = Number(totalPieces).toLocaleString('en-US', { maximumFractionDigits: 2 });
        return `${sign}${parts.join(' + ')} (${unitsLabel} units)`;
    }

    window.dmsConfirmInvoiceStock = function (itemsObj, productMap, existingQtyByProd) {
        if (!itemsObj || !productMap) return true;
        existingQtyByProd = existingQtyByProd || {};

        const shortages = [];
        Object.values(itemsObj).forEach(item => {
            if (!item || !item.product_id) return;
            const ctn  = parseFloat(item.carton_qty) || 0;
            const pack = parseFloat(item.pack_qty) || 0;
            const pcs  = parseFloat(item.pcs_qty) || 0;
            if (ctn <= 0 && pack <= 0 && pcs <= 0) return;

            const prod = productMap[item.product_id];
            if (!prod) return;

            const packsPerCtn = parseFloat(item.packs_per_ctn) > 0
                ? parseFloat(item.packs_per_ctn)
                : (parseFloat(prod.carton_qty) > 0 ? parseFloat(prod.carton_qty) : 1);
            const pcsPerPack = parseFloat(item.pcs_per_pack) > 0
                ? parseFloat(item.pcs_per_pack)
                : (parseFloat(prod.pack_qty) > 0 ? parseFloat(prod.pack_qty) : 1);
            const pcsPerCtn = packsPerCtn * pcsPerPack;

            const requestedQty = Math.round(((ctn * pcsPerCtn) + (pack * pcsPerPack) + pcs) * 10000) / 10000;
            const dbAvail      = parseFloat(prod.saleable_qty) || 0;
            const prevBilled   = parseFloat(existingQtyByProd[item.product_id] || 0) || 0;
            const availableQty = Math.round((dbAvail + prevBilled) * 10000) / 10000;

            if (requestedQty > availableQty + 0.0001) {
                const shortQty = Math.round((requestedQty - Math.max(0, availableQty)) * 10000) / 10000;
                shortages.push({
                    name: prod.product_name || item.product_name || ('Product #' + item.product_id),
                    code: prod.product_code || item.product_code || '',
                    availText: formatStockBreakdown(availableQty, packsPerCtn, pcsPerPack),
                    reqText:   formatStockBreakdown(requestedQty, packsPerCtn, pcsPerPack),
                    shortText: formatStockBreakdown(shortQty, packsPerCtn, pcsPerPack)
                });
            }
        });

        if (shortages.length === 0) return true;

        const lines = shortages.map(s =>
            `• ${s.name}${s.code ? ' (' + s.code + ')' : ''}\n` +
            `  Available Stock: ${s.availText} | Bill Qty: ${s.reqText} | Kam: ${s.shortText}`
        );

        const message =
            `⚠️ Low Stock Warning!\n\n` +
            `Aap ki inventory mein stock kam hai aur aap zyada quantity ka bill bana rahe hain:\n\n` +
            lines.join('\n\n') +
            `\n\nKya aap phir bhi yeh sale invoice save karna chahte hain?`;

        return window.confirm(message);
    };

    // 3.06 Live Balance & Discount Preview for Customer Payment Receipts
    window.dmsInitCustomerReceiptPreview = function (opts) {
        opts = opts || {};
        const custSel   = document.getElementById(opts.customerSelectId || 'customerSelect');
        const amtInput  = document.getElementById(opts.amountInputId || 'amountInput');
        const discInput = document.getElementById(opts.discountInputId || 'discountInput');
        const infoBox   = document.getElementById(opts.infoBoxId || 'receiptBalancePreview');
        const btnFull   = document.getElementById(opts.btnFillFullId || 'btnReceiptFillFull');
        const btnDisc   = document.getElementById(opts.btnFillDiscId || 'btnReceiptFillDisc');
        if (!custSel || !amtInput || !discInput || !infoBox) return;

        const origCustId  = parseInt(opts.origCustomerId || 0, 10);
        const origSettled = parseFloat(opts.origSettled || 0) || 0;

        function getEffectiveBalance() {
            const opt = custSel.options[custSel.selectedIndex];
            if (!opt || !opt.value) return null;
            let bal = parseFloat(opt.getAttribute('data-balance') || 0) || 0;
            if (origCustId > 0 && parseInt(opt.value, 10) === origCustId) {
                bal += origSettled;
            }
            return Math.round(bal * 100) / 100;
        }

        function fmt(v) {
            return 'Rs. ' + Number(v || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }

        function render() {
            const bal = getEffectiveBalance();
            const cash = parseFloat(amtInput.value) || 0;
            const disc = parseFloat(discInput.value) || 0;
            const total = Math.round((cash + disc) * 100) / 100;

            if (bal === null) {
                infoBox.innerHTML = '<span class="text-muted">Select a customer to view current balance &amp; discount calculation.</span>';
                return;
            }
            const newBal = Math.round((bal - total) * 100) / 100;
            const newBalCls = newBal > 0.009 ? 'text-danger' : 'text-success';
            const discPart = disc > 0 ? ` + Disc <strong class="text-info">${fmt(disc)}</strong>` : '';
            infoBox.innerHTML =
                `Customer Balance: <strong>${fmt(bal)}</strong>` +
                ` | Cash: <strong class="text-success">${fmt(cash)}</strong>${discPart}` +
                ` = Total Credit: <strong>${fmt(total)}</strong>` +
                ` &rarr; New Balance: <strong class="${newBalCls}">${fmt(newBal)}</strong>`;
        }

        if (btnFull) {
            btnFull.addEventListener('click', function () {
                const bal = getEffectiveBalance();
                if (bal !== null && bal > 0) {
                    amtInput.value = bal.toFixed(2);
                    discInput.value = '0.00';
                    render();
                }
            });
        }
        if (btnDisc) {
            btnDisc.addEventListener('click', function () {
                const bal = getEffectiveBalance();
                if (bal !== null) {
                    const cash = parseFloat(amtInput.value) || 0;
                    const diff = Math.max(0, Math.round((bal - cash) * 100) / 100);
                    discInput.value = diff.toFixed(2);
                    render();
                }
            });
        }

        custSel.addEventListener('change', render);
        amtInput.addEventListener('input', render);
        discInput.addEventListener('input', render);
        render();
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

    // -------------------------------------------------------------------------
    // 7. DMS DataTable Engine (Zero-Dependency Sorting, Live Search & Paging)
    // -------------------------------------------------------------------------
    const MONTH_MAP = {
        jan: 0, feb: 1, mar: 2, apr: 3, may: 4, jun: 5,
        jul: 6, aug: 7, sep: 8, oct: 9, nov: 10, dec: 11
    };

    function parseDtDateTs(text) {
        const s = String(text || '').trim();
        if (!s) return null;
        // dd-MMM-YYYY (e.g. 01-Dec-2026)
        let m = s.match(/^(\d{1,2})[-\/\s]([A-Za-z]{3})[-\/\s](\d{4})$/);
        if (m && Object.prototype.hasOwnProperty.call(MONTH_MAP, m[2].toLowerCase())) {
            return Date.UTC(parseInt(m[3], 10), MONTH_MAP[m[2].toLowerCase()], parseInt(m[1], 10));
        }
        // dd-mm-YYYY (e.g. 03-12-2026)
        m = s.match(/^(\d{1,2})-(\d{1,2})-(\d{4})$/);
        if (m) {
            return Date.UTC(parseInt(m[3], 10), parseInt(m[2], 10) - 1, parseInt(m[1], 10));
        }
        // YYYY-mm-dd
        m = s.match(/^(\d{4})-(\d{2})-(\d{2})(?:\s+(\d{2}):(\d{2})(?::(\d{2}))?)?$/);
        if (m) {
            return Date.UTC(
                parseInt(m[1], 10),
                parseInt(m[2], 10) - 1,
                parseInt(m[3], 10),
                m[4] ? parseInt(m[4], 10) : 0,
                m[5] ? parseInt(m[5], 10) : 0,
                m[6] ? parseInt(m[6], 10) : 0
            );
        }
        return null;
    }

    function parseDtNumeric(text) {
        const s = String(text || '').trim();
        if (!s || s === '-' || s === '—' || s === '–') return 0;
        if (!/^[-+]?\s*(?:rs\.?|pkr)?\s*-?[\d,]+(?:\.\d+)?(?:\s*(?:bills?|ctns?|items?|pcs?|sheets?))?$/i.test(s)) {
            return null;
        }
        const cleaned = s.replace(/rs\.?|pkr|bills?|ctns?|items?|pcs?|sheets?|,/gi, '').replace(/\s+/g, '');
        const num = parseFloat(cleaned);
        return Number.isFinite(num) ? num : null;
    }

    function detectColumnType(rows, colIdx, th) {
        const explicit = (th.getAttribute('data-dt-type') || '').toLowerCase();
        if (explicit === 'date' || explicit === 'number' || explicit === 'text') {
            return explicit;
        }
        let nonEmpty = 0;
        let dateHits = 0;
        let numHits = 0;

        for (let i = 0; i < rows.length; i++) {
            const cell = rows[i].children[colIdx];
            if (!cell) continue;
            const sortAttr = cell.getAttribute('data-sort');
            if (sortAttr !== null && sortAttr !== '') {
                nonEmpty++;
                if (/^-?\d+(?:\.\d+)?$/.test(sortAttr.trim())) {
                    numHits++;
                    continue;
                }
                if (parseDtDateTs(sortAttr) !== null) {
                    dateHits++;
                    continue;
                }
            }
            const txt = (cell.textContent || '').trim();
            if (!txt) continue;
            nonEmpty++;
            if (parseDtDateTs(txt) !== null) {
                dateHits++;
            } else if (parseDtNumeric(txt) !== null) {
                numHits++;
            }
        }

        if (nonEmpty > 0) {
            if (dateHits / nonEmpty >= 0.7) return 'date';
            if (numHits / nonEmpty >= 0.7) return 'number';
        }
        return 'text';
    }

    function getCellSortKey(cell, colType) {
        if (!cell) return colType === 'number' || colType === 'date' ? 0 : '';
        const attr = cell.getAttribute('data-sort');
        if (attr !== null) {
            if (colType === 'number') {
                const n = parseFloat(attr);
                return Number.isFinite(n) ? n : 0;
            }
            if (colType === 'date') {
                const ts = parseDtDateTs(attr);
                if (ts !== null) return ts;
                const n = parseFloat(attr);
                return Number.isFinite(n) ? n : 0;
            }
            return attr.trim().toLowerCase();
        }
        const txt = (cell.textContent || '').trim();
        if (colType === 'date') {
            const ts = parseDtDateTs(txt);
            return ts !== null ? ts : 0;
        }
        if (colType === 'number') {
            const n = parseDtNumeric(txt);
            return n !== null ? n : 0;
        }
        return txt.toLowerCase();
    }

    function buildDmsDataTableChrome(table, opts) {
        const { allowedLengths, defaultPageLength, showResetBtn = true } = opts;
        const responsiveWrap = table.closest('.table-responsive') || table;
        const parentHost = responsiveWrap.parentNode;

        const controlsBar = document.createElement('div');
        controlsBar.className = 'dms-dt-controls no-print';

        const lengthWrap = document.createElement('div');
        lengthWrap.className = 'dms-dt-length-wrap';
        lengthWrap.innerHTML = '<span>Show</span>';
        const lengthSelect = document.createElement('select');
        lengthSelect.className = 'form-select form-select-sm';
        allowedLengths.forEach(val => {
            const opt = document.createElement('option');
            opt.value = String(val);
            opt.textContent = val === -1 ? 'All' : String(val);
            if (val === defaultPageLength) opt.selected = true;
            lengthSelect.appendChild(opt);
        });
        lengthWrap.appendChild(lengthSelect);
        const entriesLbl = document.createElement('span');
        entriesLbl.textContent = 'entries';
        lengthWrap.appendChild(entriesLbl);

        const searchWrap = document.createElement('div');
        searchWrap.className = 'dms-dt-search-wrap';
        const resetSortBtn = document.createElement('button');
        resetSortBtn.type = 'button';
        resetSortBtn.className = 'btn btn-sm btn-outline-secondary py-1 px-2 d-none dms-dt-reset-btn';
        resetSortBtn.title = 'Clear saved sort order';
        resetSortBtn.innerHTML = '<i class="bi bi-arrow-counterclockwise me-1"></i>Reset Sort';
        const searchLabel = document.createElement('span');
        searchLabel.textContent = 'Search:';
        const searchGroup = document.createElement('div');
        searchGroup.className = 'input-group input-group-sm';
        const searchIcon = document.createElement('span');
        searchIcon.className = 'input-group-text bg-white border-end-0 text-muted';
        searchIcon.innerHTML = '<i class="bi bi-search"></i>';
        const searchInput = document.createElement('input');
        searchInput.type = 'search';
        searchInput.className = 'form-control form-control-sm border-start-0';
        searchInput.placeholder = 'Filter table...';
        searchGroup.appendChild(searchIcon);
        searchGroup.appendChild(searchInput);
        if (showResetBtn) searchWrap.appendChild(resetSortBtn);
        searchWrap.appendChild(searchLabel);
        searchWrap.appendChild(searchGroup);

        controlsBar.appendChild(lengthWrap);
        controlsBar.appendChild(searchWrap);
        parentHost.insertBefore(controlsBar, responsiveWrap);

        const footerBar = document.createElement('div');
        footerBar.className = 'dms-dt-footer no-print';
        const infoDiv = document.createElement('div');
        infoDiv.className = 'dms-dt-info';
        const navWrap = document.createElement('nav');
        const ul = document.createElement('ul');
        ul.className = 'pagination pagination-sm mb-0';
        navWrap.appendChild(ul);
        footerBar.appendChild(infoDiv);
        footerBar.appendChild(navWrap);
        parentHost.insertBefore(footerBar, responsiveWrap.nextSibling);

        return { controlsBar, lengthSelect, resetSortBtn, searchInput, footerBar, infoDiv, ul };
    }

    function renderDmsPageButtons(ul, currentPage, totalPages, onNavigate) {
        ul.innerHTML = '';
        if (totalPages <= 1) return;

        const addBtn = (label, targetPage, disabled, active) => {
            const li = document.createElement('li');
            li.className = 'page-item' + (disabled ? ' disabled' : '') + (active ? ' active' : '');
            const a = document.createElement('a');
            a.className = 'page-link';
            a.href = '#';
            a.textContent = label;
            a.addEventListener('click', (e) => {
                e.preventDefault();
                if (disabled || active) return;
                onNavigate(targetPage);
            });
            li.appendChild(a);
            ul.appendChild(li);
        };

        addBtn('Prev', currentPage - 1, currentPage <= 1, false);

        const pages = [];
        for (let p = 1; p <= totalPages; p++) {
            if (p === 1 || p === totalPages || Math.abs(p - currentPage) <= 2) {
                pages.push(p);
            } else if (pages[pages.length - 1] !== '...') {
                pages.push('...');
            }
        }
        pages.forEach(p => {
            if (p === '...') {
                addBtn('...', 1, true, false);
            } else {
                addBtn(String(p), p, false, p === currentPage);
            }
        });

        addBtn('Next', currentPage + 1, currentPage >= totalPages, false);
    }

    function initSingleDmsDataTable(table, tableIdx) {
        if (!table || table.dataset.dtInit === '1') return;
        const thead = table.tHead;
        const tbody = table.tBodies && table.tBodies[0];
        if (!thead || !tbody || !thead.rows.length) return;

        table.dataset.dtInit = '1';
        table.classList.add('dms-datatable');

        const headerRow = thead.rows[thead.rows.length - 1];
        const ths = Array.from(headerRow.children);

        // Identify actual data rows vs PHP empty-state colspan row
        const allInitialRows = Array.from(tbody.rows);
        const dataRows = allInitialRows.filter(tr => {
            const firstCell = tr.cells[0];
            return !(tr.cells.length === 1 && firstCell && firstCell.hasAttribute('colspan'));
        });
        const emptyRow = allInitialRows.find(tr => {
            const firstCell = tr.cells[0];
            return tr.cells.length === 1 && firstCell && firstCell.hasAttribute('colspan');
        }) || null;

        dataRows.forEach((tr, idx) => {
            tr.dataset.dtOrigIdx = String(idx);
            tr.dataset.dtSearch = (tr.textContent || '').replace(/\s+/g, ' ').trim();
        });

        // Dynamic no-match row for search
        let noMatchRow = null;
        if (!emptyRow) {
            noMatchRow = document.createElement('tr');
            noMatchRow.className = 'dms-dt-empty-search dms-dt-hidden';
            const td = document.createElement('td');
            td.colSpan = ths.length;
            td.className = 'text-center py-4 text-muted';
            td.innerHTML = '<i class="bi bi-search me-1"></i> No matching records found.';
            noMatchRow.appendChild(td);
            tbody.appendChild(noMatchRow);
        }

        const defaultPageLength = parseInt(table.getAttribute('data-dt-page-length') || '25', 10) || 25;
        const allowedLengths = [10, 25, 50, 100, -1];
        const customKey = table.getAttribute('data-dt-storage-key');
        const storageKey = customKey
            ? ('dms_dt_' + customKey)
            : ('dms_dt_' + (window.location.pathname || 'page') + '_' + (table.id || (tableIdx ?? 0)));

        const loadDtConfig = () => {
            try {
                const raw = window.localStorage.getItem(storageKey);
                if (!raw) return null;
                const parsed = JSON.parse(raw);
                return (parsed && typeof parsed === 'object') ? parsed : null;
            } catch (_) {
                return null;
            }
        };

        const saveDtConfig = () => {
            try {
                if (state.sortCol < 0 && state.pageLength === defaultPageLength) {
                    window.localStorage.removeItem(storageKey);
                } else {
                    window.localStorage.setItem(storageKey, JSON.stringify({
                        sortCol: state.sortCol,
                        sortDir: state.sortDir,
                        pageLength: state.pageLength
                    }));
                }
            } catch (_) {}
        };

        const state = {
            pageLength: defaultPageLength,
            currentPage: 1,
            searchQuery: '',
            sortCol: -1,
            sortDir: 'asc'
        };

        const { lengthSelect, resetSortBtn, searchInput, infoDiv, ul } = buildDmsDataTableChrome(table, {
            allowedLengths,
            defaultPageLength: state.pageLength,
            showResetBtn: true
        });

        // Configure sortable columns
        const colMeta = ths.map((th, idx) => {
            const explicitOrderable = th.getAttribute('data-orderable');
            const hasCheckbox = !!th.querySelector('input[type="checkbox"]');
            const txt = (th.textContent || '').trim().toLowerCase();
            const isActionCol = txt === 'actions' || txt === 'action';
            const sortable = explicitOrderable !== 'false' && !hasCheckbox && !isActionCol;
            const type = sortable ? detectColumnType(dataRows, idx, th) : 'text';

            if (sortable) {
                th.classList.add('dms-dt-sortable');
                th.setAttribute('title', 'Click to sort (auto-saved)');
                const icon = document.createElement('i');
                icon.className = 'bi bi-arrow-down-up dms-dt-sort-icon';
                th.appendChild(icon);

                th.addEventListener('click', () => {
                    if (dataRows.length === 0) return;
                    if (state.sortCol === idx) {
                        state.sortDir = state.sortDir === 'asc' ? 'desc' : 'asc';
                    } else {
                        state.sortCol = idx;
                        state.sortDir = 'asc';
                    }
                    state.currentPage = 1;
                    saveDtConfig();
                    render();
                });
            }
            return { th, sortable, type };
        });

        function buildPageButtons(totalPages) { /* replaced by renderDmsPageButtons */ }

        function render() {
            // Update header arrows & reset button visibility
            resetSortBtn.classList.toggle('d-none', state.sortCol < 0);
            colMeta.forEach((meta, idx) => {
                if (!meta.sortable) return;
                meta.th.classList.remove('dms-dt-sort-asc', 'dms-dt-sort-desc');
                const icon = meta.th.querySelector('.dms-dt-sort-icon');
                if (idx === state.sortCol) {
                    meta.th.classList.add(state.sortDir === 'asc' ? 'dms-dt-sort-asc' : 'dms-dt-sort-desc');
                    if (icon) {
                        icon.className = state.sortDir === 'asc'
                            ? 'bi bi-sort-up-alt dms-dt-sort-icon'
                            : 'bi bi-sort-down dms-dt-sort-icon';
                    }
                } else if (icon) {
                    icon.className = 'bi bi-arrow-down-up dms-dt-sort-icon';
                }
            });

            // Sort rows in DOM (or restore original server order when sortCol === -1)
            const sorted = dataRows.slice();
            if (state.sortCol >= 0) {
                const colType = colMeta[state.sortCol].type;
                const dir = state.sortDir === 'asc' ? 1 : -1;
                sorted.sort((a, b) => {
                    const ka = getCellSortKey(a.children[state.sortCol], colType);
                    const kb = getCellSortKey(b.children[state.sortCol], colType);
                    let cmp = 0;
                    if (colType === 'number' || colType === 'date') {
                        cmp = (ka === kb) ? 0 : (ka < kb ? -1 : 1);
                    } else {
                        cmp = String(ka).localeCompare(String(kb), undefined, { numeric: true, sensitivity: 'base' });
                    }
                    if (cmp !== 0) return cmp * dir;
                    return parseInt(a.dataset.dtOrigIdx, 10) - parseInt(b.dataset.dtOrigIdx, 10);
                });
            }
            if (dataRows.length > 0) {
                const frag = document.createDocumentFragment();
                sorted.forEach(tr => frag.appendChild(tr));
                tbody.appendChild(frag);
                if (noMatchRow) tbody.appendChild(noMatchRow);
            }

            // Filter rows
            const q = state.searchQuery.trim();
            const matched = q
                ? sorted.filter(tr => window.dmsMatchSearchTokens(tr.dataset.dtSearch || '', q))
                : sorted;

            const total = dataRows.length;
            const filteredTotal = matched.length;
            const len = state.pageLength <= 0 ? (filteredTotal || 1) : state.pageLength;
            const totalPages = filteredTotal > 0 ? Math.ceil(filteredTotal / len) : 1;
            if (state.currentPage > totalPages) state.currentPage = totalPages;
            if (state.currentPage < 1) state.currentPage = 1;

            const startIdx = filteredTotal === 0 ? 0 : (state.currentPage - 1) * len;
            const endIdx = filteredTotal === 0 ? 0 : Math.min(startIdx + len, filteredTotal);
            const visibleSet = new Set(matched.slice(startIdx, endIdx));

            dataRows.forEach(tr => {
                tr.classList.toggle('dms-dt-hidden', !visibleSet.has(tr));
            });

            if (emptyRow) {
                emptyRow.classList.toggle('dms-dt-hidden', total > 0);
            }
            if (noMatchRow) {
                noMatchRow.classList.toggle('dms-dt-hidden', !(total > 0 && filteredTotal === 0));
            }

            if (filteredTotal === 0) {
                infoDiv.textContent = total > 0
                    ? `Showing 0 to 0 of 0 entries (filtered from ${total} total entries)`
                    : 'Showing 0 to 0 of 0 entries';
            } else {
                const suffix = (q && filteredTotal !== total) ? ` (filtered from ${total} total entries)` : '';
                infoDiv.textContent = `Showing ${startIdx + 1} to ${endIdx} of ${filteredTotal} entries${suffix}`;
            }

            renderDmsPageButtons(ul, state.currentPage, totalPages, (targetPage) => {
                state.currentPage = targetPage;
                render();
            });
        }

        lengthSelect.addEventListener('change', () => {
            state.pageLength = parseInt(lengthSelect.value, 10);
            state.currentPage = 1;
            saveDtConfig();
            render();
        });

        resetSortBtn.addEventListener('click', () => {
            state.sortCol = -1;
            state.sortDir = 'asc';
            state.currentPage = 1;
            saveDtConfig();
            render();
        });

        searchInput.addEventListener('input', () => {
            state.searchQuery = searchInput.value;
            state.currentPage = 1;
            render();
        });

        // Optional default sort attribute e.g. data-dt-default-sort="1:desc"
        const defSort = table.getAttribute('data-dt-default-sort');
        if (defSort && defSort.includes(':')) {
            const [cStr, dStr] = defSort.split(':');
            const cIdx = parseInt(cStr, 10);
            if (!Number.isNaN(cIdx) && colMeta[cIdx] && colMeta[cIdx].sortable) {
                state.sortCol = cIdx;
                state.sortDir = dStr === 'desc' ? 'desc' : 'asc';
            }
        }

        // Restore saved user configuration from localStorage (overrides default)
        const savedCfg = loadDtConfig();
        if (savedCfg) {
            if (Number.isInteger(savedCfg.pageLength) && allowedLengths.includes(savedCfg.pageLength)) {
                state.pageLength = savedCfg.pageLength;
                lengthSelect.value = String(state.pageLength);
            }
            if (Number.isInteger(savedCfg.sortCol) && savedCfg.sortCol >= 0 && colMeta[savedCfg.sortCol] && colMeta[savedCfg.sortCol].sortable) {
                state.sortCol = savedCfg.sortCol;
                state.sortDir = savedCfg.sortDir === 'desc' ? 'desc' : 'asc';
            } else if (savedCfg.sortCol === -1) {
                state.sortCol = -1;
                state.sortDir = 'asc';
            }
        }

        render();
    }

    function initServerDmsDataTable(table) {
        if (!table || table.dataset.dtInit === '1') return;
        const thead = table.tHead;
        const tbody = table.tBodies && table.tBodies[0];
        if (!thead || !tbody || !thead.rows.length) return;

        table.dataset.dtInit = '1';
        table.classList.add('dms-datatable');

        const allowedLengths = [25, 50, 100, 250];
        const state = {
            pageLength: parseInt(table.getAttribute('data-dt-page-length') || '25', 10) || 25,
            currentPage: parseInt(table.getAttribute('data-dt-page') || '1', 10) || 1,
            totalRows: parseInt(table.getAttribute('data-dt-total') || '0', 10) || 0,
            searchQuery: table.getAttribute('data-dt-search') || '',
            sortKey: table.getAttribute('data-dt-sort') || '',
            sortDir: table.getAttribute('data-dt-dir') === 'desc' ? 'desc' : 'asc'
        };

        const { lengthSelect, resetSortBtn, searchInput, infoDiv, ul } = buildDmsDataTableChrome(table, {
            allowedLengths,
            defaultPageLength: state.pageLength,
            showResetBtn: true
        });
        if (state.searchQuery) searchInput.value = state.searchQuery;

        const headerRow = thead.rows[thead.rows.length - 1];
        const ths = Array.from(headerRow.children);
        const colMeta = ths.map(th => {
            const key = th.getAttribute('data-sort-key') || '';
            if (key) {
                th.classList.add('dms-dt-sortable');
                th.setAttribute('title', 'Click to sort on server');
                const icon = document.createElement('i');
                icon.className = 'bi bi-arrow-down-up dms-dt-sort-icon';
                th.appendChild(icon);
                th.addEventListener('click', () => {
                    if (state.sortKey === key) {
                        state.sortDir = state.sortDir === 'asc' ? 'desc' : 'asc';
                    } else {
                        state.sortKey = key;
                        state.sortDir = 'asc';
                    }
                    state.currentPage = 1;
                    fetchPage();
                });
            }
            return { th, key };
        });

        function updateChrome() {
            resetSortBtn.classList.toggle('d-none', !state.sortKey);
            colMeta.forEach(meta => {
                if (!meta.key) return;
                meta.th.classList.remove('dms-dt-sort-asc', 'dms-dt-sort-desc');
                const icon = meta.th.querySelector('.dms-dt-sort-icon');
                if (meta.key === state.sortKey) {
                    meta.th.classList.add(state.sortDir === 'asc' ? 'dms-dt-sort-asc' : 'dms-dt-sort-desc');
                    if (icon) {
                        icon.className = state.sortDir === 'asc'
                            ? 'bi bi-sort-up-alt dms-dt-sort-icon'
                            : 'bi bi-sort-down dms-dt-sort-icon';
                    }
                } else if (icon) {
                    icon.className = 'bi bi-arrow-down-up dms-dt-sort-icon';
                }
            });

            const total = state.totalRows;
            const totalPages = total > 0 ? Math.ceil(total / state.pageLength) : 1;
            if (state.currentPage > totalPages) state.currentPage = totalPages;
            if (state.currentPage < 1) state.currentPage = 1;

            if (total === 0) {
                infoDiv.textContent = 'Showing 0 to 0 of 0 entries';
            } else {
                const start = (state.currentPage - 1) * state.pageLength + 1;
                const end = Math.min(state.currentPage * state.pageLength, total);
                infoDiv.textContent = `Showing ${start} to ${end} of ${total.toLocaleString()} entries`;
            }

            renderDmsPageButtons(ul, state.currentPage, totalPages, (targetPage) => {
                state.currentPage = targetPage;
                fetchPage();
            });
        }

        let activeCtrl = null;
        async function fetchPage() {
            if (activeCtrl) activeCtrl.abort();
            activeCtrl = new AbortController();

            const url = new URL(table.getAttribute('data-dt-ajax-url') || window.location.href, window.location.origin);
            const params = new URLSearchParams();
            const filterSel = table.getAttribute('data-dt-filter-form');
            const filterForm = filterSel ? document.querySelector(filterSel) : null;
            if (filterForm) {
                new FormData(filterForm).forEach((val, key) => params.set(key, String(val)));
            } else {
                new URLSearchParams(window.location.search).forEach((val, key) => params.set(key, val));
            }
            params.set('ajax', '1');
            params.set('dt_page', String(state.currentPage));
            params.set('dt_len', String(state.pageLength));
            params.set('dt_search', state.searchQuery.trim());
            if (state.sortKey) {
                params.set('dt_sort', state.sortKey);
                params.set('dt_dir', state.sortDir);
            } else {
                params.delete('dt_sort');
                params.delete('dt_dir');
            }
            url.search = params.toString();

            table.style.opacity = '0.55';
            try {
                const res = await fetch(url.toString(), { signal: activeCtrl.signal, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                const data = await res.json();
                if (!res.ok || !data || data.error) throw new Error(data?.error || 'Failed to load table');
                tbody.innerHTML = data.rows_html || '';
                state.totalRows = parseInt(data.total_rows || '0', 10) || 0;
                state.currentPage = parseInt(data.page || '1', 10) || 1;
                const badgeTarget = table.getAttribute('data-dt-total-target');
                if (badgeTarget) {
                    const el = document.querySelector(badgeTarget);
                    if (el) el.textContent = Number(state.totalRows).toLocaleString();
                }
                updateChrome();
            } catch (err) {
                if (err.name !== 'AbortError') console.error('DMS server DataTable error:', err);
            } finally {
                table.style.opacity = '';
            }
        }

        lengthSelect.addEventListener('change', () => {
            state.pageLength = parseInt(lengthSelect.value, 10) || 25;
            state.currentPage = 1;
            fetchPage();
        });

        resetSortBtn.addEventListener('click', () => {
            state.sortKey = '';
            state.sortDir = 'asc';
            state.currentPage = 1;
            fetchPage();
        });

        let searchTimer = null;
        searchInput.addEventListener('input', () => {
            state.searchQuery = searchInput.value;
            state.currentPage = 1;
            clearTimeout(searchTimer);
            searchTimer = setTimeout(fetchPage, 250);
        });

        updateChrome();
    }

    function initDmsDataTables() {
        document.querySelectorAll('table.dms-server-datatable, table[data-dms-server-datatable="true"]').forEach(t => initServerDmsDataTable(t));
        document.querySelectorAll('table.dms-datatable:not(.dms-server-datatable), table[data-dms-datatable="true"]:not([data-dms-server-datatable="true"])').forEach((t, idx) => initSingleDmsDataTable(t, idx));
    }

    window.DMSDataTable = {
        initAll: initDmsDataTables,
        initTable: initSingleDmsDataTable,
        initServerTable: initServerDmsDataTable
    };

    /**
     * Lazy-render at most `limit` product cards in POS create pages (PO, Order, Invoice)
     * so 3,000+ catalog DBs never freeze the browser DOM on page load.
     */
    window.dmsRenderLazyPosGrid = function (cfg) {
        const grid = document.getElementById(cfg.gridId || 'productCardsGrid');
        if (!grid) return;

        const products = Array.isArray(cfg.products) ? cfg.products : [];
        const query = (cfg.query || '').trim();
        const activeCat = String(cfg.categoryId || '');
        const activeSup = String(cfg.supplierId || '');
        const limit = cfg.limit || 60;
        const currency = cfg.currency || 'Rs.';
        const clickFn = cfg.clickFn || 'addProductToCart';
        const isPurchase = !!cfg.isPurchase;
        const pharmaMode = !!cfg.pharmaMode;
        const esc = (s) => String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

        const matched = [];
        for (let i = 0; i < products.length; i++) {
            const p = products[i];
            if (activeCat && String(p.category_id || '') !== activeCat) continue;
            if (activeSup && String(p.supplier_id || 0) !== activeSup) continue;
            if (query) {
                const target = (
                    (p.product_name || '') + ' ' +
                    (p.generic_name || '') + ' ' +
                    (p.product_code || '') + ' ' +
                    (p.barcode || '') + ' ' +
                    (p.packing_description || '') + ' ' +
                    (p.brand_name || '') + ' ' +
                    (p.category_name || '')
                ).toLowerCase();
                const ok = typeof window.dmsMatchSearchTokens === 'function'
                    ? window.dmsMatchSearchTokens(target, query)
                    : target.includes(query.toLowerCase());
                if (!ok) continue;
            }
            matched.push(p);
        }

        if (matched.length === 0) {
            grid.innerHTML = `
                <div id="noProductsSupplierNotice" class="col-12 text-center py-5 text-muted">
                    <i class="bi bi-box-seam fs-1 d-block mb-2 text-secondary opacity-50"></i>
                    <div class="fw-semibold">No products found for this selection.</div>
                    <small class="text-muted">${activeSup ? 'This supplier has no products linked under this filter.' : 'Try clearing search or changing category/supplier filters.'}</small>
                </div>`;
            if (typeof cfg.afterRender === 'function') cfg.afterRender([]);
            return;
        }

        const slice = matched.slice(0, limit);
        const parts = [];
        for (let i = 0; i < slice.length; i++) {
            const p = slice[i];
            const id = p.id;
            const packsPerCtn = parseFloat(p.carton_qty) > 0 ? parseFloat(p.carton_qty) : 1;
            const pcsPerPack = parseFloat(p.pack_qty) > 0 ? parseFloat(p.pack_qty) : 1;
            const pcsPerCtn = packsPerCtn * pcsPerPack;
            const saleable = parseFloat(p.saleable_qty) || 0;
            const isOut = saleable <= 0;
            const ratioText = p.packing_description ? p.packing_description : (pcsPerPack > 1 ? `1*${packsPerCtn}*${pcsPerPack}` : `1*${packsPerCtn}`);

            let ctnRate, pkRate, pcRate;
            if (isPurchase) {
                ctnRate = parseFloat(p.purchase_carton_rate) > 0 ? parseFloat(p.purchase_carton_rate) : (parseFloat(p.carton_rate) > 0 ? parseFloat(p.carton_rate) : (parseFloat(p.wholesale_rate) || 0));
                pkRate = packsPerCtn > 0 ? (ctnRate / packsPerCtn) : ctnRate;
                pcRate = parseFloat(p.purchase_piece_rate) > 0 ? parseFloat(p.purchase_piece_rate) : (parseFloat(p.piece_rate) > 0 ? parseFloat(p.piece_rate) : (pcsPerCtn > 0 ? ctnRate / pcsPerCtn : ctnRate));
            } else {
                const r = typeof cfg.getRates === 'function' ? cfg.getRates(p) : null;
                ctnRate = r ? r.carton_rate : (parseFloat(p.carton_rate) || 0);
                pkRate = r ? r.pack_rate : (packsPerCtn > 0 ? (ctnRate / packsPerCtn) : ctnRate);
                pcRate = r ? r.piece_rate : (parseFloat(p.piece_rate) || 0);
            }
            const uLabels = window.dmsGetPharmaUnitLabels(p, pharmaMode);

            const stockTxt = isOut ? '<i class="bi bi-x-circle me-1"></i>Out of stock' : `<i class="bi bi-box-seam me-1"></i>${saleable.toLocaleString()} ${esc(uLabels.base)} avail`;
            const badgeText = cfg.badgeDefault || '0 in cart';

            parts.push(`
                <div class="pos-product-card ${isOut ? 'out-of-stock' : ''}"
                     id="card_prod_${id}"
                     data-id="${id}"
                     data-name="${esc(p.product_name)}"
                     data-code="${esc(p.product_code)}"
                     data-cat="${esc(p.category_id)}"
                     data-supplier-id="${parseInt(p.supplier_id || 0, 10)}"
                     data-rate="${ctnRate}"
                     data-carton-rate="${ctnRate}"
                     data-piece-rate="${pcRate}"
                     data-packs-per-ctn="${packsPerCtn}"
                     data-pcs-per-pack="${pcsPerPack}"
                     data-pcs-per-ctn="${pcsPerCtn}"
                     onclick="${clickFn}(${id})">
                    <span class="card-badge-cart d-none" id="badge_cart_${id}">${esc(badgeText)}</span>
                    <button type="button" class="btn-card-info" title="View Product Rates & Prices" onclick="showProductPriceModal(event, ${id})">
                        <i class="bi bi-info-circle"></i>
                    </button>
                    <div>
                        <div class="prod-name">${esc(p.product_name)}</div>
                        <div class="prod-meta">
                            <span>Pack: <strong>${esc(ratioText)}</strong></span> &bull;
                            <span>${esc(p.product_code)}</span>
                        </div>
                    </div>
                    <div class="prod-rates-row">
                        <span class="rate-item rate-ctn" id="card_c_rate_${id}">${isPurchase ? 'Cost: ' : ''}${esc(currency)} ${Math.round(ctnRate).toLocaleString()} <span class="rate-unit">/ ${esc(uLabels.major)}</span></span>
                        <span class="rate-sep">|</span>
                        <span class="rate-item rate-pack" id="card_pk_rate_${id}">${esc(currency)} ${pkRate.toFixed(2)} <span class="rate-unit">/ ${esc(uLabels.mid)}</span></span>
                        <span class="rate-sep">|</span>
                        <span class="rate-item rate-pc" id="card_pc_rate_${id}">${esc(currency)} ${pcRate.toFixed(2)} <span class="rate-unit">/ ${esc(uLabels.base)}</span></span>
                    </div>
                    <div class="prod-stock-row">
                        <div class="prod-stock ${isOut ? 'text-danger' : 'text-success'}">${stockTxt}</div>
                    </div>
                </div>`);
        }

        if (matched.length > slice.length) {
            parts.push(`
                <div class="col-12 text-center py-2" style="grid-column: 1 / -1;">
                    <span class="small text-muted me-2">Showing ${slice.length} of ${matched.length.toLocaleString()} matching products — type to search faster</span>
                    <button type="button" class="btn btn-xs btn-outline-primary py-0 px-2 dms-pos-load-more">Show ${Math.min(60, matched.length - slice.length)} More</button>
                </div>`);
        }

        grid.innerHTML = parts.join('');
        const moreBtn = grid.querySelector('.dms-pos-load-more');
        if (moreBtn && typeof cfg.onLoadMore === 'function') {
            moreBtn.addEventListener('click', cfg.onLoadMore);
        }
        if (typeof cfg.afterRender === 'function') cfg.afterRender(slice);
    };

    window.dmsGetPharmaUnitLabels = function (p, pharmaMode) {
        const isPharma = (pharmaMode !== undefined) ? !!pharmaMode : !!window.DMS_PHARMA_MODE;
        if (!isPharma) {
            return { major: 'Ctn', mid: 'Pack', base: 'Pc' };
        }
        const rawUnit = String(p?.unit_symbol || p?.unit_name || '').trim().toLowerCase();
        const packDesc = String(p?.packing_description || '').trim().toLowerCase();
        const pcsPerPack = parseFloat(p?.pack_qty) || 1;
        const shortMap = {
            tablet: 'Tab', tab: 'Tab', tablets: 'Tab',
            capsule: 'Cap', cap: 'Cap', capsules: 'Cap',
            bottle: 'Btl', btl: 'Btl', syrup: 'Btl', syr: 'Btl', suspension: 'Btl',
            vial: 'Vial', injection: 'Vial', inj: 'Vial',
            ampoule: 'Amp', amp: 'Amp',
            tube: 'Tube', cream: 'Tube', ointment: 'Tube', gel: 'Tube',
            sachet: 'Sachet', inhaler: 'Inh', inh: 'Inh',
            drop: 'Drop', drops: 'Drop', patch: 'Patch',
            strip: 'Strip', box: 'Box'
        };
        let baseShort = shortMap[rawUnit] || (rawUnit ? rawUnit.slice(0, 6) : 'Unit');
        if (pcsPerPack <= 1 && ['Btl', 'Vial', 'Amp', 'Tube', 'Sachet', 'Inh', 'Drop', 'Patch'].includes(baseShort)) {
            return {
                major: packDesc.includes('box') ? 'Box' : 'Ctn',
                mid: baseShort,
                base: baseShort
            };
        }
        if (['Unit', 'Pcs', 'Box', 'Strip'].includes(baseShort)) {
            baseShort = packDesc.includes('cap') ? 'Cap' : 'Tab';
        }
        return {
            major: (packDesc.includes('ctn') || packDesc.includes('carton')) ? 'Ctn' : 'Box',
            mid: (packDesc.includes('box') && packDesc.includes('ctn')) ? 'Box' : 'Strip',
            base: baseShort
        };
    };

    window.dmsFormatCartUnitLabel = function (p, unitCode, pharmaMode) {
        const isPharma = (pharmaMode !== undefined) ? !!pharmaMode : !!window.DMS_PHARMA_MODE;
        if (!isPharma) {
            return unitCode === 'pcs' ? 'Piece' : (unitCode === 'pack' ? 'Pack' : 'Carton');
        }
        const lbl = window.dmsGetPharmaUnitLabels(p || {}, true);
        if (unitCode === 'pcs') return lbl.base;
        if (unitCode === 'pack') return lbl.mid;
        return lbl.major;
    };

    window.dmsRenderCartUnitOptions = function (p, selectedUnit, pharmaMode) {
        const isPharma = (pharmaMode !== undefined) ? !!pharmaMode : !!window.DMS_PHARMA_MODE;
        const lbl = isPharma ? window.dmsGetPharmaUnitLabels(p || {}, true) : { major: 'Ctn', mid: 'Pack', base: 'Pcs' };
        const esc = (s) => String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
        const sel = selectedUnit || 'ctn';
        return `<option value="ctn" ${sel === 'ctn' ? 'selected' : ''}>${esc(lbl.major)}</option>`
             + `<option value="pack" ${sel === 'pack' ? 'selected' : ''}>${esc(lbl.mid)}</option>`
             + `<option value="pcs" ${sel === 'pcs' ? 'selected' : ''}>${esc(lbl.base)}</option>`;
    };

    window.applyPharmaPackPreset = function () {
        const presetEl = document.getElementById('pharmaPresetSelect');
        if (!presetEl || !presetEl.value) return;
        const presets = {
            box_tab:      { ctn: 10, pack: 10, unit: 'tablet',  divisible: true,  desc: '1 Box x 10 Strip x 10 Tablet' },
            box_cap:      { ctn: 10, pack: 10, unit: 'capsule', divisible: true,  desc: '1 Box x 10 Strip x 10 Capsule' },
            strip_tab:    { ctn: 1,  pack: 14, unit: 'tablet',  divisible: true,  desc: '1 Strip x 14 Tablet' },
            syrup_ctn:    { ctn: 24, pack: 1,  unit: 'bottle',  divisible: false, desc: '1 Carton x 24 Bottle' },
            syrup_single: { ctn: 1,  pack: 1,  unit: 'bottle',  divisible: false, desc: '1 Bottle x 1 Bottle' },
            vial_ctn:     { ctn: 10, pack: 1,  unit: 'vial',    divisible: false, desc: '1 Box x 10 Vial' },
            ampoule:      { ctn: 10, pack: 1,  unit: 'ampoule', divisible: false, desc: '1 Box x 10 Ampoule' },
            tube:         { ctn: 12, pack: 1,  unit: 'tube',    divisible: false, desc: '1 Box x 12 Tube' },
            sachet:       { ctn: 20, pack: 1,  unit: 'sachet',  divisible: false, desc: '1 Box x 20 Sachet' },
            inhaler:      { ctn: 1,  pack: 1,  unit: 'inhaler', divisible: false, desc: '1 Inhaler' },
            drops:        { ctn: 12, pack: 1,  unit: 'drops',   divisible: false, desc: '1 Box x 12 Drops Bottle' }
        };
        const cfg = presets[presetEl.value];
        if (!cfg) return;

        const ctnEl  = document.getElementById('input_carton_qty');
        const packEl = document.getElementById('input_pack_qty');
        const descEl = document.getElementById('input_packing_description');
        const chkEl  = document.getElementById('pharmaDivisibleChk');
        const unitSel = document.getElementById('select_base_unit_id');

        if (ctnEl) ctnEl.value = cfg.ctn;
        if (packEl) packEl.value = cfg.pack;
        if (descEl) descEl.value = cfg.desc;
        if (chkEl) chkEl.checked = cfg.divisible;

        if (unitSel) {
            for (const opt of unitSel.options) {
                const nm = (opt.getAttribute('data-name') || opt.textContent || '').toLowerCase();
                if (nm.includes(cfg.unit)) {
                    unitSel.value = opt.value;
                    break;
                }
            }
        }
        if (typeof window.updateConversionPreview === 'function') window.updateConversionPreview();
    };

    window.togglePharmaDivisible = function () {
        const chkEl  = document.getElementById('pharmaDivisibleChk');
        const packEl = document.getElementById('input_pack_qty');
        if (!chkEl || !packEl) return;
        if (!chkEl.checked) {
            packEl.value = '1.00';
        } else if (parseFloat(packEl.value) <= 1) {
            packEl.value = '10.00';
        }
        if (typeof window.updateConversionPreview === 'function') window.updateConversionPreview();
    };

    /**
     * Fetch a server-generated PDF blob and either share it natively (OS Share Sheet)
     * or trigger download (with AndroidDownloader / browser Blob fallback).
     */
    window.dmsExportPdf = async function ({ url, mode = 'download', filename = 'Statement.pdf', title = 'Customer Statement PDF', btn = null }) {
        if (!url) return;
        let origHtml = '';
        if (btn) {
            origHtml = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>PDF...';
        }

        const triggerBlobDownload = (blob, dlName) => {
            const blobUrl = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = blobUrl;
            a.download = dlName;
            a.style.display = 'none';
            document.body.appendChild(a);
            a.click();
            setTimeout(() => {
                URL.revokeObjectURL(blobUrl);
                a.remove();
            }, 4000);
        };

        try {
            const res = await fetch(url, { credentials: 'same-origin' });
            if (!res.ok) {
                const errText = await res.text();
                throw new Error(errText || ('Failed to generate PDF (HTTP ' + res.status + ')'));
            }

            const hdrName = res.headers.get('X-PDF-Filename');
            const hdrTitle = res.headers.get('X-PDF-Title');
            const finalName = (hdrName && hdrName.trim()) ? hdrName.trim() : filename;
            const finalTitle = (hdrTitle && hdrTitle.trim()) ? hdrTitle.trim() : title;
            const rawBlob = await res.blob();
            const pdfBlob = new Blob([rawBlob], { type: 'application/pdf' });

            if (window.AndroidDownloader && typeof window.AndroidDownloader.downloadBase64 === 'function') {
                const base64 = await new Promise((resolve, reject) => {
                    const reader = new FileReader();
                    reader.onload = () => resolve(String(reader.result || '').split(',')[1] || '');
                    reader.onerror = () => reject(new Error('Failed to encode PDF for Android app.'));
                    reader.readAsDataURL(pdfBlob);
                });
                if (typeof window.AndroidDownloader.downloadAndShareBase64 === 'function') {
                    window.AndroidDownloader.downloadAndShareBase64(finalName, base64);
                } else {
                    window.AndroidDownloader.downloadBase64(finalName, base64);
                }
                return;
            }

            if (mode === 'share' && typeof File !== 'undefined' && navigator.share) {
                const pdfFile = new File([pdfBlob], finalName, { type: 'application/pdf' });
                if (!navigator.canShare || navigator.canShare({ files: [pdfFile] })) {
                    try {
                        await navigator.share({
                            title: finalTitle,
                            text: finalTitle,
                            files: [pdfFile],
                        });
                        if (typeof window.showToast === 'function') {
                            window.showToast('PDF shared successfully.', 'success');
                        }
                        return;
                    } catch (shareErr) {
                        if (shareErr && shareErr.name === 'AbortError') {
                            return; // User cancelled share sheet
                        }
                    }
                }
            }

            triggerBlobDownload(pdfBlob, finalName);
            if (typeof window.showToast === 'function') {
                window.showToast(
                    mode === 'share'
                        ? 'PDF downloaded (' + finalName + ') — attach/share it from Downloads.'
                        : 'PDF downloaded: ' + finalName,
                    'success'
                );
            }
        } catch (err) {
            if (typeof window.showToast === 'function') {
                window.showToast(err && err.message ? err.message : 'Unable to generate PDF.', 'danger');
            } else {
                alert(err && err.message ? err.message : 'Unable to generate PDF.');
            }
        } finally {
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = origHtml;
            }
        }
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => {
            initSidebarCollapse();
            initSidebarScroll();
            initAllCustomerSelects();
            initDateRangeQuickButtons();
            initDmsDataTables();
        });
    } else {
        initSidebarCollapse();
        initSidebarScroll();
        initAllCustomerSelects();
        initDateRangeQuickButtons();
        initDmsDataTables();
    }
    requestAnimationFrame(initSidebarScroll);

})();
