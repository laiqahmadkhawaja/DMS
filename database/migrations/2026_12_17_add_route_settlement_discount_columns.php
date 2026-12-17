<?php
/**
 * DMS - Distribution Management System
 * Migration: 2026-12-17 Add discount columns to settlements and settlement_items
 */

if (!defined('DMS_RUNNING')) {
    define('DMS_RUNNING', true);
}
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/accounting_functions.php';

try {
    ensure_settlement_discount_columns();

    // Ensure Account 4020 (Sales Discounts Allowed) exists
    $has4020 = (int)db_fetch_val("SELECT COUNT(*) FROM accounts WHERE id = 4020 OR account_code = '4020'");
    if ($has4020 === 0) {
        db()->exec("
            INSERT INTO accounts (id, account_code, account_name, account_type, sub_type, notes, is_active, created_at)
            VALUES (4020, '4020', 'Sales Discounts Allowed', 'revenue', 'sales_discount', 'Contra-revenue account tracking customer discounts given', 1, NOW())
        ");
        echo "  [+] Created Account 4020 (Sales Discounts Allowed).\n";
    }

    echo "Settlement discount columns migration completed successfully!\n";
} catch (Throwable $e) {
    echo "Migration failed: " . $e->getMessage() . "\n";
    exit(1);
}
