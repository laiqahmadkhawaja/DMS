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
 * Directly settle an unsettled or partially settled sales invoice.
 * Handles both unposted Load Sheet bills (realizing Sales + Receivable GL) and
 * already-posted Direct/Credit-Sheet bills, applying any excess cash collected
 * as credit in the customer ledger.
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
    int $userId = 0
): array {
    $cashReceived = round($cashReceived, 2);
    if ($invoiceId <= 0) {
        throw new Exception('Invalid invoice selected.');
    }
    if (empty($settleDate) || !strtotime($settleDate)) {
        throw new Exception('Valid settlement date is required.');
    }
    if ($cashReceived < 0) {
        throw new Exception('Received amount cannot be negative.');
    }
    $allowedModes = ['cash', 'bank_transfer', 'online', 'cheque'];
    if (!in_array($paymentMode, $allowedModes, true)) {
        $paymentMode = 'cash';
    }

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
        $remainingBalance = max(0.00, round($netAmount - $currentPaid - $returnAmount, 2));

        if ($remainingBalance <= 0.009) {
            throw new Exception("Invoice #{$inv['invoice_number']} is already fully settled.");
        }

        $hasSettlementItem = (bool)db_fetch_val(
            "SELECT id FROM settlement_items WHERE invoice_id = ? LIMIT 1",
            [$invoiceId]
        );
        $wasSettledEarlier = ($inv['status'] === 'settled' || $inv['reconciliation_status'] === 'settled' || $hasSettlementItem || $currentPaid > 0.009);

        if ($wasSettledEarlier && $cashReceived <= 0) {
            throw new Exception('Please enter an amount greater than 0 to settle the remaining balance.');
        }

        $account = null;
        if ($cashReceived > 0) {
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

        $cashForBill         = min($cashReceived, $remainingBalance);
        $excessCustomerCredit = max(0.00, round($cashReceived - $cashForBill, 2));
        $paymentNumber       = null;

        if ($cashReceived > 0) {
            $paymentNumber = generate_document_number(PREFIX_PAYMENT, 'customer_payments', 'payment_number');

            $note = "Direct Settlement on Bill #{$inv['invoice_number']}";
            if ($excessCustomerCredit > 0) {
                $note .= " (Bill: " . format_currency($cashForBill) . " + Excess Saved to Customer Credit: " . format_currency($excessCustomerCredit) . ")";
            }
            if ($remarks !== '') {
                $note .= " | {$remarks}";
            }

            $stmtCp = db()->prepare("
                INSERT INTO customer_payments (
                    payment_number, payment_date, customer_id, salesman_id,
                    amount, payment_mode, account_id, reference_no,
                    remarks, created_by, created_at
                ) VALUES (
                    ?, ?, ?, ?,
                    ?, ?, ?, ?,
                    ?, ?, NOW()
                )
            ");
            $stmtCp->execute([
                $paymentNumber, $settleDate, $customerId, $inv['salesman_id'],
                $cashReceived, $paymentMode, $depositAccountId, $inv['invoice_number'],
                $note, $userId > 0 ? $userId : null
            ]);
            $paymentId = (int)db()->lastInsertId();

            post_journal_entry([
                'entry_date'     => $settleDate,
                'reference_type' => 'cash_receipt',
                'reference_id'   => $paymentId,
                'narration'      => "Direct Settlement Bill #{$inv['invoice_number']}: {$customerLabel}" . ($remarks !== '' ? " | {$remarks}" : ''),
                'created_by'     => $userId
            ], [
                [
                    'account_id'  => $depositAccountId,
                    'debit'       => $cashReceived,
                    'credit'      => 0.00,
                    'description' => "Payment received for Bill #{$inv['invoice_number']} from {$customerLabel}" . ($excessCustomerCredit > 0 ? " (includes " . format_currency($excessCustomerCredit) . " excess customer credit)" : ''),
                    'party_type'  => null,
                    'party_id'    => null
                ],
                [
                    'account_id'  => ACC_RECEIVABLES,
                    'debit'       => 0.00,
                    'credit'      => $cashReceived,
                    'description' => "Credit recovery for {$customerLabel} on Bill #{$inv['invoice_number']}" . ($excessCustomerCredit > 0 ? " (includes " . format_currency($excessCustomerCredit) . " ledger credit)" : ''),
                    'party_type'  => 'customer',
                    'party_id'    => $customerId
                ]
            ]);
        }

        // Update sales_invoices amounts and status
        $newPaidAmount    = round($currentPaid + $cashForBill, 2);
        $newCreditAmount  = max(0.00, round($netAmount - $newPaidAmount - $returnAmount, 2));
        $settledCovered   = round($newPaidAmount + $returnAmount, 2);
        $newPaymentStatus = ($newCreditAmount <= 0.009) ? 'paid' : ($settledCovered > 0 ? 'partial' : 'unpaid');

        db()->prepare("
            UPDATE sales_invoices
            SET paid_amount = ?, credit_amount = ?, status = 'settled',
                reconciliation_status = 'settled', payment_status = ?, updated_at = NOW()
            WHERE id = ?
        ")->execute([$newPaidAmount, $newCreditAmount, $newPaymentStatus, $invoiceId]);

        $newCustomerBalance = recalculate_customer_balance($customerId);

        // Auto-complete parent delivery runs / load sheets if all active bills are now settled
        $linkedRuns = db_fetch_all("SELECT DISTINCT delivery_run_id FROM delivery_run_bills WHERE invoice_id = ?", [$invoiceId]);
        foreach ($linkedRuns as $lr) {
            $rId = (int)$lr['delivery_run_id'];
            $pendingRunBills = (int)db_fetch_val("
                SELECT COUNT(*)
                FROM delivery_run_bills drb
                JOIN sales_invoices si ON drb.invoice_id = si.id
                WHERE drb.delivery_run_id = ? AND si.status != 'cancelled' AND si.status != 'settled'
            ", [$rId]);
            if ($pendingRunBills === 0) {
                db()->prepare("UPDATE delivery_runs SET status = 'completed', updated_at = NOW() WHERE id = ? AND status != 'completed'")->execute([$rId]);
            }
        }

        if (!empty($inv['load_sheet_id'])) {
            $lsId = (int)$inv['load_sheet_id'];
            $pendingLsBills = (int)db_fetch_val("
                SELECT COUNT(*)
                FROM sales_invoices
                WHERE load_sheet_id = ? AND status != 'cancelled' AND status != 'settled'
            ", [$lsId]);
            if ($pendingLsBills === 0) {
                db()->prepare("UPDATE load_sheets SET status = 'returned_closed', updated_at = NOW() WHERE id = ? AND status != 'returned_closed'")->execute([$lsId]);
            }
        }

        if (function_exists('audit_log')) {
            audit_log(
                'direct_settle_invoice',
                'sales_invoices',
                (string)$invoiceId,
                "Direct settled Bill #{$inv['invoice_number']} | Paid: " . format_currency($cashReceived) . ($excessCustomerCredit > 0 ? " (Excess to ledger credit: " . format_currency($excessCustomerCredit) . ")" : '')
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
            'cash_received'     => $cashReceived,
            'cash_for_bill'     => $cashForBill,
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
