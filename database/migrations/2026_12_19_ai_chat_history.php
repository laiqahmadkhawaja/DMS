<?php
/**
 * Migration: Add persistent AI Chat History tables (ai_chat_sessions, ai_chat_messages)
 */

if (!defined('DMS_RUNNING')) {
    define('DMS_RUNNING', true);
}
require_once __DIR__ . '/../../config/config.php';

try {
    echo "Running AI Chat History migration...\n";
    $pdo = db();

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `ai_chat_sessions` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` BIGINT UNSIGNED NOT NULL,
            `title` VARCHAR(160) NOT NULL DEFAULT 'New Chat',
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            INDEX `idx_acs_user_updated` (`user_id`, `updated_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `ai_chat_messages` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `session_id` BIGINT UNSIGNED NOT NULL,
            `role` ENUM('user', 'model') NOT NULL,
            `message_text` MEDIUMTEXT NOT NULL,
            `tools_json` TEXT NULL,
            `links_json` TEXT NULL,
            `pending_draft_json` MEDIUMTEXT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            INDEX `idx_acm_session_id` (`session_id`, `id`),
            CONSTRAINT `fk_acm_session` FOREIGN KEY (`session_id`) REFERENCES `ai_chat_sessions` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    echo "AI Chat History migration completed successfully!\n";
} catch (Throwable $e) {
    echo "Migration Error: " . $e->getMessage() . "\n";
    exit(1);
}
