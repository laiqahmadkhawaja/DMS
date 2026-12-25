<?php
/**
 * Migration: Pharmaceutical Mode Support (System Feature Switch, Batch & Expiry Tracking, Medicine Metadata)
 *
 * Completely additive & non-breaking for existing FMCG clients:
 * `system_features.pharma_mode` defaults to 'off'. Unless enabled for a specific client DB,
 * all existing FMCG workflows remain 100% unchanged.
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';

try {
    $pdo = db();

    // 1. Register pharma_mode in system_features (default OFF)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `system_features` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `feature_key` VARCHAR(50) NOT NULL UNIQUE,
            `feature_name` VARCHAR(100) NOT NULL,
            `status` ENUM('on', 'off') NOT NULL DEFAULT 'off',
            `description` VARCHAR(255) DEFAULT NULL,
            `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        INSERT IGNORE INTO `system_features` (`feature_key`, `feature_name`, `status`, `description`)
        VALUES (
            'pharma_mode',
            'Pharmaceutical Batch, Expiry & Alerts Module',
            'off',
            'Enables batch & expiry tracking, FEFO dispatch, expiry notifications, expired stock quarantine, and 3000+ medicine catalog loader (ENUM: on, off).'
        )
    ");

    // 2. Create product_batches table
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `product_batches` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `warehouse_id` INT UNSIGNED NOT NULL DEFAULT 1,
            `product_id` BIGINT UNSIGNED NOT NULL,
            `batch_no` VARCHAR(60) NOT NULL,
            `mfg_date` DATE DEFAULT NULL,
            `expiry_date` DATE NOT NULL,
            `purchase_rate` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `sale_rate` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `mrp_rate` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `saleable_qty` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `damaged_qty` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `expired_qty` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            `grn_id` BIGINT UNSIGNED DEFAULT NULL,
            `supplier_id` INT UNSIGNED DEFAULT NULL,
            `is_active` TINYINT(1) NOT NULL DEFAULT 1,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY `uk_wh_prod_batch_exp` (`warehouse_id`, `product_id`, `batch_no`, `expiry_date`),
            INDEX `idx_pb_prod_exp` (`product_id`, `expiry_date`),
            INDEX `idx_pb_expiry` (`expiry_date`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Helper to idempotently add nullable columns
    $addCol = static function (string $table, string $col, string $definition) use ($pdo): void {
        $stmt = $pdo->prepare("
            SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?
        ");
        $stmt->execute([$table, $col]);
        if ((int)$stmt->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$col}` {$definition}");
        }
    };

    // 3. Medicine catalog columns on products (nullable, harmless when pharma_mode=off)
    $addCol('products', 'generic_name', "VARCHAR(200) DEFAULT NULL AFTER `product_name`");
    $addCol('products', 'rack_location', "VARCHAR(60) DEFAULT NULL AFTER `packing_description`");
    $addCol('products', 'is_narcotic', "TINYINT(1) NOT NULL DEFAULT 0 AFTER `rack_location`");
    $addCol('products', 'rx_required', "TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_narcotic`");
    $addCol('products', 'dosage_info', "VARCHAR(255) DEFAULT NULL AFTER `rx_required`");
    $addCol('products', 'side_effects', "VARCHAR(255) DEFAULT NULL AFTER `dosage_info`");

    // 4. Batch & expiry traceability columns on transaction line tables & stock_movements
    foreach ([
        'stock_movements',
        'goods_receipt_items',
        'sales_invoice_items',
        'load_sheet_items',
        'sales_return_items',
        'purchase_return_items',
        'stock_adjustment_items'
    ] as $tbl) {
        $addCol($tbl, 'batch_id', "BIGINT UNSIGNED DEFAULT NULL");
        $addCol($tbl, 'batch_no', "VARCHAR(60) DEFAULT NULL");
        $addCol($tbl, 'expiry_date', "DATE DEFAULT NULL");
    }
    $addCol('goods_receipt_items', 'mfg_date', "DATE DEFAULT NULL");

    // 5. Default client-configurable Pharma settings (visible in System Settings only when pharma_mode = on)
    $defaults = [
        ['pharma', 'pharma_expiry_alert_days', '90', 'number', 'Show near-expiry warning alerts when remaining days <= this threshold'],
        ['pharma', 'pharma_critical_alert_days', '30', 'number', 'Mark batches as critical expiry when remaining days <= this threshold'],
        ['pharma', 'pharma_expired_sale_policy', 'block', 'string', 'Expired batch billing behavior: block (prevent sale) or warn (allow with warning)'],
        ['pharma', 'pharma_fefo_auto_pick', '1', 'boolean', 'Automatically select earliest-expiry valid batch first (FEFO)'],
        ['pharma', 'pharma_show_batch_on_print', '1', 'boolean', 'Print Batch # and Expiry Date alongside items on Sales Invoices'],
        ['pharma', 'pharma_catalog_seeded', '0', 'boolean', 'Tracks whether the 3,050 preloaded medicines catalog has been loaded into this database'],
    ];
    $insSet = $pdo->prepare("
        INSERT IGNORE INTO `settings` (`setting_group`, `setting_key`, `setting_value`, `data_type`, `description`, `updated_at`)
        VALUES (?, ?, ?, ?, ?, NOW())
    ");
    foreach ($defaults as $d) {
        $insSet->execute($d);
    }

    echo "Pharma Mode schema migration completed (system_features.pharma_mode = off by default).\n";
} catch (Throwable $e) {
    echo "Migration Error: " . $e->getMessage() . "\n";
    exit(1);
}
