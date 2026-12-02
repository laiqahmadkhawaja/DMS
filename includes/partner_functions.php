<?php
/**
 * DMS - Distribution Management System
 * Partner Management, Khata Ledger & Shared Expense Functions
 */

if (!defined('DMS_RUNNING')) {
    exit('No direct script access allowed');
}

/**
 * Check if the Partner Management & Expense Sharing System is enabled in System Settings
 *
 * Mode 'standard': Expenses are directly company-funded; no partner splits, personal funding, or partner khatas.
 * Mode 'partnership': Shared expenses, personal pocket funding, and partner khata distribution enabled.
 *
 * @return bool
 */
function is_partner_expense_sharing_enabled(): bool {
    $mode = function_exists('get_setting') ? get_setting('expense_management_mode', '') : '';
    if ($mode === 'partnership') {
        return true;
    }
    if ($mode === 'standard') {
        return false;
    }

    // Default fallback: if not explicitly configured in settings yet,
    // check if multiple active partners exist in the database (preserves backward compatibility)
    try {
        $count = (int)db_fetch_val("SELECT COUNT(*) FROM partners WHERE is_active = 1");
        return ($count > 1);
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Fetch all partners
 *
 * @param bool $activeOnly
 * @return array
 */
function get_partners(bool $activeOnly = true): array {
    $where = $activeOnly ? "WHERE p.is_active = 1" : "";
    return db_fetch_all("
        SELECT p.*, s.supplier_name, s.company_name as supplier_company
        FROM partners p
        LEFT JOIN suppliers s ON p.supplier_id = s.id
        {$where}
        ORDER BY p.id ASC
    ");
}

/**
 * Fetch partner by ID
 *
 * @param int $id
 * @return array|null
 */
function get_partner_by_id(int $id): ?array {
    return db_fetch_one("
        SELECT p.*, s.supplier_name, s.company_name as supplier_company
        FROM partners p
        LEFT JOIN suppliers s ON p.supplier_id = s.id
        WHERE p.id = ?
    ", [$id]);
}

/**
 * Fetch partner by linked supplier ID
 *
 * @param int $supplierId
 * @return array|null
 */
function get_partner_by_supplier(int $supplierId): ?array {
    return db_fetch_one("
        SELECT p.*, s.supplier_name, s.company_name as supplier_company
        FROM partners p
        LEFT JOIN suppliers s ON p.supplier_id = s.id
        WHERE p.supplier_id = ?
    ", [$supplierId]);
}

/**
 * Record a Partner Khata Transaction
 *
 * @param array $data
 * @return int Transaction ID
 */
function record_partner_transaction(array $data): int {
    $partnerId = (int)($data['partner_id'] ?? 0);
    if ($partnerId <= 0) {
        throw new InvalidArgumentException("Valid Partner ID is required.");
    }

    $date        = $data['transaction_date'] ?? date('Y-m-d');
    $type        = $data['transaction_type'] ?? 'adjustment';
    $refType     = $data['reference_type'] ?? 'manual';
    $refId       = !empty($data['reference_id']) ? (int)$data['reference_id'] : null;
    $debit       = round(max(0, (float)($data['debit'] ?? 0)), 2);
    $credit      = round(max(0, (float)($data['credit'] ?? 0)), 2);
    $description = (string)($data['description'] ?? '');
    $userId      = current_user_id();

    // Fetch current partner balance
    $currentBal = (float)db_fetch_val("SELECT current_balance FROM partners WHERE id = ?", [$partnerId]);
    $newBal = round($currentBal + $credit - $debit, 2);

    // Generate unique transaction number
    $txnNo = generate_document_number('PTR', 'partner_transactions', 'transaction_number');

    $stmt = db()->prepare("
        INSERT INTO partner_transactions (
            transaction_number, transaction_date, partner_id, transaction_type,
            reference_type, reference_id, debit, credit, running_balance,
            description, created_by, created_at
        ) VALUES (
            ?, ?, ?, ?,
            ?, ?, ?, ?, ?,
            ?, ?, NOW()
        )
    ");
    $stmt->execute([
        $txnNo, $date, $partnerId, $type,
        $refType, $refId, $debit, $credit, $newBal,
        $description, $userId
    ]);
    $txnId = (int)db()->lastInsertId();

    // Rebuild running_balance chronologically and sync partners.current_balance
    // so backdated entries also keep subsequent running balances accurate.
    recalculate_partner_balance($partnerId);

    return $txnId;
}

/**
 * Calculate expense share distribution between partners
 *
 * @param float $amount
 * @param string $splitType
 * @param array|null $customShares [partner_id => amount]
 * @return array [partner_id => share_amount]
 */
function calculate_expense_split(float $amount, string $splitType, ?array $customShares = null): array {
    if (!is_partner_expense_sharing_enabled()) {
        return [];
    }

    $amount = round($amount, 2);
    if ($amount <= 0) return [];

    $shares = [];

    // 1. Direct Partner Assignments (Supports any only_{id} or legacy split keys)
    if (str_starts_with($splitType, 'only_')) {
        $target = substr($splitType, 5);
        if (is_numeric($target)) {
            $pId = (int)$target;
            if ($pId > 0) {
                return [$pId => $amount];
            }
        }
        // Fallback for legacy named keys if any old records exist
        $legacy = db_fetch_one("SELECT id FROM partners WHERE partner_code = ? OR partner_name LIKE ? LIMIT 1", ['PTR-' . strtoupper($target), '%' . $target . '%']);
        if ($legacy) {
            return [(int)$legacy['id'] => $amount];
        }
    }

    if ($splitType === 'none') {
        return [];
    }

    if ($splitType === 'custom') {
        if (!empty($customShares)) {
            $totalCustom = 0.0;
            foreach ($customShares as $pId => $shareAmt) {
                $val = round((float)$shareAmt, 2);
                if ($val < 0) {
                    throw new InvalidArgumentException("Partner share amount cannot be negative.");
                }
                if ($val > 0) {
                    $shares[(int)$pId] = $val;
                    $totalCustom += $val;
                }
            }
            if (round($totalCustom, 2) > round($amount, 2)) {
                throw new InvalidArgumentException("Total custom partner shares (" . format_currency($totalCustom) . ") cannot exceed total expense amount (" . format_currency($amount) . ").");
            }
            return $shares;
        }
        return [];
    }

    // 2. Fetch all active equity partners
    $equityPartners = db_fetch_all("
        SELECT id, partner_code, partner_name, expense_share_type, expense_share_value 
        FROM partners 
        WHERE is_active = 1 AND role = 'partner'
        ORDER BY id ASC
    ");
    if (empty($equityPartners)) {
        $equityPartners = db_fetch_all("
            SELECT id, partner_code, partner_name, expense_share_type, expense_share_value 
            FROM partners 
            WHERE is_active = 1 
            ORDER BY id ASC
        ");
    }

    $numPartners = count($equityPartners);
    if ($numPartners === 0) {
        return [];
    }

    // 3. Percentage Split (if splitType is by_percentage or partners have specific percentages configured)
    $hasPercentages = false;
    $totalConfiguredPercent = 0.0;
    foreach ($equityPartners as $ep) {
        if (($ep['expense_share_type'] ?? '') === 'percentage' && (float)($ep['expense_share_value'] ?? 0) > 0) {
            $hasPercentages = true;
            $totalConfiguredPercent += (float)$ep['expense_share_value'];
        }
    }

    if ($splitType === 'by_percentage' && $hasPercentages && $totalConfiguredPercent > 0) {
        $runningSum = 0.0;
        $lastPid = null;
        foreach ($equityPartners as $ep) {
            $pId = (int)$ep['id'];
            $pct = (float)($ep['expense_share_value'] ?? 0);
            $share = round(($amount * $pct) / $totalConfiguredPercent, 2);
            $shares[$pId] = $share;
            $runningSum += $share;
            $lastPid = $pId;
        }
        $diff = round($amount - $runningSum, 2);
        if ($diff != 0 && $lastPid !== null) {
            $shares[$lastPid] = round($shares[$lastPid] + $diff, 2);
        }
        return $shares;
    }

    // 4. Equal Split across all active equity partners (supports 2, 3, 4, 5+ partners with exact penny balancing)
    $totalCents = (int)round($amount * 100);
    $baseCents = intdiv($totalCents, $numPartners);
    $remainderCents = $totalCents % $numPartners;

    for ($i = 0; $i < $numPartners; $i++) {
        $pId = (int)$equityPartners[$i]['id'];
        $cents = $baseCents + ($i < $remainderCents ? 1 : 0);
        $shares[$pId] = round($cents / 100, 2);
    }

    return $shares;
}

/**
 * Reverse and delete all partner transactions linked to an expense.
 *
 * @param int $expenseId
 * @return int[] Affected partner IDs
 */
function reverse_expense_partner_transactions(int $expenseId): array {
    $priorTxns = db_fetch_all("
        SELECT partner_id, debit, credit 
        FROM partner_transactions 
        WHERE reference_type = 'expense' AND reference_id = ?
    ", [$expenseId]);

    $affectedPartnerIds = [];
    foreach ($priorTxns as $pt) {
        $pid = (int)$pt['partner_id'];
        $affectedPartnerIds[$pid] = true;
        $revDebit = (float)$pt['debit'];
        $revCredit = (float)$pt['credit'];
        db()->prepare("
            UPDATE partners 
            SET current_balance = current_balance - ? + ?, updated_at = NOW() 
            WHERE id = ?
        ")->execute([$revCredit, $revDebit, $pid]);
    }

    db()->prepare("DELETE FROM partner_transactions WHERE reference_type = 'expense' AND reference_id = ?")
        ->execute([$expenseId]);

    $ids = array_keys($affectedPartnerIds);
    foreach ($ids as $pid) {
        recalculate_partner_balance($pid);
    }

    return $ids;
}

/**
 * Synchronize an expense with partner transactions ledger
 *
 * @param int $expenseId
 * @param array $expenseData
 * @return void
 */
function sync_expense_partner_transactions(int $expenseId, array $expenseData): void {
    // 1. Delete prior transactions for this expense and audit affected partners
    $affectedPartnerIds = array_fill_keys(reverse_expense_partner_transactions($expenseId), true);

    // If partner expense sharing is disabled, stop here without recording partner transactions
    if (!is_partner_expense_sharing_enabled()) {
        return;
    }

    $amount      = round((float)($expenseData['amount'] ?? 0), 2);
    $date        = $expenseData['expense_date'] ?? date('Y-m-d');
    $paidByType  = $expenseData['paid_by_type'] ?? 'central_cash';
    $paidByPid   = !empty($expenseData['paid_by_partner_id']) ? (int)$expenseData['paid_by_partner_id'] : null;
    $splitType   = $expenseData['split_type'] ?? 'equal_50_50';
    $customSplit = !empty($expenseData['split_details']) ? json_decode($expenseData['split_details'], true) : null;
    $desc        = (string)($expenseData['description'] ?? '');
    $catName     = (string)($expenseData['category_name'] ?? 'Expense');

    // If a partner paid from their own personal pocket, credit that partner for funding the expense!
    if ($paidByType === 'partner' && $paidByPid > 0) {
        $affectedPartnerIds[$paidByPid] = true;
        record_partner_transaction([
            'partner_id'       => $paidByPid,
            'transaction_date' => $date,
            'transaction_type' => 'expense_paid',
            'reference_type'   => 'expense',
            'reference_id'     => $expenseId,
            'credit'           => $amount,
            'debit'            => 0.00,
            'description'      => "Paid expense out of personal pocket: {$catName} (" . format_currency($amount) . ")" . ($desc ? " | {$desc}" : "")
        ]);
    }

    // Now distribute the expense shares (charge/debit each partner for their share)
    $shares = calculate_expense_split($amount, $splitType, $customSplit);
    foreach ($shares as $pId => $shareAmt) {
        if ($shareAmt <= 0) continue;
        $affectedPartnerIds[(int)$pId] = true;

        record_partner_transaction([
            'partner_id'       => $pId,
            'transaction_date' => $date,
            'transaction_type' => 'expense_share',
            'reference_type'   => 'expense',
            'reference_id'     => $expenseId,
            'debit'            => $shareAmt,
            'credit'           => 0.00,
            'description'      => "Share of {$catName} expense: " . format_currency($shareAmt) . " (Split: {$splitType})" . ($desc ? " | {$desc}" : "")
        ]);
    }

    foreach (array_keys($affectedPartnerIds) as $pid) {
        recalculate_partner_balance((int)$pid);
    }
}

/**
 * Record a Partner Cash Withdrawal / Advance from Central Sales Pool
 *
 * @param int $partnerId
 * @param float $amount
 * @param string $date
 * @param string $paymentMode
 * @param int $paidFromAccountId
 * @param string $description
 * @return int Transaction ID
 */
function record_partner_drawing(int $partnerId, float $amount, string $date, string $paymentMode, int $paidFromAccountId, string $description): int {
    $partner = get_partner_by_id($partnerId);
    if (!$partner) {
        throw new Exception("Partner not found.");
    }
    $amount = round($amount, 2);
    if ($amount <= 0) {
        throw new Exception("Withdrawal amount must be greater than zero.");
    }

    $openedTxn = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $openedTxn = true;
    }
    try {
        // 1. Record in Partner Khata Ledger as cash_drawn (Debit)
        $txnId = record_partner_transaction([
            'partner_id'       => $partnerId,
            'transaction_date' => $date,
            'transaction_type' => 'cash_drawn',
            'reference_type'   => 'cash_drawing',
            'reference_id'     => null,
            'debit'            => $amount,
            'credit'           => 0.00,
            'description'      => "Cash withdrawal / advance taken from Central Pool: " . format_currency($amount) . ($description ? " | {$description}" : "")
        ]);

        // 2. Post General Ledger Entry
        // Debit: Partner Drawings / Owner Equity Account (3010)
        // Credit: Cash / Bank Account
        $journalHeader = [
            'entry_date'     => $date,
            'reference_type' => 'partner_drawing',
            'reference_id'   => $txnId,
            'narration'      => "Partner Drawing: {$partner['partner_name']} withdrew " . format_currency($amount) . " via {$paymentMode}" . ($description ? " | {$description}" : "")
        ];

        $journalLines = [
            [
                'account_id'  => 3010, // Owner Capital / Drawings
                'debit'       => $amount,
                'credit'      => 0.00,
                'description' => "Drawings by {$partner['partner_name']}",
                'party_type'  => 'partner',
                'party_id'    => $partnerId
            ],
            [
                'account_id'  => $paidFromAccountId,
                'debit'       => 0.00,
                'credit'      => $amount,
                'description' => "Paid to {$partner['partner_name']} via {$paymentMode}",
                'party_type'  => null,
                'party_id'    => null
            ]
        ];

        post_journal_entry($journalHeader, $journalLines);

        if ($openedTxn && db()->inTransaction()) {
            db()->commit();
        }
        return $txnId;
    } catch (Exception $e) {
        if ($openedTxn && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

/**
 * Fetch Managing Partner / Cash Custodian
 *
 * @return array|null
 */
function get_managing_partner(): ?array {
    $mp = db_fetch_one("SELECT * FROM partners WHERE role = 'managing_partner' AND is_active = 1 LIMIT 1");
    if (!$mp) {
        $mp = db_fetch_one("SELECT * FROM partners WHERE partner_code = 'PTR-CENTRAL' LIMIT 1");
    }
    if (!$mp) {
        $mp = db_fetch_one("SELECT * FROM partners WHERE is_active = 1 ORDER BY id DESC LIMIT 1");
    }
    return $mp;
}

/**
 * Record Daily Sales Cash Handover to Managing Partner from Day Closing
 *
 * @param int $partnerId
 * @param float $amount
 * @param string $date
 * @param int $paidFromAccountId
 * @param string $description
 * @param int|null $closingReference
 * @return int Transaction ID
 */
function record_partner_cash_handover(int $partnerId, float $amount, string $date, int $paidFromAccountId, string $description = '', ?int $closingReference = null): int {
    $partner = get_partner_by_id($partnerId);
    if (!$partner) {
        throw new Exception("Selected partner does not exist.");
    }
    $amount = round($amount, 2);
    if ($amount <= 0) {
        throw new Exception("Handover cash amount must be greater than zero.");
    }

    $openedTxn = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $openedTxn = true;
    }

    try {
        $note = $description ? $description : "Daily sales cash handed over to {$partner['partner_name']} at Day Closing (" . format_date($date) . ")";
        
        // 1. Record in Partner Khata (Debit partner, increases what partner holds / owes)
        $txnId = record_partner_transaction([
            'partner_id'       => $partnerId,
            'transaction_date' => $date,
            'transaction_type' => 'sales_cash_handover',
            'reference_type'   => 'daily_closing',
            'reference_id'     => $closingReference,
            'debit'            => $amount,
            'credit'           => 0.00,
            'description'      => "Sales Cash Handover: " . format_currency($amount) . " | " . $note
        ]);

        // 2. Post General Ledger Entry
        // Debit: Partner Drawings / Owner Equity Account (3010)
        // Credit: Cash in Hand (1001) / selected liquid drawer
        $journalHeader = [
            'entry_date'     => $date,
            'reference_type' => 'sales_cash_handover',
            'reference_id'   => $txnId,
            'narration'      => "Sales Cash Handover to {$partner['partner_name']} (" . format_currency($amount) . ") | {$note}"
        ];

        $journalLines = [
            [
                'account_id'  => 3010, // Owner Capital / Drawings
                'debit'       => $amount,
                'credit'      => 0.00,
                'description' => "Sales cash handed over to {$partner['partner_name']}",
                'party_type'  => 'partner',
                'party_id'    => $partnerId
            ],
            [
                'account_id'  => $paidFromAccountId,
                'debit'       => 0.00,
                'credit'      => $amount,
                'description' => "Cash transferred from drawer to {$partner['partner_name']}",
                'party_type'  => null,
                'party_id'    => null
            ]
        ];

        post_journal_entry($journalHeader, $journalLines);

        if ($openedTxn && db()->inTransaction()) {
            db()->commit();
        }
        return $txnId;
    } catch (Exception $e) {
        if ($openedTxn && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

/**
 * Record Cash Received Back from Partner into Business Cash/Bank
 *
 * @param int $partnerId
 * @param float $amount
 * @param string $date
 * @param int $depositToAccountId
 * @param string $paymentMode
 * @param string $description
 * @return int Transaction ID
 */
function record_partner_cash_received(int $partnerId, float $amount, string $date, int $depositToAccountId, string $paymentMode = 'cash', string $description = ''): int {
    $partner = get_partner_by_id($partnerId);
    if (!$partner) {
        throw new Exception("Selected partner does not exist.");
    }
    $amount = round($amount, 2);
    if ($amount <= 0) {
        throw new Exception("Received cash amount must be greater than zero.");
    }

    $openedTxn = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $openedTxn = true;
    }

    try {
        $note = $description ? $description : "Cash received back / recovered from {$partner['partner_name']} (" . format_date($date) . ")";

        // 1. Record in Partner Khata (Credit partner, reduces what partner holds / owes)
        $txnId = record_partner_transaction([
            'partner_id'       => $partnerId,
            'transaction_date' => $date,
            'transaction_type' => 'cash_returned',
            'reference_type'   => 'partner_reimbursement',
            'reference_id'     => null,
            'debit'            => 0.00,
            'credit'           => $amount,
            'description'      => "Cash Returned from Partner: " . format_currency($amount) . " | " . $note
        ]);

        // 2. Post General Ledger Entry
        // Debit: Cash in Hand (1001) / Bank Account
        // Credit: Partner Drawings / Owner Equity Account (3010)
        $journalHeader = [
            'entry_date'     => $date,
            'reference_type' => 'partner_cash_received',
            'reference_id'   => $txnId,
            'narration'      => "Cash Received from {$partner['partner_name']} (" . format_currency($amount) . ") via {$paymentMode} | {$note}"
        ];

        $journalLines = [
            [
                'account_id'  => $depositToAccountId,
                'debit'       => $amount,
                'credit'      => 0.00,
                'description' => "Cash received from {$partner['partner_name']} into drawer/bank",
                'party_type'  => null,
                'party_id'    => null
            ],
            [
                'account_id'  => 3010, // Owner Capital / Drawings
                'debit'       => 0.00,
                'credit'      => $amount,
                'description' => "Cash returned / reimbursement by {$partner['partner_name']}",
                'party_type'  => 'partner',
                'party_id'    => $partnerId
            ]
        ];

        post_journal_entry($journalHeader, $journalLines);

        if ($openedTxn && db()->inTransaction()) {
            db()->commit();
        }
        return $txnId;
    } catch (Exception $e) {
        if ($openedTxn && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

/**
 * Record an Inter-Partner Settlement / Balance Adjustment
 *
 * @param int $fromPartnerId Payer partner
 * @param int $toPartnerId Receiver partner
 * @param float $amount
 * @param string $date
 * @param string $description
 * @return void
 */
function record_partner_settlement(int $fromPartnerId, int $toPartnerId, float $amount, string $date, string $description): void {
    $from = get_partner_by_id($fromPartnerId);
    $to   = get_partner_by_id($toPartnerId);

    if (!$from || !$to) {
        throw new Exception("Both partners must be valid.");
    }
    if ($fromPartnerId === $toPartnerId) {
        throw new Exception("Payer and receiver cannot be the same partner.");
    }
    $amount = round($amount, 2);
    if ($amount <= 0) {
        throw new Exception("Settlement amount must be greater than zero.");
    }

    $openedTxn = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $openedTxn = true;
    }
    try {
        // Payer Partner: credited because they paid money to settle
        record_partner_transaction([
            'partner_id'       => $fromPartnerId,
            'transaction_date' => $date,
            'transaction_type' => 'inter_settlement',
            'reference_type'   => 'inter_partner_transfer',
            'reference_id'     => $toPartnerId,
            'debit'            => 0.00,
            'credit'           => $amount,
            'description'      => "Direct settlement paid to {$to['partner_name']}: " . format_currency($amount) . ($description ? " | {$description}" : "")
        ]);

        // Receiver Partner: debited because they received money
        record_partner_transaction([
            'partner_id'       => $toPartnerId,
            'transaction_date' => $date,
            'transaction_type' => 'inter_settlement',
            'reference_type'   => 'inter_partner_transfer',
            'reference_id'     => $fromPartnerId,
            'debit'            => $amount,
            'credit'           => 0.00,
            'description'      => "Direct settlement received from {$from['partner_name']}: " . format_currency($amount) . ($description ? " | {$description}" : "")
        ]);

        if ($openedTxn && db()->inTransaction()) {
            db()->commit();
        }
    } catch (Exception $e) {
        if ($openedTxn && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

/**
 * Get Partner Complete Khata Ledger Statement
 *
 * @param int $partnerId
 * @param string $fromDate
 * @param string $toDate
 * @param bool $excludeInternalSplits When true, hides internal 'expense_share' entries so only direct cash/expense movements show.
 * @return array
 */
function get_partner_statement(int $partnerId, string $fromDate, string $toDate, bool $excludeInternalSplits = false): array {
    $partner = get_partner_by_id($partnerId);
    if (!$partner) return [];

    $splitCondition = $excludeInternalSplits ? " AND transaction_type != 'expense_share'" : "";

    // 1. Calculate Opening Balance before $fromDate
    $prior = db_fetch_one("
        SELECT 
            COALESCE(SUM(credit), 0) as total_credit,
            COALESCE(SUM(debit), 0) as total_debit
        FROM partner_transactions
        WHERE partner_id = ? AND transaction_date < ?{$splitCondition}
    ", [$partnerId, $fromDate]);

    $openingBalance = round((float)(($prior['total_credit'] ?? 0) - ($prior['total_debit'] ?? 0)), 2);

    // 2. Fetch transactions in range
    $transactions = db_fetch_all("
        SELECT *
        FROM partner_transactions
        WHERE partner_id = ? AND transaction_date >= ? AND transaction_date <= ?{$splitCondition}
        ORDER BY transaction_date ASC, id ASC
    ", [$partnerId, $fromDate, $toDate]);

    $running = $openingBalance;
    foreach ($transactions as &$t) {
        $running = round($running + (float)$t['credit'] - (float)$t['debit'], 2);
        $t['calculated_balance'] = $running;
    }
    unset($t);

    return [
        'partner'         => $partner,
        'from_date'       => $fromDate,
        'to_date'         => $toDate,
        'opening_balance' => $openingBalance,
        'transactions'    => $transactions,
        'closing_balance' => $running
    ];
}

/**
 * Get Combined Khata Ledger Statement across a group of partners (e.g., all Agency Partners acting as one joint partner).
 *
 * @param int[] $partnerIds
 * @param string $fromDate
 * @param string $toDate
 * @param bool $excludeInternalSplits When true, hides internal 'expense_share' and intra-group 'inter_partner_transfer' rows.
 * @return array
 */
function get_combined_partners_statement(array $partnerIds, string $fromDate, string $toDate, bool $excludeInternalSplits = false): array {
    $partnerIds = array_values(array_unique(array_filter(array_map('intval', $partnerIds), fn($id) => $id > 0)));
    if (empty($partnerIds)) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($partnerIds), '?'));
    $groupPartners = db_fetch_all("
        SELECT p.*, s.supplier_name, s.company_name as supplier_company
        FROM partners p
        LEFT JOIN suppliers s ON p.supplier_id = s.id
        WHERE p.id IN ({$placeholders})
        ORDER BY p.id ASC
    ", $partnerIds);

    if (empty($groupPartners)) {
        return [];
    }

    $leadPartner = $groupPartners[0];
    $partnerNames = array_map(fn($gp) => $gp['partner_name'], $groupPartners);
    $agencyNames = array_values(array_unique(array_filter(array_map(fn($gp) => $gp['supplier_name'] ?? '', $groupPartners))));

    $syntheticPartner = [
        'id'            => 0,
        'partner_code'  => implode(' + ', array_map(fn($gp) => $gp['partner_code'], $groupPartners)),
        'partner_name'  => implode(' & ', $partnerNames),
        'urdu_name'     => 'مشترکہ پارٹنر کھاتہ',
        'role'          => 'joint_partners',
        'supplier_name' => !empty($agencyNames) ? implode(' / ', $agencyNames) : null,
        'lead_partner'  => $leadPartner['partner_name'],
    ];

    $filterSql = "";
    $filterParams = [];
    if ($excludeInternalSplits) {
        $filterSql = " AND pt.transaction_type != 'expense_share'
            AND NOT (pt.transaction_type = 'inter_settlement' AND pt.reference_type = 'inter_partner_transfer' AND pt.reference_id IN ({$placeholders}))";
        $filterParams = $partnerIds;
    }

    // 1. Opening Balance before $fromDate
    $priorParams = array_merge($partnerIds, [$fromDate], $filterParams);
    $prior = db_fetch_one("
        SELECT 
            COALESCE(SUM(pt.credit), 0) as total_credit,
            COALESCE(SUM(pt.debit), 0) as total_debit
        FROM partner_transactions pt
        WHERE pt.partner_id IN ({$placeholders}) AND pt.transaction_date < ?{$filterSql}
    ", $priorParams);

    $openingBalance = round((float)(($prior['total_credit'] ?? 0) - ($prior['total_debit'] ?? 0)), 2);

    // 2. Period Transactions
    $txnParams = array_merge($partnerIds, [$fromDate, $toDate], $filterParams);
    $transactions = db_fetch_all("
        SELECT pt.*, p.partner_name, p.urdu_name as partner_urdu_name, p.partner_code
        FROM partner_transactions pt
        JOIN partners p ON pt.partner_id = p.id
        WHERE pt.partner_id IN ({$placeholders})
          AND pt.transaction_date >= ? AND pt.transaction_date <= ?{$filterSql}
        ORDER BY pt.transaction_date ASC, pt.id ASC
    ", $txnParams);

    $running = $openingBalance;
    foreach ($transactions as &$t) {
        $running = round($running + (float)$t['credit'] - (float)$t['debit'], 2);
        $t['calculated_balance'] = $running;
    }
    unset($t);

    // 3. Per-partner breakdown for internal comparison (who spent/drew how much in the selected period & overall)
    $breakdownRows = db_fetch_all("
        SELECT 
            pt.partner_id,
            COALESCE(SUM(CASE WHEN pt.transaction_type = 'expense_paid' THEN pt.credit ELSE 0 END), 0) as period_expense_paid,
            COALESCE(SUM(CASE WHEN pt.transaction_type = 'expense_share' THEN pt.debit ELSE 0 END), 0) as period_expense_share,
            COALESCE(SUM(CASE WHEN pt.transaction_type IN ('cash_drawn', 'sales_cash_handover') THEN pt.debit ELSE 0 END), 0) as period_cash_drawn,
            COALESCE(SUM(CASE WHEN pt.transaction_type IN ('cash_returned', 'capital_added') THEN pt.credit ELSE 0 END), 0) as period_cash_returned,
            COALESCE(SUM(CASE WHEN pt.transaction_type != 'expense_share' THEN pt.credit - pt.debit ELSE 0 END), 0) as period_direct_net,
            COALESCE(SUM(pt.credit - pt.debit), 0) as period_full_net
        FROM partner_transactions pt
        WHERE pt.partner_id IN ({$placeholders})
          AND pt.transaction_date >= ? AND pt.transaction_date <= ?
        GROUP BY pt.partner_id
    ", array_merge($partnerIds, [$fromDate, $toDate]));

    $breakdownByPid = [];
    foreach ($breakdownRows as $br) {
        $breakdownByPid[(int)$br['partner_id']] = $br;
    }

    $partnerBreakdown = [];
    foreach ($groupPartners as $gp) {
        $pid = (int)$gp['id'];
        $br = $breakdownByPid[$pid] ?? [];
        $partnerBreakdown[] = [
            'partner_id'           => $pid,
            'partner_name'         => $gp['partner_name'],
            'partner_code'         => $gp['partner_code'],
            'supplier_name'        => $gp['supplier_name'] ?? '',
            'period_expense_paid'  => round((float)($br['period_expense_paid'] ?? 0), 2),
            'period_expense_share' => round((float)($br['period_expense_share'] ?? 0), 2),
            'period_cash_drawn'    => round((float)($br['period_cash_drawn'] ?? 0), 2),
            'period_cash_returned' => round((float)($br['period_cash_returned'] ?? 0), 2),
            'period_direct_net'    => round((float)($br['period_direct_net'] ?? 0), 2),
            'period_full_net'      => round((float)($br['period_full_net'] ?? 0), 2),
            'current_balance'      => round((float)($gp['current_balance'] ?? 0), 2),
        ];
    }

    return [
        'partner'           => $syntheticPartner,
        'group_partners'    => $groupPartners,
        'partner_breakdown' => $partnerBreakdown,
        'from_date'         => $fromDate,
        'to_date'           => $toDate,
        'opening_balance'   => $openingBalance,
        'transactions'      => $transactions,
        'closing_balance'   => $running,
    ];
}

/**
 * Fetch Comprehensive Company Sales & Profit Summary for a Partner
 *
 * @param int $partnerId
 * @param string $fromDate
 * @param string $toDate
 * @return array
 */
function get_partner_sales_profit_summary(int $partnerId, string $fromDate, string $toDate): array {
    $partner = get_partner_by_id($partnerId);
    if ($partner && !empty($partner['supplier_id'])) {
        $supId = (int)$partner['supplier_id'];
    } else {
        // Fallback: check if $partnerId is directly a valid supplier_id
        $supCheck = db_fetch_one("SELECT id, supplier_name, company_name FROM suppliers WHERE id = ?", [$partnerId]);
        if ($supCheck) {
            $supId = (int)$supCheck['id'];
            $partner = [
                'id' => 0,
                'partner_name' => $supCheck['supplier_name'],
                'supplier_id' => $supId,
                'supplier_name' => $supCheck['supplier_name'],
                'supplier_company' => $supCheck['company_name']
            ];
        } else {
            return [
                'partner'            => null,
                'supplier_id'        => 0,
                'gross_sales'        => 0.0,
                'discount_amount'    => 0.0,
                'return_amount'      => 0.0,
                'net_sales'          => 0.0,
                'cogs'               => 0.0,
                'gross_profit'       => 0.0,
                'profit_margin'      => 0.0,
                'market_receivables' => 0.0,
                'cartons_sold'       => 0.0,
                'pieces_sold'        => 0.0
            ];
        }
    }

    // 1. Sales & Discounts (Item-level discounts + Proportional extra discount on bill)
    $sales = db_fetch_one("
        SELECT 
            COALESCE(SUM(sii.carton_qty), 0) as cartons_sold,
            COALESCE(SUM(sii.pack_qty), 0) as packs_sold,
            COALESCE(SUM(sii.pcs_qty), 0) as pcs_sold,
            COALESCE(SUM(sii.line_total), 0) as gross_amount,
            COALESCE(SUM(sii.discount_amount), 0) as item_discount,
            COALESCE(SUM(
                CASE 
                    WHEN si.gross_amount > 0 
                    THEN (sii.line_total / si.gross_amount) * LEAST(si.gross_amount, si.extra_discount_amount)
                    ELSE 0 
                END
            ), 0) as extra_discount_share,
            COALESCE(SUM(
                CASE 
                    WHEN si.gross_amount > 0 AND si.credit_amount > 0 
                    THEN (sii.line_total / si.gross_amount) * si.credit_amount 
                    ELSE 0 
                END
            ), 0) as market_receivables
        FROM sales_invoice_items sii
        JOIN sales_invoices si ON sii.invoice_id = si.id
        JOIN products p ON sii.product_id = p.id
        WHERE p.supplier_id = ? 
          AND si.invoice_date >= ? AND si.invoice_date <= ? 
          AND si.status != 'cancelled'
    ", [$supId, $fromDate, $toDate]) ?: [];

    // 2. Returns (From formal sales returns + route settlement invoice returns)
    $returns = db_fetch_one("
        SELECT COALESCE(SUM(sri.amount), 0) as return_amount
        FROM sales_return_items sri
        JOIN sales_returns sr ON sri.sales_return_id = sr.id
        JOIN products p ON sri.product_id = p.id
        WHERE p.supplier_id = ? 
          AND sr.return_date >= ? AND sr.return_date <= ? 
          AND sr.status != 'rejected'
    ", [$supId, $fromDate, $toDate]) ?: [];

    $invReturns = db_fetch_one("
        SELECT COALESCE(SUM(
            CASE 
                WHEN si.gross_amount > 0 
                THEN (sii.line_total / si.gross_amount) * si.return_amount 
                ELSE 0 
            END
        ), 0) as inv_return_amount
        FROM sales_invoice_items sii
        JOIN sales_invoices si ON sii.invoice_id = si.id
        JOIN products p ON sii.product_id = p.id
        WHERE p.supplier_id = ? 
          AND si.invoice_date >= ? AND si.invoice_date <= ? 
          AND si.status != 'cancelled'
          AND si.return_amount > 0
    ", [$supId, $fromDate, $toDate]) ?: [];

    // 3. Cost of Goods Sold (COGS)
    $cogsRow = db_fetch_one("
        SELECT 
            COALESCE(SUM(
                sii.quantity * (
                    CASE 
                        WHEN p.purchase_piece_rate > 0 THEN p.purchase_piece_rate 
                        WHEN (p.carton_qty * p.pack_qty) > 0 THEN p.purchase_rate / (p.carton_qty * p.pack_qty)
                        WHEN p.carton_qty > 0 THEN p.purchase_rate / p.carton_qty 
                        ELSE p.purchase_rate 
                    END
                )
            ), 0) as total_cogs
        FROM sales_invoice_items sii
        JOIN sales_invoices si ON sii.invoice_id = si.id
        JOIN products p ON sii.product_id = p.id
        WHERE p.supplier_id = ? 
          AND si.invoice_date >= ? AND si.invoice_date <= ? 
          AND si.status != 'cancelled'
    ", [$supId, $fromDate, $toDate]) ?: [];

    $grossSales     = round((float)($sales['gross_amount'] ?? 0), 2);
    $itemDisc       = (float)($sales['item_discount'] ?? 0);
    $extraDisc      = (float)($sales['extra_discount_share'] ?? 0);
    $discountAmount = round($itemDisc + $extraDisc, 2);
    $retAmount      = round((float)($returns['return_amount'] ?? 0) + (float)($invReturns['inv_return_amount'] ?? 0), 2);
    $netSales       = max(0.0, round($grossSales - $discountAmount - $retAmount, 2));
    $cogs           = round((float)($cogsRow['total_cogs'] ?? 0), 2);
    $grossProfit    = round($netSales - $cogs, 2);
    $margin         = $netSales > 0 ? round(($grossProfit / $netSales) * 100, 2) : 0.0;

    return [
        'partner'            => $partner,
        'supplier_id'        => $supId,
        'gross_sales'        => $grossSales,
        'discount_amount'    => $discountAmount,
        'return_amount'      => $retAmount,
        'net_sales'          => $netSales,
        'cogs'               => $cogs,
        'gross_profit'       => $grossProfit,
        'profit_margin'      => $margin,
        'market_receivables' => round((float)($sales['market_receivables'] ?? 0), 2),
        'cartons_sold'       => (float)($sales['cartons_sold'] ?? 0),
        'pieces_sold'        => (float)($sales['pcs_sold'] ?? 0)
    ];
}

/**
 * Create a new Partner
 *
 * @param array $data
 * @return int New Partner ID
 */
function create_partner(array $data): int {
    $name = trim($data['partner_name'] ?? '');
    if (empty($name)) {
        throw new InvalidArgumentException("Partner name is required.");
    }

    $urduName = trim($data['urdu_name'] ?? '');
    $role = in_array($data['role'] ?? '', ['partner', 'managing_partner']) ? $data['role'] : 'partner';
    $supplierId = !empty($data['supplier_id']) ? (int)$data['supplier_id'] : null;
    $phone = trim($data['phone'] ?? '');
    $shareType = in_array($data['expense_share_type'] ?? '', ['equal', 'percentage', 'fixed']) ? $data['expense_share_type'] : 'equal';
    $shareVal = round((float)($data['expense_share_value'] ?? 0), 2);
    $profitShare = round((float)($data['profit_share_percentage'] ?? 0), 2);
    $openingBal = round((float)($data['opening_balance'] ?? 0), 2);
    $notes = trim($data['notes'] ?? '');
    $isActive = isset($data['is_active']) ? (int)(bool)$data['is_active'] : 1;

    // Generate unique code (e.g. PTR-XYZ or sequential PTR-0004)
    $cleanCodeSlug = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', substr($name, 0, 10)));
    $codeCandidate = 'PTR-' . ($cleanCodeSlug ?: 'NEW');
    $existing = (int)db_fetch_val("SELECT COUNT(*) FROM partners WHERE partner_code = ?", [$codeCandidate]);
    if ($existing > 0) {
        $codeCandidate = generate_document_number('PTR', 'partners', 'partner_code');
    }

    $stmt = db()->prepare("
        INSERT INTO partners (
            partner_code, partner_name, urdu_name, role, supplier_id,
            phone, current_balance, expense_share_type, expense_share_value,
            profit_share_percentage, opening_balance, notes, is_active,
            created_at, updated_at
        ) VALUES (
            ?, ?, ?, ?, ?,
            ?, ?, ?, ?,
            ?, ?, ?, ?,
            NOW(), NOW()
        )
    ");
    $stmt->execute([
        $codeCandidate, $name, $urduName, $role, $supplierId,
        $phone, 0.00, $shareType, $shareVal,
        $profitShare, $openingBal, $notes, $isActive
    ]);
    $partnerId = (int)db()->lastInsertId();

    // If opening balance was specified, record in partner_transactions for audit trail & balance history
    if ($openingBal != 0) {
        $isCredit = ($openingBal > 0);
        record_partner_transaction([
            'partner_id'       => $partnerId,
            'transaction_date' => date('Y-m-d'),
            'transaction_type' => $isCredit ? 'capital_added' : 'cash_drawn',
            'reference_type'   => 'opening_balance',
            'reference_id'     => $partnerId,
            'credit'           => $isCredit ? $openingBal : 0.00,
            'debit'            => !$isCredit ? abs($openingBal) : 0.00,
            'description'      => "Opening Balance Record"
        ]);
    }

    return $partnerId;
}

/**
 * Update an existing Partner
 *
 * @param int $id
 * @param array $data
 * @return bool
 */
function update_partner(int $id, array $data): bool {
    $existing = get_partner_by_id($id);
    if (!$existing) {
        throw new InvalidArgumentException("Partner not found.");
    }

    $name = trim($data['partner_name'] ?? $existing['partner_name']);
    if (empty($name)) {
        throw new InvalidArgumentException("Partner name cannot be empty.");
    }

    $urduName = array_key_exists('urdu_name', $data) ? trim($data['urdu_name']) : $existing['urdu_name'];
    $role = in_array($data['role'] ?? '', ['partner', 'managing_partner']) ? $data['role'] : $existing['role'];
    $supplierId = array_key_exists('supplier_id', $data) ? (!empty($data['supplier_id']) ? (int)$data['supplier_id'] : null) : $existing['supplier_id'];
    $phone = array_key_exists('phone', $data) ? trim($data['phone']) : $existing['phone'];
    $shareType = in_array($data['expense_share_type'] ?? '', ['equal', 'percentage', 'fixed']) ? $data['expense_share_type'] : $existing['expense_share_type'];
    $shareVal = array_key_exists('expense_share_value', $data) ? round((float)$data['expense_share_value'], 2) : (float)$existing['expense_share_value'];
    $profitShare = array_key_exists('profit_share_percentage', $data) ? round((float)$data['profit_share_percentage'], 2) : (float)$existing['profit_share_percentage'];
    $notes = array_key_exists('notes', $data) ? trim($data['notes']) : $existing['notes'];
    $isActive = array_key_exists('is_active', $data) ? (int)(bool)$data['is_active'] : (int)$existing['is_active'];

    $stmt = db()->prepare("
        UPDATE partners SET
            partner_name = ?,
            urdu_name = ?,
            role = ?,
            supplier_id = ?,
            phone = ?,
            expense_share_type = ?,
            expense_share_value = ?,
            profit_share_percentage = ?,
            notes = ?,
            is_active = ?,
            updated_at = NOW()
        WHERE id = ?
    ");
    return $stmt->execute([
        $name, $urduName, $role, $supplierId, $phone,
        $shareType, $shareVal, $profitShare, $notes, $isActive,
        $id
    ]);
}

/**
 * Recalculate a partner's chronological running balances and current ledger balance
 *
 * @param int $partnerId
 * @return float Audited net balance
 */
function recalculate_partner_balance(int $partnerId): float {
    $rows = db_fetch_all("
        SELECT id, debit, credit, running_balance
        FROM partner_transactions
        WHERE partner_id = ?
        ORDER BY transaction_date ASC, id ASC
    ", [$partnerId]);

    $running = 0.0;
    $stmtUpdateRow = db()->prepare("UPDATE partner_transactions SET running_balance = ? WHERE id = ?");

    foreach ($rows as $row) {
        $running = round($running + (float)$row['credit'] - (float)$row['debit'], 2);
        if (abs((float)$row['running_balance'] - $running) > 0.009) {
            $stmtUpdateRow->execute([$running, (int)$row['id']]);
        }
    }

    db()->prepare("UPDATE partners SET current_balance = ?, updated_at = NOW() WHERE id = ?")
        ->execute([$running, $partnerId]);

    return $running;
}

/**
 * Map a partner transaction type to its linked General Ledger journal reference_type
 *
 * @param string $txnType
 * @return string|null
 */
function get_partner_transaction_journal_ref_type(string $txnType): ?string {
    return match ($txnType) {
        'cash_drawn'          => 'partner_drawing',
        'sales_cash_handover' => 'sales_cash_handover',
        'cash_returned'       => 'partner_cash_received',
        default               => null,
    };
}

/**
 * Safely delete a Partner Khata transaction and roll back all linked balances & GL entries.
 * Recalculates chronological running_balance for all remaining entries of affected partners
 * (so deleting a past-date entry updates every subsequent row safely).
 *
 * @param int $txnId
 * @return array Summary of deleted transaction and updated balances
 * @throws Exception
 */
function delete_partner_transaction(int $txnId): array {
    $txn = db_fetch_one("
        SELECT pt.*, p.partner_name
        FROM partner_transactions pt
        JOIN partners p ON p.id = pt.partner_id
        WHERE pt.id = ?
    ", [$txnId]);

    if (!$txn) {
        throw new Exception("Partner transaction not found.");
    }

    // Expense-linked rows must be deleted/edited from Daily Expenses so splits & GL stay intact
    if ($txn['reference_type'] === 'expense' && !empty($txn['reference_id'])) {
        $expense = db_fetch_one("SELECT id, expense_number FROM expenses WHERE id = ?", [(int)$txn['reference_id']]);
        if ($expense) {
            throw new Exception(
                "Entry {$txn['transaction_number']} is linked to Daily Expense {$expense['expense_number']}. " .
                "Please edit or delete it from Daily Expenses so all partner splits and General Ledger entries roll back together."
            );
        }
    }

    $openedTxn = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $openedTxn = true;
    }

    try {
        $affectedPartnerIds = [(int)$txn['partner_id'] => true];
        $affectedAccountIds = [];
        $reversedJournalsCount = 0;

        // 1. Reverse any linked General Ledger journal entry (e.g. cash_drawn, sales_cash_handover, cash_returned)
        $jeRefType = get_partner_transaction_journal_ref_type((string)$txn['transaction_type']);
        if ($jeRefType !== null) {
            $jes = db_fetch_all("
                SELECT id FROM journal_entries
                WHERE reference_type = ? AND reference_id = ?
            ", [$jeRefType, $txnId]);

            foreach ($jes as $je) {
                $jeId = (int)$je['id'];
                $lines = db_fetch_all("SELECT DISTINCT account_id FROM journal_entry_lines WHERE journal_entry_id = ?", [$jeId]);
                foreach ($lines as $ln) {
                    $affectedAccountIds[(int)$ln['account_id']] = true;
                }
                db()->prepare("DELETE FROM journal_entry_lines WHERE journal_entry_id = ?")->execute([$jeId]);
                db()->prepare("DELETE FROM journal_entries WHERE id = ?")->execute([$jeId]);
                $reversedJournalsCount++;
            }
        }

        // 2. If this is an inter-partner settlement, also remove the paired counterpart row
        $pairedTxnNumber = null;
        if ($txn['transaction_type'] === 'inter_settlement' && $txn['reference_type'] === 'inter_partner_transfer' && !empty($txn['reference_id'])) {
            $isCreditRow = ((float)$txn['credit'] > 0);
            $matchCol    = $isCreditRow ? 'debit' : 'credit';
            $matchAmt    = $isCreditRow ? (float)$txn['credit'] : (float)$txn['debit'];

            $pairedCandidates = db_fetch_all("
                SELECT id, partner_id, transaction_number
                FROM partner_transactions
                WHERE partner_id = ?
                  AND transaction_type = 'inter_settlement'
                  AND reference_type = 'inter_partner_transfer'
                  AND reference_id = ?
                  AND transaction_date = ?
                  AND ABS({$matchCol} - ?) < 0.01
                  AND id != ?
            ", [
                (int)$txn['reference_id'],
                (int)$txn['partner_id'],
                $txn['transaction_date'],
                $matchAmt,
                $txnId
            ]);
            usort($pairedCandidates, fn($a, $b) => abs((int)$a['id'] - $txnId) <=> abs((int)$b['id'] - $txnId));
            $paired = $pairedCandidates[0] ?? null;

            if ($paired) {
                db()->prepare("DELETE FROM partner_transactions WHERE id = ?")->execute([(int)$paired['id']]);
                $affectedPartnerIds[(int)$paired['partner_id']] = true;
                $pairedTxnNumber = $paired['transaction_number'];
            }
        }

        // 3. Delete the target partner transaction
        db()->prepare("DELETE FROM partner_transactions WHERE id = ?")->execute([$txnId]);

        if ($txn['reference_type'] === 'opening_balance') {
            db()->prepare("UPDATE partners SET opening_balance = 0.00, updated_at = NOW() WHERE id = ?")
                ->execute([(int)$txn['partner_id']]);
        }

        // 4. Rebuild chronological running_balance & current_balance for all affected partners
        $updatedBalances = [];
        foreach (array_keys($affectedPartnerIds) as $pid) {
            $updatedBalances[$pid] = recalculate_partner_balance($pid);
        }

        // 5. Recalculate affected GL account balances (e.g. Cash / Bank / 3010)
        foreach (array_keys($affectedAccountIds) as $accId) {
            if (function_exists('recalculate_account_balance')) {
                recalculate_account_balance($accId);
            }
        }

        $amt = max((float)$txn['debit'], (float)$txn['credit']);
        $side = ((float)$txn['debit'] > 0) ? 'Debit' : 'Credit';
        $auditMsg = "Deleted partner entry {$txn['transaction_number']} ({$txn['partner_name']}, {$side} " .
            format_currency($amt) . " on {$txn['transaction_date']})" .
            ($pairedTxnNumber ? " + paired {$pairedTxnNumber}" : '') .
            ($reversedJournalsCount > 0 ? " + {$reversedJournalsCount} GL voucher(s) reversed" : '');
        if (function_exists('log_audit')) {
            log_audit('delete_partner_transaction', 'partner_transactions', $txnId, $auditMsg);
        }

        if ($openedTxn && db()->inTransaction()) {
            db()->commit();
        }

        return [
            'transaction_number'        => $txn['transaction_number'],
            'partner_id'                => (int)$txn['partner_id'],
            'partner_name'              => $txn['partner_name'],
            'new_balance'               => $updatedBalances[(int)$txn['partner_id']] ?? 0.0,
            'paired_transaction_number' => $pairedTxnNumber,
            'reversed_journals_count'   => $reversedJournalsCount,
            'reversed_accounts_count'   => count($affectedAccountIds),
        ];
    } catch (Exception $e) {
        if ($openedTxn && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}
