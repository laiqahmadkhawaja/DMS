<?php
/**
 * Migration: Mobile App v2 (Role Workflows, Cash Handover Approval, Excess Recovery & Field Recoveries)
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/permission.php';

try {
    echo "Running Mobile App v2 migration...\n";
    $db = db();

    // 1. Add handover approval workflow columns to delivery_runs
    $runCols = $db->query("SHOW COLUMNS FROM `delivery_runs`")->fetchAll(PDO::FETCH_COLUMN, 0);
    $addRunCols = [
        'handover_status'        => "ALTER TABLE `delivery_runs` ADD COLUMN `handover_status` ENUM('not_submitted','pending_approval','approved','rejected') NOT NULL DEFAULT 'not_submitted' AFTER `status`",
        'handover_cash_declared' => "ALTER TABLE `delivery_runs` ADD COLUMN `handover_cash_declared` DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER `handover_status`",
        'handover_submitted_by'  => "ALTER TABLE `delivery_runs` ADD COLUMN `handover_submitted_by` BIGINT UNSIGNED NULL AFTER `handover_cash_declared`",
        'handover_submitted_at'  => "ALTER TABLE `delivery_runs` ADD COLUMN `handover_submitted_at` DATETIME NULL AFTER `handover_submitted_by`",
        'handover_reviewed_by'   => "ALTER TABLE `delivery_runs` ADD COLUMN `handover_reviewed_by` BIGINT UNSIGNED NULL AFTER `handover_submitted_at`",
        'handover_reviewed_at'   => "ALTER TABLE `delivery_runs` ADD COLUMN `handover_reviewed_at` DATETIME NULL AFTER `handover_reviewed_by`",
        'handover_notes'         => "ALTER TABLE `delivery_runs` ADD COLUMN `handover_notes` VARCHAR(255) NULL AFTER `handover_reviewed_at`",
    ];
    foreach ($addRunCols as $col => $sql) {
        if (!in_array($col, $runCols, true)) {
            $db->exec($sql);
            echo "  [+] Added delivery_runs.{$col}\n";
        }
    }

    // Backfill completed runs as handover approved
    $db->exec("UPDATE `delivery_runs` SET `handover_status` = 'approved' WHERE `status` = 'completed' AND `handover_status` = 'not_submitted'");

    // 2. Add excess_collected column to delivery_run_bills (when cash > bill_amount, extra goes to customer ledger recovery)
    $billCols = $db->query("SHOW COLUMNS FROM `delivery_run_bills`")->fetchAll(PDO::FETCH_COLUMN, 0);
    if (!in_array('excess_collected', $billCols, true)) {
        $db->exec("ALTER TABLE `delivery_run_bills` ADD COLUMN `excess_collected` DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER `cash_collected`");
        echo "  [+] Added delivery_run_bills.excess_collected\n";
    }

    // 3. Create field_recoveries table for Recovery Officers & Salesman extra collections pending Head Office approval
    $db->exec("
        CREATE TABLE IF NOT EXISTS `field_recoveries` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `receipt_ref` VARCHAR(40) NOT NULL UNIQUE,
            `recovery_date` DATE NOT NULL,
            `customer_id` BIGINT UNSIGNED NOT NULL,
            `collected_by_user_id` BIGINT UNSIGNED NOT NULL,
            `salesman_id` INT UNSIGNED NULL,
            `amount` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
            `discount_amount` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
            `payment_mode` ENUM('cash','cheque','bank_transfer','online') NOT NULL DEFAULT 'cash',
            `account_id` INT UNSIGNED NULL,
            `reference_no` VARCHAR(60) NULL,
            `notes` VARCHAR(255) NULL,
            `status` ENUM('pending_approval','approved','rejected') NOT NULL DEFAULT 'pending_approval',
            `reviewed_by` BIGINT UNSIGNED NULL,
            `reviewed_at` DATETIME NULL,
            `review_notes` VARCHAR(255) NULL,
            `customer_payment_id` BIGINT UNSIGNED NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX `idx_fr_date_status` (`recovery_date`, `status`),
            INDEX `idx_fr_customer` (`customer_id`),
            INDEX `idx_fr_user` (`collected_by_user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    echo "  [+] Ensured field_recoveries table\n";

    // 4. Refresh RBAC v3 (registers new Mobile v2 permissions & Recovery Officer role)
    ensure_granular_rbac_schema(true);

    $ro = db_fetch_one("SELECT id, role_code, role_name, access_scope FROM roles WHERE role_code = 'recovery_officer'");
    $cntPerms = (int)db_fetch_val("SELECT COUNT(*) FROM permissions");
    echo "  [+] Recovery Officer role: id=" . ($ro['id'] ?? '?') . ", scope=" . ($ro['access_scope'] ?? '?') . "\n";
    echo "  [+] Total permissions: {$cntPerms}\n";
    echo "Mobile App v2 migration completed successfully!\n";
} catch (Throwable $e) {
    echo "Migration Error: " . $e->getMessage() . "\n";
    exit(1);
}
