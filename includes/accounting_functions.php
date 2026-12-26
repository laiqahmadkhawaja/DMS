<?php
/**
 * DMS - Distribution Management System
 * Core Double-Entry Accounting Functions
 * 
 * Strict Principle: Total Debit MUST Equal Total Credit on Every Financial Entry.
 */

if (!defined('DMS_RUNNING')) {
    exit('Direct access not permitted.');
}

/**
 * Post a balanced double-entry journal voucher
 *
 * @param array $header [
 *   'entry_date'     => 'Y-m-d',
 *   'reference_type' => 'opening'|'sales_invoice'|'settlement'|'cash_receipt'|'supplier_payment'|'grn'|'expense'|'manual_journal',
 *   'reference_id'   => int|null,
 *   'narration'      => string
 * ]
 * @param array $lines Array of [
 *   'account_id'  => int,
 *   'debit'       => float,
 *   'credit'      => float,
 *   'description' => string|null,
 *   'party_type'  => 'customer'|'supplier'|'salesman'|null,
 *   'party_id'    => int|null
 * ]
 * @return int Journal Entry ID
 * @throws Exception
 */
function post_journal_entry(array $header, array $lines): int {
    $entryDate     = $header['entry_date'] ?? date('Y-m-d');
    $referenceType = $header['reference_type'] ?? 'manual_journal';
    $referenceId   = !empty($header['reference_id']) ? (int)$header['reference_id'] : null;
    $narration     = (string)($header['narration'] ?? '');
    $userId        = current_user_id();

    // Prevent duplicate posting for the same transactional reference (e.g. invoice, settlement, grn)
    if ($referenceId !== null && !in_array($referenceType, ['manual_journal', 'opening'], true)) {
        $existing = db_fetch_val("
            SELECT id FROM journal_entries 
            WHERE reference_type = ? AND reference_id = ?
        ", [$referenceType, $referenceId]);
        if ($existing) {
            throw new Exception("Transaction already posted to general ledger. Duplicate posting prevented.");
        }
    }

    if (empty($lines)) {
        throw new InvalidArgumentException("Journal entry must have at least two line items.");
    }

    $totalDebit = 0.0;
    $totalCredit = 0.0;

    foreach ($lines as $line) {
        $debit  = round((float)($line['debit'] ?? 0), 2);
        $credit = round((float)($line['credit'] ?? 0), 2);
        if ($debit < 0 || $credit < 0) {
            throw new InvalidArgumentException("Debit and Credit amounts must be non-negative.");
        }
        $totalDebit  += $debit;
        $totalCredit += $credit;
    }

    // Double-entry validation: Total Debit MUST equal Total Credit
    if (abs($totalDebit - $totalCredit) > 0.01) {
        throw new Exception("Unbalanced Journal Entry: Total Debit (" . format_currency($totalDebit) . ") does not equal Total Credit (" . format_currency($totalCredit) . ").");
    }

    $entryNumber = generate_document_number(PREFIX_JOURNAL, 'journal_entries', 'entry_number');

    // 1. Insert header
    $stmt = db()->prepare("
        INSERT INTO journal_entries (
            entry_number, entry_date, reference_type, reference_id, 
            total_debit, total_credit, narration, is_posted, created_by, created_at
        ) VALUES (
            ?, ?, ?, ?, 
            ?, ?, ?, 1, ?, NOW()
        )
    ");
    $stmt->execute([
        $entryNumber, $entryDate, $referenceType, $referenceId,
        $totalDebit, $totalCredit, $narration, $userId
    ]);
    $entryId = (int)db()->lastInsertId();

    // 2. Insert lines and update account current balances
    $stmtLine = db()->prepare("
        INSERT INTO journal_entry_lines (
            journal_entry_id, account_id, debit, credit, description, party_type, party_id, created_at
        ) VALUES (
            ?, ?, ?, ?, ?, ?, ?, NOW()
        )
    ");

    $stmtAccBal = db()->prepare("
        UPDATE accounts 
        SET current_balance = current_balance + ?, updated_at = NOW() 
        WHERE id = ?
    ");

    foreach ($lines as $line) {
        $accId = (int)$line['account_id'];
        $debit = round((float)($line['debit'] ?? 0), 2);
        $credit = round((float)($line['credit'] ?? 0), 2);
        $desc = (string)($line['description'] ?? $narration);
        $partyType = $line['party_type'] ?? null;
        $partyId = !empty($line['party_id']) ? (int)$line['party_id'] : null;

        $stmtLine->execute([
            $entryId, $accId, $debit, $credit, $desc, $partyType, $partyId
        ]);

        // Asset & Expense increase with Debit (+), decrease with Credit (-)
        // Liability, Equity & Revenue increase with Credit (+), decrease with Debit (-)
        $accType = db_fetch_val("SELECT account_type FROM accounts WHERE id = ?", [$accId]);
        if (in_array($accType, ['asset', 'expense'], true)) {
            $netChange = $debit - $credit;
        } else {
            $netChange = $credit - $debit;
        }
        $stmtAccBal->execute([$netChange, $accId]);
    }

    return $entryId;
}

/**
 * Normalize balance update direction string to a +1 / -1 sign multiplier
 *
 * @param string $direction
 * @return int 1 for increase, -1 for decrease
 */
function normalize_balance_direction(string $direction): int {
    $dir = strtolower(trim($direction));
    if (in_array($dir, ['increase', 'add', 'plus'], true)) {
        return 1;
    }
    if (in_array($dir, ['decrease', 'subtract', 'sub', 'minus'], true)) {
        return -1;
    }
    throw new InvalidArgumentException("Invalid balance direction '{$direction}'. Expected 'increase' or 'decrease'.");
}

/**
 * Update Customer balance atomically
 *
 * @param int $customerId
 * @param float $amount
 * @param string $direction 'increase' (debit: sale) or 'decrease' (credit: payment/return)
 * @return void
 */
function update_customer_balance(int $customerId, float $amount, string $direction = 'increase'): void {
    $sign = normalize_balance_direction($direction);
    $delta = $sign * $amount;
    $stmt = db()->prepare("
        UPDATE customers 
        SET current_balance = current_balance + ?, updated_at = NOW() 
        WHERE id = ?
    ");
    $stmt->execute([$delta, $customerId]);
}

/**
 * Re-audit and sync Customer Balance from full journal transaction history
 */
function recalculate_customer_balance(int $customerId): float {
    $hasOpeningJE = (bool)db_fetch_val("
        SELECT jel.id FROM journal_entry_lines jel
        JOIN journal_entries je ON je.id = jel.journal_entry_id
        WHERE jel.party_type = 'customer' AND jel.party_id = ? AND je.reference_type = 'opening' AND je.is_posted = 1
    ", [$customerId]);
    $baseOpening = (!$hasOpeningJE) ? (float)db_fetch_val("SELECT opening_balance FROM customers WHERE id = ?", [$customerId]) : 0.0;

    $debits = (float)db_fetch_val("
        SELECT COALESCE(SUM(jel.debit), 0) 
        FROM journal_entry_lines jel
        JOIN journal_entries je ON je.id = jel.journal_entry_id
        WHERE jel.party_type = 'customer' AND jel.party_id = ? AND je.is_posted = 1
    ", [$customerId]);

    $credits = (float)db_fetch_val("
        SELECT COALESCE(SUM(jel.credit), 0) 
        FROM journal_entry_lines jel
        JOIN journal_entries je ON je.id = jel.journal_entry_id
        WHERE jel.party_type = 'customer' AND jel.party_id = ? AND je.is_posted = 1
    ", [$customerId]);

    $balance = round($baseOpening + $debits - $credits, 2);

    db()->prepare("UPDATE customers SET current_balance = ?, updated_at = NOW() WHERE id = ?")
        ->execute([$balance, $customerId]);

    return $balance;
}

/**
 * Update Supplier balance atomically
 *
 * @param int $supplierId
 * @param float $amount
 * @param string $direction 'increase' (credit: purchase) or 'decrease' (debit: payment/return)
 * @return void
 */
function update_supplier_balance(int $supplierId, float $amount, string $direction = 'increase'): void {
    $sign = normalize_balance_direction($direction);
    $delta = $sign * $amount;
    $stmt = db()->prepare("
        UPDATE suppliers 
        SET current_balance = current_balance + ?, updated_at = NOW() 
        WHERE id = ?
    ");
    $stmt->execute([$delta, $supplierId]);
}

/**
 * Re-audit and sync Supplier Balance from full journal transaction history
 */
function recalculate_supplier_balance(int $supplierId): float {
    $hasOpeningJE = (bool)db_fetch_val("
        SELECT jel.id FROM journal_entry_lines jel
        JOIN journal_entries je ON je.id = jel.journal_entry_id
        WHERE jel.party_type = 'supplier' AND jel.party_id = ? AND je.reference_type = 'opening' AND je.is_posted = 1
    ", [$supplierId]);
    $baseOpening = (!$hasOpeningJE) ? (float)db_fetch_val("SELECT opening_balance FROM suppliers WHERE id = ?", [$supplierId]) : 0.0;

    $credits = (float)db_fetch_val("
        SELECT COALESCE(SUM(jel.credit), 0) 
        FROM journal_entry_lines jel
        JOIN journal_entries je ON je.id = jel.journal_entry_id
        WHERE jel.party_type = 'supplier' AND jel.party_id = ? AND je.is_posted = 1
    ", [$supplierId]);

    $debits = (float)db_fetch_val("
        SELECT COALESCE(SUM(jel.debit), 0) 
        FROM journal_entry_lines jel
        JOIN journal_entries je ON je.id = jel.journal_entry_id
        WHERE jel.party_type = 'supplier' AND jel.party_id = ? AND je.is_posted = 1
    ", [$supplierId]);

    $balance = round($baseOpening + $credits - $debits, 2);

    db()->prepare("UPDATE suppliers SET current_balance = ?, updated_at = NOW() WHERE id = ?")
        ->execute([$balance, $supplierId]);

    return $balance;
}

/**
 * Return an account's effective opening balance without double-counting an
 * already-posted 'opening' journal voucher linked to the same account.
 */
function get_effective_account_opening_balance(int $accountId, float $rawOpeningBalance): float {
    if (abs($rawOpeningBalance) < 0.001) {
        return 0.0;
    }

    $hasOpeningJE = (bool)db_fetch_val("
        SELECT 1
        FROM journal_entry_lines jel
        JOIN journal_entries je ON je.id = jel.journal_entry_id
        WHERE jel.account_id = ?
          AND je.reference_type = 'opening'
          AND je.reference_id = ?
          AND je.is_posted = 1
        LIMIT 1
    ", [$accountId, $accountId]);

    return $hasOpeningJE ? 0.0 : $rawOpeningBalance;
}

/**
 * Re-audit and sync Account Current Balance from opening balance and all posted journal lines
 */
function recalculate_account_balance(int $accountId): float {
    $acc = db_fetch_one("SELECT account_type, opening_balance FROM accounts WHERE id = ?", [$accountId]);
    if (!$acc) return 0.0;
    
    $accType = $acc['account_type'];
    $opening = get_effective_account_opening_balance($accountId, (float)$acc['opening_balance']);
    
    $sums = db_fetch_one("
        SELECT 
            COALESCE(SUM(jel.debit), 0) as total_debit,
            COALESCE(SUM(jel.credit), 0) as total_credit
        FROM journal_entry_lines jel
        JOIN journal_entries je ON je.id = jel.journal_entry_id
        WHERE jel.account_id = ? AND je.is_posted = 1
    ", [$accountId]);
    
    $debit = (float)($sums['total_debit'] ?? 0);
    $credit = (float)($sums['total_credit'] ?? 0);
    
    if (in_array($accType, ['asset', 'expense'], true)) {
        $balance = round($opening + $debit - $credit, 2);
    } else {
        $balance = round($opening + $credit - $debit, 2);
    }
    
    db()->prepare("UPDATE accounts SET current_balance = ?, updated_at = NOW() WHERE id = ?")
        ->execute([$balance, $accountId]);
        
    return $balance;
}

/**
 * Get account details by ID
 */
function get_account_by_id(int $id): ?array {
    return db_fetch_one("SELECT * FROM accounts WHERE id = ?", [$id]);
}

/**
 * Resolve a valid active Cash account ID, preferring ACC_CASH_MAIN (1001)
 * when present, otherwise falling back to the first active cash/bank/wallet account.
 */
function resolve_default_cash_account_id(): int {
    $preferred = (int)ACC_CASH_MAIN;
    $exists = (int)db_fetch_val("SELECT id FROM accounts WHERE id = ? AND is_active = 1 LIMIT 1", [$preferred]);
    if ($exists > 0) {
        return $exists;
    }

    $cashId = (int)db_fetch_val("
        SELECT id FROM accounts
        WHERE is_active = 1 AND sub_type = 'cash'
        ORDER BY is_system DESC, account_code ASC, id ASC
        LIMIT 1
    ");
    if ($cashId > 0) {
        return $cashId;
    }

    $liquidId = (int)db_fetch_val("
        SELECT id FROM accounts
        WHERE is_active = 1 AND sub_type IN ('bank', 'wallet')
        ORDER BY account_code ASC, id ASC
        LIMIT 1
    ");
    return $liquidId > 0 ? $liquidId : $preferred;
}

/**
 * Resolve a valid active Bank/Cash account ID, preferring ACC_BANK_MAIN (1010)
 * when present, otherwise falling back to the first active bank/cash/wallet account.
 */
function resolve_default_bank_account_id(): int {
    $preferred = (int)ACC_BANK_MAIN;
    $exists = (int)db_fetch_val("SELECT id FROM accounts WHERE id = ? AND is_active = 1 LIMIT 1", [$preferred]);
    if ($exists > 0) {
        return $exists;
    }

    $bankId = (int)db_fetch_val("
        SELECT id FROM accounts
        WHERE is_active = 1 AND sub_type = 'bank'
        ORDER BY is_system DESC, account_code ASC, id ASC
        LIMIT 1
    ");
    if ($bankId > 0) {
        return $bankId;
    }

    return resolve_default_cash_account_id();
}

/**
 * Get account details by code
 */
function get_account_by_code(string $code): ?array {
    return db_fetch_one("SELECT * FROM accounts WHERE account_code = ?", [$code]);
}

/**
 * Get all active chart of accounts
 */
function get_chart_of_accounts(?string $type = null): array {
    if ($type) {
        return db_fetch_all("
            SELECT * FROM accounts 
            WHERE is_active = 1 AND account_type = ? 
            ORDER BY account_code ASC
        ", [$type]);
    }
    return db_fetch_all("
        SELECT * FROM accounts 
        WHERE is_active = 1 
        ORDER BY account_type ASC, account_code ASC
    ");
}

/**
 * Get active expense categories
 */
function get_expense_categories(): array {
    return db_fetch_all("
        SELECT ec.*, a.account_name, a.account_code 
        FROM expense_categories ec
        LEFT JOIN accounts a ON ec.account_id = a.id
        WHERE ec.is_active = 1 
        ORDER BY ec.category_name ASC
    ");
}

/**
 * Calculate Account General Ledger statement
 */
function get_account_ledger(int $accountId, string $fromDate, string $toDate): array {
    $account = get_account_by_id($accountId);
    if (!$account) {
        throw new InvalidArgumentException("Account not found with ID {$accountId}");
    }

    $isDebitNormal = in_array($account['account_type'], ['asset', 'expense'], true);

    // 1. Calculate opening balance as of $fromDate
    // Sum of all journal entries before $fromDate
    $prior = db_fetch_one("
        SELECT 
            COALESCE(SUM(jel.debit), 0) as prior_debit,
            COALESCE(SUM(jel.credit), 0) as prior_credit
        FROM journal_entry_lines jel
        JOIN journal_entries je ON jel.journal_entry_id = je.id
        WHERE jel.account_id = ? AND je.entry_date < ? AND je.is_posted = 1
    ", [$accountId, $fromDate]);

    $priorDebit = (float)($prior['prior_debit'] ?? 0);
    $priorCredit = (float)($prior['prior_credit'] ?? 0);
    $initialOpening = get_effective_account_opening_balance($accountId, (float)($account['opening_balance'] ?? 0));

    if ($isDebitNormal) {
        $openingBalance = $initialOpening + ($priorDebit - $priorCredit);
    } else {
        $openingBalance = $initialOpening + ($priorCredit - $priorDebit);
    }

    // 2. Fetch journal entry lines for date range
    $lines = db_fetch_all("
        SELECT 
            jel.id as line_id,
            jel.debit,
            jel.credit,
            jel.description as line_desc,
            jel.party_type,
            jel.party_id,
            je.id as journal_id,
            je.entry_number,
            je.entry_date,
            je.reference_type,
            je.reference_id,
            je.narration
        FROM journal_entry_lines jel
        JOIN journal_entries je ON jel.journal_entry_id = je.id
        WHERE jel.account_id = ? 
          AND je.entry_date >= ? 
          AND je.entry_date <= ?
          AND je.is_posted = 1
        ORDER BY je.entry_date ASC, je.id ASC, jel.id ASC
    ", [$accountId, $fromDate, $toDate]);

    // 3. Calculate running balance
    $runningBalance = $openingBalance;
    $totalDebit = 0.0;
    $totalCredit = 0.0;

    foreach ($lines as &$l) {
        $d = (float)$l['debit'];
        $c = (float)$l['credit'];
        $totalDebit += $d;
        $totalCredit += $c;

        if ($isDebitNormal) {
            $runningBalance += ($d - $c);
        } else {
            $runningBalance += ($c - $d);
        }
        $l['running_balance'] = $runningBalance;

        // Resolve party name if applicable
        $l['party_name'] = null;
        if (!empty($l['party_type']) && !empty($l['party_id'])) {
            if ($l['party_type'] === 'customer') {
                $l['party_name'] = db_fetch_val("SELECT shop_name FROM customers WHERE id = ?", [$l['party_id']]);
            } elseif ($l['party_type'] === 'supplier') {
                $l['party_name'] = db_fetch_val("SELECT supplier_name FROM suppliers WHERE id = ?", [$l['party_id']]);
            } elseif ($l['party_type'] === 'salesman') {
                $l['party_name'] = db_fetch_val("SELECT salesman_name FROM salesmen WHERE id = ?", [$l['party_id']]);
            }
        }
    }
    unset($l);

    return [
        'account'         => $account,
        'is_debit_normal' => $isDebitNormal,
        'from_date'       => $fromDate,
        'to_date'         => $toDate,
        'opening_balance' => round($openingBalance, 2),
        'lines'           => $lines,
        'total_debit'     => round($totalDebit, 2),
        'total_credit'    => round($totalCredit, 2),
        'closing_balance' => round($runningBalance, 2)
    ];
}

/**
 * Check whether an invoice has been settled (via route settlement, direct settlement, or status).
 *
 * @param array $invoice Invoice row with at least status/reconciliation_status/id
 * @param int|null $settledItemCount Optional precomputed count from settlement_items
 * @return bool
 */
function is_invoice_settled(array $invoice, ?int $settledItemCount = null): bool {
    if (($invoice['status'] ?? '') === 'settled' || ($invoice['reconciliation_status'] ?? '') === 'settled') {
        return true;
    }
    if ($settledItemCount !== null) {
        return $settledItemCount > 0;
    }
    if (!empty($invoice['id'])) {
        return (bool)db_fetch_val("SELECT id FROM settlement_items WHERE invoice_id = ? LIMIT 1", [(int)$invoice['id']]);
    }
    return false;
}

/**
 * Build balanced double-entry journal lines for a customer payment receipt with optional discount.
 *
 * @param int    $customerId
 * @param string $customerLabel
 * @param float  $cashAmount
 * @param float  $discountAmount
 * @param int    $depositAccountId
 * @param string $paymentMode
 * @param string $invoiceNumber Optional invoice number for narration context
 * @return array
 */
function build_customer_receipt_journal_lines(
    int $customerId,
    string $customerLabel,
    float $cashAmount,
    float $discountAmount,
    int $depositAccountId,
    string $paymentMode = 'cash',
    string $invoiceNumber = ''
): array {
    $cashAmount     = round($cashAmount, 2);
    $discountAmount = round($discountAmount, 2);
    $billSuffix     = $invoiceNumber !== '' ? " on Bill #{$invoiceNumber}" : '';
    $lines          = [];

    if ($cashAmount > 0) {
        $lines[] = [
            'account_id'  => $depositAccountId,
            'debit'       => $cashAmount,
            'credit'      => 0.00,
            'description' => "Received from {$customerLabel} via {$paymentMode}{$billSuffix}",
            'party_type'  => null,
            'party_id'    => null
        ];
        $lines[] = [
            'account_id'  => ACC_RECEIVABLES,
            'debit'       => 0.00,
            'credit'      => $cashAmount,
            'description' => "Credit recovery for {$customerLabel}{$billSuffix}",
            'party_type'  => 'customer',
            'party_id'    => $customerId
        ];
    }

    if ($discountAmount > 0) {
        $lines[] = [
            'account_id'  => ACC_DISCOUNTS,
            'debit'       => $discountAmount,
            'credit'      => 0.00,
            'description' => "Settlement discount allowed to {$customerLabel}{$billSuffix}",
            'party_type'  => null,
            'party_id'    => null
        ];
        $lines[] = [
            'account_id'  => ACC_RECEIVABLES,
            'debit'       => 0.00,
            'credit'      => $discountAmount,
            'description' => "Settlement discount credited to {$customerLabel}{$billSuffix}",
            'party_type'  => 'customer',
            'party_id'    => $customerId
        ];
    }

    return $lines;
}

/**
 * Directly settle an unsettled or partially settled sales invoice.
 * Handles both unposted Load Sheet bills (realizing Sales + Receivable GL) and
 * already-posted Direct/Credit-Sheet bills, applying any excess cash or discount
 * to the customer's overall ledger balance.
 *
 * @throws Exception on validation or database error
 */
function settle_invoice_directly(
    int $invoiceId,
    float $cashReceived,
    string $settleDate,
    int $depositAccountId,
    string $paymentMode = 'cash',
    string $remarks = '',
    int $userId = 0,
    float $discountAmount = 0.00,
    float $returnInput = 0.00
): array {
    $cashReceived   = round($cashReceived, 2);
    $discountAmount = round($discountAmount, 2);
    $returnInput    = round($returnInput, 2);
    if ($invoiceId <= 0) {
        throw new Exception('Invalid invoice selected.');
    }
    if (empty($settleDate) || !strtotime($settleDate)) {
        throw new Exception('Valid settlement date is required.');
    }
    if ($cashReceived < 0) {
        throw new Exception('Received amount cannot be negative.');
    }
    if ($discountAmount < 0) {
        throw new Exception('Discount amount cannot be negative.');
    }
    if ($returnInput < 0) {
        throw new Exception('Return amount cannot be negative.');
    }
    $allowedModes = ['cash', 'bank_transfer', 'online', 'cheque'];
    if (!in_array($paymentMode, $allowedModes, true)) {
        $paymentMode = 'cash';
    }

    ensure_settlement_discount_columns();

    $ownTx = !db()->inTransaction();
    if ($ownTx) {
        db()->beginTransaction();
    }

    try {
        $inv = db_fetch_one("
            SELECT inv.*, c.shop_name, c.owner_name, c.customer_code
            FROM sales_invoices inv
            JOIN customers c ON inv.customer_id = c.id
            WHERE inv.id = ?
            FOR UPDATE
        ", [$invoiceId]);

        if (!$inv) {
            throw new Exception('Invoice not found.');
        }
        if (in_array($inv['status'], ['cancelled', 'draft'], true)) {
            throw new Exception('Cancelled or draft invoices cannot be directly settled.');
        }

        $netAmount        = round((float)$inv['net_amount'], 2);
        $currentPaid      = round((float)$inv['paid_amount'], 2);
        $returnAmount     = round((float)$inv['return_amount'], 2);
        $currentDiscount  = round((float)($inv['settlement_discount'] ?? 0), 2);
        $remainingBalance = max(0.00, round($netAmount - $currentPaid - $returnAmount - $currentDiscount, 2));

        if ($remainingBalance <= 0.009) {
            throw new Exception("Invoice #{$inv['invoice_number']} is already fully settled.");
        }

        $hasSettlementItem = (bool)db_fetch_val(
            "SELECT id FROM settlement_items WHERE invoice_id = ? LIMIT 1",
            [$invoiceId]
        );
        $wasSettledEarlier = ($inv['status'] === 'settled' || $inv['reconciliation_status'] === 'settled' || $hasSettlementItem || $currentPaid > 0.009 || $returnAmount > 0.009);
        $cashOrDiscInput   = round($cashReceived + $discountAmount, 2);
        $totalSettledInput = round($cashOrDiscInput + $returnInput, 2);

        if ($returnInput > ($remainingBalance + 0.009)) {
            throw new Exception('Return amount (' . format_currency($returnInput) . ') cannot exceed the remaining balance on this bill (' . format_currency($remainingBalance) . ').');
        }

        if ($wasSettledEarlier && $totalSettledInput <= 0) {
            throw new Exception('Please enter a received amount, return amount, or discount greater than 0 to settle the remaining balance.');
        }

        $account = null;
        if ($cashOrDiscInput > 0) {
            $account = db_fetch_one("SELECT * FROM accounts WHERE id = ? AND is_active = 1", [$depositAccountId]);
            if (!$account) {
                throw new Exception('Selected cash/bank deposit account was not found or is inactive.');
            }
        }

        $customerId    = (int)$inv['customer_id'];
        $customerLabel = $inv['shop_name'] . (!empty($inv['owner_name']) ? " ({$inv['owner_name']})" : '');

        // Realize Sales & Receivable GL if this Load Sheet invoice has not yet been posted to GL
        $hasSalesGl = (bool)db_fetch_val("
            SELECT id FROM journal_entries
            WHERE is_posted = 1
              AND (
                  (reference_type IN ('invoice', 'sales_invoice') AND reference_id = ?)
                  OR (reference_type = 'settlement' AND reference_id IN (SELECT settlement_id FROM settlement_items WHERE invoice_id = ?))
              )
            LIMIT 1
        ", [$invoiceId, $invoiceId]);

        if (!empty($inv['load_sheet_id']) && !$wasSettledEarlier && !$hasSalesGl && $remainingBalance > 0) {
            post_journal_entry([
                'entry_date'     => $inv['invoice_date'] ?: $settleDate,
                'reference_type' => 'sales_invoice',
                'reference_id'   => $invoiceId,
                'narration'      => "Direct Settlement Sales Realization: Invoice #{$inv['invoice_number']} ({$customerLabel})",
                'created_by'     => $userId
            ], [
                [
                    'account_id'  => ACC_RECEIVABLES,
                    'debit'       => $remainingBalance,
                    'credit'      => 0.00,
                    'party_type'  => 'customer',
                    'party_id'    => $customerId,
                    'description' => "Sales invoice #{$inv['invoice_number']} ({$customerLabel})"
                ],
                [
                    'account_id'  => ACC_SALES,
                    'debit'       => 0.00,
                    'credit'      => $remainingBalance,
                    'party_type'  => null,
                    'party_id'    => null,
                    'description' => "Sales realized from direct settlement #{$inv['invoice_number']}"
                ]
            ]);
        }

        $returnForBill        = min($returnInput, $remainingBalance);
        $remAfterReturn       = max(0.00, round($remainingBalance - $returnForBill, 2));
        $cashForBill          = min($cashReceived, $remAfterReturn);
        $remAfterCash         = max(0.00, round($remAfterReturn - $cashForBill, 2));
        $discountForBill      = min($discountAmount, $remAfterCash);
        $excessCash           = max(0.00, round($cashReceived - $cashForBill, 2));
        $excessDiscount       = max(0.00, round($discountAmount - $discountForBill, 2));
        $excessCustomerCredit = round($excessCash + $excessDiscount, 2);
        $paymentNumber        = null;
        $returnNumber         = null;
        $pendingReturnId      = null;

        if ($cashOrDiscInput > 0) {
            $paymentNumber = generate_document_number(PREFIX_PAYMENT, 'customer_payments', 'payment_number');

            $note = "Direct Settlement on Bill #{$inv['invoice_number']}";
            if ($discountAmount > 0) {
                $note .= " (Cash: " . format_currency($cashReceived) . ", Discount: " . format_currency($discountAmount) . ")";
            }
            if ($excessCustomerCredit > 0) {
                $note .= " (Excess Applied to Customer Ledger: " . format_currency($excessCustomerCredit) . ")";
            }
            if ($remarks !== '') {
                $note .= " | {$remarks}";
            }

            $stmtCp = db()->prepare("
                INSERT INTO customer_payments (
                    payment_number, payment_date, customer_id, salesman_id,
                    amount, discount_amount, payment_mode, account_id, reference_no,
                    remarks, created_by, created_at
                ) VALUES (
                    ?, ?, ?, ?,
                    ?, ?, ?, ?, ?,
                    ?, ?, NOW()
                )
            ");
            $stmtCp->execute([
                $paymentNumber, $settleDate, $customerId, $inv['salesman_id'],
                $cashReceived, $discountAmount, $paymentMode, $depositAccountId, $inv['invoice_number'],
                $note, $userId > 0 ? $userId : null
            ]);
            $paymentId = (int)db()->lastInsertId();

            $jvNarration = "Direct Settlement Bill #{$inv['invoice_number']}: {$customerLabel}"
                . ($discountAmount > 0 ? " (Disc: " . format_currency($discountAmount) . ")" : '')
                . ($remarks !== '' ? " | {$remarks}" : '');

            post_journal_entry([
                'entry_date'     => $settleDate,
                'reference_type' => 'cash_receipt',
                'reference_id'   => $paymentId,
                'narration'      => $jvNarration,
                'created_by'     => $userId
            ], build_customer_receipt_journal_lines(
                $customerId,
                $customerLabel,
                $cashReceived,
                $discountAmount,
                $depositAccountId,
                $paymentMode,
                (string)$inv['invoice_number']
            ));
        }

        // If return amount is recorded during Direct Settlement, create a stock-pending return stub
        // and immediately adjust Customer AR via balanced sales_return GL entry so ledger stays exact.
        if ($returnForBill > 0) {
            $returnNumber = generate_document_number(PREFIX_RETURN, 'sales_returns', 'return_number');
            $retReason = "Direct Settlement Return (Stock Pending) on #{$inv['invoice_number']}"
                . ($remarks !== '' ? " | {$remarks}" : '');

            db()->prepare("
                INSERT INTO sales_returns (
                    return_number, invoice_id, customer_id, settlement_id, return_date,
                    total_amount, free_loose_pieces, reason, condition_type, status, stock_settled, created_by, created_at
                ) VALUES (
                    ?, ?, ?, NULL, ?,
                    ?, 0, ?, 'saleable', 'processed', 0, ?, NOW()
                )
            ")->execute([
                $returnNumber, $invoiceId, $customerId, $settleDate,
                $returnForBill, $retReason, $userId > 0 ? $userId : null
            ]);
            $pendingReturnId = (int)db()->lastInsertId();

            post_journal_entry([
                'entry_date'     => $settleDate,
                'reference_type' => 'sales_return',
                'reference_id'   => $pendingReturnId,
                'narration'      => "Direct Settlement Return #{$returnNumber} on Bill #{$inv['invoice_number']}: {$customerLabel}",
                'created_by'     => $userId
            ], [
                [
                    'account_id'  => ACC_RETURNS,
                    'debit'       => $returnForBill,
                    'credit'      => 0.00,
                    'description' => "Sales Return #{$returnNumber} (Bill #{$inv['invoice_number']})"
                ],
                [
                    'account_id'  => ACC_RECEIVABLES,
                    'debit'       => 0.00,
                    'credit'      => $returnForBill,
                    'party_type'  => 'customer',
                    'party_id'    => $customerId,
                    'description' => "Return credit for {$customerLabel} on Bill #{$inv['invoice_number']}"
                ]
            ]);
        }

        // Update sales_invoices amounts and status
        $newPaidAmount     = round($currentPaid + $cashForBill, 2);
        $newReturnAmount   = round($returnAmount + $returnForBill, 2);
        $newDiscountAmount = round($currentDiscount + $discountForBill, 2);
        $newCreditAmount   = max(0.00, round($netAmount - $newPaidAmount - $newReturnAmount - $newDiscountAmount, 2));
        $settledCovered    = round($newPaidAmount + $newReturnAmount + $newDiscountAmount, 2);
        $newPaymentStatus  = ($newCreditAmount <= 0.009) ? 'paid' : ($settledCovered > 0 ? 'partial' : 'unpaid');

        db()->prepare("
            UPDATE sales_invoices
            SET paid_amount = ?, return_amount = ?, settlement_discount = ?, credit_amount = ?, status = 'settled',
                reconciliation_status = 'settled', payment_status = ?, updated_at = NOW()
            WHERE id = ?
        ")->execute([$newPaidAmount, $newReturnAmount, $newDiscountAmount, $newCreditAmount, $newPaymentStatus, $invoiceId]);

        $newCustomerBalance = recalculate_customer_balance($customerId);

        // Resolve authoritative salesman and load sheet context for syncing Credit Sheets & Route Settlements
        $linkedRuns = db_fetch_all("
            SELECT drb.delivery_run_id, dr.salesman_id, dr.load_sheet_id
            FROM delivery_run_bills drb
            JOIN delivery_runs dr ON dr.id = drb.delivery_run_id
            WHERE drb.invoice_id = ? AND dr.status != 'cancelled'
            ORDER BY dr.id DESC
        ", [$invoiceId]);

        $effectiveLsId = !empty($inv['load_sheet_id']) ? (int)$inv['load_sheet_id'] : 0;
        if ($effectiveLsId <= 0 && !empty($linkedRuns[0]['load_sheet_id'])) {
            $effectiveLsId = (int)$linkedRuns[0]['load_sheet_id'];
        }

        $effectiveSalesmanId = (int)($inv['salesman_id'] ?? 0);
        if ($effectiveSalesmanId <= 0 && !empty($linkedRuns[0]['salesman_id'])) {
            $effectiveSalesmanId = (int)$linkedRuns[0]['salesman_id'];
        }
        if ($effectiveSalesmanId <= 0 && $effectiveLsId > 0) {
            $effectiveSalesmanId = (int)db_fetch_val("SELECT salesman_id FROM load_sheets WHERE id = ?", [$effectiveLsId]);
        }
        if ($effectiveSalesmanId <= 0) {
            $effectiveSalesmanId = (int)db_fetch_val("SELECT id FROM salesmen WHERE is_active = 1 ORDER BY id ASC LIMIT 1");
        }

        // Sync existing Credit Sheets (delivery_runs & delivery_run_bills) or create/attach Direct Settlement Credit Sheet
        $billDelivStatus = ($newCreditAmount <= 0.009)
            ? 'delivered'
            : (($newPaidAmount > 0 || $newDiscountAmount > 0) ? 'partial' : 'delivered');
        $primaryRunId = 0;

        if (!empty($linkedRuns)) {
            $primaryRunId = (int)$linkedRuns[0]['delivery_run_id'];
            db()->prepare("
                UPDATE delivery_run_bills
                SET cash_collected = ?, credit_given = ?, return_value = ?,
                    delivery_status = ?, delivered_at = COALESCE(delivered_at, NOW())
                WHERE invoice_id = ?
            ")->execute([$newPaidAmount, $newCreditAmount, $newReturnAmount, $billDelivStatus, $invoiceId]);

            foreach ($linkedRuns as $lr) {
                $rId = (int)$lr['delivery_run_id'];
                $pendingRunBills = (int)db_fetch_val("
                    SELECT COUNT(*)
                    FROM delivery_run_bills drb
                    JOIN sales_invoices si ON drb.invoice_id = si.id
                    WHERE drb.delivery_run_id = ? AND si.status != 'cancelled' AND si.status != 'settled'
                ", [$rId]);
                if ($pendingRunBills === 0) {
                    db()->prepare("
                        UPDATE delivery_runs
                        SET status = 'completed', handover_status = 'approved',
                            handover_reviewed_by = ?, handover_reviewed_at = NOW(), updated_at = NOW()
                        WHERE id = ? AND status != 'completed'
                    ")->execute([$userId > 0 ? $userId : null, $rId]);
                }
            }
        } elseif ($effectiveSalesmanId > 0) {
            if ($effectiveLsId > 0) {
                $primaryRunId = (int)db_fetch_val("
                    SELECT id FROM delivery_runs
                    WHERE load_sheet_id = ? AND status != 'cancelled'
                    ORDER BY id DESC LIMIT 1
                ", [$effectiveLsId]);
            }
            if ($primaryRunId <= 0) {
                $primaryRunId = (int)db_fetch_val("
                    SELECT id FROM delivery_runs
                    WHERE salesman_id = ? AND run_date = ? AND load_sheet_id IS NULL
                      AND route_notes = 'Direct Settlement Credit Sheet' AND status != 'cancelled'
                    ORDER BY id DESC LIMIT 1
                ", [$effectiveSalesmanId, $settleDate]);
            }
            if ($primaryRunId <= 0) {
                $newRunNumber = generate_document_number(PREFIX_RUN, 'delivery_runs', 'run_number');
                db()->prepare("
                    INSERT INTO delivery_runs (
                        run_number, run_date, area_id, salesman_id, load_sheet_id, route_notes,
                        total_bills, total_amount, run_type, status, created_by, created_at
                    ) VALUES (
                        ?, ?, ?, ?, ?, 'Direct Settlement Credit Sheet',
                        0, 0.00, 'order_delivery', 'completed', ?, NOW()
                    )
                ")->execute([
                    $newRunNumber,
                    $settleDate,
                    !empty($inv['area_id']) ? (int)$inv['area_id'] : null,
                    $effectiveSalesmanId,
                    $effectiveLsId > 0 ? $effectiveLsId : null,
                    $userId > 0 ? $userId : null
                ]);
                $primaryRunId = (int)db()->lastInsertId();
            }

            $nextSeq = (int)db_fetch_val("SELECT COALESCE(MAX(stop_sequence), 0) + 1 FROM delivery_run_bills WHERE delivery_run_id = ?", [$primaryRunId]);
            $prevBalSnap = round((float)($inv['previous_balance'] ?? 0), 2);
            db()->prepare("
                INSERT INTO delivery_run_bills (
                    delivery_run_id, invoice_id, customer_id, bill_number,
                    prev_balance, bill_amount, total_due, stop_sequence,
                    delivery_status, cash_collected, credit_given, return_value, delivered_at, created_at
                ) VALUES (
                    ?, ?, ?, ?,
                    ?, ?, ?, ?,
                    ?, ?, ?, ?, NOW(), NOW()
                )
            ")->execute([
                $primaryRunId, $invoiceId, $customerId, $inv['invoice_number'],
                $prevBalSnap, $netAmount, round($prevBalSnap + $netAmount, 2), $nextSeq,
                $billDelivStatus, $newPaidAmount, $newCreditAmount, $newReturnAmount
            ]);

            $runTotals = db_fetch_one("
                SELECT COUNT(*) AS cnt, COALESCE(SUM(bill_amount), 0) AS amt
                FROM delivery_run_bills
                WHERE delivery_run_id = ?
            ", [$primaryRunId]);
            $pendingRunBills = (int)db_fetch_val("
                SELECT COUNT(*)
                FROM delivery_run_bills drb
                JOIN sales_invoices si ON drb.invoice_id = si.id
                WHERE drb.delivery_run_id = ? AND si.status != 'cancelled' AND si.status != 'settled'
            ", [$primaryRunId]);
            $newRunStatus = ($pendingRunBills === 0) ? 'completed' : 'assigned';
            db()->prepare("
                UPDATE delivery_runs
                SET total_bills = ?, total_amount = ?, status = ?,
                    handover_status = CASE WHEN ? = 'completed' THEN 'approved' ELSE handover_status END,
                    handover_reviewed_by = CASE WHEN ? = 'completed' THEN COALESCE(handover_reviewed_by, ?) ELSE handover_reviewed_by END,
                    handover_reviewed_at = CASE WHEN ? = 'completed' THEN COALESCE(handover_reviewed_at, NOW()) ELSE handover_reviewed_at END,
                    updated_at = NOW()
                WHERE id = ?
            ")->execute([
                (int)($runTotals['cnt'] ?? 1),
                round((float)($runTotals['amt'] ?? $netAmount), 2),
                $newRunStatus,
                $newRunStatus,
                $newRunStatus, $userId > 0 ? $userId : null,
                $newRunStatus,
                $primaryRunId
            ]);
        }

        // Sync Route Settlement (settlements & settlement_items) so Direct Settlements appear in Settlements module
        if ($effectiveSalesmanId > 0) {
            $itemDiff = round($netAmount - ($newPaidAmount + $newCreditAmount + $newReturnAmount + $newDiscountAmount), 2);
            $existingSetItem = db_fetch_one("
                SELECT si.id, si.settlement_id, st.remarks AS settlement_remarks
                FROM settlement_items si
                JOIN settlements st ON st.id = si.settlement_id
                WHERE si.invoice_id = ?
                ORDER BY si.id DESC LIMIT 1
            ", [$invoiceId]);

            $targetSettlementId = 0;
            if ($existingSetItem) {
                $stId = (int)$existingSetItem['settlement_id'];
                if (strpos((string)($existingSetItem['settlement_remarks'] ?? ''), 'Direct Settlement') !== false) {
                    db()->prepare("
                        UPDATE settlement_items
                        SET cash_amount = ?, credit_amount = ?, return_amount = ?, discount_amount = ?, difference_amount = ?
                        WHERE id = ?
                    ")->execute([
                        $newPaidAmount, $newCreditAmount, $newReturnAmount, $newDiscountAmount, $itemDiff,
                        (int)$existingSetItem['id']
                    ]);
                    $targetSettlementId = $stId;
                }
            } else {
                if ($primaryRunId > 0) {
                    $targetSettlementId = (int)db_fetch_val("
                        SELECT id FROM settlements
                        WHERE delivery_run_id = ? AND remarks LIKE 'Direct Settlement%'
                        ORDER BY id DESC LIMIT 1
                    ", [$primaryRunId]);
                }
                if ($targetSettlementId <= 0) {
                    $targetSettlementId = (int)db_fetch_val("
                        SELECT id FROM settlements
                        WHERE salesman_id = ? AND settlement_date = ? AND remarks LIKE 'Direct Settlement%'
                          AND (delivery_run_id IS NULL OR delivery_run_id = ?)
                        ORDER BY id DESC LIMIT 1
                    ", [$effectiveSalesmanId, $settleDate, $primaryRunId]);
                }
                if ($targetSettlementId <= 0) {
                    $settlementNumber = generate_document_number(PREFIX_SETTLEMENT, 'settlements', 'settlement_number');
                    db()->prepare("
                        INSERT INTO settlements (
                            settlement_number, settlement_date, delivery_run_id, salesman_id, load_sheet_id,
                            total_invoices_amount, total_cash_received, total_credit_given, total_returns_amount, total_discount_allowed,
                            difference_amount, status, remarks, created_by, reconciled_by, finalized_at, created_at
                        ) VALUES (
                            ?, ?, ?, ?, ?,
                            0.00, 0.00, 0.00, 0.00, 0.00,
                            0.00, 'finalized', 'Direct Settlement (Synced from Direct Bill Settlement)', ?, ?, NOW(), NOW()
                        )
                    ")->execute([
                        $settlementNumber,
                        $settleDate,
                        $primaryRunId > 0 ? $primaryRunId : null,
                        $effectiveSalesmanId,
                        $effectiveLsId > 0 ? $effectiveLsId : null,
                        $userId > 0 ? $userId : null,
                        $userId > 0 ? $userId : null
                    ]);
                    $targetSettlementId = (int)db()->lastInsertId();
                }

                db()->prepare("
                    INSERT INTO settlement_items (
                        settlement_id, invoice_id, customer_id, bill_amount,
                        cash_amount, credit_amount, return_amount, discount_amount, difference_amount, remarks, created_at
                    ) VALUES (
                        ?, ?, ?, ?,
                        ?, ?, ?, ?, ?, ?, NOW()
                    )
                ")->execute([
                    $targetSettlementId, $invoiceId, $customerId, $netAmount,
                    $newPaidAmount, $newCreditAmount, $newReturnAmount, $newDiscountAmount, $itemDiff,
                    "Direct Settle #{$inv['invoice_number']}"
                ]);
            }

            if ($targetSettlementId > 0) {
                if ($pendingReturnId && $pendingReturnId > 0) {
                    db()->prepare("UPDATE sales_returns SET settlement_id = ? WHERE id = ? AND settlement_id IS NULL")
                        ->execute([$targetSettlementId, $pendingReturnId]);
                }

                $stAgg = db_fetch_one("
                    SELECT
                        COALESCE(SUM(bill_amount), 0) AS inv_amt,
                        COALESCE(SUM(cash_amount), 0) AS cash_amt,
                        COALESCE(SUM(credit_amount), 0) AS credit_amt,
                        COALESCE(SUM(return_amount), 0) AS ret_amt,
                        COALESCE(SUM(discount_amount), 0) AS disc_amt,
                        COALESCE(SUM(difference_amount), 0) AS diff_amt
                    FROM settlement_items
                    WHERE settlement_id = ?
                ", [$targetSettlementId]);
                $stDiff = round((float)($stAgg['diff_amt'] ?? 0), 2);
                $stStatus = (abs($stDiff) <= 0.01) ? 'finalized' : 'reconciled';
                db()->prepare("
                    UPDATE settlements
                    SET delivery_run_id = COALESCE(delivery_run_id, ?),
                        load_sheet_id = COALESCE(load_sheet_id, ?),
                        total_invoices_amount = ?,
                        total_cash_received = ?,
                        total_credit_given = ?,
                        total_returns_amount = ?,
                        total_discount_allowed = ?,
                        difference_amount = ?,
                        status = ?,
                        updated_at = NOW()
                    WHERE id = ?
                ")->execute([
                    $primaryRunId > 0 ? $primaryRunId : null,
                    $effectiveLsId > 0 ? $effectiveLsId : null,
                    round((float)($stAgg['inv_amt'] ?? 0), 2),
                    round((float)($stAgg['cash_amt'] ?? 0), 2),
                    round((float)($stAgg['credit_amt'] ?? 0), 2),
                    round((float)($stAgg['ret_amt'] ?? 0), 2),
                    round((float)($stAgg['disc_amt'] ?? 0), 2),
                    $stDiff,
                    $stStatus,
                    $targetSettlementId
                ]);
            }
        }

        if ($effectiveLsId > 0) {
            $pendingLsBills = (int)db_fetch_val("
                SELECT COUNT(*)
                FROM sales_invoices
                WHERE load_sheet_id = ? AND status != 'cancelled' AND status != 'settled'
            ", [$effectiveLsId]);
            if ($pendingLsBills === 0) {
                db()->prepare("UPDATE load_sheets SET status = 'returned_closed', updated_at = NOW() WHERE id = ? AND status != 'returned_closed'")->execute([$effectiveLsId]);
            }
        }

        if (function_exists('audit_log')) {
            audit_log(
                'direct_settle_invoice',
                'sales_invoices',
                (string)$invoiceId,
                "Direct settled Bill #{$inv['invoice_number']} | Paid: " . format_currency($cashReceived)
                    . ($returnForBill > 0 ? " | Return (Stock Pending): " . format_currency($returnForBill) . " (#{$returnNumber})" : '')
                    . ($discountAmount > 0 ? " | Discount: " . format_currency($discountAmount) : '')
                    . ($excessCustomerCredit > 0 ? " (Excess to ledger credit: " . format_currency($excessCustomerCredit) . ")" : '')
            );
        }

        if ($ownTx) {
            db()->commit();
        }

        return [
            'invoice_id'        => $invoiceId,
            'invoice_number'    => (string)$inv['invoice_number'],
            'customer_id'       => $customerId,
            'customer_name'     => (string)$inv['shop_name'],
            'payment_number'    => $paymentNumber,
            'return_number'     => $returnNumber,
            'pending_return_id' => $pendingReturnId,
            'cash_received'     => $cashReceived,
            'return_amount'     => $returnForBill,
            'discount_amount'   => $discountAmount,
            'cash_for_bill'     => $cashForBill,
            'discount_for_bill' => $discountForBill,
            'excess_credit'     => $excessCustomerCredit,
            'remaining_balance' => $newCreditAmount,
            'payment_status'    => $newPaymentStatus,
            'customer_balance'  => $newCustomerBalance,
            'account_name'      => $account ? (string)$account['account_name'] : null,
        ];
    } catch (Exception $e) {
        if ($ownTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

/**
 * Safely delete a sales return voucher, reversing its warehouse stock movements,
 * stock balances, general ledger journal entry, customer balance, linked invoice
 * return/credit totals, load sheet returned quantities, and delivery run totals.
 *
 * Refuses deletion if the return belongs to a finalized or reconciled Route Settlement.
 *
 * @throws Exception on validation or database error
 */
function delete_sales_return_safely(int $returnId, int $userId = 0): array {
    if ($returnId <= 0) {
        throw new Exception('Invalid return voucher ID.');
    }

    $ownTx = !db()->inTransaction();
    if ($ownTx) {
        db()->beginTransaction();
    }

    try {
        $ret = db_fetch_one("
            SELECT sr.*, c.shop_name as customer_name
            FROM sales_returns sr
            JOIN customers c ON sr.customer_id = c.id
            WHERE sr.id = ?
            FOR UPDATE
        ", [$returnId]);

        if (!$ret) {
            throw new Exception('Return voucher not found.');
        }

        if (!empty($ret['settlement_id'])) {
            $st = db_fetch_one(
                "SELECT id, settlement_number, status FROM settlements WHERE id = ?",
                [(int)$ret['settlement_id']]
            );
            if ($st && in_array($st['status'], ['finalized', 'reconciled'], true)) {
                throw new Exception("Return #{$ret['return_number']} is linked to finalized Route Settlement #{$st['settlement_number']} and cannot be deleted directly.");
            }
        }

        $customerId = (int)$ret['customer_id'];
        $invoiceId  = !empty($ret['invoice_id']) ? (int)$ret['invoice_id'] : 0;
        $oldTotal   = round((float)$ret['total_amount'], 2);

        $existingItems = db_fetch_all("SELECT * FROM sales_return_items WHERE sales_return_id = ?", [$returnId]);

        // 1. Collect affected (product_id, warehouse_id) pairs and reverse stock movements
        $affectedStock = [];
        $movPairs = db_fetch_all("
            SELECT DISTINCT product_id, warehouse_id
            FROM stock_movements
            WHERE reference_type = 'sales_return' AND reference_id = ?
        ", [$returnId]);
        foreach ($movPairs as $mp) {
            $affectedStock[(int)$mp['product_id'] . ':' . (int)$mp['warehouse_id']] = [
                'product_id'   => (int)$mp['product_id'],
                'warehouse_id' => (int)$mp['warehouse_id']
            ];
        }
        foreach ($existingItems as $ei) {
            $key = (int)$ei['product_id'] . ':1';
            if (!isset($affectedStock[$key])) {
                $affectedStock[$key] = ['product_id' => (int)$ei['product_id'], 'warehouse_id' => 1];
            }
        }

        db_execute("DELETE FROM stock_movements WHERE reference_type = 'sales_return' AND reference_id = ?", [$returnId]);

        if (function_exists('recalculate_stock_balance')) {
            foreach ($affectedStock as $stPair) {
                recalculate_stock_balance($stPair['product_id'], $stPair['warehouse_id']);
                db_execute("
                    UPDATE stock_balances
                    SET total_value = total_qty * avg_unit_cost, last_updated_at = NOW()
                    WHERE product_id = ? AND warehouse_id = ?
                ", [$stPair['product_id'], $stPair['warehouse_id']]);
            }
        }

        // 2. Delete linked GL Journal Entry and recalculate account & customer balances
        $affectedJeAccounts = [ACC_RETURNS => true, ACC_RECEIVABLES => true];
        $retNumPattern = "%#{$ret['return_number']}%";
        $oldJE = db_fetch_one("
            SELECT id FROM journal_entries
            WHERE reference_id = ?
              AND (
                  reference_type = 'sales_return'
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
            LIMIT 1
        ", [$returnId, $retNumPattern, $retNumPattern]);

        if ($oldJE) {
            $oldAccs = db_fetch_all("SELECT DISTINCT account_id FROM journal_entry_lines WHERE journal_entry_id = ?", [$oldJE['id']]);
            foreach ($oldAccs as $oa) {
                $affectedJeAccounts[(int)$oa['account_id']] = true;
            }
            db_execute("DELETE FROM journal_entry_lines WHERE journal_entry_id = ?", [$oldJE['id']]);
            db_execute("DELETE FROM journal_entries WHERE id = ?", [$oldJE['id']]);
        }

        foreach (array_keys($affectedJeAccounts) as $accId) {
            recalculate_account_balance((int)$accId);
        }
        $newCustBal = recalculate_customer_balance($customerId);

        // 3. Delete return items and return header before recalculating invoice sums
        db_execute("DELETE FROM sales_return_items WHERE sales_return_id = ?", [$returnId]);
        db_execute("DELETE FROM sales_returns WHERE id = ?", [$returnId]);

        // 4. Recalculate linked Sales Invoice, Load Sheet, and Delivery Run Bills
        if ($invoiceId > 0) {
            $invFin = db_fetch_one("
                SELECT net_amount, paid_amount, COALESCE(settlement_discount, 0) as settlement_discount
                FROM sales_invoices
                WHERE id = ?
            ", [$invoiceId]);

            if ($invFin) {
                $sumReturns = round((float)db_fetch_val("
                    SELECT COALESCE(SUM(total_amount), 0)
                    FROM sales_returns
                    WHERE invoice_id = ? AND status = 'processed'
                ", [$invoiceId]), 2);

                $invNet  = round((float)$invFin['net_amount'], 2);
                $invPaid = round((float)$invFin['paid_amount'], 2);
                $invDisc = round((float)$invFin['settlement_discount'], 2);
                $newCreditAmt = max(0.0, round($invNet - $invPaid - $invDisc - $sumReturns, 2));
                $covered      = round($invPaid + $invDisc + $sumReturns, 2);
                $newPayStatus = ($newCreditAmt <= 0.009) ? 'paid' : ($covered > 0 ? 'partial' : 'unpaid');

                db_execute("
                    UPDATE sales_invoices
                    SET return_amount = ?, credit_amount = ?, payment_status = ?, updated_at = NOW()
                    WHERE id = ?
                ", [$sumReturns, $newCreditAmt, $newPayStatus, $invoiceId]);
            }

            $linkedLsId = (int)db_fetch_val("
                SELECT COALESCE(inv.load_sheet_id, lso.load_sheet_id)
                FROM sales_invoices inv
                LEFT JOIN load_sheet_orders lso ON inv.order_id = lso.order_id
                WHERE inv.id = ?
                LIMIT 1
            ", [$invoiceId]);

            if ($linkedLsId > 0) {
                foreach ($existingItems as $oi) {
                    $pInfo = db_fetch_one("SELECT carton_qty, pack_qty FROM products WHERE id = ?", [$oi['product_id']]);
                    $pPerC = max(1.0, (float)($pInfo['carton_qty'] ?? 1));
                    $pcPerP = max(1.0, (float)($pInfo['pack_qty'] ?? 1));
                    $pcsPerCtnTotal = $pPerC * $pcPerP;
                    $oldCtnEquiv = (float)$oi['carton_qty'] + ((float)$oi['pack_qty'] / $pPerC) + ((float)$oi['pcs_qty'] / $pcsPerCtnTotal);

                    db_execute("
                        UPDATE load_sheet_items
                        SET returned_qty = GREATEST(0, returned_qty - ?)
                        WHERE load_sheet_id = ? AND product_id = ?
                    ", [$oldCtnEquiv, $linkedLsId, $oi['product_id']]);
                }
            }

            if ($oldTotal > 0 && ($ret['status'] ?? '') === 'processed') {
                db_execute("
                    UPDATE delivery_run_bills
                    SET return_value = GREATEST(0, return_value - ?)
                    WHERE invoice_id = ?
                ", [$oldTotal, $invoiceId]);
            }
        }

        if (function_exists('log_audit')) {
            log_audit(
                'delete_return',
                'sales_returns',
                (string)$returnId,
                "Deleted sales return #{$ret['return_number']} ({$ret['customer_name']}, Amount: " . format_currency($oldTotal) . ") and reversed stock/ledger/invoice balances."
            );
        }

        if ($ownTx) {
            db()->commit();
        }

        return [
            'return_id'        => $returnId,
            'return_number'    => (string)$ret['return_number'],
            'customer_id'      => $customerId,
            'customer_name'    => (string)$ret['customer_name'],
            'reversed_amount'  => $oldTotal,
            'customer_balance' => $newCustBal,
        ];
    } catch (Exception $e) {
        if ($ownTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

/**
 * Parse and validate posted Vendor Return line arrays into normalized item structs.
 *
 * @return array ['items' => array, 'total_amount' => float, 'total_cartons' => float, 'total_pieces' => float]
 */
function parse_purchase_return_post_items(array $post, string $defaultCond = 'saleable', string $defaultReason = '', bool $freeLoosePieces = false): array {
    $itemProductIds = $post['item_product_id'] ?? [];
    $itemCartonQtys = $post['item_carton_qty'] ?? [];
    $itemPackQtys   = $post['item_pack_qty'] ?? [];
    $itemPcsQtys    = $post['item_pcs_qty'] ?? [];
    $itemUnits      = $post['item_unit'] ?? [];
    $itemRates      = $post['item_rate'] ?? [];
    $itemDiscounts  = $post['item_discount_percent'] ?? [];
    $itemConditions = $post['item_condition'] ?? [];
    $itemReasons    = $post['item_reason'] ?? [];

    $validItems   = [];
    $totalAmount  = 0.0;
    $totalCartons = 0.0;
    $totalPieces  = 0.0;

    foreach ($itemProductIds as $idx => $pid) {
        $prodId    = (int)$pid;
        $cartonQty = max(0.0, (float)($itemCartonQtys[$idx] ?? 0));
        $packQty   = max(0.0, (float)($itemPackQtys[$idx] ?? 0));
        $pcsQty    = max(0.0, (float)($itemPcsQtys[$idx] ?? 0));
        $unitCode  = strtolower(trim((string)($itemUnits[$idx] ?? 'ctn')));
        $rate      = max(0.0, (float)($itemRates[$idx] ?? 0));
        $discPct   = max(0.0, min(100.0, (float)($itemDiscounts[$idx] ?? 0)));
        $lineCond  = strtolower(trim((string)($itemConditions[$idx] ?? $defaultCond)));
        if (!in_array($lineCond, ['saleable', 'damaged', 'expired'], true)) {
            $lineCond = in_array($defaultCond, ['saleable', 'damaged', 'expired'], true) ? $defaultCond : 'saleable';
        }
        $lineReas  = trim(strip_tags((string)($itemReasons[$idx] ?? $defaultReason)));

        if ($prodId <= 0 || ($cartonQty <= 0 && $packQty <= 0 && $pcsQty <= 0)) {
            continue;
        }

        $prod = db_fetch_one("SELECT id, carton_qty, pack_qty FROM products WHERE id = ?", [$prodId]);
        if (!$prod) {
            continue;
        }

        $ratios = get_product_packaging_ratios($prod);
        $packsPerCtn = (float)$ratios['packs_per_ctn'];
        $pcsPerPack  = (float)$ratios['pcs_per_pack'];

        $basePieces = calculate_base_pieces($cartonQty, $packQty, $pcsQty, $packsPerCtn, $pcsPerPack);
        if ($basePieces <= 0) {
            continue;
        }

        $billablePcs        = $freeLoosePieces ? 0.0 : $pcsQty;
        $billableBasePieces = calculate_base_pieces($cartonQty, $packQty, $billablePcs, $packsPerCtn, $pcsPerPack);
        $billableCartons    = calculate_carton_equivalent($cartonQty, $packQty, $billablePcs, $packsPerCtn, $pcsPerPack);

        if ($unitCode === 'pcs') {
            $lineGross = $billableBasePieces * $rate;
            $unitId    = 4;
            $itemQty   = $billableBasePieces;
        } elseif ($unitCode === 'pack' || $unitCode === 'pck') {
            $packsEq   = $pcsPerPack > 0 ? ($billableBasePieces / $pcsPerPack) : 0.0;
            $lineGross = $packsEq * $rate;
            $unitId    = 3;
            $itemQty   = $packsEq;
        } else {
            $lineGross = $billableCartons * $rate;
            $unitId    = 1;
            $itemQty   = $billableCartons;
        }

        $lineDiscount = ($lineGross * $discPct) / 100.0;
        $lineNet      = max(0.0, round($lineGross - $lineDiscount, 2));

        $totalAmount  += $lineNet;
        $totalCartons += $cartonQty;
        $totalPieces  += $pcsQty;

        $validItems[] = [
            'product_id'       => $prodId,
            'unit_id'          => $unitId,
            'carton_qty'       => $cartonQty,
            'pack_qty'         => $packQty,
            'pcs_qty'          => $pcsQty,
            'quantity'         => $itemQty,
            'base_pieces'      => $basePieces,
            'rate'             => $rate,
            'discount_percent' => $discPct,
            'amount'           => $lineNet,
            'reason'           => $lineReas,
            'condition_type'   => $lineCond
        ];
    }

    return [
        'items'         => $validItems,
        'total_amount'  => round($totalAmount, 2),
        'total_cartons' => $totalCartons,
        'total_pieces'  => $totalPieces,
    ];
}

/**
 * Normalize a purchase return condition into a valid stock_movements.movement_type value.
 */
function resolve_purchase_return_movement_type(string $conditionType): string {
    $cond = strtolower(trim($conditionType));
    if ($cond === 'damaged') {
        return 'purchase_return_damaged';
    }
    if ($cond === 'expired') {
        return 'purchase_return_expired';
    }
    return 'purchase_return_saleable';
}

/**
 * Persist items and apply warehouse stock deduction + GL / supplier payable adjustment
 * for a processed Vendor (Purchase) Return voucher. Caller must hold an active transaction.
 *
 * Accounting Entry:
 *   Debit  ACC_PAYABLES (2010) [party_type='supplier'] : Reduces payable owed to vendor
 *   Credit ACC_INVENTORY (1030)                        : Reduces warehouse inventory asset
 */
function apply_purchase_return_items_and_accounting(
    int $returnId,
    string $returnNumber,
    string $returnDate,
    int $supplierId,
    int $warehouseId,
    string $headerCondition,
    float $totalAmount,
    string $status,
    array $validItems
): void {
    $stmtItem = db()->prepare("
        INSERT INTO purchase_return_items (
            purchase_return_id, product_id, unit_id, carton_qty, pack_qty, pcs_qty,
            quantity, rate, discount_percent, amount, condition_type, reason, created_at
        ) VALUES (
            ?, ?, ?, ?, ?, ?,
            ?, ?, ?, ?, ?, ?, NOW()
        )
    ");

    foreach ($validItems as $vi) {
        $stmtItem->execute([
            $returnId,
            (int)$vi['product_id'],
            (int)$vi['unit_id'],
            (float)$vi['carton_qty'],
            (float)$vi['pack_qty'],
            (float)$vi['pcs_qty'],
            (float)$vi['quantity'],
            (float)$vi['rate'],
            (float)($vi['discount_percent'] ?? 0),
            (float)$vi['amount'],
            (string)($vi['condition_type'] ?? $headerCondition),
            (string)($vi['reason'] ?? '')
        ]);

        if ($status !== 'processed') {
            continue;
        }

        $lineCond = strtolower(trim((string)($vi['condition_type'] ?? $headerCondition)));
        if (!in_array($lineCond, ['saleable', 'damaged', 'expired'], true)) {
            $lineCond = 'saleable';
        }
        $retQty = (float)$vi['base_pieces'];
        $retAmt = (float)$vi['amount'];
        $pieceCost = ($retQty > 0 && $retAmt > 0) ? round($retAmt / $retQty, 6) : 0.0;

        if ($retQty > 0 && function_exists('record_stock_movement')) {
            record_stock_movement([
                'product_id'     => (int)$vi['product_id'],
                'warehouse_id'   => $warehouseId,
                'movement_type'  => resolve_purchase_return_movement_type($lineCond),
                'reference_type' => 'purchase_return',
                'reference_id'   => $returnId,
                'qty_in'         => 0,
                'qty_out'        => $retQty,
                'unit_cost'      => $pieceCost,
                'total_cost'     => $retAmt,
                'remarks'        => "Vendor return #{$returnNumber} ({$lineCond})",
                'condition_type' => $lineCond
            ]);
        }
    }

    if ($status === 'processed' && $totalAmount > 0.009) {
        update_supplier_balance($supplierId, $totalAmount, 'decrease');

        post_journal_entry([
            'entry_date'     => $returnDate,
            'reference_type' => 'purchase_return',
            'reference_id'   => $returnId,
            'narration'      => "Vendor Return #{$returnNumber} ({$headerCondition})"
        ], [
            [
                'account_id'  => ACC_PAYABLES,
                'debit'       => $totalAmount,
                'credit'      => 0.00,
                'party_type'  => 'supplier',
                'party_id'    => $supplierId,
                'description' => "Debit note for goods returned to supplier #{$returnNumber}"
            ],
            [
                'account_id'  => ACC_INVENTORY,
                'debit'       => 0.00,
                'credit'      => $totalAmount,
                'description' => "Inventory returned to vendor #{$returnNumber}"
            ]
        ]);

        recalculate_supplier_balance($supplierId);
    }
}

/**
 * Reverse all warehouse stock movements, GL journal entries, and supplier balance impacts
 * created by a Vendor (Purchase) Return. Caller must hold an active transaction.
 *
 * @return array ['supplier_id' => int, 'new_supplier_balance' => float, 'affected_suppliers' => int[]]
 */
function reverse_purchase_return_effects(int $returnId, int $fallbackWarehouseId = 1): array {
    $ret = db_fetch_one("SELECT * FROM purchase_returns WHERE id = ? FOR UPDATE", [$returnId]);
    if (!$ret) {
        throw new Exception('Vendor return voucher not found.');
    }

    $supplierId  = (int)$ret['supplier_id'];
    $warehouseId = !empty($ret['warehouse_id']) ? (int)$ret['warehouse_id'] : $fallbackWarehouseId;
    $existingItems = db_fetch_all("SELECT product_id FROM purchase_return_items WHERE purchase_return_id = ?", [$returnId]);

    // 1. Collect affected (product_id, warehouse_id) pairs and remove stock_movements
    $affectedStock = [];
    $movPairs = db_fetch_all("
        SELECT DISTINCT product_id, warehouse_id
        FROM stock_movements
        WHERE reference_type = 'purchase_return' AND reference_id = ?
    ", [$returnId]);
    foreach ($movPairs as $mp) {
        $affectedStock[(int)$mp['product_id'] . ':' . (int)$mp['warehouse_id']] = [
            'product_id'   => (int)$mp['product_id'],
            'warehouse_id' => (int)$mp['warehouse_id']
        ];
    }
    foreach ($existingItems as $ei) {
        $key = (int)$ei['product_id'] . ':' . $warehouseId;
        if (!isset($affectedStock[$key])) {
            $affectedStock[$key] = ['product_id' => (int)$ei['product_id'], 'warehouse_id' => $warehouseId];
        }
    }

    db_execute("DELETE FROM stock_movements WHERE reference_type = 'purchase_return' AND reference_id = ?", [$returnId]);

    if (function_exists('recalculate_stock_balance')) {
        foreach ($affectedStock as $stPair) {
            recalculate_stock_balance($stPair['product_id'], $stPair['warehouse_id']);
            db_execute("
                UPDATE stock_balances
                SET total_value = total_qty * avg_unit_cost, last_updated_at = NOW()
                WHERE product_id = ? AND warehouse_id = ?
            ", [$stPair['product_id'], $stPair['warehouse_id']]);
        }
    }

    // 2. Delete linked GL Journal Entries and resync affected accounts + suppliers
    $affectedJeAccounts = [ACC_PAYABLES => true, ACC_INVENTORY => true];
    $affectedSuppliers  = [$supplierId => true];

    $oldJEs = db_fetch_all("
        SELECT id FROM journal_entries
        WHERE reference_type = 'purchase_return' AND reference_id = ?
    ", [$returnId]);

    foreach ($oldJEs as $oldJE) {
        $oldLines = db_fetch_all("SELECT account_id, party_type, party_id FROM journal_entry_lines WHERE journal_entry_id = ?", [$oldJE['id']]);
        foreach ($oldLines as $ol) {
            $affectedJeAccounts[(int)$ol['account_id']] = true;
            if (($ol['party_type'] ?? '') === 'supplier' && !empty($ol['party_id'])) {
                $affectedSuppliers[(int)$ol['party_id']] = true;
            }
        }
        db_execute("DELETE FROM journal_entry_lines WHERE journal_entry_id = ?", [$oldJE['id']]);
        db_execute("DELETE FROM journal_entries WHERE id = ?", [$oldJE['id']]);
    }

    foreach (array_keys($affectedJeAccounts) as $accId) {
        recalculate_account_balance((int)$accId);
    }

    $newSuppBal = 0.0;
    foreach (array_keys($affectedSuppliers) as $sid) {
        $bal = recalculate_supplier_balance((int)$sid);
        if ((int)$sid === $supplierId) {
            $newSuppBal = $bal;
        }
    }

    return [
        'supplier_id'          => $supplierId,
        'new_supplier_balance' => $newSuppBal,
        'affected_suppliers'   => array_keys($affectedSuppliers),
    ];
}

/**
 * Safely delete a Vendor (Purchase) Return voucher atomically while reversing:
 *   1. Physical stock_movements & stock_balances (saleable / damaged / expired buckets)
 *   2. General Ledger journal entry & chart-of-accounts balances (2010 AP & 1030 Inventory)
 *   3. Supplier payable balance & Khata history
 */
function delete_purchase_return_safely(int $returnId, int $userId = 0): array {
    if ($returnId <= 0) {
        throw new Exception('Invalid vendor return voucher ID.');
    }

    $ownTx = !db()->inTransaction();
    if ($ownTx) {
        db()->beginTransaction();
    }

    try {
        $ret = db_fetch_one("
            SELECT pr.*, s.supplier_name
            FROM purchase_returns pr
            JOIN suppliers s ON pr.supplier_id = s.id
            WHERE pr.id = ?
            FOR UPDATE
        ", [$returnId]);

        if (!$ret) {
            throw new Exception('Vendor return voucher not found.');
        }

        $oldTotal = round((float)$ret['total_amount'], 2);
        $rev = reverse_purchase_return_effects($returnId, (int)($ret['warehouse_id'] ?? 1));

        db_execute("DELETE FROM purchase_return_items WHERE purchase_return_id = ?", [$returnId]);
        db_execute("DELETE FROM purchase_returns WHERE id = ?", [$returnId]);

        if (function_exists('log_audit')) {
            log_audit(
                'delete_purchase_return',
                'purchase_returns',
                (string)$returnId,
                "Deleted vendor return #{$ret['return_number']} ({$ret['supplier_name']}, Amount: " . format_currency($oldTotal) . ") and reversed stock/GL/supplier payable."
            );
        }

        if ($ownTx) {
            db()->commit();
        }

        return [
            'return_id'        => $returnId,
            'return_number'    => (string)$ret['return_number'],
            'supplier_id'      => $rev['supplier_id'],
            'supplier_name'    => (string)$ret['supplier_name'],
            'reversed_amount'  => $oldTotal,
            'supplier_balance' => $rev['new_supplier_balance'],
        ];
    } catch (Exception $e) {
        if ($ownTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

/**
 * Determine whether a journal entry header represents an editable pure manual JV.
 *
 * System-generated JVs and manual_journal entries tied to an external reference_id
 * (e.g. stock adjustments) remain read-only so subledgers and stock never desync.
 */
function is_manual_journal_editable(?array $entry): bool {
    return $entry !== null
        && ($entry['reference_type'] ?? '') === 'manual_journal'
        && empty($entry['reference_id']);
}

/**
 * Recalculate GL account and party subledger balances across all given journal lines.
 *
 * @param array $lines
 * @param array $extraAccountIds
 * @param array $extraCustomerIds
 * @param array $extraSupplierIds
 * @param array $extraPartnerIds
 * @return void
 */
function sync_journal_parties_and_accounts(
    array $lines,
    array $extraAccountIds = [],
    array $extraCustomerIds = [],
    array $extraSupplierIds = [],
    array $extraPartnerIds = []
): void {
    $accountIds = [];
    $customerIds = [];
    $supplierIds = [];
    $partnerIds = [];

    $collectId = static function (array &$bucket, $rawId): void {
        $id = (int)$rawId;
        if ($id > 0) {
            $bucket[$id] = $id;
        }
    };

    foreach ($extraAccountIds as $aid) {
        $collectId($accountIds, $aid);
    }
    foreach ($extraCustomerIds as $cid) {
        $collectId($customerIds, $cid);
    }
    foreach ($extraSupplierIds as $sid) {
        $collectId($supplierIds, $sid);
    }
    foreach ($extraPartnerIds as $pid) {
        $collectId($partnerIds, $pid);
    }

    foreach ($lines as $line) {
        $collectId($accountIds, $line['account_id'] ?? 0);
        $partyType = $line['party_type'] ?? null;
        $partyId = (int)($line['party_id'] ?? 0);
        if ($partyId <= 0 || !$partyType) {
            continue;
        }
        if ($partyType === 'customer') {
            $customerIds[$partyId] = $partyId;
        } elseif ($partyType === 'supplier') {
            $supplierIds[$partyId] = $partyId;
        } elseif ($partyType === 'partner') {
            $partnerIds[$partyId] = $partyId;
        }
    }

    foreach ($accountIds as $aid) {
        recalculate_account_balance($aid);
    }
    foreach ($customerIds as $cid) {
        recalculate_customer_balance($cid);
    }
    foreach ($supplierIds as $sid) {
        recalculate_supplier_balance($sid);
    }
    if (!empty($partnerIds) && function_exists('recalculate_partner_balance')) {
        foreach ($partnerIds as $pid) {
            recalculate_partner_balance($pid);
        }
    }
}

/**
 * Parse and validate submitted manual JV line arrays from create/edit forms.
 *
 * @return array{validLines: array, totalDebit: float, totalCredit: float, errors: array}
 */
function parse_manual_journal_post_lines(
    array $accounts,
    array $debits,
    array $credits,
    array $descs,
    array $parties,
    string $fallbackNarration
): array {
    $validLines = [];
    $errors = [];
    $sumDebit = 0.0;
    $sumCredit = 0.0;
    $allowedPartyTypes = ['customer', 'supplier', 'salesman', 'partner'];

    foreach ($accounts as $idx => $accIdRaw) {
        $accId = (int)$accIdRaw;
        $d = round((float)($debits[$idx] ?? 0), 2);
        $c = round((float)($credits[$idx] ?? 0), 2);
        $desc = trim((string)($descs[$idx] ?? ''));
        $partyRaw = trim((string)($parties[$idx] ?? ''));

        if ($accId <= 0 && $d <= 0 && $c <= 0) {
            continue;
        }
        if ($accId <= 0) {
            $errors[] = "Line " . ($idx + 1) . ": Please select an account for the entered amount.";
            continue;
        }
        if ($d < 0 || $c < 0) {
            $errors[] = "Line " . ($idx + 1) . ": Debit and Credit amounts cannot be negative.";
            continue;
        }
        if ($d > 0 && $c > 0) {
            $errors[] = "Line " . ($idx + 1) . ": Enter either Debit or Credit on a single line, not both.";
            continue;
        }
        if ($d <= 0 && $c <= 0) {
            continue;
        }

        $partyType = null;
        $partyId = null;
        if ($partyRaw !== '') {
            $parts = explode(':', $partyRaw, 2);
            if (count($parts) === 2 && in_array($parts[0], $allowedPartyTypes, true) && (int)$parts[1] > 0) {
                $partyType = $parts[0];
                $partyId = (int)$parts[1];
            } else {
                $errors[] = "Line " . ($idx + 1) . ": Invalid party reference.";
                continue;
            }
        }

        $validLines[] = [
            'account_id'  => $accId,
            'debit'       => $d,
            'credit'      => $c,
            'description' => $desc !== '' ? $desc : $fallbackNarration,
            'party_type'  => $partyType,
            'party_id'    => $partyId,
        ];

        $sumDebit += $d;
        $sumCredit += $c;
    }

    if (count($validLines) < 2) {
        $errors[] = "A journal entry must contain at least two valid lines with debit/credit entries.";
    } elseif ($sumDebit <= 0 || abs($sumDebit - $sumCredit) > 0.009) {
        $errors[] = "Unbalanced voucher: Total Debits (" . format_currency($sumDebit) . ") does not equal Total Credits (" . format_currency($sumCredit) . "). Difference: " . format_currency(abs($sumDebit - $sumCredit));
    }

    return [
        'validLines'  => $validLines,
        'totalDebit'  => round($sumDebit, 2),
        'totalCredit' => round($sumCredit, 2),
        'errors'      => $errors,
    ];
}

/**
 * Update a pure manual Journal Voucher atomically and recalculate all old + new
 * GL account and customer/supplier/partner balances so double-entry integrity never breaks.
 *
 * @param int $journalId
 * @param array $header ['entry_date' => string, 'narration' => string]
 * @param array $lines
 * @return array
 * @throws Exception
 */
function update_manual_journal_entry(int $journalId, array $header, array $lines): array {
    $entryDate = trim((string)($header['entry_date'] ?? ''));
    $narration = trim((string)($header['narration'] ?? ''));

    $dt = DateTime::createFromFormat('Y-m-d', $entryDate);
    if (!$dt || $dt->format('Y-m-d') !== $entryDate) {
        throw new InvalidArgumentException("Valid voucher date (YYYY-MM-DD) is required.");
    }
    if ($narration === '') {
        throw new InvalidArgumentException("Voucher narration / explanation is required.");
    }
    if (count($lines) < 2) {
        throw new InvalidArgumentException("Journal entry must have at least two line items.");
    }

    $totalDebit = 0.0;
    $totalCredit = 0.0;
    $normalizedLines = [];
    $allowedPartyTypes = ['customer', 'supplier', 'salesman', 'partner'];

    foreach ($lines as $idx => $line) {
        $accId = (int)($line['account_id'] ?? 0);
        $debit = round((float)($line['debit'] ?? 0), 2);
        $credit = round((float)($line['credit'] ?? 0), 2);
        $desc = trim((string)($line['description'] ?? ''));
        $partyType = $line['party_type'] ?? null;
        $partyId = !empty($line['party_id']) ? (int)$line['party_id'] : null;

        if ($accId <= 0) {
            throw new InvalidArgumentException("Line " . ($idx + 1) . ": Account is required.");
        }
        if ($debit < 0 || $credit < 0) {
            throw new InvalidArgumentException("Line " . ($idx + 1) . ": Debit and Credit amounts must be non-negative.");
        }
        if ($debit > 0 && $credit > 0) {
            throw new InvalidArgumentException("Line " . ($idx + 1) . ": A line cannot have both Debit and Credit amounts.");
        }
        if ($debit <= 0 && $credit <= 0) {
            throw new InvalidArgumentException("Line " . ($idx + 1) . ": Line must have either a positive Debit or Credit amount.");
        }
        if ($partyType !== null && $partyType !== '' && !in_array($partyType, $allowedPartyTypes, true)) {
            throw new InvalidArgumentException("Line " . ($idx + 1) . ": Unsupported party type.");
        }
        if (empty($partyType) || !$partyId) {
            $partyType = null;
            $partyId = null;
        }

        $accExists = (bool)db_fetch_val("SELECT id FROM accounts WHERE id = ?", [$accId]);
        if (!$accExists) {
            throw new InvalidArgumentException("Line " . ($idx + 1) . ": Selected account does not exist.");
        }

        $normalizedLines[] = [
            'account_id'  => $accId,
            'debit'       => $debit,
            'credit'      => $credit,
            'description' => $desc !== '' ? $desc : $narration,
            'party_type'  => $partyType,
            'party_id'    => $partyId,
        ];

        $totalDebit += $debit;
        $totalCredit += $credit;
    }

    $totalDebit = round($totalDebit, 2);
    $totalCredit = round($totalCredit, 2);
    if ($totalDebit <= 0 || abs($totalDebit - $totalCredit) > 0.009) {
        throw new Exception("Unbalanced Journal Entry: Total Debit (" . format_currency($totalDebit) . ") does not equal Total Credit (" . format_currency($totalCredit) . ").");
    }

    $ownTx = !db()->inTransaction();
    if ($ownTx) {
        db()->beginTransaction();
    }

    try {
        $existingStmt = db()->prepare("SELECT * FROM journal_entries WHERE id = ? FOR UPDATE");
        $existingStmt->execute([$journalId]);
        $existing = $existingStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        if (!$existing) {
            throw new Exception("Journal Voucher not found.");
        }
        if (!is_manual_journal_editable($existing)) {
            throw new Exception("Only standalone Manual Journal Vouchers (without external system references) can be edited directly.");
        }

        $oldLines = db_fetch_all("
            SELECT account_id, party_type, party_id
            FROM journal_entry_lines
            WHERE journal_entry_id = ?
        ", [$journalId]);

        $extraAccountIds = [];
        $extraCustomerIds = [];
        $extraSupplierIds = [];
        $extraPartnerIds = [];
        foreach ($oldLines as $ol) {
            $extraAccountIds[] = (int)$ol['account_id'];
            $pId = (int)($ol['party_id'] ?? 0);
            if ($pId > 0) {
                if (($ol['party_type'] ?? '') === 'customer') {
                    $extraCustomerIds[] = $pId;
                } elseif (($ol['party_type'] ?? '') === 'supplier') {
                    $extraSupplierIds[] = $pId;
                } elseif (($ol['party_type'] ?? '') === 'partner') {
                    $extraPartnerIds[] = $pId;
                }
            }
        }

        db()->prepare("
            UPDATE journal_entries
            SET entry_date = ?, total_debit = ?, total_credit = ?, narration = ?
            WHERE id = ?
        ")->execute([$entryDate, $totalDebit, $totalCredit, $narration, $journalId]);

        db()->prepare("DELETE FROM journal_entry_lines WHERE journal_entry_id = ?")
            ->execute([$journalId]);

        $stmtLine = db()->prepare("
            INSERT INTO journal_entry_lines (
                journal_entry_id, account_id, debit, credit, description, party_type, party_id, created_at
            ) VALUES (
                ?, ?, ?, ?, ?, ?, ?, NOW()
            )
        ");

        foreach ($normalizedLines as $nl) {
            $stmtLine->execute([
                $journalId,
                $nl['account_id'],
                $nl['debit'],
                $nl['credit'],
                $nl['description'],
                $nl['party_type'],
                $nl['party_id'],
            ]);
        }

        sync_journal_parties_and_accounts(
            $normalizedLines,
            $extraAccountIds,
            $extraCustomerIds,
            $extraSupplierIds,
            $extraPartnerIds
        );

        if (function_exists('log_audit')) {
            log_audit(
                'update_manual_journal',
                'journal_entries',
                (string)$journalId,
                "Updated manual JV #{$existing['entry_number']} (Date: {$entryDate}, Amount: " . format_currency($totalDebit) . ") and resynced affected GL & party balances."
            );
        }

        if ($ownTx) {
            db()->commit();
        }

        return [
            'journal_id'   => $journalId,
            'entry_number' => (string)$existing['entry_number'],
            'entry_date'   => $entryDate,
            'total_debit'  => $totalDebit,
            'total_credit' => $totalCredit,
        ];
    } catch (Exception $e) {
        if ($ownTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

/**
 * Idempotently ensure `sales_invoices.edit_count` column exists so direct bill edit limits
 * work without manual SQL intervention.
 */
function ensure_sales_invoices_edit_count_column(): void {
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $col = db_fetch_all("SHOW COLUMNS FROM `sales_invoices` LIKE 'edit_count'");
        if (empty($col)) {
            db()->exec("ALTER TABLE `sales_invoices` ADD COLUMN `edit_count` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `updated_at`");
        }
    } catch (\Throwable $e) {
        // Ignore if permissions prevent DDL; fallback checks treat missing column as 0
    }
}

/**
 * Idempotently ensure discount columns exist on `settlements` and `settlement_items`.
 */
function ensure_settlement_discount_columns(): void {
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $colSt = db_fetch_all("SHOW COLUMNS FROM `settlements` LIKE 'total_discount_allowed'");
        if (empty($colSt)) {
            db()->exec("ALTER TABLE `settlements` ADD COLUMN `total_discount_allowed` DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER `total_returns_amount`");
        }
        $colSi = db_fetch_all("SHOW COLUMNS FROM `settlement_items` LIKE 'discount_amount'");
        if (empty($colSi)) {
            db()->exec("ALTER TABLE `settlement_items` ADD COLUMN `discount_amount` DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER `return_amount`");
        }
    } catch (\Throwable $e) {
        // Ignore if permissions prevent DDL
    }
}

/**
 * Idempotently ensure `discount_amount` column exists on `sales_return_items`.
 */
function ensure_sales_return_discount_amount_column(): void {
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $col = db_fetch_all("SHOW COLUMNS FROM `sales_return_items` LIKE 'discount_amount'");
        if (empty($col)) {
            db()->exec("ALTER TABLE `sales_return_items` ADD COLUMN `discount_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `discount_percent`");
        }
    } catch (\Throwable $e) {
        // Ignore if permissions prevent DDL
    }
}

/**
 * Evaluate whether a sales invoice is currently editable and return a structured lock status.
 *
 * Rules:
 * 1. Cancelled or settled invoices cannot be edited.
 * 2. Invoices included in an active (non-cancelled) Credit Sheet (`delivery_runs`) directly OR via
 *    their Load Form (`load_sheet_id`) cannot be edited while in route.
 * 3. Direct sales invoices created without order booking (`order_id IS NULL`) can only be edited 2 times.
 *
 * @return array{editable: bool, reason: string, lock_code: string}
 */
/**
 * Find active (non-cancelled) Credit Sheet run number linked directly or via load sheet / order.
 */
function find_invoice_active_credit_sheet_run(array $invoice): string {
    $invId       = (int)($invoice['id'] ?? 0);
    $loadSheetId = !empty($invoice['load_sheet_id']) ? (int)$invoice['load_sheet_id'] : 0;
    $orderId     = !empty($invoice['order_id']) ? (int)$invoice['order_id'] : 0;

    if ($invId > 0) {
        $runNumber = (string)db_fetch_val("
            SELECT dr.run_number
            FROM delivery_run_bills drb
            JOIN delivery_runs dr ON dr.id = drb.delivery_run_id
            WHERE drb.invoice_id = ? AND dr.status != 'cancelled'
              AND COALESCE(dr.route_notes, '') != 'Direct Settlement Credit Sheet'
            ORDER BY dr.id DESC LIMIT 1
        ", [$invId]);
        if ($runNumber !== '') {
            return $runNumber;
        }
    }

    if ($loadSheetId > 0) {
        $runNumber = (string)db_fetch_val("
            SELECT dr.run_number
            FROM delivery_runs dr
            WHERE dr.load_sheet_id = ? AND dr.status != 'cancelled'
              AND COALESCE(dr.route_notes, '') != 'Direct Settlement Credit Sheet'
            ORDER BY dr.id DESC LIMIT 1
        ", [$loadSheetId]);
        if ($runNumber !== '') {
            return $runNumber;
        }
    }

    if ($orderId > 0) {
        $runNumber = (string)db_fetch_val("
            SELECT dr.run_number
            FROM delivery_runs dr
            JOIN load_sheet_orders lso ON lso.load_sheet_id = dr.load_sheet_id
            WHERE lso.order_id = ? AND dr.status != 'cancelled'
            ORDER BY dr.id DESC LIMIT 1
        ", [$orderId]);
        if ($runNumber !== '') {
            return $runNumber;
        }
    }

    return '';
}

function get_invoice_edit_lock_status(array $invoice, ?int $settledItemCount = null, ?bool $hasActiveCreditSheet = null): array {
    if (($invoice['status'] ?? '') === 'cancelled') {
        return [
            'editable'  => false,
            'reason'    => 'Cancelled invoices cannot be edited.',
            'lock_code' => 'cancelled',
        ];
    }

    if (is_invoice_settled($invoice, $settledItemCount)) {
        return [
            'editable'  => false,
            'reason'    => 'Settled invoices cannot be edited.',
            'lock_code' => 'settled',
        ];
    }

    $inCreditSheet = false;
    $runNumber = '';

    if ($hasActiveCreditSheet !== null) {
        $inCreditSheet = $hasActiveCreditSheet;
    } else {
        $runNumber = find_invoice_active_credit_sheet_run($invoice);
        $inCreditSheet = ($runNumber !== '');
    }

    if ($inCreditSheet) {
        $suffix = $runNumber !== '' ? " (#{$runNumber})" : '';
        return [
            'editable'  => false,
            'reason'    => "This invoice is in route on Credit Sheet{$suffix} and cannot be edited until the Credit Sheet is removed.",
            'lock_code' => 'in_route_credit_sheet',
        ];
    }

    $isDirectInvoice = empty($invoice['order_id']);
    $editCount = (int)($invoice['edit_count'] ?? 0);
    if ($isDirectInvoice && $editCount >= 2) {
        return [
            'editable'  => false,
            'reason'    => 'Direct sales invoices (without order booking) can only be edited up to 2 times.',
            'lock_code' => 'direct_edit_limit',
        ];
    }

    return [
        'editable'  => true,
        'reason'    => '',
        'lock_code' => '',
    ];
}

/**
 * Determine whether a settled invoice can be safely reopened to finalized for editing.
 * Reopenable only when settled via Direct Credit Settlement without Route Settlement,
 * active Credit Sheet, cash/payment receipts, or sales returns.
 */
function get_invoice_reopen_status(
    array $invoice,
    ?int $settledItemCount = null,
    ?bool $hasActiveCreditSheet = null,
    ?int $salesReturnCount = null,
    bool $skipExtraQueries = false
): array {
    $status = (string)($invoice['status'] ?? '');
    if ($status === 'cancelled') {
        return ['reopenable' => false, 'reason' => 'Cancelled invoices cannot be reopened.'];
    }
    if (!is_invoice_settled($invoice, $settledItemCount)) {
        return ['reopenable' => false, 'reason' => 'Invoice is not currently settled.'];
    }

    $invId = (int)($invoice['id'] ?? 0);
    $paidAmt = round((float)($invoice['paid_amount'] ?? 0), 2);
    $retAmt  = round((float)($invoice['return_amount'] ?? 0), 2);
    $discAmt = round((float)($invoice['settlement_discount'] ?? 0), 2);

    if ($paidAmt > 0.009 || $discAmt > 0.009) {
        return ['reopenable' => false, 'reason' => 'Cash payment or settlement discount has been recorded on this invoice. Reverse the receipt first.'];
    }
    if ($retAmt > 0.009) {
        return ['reopenable' => false, 'reason' => 'Sales return amount is recorded on this invoice. Reverse the return voucher first.'];
    }

    if ($settledItemCount === null && $invId > 0 && !$skipExtraQueries) {
        $settledItemCount = (int)db_fetch_val("
            SELECT COUNT(*)
            FROM settlement_items si
            JOIN settlements st ON st.id = si.settlement_id
            WHERE si.invoice_id = ? AND COALESCE(st.remarks, '') NOT LIKE 'Direct Settlement%'
        ", [$invId]);
    }
    if ((int)($settledItemCount ?? 0) > 0) {
        return ['reopenable' => false, 'reason' => 'Bill was settled via Route Settlement. Edit or reverse the Route Settlement instead.'];
    }

    if ($hasActiveCreditSheet === null && $invId > 0 && !$skipExtraQueries) {
        $hasActiveCreditSheet = (find_invoice_active_credit_sheet_run($invoice) !== '');
    }
    if (!empty($hasActiveCreditSheet)) {
        return ['reopenable' => false, 'reason' => 'Bill is attached to an active Credit Sheet and cannot be reopened.'];
    }

    if ($salesReturnCount === null && $invId > 0 && !$skipExtraQueries) {
        $salesReturnCount = (int)db_fetch_val("SELECT COUNT(*) FROM sales_returns WHERE invoice_id = ? AND status != 'cancelled'", [$invId]);
    }
    if ((int)($salesReturnCount ?? 0) > 0) {
        return ['reopenable' => false, 'reason' => 'Non-cancelled sales return voucher(s) exist for this bill.'];
    }

    if (!$skipExtraQueries && !empty($invoice['invoice_number'])) {
        $cpCount = (int)db_fetch_val("SELECT COUNT(*) FROM customer_payments WHERE reference_no = ?", [(string)$invoice['invoice_number']]);
        if ($cpCount > 0) {
            return ['reopenable' => false, 'reason' => 'Customer payment receipt(s) reference this invoice number.'];
        }
    }

    if (empty($invoice['order_id']) && (int)($invoice['edit_count'] ?? 0) >= 2) {
        return ['reopenable' => false, 'reason' => 'Direct sales invoices (without order booking) have reached the maximum 2 edits limit.'];
    }

    return ['reopenable' => true, 'reason' => ''];
}

/**
 * Safely reopen a direct-settled credit invoice back to finalized status so it can be edited.
 * - For Load-Sheet invoices: deletes Direct Settlement Sales Realization JE, resets credit_amount to 0, reopens returned_closed load sheet to issued.
 * - For Direct invoices (load_sheet_id IS NULL): keeps creation Sales/AR JE intact and keeps credit_amount = net_amount for edit delta sync.
 *
 * @throws Exception on validation or database error
 */
function reopen_settled_invoice(int $invoiceId, int $userId, string $reason = ''): array {
    if ($invoiceId <= 0) {
        throw new Exception('Invalid invoice ID.');
    }

    $startedTx = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $startedTx = true;
    }

    try {
        $stmt = db()->prepare("SELECT * FROM sales_invoices WHERE id = ? FOR UPDATE");
        $stmt->execute([$invoiceId]);
        $inv = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$inv) {
            throw new Exception('Invoice not found.');
        }

        $reopenSt = get_invoice_reopen_status($inv);
        if (!$reopenSt['reopenable']) {
            throw new Exception($reopenSt['reason']);
        }

        $customerId = (int)$inv['customer_id'];
        $hasLoadSheet = !empty($inv['load_sheet_id']);
        $deletedJeCount = 0;

        if ($hasLoadSheet) {
            // Direct Settlement on a Load-Sheet invoice posted Sales Realization JE at settlement time; delete it safely
            $invNumPattern = "%#{$inv['invoice_number']}%";
            $jes = db_fetch_all("
                SELECT id FROM journal_entries
                WHERE reference_id = ?
                  AND (
                      reference_type IN ('invoice', 'sales_invoice')
                      OR ((reference_type = '' OR reference_type IS NULL) AND narration LIKE ?)
                  )
            ", [$invoiceId, $invNumPattern]);

            $affectedAccs = [];
            foreach ($jes as $jeRow) {
                $jeLines = db_fetch_all("SELECT DISTINCT account_id FROM journal_entry_lines WHERE journal_entry_id = ?", [(int)$jeRow['id']]);
                foreach ($jeLines as $lr) {
                    $affectedAccs[(int)$lr['account_id']] = true;
                }
                db()->prepare("DELETE FROM journal_entries WHERE id = ?")->execute([(int)$jeRow['id']]);
                $deletedJeCount++;
            }

            foreach (array_keys($affectedAccs) as $accId) {
                recalculate_account_balance((int)$accId);
            }

            // Reset invoice to unsettled finalized state (matching load-sheet generated bills)
            db()->prepare("
                UPDATE sales_invoices
                SET status = 'finalized',
                    reconciliation_status = 'pending',
                    payment_status = 'unpaid',
                    paid_amount = 0.00,
                    credit_amount = 0.00,
                    return_amount = 0.00,
                    settlement_discount = 0.00,
                    updated_at = NOW()
                WHERE id = ?
            ")->execute([$invoiceId]);

            // Reopen load sheet if it was closed upon direct settlement
            db()->prepare("
                UPDATE load_sheets
                SET status = 'issued', updated_at = NOW()
                WHERE id = ? AND status = 'returned_closed'
            ")->execute([(int)$inv['load_sheet_id']]);
        } else {
            // Direct bill (no load sheet) retains its original Sales/AR JE created at billing time
            $netAmt = round((float)$inv['net_amount'], 2);
            db()->prepare("
                UPDATE sales_invoices
                SET status = 'finalized',
                    reconciliation_status = 'pending',
                    payment_status = 'unpaid',
                    paid_amount = 0.00,
                    credit_amount = ?,
                    return_amount = 0.00,
                    settlement_discount = 0.00,
                    updated_at = NOW()
                WHERE id = ?
            ")->execute([$netAmt, $invoiceId]);
        }

        if ($customerId > 0) {
            recalculate_customer_balance($customerId);
        }

        // Remove any auto-synced Direct Settlement / Direct Credit Sheet line for this reopened invoice
        $directSetItems = db_fetch_all("
            SELECT si.id, si.settlement_id
            FROM settlement_items si
            JOIN settlements st ON st.id = si.settlement_id
            WHERE si.invoice_id = ? AND st.remarks LIKE 'Direct Settlement%'
        ", [$invoiceId]);
        foreach ($directSetItems as $dsi) {
            $dStId = (int)$dsi['settlement_id'];
            db()->prepare("DELETE FROM settlement_items WHERE id = ?")->execute([(int)$dsi['id']]);
            $remItems = db_fetch_one("
                SELECT COUNT(*) AS cnt,
                       COALESCE(SUM(bill_amount), 0) AS inv_amt,
                       COALESCE(SUM(cash_amount), 0) AS cash_amt,
                       COALESCE(SUM(credit_amount), 0) AS credit_amt,
                       COALESCE(SUM(return_amount), 0) AS ret_amt,
                       COALESCE(SUM(discount_amount), 0) AS disc_amt,
                       COALESCE(SUM(difference_amount), 0) AS diff_amt
                FROM settlement_items
                WHERE settlement_id = ?
            ", [$dStId]);
            if ((int)($remItems['cnt'] ?? 0) === 0) {
                db()->prepare("DELETE FROM settlements WHERE id = ?")->execute([$dStId]);
            } else {
                db()->prepare("
                    UPDATE settlements
                    SET total_invoices_amount = ?, total_cash_received = ?, total_credit_given = ?,
                        total_returns_amount = ?, total_discount_allowed = ?, difference_amount = ?, updated_at = NOW()
                    WHERE id = ?
                ")->execute([
                    round((float)$remItems['inv_amt'], 2), round((float)$remItems['cash_amt'], 2),
                    round((float)$remItems['credit_amt'], 2), round((float)$remItems['ret_amt'], 2),
                    round((float)$remItems['disc_amt'], 2), round((float)$remItems['diff_amt'], 2),
                    $dStId
                ]);
            }
        }

        $directRunBills = db_fetch_all("
            SELECT drb.id, drb.delivery_run_id
            FROM delivery_run_bills drb
            JOIN delivery_runs dr ON dr.id = drb.delivery_run_id
            WHERE drb.invoice_id = ? AND dr.route_notes = 'Direct Settlement Credit Sheet'
        ", [$invoiceId]);
        foreach ($directRunBills as $drbRow) {
            $dRunId = (int)$drbRow['delivery_run_id'];
            db()->prepare("DELETE FROM delivery_run_bills WHERE id = ?")->execute([(int)$drbRow['id']]);
            $remRun = db_fetch_one("SELECT COUNT(*) AS cnt, COALESCE(SUM(bill_amount), 0) AS amt FROM delivery_run_bills WHERE delivery_run_id = ?", [$dRunId]);
            if ((int)($remRun['cnt'] ?? 0) === 0) {
                db()->prepare("DELETE FROM delivery_runs WHERE id = ?")->execute([$dRunId]);
            } else {
                db()->prepare("UPDATE delivery_runs SET total_bills = ?, total_amount = ?, updated_at = NOW() WHERE id = ?")
                    ->execute([(int)$remRun['cnt'], round((float)$remRun['amt'], 2), $dRunId]);
            }
        }

        $note = "Reopened settled invoice #{$inv['invoice_number']} for editing"
              . ($hasLoadSheet ? " (Load Sheet #{$inv['load_sheet_id']} reopened, deleted {$deletedJeCount} settlement JE)" : " (Direct credit bill)")
              . ($reason !== '' ? " | Reason: {$reason}" : '');
        if (function_exists('log_audit')) {
            log_audit('reopen_invoice', 'invoices', (string)$invoiceId, $note);
        }

        if ($startedTx) {
            db()->commit();
        }

        return [
            'invoice_id'     => $invoiceId,
            'invoice_number' => $inv['invoice_number'],
            'had_load_sheet' => $hasLoadSheet,
            'deleted_jes'    => $deletedJeCount,
        ];
    } catch (Throwable $e) {
        if ($startedTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

/**
 * Build an itemized customer ledger statement combining:
 *  - Opening balance
 *  - Settled route invoices expanded into Bill (Dr), Cash Collected (Cr), and Returns (Cr + stock status)
 *  - Direct spot-paid invoices (Dr bill + Cr spot cash)
 *  - All other posted customer GL entries (direct credit invoices, customer receipts, standalone returns, manual JVs)
 *
 * Mathematically guaranteed to reconcile with recalculate_customer_balance($customerId).
 *
 * @param int $customerId
 * @param string $fromDate Y-m-d
 * @param string $toDate   Y-m-d
 * @return array{opening_balance: float, entries: array<int, array<string, mixed>>}
 */
function get_customer_ledger_statement(int $customerId, string $fromDate, string $toDate): array {
    if ($customerId <= 0) {
        return ['opening_balance' => 0.0, 'entries' => []];
    }

    $custRow = db_fetch_one("SELECT opening_balance FROM customers WHERE id = ?", [$customerId]);
    if (!$custRow) {
        return ['opening_balance' => 0.0, 'entries' => []];
    }

    $hasOpeningJE = (bool)db_fetch_val("
        SELECT jel.id
        FROM journal_entry_lines jel
        JOIN journal_entries je ON je.id = jel.journal_entry_id
        WHERE jel.party_type = 'customer' AND jel.party_id = ? AND je.reference_type = 'opening' AND je.is_posted = 1
        LIMIT 1
    ", [$customerId]);

    $openingBalance = (!$hasOpeningJE) ? (float)($custRow['opening_balance'] ?? 0) : 0.0;
    $entries = [];

    // 1. Non-settlement posted customer GL lines (direct credit bills, cash_receipt, sales_return, manual_journal, opening, etc.)
    $nonSettleRows = db_fetch_all("
        SELECT
            je.id AS je_id,
            jel.id AS jel_id,
            je.entry_date,
            je.entry_number,
            je.reference_type,
            je.reference_id,
            jel.description,
            jel.debit,
            jel.credit
        FROM journal_entry_lines jel
        JOIN journal_entries je ON je.id = jel.journal_entry_id
        WHERE jel.party_type = 'customer'
          AND jel.party_id = ?
          AND je.is_posted = 1
          AND (je.reference_type IS NULL OR je.reference_type != 'settlement')
        ORDER BY je.entry_date ASC, je.id ASC, jel.id ASC
    ", [$customerId]);

    foreach ($nonSettleRows as $row) {
        $d = (string)$row['entry_date'];
        $deb = (float)$row['debit'];
        $cred = (float)$row['credit'];
        if ($d < $fromDate) {
            $openingBalance += ($deb - $cred);
        } elseif ($d <= $toDate) {
            $entries[] = [
                'entry_date'     => $d,
                'entry_number'   => $row['entry_number'],
                'reference_type' => $row['reference_type'],
                'reference_id'   => (int)$row['reference_id'],
                'description'    => $row['description'],
                'debit'          => $deb,
                'credit'         => $cred,
                '_sort_group'    => 2,
                '_sort_id'       => (int)$row['je_id'],
                '_sort_sub'      => (int)$row['jel_id'],
            ];
        }
    }

    // 2. Route Settlement items expanded into Bill (Dr), Cash Collected (Cr), Discount (Cr), and Goods Returned (Cr)
    ensure_settlement_discount_columns();
    $settleItems = db_fetch_all("
        SELECT
            si.id AS si_id,
            si.settlement_id,
            si.invoice_id,
            si.cash_amount,
            si.credit_amount,
            si.return_amount,
            COALESCE(si.discount_amount, 0) AS discount_amount,
            s.settlement_number,
            s.settlement_date,
            inv.invoice_number,
            inv.invoice_date,
            sr.id AS return_id,
            sr.return_number,
            sr.total_amount AS return_voucher_amount,
            sr.stock_settled
        FROM settlement_items si
        JOIN settlements s ON s.id = si.settlement_id
        JOIN sales_invoices inv ON inv.id = si.invoice_id
        LEFT JOIN (
            SELECT
                settlement_id,
                invoice_id,
                MAX(id) AS id,
                MAX(return_number) AS return_number,
                COALESCE(SUM(total_amount), 0) AS total_amount,
                MIN(COALESCE(stock_settled, 1)) AS stock_settled
            FROM sales_returns
            WHERE status != 'cancelled'
            GROUP BY settlement_id, invoice_id
        ) sr ON sr.settlement_id = si.settlement_id AND sr.invoice_id = si.invoice_id
        WHERE si.customer_id = ?
          AND s.status IN ('finalized', 'reconciled')
        ORDER BY s.settlement_date ASC, s.id ASC, si.id ASC
    ", [$customerId]);

    $siCreditBySettlement = [];
    foreach ($settleItems as $si) {
        $sid   = (int)$si['settlement_id'];
        $invId = (int)$si['invoice_id'];
        $cash  = round((float)$si['cash_amount'], 2);
        $cred  = round((float)$si['credit_amount'], 2);
        $ret   = round((float)$si['return_amount'], 2);
        $disc  = round((float)($si['discount_amount'] ?? 0), 2);
        $billed = round($cash + $cred + $ret + $disc, 2);
        $sDate = (string)$si['settlement_date'];

        $siCreditBySettlement[$sid] = round(($siCreditBySettlement[$sid] ?? 0.0) + $cred, 2);

        if ($sDate < $fromDate) {
            $openingBalance += $cred;
            continue;
        }
        if ($sDate > $toDate) {
            continue;
        }

        $invNum   = (string)$si['invoice_number'];
        $settNum  = (string)$si['settlement_number'];
        $invDateF = !empty($si['invoice_date']) ? date('d-M-Y', strtotime((string)$si['invoice_date'])) : '';

        if ($billed > 0) {
            $entries[] = [
                'entry_date'     => $sDate,
                'entry_number'   => $invNum,
                'reference_type' => 'sales_invoice',
                'reference_id'   => $invId,
                'description'    => "Invoice #{$invNum}" . ($invDateF ? " (Date: {$invDateF})" : '') . " — Settlement #{$settNum}",
                'debit'          => $billed,
                'credit'         => 0.0,
                '_sort_group'    => 1,
                '_sort_id'       => (int)$si['si_id'],
                '_sort_sub'      => 1,
            ];
        }

        if ($cash > 0) {
            $entries[] = [
                'entry_date'     => $sDate,
                'entry_number'   => $settNum,
                'reference_type' => 'settlement',
                'reference_id'   => $sid,
                'description'    => "Cash Collected on #{$invNum} [Settlement #{$settNum}]",
                'debit'          => 0.0,
                'credit'         => $cash,
                '_sort_group'    => 1,
                '_sort_id'       => (int)$si['si_id'],
                '_sort_sub'      => 2,
            ];
        }

        if ($disc > 0) {
            $entries[] = [
                'entry_date'     => $sDate,
                'entry_number'   => $settNum,
                'reference_type' => 'settlement',
                'reference_id'   => $sid,
                'description'    => "Settlement Discount Allowed on #{$invNum} [Settlement #{$settNum}]",
                'debit'          => 0.0,
                'credit'         => $disc,
                '_sort_group'    => 1,
                '_sort_id'       => (int)$si['si_id'],
                '_sort_sub'      => 3,
            ];
        }

        if ($ret > 0) {
            $srId      = (int)($si['return_id'] ?? 0);
            $srNum     = (string)($si['return_number'] ?? '');
            $srSettled = (int)($si['stock_settled'] ?? 1);
            $srAmt     = round((float)($si['return_voucher_amount'] ?? 0), 2);

            if ($srId > 0) {
                $statusLabel = $srSettled === 1
                    ? "#{$srNum} — Stock Settled"
                    : "#{$srNum} — Stock Check-in Pending";
                if ($srSettled === 1 && $srAmt > 0 && abs($srAmt - $ret) > 0.01) {
                    $statusLabel .= '; Return Voucher: Rs. ' . number_format($srAmt, 2);
                }
            } else {
                $statusLabel = 'Route Return';
            }

            $entries[] = [
                'entry_date'     => $sDate,
                'entry_number'   => $srNum !== '' ? $srNum : $settNum,
                'reference_type' => $srId > 0 ? 'sales_return' : 'settlement',
                'reference_id'   => $srId > 0 ? $srId : $sid,
                'description'    => "Goods Returned on #{$invNum} ({$statusLabel}) [Settlement #{$settNum}]",
                'debit'          => 0.0,
                'credit'         => $ret,
                '_sort_group'    => 1,
                '_sort_id'       => (int)$si['si_id'],
                '_sort_sub'      => 4,
            ];
        }
    }

    // 3. Reconcile any difference between settlement_items credit and settlement GL customer lines
    $settleJeRows = db_fetch_all("
        SELECT
            je.id AS je_id,
            je.entry_date,
            je.entry_number,
            je.reference_id AS settlement_id,
            COALESCE(SUM(jel.debit - jel.credit), 0) AS net_amt
        FROM journal_entry_lines jel
        JOIN journal_entries je ON je.id = jel.journal_entry_id
        WHERE jel.party_type = 'customer'
          AND jel.party_id = ?
          AND je.is_posted = 1
          AND je.reference_type = 'settlement'
        GROUP BY je.id, je.entry_date, je.entry_number, je.reference_id
    ", [$customerId]);

    foreach ($settleJeRows as $sje) {
        $sid = (int)$sje['settlement_id'];
        $jeNet = round((float)$sje['net_amt'], 2);
        $siNet = round((float)($siCreditBySettlement[$sid] ?? 0.0), 2);
        $diff = round($jeNet - $siNet, 2);
        if (abs($diff) > 0.01) {
            $d = (string)$sje['entry_date'];
            if ($d < $fromDate) {
                $openingBalance += $diff;
            } elseif ($d <= $toDate) {
                $entries[] = [
                    'entry_date'     => $d,
                    'entry_number'   => $sje['entry_number'],
                    'reference_type' => 'settlement',
                    'reference_id'   => $sid,
                    'description'    => "Settlement Adjustment [{$sje['entry_number']}]",
                    'debit'          => $diff > 0 ? $diff : 0.0,
                    'credit'         => $diff < 0 ? abs($diff) : 0.0,
                    '_sort_group'    => 2,
                    '_sort_id'       => (int)$sje['je_id'],
                    '_sort_sub'      => 999999,
                ];
            }
        }
    }

    // 4. Direct Spot-Paid Invoices (no load sheet, no settlement_items, no customer AR line)
    $spotInvoices = db_fetch_all("
        SELECT inv.id, inv.invoice_number, inv.invoice_date, inv.net_amount, inv.paid_amount
        FROM sales_invoices inv
        WHERE inv.customer_id = ?
          AND inv.status != 'cancelled'
          AND inv.load_sheet_id IS NULL
          AND inv.paid_amount > 0
          AND inv.credit_amount = 0
          AND ABS(inv.net_amount - inv.paid_amount) < 0.01
          AND inv.invoice_date BETWEEN ? AND ?
          AND NOT EXISTS (
              SELECT 1 FROM settlement_items si WHERE si.invoice_id = inv.id
          )
          AND NOT EXISTS (
              SELECT 1
              FROM journal_entries je
              JOIN journal_entry_lines jel ON jel.journal_entry_id = je.id
              WHERE je.reference_type IN ('sales_invoice', 'invoice')
                AND je.reference_id = inv.id
                AND jel.party_type = 'customer'
                AND jel.party_id = ?
                AND je.is_posted = 1
          )
        ORDER BY inv.invoice_date ASC, inv.id ASC
    ", [$customerId, $fromDate, $toDate, $customerId]);

    foreach ($spotInvoices as $sp) {
        $spId  = (int)$sp['id'];
        $spNum = (string)$sp['invoice_number'];
        $spDate = (string)$sp['invoice_date'];
        $spNet = round((float)$sp['net_amount'], 2);
        $spPaid = round((float)$sp['paid_amount'], 2);

        $entries[] = [
            'entry_date'     => $spDate,
            'entry_number'   => $spNum,
            'reference_type' => 'sales_invoice',
            'reference_id'   => $spId,
            'description'    => "Direct Invoice #{$spNum} (Spot Cash Sale)",
            'debit'          => $spNet,
            'credit'         => 0.0,
            '_sort_group'    => 1,
            '_sort_id'       => 10000000 + $spId,
            '_sort_sub'      => 1,
        ];
        $entries[] = [
            'entry_date'     => $spDate,
            'entry_number'   => $spNum,
            'reference_type' => 'sales_invoice',
            'reference_id'   => $spId,
            'description'    => "Spot Cash Collected on #{$spNum}",
            'debit'          => 0.0,
            'credit'         => $spPaid,
            '_sort_group'    => 1,
            '_sort_id'       => 10000000 + $spId,
            '_sort_sub'      => 2,
        ];
    }

    usort($entries, static function (array $a, array $b): int {
        $cmp = strcmp((string)$a['entry_date'], (string)$b['entry_date']);
        if ($cmp !== 0) return $cmp;
        if ($a['_sort_group'] !== $b['_sort_group']) return $a['_sort_group'] <=> $b['_sort_group'];
        if ($a['_sort_id'] !== $b['_sort_id']) return $a['_sort_id'] <=> $b['_sort_id'];
        return $a['_sort_sub'] <=> $b['_sort_sub'];
    });

    return [
        'opening_balance' => round($openingBalance, 2),
        'entries'         => $entries,
    ];
}
