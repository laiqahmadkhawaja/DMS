<?php
/**
 * DMS - Distribution Management System
 * Delivery Runs - Delete Unsettled Credit / Recovery Sheet
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';

require_login();
require_permission('delivery_manage');

$id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
if ($id <= 0) {
    set_flash('danger', 'Invalid credit / recovery sheet ID.');
    redirect(APP_URL . '/modules/delivery/index.php');
}

$run = db_fetch_one("SELECT * FROM delivery_runs WHERE id = ?", [$id]);
if (!$run) {
    set_flash('danger', 'Credit / recovery sheet not found.');
    redirect(APP_URL . '/modules/delivery/index.php');
}

$settlement = db_fetch_one("SELECT id, settlement_number FROM settlements WHERE delivery_run_id = ? LIMIT 1", [$id]);
if ($run['status'] === 'completed' || !empty($settlement)) {
    set_flash('danger', "Settled / completed sheet <strong>" . htmlspecialchars($run['run_number']) . "</strong> cannot be deleted.");
    redirect(APP_URL . '/modules/delivery/view.php?id=' . $id);
}

try {
    db()->beginTransaction();

    db()->prepare("DELETE FROM delivery_run_bills WHERE delivery_run_id = ?")->execute([$id]);
    db()->prepare("DELETE FROM delivery_runs WHERE id = ?")->execute([$id]);

    log_audit('delete_delivery_run', 'delivery', $id, "Deleted unsettled credit/recovery sheet {$run['run_number']}");

    db()->commit();
    set_flash('success', "Unsettled sheet <strong>" . htmlspecialchars($run['run_number']) . "</strong> deleted successfully.");
    redirect(APP_URL . '/modules/delivery/index.php');
} catch (Exception $e) {
    if (db()->inTransaction()) {
        db()->rollBack();
    }
    error_log("Error deleting delivery run: " . $e->getMessage());
    set_flash('danger', "Failed to delete sheet: " . $e->getMessage());
    redirect(APP_URL . '/modules/delivery/view.php?id=' . $id);
}
