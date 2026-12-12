<?php
/**
 * Migration: Add composite index on audit_logs(action, created_at)
 * to keep System Audit Trail fast across full click/page/mutation logs.
 */

if (!defined('DMS_RUNNING')) {
    define('DMS_RUNNING', true);
}
require_once __DIR__ . '/../../config/config.php';

try {
    $exists = db_fetch_val("
        SELECT COUNT(*)
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'audit_logs'
          AND INDEX_NAME = 'idx_audit_action_created'
    ");
    if ((int)$exists === 0) {
        db()->exec("ALTER TABLE audit_logs ADD INDEX idx_audit_action_created (action, created_at)");
    }
    if (PHP_SAPI === 'cli') {
        echo "Migration completed: idx_audit_action_created verified on audit_logs.\n";
    }
} catch (Throwable $e) {
    if (PHP_SAPI === 'cli') {
        echo "Migration error: " . $e->getMessage() . "\n";
        exit(1);
    }
    error_log('Audit migration error: ' . $e->getMessage());
}
