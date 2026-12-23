<?php
/**
 * Migration: Add built-in SRO (Sales Recovery Officer / Booker-Scoped Customer Ledger & Balance) role
 * and Mobile Customer Ledgers & Balances permission.
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/permission.php';

try {
    echo "Running SRO role migration...\n";
    ensure_granular_rbac_schema(true);

    $sroRole = db_fetch_one("SELECT id, role_code, role_name, access_scope, is_system FROM roles WHERE role_code = 'sro' LIMIT 1");
    if (!$sroRole) {
        throw new RuntimeException('Failed to create SRO role.');
    }

    $permCount = (int)db_fetch_val("SELECT COUNT(*) FROM role_permissions WHERE role_id = ?", [(int)$sroRole['id']]);
    echo "  [+] SRO role: id={$sroRole['id']}, name={$sroRole['role_name']}, scope={$sroRole['access_scope']}, system={$sroRole['is_system']}, perms={$permCount}\n";
    echo "SRO role migration completed successfully!\n";
} catch (Throwable $e) {
    echo "Migration Error: " . $e->getMessage() . "\n";
    exit(1);
}
