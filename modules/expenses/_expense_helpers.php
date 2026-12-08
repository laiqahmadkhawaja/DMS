<?php
/**
 * DMS - Distribution Management System
 * Shared Helpers for Daily Expense Creation, Editing, Deletion & Validation
 */

if (!defined('DMS_RUNNING')) {
    exit('Direct access not permitted.');
}

/**
 * Fetch active payment accounts grouped-ready for expense forms.
 */
function get_expense_payment_accounts(): array {
    return db_fetch_all("
        SELECT id, account_code, account_name, sub_type, bank_name, account_number, current_balance 
        FROM accounts 
        WHERE sub_type IN ('cash', 'bank', 'wallet') AND is_active = 1 
        ORDER BY 
            CASE sub_type 
                WHEN 'cash' THEN 1 
                WHEN 'bank' THEN 2 
                WHEN 'wallet' THEN 3 
                ELSE 4 
            END,
            account_code ASC
    ");
}

/**
 * Parse and validate expense POST input, enforcing partner custom split rules.
 *
 * @return array{data: array, errors: string[]}
 */
function parse_and_validate_expense_request(array $post, bool $isPartnerEnabled, array $activePartners): array {
    $expenseDate = clean_input($post['expense_date'] ?? date('Y-m-d'));
    $categoryId  = (int)($post['expense_category_id'] ?? 0);
    $paidFromAcc = (int)($post['paid_from_account_id'] ?? 0);
    if ($paidFromAcc <= 0) {
        $paidFromAcc = resolve_default_cash_account_id();
    }
    $paymentMode = clean_input($post['payment_mode'] ?? 'cash');
    $amount      = round((float)($post['amount'] ?? 0), 2);
    $payeeName   = clean_input($post['payee_name'] ?? '');
    $referenceNo = clean_input($post['reference_voucher'] ?? '');
    $description = clean_input($post['description'] ?? '');

    if (!in_array($paymentMode, ['cash', 'bank', 'wallet'], true)) {
        $paymentMode = 'cash';
    }

    $paidByType      = 'central_cash';
    $paidByPid       = null;
    $splitType       = 'none';
    $customShares    = [];
    $customSplitJson = null;

    if ($isPartnerEnabled) {
        $rawPaidByType = clean_input($post['paid_by_type'] ?? 'central_cash');
        if (str_starts_with($rawPaidByType, 'partner_')) {
            $paidByType = 'partner';
            $pidVal     = (int)substr($rawPaidByType, 8);
            $paidByPid  = $pidVal > 0 ? $pidVal : null;
        } elseif ($rawPaidByType === 'partner') {
            $paidByType = 'partner';
            $paidByPid  = !empty($post['paid_by_partner_id']) ? (int)$post['paid_by_partner_id'] : null;
        }

        $splitType = clean_input($post['split_type'] ?? 'equal_50_50');
        if ($splitType === 'custom') {
            foreach ($activePartners as $ap) {
                $pKey = 'custom_split_' . $ap['id'];
                if (isset($post[$pKey]) && $post[$pKey] !== '') {
                    $customShares[(int)$ap['id']] = round((float)$post[$pKey], 2);
                }
            }
            $customSplitJson = json_encode($customShares);
        }
    }

    $errors = [];
    if (empty($expenseDate) || !strtotime($expenseDate)) {
        $errors[] = "Valid expense date is required.";
    }
    if ($categoryId <= 0) {
        $errors[] = "Please select an expense category.";
    }
    if ($paidByType === 'central_cash' && $paidFromAcc <= 0) {
        $errors[] = "Please select a payment account.";
    }
    if ($amount <= 0) {
        $errors[] = "Expense amount must be greater than zero.";
    }

    if ($isPartnerEnabled && $splitType === 'custom' && $amount > 0) {
        $hasNegative = false;
        $customTotal = 0.0;
        foreach ($customShares as $val) {
            if ($val < 0) {
                $hasNegative = true;
            }
            $customTotal += $val;
        }
        $customTotal = round($customTotal, 2);

        if ($hasNegative) {
            $errors[] = "Custom partner share amounts cannot be negative.";
        } elseif ($customTotal <= 0) {
            $errors[] = "Please enter partner share amounts for Custom Split.";
        } elseif ($customTotal > round($amount, 2)) {
            $errors[] = "Total custom partner shares (" . format_currency($customTotal) . ") cannot exceed total expense amount (" . format_currency($amount) . ").";
        }
    }

    return [
        'data' => [
            'expense_date'         => $expenseDate,
            'expense_category_id'  => $categoryId,
            'paid_from_account_id' => $paidFromAcc,
            'payment_mode'         => $paymentMode,
            'amount'               => $amount,
            'payee_name'           => $payeeName,
            'reference_voucher'    => $referenceNo,
            'description'          => $description,
            'paid_by_type'         => $paidByType,
            'paid_by_partner_id'   => $paidByPid,
            'split_type'           => $splitType,
            'split_details'        => $customSplitJson,
            'custom_shares'        => $customShares,
        ],
        'errors' => $errors,
    ];
}

/**
 * Build balanced double-entry journal header and lines for an expense.
 *
 * @return array{0: array, 1: array}
 */
function build_expense_journal_payload(int $expenseId, array $data, array $category, bool $isPartnerEnabled): array {
    $expenseGlAccount = !empty($category['account_id']) ? (int)$category['account_id'] : 6050;
    $paidByType       = $data['paid_by_type'];
    $paidByPid        = !empty($data['paid_by_partner_id']) ? (int)$data['paid_by_partner_id'] : null;
    $amount           = (float)$data['amount'];
    $payeeName        = $data['payee_name'];
    $description      = $data['description'];
    $paymentMode      = $data['payment_mode'];

    $journalHeader = [
        'entry_date'     => $data['expense_date'],
        'reference_type' => 'expense',
        'reference_id'   => $expenseId,
        'narration'      => "Expense: " . $category['category_name'] . ($payeeName ? " | Payee: {$payeeName}" : "") . ($description ? " | {$description}" : ""),
    ];

    $creditAccountId = ($paidByType === 'partner' && $isPartnerEnabled) ? 3010 : (int)$data['paid_from_account_id'];
    $creditDesc = ($paidByType === 'partner' && $isPartnerEnabled)
        ? "Funded by Partner out of personal pocket"
        : "Paid via {$paymentMode} from Company Account for " . $category['category_name'];

    $journalLines = [
        [
            'account_id'  => $expenseGlAccount,
            'debit'       => $amount,
            'credit'      => 0.00,
            'description' => "Expense: " . $category['category_name'] . ($payeeName ? " - {$payeeName}" : ""),
            'party_type'  => null,
            'party_id'    => null,
        ],
        [
            'account_id'  => $creditAccountId,
            'debit'       => 0.00,
            'credit'      => $amount,
            'description' => $creditDesc,
            'party_type'  => ($paidByType === 'partner' && $isPartnerEnabled && $paidByPid > 0) ? 'partner' : null,
            'party_id'    => ($paidByType === 'partner' && $isPartnerEnabled && $paidByPid > 0) ? $paidByPid : null,
        ],
    ];

    return [$journalHeader, $journalLines];
}

/**
 * Delete existing General Ledger journal entries linked to an expense and return affected account IDs.
 *
 * @return int[]
 */
function reverse_expense_journal_entries(int $expenseId): array {
    $jes = db_fetch_all("
        SELECT id FROM journal_entries
        WHERE reference_type = 'expense' AND reference_id = ?
    ", [$expenseId]);

    $affectedAccounts = [];
    foreach ($jes as $je) {
        $lines = db_fetch_all("SELECT DISTINCT account_id FROM journal_entry_lines WHERE journal_entry_id = ?", [(int)$je['id']]);
        foreach ($lines as $ln) {
            $affectedAccounts[(int)$ln['account_id']] = true;
        }
        db()->prepare("DELETE FROM journal_entries WHERE id = ?")->execute([(int)$je['id']]);
    }

    return array_keys($affectedAccounts);
}

/**
 * Recalculate GL balances for a list of account IDs.
 *
 * @param int[] $accountIds
 */
function recalculate_expense_accounts(array $accountIds): void {
    foreach (array_unique(array_filter(array_map('intval', $accountIds))) as $accId) {
        recalculate_account_balance($accId);
    }
}

/**
 * Build form view state after a failed POST submission for both create and edit pages.
 */
function build_expense_form_data_from_post(array $post, array $parsedData, int $id = 0, string $expenseNumber = ''): array {
    return [
        'id'                   => $id,
        'expense_number'       => $expenseNumber,
        'expense_date'         => $parsedData['expense_date'],
        'expense_category_id'  => $parsedData['expense_category_id'],
        'paid_from_account_id' => $parsedData['paid_from_account_id'],
        'payment_mode'         => $parsedData['payment_mode'],
        'amount'               => $post['amount'] ?? $parsedData['amount'],
        'payee_name'           => $parsedData['payee_name'],
        'reference_voucher'    => $parsedData['reference_voucher'],
        'description'          => $parsedData['description'],
        'paid_by_select'       => clean_input($post['paid_by_type'] ?? 'central_cash'),
        'split_type'           => $parsedData['split_type'],
        'custom_shares'        => $parsedData['custom_shares'],
    ];
}
