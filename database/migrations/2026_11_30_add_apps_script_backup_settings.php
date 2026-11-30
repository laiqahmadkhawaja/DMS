<?php
/**
 * DMS - Migration: Add Google Apps Script Bridge Backup Settings
 * Allows 1-minute personal Google Drive backup connection without Google Cloud OAuth verification.
 */

if (!defined('DMS_RUNNING')) {
    define('DMS_RUNNING', true);
}
require_once __DIR__ . '/../../config/config.php';

try {
    $db = Database::getConnection();
    $secret = bin2hex(random_bytes(16));

    $settings = [
        ['backup', 'backup_gdrive_mode', 'apps_script', 'string', 'Google Drive connection mode (apps_script or oauth)'],
        ['backup', 'backup_apps_script_url', '', 'string', 'Deployed Google Apps Script Web App URL'],
        ['backup', 'backup_apps_script_secret', $secret, 'string', 'Shared secret key for Google Apps Script Web App'],
        ['backup', 'backup_apps_script_verified', '0', 'boolean', 'Whether Google Apps Script connection has been verified']
    ];

    $stmt = $db->prepare("
        INSERT INTO `settings` (`setting_group`, `setting_key`, `setting_value`, `data_type`, `description`, `updated_at`)
        VALUES (?, ?, ?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE `description` = VALUES(`description`)
    ");

    foreach ($settings as $s) {
        $stmt->execute($s);
    }

    echo "Apps Script Google Drive backup settings seeded successfully.\n";
} catch (Throwable $e) {
    echo "Migration Error: " . $e->getMessage() . "\n";
    if (php_sapi_name() === 'cli') {
        exit(1);
    }
    throw $e;
}
