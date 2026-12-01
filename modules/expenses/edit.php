<?php
/**
 * DMS - Distribution Management System
 * Edit Daily Operating Expense Voucher
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';
require_once __DIR__ . '/_expense_helpers.php';

require_login();
require_permission('expenses_manage');

$expenseId = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$expense   = $expenseId > 0 ? db_fetch_one("SELECT * FROM expenses WHERE id = ?", [$expenseId]) : null;

if (!$expense) {
    set_flash('danger', 'Expense voucher not found.');
    header('Location: index.php');
    exit;
}

$pageTitle  = "Edit Expense - " . $expense['expense_number'];
$activeMenu = "expenses";
$errors     = [];

$isPartnerEnabled = is_partner_expense_sharing_enabled();
$activePartners   = $isPartnerEnabled ? get_partners(true) : [];

$decodedShares = [];
if (!empty($expense['split_details'])) {
    $rawShares = json_decode((string)$expense['split_details'], true);
    if (is_array($rawShares)) {
        foreach ($rawShares as $pid => $shareVal) {
            $decodedShares[(int)$pid] = round((float)$shareVal, 2);
        }
    }
}

$paidBySelect = ($expense['paid_by_type'] === 'partner' && !empty($expense['paid_by_partner_id']))
    ? 'partner_' . (int)$expense['paid_by_partner_id']
    : 'central_cash';

$formMode   = 'edit';
$formAction = 'edit.php?id=' . $expenseId;
$formData   = [
    'id'                   => $expenseId,
    'expense_number'       => $expense['expense_number'],
    'expense_date'         => $expense['expense_date'],
    'expense_category_id'  => (int)$expense['expense_category_id'],
    'paid_from_account_id' => (int)($expense['paid_from_account_id'] ?? ACC_CASH_MAIN),
    'payment_mode'         => $expense['payment_mode'] ?? 'cash',
    'amount'               => number_format((float)$expense['amount'], 2, '.', ''),
    'payee_name'           => $expense['payee_name'] ?? '',
    'reference_voucher'    => $expense['reference_voucher'] ?? '',
    'description'          => $expense['description'] ?? '',
    'paid_by_select'       => $paidBySelect,
    'split_type'           => !empty($expense['split_type']) && $expense['split_type'] !== 'none' ? $expense['split_type'] : 'equal_50_50',
    'custom_shares'        => $decodedShares,
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $parsed   = parse_and_validate_expense_request($_POST, $isPartnerEnabled, $activePartners);
    $data     = $parsed['data'];
    $errors   = $parsed['errors'];
    $formData = build_expense_form_data_from_post($_POST, $data, $expenseId, $expense['expense_number']);

    if (empty($errors)) {
        try {
            db()->beginTransaction();

            $category = db_fetch_one("SELECT * FROM expense_categories WHERE id = ?", [$data['expense_category_id']]);
            if (!$category) {
                throw new Exception("Invalid expense category selected.");
            }

            // Reverse prior GL journal entries first so post_journal_entry() can re-post cleanly
            $oldAccountIds = reverse_expense_journal_entries($expenseId);

            $stmt = db()->prepare("
                UPDATE expenses SET
                    expense_date         = ?,
                    expense_category_id  = ?,
                    amount               = ?,
                    paid_from_account_id = ?,
                    payment_mode         = ?,
                    payee_name           = ?,
                    description          = ?,
                    reference_voucher    = ?,
                    paid_by_type         = ?,
                    paid_by_partner_id   = ?,
                    split_type           = ?,
                    split_details        = ?
                WHERE id = ?
            ");
            $stmt->execute([
                $data['expense_date'],
                $data['expense_category_id'],
                $data['amount'],
                $data['paid_from_account_id'],
                $data['payment_mode'],
                $data['payee_name'],
                $data['description'],
                $data['reference_voucher'],
                $data['paid_by_type'],
                $data['paid_by_partner_id'],
                $data['split_type'],
                $data['split_details'],
                $expenseId,
            ]);

            sync_expense_partner_transactions($expenseId, [
                'amount'             => $data['amount'],
                'expense_date'       => $data['expense_date'],
                'paid_by_type'       => $data['paid_by_type'],
                'paid_by_partner_id' => $data['paid_by_partner_id'],
                'split_type'         => $data['split_type'],
                'split_details'      => $data['split_details'],
                'description'        => $data['description'],
                'category_name'      => $category['category_name'],
            ]);

            [$journalHeader, $journalLines] = build_expense_journal_payload($expenseId, $data, $category, $isPartnerEnabled);
            post_journal_entry($journalHeader, $journalLines);

            $newAccountIds = array_column($journalLines, 'account_id');
            recalculate_expense_accounts(array_merge($oldAccountIds, $newAccountIds));

            log_audit('update_expense', 'expenses', $expenseId, "Updated expense {$expense['expense_number']} (" . format_currency($data['amount']) . ")");

            db()->commit();

            set_flash('success', "Expense voucher {$expense['expense_number']} updated and ledger/partner balances synchronized.");
            header('Location: view.php?id=' . $expenseId);
            exit;
        } catch (Exception $e) {
            if (db()->inTransaction()) {
                db()->rollBack();
            }
            $errors[] = "Failed to update expense: " . $e->getMessage();
        }
    }
}

$categories      = get_expense_categories();
$paymentAccounts = get_expense_payment_accounts();

require_once INCLUDES_PATH . '/header.php';
require_once INCLUDES_PATH . '/sidebar.php';
require_once INCLUDES_PATH . '/topbar.php';
?>

        <div class="d-flex justify-content-between align-items-center mb-3">
            <div>
                <h4 class="mb-1 text-navy fw-bold">
                    <i class="bi bi-pencil-square me-2"></i>Edit Expense Voucher: <?= htmlspecialchars($expense['expense_number']) ?>
                </h4>
                <p class="text-muted small mb-0">Modify expense details; General Ledger and Partner Khata entries are automatically reversed and re-posted.</p>
            </div>
            <div class="d-flex gap-2">
                <a href="view.php?id=<?= $expenseId ?>" class="btn btn-outline-secondary">
                    <i class="bi bi-arrow-left me-1"></i> Back to Voucher (ESC)
                </a>
            </div>
        </div>

<?php require __DIR__ . '/_expense_form.php'; ?>
<?php require_once INCLUDES_PATH . '/footer.php'; ?>
