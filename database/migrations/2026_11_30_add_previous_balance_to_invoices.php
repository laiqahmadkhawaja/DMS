<?php
/**
 * DMS - Distribution Management System
 * Migration: 2026-11-30 Add previous_balance to sales_invoices
 * 
 * Stores the customer's previous ledger balance at the moment of invoice generation,
 * ensuring accurate historical previous balance tracking on printed customer invoices.
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';

try {
    $db = Database::getConnection();

    echo "1. Checking sales_invoices table for previous_balance column..." . PHP_EOL;
    $hasPrevBal = (int)$db->query("
        SELECT COUNT(*) 
        FROM information_schema.COLUMNS 
        WHERE TABLE_SCHEMA = DATABASE() 
          AND TABLE_NAME = 'sales_invoices' 
          AND COLUMN_NAME = 'previous_balance'
    ")->fetchColumn();

    if ($hasPrevBal === 0) {
        $db->exec("
            ALTER TABLE `sales_invoices` 
            ADD COLUMN `previous_balance` DECIMAL(15,2) DEFAULT NULL 
            AFTER `net_amount`;
        ");
        echo " - Added column `previous_balance` to `sales_invoices` table successfully." . PHP_EOL;
    } else {
        echo " - Column `previous_balance` already exists in `sales_invoices`." . PHP_EOL;
    }

    // Backfill historical invoices if any are NULL
    $unfilled = db_fetch_all("SELECT * FROM sales_invoices WHERE previous_balance IS NULL ORDER BY id ASC");
    if (!empty($unfilled)) {
        echo "2. Backfilling previous balance for " . count($unfilled) . " historical invoices..." . PHP_EOL;
        $updStmt = $db->prepare("UPDATE sales_invoices SET previous_balance = ? WHERE id = ?");
        foreach ($unfilled as $inv) {
            $prev = function_exists('calculate_invoice_previous_balance') 
                ? calculate_invoice_previous_balance($inv) 
                : 0.0;
            $updStmt->execute([$prev, $inv['id']]);
        }
        echo " - Historical invoices backfilled successfully." . PHP_EOL;
    }

} catch (Exception $e) {
    echo "Migration failed: " . $e->getMessage() . PHP_EOL;
}
