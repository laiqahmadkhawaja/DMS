<?php
/**
 * DMS - Migration: Add Google Drive Automated Backup Tables & Settings
 */

if (!defined('DMS_RUNNING')) {
    define('DMS_RUNNING', true);
}
require_once __DIR__ . '/../../config/config.php';

try {
    $db = Database::getConnection();

    // 1. Create backup_logs table
    $db->exec("
        CREATE TABLE IF NOT EXISTS `backup_logs` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `trigger_type` ENUM('manual', 'cron', 'pseudo_cron') NOT NULL DEFAULT 'manual',
            `filename` VARCHAR(255) NOT NULL,
            `file_size` BIGINT UNSIGNED NOT NULL DEFAULT 0,
            `local_path` VARCHAR(500) DEFAULT NULL,
            `drive_file_id` VARCHAR(255) DEFAULT NULL,
            `drive_folder_id` VARCHAR(255) DEFAULT NULL,
            `drive_web_link` VARCHAR(500) DEFAULT NULL,
            `status` ENUM('running', 'success', 'partial', 'failed') NOT NULL DEFAULT 'running',
            `local_status` ENUM('saved', 'deleted', 'failed') NOT NULL DEFAULT 'saved',
            `drive_status` ENUM('pending', 'uploaded', 'skipped', 'failed') NOT NULL DEFAULT 'pending',
            `duration_ms` INT UNSIGNED DEFAULT 0,
            `message` TEXT DEFAULT NULL,
            `created_by` BIGINT UNSIGNED DEFAULT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_backup_status` (`status`),
            KEY `idx_backup_created` (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // 2. Generate default random cron token once
    $cronToken = bin2hex(random_bytes(24));

    $settings = [
        ['backup', 'backup_auto_enabled', '0', 'boolean', 'Enable daily automatic database backup to Google Drive'],
        ['backup', 'backup_schedule_time', '02:00', 'string', 'Daily scheduled backup time (24-hour HH:MM)'],
        ['backup', 'backup_timezone', DEFAULT_TIMEZONE, 'string', 'Timezone used for daily backup scheduling'],
        ['backup', 'backup_format', 'zip', 'string', 'Backup archive format (zip or sql)'],
        ['backup', 'backup_gdrive_client_id', '', 'string', 'Google Cloud OAuth 2.0 Client ID'],
        ['backup', 'backup_gdrive_client_secret', '', 'string', 'Google Cloud OAuth 2.0 Client Secret'],
        ['backup', 'backup_gdrive_refresh_token', '', 'string', 'Google Drive OAuth 2.0 Refresh Token'],
        ['backup', 'backup_gdrive_access_token', '', 'string', 'Cached Google Drive OAuth 2.0 Access Token'],
        ['backup', 'backup_gdrive_token_expires_at', '0', 'number', 'Unix timestamp when cached access token expires'],
        ['backup', 'backup_gdrive_email', '', 'string', 'Connected Google Drive account email address'],
        ['backup', 'backup_gdrive_folder_id', 'root', 'string', 'Target Google Drive Folder ID'],
        ['backup', 'backup_gdrive_folder_name', 'My Drive (Root)', 'string', 'Target Google Drive Folder display name'],
        ['backup', 'backup_drive_keep_count', '30', 'number', 'Number of recent DMS backups to retain in Google Drive (0 = keep all)'],
        ['backup', 'backup_local_keep_count', '3', 'number', 'Number of recent backups to retain locally on server (0 = delete after Drive upload)'],
        ['backup', 'backup_pseudo_cron', '1', 'boolean', 'Fallback background trigger when staff opens DMS after scheduled time'],
        ['backup', 'backup_cron_token', $cronToken, 'string', 'Secret token for unattended cron/webhook URL'],
        ['backup', 'backup_last_run_at', '', 'string', 'Timestamp of last completed backup attempt'],
        ['backup', 'backup_last_run_date', '', 'string', 'Date (Y-m-d) of last successful daily scheduled backup'],
        ['backup', 'backup_last_status', '', 'string', 'Status of last backup attempt'],
        ['backup', 'backup_last_message', '', 'string', 'Summary message from last backup attempt'],
        ['backup', 'backup_lock_until', '0', 'number', 'Unix timestamp lock to prevent concurrent backup runs'],
    ];

    $stmt = $db->prepare("
        INSERT INTO `settings` (`setting_group`, `setting_key`, `setting_value`, `data_type`, `description`, `updated_at`)
        VALUES (?, ?, ?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE `description` = VALUES(`description`)
    ");

    foreach ($settings as $s) {
        $stmt->execute($s);
    }

    echo "Google Drive Backup tables and settings migrated successfully.\n";
} catch (Throwable $e) {
    echo "Migration Error: " . $e->getMessage() . "\n";
    if (php_sapi_name() === 'cli') {
        exit(1);
    }
    throw $e;
}
