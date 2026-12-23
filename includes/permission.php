<?php
/**
 * DMS - Distribution Management System
 * Role & Permission Enforcement + Granular RBAC Catalog
 */

if (!defined('DMS_RUNNING')) {
    exit('Direct access not permitted.');
}

/**
 * Canonical catalog of granular page & feature permissions added in RBAC v2.
 * Each entry: [module, permission_code, permission_name, description, legacy_sources]
 */
function get_granular_permission_catalog(): array {
    return [
        // Mobile App (Field Sales, Delivery, Warehouse & Cashier Tabs/Actions)
        ['mobile_app', 'mobile_app_access', 'Mobile App Access', 'Open Field Sales & Delivery Mobile App interface and home screen', []],
        ['mobile_app', 'mobile_home_kpis', 'Mobile Home KPIs', 'View daily order, cash collection, route stop, and return counters on Mobile Home', []],
        ['mobile_app', 'mobile_order_book', 'Mobile Order Booking Tab', 'Access Book Order tab, view shop balances/catalog, and book mobile orders', []],
        ['mobile_app', 'mobile_order_pricing_mode', 'Switch Rate Tier (Mobile)', 'Switch between Wholesale and Retail/MRP rates in mobile order cart', []],
        ['mobile_app', 'mobile_order_free_loose', 'Free Loose Scheme (Mobile)', 'Apply Free Loose Pieces trade scheme toggle in mobile cart', []],
        ['mobile_app', 'mobile_delivery_view', 'Mobile Delivery Sheet Tab', 'View assigned delivery run sheets and route shop bills in Mobile App', []],
        ['mobile_app', 'mobile_delivery_update', 'Update Delivery & Cash (Mobile)', 'Record cash collected, credit given, and delivery status on route stops', []],
        ['mobile_app', 'mobile_returns_view', 'Mobile Field Returns Tab', 'View recorded field return entries in Mobile App', []],
        ['mobile_app', 'mobile_returns_create', 'Record Field Returns (Mobile)', 'Submit damaged, expired, or saleable field returns during route', []],
        ['mobile_app', 'mobile_verify_warehouse', 'Warehouse Return Verify (Mobile)', 'Access Verify -> Warehouse Stock sub-tab and restock field returns', []],
        ['mobile_app', 'mobile_verify_cashier', 'Cashier Handover Verify (Mobile)', 'Access Verify -> Cashier Handover sub-tab and settle route cash', []],
        ['mobile_app', 'mobile_switch_staff', 'View All Staff Runs (Mobile)', 'View runs, bookings, and summaries across all salesmen/bookers in Mobile App', []],
        ['mobile_app', 'mobile_booker_analytics', 'Order Booker Analytics & Market Credit', 'View booked orders register, date-filtered charts, and assigned market udhaar balance', []],
        ['mobile_app', 'mobile_customer_ledger', 'Customer Ledgers & Balances (Mobile)', 'Browse assigned customers live balances and full itemized debit/credit ledger in Mobile App', ['customers_statement']],
        ['mobile_app', 'mobile_delivery_handover', 'Submit Cash Handover (Mobile)', 'Submit completed delivery run cash handover for Head Office approval and track status', []],
        ['mobile_app', 'mobile_recovery_view', 'View Field Recoveries (Mobile)', 'Browse market debtor shops and track submitted field payment recoveries and approval status', []],
        ['mobile_app', 'mobile_recovery_collect', 'Record Customer Recovery (Mobile)', 'Collect customer receipts / extra payments in field and submit for Head Office approval', []],
        ['mobile_app', 'mobile_reports_view', 'Executive Mobile Reports & Approvals', 'Access executive mobile reports (Daily Closing, Booker Stats, Market Udhaar, Stock, P&L) and approve field handovers/recoveries', []],

        // Sales & Distribution granular pages/features
        ['orders', 'orders_print', 'Print Booking Order', 'Print customer booking order slips', ['orders_view']],
        ['loading', 'loading_edit', 'Edit Load Sheet', 'Modify draft or pending van loading sheets', ['loading_create']],
        ['loading', 'loading_print', 'Print Load Sheet', 'Print warehouse loading and dispatch sheets', ['loading_view']],
        ['invoices', 'invoices_edit', 'Edit Sales Invoice', 'Modify sales invoice items, rates, or customer details', ['invoices_create']],
        ['invoices', 'invoices_reopen', 'Reopen Settled Invoice', 'Safely unsettle a direct-settled credit invoice (without cash receipts/returns) back to finalized for editing', ['invoices_edit']],
        ['invoices', 'invoices_direct_recovery', 'Direct Sales Recovery', 'Access Direct Sales Recovery sheet and receive cash on direct bills', ['invoices_create', 'payments_manage']],
        ['delivery', 'delivery_print', 'Print Credit Sheet', 'Print route delivery and credit recovery sheets', ['delivery_view']],
        ['settlements', 'settlements_edit', 'Edit Route Settlement', 'Modify existing route settlement entries before or during reconciliation', ['settlements_create']],
        ['settlements', 'settlements_print', 'Print Settlement Sheet', 'Print daily route settlement statements', ['settlements_view']],
        ['returns', 'returns_edit', 'Edit Sales Return', 'Modify sales return quantities, rates, and condition types', ['returns_create']],
        ['returns', 'returns_delete', 'Delete Sales Return', 'Reverse and delete sales return vouchers', ['returns_process']],
        ['returns', 'returns_print', 'Print Sales Return', 'Print customer sales return vouchers', ['returns_view']],

        // Customers, Products & Inventory granular pages
        ['customers', 'customers_aging', 'Parties Credit & Aging', 'View Parties Credit Summary and overdue aging register', ['customers_statement']],
        ['products', 'products_bulk_prices', 'Bulk Price Setting', 'Batch update wholesale, MRP, carton, and piece product prices', ['products_edit', 'masters_manage']],
        ['products', 'products_import', 'Import / Export Products', 'Import or export product master catalog via Excel/CSV', ['products_create']],
        ['inventory', 'inventory_import_opening', 'Import Opening Stock', 'Import opening warehouse stock levels from spreadsheet', ['inventory_adjust', 'excel_import']],
        ['purchases', 'purchases_print', 'Print PO & GRN', 'Print Purchase Orders and Goods Receiving Notes', ['purchases_view', 'purchases_receive']],
        ['purchase_returns', 'purchase_returns_view', 'View Vendor Returns', 'View purchase return vouchers and vendor return register', ['purchases_view', 'purchases_receive']],
        ['purchase_returns', 'purchase_returns_create', 'Create Vendor Return', 'Create vendor / purchase return vouchers and return stock to supplier', ['purchases_receive', 'purchases_create']],
        ['purchase_returns', 'purchase_returns_edit', 'Edit Vendor Return', 'Modify vendor return quantities, rates, and condition types', ['purchases_edit', 'purchases_receive']],
        ['purchase_returns', 'purchase_returns_delete', 'Delete Vendor Return', 'Reverse and delete vendor return vouchers', ['purchases_delete', 'purchases_edit']],
        ['purchase_returns', 'purchase_returns_print', 'Print Vendor Return', 'Print vendor return debit note vouchers', ['purchases_print', 'purchases_view', 'purchases_receive']],

        // Accounts & Finance granular pages
        ['accounts', 'accounts_manage_wallets', 'Cash, Banks & Wallets', 'View and manage cash drawers, bank accounts, and wallets', ['accounts_view']],
        ['accounts', 'accounts_ledger', 'General Ledger Statement', 'Inspect detailed GL account ledger movements', ['accounts_view']],
        ['accounts', 'journal_edit', 'Edit Manual Journal Voucher', 'Edit standalone manual JVs with automatic balance resync', ['journal_entries']],
        ['accounts', 'salesman_ledger_view', 'Salesman Cash Ledger', 'View salesman cash collections, submissions, and handover balances', ['accounts_view', 'settlements_view']],

        // Field Operations & Master Directories (replacing monolithic masters_manage)
        ['masters', 'masters_areas', 'Areas / Routes', 'Manage delivery areas, routes, and quick route creation', ['masters_manage']],
        ['masters', 'masters_bookers', 'Order Bookers', 'Manage order booker master directory and targets', ['masters_manage']],
        ['masters', 'masters_salesmen', 'Delivery Salesmen', 'Manage delivery salesmen, drivers, and vehicle assignments', ['masters_manage']],
        ['masters', 'masters_categories', 'Product Categories', 'Manage product categories and bulk category updater', ['masters_manage']],
        ['masters', 'masters_brands', 'Brands & Manufacturers', 'Manage brands and bulk brand updater', ['masters_manage']],
        ['masters', 'masters_units', 'Packaging Units', 'Manage carton, pack, and base piece packaging units', ['masters_manage']],
        ['masters', 'masters_warehouses', 'Warehouses & Depots', 'Manage warehouses and primary warehouse selection', ['masters_manage']],
        ['masters', 'masters_price_lists', 'Price Lists & Rates', 'Manage special price lists and customer rate cards', ['masters_manage']],

        // Reports granular pages
        ['reports', 'reports_daily_closing', 'Daily Closing (Roznamcha)', 'View Daily Closing Sheet and Roznamcha summary', ['reports_daily']],
        ['reports', 'reports_company_sales', 'Company Sales & Udhaar', 'View company/brand-wise sales and market exposure', ['reports_daily']],
        ['reports', 'reports_product_profitability', 'Product Profitability', 'View top profitable products and gross margin ranking', ['reports_daily']],
        ['reports', 'reports_stock_valuation', 'Stock & Valuation Report', 'View stock valuation and warehouse inventory cost report', ['reports_daily', 'inventory_view']],
        ['reports', 'reports_booker_sales', 'Booker Sales Performance', 'View booker-wise sales volume and performance report', ['reports_management', 'reports_daily']],
        ['reports', 'reports_salesman_delivery', 'Salesman Delivery Register', 'View salesman delivery and collection register', ['reports_management', 'reports_daily']],
        ['reports', 'reports_product_sales', 'Product-Wise Sales Summary', 'View item-wise sales quantity and revenue breakdown', ['reports_management', 'reports_daily']],

        // Settings & Access Control granular pages
        ['settings', 'settings_backup', 'Database Backup & Restore', 'Download, verify, and restore local database backups', ['settings_manage']],
        ['settings', 'settings_gdrive_backup', 'Google Drive Auto-Backup', 'Configure and run automated Google Drive cloud backups', ['settings_manage']],
        ['users', 'roles_manage', 'Manage Roles & Permissions', 'Create/edit custom roles and configure granular page/feature permissions', ['users_manage']],

        // DMS Personalized AI (Voice, Text & Confirmed Actions)
        ['ai_assistant', 'ai_assistant_use', 'AI Assistant (Voice & Text Q&A)', 'Ask live read-only questions via Voice or Text using role-permitted business data', []],
        ['ai_assistant', 'ai_assistant_draft_order', 'AI Draft Order Confirmation', 'Allow AI Assistant to prepare draft order previews requiring explicit confirmation before saving', ['orders_create']],
        ['ai_assistant', 'ai_assistant_write_sales', 'AI Action: Sales & Order Ops', 'Allow AI Assistant to prepare Confirm/Cancel Order and sales workflow previews (requires native module permission)', ['orders_confirm']],
        ['ai_assistant', 'ai_assistant_write_finance', 'AI Action: Expenses & Receipts', 'Allow AI Assistant to prepare Expense, Customer Receipt, and Field Recovery previews (requires native module permission)', ['expenses_manage', 'payments_manage']],
    ];
}

