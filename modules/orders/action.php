<?php
/**
 * DMS - Process Order Actions (Confirm, Cancel, Delete Draft)
 */

require_once __DIR__ . '/../../config/config.php';
require_login();

$id     = (int)($_GET['id'] ?? 0);
$action = clean_input($_GET['action'] ?? '');

$order = db_fetch_one("SELECT * FROM orders WHERE id = ?", [$id]);

if (!$order) {
    set_flash_message('danger', 'Order not found.');
    redirect(APP_URL . '/modules/orders/index.php');
}

if ($action === 'confirm') {
    require_permission('orders_confirm');
    if ($order['status'] !== 'draft') {
        set_flash_message('warning', "Only draft orders can be confirmed.");
        redirect(APP_URL . '/modules/orders/view.php?id=' . $id);
    }

    db_execute("UPDATE orders SET status = 'confirmed', confirmed_at = NOW(), updated_at = NOW() WHERE id = ?", [$id]);
    log_audit('confirm_order', 'orders', $id, "Confirmed order #{$order['order_number']}");
    set_flash_message('success', "Order #{$order['order_number']} confirmed. It is now ready for Load Sheet creation.");
} elseif ($action === 'cancel') {
    require_permission('orders_cancel');
    if (in_array($order['status'], ['loaded', 'delivered'])) {
        set_flash_message('danger', "Orders that have already been loaded or delivered cannot be cancelled directly.");
        redirect(APP_URL . '/modules/orders/view.php?id=' . $id);
    }

    db_execute("UPDATE orders SET status = 'cancelled', cancelled_at = NOW(), cancel_reason = 'Cancelled by operator', updated_at = NOW() WHERE id = ?", [$id]);
    log_audit('cancel_order', 'orders', $id, "Cancelled order #{$order['order_number']}");
    set_flash_message('warning', "Order #{$order['order_number']} has been cancelled.");
} elseif ($action === 'delete') {
    if (!has_permission('orders_cancel') && !has_permission('orders_edit') && !has_permission('orders_create') && !has_role('admin')) {
        require_permission('orders_cancel');
    }
    if ($order['status'] !== 'draft') {
        set_flash_message('danger', "Only draft orders can be deleted. Confirmed orders should be cancelled instead.");
        redirect(APP_URL . '/modules/orders/view.php?id=' . $id);
    }

    $hasLinks = (int)db_fetch_val("SELECT COUNT(*) FROM load_sheet_orders WHERE order_id = ?", [$id])
              + (int)db_fetch_val("SELECT COUNT(*) FROM sales_invoices WHERE order_id = ?", [$id]);
    if ($hasLinks > 0) {
        set_flash_message('danger', "Order #{$order['order_number']} is linked to a Load Sheet or Invoice and cannot be deleted.");
        redirect(APP_URL . '/modules/orders/view.php?id=' . $id);
    }

    try {
        db()->beginTransaction();
        db()->prepare("DELETE FROM order_items WHERE order_id = ?")->execute([$id]);
        db()->prepare("DELETE FROM orders WHERE id = ? AND status = 'draft'")->execute([$id]);
        db()->commit();

        log_audit('delete_order', 'orders', $id, "Deleted draft order #{$order['order_number']}");
        set_flash_message('success', "Draft order #{$order['order_number']} has been permanently deleted.");
    } catch (Exception $e) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        set_flash_message('danger', "Failed to delete draft order: " . $e->getMessage());
        redirect(APP_URL . '/modules/orders/view.php?id=' . $id);
    }

    redirect(APP_URL . '/modules/orders/index.php');
}

redirect(APP_URL . '/modules/orders/view.php?id=' . $id);
