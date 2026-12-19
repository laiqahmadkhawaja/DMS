<?php
/**
 * Migration: Seed AI Write-Action Phase 1 settings & RBAC v6 permissions
 */

if (!defined('DMS_RUNNING')) {
    define('DMS_RUNNING', true);
}
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/permission.php';

try {
    echo "Running AI Write Phase 1 migration...\n";

    $exists = db_fetch_val("SELECT COUNT(*) FROM settings WHERE setting_key = 'ai_write_actions_enabled'");
    if ((int)$exists === 0) {
        update_setting('ai_write_actions_enabled', '1', 'ai');
        echo "  [+] Seeded setting ai_write_actions_enabled=1\n";
    }

    ensure_granular_rbac_schema(true);

    $p1 = db_fetch_val("SELECT id FROM permissions WHERE permission_code = 'ai_assistant_write_sales'");
    $p2 = db_fetch_val("SELECT id FROM permissions WHERE permission_code = 'ai_assistant_write_finance'");
    echo "  [+] Permissions registered: ai_assistant_write_sales={$p1}, ai_assistant_write_finance={$p2}\n";
    echo "AI Write Phase 1 migration completed successfully!\n";
} catch (Throwable $e) {
    echo "Migration Error: " . $e->getMessage() . "\n";
    exit(1);
}
