<?php
/**
 * Migration: Seed Google Gemini AI Assistant Settings & RBAC v5 Permissions
 */

if (!defined('DMS_RUNNING')) {
    define('DMS_RUNNING', true);
}
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/permission.php';

try {
    echo "Running AI Gemini Assistant migration...\n";

    $defaults = [
        'ai_enabled'              => '1',
        'ai_provider'             => 'gemini',
        'ai_gemini_model'         => 'gemini-3.5-flash-lite',
        'ai_voice_reply'          => '0',
        'ai_draft_orders_enabled' => '1',
    ];
    foreach ($defaults as $k => $v) {
        $exists = db_fetch_val("SELECT COUNT(*) FROM settings WHERE setting_key = ?", [$k]);
        if ((int)$exists === 0) {
            update_setting($k, $v, 'ai');
            echo "  [+] Seeded setting {$k}={$v}\n";
        }
    }

    ensure_granular_rbac_schema(true);

    $pUse   = (int)db_fetch_val("SELECT id FROM permissions WHERE permission_code = 'ai_assistant_use'");
    $pDraft = (int)db_fetch_val("SELECT id FROM permissions WHERE permission_code = 'ai_assistant_draft_order'");
    echo "  [+] Permissions registered: ai_assistant_use={$pUse}, ai_assistant_draft_order={$pDraft}\n";
    echo "AI Gemini Assistant migration completed successfully!\n";
} catch (Throwable $e) {
    echo "Migration failed: " . $e->getMessage() . "\n";
    exit(1);
}
