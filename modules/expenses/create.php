<?php
/**
 * DMS - Distribution Management System
 * Record New Daily Operating Expense
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';
require_once __DIR__ . '/_expense_helpers.php';

require_login();
require_permission('expenses_manage');

$pageTitle  = "Record Operating Expense";
$activeMenu = "expenses";
$errors     = [];

$isPartnerEnabled = is_partner_expense_sharing_enabled();
$activePartners   = $isPartnerEnabled ? get_partners(true) : [];

$formMode   = 'create';
$formAction = 'create.php';
$formData   = [
    'id'                   => 0,
    'expense_number'       => '',
    'expense_date'         => date('Y-m-d'),
    'expense_category_id'  => 0,
    'paid_from_account_id' => resolve_default_cash_account_id(),
    'payment_mode'         => 'cash',
    'amount'               => '',
    'payee_name'           => '',
    'reference_voucher'    => '',
    'description'          => '',
    'paid_by_select'       => 'central_cash',
    'split_type'           => 'equal_50_50',
    'custom_shares'        => [],
];

// Handle Form Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $parsed   = parse_and_validate_expense_request($_POST, $isPartnerEnabled, $activePartners);
    $data     = $parsed['data'];
    $errors   = $parsed['errors'];
    $formData = build_expense_form_data_from_post($_POST, $data);

    if (empty($errors)) {
        try {
            db()->beginTransaction();

            $category = db_fetch_one("SELECT * FROM expense_categories WHERE id = ?", [$data['expense_category_id']]);
            if (!$category) {
                throw new Exception("Invalid expense category selected.");
            }

            $expenseNumber = generate_document_number(PREFIX_EXPENSE, 'expenses', 'expense_number');

            $stmt = db()->prepare("
                INSERT INTO expenses (
                    expense_number, expense_date, expense_category_id, amount,
                    paid_from_account_id, payment_mode, payee_name, description,
                    reference_voucher, paid_by_type, paid_by_partner_id, split_type, split_details,
                    created_by, created_at
                ) VALUES (
                    ?, ?, ?, ?,
                    ?, ?, ?, ?,
                    ?, ?, ?, ?, ?,
                    ?, NOW()
                )
            ");
            $stmt->execute([
                $expenseNumber, $data['expense_date'], $data['expense_category_id'], $data['amount'],
                $data['paid_from_account_id'], $data['payment_mode'], $data['payee_name'], $data['description'],
                $data['reference_voucher'], $data['paid_by_type'], $data['paid_by_partner_id'], $data['split_type'], $data['split_details'],
                current_user_id()
            ]);
            $expenseId = (int)db()->lastInsertId();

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

            log_audit('create_expense', 'expenses', $expenseId, "Recorded expense {$expenseNumber} (" . format_currency($data['amount']) . ")");

            db()->commit();

            $successMsg = $isPartnerEnabled
                ? "Expense voucher {$expenseNumber} for " . format_currency($data['amount']) . " recorded and synchronized with Partner Khatas successfully."
                : "Expense voucher {$expenseNumber} for " . format_currency($data['amount']) . " recorded and posted to ledger successfully.";
            set_flash('success', $successMsg);
            header('Location: view.php?id=' . $expenseId);
            exit;
        } catch (Exception $e) {
            if (db()->inTransaction()) {
                db()->rollBack();
            }
            $errors[] = "Failed to record expense: " . $e->getMessage();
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
                    <i class="bi bi-plus-circle me-2"></i>Record Daily Operating Expense
                </h4>
                <p class="text-muted small mb-0">Record van fuel, daily labor, staff wages, repair, or tea expenses with immediate double-entry ledger posting.</p>
            </div>
            <div>
                <a href="index.php" class="btn btn-outline-secondary">
                    <i class="bi bi-arrow-left me-1"></i> Back to Expenses (ESC)
                </a>
            </div>
        </div>

<?php require __DIR__ . '/_expense_form.php'; ?>
<?php require_once INCLUDES_PATH . '/footer.php'; ?>
