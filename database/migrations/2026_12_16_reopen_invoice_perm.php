<?php
/**
 * Migration: Register invoices_reopen granular permission (RBAC v4)
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/permission.php';

try {
    echo "Registering invoices_reopen permission (RBAC v4)...\n";
    ensure_granular_rbac_schema(true);

    $permId = (int)db_fetch_val("SELECT id FROM permissions WHERE permission_code = 'invoices_reopen'");
    $rolesCnt = (int)db_fetch_val("SELECT COUNT(*) FROM role_permissions WHERE permission_id = ?", [$permId]);
    echo "  [+] Permission ID: {$permId} granted to {$rolesCnt} role(s).\n";
    echo "Completed successfully!\n";
} catch (Throwable $e) {
    echo "Migration Error: " . $e->getMessage() . "\n";
    exit(1);
}
