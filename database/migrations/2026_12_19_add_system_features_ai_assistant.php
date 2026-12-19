<?php
/**
 * DMS - Migration: Add ai_assistant master switch to system_features table
 * Defaults to 'off' so the widget, settings card, and API stay hidden until enabled in system_features.
 */

if (!defined('DMS_RUNNING')) {
    define('DMS_RUNNING', true);
}
require_once __DIR__ . '/../../config/config.php';

try {
    $db = Database::getConnection();

    $db->exec("
        CREATE TABLE IF NOT EXISTS `system_features` (
            `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
            `feature_key` varchar(50) NOT NULL,
            `feature_name` varchar(100) NOT NULL,
            `status` enum('on','off') NOT NULL DEFAULT 'on',
            `description` varchar(255) DEFAULT NULL,
            `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uk_feature_key` (`feature_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    $stmt = $db->prepare("
        INSERT INTO `system_features` (`feature_key`, `feature_name`, `status`, `description`)
        VALUES (
            'ai_assistant',
            'DMS Personalized AI (Voice & Chat Assistant)',
            'off',
            'Master switch for DMS Personalized AI widget, System Settings card, and AI AJAX API (ENUM: on, off).'
        )
        ON DUPLICATE KEY UPDATE
            `feature_name` = VALUES(`feature_name`),
            `description` = VALUES(`description`)
    ");
    $stmt->execute();

    echo "Added ai_assistant to system_features (default: off).\n";
} catch (Throwable $e) {
    echo "Migration Error: " . $e->getMessage() . "\n";
    if (php_sapi_name() === 'cli') {
        exit(1);
    }
    throw $e;
}
