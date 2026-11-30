<?php
/**
 * DMS - Migration: Add Browser Relay Mode Setting for Restricted Free Hosting (e.g. InfinityFree)
 */

if (!defined('DMS_RUNNING')) {
    define('DMS_RUNNING', true);
}
require_once __DIR__ . '/../../config/config.php';

try {
    $db = Database::getConnection();

    $stmt = $db->prepare("
        INSERT INTO `settings` (`setting_group`, `setting_key`, `setting_value`, `data_type`, `description`, `updated_at`)
        VALUES ('backup', 'backup_gdrive_relay_mode', '0', 'boolean', 'Use browser relay to reach Google Apps Script when hosting blocks outbound PHP cURL/DNS', NOW())
        ON DUPLICATE KEY UPDATE `description` = VALUES(`description`)
    ");
    $stmt->execute();

    echo "Browser relay backup setting seeded successfully.\n";
} catch (Throwable $e) {
    echo "Migration Error: " . $e->getMessage() . "\n";
    if (php_sapi_name() === 'cli') {
        exit(1);
    }
    throw $e;
}
