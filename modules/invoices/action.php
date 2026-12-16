<?php
/**
 * DMS - Distribution Management System
 * Sales Invoices - Actions Handler (Finalize, Cancel)
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';
require_once INCLUDES_PATH . '/inventory_functions.php';
require_once INCLUDES_PATH . '/accounting_functions.php';

require_login();

$action = sanitize_input($_GET['action'] ?? '');
$id     = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($id <= 0 || empty($action)) {
    set_flash('danger', 'Invalid invoice action request.');
    redirect(APP_URL . '/modules/invoices/index.php');
}

$invoice = db_fetch_one("SELECT * FROM sales_invoices WHERE id = ?", [$id]);
if (!$invoice) {
    set_flash('danger', 'Invoice not found.');
    redirect(APP_URL . '/modules/invoices/index.php');
}

if ($action === 'cancel') {
    require_permission('invoices_cancel');

    if ($invoice['status'] === 'cancelled') {
        set_flash('warning', 'This invoice is already cancelled.');
        redirect(APP_URL . '/modules/invoices/view.php?id=' . $id);
    }

    if ($invoice['status'] === 'settled') {
        set_flash('danger', 'Settled bills cannot be cancelled directly. Settle corrections through returns or vouchers.');
        redirect(APP_URL . '/modules/invoices/view.php?id=' . $id);
    }

    try {
        db()->beginTransaction();
        $userId = current_user_id();

        // If direct invoice (load_sheet_id is null), reverse stock movement
        if (empty($invoice['load_sheet_id'])) {
            $items = db_fetch_all("SELECT * FROM sales_invoice_items WHERE invoice_id = ?", [$id]);
            foreach ($items as $item) {
                $revQty = (float)$item['quantity'];
                $revTot = (float)$item['line_total'];
                $pieceCost = $revQty > 0 ? round($revTot / $revQty, 6) : 0;
                record_stock_movement([
                    'product_id'     => (int)$item['product_id'],
                    'warehouse_id'   => 1,
                    'movement_type'  => 'stock_adjustment_add',
                    'reference_type' => 'adjustment',
                    'reference_id'   => $id,
                    'qty_in'         => $revQty,
                    'qty_out'        => 0,
                    'unit_cost'      => $pieceCost,
                    'total_cost'     => $revTot,
                    'remarks'        => "Stock reversal for cancelled invoice #{$invoice['invoice_number']}",
                    'condition_type' => 'saleable'
                ]);
            }

            // If credit was added to customer balance, reverse it
            if ((float)$invoice['credit_amount'] > 0) {
                update_customer_balance($invoice['customer_id'], (float)$invoice['credit_amount'], 'decrease');
            }
        }

        // Delete only journal entries specifically tied to this invoice (guard legacy empty reference_type by invoice number)
        $invNumPattern = "%#{$invoice['invoice_number']}%";
        $jes = db_fetch_all("
            SELECT id FROM journal_entries
            WHERE reference_id = ?
              AND (
                  reference_type IN ('invoice', 'sales_invoice')
                  OR (
                      (reference_type = '' OR reference_type IS NULL)
                      AND (
                          narration LIKE ?
                          OR EXISTS (
                              SELECT 1 FROM journal_entry_lines jel
                              WHERE jel.journal_entry_id = journal_entries.id AND jel.description LIKE ?
                          )
                      )
                  )
              )
        ", [$id, $invNumPattern, $invNumPattern]);

        $affectedAccounts = [];
        foreach ($jes as $jeRow) {
            $jeLinesAcc = db_fetch_all("SELECT DISTINCT account_id FROM journal_entry_lines WHERE journal_entry_id = ?", [$jeRow['id']]);
            foreach ($jeLinesAcc as $aRow) {
                $affectedAccounts[(int)$aRow['account_id']] = true;
            }
            db()->prepare("DELETE FROM journal_entries WHERE id = ?")->execute([$jeRow['id']]);
        }

        // Re-audit GL account balances and customer ledger balance
        if (function_exists('recalculate_account_balance')) {
            foreach (array_keys($affectedAccounts) as $accId) {
                recalculate_account_balance((int)$accId);
            }
        }
        if (!empty($invoice['customer_id']) && function_exists('recalculate_customer_balance')) {
            recalculate_customer_balance((int)$invoice['customer_id']);
        }

        db()->prepare("
            UPDATE sales_invoices 
            SET status = 'cancelled', cancel_reason = 'Cancelled by user', cancelled_at = NOW(), updated_at = NOW() 
            WHERE id = ?
        ")->execute([$id]);

        log_audit('cancel_invoice', 'invoices', (string)$id, "Cancelled invoice #{$invoice['invoice_number']} (Net: " . number_format((float)$invoice['net_amount'], 2) . ")");

        db()->commit();
        set_flash('success', "Invoice #{$invoice['invoice_number']} successfully cancelled.");
        redirect(APP_URL . '/modules/invoices/index.php');

    } catch (Exception $e) {
        db()->rollBack();
        error_log("Error cancelling invoice: " . $e->getMessage());
        set_flash('danger', "Error cancelling invoice: " . $e->getMessage());
        redirect(APP_URL . '/modules/invoices/view.php?id=' . $id);
    }

} elseif ($action === 'reopen') {
    require_permission('invoices_reopen');

    try {
        $reason = sanitize_input($_GET['reason'] ?? $_POST['reason'] ?? 'Reopened from ERP');
        $res = reopen_settled_invoice($id, current_user_id(), $reason);

        set_flash('success', "Invoice <strong>" . htmlspecialchars($res['invoice_number']) . "</strong> reopened cleanly! Edit your items/rates below, then re-settle the bill.");
        if (has_permission('invoices_edit')) {
            redirect(APP_URL . '/modules/invoices/edit.php?id=' . $id);
        }
        redirect(APP_URL . '/modules/invoices/view.php?id=' . $id);
    } catch (Throwable $e) {
        set_flash('danger', "Cannot reopen invoice: " . $e->getMessage());
        redirect(APP_URL . '/modules/invoices/view.php?id=' . $id);
    }

} elseif ($action === 'finalize') {
    require_permission('invoices_finalize');

    db()->prepare("UPDATE sales_invoices SET status = 'finalized', finalized_at = NOW(), updated_at = NOW() WHERE id = ?")
        ->execute([$id]);

    log_audit('finalize_invoice', 'invoices', (string)$id, "Finalized invoice #{$invoice['invoice_number']}");

    if (function_exists('whatsapp_is_enabled') && whatsapp_is_enabled() && (string)get_setting('whatsapp_auto_send_invoice', '0') === '1') {
        try {
            $waRes = whatsapp_send_invoice($id);
            if ($waRes['success']) {
                set_flash('success', "Invoice #{$invoice['invoice_number']} finalized & WhatsApp bill sent!");
            } else {
                set_flash('warning', "Invoice #{$invoice['invoice_number']} finalized. WhatsApp notice: " . htmlspecialchars($waRes['error'] ?? 'Server unreachable'));
            }
        } catch (Throwable $waEx) {
            error_log("WhatsApp auto-send exception: " . $waEx->getMessage());
        }
    } else {
        set_flash('success', "Invoice #{$invoice['invoice_number']} finalized.");
    }
    redirect(APP_URL . '/modules/invoices/view.php?id=' . $id);
} else {
    set_flash('danger', 'Unknown action.');
    redirect(APP_URL . '/modules/invoices/index.php');
}
