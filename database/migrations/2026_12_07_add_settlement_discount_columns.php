<?php
/**
 * DMS - Distribution Management System
 * Migration: 2026-12-07 Add discount columns for customer_payments and sales_invoices settlement discounts
 */

if (!defined('DMS_RUNNING')) {
    define('DMS_RUNNING', true);
}
require_once __DIR__ . '/../../config/config.php';

try {
    $db = Database::getConnection();

    // 1. Add discount_amount to customer_payments
    $hasCpDisc = (int)$db->query("
        SELECT COUNT(*)
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'customer_payments'
          AND COLUMN_NAME = 'discount_amount'
    ")->fetchColumn();

    if ($hasCpDisc === 0) {
        $db->exec("
            ALTER TABLE `customer_payments`
            ADD COLUMN `discount_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00
            AFTER `amount`;
        ");
        echo " - Added `discount_amount` to `customer_payments`." . PHP_EOL;
    } else {
        echo " - Column `discount_amount` already exists in `customer_payments`." . PHP_EOL;
    }

    // 2. Add settlement_discount to sales_invoices
    $hasInvDisc = (int)$db->query("
        SELECT COUNT(*)
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'sales_invoices'
          AND COLUMN_NAME = 'settlement_discount'
    ")->fetchColumn();

    if ($hasInvDisc === 0) {
        $db->exec("
            ALTER TABLE `sales_invoices`
            ADD COLUMN `settlement_discount` DECIMAL(14,2) NOT NULL DEFAULT 0.00
            AFTER `return_amount`;
        ");
        echo " - Added `settlement_discount` to `sales_invoices`." . PHP_EOL;
    } else {
        echo " - Column `settlement_discount` already exists in `sales_invoices`." . PHP_EOL;
    }

    // 3. Ensure Account 4020 (Sales Discounts Allowed) exists
    $has4020 = (int)$db->query("SELECT COUNT(*) FROM accounts WHERE id = 4020 OR account_code = '4020'")->fetchColumn();
    if ($has4020 === 0) {
        $db->exec("
            INSERT INTO accounts (id, account_code, account_name, account_type, sub_type, description, is_active, created_at)
            VALUES (4020, '4020', 'Sales Discounts Allowed', 'revenue', 'sales_discount', 'Contra-revenue account tracking customer discounts given', 1, NOW())
        ");
        echo " - Created Account 4020 (Sales Discounts Allowed)." . PHP_EOL;
    }
} catch (Exception $e) {
    echo "Migration failed: " . $e->getMessage() . PHP_EOL;
}