/**
 * UI display groups for the Granular Permission Matrix.
 */
function get_permission_ui_groups(): array {
    return [
        'mobile_app' => ['label' => 'Mobile App (Field Tabs & Features)', 'icon' => 'bi-phone', 'color' => 'primary'],
        'orders'     => ['label' => 'Order Booking', 'icon' => 'bi-card-checklist', 'color' => 'primary'],
        'loading'    => ['label' => 'Load Sheets & Dispatch', 'icon' => 'bi-truck-flatbed', 'color' => 'info'],
        'invoices'   => ['label' => 'Sales Invoices & Direct Recovery', 'icon' => 'bi-receipt', 'color' => 'success'],
        'delivery'   => ['label' => 'Delivery & Credit Sheets', 'icon' => 'bi-journal-check', 'color' => 'warning'],
        'settlements'=> ['label' => 'Route Settlements & Cash Handover', 'icon' => 'bi-cash-stack', 'color' => 'success'],
        'returns'    => ['label' => 'Sales Returns', 'icon' => 'bi-arrow-return-left', 'color' => 'danger'],
        'customers'  => ['label' => 'Customers & Credit Ledgers', 'icon' => 'bi-shop', 'color' => 'success'],
        'suppliers'        => ['label' => 'Suppliers Directory', 'icon' => 'bi-building', 'color' => 'warning'],
        'purchases'        => ['label' => 'Purchase Orders & GRN', 'icon' => 'bi-bag-check', 'color' => 'warning'],
        'purchase_returns' => ['label' => 'Vendor / Purchase Returns', 'icon' => 'bi-arrow-return-right', 'color' => 'danger'],
        'inventory'  => ['label' => 'Inventory & Stock Control', 'icon' => 'bi-boxes', 'color' => 'info'],
        'products'   => ['label' => 'Products & Bulk Pricing', 'icon' => 'bi-tag', 'color' => 'primary'],
        'accounts'   => ['label' => 'Accounts, Journals & Payments', 'icon' => 'bi-bank', 'color' => 'danger'],
        'partners'   => ['label' => 'Partner Accounts & Khatas', 'icon' => 'bi-people-fill', 'color' => 'warning'],
        'masters'    => ['label' => 'Field Operations & Masters', 'icon' => 'bi-pin-map', 'color' => 'primary'],
        'reports'    => ['label' => 'Reports & Analytics', 'icon' => 'bi-graph-up-arrow', 'color' => 'info'],
        'excel'      => ['label' => 'Excel Import & Export Center', 'icon' => 'bi-file-earmark-excel', 'color' => 'success'],
        'settings'     => ['label' => 'System Settings & Backups', 'icon' => 'bi-sliders', 'color' => 'secondary'],
        'users'        => ['label' => 'Users & Role Access Control', 'icon' => 'bi-shield-lock', 'color' => 'dark'],
        'audit'        => ['label' => 'Audit Logs', 'icon' => 'bi-clock-history', 'color' => 'secondary'],
        'ai_assistant' => ['label' => 'DMS Personalized AI (Voice, Text & Actions)', 'icon' => 'bi-stars', 'color' => 'primary'],
    ];
}

