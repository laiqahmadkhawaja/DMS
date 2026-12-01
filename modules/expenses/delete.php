<?php
/**
 * DMS - Distribution Management System
 * Delete Daily Operating Expense & Reverse Ledger / Partner Entries
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';
require_once __DIR__ . '/_expense_helpers.php';

require_login();
require_permission('expenses_manage');

$expenseId = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
$expense   = $expenseId > 0 ? db_fetch_one("SELECT * FROM expenses WHERE id = ?", [$expenseId]) : null;

if (!$expense) {
    set_flash('danger', 'Expense voucher not found.');
    header('Location: index.php');
    exit;
}

try {
    db()->beginTransaction();

    // 1. Reverse any Partner Khata allocations and recalculate affected partner balances
    reverse_expense_partner_transactions($expenseId);

    // 2. Delete linked General Ledger journal entries (lines cascade) and collect affected accounts
    $affectedAccountIds = reverse_expense_journal_entries($expenseId);

    // 3. Delete expense record
    db()->prepare("DELETE FROM expenses WHERE id = ?")->execute([$expenseId]);

    // 4. Recalculate affected GL account balances
    recalculate_expense_accounts($affectedAccountIds);

    log_audit('delete_expense', 'expenses', $expenseId, "Deleted expense {$expense['expense_number']} (" . format_currency((float)$expense['amount']) . ")");

    db()->commit();

    set_flash('success', "Expense voucher {$expense['expense_number']} deleted and its ledger & partner entries were reversed.");
} catch (Exception $e) {
    if (db()->inTransaction()) {
        db()->rollBack();
    }
    set_flash('danger', "Failed to delete expense voucher: " . $e->getMessage());
}

header('Location: index.php');
exit;
