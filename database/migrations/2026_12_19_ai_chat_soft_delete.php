<?php
/**
 * DMS - Migration: Soft-Delete AI Chat Sessions (`is_deleted`, `deleted_at`, `deleted_by`)
 * Ensures chats deleted from the AI widget UI are only hidden from users and retained in DB for audit records.
 */

if (!defined('DMS_RUNNING')) {
    define('DMS_RUNNING', true);
}
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/ai_gemini_service.php';

try {
    ai_ensure_history_tables();

    $db = Database::getConnection();
    $cols = array_column(db_fetch_all("SHOW COLUMNS FROM `ai_chat_sessions`"), 'Field');

    if (!in_array('is_deleted', $cols, true)) {
        $db->exec("ALTER TABLE `ai_chat_sessions` ADD COLUMN `is_deleted` TINYINT(1) NOT NULL DEFAULT 0 AFTER `title`");
    }
    if (!in_array('deleted_at', $cols, true)) {
        $db->exec("ALTER TABLE `ai_chat_sessions` ADD COLUMN `deleted_at` DATETIME NULL DEFAULT NULL AFTER `is_deleted`");
    }
    if (!in_array('deleted_by', $cols, true)) {
        $db->exec("ALTER TABLE `ai_chat_sessions` ADD COLUMN `deleted_by` BIGINT UNSIGNED NULL DEFAULT NULL AFTER `deleted_at`");
    }

    $indexes = array_column(db_fetch_all("SHOW INDEX FROM `ai_chat_sessions`"), 'Key_name');
    if (!in_array('idx_acs_user_active', $indexes, true)) {
        $db->exec("ALTER TABLE `ai_chat_sessions` ADD INDEX `idx_acs_user_active` (`user_id`, `is_deleted`, `updated_at`)");
    }

    echo "AI chat soft-delete columns verified cleanly on ai_chat_sessions.\n";
} catch (Throwable $e) {
    echo "Migration Error: " . $e->getMessage() . "\n";
    if (php_sapi_name() === 'cli') {
        exit(1);
    }
    throw $e;
}
