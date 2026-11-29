<?php
/**
 * Migration: Ensure purchases_delete permission exists and is granted to admin and manager roles
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';

try {
    $db = Database::getConnection();

    // 1. Ensure purchases_delete exists in permissions table
    $perm = $db->query("SELECT id FROM `permissions` WHERE `permission_code` = 'purchases_delete'")->fetch();
    if (!$perm) {
        $stmt = $db->prepare("
            INSERT INTO `permissions` (`module`, `permission_code`, `permission_name`, `description`, `created_at`)
            VALUES ('purchases', 'purchases_delete', 'Delete Purchase Order', 'Allow deleting purchase orders before GRN is posted', NOW())
        ");
        $stmt->execute();
        $permId = (int)$db->lastInsertId();
        echo "[SUCCESS] Created permission purchases_delete (ID: {$permId}).\n";
    } else {
        $permId = (int)$perm['id'];
        echo "[INFO] Permission purchases_delete already exists (ID: {$permId}).\n";
    }

    // 2. Grant purchases_delete to admin (role 1) and manager (role 2)
    $rolesToGrant = [1, 2];
    foreach ($rolesToGrant as $roleId) {
        $roleCheck = $db->prepare("SELECT 1 FROM `roles` WHERE `id` = ?");
        $roleCheck->execute([$roleId]);
        if ($roleCheck->fetch()) {
            $grantStmt = $db->prepare("
                INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`, `created_at`)
                VALUES (?, ?, NOW())
            ");
            $grantStmt->execute([$roleId, $permId]);
        }
    }

    echo "[SUCCESS] Granted purchases_delete to admin and manager roles.\n";
    echo "[SUCCESS] Migration 2026_11_30_add_purchases_delete_permission_and_roles completed successfully.\n";

} catch (Exception $e) {
    echo "[ERROR] Migration failed: " . $e->getMessage() . "\n";
    exit(1);
}
