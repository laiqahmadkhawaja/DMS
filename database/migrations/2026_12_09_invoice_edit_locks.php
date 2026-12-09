<?php
/**
 * Migration: Add sales_invoices.edit_count column for direct invoice 2-edit limit
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';

try {
    echo "Running migration: Add sales_invoices.edit_count column...\n";
    ensure_sales_invoices_edit_count_column();
    $col = db_fetch_all("SHOW COLUMNS FROM `sales_invoices` LIKE 'edit_count'");
    if (!empty($col)) {
        echo "  [+] Column sales_invoices.edit_count verified.\n";
    } else {
        throw new Exception("Failed to add edit_count column to sales_invoices.");
    }
    echo "Migration completed successfully!\n";
} catch (Exception $e) {
    echo "Migration Error: " . $e->getMessage() . "\n";
    exit(1);
}
