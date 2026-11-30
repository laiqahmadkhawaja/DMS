<?php
/**
 * DMS - Migration: Add Business Name Subfolder Structure Setting for Google Drive Backups
 */

if (!defined('DMS_RUNNING')) {
    define('DMS_RUNNING', true);
}
require_once __DIR__ . '/../../config/config.php';

try {
    $db = Database::getConnection();

    $settings = [
        ['backup', 'backup_gdrive_use_business_subfolder', '1', 'boolean', 'Automatically organize backups inside a subfolder named after current Business Name inside the selected Drive parent folder'],
        ['backup', 'backup_gdrive_resolved_subfolder_id', '', 'string', 'Last resolved Google Drive business subfolder ID'],
        ['backup', 'backup_gdrive_resolved_subfolder_url', '', 'string', 'Last resolved Google Drive business subfolder URL']
    ];

    $stmt = $db->prepare("
        INSERT INTO `settings` (`setting_group`, `setting_key`, `setting_value`, `data_type`, `description`, `updated_at`)
        VALUES (?, ?, ?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE `description` = VALUES(`description`)
    ");

    foreach ($settings as $s) {
        $stmt->execute($s);
    }

    echo "Business subfolder backup settings seeded successfully.\n";
} catch (Throwable $e) {
    echo "Migration Error: " . $e->getMessage() . "\n";
    if (php_sapi_name() === 'cli') {
        exit(1);
    }
    throw $e;
}
