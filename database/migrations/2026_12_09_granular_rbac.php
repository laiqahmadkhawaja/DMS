<?php
/**
 * Migration: Granular Page & Feature Role Management System (ERP + Mobile App)
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';

try {
    echo "Running Granular RBAC v2 migration...\n";
    ensure_granular_rbac_schema(true);

    $permCount = (int)db_fetch_val("SELECT COUNT(*) FROM permissions");
    $roleRows  = db_fetch_all("
        SELECT r.role_code, COALESCE(r.access_scope, 'both') AS access_scope, COUNT(rp.permission_id) AS cnt
        FROM roles r
        LEFT JOIN role_permissions rp ON rp.role_id = r.id
        GROUP BY r.id
        ORDER BY r.id ASC
    ");

    echo "  [+] Total Permissions Registered: {$permCount}\n";
    foreach ($roleRows as $rr) {
        echo sprintf("  [+] Role %-12s | scope=%-6s | permissions=%d\n", $rr['role_code'], $rr['access_scope'], $rr['cnt']);
    }

    echo "Granular RBAC v2 migration completed successfully!\n";
} catch (Exception $e) {
    echo "Migration Error: " . $e->getMessage() . "\n";
    exit(1);
}
