<?php
/**
 * DMS - Migration: Separate DMS Personalized AI into independent Read-Only & Safe Write Actions switches
 * in `system_features` so each client can be granted Read-Only, Safe Actions, Both, or Neither.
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
        VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            `feature_name` = VALUES(`feature_name`),
            `description`  = VALUES(`description`)
    ");

    $stmt->execute([
        'ai_assistant',
        'DMS Personalized AI — Read-Only Q&A & Diagnostics',
        'off',
        'Client switch to enable Read-Only AI Q&A, live reporting, and data discrepancy diagnostics (ENUM: on, off).'
    ]);

    $stmt->execute([
        'ai_write_actions',
        'DMS Personalized AI — Confirmed Safe Write Actions',
        'off',
        'Client switch to enable AI Draft Orders & Confirmed Safe Actions across Phases 1-4 (ENUM: on, off).'
    ]);

    echo "Separated AI Read-Only ('ai_assistant') and Safe Write Actions ('ai_write_actions') in system_features (default: off).\n";
} catch (Throwable $e) {
    echo "Migration Error: " . $e->getMessage() . "\n";
    if (php_sapi_name() === 'cli') {
        exit(1);
    }
    throw $e;
}