/**
 * Idempotently ensure RBAC v2 schema (`roles.access_scope`, `user_permissions`)
 * and perform a one-time backfill of granular ERP & Mobile permissions.
 */
function ensure_granular_rbac_schema(bool $forceReseed = false): void {
    static $checked = false;
    if ($checked && !$forceReseed) {
        return;
    }
    $checked = true;

    try {
        $db = db();

        // 1. Add access_scope column to roles table if missing
        $roleCols = $db->query("SHOW COLUMNS FROM `roles`")->fetchAll(PDO::FETCH_COLUMN, 0);
        if (!in_array('access_scope', $roleCols, true)) {
            $db->exec("ALTER TABLE `roles` ADD COLUMN `access_scope` ENUM('erp', 'mobile', 'both') NOT NULL DEFAULT 'both' AFTER `description`");
            $db->exec("UPDATE `roles` SET `access_scope` = 'mobile' WHERE `role_code` IN ('booker', 'salesman')");
        }

        // 2. Create user_permissions override table if missing
        $db->exec("
            CREATE TABLE IF NOT EXISTS `user_permissions` (
                `user_id` BIGINT UNSIGNED NOT NULL,
                `permission_id` INT UNSIGNED NOT NULL,
                `effect` ENUM('allow', 'deny') NOT NULL DEFAULT 'allow',
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`user_id`, `permission_id`),
                INDEX `idx_up_perm` (`permission_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // 3. Ensure built-in Recovery Officer and SRO roles exist idempotently
        $roCheck = $db->prepare("SELECT id FROM `roles` WHERE `role_code` = 'recovery_officer' LIMIT 1");
        $roCheck->execute();
        if (!$roCheck->fetchColumn()) {
            $db->exec("
                INSERT INTO `roles` (`role_code`, `role_name`, `description`, `access_scope`, `created_at`)
                VALUES ('recovery_officer', 'Recovery Officer', 'Field recovery officer for market debtor collection and extra receipts', 'mobile', NOW())
            ");
        }

        $sroCheck = $db->prepare("SELECT id FROM `roles` WHERE `role_code` = 'sro' LIMIT 1");
        $sroCheck->execute();
        if (!$sroCheck->fetchColumn()) {
            $db->exec("
                INSERT INTO `roles` (`role_code`, `role_name`, `description`, `access_scope`, `is_system`, `created_at`)
                VALUES ('sro', 'SRO', 'Sales Recovery Officer / Booker view strictly scoped to linked customers balances and ledgers', 'mobile', 1, NOW())
            ");
        }

        // 4. One-time granular permission catalog & role backfill (v8 defaults SRO channel scope to mobile-only unless Admin enables ERP)
        $alreadySeeded = !$forceReseed && get_setting('rbac_granular_v8_seeded', '0') === '1';
        if ($alreadySeeded) {
            return;
        }

        $existingPerms = [];
        foreach ($db->query("SELECT id, permission_code FROM `permissions`")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $existingPerms[$row['permission_code']] = (int)$row['id'];
        }

        $insertPermStmt = $db->prepare("
            INSERT INTO `permissions` (`module`, `permission_code`, `permission_name`, `description`, `created_at`)
            VALUES (?, ?, ?, ?, NOW())
        ");

        $newCodeToLegacy = [];
        foreach (get_granular_permission_catalog() as [$module, $code, $name, $desc, $legacyCodes]) {
            if (!isset($existingPerms[$code])) {
                $insertPermStmt->execute([$module, $code, $name, $desc]);
                $existingPerms[$code] = (int)$db->lastInsertId();
            }
            $newCodeToLegacy[$code] = $legacyCodes;
        }

        $rolesRows = $db->query("SELECT id, role_code FROM `roles`")->fetchAll(PDO::FETCH_ASSOC);
        $roleCodeToId = [];
        foreach ($rolesRows as $rr) {
            $roleCodeToId[$rr['role_code']] = (int)$rr['id'];
        }

        // Map existing role -> set of permission codes currently held
        $rolePermMap = [];
        foreach ($rolesRows as $rr) {
            $rid = (int)$rr['id'];
            $codes = $db->prepare("
                SELECT p.permission_code
                FROM `role_permissions` rp
                JOIN `permissions` p ON p.id = rp.permission_id
                WHERE rp.role_id = ?
            ");
            $codes->execute([$rid]);
            $rolePermMap[$rid] = array_flip($codes->fetchAll(PDO::FETCH_COLUMN));
        }

        $grantStmt = $db->prepare("INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`, `created_at`) VALUES (?, ?, NOW())");

        // Grant admin everything, and map legacy parent permissions for existing roles
        foreach ($rolesRows as $rr) {
            $rid = (int)$rr['id'];
            $rCode = $rr['role_code'];
            $held = $rolePermMap[$rid] ?? [];

            if ($rCode === 'admin') {
                foreach ($existingPerms as $pid) {
                    $grantStmt->execute([$rid, $pid]);
                }
                continue;
            }

            foreach ($newCodeToLegacy as $newCode => $legacyList) {
                if (empty($legacyList) || !isset($existingPerms[$newCode])) {
                    continue;
                }
                foreach ($legacyList as $leg) {
                    if (isset($held[$leg])) {
                        $grantStmt->execute([$rid, $existingPerms[$newCode]]);
                        break;
                    }
                }
            }
        }

        // Role-specific Mobile App defaults (+ fix booker having 0 permissions originally)
        $mobileDefaults = [
            'manager' => [
                'mobile_app_access', 'mobile_home_kpis', 'mobile_order_book', 'mobile_order_pricing_mode',
                'mobile_order_free_loose', 'mobile_delivery_view', 'mobile_delivery_update',
                'mobile_returns_view', 'mobile_returns_create', 'mobile_verify_warehouse',
                'mobile_verify_cashier', 'mobile_switch_staff', 'mobile_booker_analytics',
                'mobile_delivery_handover', 'mobile_recovery_view', 'mobile_recovery_collect',
                'mobile_reports_view', 'ai_assistant_use', 'ai_assistant_draft_order',
                'ai_assistant_write_sales', 'ai_assistant_write_finance'
            ],
            'operator' => [
                'mobile_app_access', 'mobile_home_kpis', 'mobile_order_book', 'mobile_order_pricing_mode',
                'mobile_order_free_loose', 'mobile_delivery_view', 'mobile_returns_view', 'mobile_switch_staff',
                'ai_assistant_use', 'ai_assistant_draft_order',
                'ai_assistant_write_sales', 'ai_assistant_write_finance'
            ],
            'booker' => [
                'mobile_app_access', 'mobile_home_kpis', 'mobile_order_book', 'mobile_order_pricing_mode',
                'mobile_order_free_loose', 'mobile_booker_analytics',
                'orders_view', 'orders_create', 'customers_view', 'products_view',
                'ai_assistant_use', 'ai_assistant_draft_order'
            ],
            'salesman' => [
                'mobile_app_access', 'mobile_home_kpis', 'mobile_delivery_view', 'mobile_delivery_update',
                'mobile_delivery_handover', 'mobile_recovery_view', 'mobile_recovery_collect',
                'mobile_returns_view', 'mobile_returns_create',
                'delivery_view', 'delivery_update_status', 'returns_view', 'returns_create',
                'ai_assistant_use', 'ai_assistant_write_finance'
            ],
            'recovery_officer' => [
                'mobile_app_access', 'mobile_home_kpis', 'mobile_recovery_view', 'mobile_recovery_collect',
                'customers_view', 'ai_assistant_use', 'ai_assistant_write_finance'
            ],
            'sro' => [
                'customers_view', 'customers_statement',
                'mobile_app_access', 'mobile_home_kpis', 'mobile_customer_ledger',
                'ai_assistant_use'
            ],
            'storekeeper' => [
                'mobile_app_access', 'mobile_home_kpis', 'mobile_returns_view', 'mobile_verify_warehouse',
                'ai_assistant_use'
            ],
            'accountant' => [
                'mobile_app_access', 'mobile_home_kpis', 'mobile_delivery_view',
                'mobile_verify_cashier', 'mobile_recovery_view', 'mobile_switch_staff',
                'ai_assistant_use', 'ai_assistant_write_finance'
            ],
            'viewer' => [
                'ai_assistant_use'
            ],
        ];

        foreach ($mobileDefaults as $rCode => $permCodes) {
            if (!isset($roleCodeToId[$rCode])) {
                continue;
            }
            $rid = $roleCodeToId[$rCode];
            foreach ($permCodes as $pCode) {
                if (isset($existingPerms[$pCode])) {
                    $grantStmt->execute([$rid, $existingPerms[$pCode]]);
                }
            }
        }

        if (get_setting('rbac_granular_v8_seeded', '0') !== '1' && isset($roleCodeToId['sro'])) {
            $db->prepare("UPDATE `roles` SET `access_scope` = 'mobile' WHERE `id` = ?")->execute([$roleCodeToId['sro']]);
        }

        update_setting('rbac_granular_v2_seeded', '1', 'security');
        update_setting('rbac_granular_v3_seeded', '1', 'security');
        update_setting('rbac_granular_v4_seeded', '1', 'security');
        update_setting('rbac_granular_v5_seeded', '1', 'security');
        update_setting('rbac_granular_v6_seeded', '1', 'security');
        update_setting('rbac_granular_v7_seeded', '1', 'security');
        update_setting('rbac_granular_v8_seeded', '1', 'security');
    } catch (\Throwable $e) {
        error_log('RBAC schema check warning: ' . $e->getMessage());
    }
}

/**
 * Compute full effective roles, scopes, and permissions (role + user overrides) for a user.
 */
function get_user_effective_rbac(int $userId): array {
    ensure_granular_rbac_schema();

    $stmtRoles = db()->prepare("
        SELECT r.id, r.role_code, r.role_name, COALESCE(r.access_scope, 'both') AS access_scope
        FROM roles r
        INNER JOIN user_roles ur ON ur.role_id = r.id
        WHERE ur.user_id = ?
        ORDER BY r.id ASC
    ");
    $stmtRoles->execute([$userId]);
    $roles = $stmtRoles->fetchAll(PDO::FETCH_ASSOC);

    $roleCodes = array_column($roles, 'role_code');
    $roleScopes = array_values(array_unique(array_column($roles, 'access_scope')));

    $stmtPerms = db()->prepare("
        SELECT DISTINCT p.permission_code
        FROM permissions p
        INNER JOIN role_permissions rp ON rp.permission_id = p.id
        INNER JOIN user_roles ur ON ur.role_id = rp.role_id
        WHERE ur.user_id = ?
    ");
    $stmtPerms->execute([$userId]);
    $rolePermSet = array_flip($stmtPerms->fetchAll(PDO::FETCH_COLUMN));

    $overrides = ['allow' => [], 'deny' => []];
    try {
        $stmtOv = db()->prepare("
            SELECT p.permission_code, up.effect
            FROM user_permissions up
            INNER JOIN permissions p ON p.id = up.permission_id
            WHERE up.user_id = ?
        ");
        $stmtOv->execute([$userId]);
        foreach ($stmtOv->fetchAll(PDO::FETCH_ASSOC) as $ov) {
            $code = $ov['permission_code'];
            if ($ov['effect'] === 'allow') {
                $rolePermSet[$code] = true;
                $overrides['allow'][] = $code;
            } elseif ($ov['effect'] === 'deny') {
                unset($rolePermSet[$code]);
                $overrides['deny'][] = $code;
            }
        }
    } catch (\Throwable $e) {
        // Ignore if table unavailable
    }

    return [
        'roles'       => $roles,
        'role_codes'  => $roleCodes,
        'role_scopes' => $roleScopes,
        'permissions' => array_keys($rolePermSet),
        'overrides'   => $overrides,
    ];
}

/**
 * Synchronize $_SESSION RBAC data live from DB once per HTTP request so role/permission
 * changes apply immediately without requiring users to log out and back in.
 */
function sync_current_user_rbac(bool $force = false): void {
    static $synced = false;
    if (($synced && !$force) || !is_logged_in()) {
        return;
    }
    $synced = true;

    try {
        $userId = (int)$_SESSION['user_id'];
        $uStatus = db_fetch_one("SELECT status, is_deleted FROM users WHERE id = ? LIMIT 1", [$userId]);
        if (!$uStatus || (int)($uStatus['is_deleted'] ?? 0) === 1 || ($uStatus['status'] ?? 'active') !== 'active') {
            $_SESSION = [];
            return;
        }

        $rbac = get_user_effective_rbac($userId);
        $_SESSION['roles']               = $rbac['role_codes'];
        $_SESSION['role_scopes']         = $rbac['role_scopes'];
        $_SESSION['permissions']         = $rbac['permissions'];
        $_SESSION['user_perm_overrides'] = $rbac['overrides'];
    } catch (\Throwable $e) {
        // Keep session values if transient DB issue occurs
    }
}

/**
 * Check if the current user possesses a permission (live-synced).
 *
 * @param string $permissionCode
 * @return bool
 */
function has_permission(string $permissionCode): bool {
    if (!is_logged_in()) {
        return false;
    }
    sync_current_user_rbac();
    if (!is_logged_in()) {
        return false;
    }
    if (in_array('admin', $_SESSION['roles'] ?? [], true)) {
        return true;
    }
    return in_array($permissionCode, $_SESSION['permissions'] ?? [], true);
}

/**
 * Check if the current user possesses at least one permission from a list.
 */
function has_any_permission(array $permissionCodes): bool {
    foreach ($permissionCodes as $code) {
        if (has_permission((string)$code)) {
            return true;
        }
    }
    return false;
}

/**
 * Check if the current user belongs to a specific role.
 *
 * @param string $roleCode
 * @return bool
 */
function has_role(string $roleCode): bool {
    if (!is_logged_in()) {
        return false;
    }
    sync_current_user_rbac();
    return in_array($roleCode, $_SESSION['roles'] ?? [], true);
}

/**
 * Determine whether current user is allowed to access Desktop ERP pages.
 */
function can_access_erp(): bool {
    if (!is_logged_in()) {
        return false;
    }
    sync_current_user_rbac();
    if (in_array('admin', $_SESSION['roles'] ?? [], true)) {
        return true;
    }
    $scopes = $_SESSION['role_scopes'] ?? [];
    if (!empty($scopes)) {
        return in_array('erp', $scopes, true) || in_array('both', $scopes, true);
    }
    $roles = $_SESSION['roles'] ?? [];
    if (in_array('booker', $roles, true) || in_array('salesman', $roles, true)) {
        return false;
    }
    return true;
}

/**
 * Determine whether current user is allowed to use the Mobile App (/modules/app/).
 */
function can_access_mobile_app(): bool {
    if (!is_logged_in()) {
        return false;
    }
    sync_current_user_rbac();
    if (in_array('admin', $_SESSION['roles'] ?? [], true)) {
        return true;
    }
    $scopes = $_SESSION['role_scopes'] ?? [];
    $scopeAllowsMobile = empty($scopes) || in_array('mobile', $scopes, true) || in_array('both', $scopes, true);
    if (!$scopeAllowsMobile) {
        return false;
    }
    return has_permission('mobile_app_access');
}

/**
 * Determine the default landing URL right after login or root / access.
 */
function get_default_landing_url(): string {
    if (!can_access_erp()) {
        return can_access_mobile_app() ? (APP_URL . '/modules/app/index.php') : (APP_URL . '/logout.php');
    }
    if (function_exists('is_booker_scoped_user') && is_booker_scoped_user() && can_access_mobile_app()) {
        return APP_URL . '/modules/app/index.php';
    }
    return APP_URL . '/dashboard.php';
}

/**
 * Guard function to enforce single permission access.
 *
 * @param string $permissionCode
 * @return void
 */
function require_permission(string $permissionCode): void {
    require_any_permission([$permissionCode]);
}

/**
 * Guard function to enforce at least one permission from a list.
 */
function require_any_permission(array $permissionCodes, string $customMessage = ''): void {
    require_login();
    if (!has_any_permission($permissionCodes)) {
        $isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
                  || (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false);

        if ($isAjax) {
            json_unauthorized('Access denied. Missing required permission: ' . implode(' or ', $permissionCodes));
        } else {
            $msg = $customMessage !== '' ? $customMessage : 'Access denied. You do not possess permission for that operation.';
            set_flash_message('danger', $msg);
            if (is_field_staff()) {
                redirect(APP_URL . '/modules/app/index.php');
            }
            redirect(APP_URL . '/dashboard.php');
        }
    }
}

/**
 * Determine whether the current user must be strictly isolated to customers
 * linked to their Order Booker account (e.g., SRO role, or field Order Booker).
 */
function is_booker_scoped_user(): bool {
    if (!is_logged_in()) {
        return false;
    }
    sync_current_user_rbac();
    $roles = $_SESSION['roles'] ?? [];
    if (in_array('admin', $roles, true)) {
        return false;
    }
    if (in_array('sro', $roles, true)) {
        return true;
    }
    if (
        in_array('booker', $roles, true)
        && empty(array_intersect($roles, ['manager', 'accountant', 'operator']))
        && !in_array('mobile_switch_staff', $_SESSION['permissions'] ?? [], true)
    ) {
        return true;
    }
    return false;
}

/**
 * Return the linked booker row for a booker-scoped user (null if unrestricted or unlinked).
 */
function get_scoped_booker_record(): ?array {
    if (!is_booker_scoped_user()) {
        return null;
    }
    if (!function_exists('get_current_booker')) {
        return null;
    }
    $bk = get_current_booker();
    return ($bk && !empty($bk['id'])) ? $bk : null;
}

/**
 * Resolve customer scoping state for the current user:
 *   0  = Unrestricted (admin / manager / accountant / etc.)
 *  >0  = Strictly restricted to this booker_id
 *  -1  = Scoped role (SRO / Booker) with NO linked booker -> fail-closed (0 customers)
 */
function get_scoped_booker_id(): int {
    if (!is_booker_scoped_user()) {
        return 0;
    }
    $bk = get_scoped_booker_record();
    return $bk ? (int)$bk['id'] : -1;
}

/**
 * Append a parameterized SQL filter restricting customers to the user's linked booker.
 */
function apply_customer_booker_scope_sql(string $customerAlias, array &$params, ?int $scopedBookerId = null): string {
    $sid = $scopedBookerId ?? get_scoped_booker_id();
    if ($sid === 0) {
        return '';
    }
    if ($sid < 0) {
        return ' AND 1=0';
    }
    $params[] = $sid;
    return " AND {$customerAlias}.booker_id = ?";
}

/**
 * Check whether the current user is permitted to inspect a specific customer's balance or ledger.
 */
function can_user_access_customer(int $customerId): bool {
    if ($customerId <= 0) {
        return false;
    }
    $sid = get_scoped_booker_id();
    if ($sid === 0) {
        return true;
    }
    if ($sid < 0) {
        return false;
    }
    $ownerBookerId = db_fetch_val(
        "SELECT booker_id FROM customers WHERE id = ? AND is_deleted = 0 LIMIT 1",
        [$customerId]
    );
    return $ownerBookerId !== false && (int)$ownerBookerId === $sid;
}
