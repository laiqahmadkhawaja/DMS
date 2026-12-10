<?php
/**
 * DMS - Distribution Management System
 * Vendor / Purchase Returns - Safe Delete Return Voucher Endpoint (POST only)
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';
require_once INCLUDES_PATH . '/inventory_functions.php';
require_once INCLUDES_PATH . '/accounting_functions.php';

require_login();
require_permission('purchase_returns_delete');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    set_flash('warning', 'Invalid delete request method.');
    redirect(APP_URL . '/modules/purchase_returns/index.php');
}

$id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
if ($id <= 0) {
    set_flash('danger', 'Invalid vendor return voucher ID.');
    redirect(APP_URL . '/modules/purchase_returns/index.php');
}

try {
    $res = delete_purchase_return_safely($id, (int)current_user_id());
    set_flash(
        'success',
        "Vendor return <strong>" . htmlspecialchars($res['return_number']) . "</strong> (" . format_currency($res['reversed_amount']) . ") has been deleted. Warehouse stock, General Ledger, and supplier payable balance have been reversed."
    );
    redirect(APP_URL . '/modules/purchase_returns/index.php');
} catch (Exception $e) {
    error_log("Error deleting purchase return #{$id}: " . $e->getMessage());
    set_flash('danger', 'Unable to delete vendor return: ' . htmlspecialchars($e->getMessage()));
    redirect(APP_URL . '/modules/purchase_returns/view.php?id=' . $id);
}
