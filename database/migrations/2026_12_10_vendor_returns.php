<?php
/**
 * Migration: Extend purchase_returns & purchase_return_items, stock_movements ENUM,
 * and seed granular purchase_returns_* RBAC permissions cleanly.
 */

if (!defined('DMS_RUNNING')) {
    define('DMS_RUNNING', true);
}
require_once __DIR__ . '/../../config/config.php';

try {
    $pdo = db();

    // 1. Extend purchase_returns columns
    $prCols = array_column(db_fetch_all("DESCRIBE purchase_returns"), 'Field');
    if (!in_array('grn_id', $prCols, true)) {
        db_execute("ALTER TABLE purchase_returns ADD COLUMN grn_id BIGINT UNSIGNED NULL AFTER supplier_id");
        db_execute("ALTER TABLE purchase_returns ADD INDEX idx_pr_grn (grn_id)");
        echo "[SUCCESS] Added purchase_returns.grn_id\n";
    }
    if (!in_array('warehouse_id', $prCols, true)) {
        db_execute("ALTER TABLE purchase_returns ADD COLUMN warehouse_id INT UNSIGNED NOT NULL DEFAULT 1 AFTER grn_id");
        echo "[SUCCESS] Added purchase_returns.warehouse_id\n";
    }
    if (!in_array('condition_type', $prCols, true)) {
        db_execute("ALTER TABLE purchase_returns ADD COLUMN condition_type ENUM('saleable','damaged','expired') NOT NULL DEFAULT 'saleable' AFTER reason");
        echo "[SUCCESS] Added purchase_returns.condition_type\n";
    }
    if (!in_array('free_loose_pieces', $prCols, true)) {
        db_execute("ALTER TABLE purchase_returns ADD COLUMN free_loose_pieces TINYINT(1) NOT NULL DEFAULT 0 AFTER condition_type");
        echo "[SUCCESS] Added purchase_returns.free_loose_pieces\n";
    }

    // 2. Extend purchase_return_items columns
    $priCols = array_column(db_fetch_all("DESCRIBE purchase_return_items"), 'Field');
    if (!in_array('discount_percent', $priCols, true)) {
        db_execute("ALTER TABLE purchase_return_items ADD COLUMN discount_percent DECIMAL(5,2) NOT NULL DEFAULT 0.00 AFTER rate");
        echo "[SUCCESS] Added purchase_return_items.discount_percent\n";
    }
    if (!in_array('condition_type', $priCols, true)) {
        db_execute("ALTER TABLE purchase_return_items ADD COLUMN condition_type ENUM('saleable','damaged','expired') NOT NULL DEFAULT 'saleable' AFTER amount");
        echo "[SUCCESS] Added purchase_return_items.condition_type\n";
    }
    if (!in_array('reason', $priCols, true)) {
        db_execute("ALTER TABLE purchase_return_items ADD COLUMN reason VARCHAR(255) NULL AFTER condition_type");
        echo "[SUCCESS] Added purchase_return_items.reason\n";
    }

    // 3. Extend stock_movements.movement_type ENUM so saleable, damaged & expired vendor returns track buckets accurately
    $movCol = db_fetch_one("SHOW COLUMNS FROM stock_movements LIKE 'movement_type'");
    $movTypeDef = strtolower((string)($movCol['Type'] ?? ''));
    if (
        strpos($movTypeDef, 'purchase_return_saleable') === false ||
        strpos($movTypeDef, 'purchase_return_damaged') === false ||
        strpos($movTypeDef, 'purchase_return_expired') === false
    ) {
        db_execute("
            ALTER TABLE stock_movements
            MODIFY COLUMN movement_type ENUM(
                'opening_stock',
                'purchase_grn',
                'sales_dispatch',
                'sales_return_saleable',
                'sales_return_damaged',
                'purchase_return',
                'purchase_return_saleable',
                'purchase_return_damaged',
                'purchase_return_expired',
                'stock_adjustment_add',
                'stock_adjustment_sub'
            ) NOT NULL
        ");
        echo "[SUCCESS] Extended stock_movements.movement_type ENUM for condition-aware purchase returns\n";
    }

    // 4. Seed purchase_returns permissions & grant to appropriate roles
    $perms = [
        ['purchase_returns', 'purchase_returns_view', 'View Vendor Returns', 'View purchase return vouchers and vendor return register', ['purchases_view', 'purchases_receive']],
        ['purchase_returns', 'purchase_returns_create', 'Create Vendor Return', 'Create vendor / purchase return vouchers and return stock to supplier', ['purchases_receive', 'purchases_create']],
        ['purchase_returns', 'purchase_returns_edit', 'Edit Vendor Return', 'Modify vendor return quantities, rates, and condition types', ['purchases_edit', 'purchases_receive']],
        ['purchase_returns', 'purchase_returns_delete', 'Delete Vendor Return', 'Reverse and delete vendor return vouchers', ['purchases_delete', 'purchases_edit']],
        ['purchase_returns', 'purchase_returns_print', 'Print Vendor Return', 'Print vendor return debit note vouchers', ['purchases_print', 'purchases_view', 'purchases_receive']],
    ];

    $selPerm  = $pdo->prepare("SELECT id FROM permissions WHERE permission_code = ? LIMIT 1");
    $insPerm  = $pdo->prepare("INSERT INTO permissions (module, permission_code, permission_name, description, created_at) VALUES (?, ?, ?, ?, NOW())");
    $grantStmt = $pdo->prepare("INSERT IGNORE INTO role_permissions (role_id, permission_id, created_at) VALUES (?, ?, NOW())");

    $roles = db_fetch_all("SELECT id, role_code FROM roles");
    $rolePerms = [];
    foreach (db_fetch_all("SELECT rp.role_id, p.permission_code FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id") as $rp) {
        $rolePerms[(int)$rp['role_id']][$rp['permission_code']] = true;
    }

    foreach ($perms as [$mod, $code, $name, $desc, $legacySources]) {
        $selPerm->execute([$code]);
        $pid = (int)($selPerm->fetchColumn() ?: 0);
        if ($pid <= 0) {
            $insPerm->execute([$mod, $code, $name, $desc]);
            $pid = (int)$pdo->lastInsertId();
            echo "[SUCCESS] Created permission {$code} (ID: {$pid})\n";
        }

        foreach ($roles as $r) {
            $rid = (int)$r['id'];
            $rCode = strtolower((string)$r['role_code']);
            if ($rCode === 'admin') {
                $grantStmt->execute([$rid, $pid]);
                continue;
            }
            $held = $rolePerms[$rid] ?? [];
            foreach ($legacySources as $src) {
                if (isset($held[$src])) {
                    $grantStmt->execute([$rid, $pid]);
                    break;
                }
            }
        }
    }

    echo "[SUCCESS] Vendor returns migration completed cleanly.\n";
} catch (Throwable $e) {
    echo "[ERROR] Vendor returns migration failed: " . $e->getMessage() . "\n";
    exit(1);
}
