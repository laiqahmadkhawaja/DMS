<?php
/**
 * DMS - Distribution Management System
 * Purchase Orders - Delete Purchase Order
 * 
 * Safety Rule:
 * A Purchase Order can only be deleted UNTIL a Goods Received Note (GRN) is posted.
 * Once a GRN is posted (or items have been received), deletion is strictly locked
 * to preserve inventory movements and accounting records.
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';

require_login();

// Check permissions
if (!has_permission('purchases_delete') && !has_permission('purchases_create') && !has_role('admin')) {
    require_permission('purchases_delete');
}

$id = isset($_GET['id']) ? (int)$_GET['id'] : (int)($_POST['id'] ?? 0);
if ($id <= 0) {
    set_flash('danger', 'Invalid purchase order ID.');
    redirect(APP_URL . '/modules/purchases/index.php');
}

$po = db_fetch_one("
    SELECT po.*, s.supplier_name 
    FROM purchase_orders po 
    JOIN suppliers s ON po.supplier_id = s.id 
    WHERE po.id = ?
", [$id]);

if (!$po) {
    set_flash('danger', 'Purchase order not found.');
    redirect(APP_URL . '/modules/purchases/index.php');
}

// 1. Guard: Check if any GRN is posted or goods have been received
$postedGrnCount = (int)db_fetch_val("
    SELECT COUNT(*) 
    FROM goods_receipts 
    WHERE purchase_order_id = ? AND status = 'posted'
", [$id]);

$anyGrnCount = (int)db_fetch_val("
    SELECT COUNT(*) 
    FROM goods_receipts 
    WHERE purchase_order_id = ?
", [$id]);

$totalReceivedQty = (float)db_fetch_val("
    SELECT COALESCE(SUM(received_quantity), 0) 
    FROM purchase_order_items 
    WHERE purchase_order_id = ?
", [$id]);

if ($postedGrnCount > 0 || $anyGrnCount > 0 || $totalReceivedQty > 0 || in_array($po['status'], ['partially_received', 'received'], true)) {
    set_flash('danger', 'Purchase Order <strong>' . htmlspecialchars($po['purchase_number']) . '</strong> cannot be deleted because a Goods Received Note (GRN) has already been posted against it.');
    redirect(APP_URL . '/modules/purchases/view.php?id=' . $id);
}

// 2. Perform safe deletion within database transaction
$db = Database::getConnection();
try {
    $db->beginTransaction();

    // Delete item details first
    $stmtItems = $db->prepare("DELETE FROM purchase_order_items WHERE purchase_order_id = ?");
    $stmtItems->execute([$id]);

    // Delete purchase order header
    $stmtPo = $db->prepare("DELETE FROM purchase_orders WHERE id = ?");
    $stmtPo->execute([$id]);

    $db->commit();

    log_audit('delete_purchase_order', 'purchase_orders', $id, "Deleted Purchase Order #{$po['purchase_number']} ({$po['supplier_name']})");
    set_flash('success', 'Purchase Order <strong>' . htmlspecialchars($po['purchase_number']) . '</strong> has been permanently deleted.');
    redirect(APP_URL . '/modules/purchases/index.php');

} catch (Exception $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    error_log("Failed to delete purchase order #{$id}: " . $e->getMessage());
    set_flash('danger', 'Failed to delete Purchase Order: ' . $e->getMessage());
    redirect(APP_URL . '/modules/purchases/view.php?id=' . $id);
}
