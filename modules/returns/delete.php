<?php
/**
 * DMS - Distribution Management System
 * Sales Returns - Safe Delete Return Voucher Endpoint (POST only)
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';
require_once INCLUDES_PATH . '/inventory_functions.php';
require_once INCLUDES_PATH . '/accounting_functions.php';

require_login();
if (!has_permission('returns_edit') && !has_permission('returns_create') && !has_permission('returns_process') && !has_role('admin')) {
    require_permission('returns_create');
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    set_flash('warning', 'Invalid delete request method.');
    redirect(APP_URL . '/modules/returns/index.php');
}

$id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
if ($id <= 0) {
    set_flash('danger', 'Invalid return voucher ID.');
    redirect(APP_URL . '/modules/returns/index.php');
}

try {
    $res = delete_sales_return_safely($id, (int)current_user_id());
    set_flash(
        'success',
        "Sales return <strong>" . htmlspecialchars($res['return_number']) . "</strong> (" . format_currency($res['reversed_amount']) . ") has been deleted. Stock, customer ledger, and invoice balances have been reversed."
    );
    redirect(APP_URL . '/modules/returns/index.php');
} catch (Exception $e) {
    error_log("Error deleting sales return #{$id}: " . $e->getMessage());
    set_flash('danger', 'Unable to delete return: ' . htmlspecialchars($e->getMessage()));
    redirect(APP_URL . '/modules/returns/view.php?id=' . $id);
}
