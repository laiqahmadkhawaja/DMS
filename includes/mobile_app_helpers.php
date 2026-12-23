<?php
/**
 * DMS - Mobile App Shared Approval & Ledger Integration Helpers
 * Reused by both Mobile App API (/modules/app/api.php) and Desktop ERP (/modules/delivery/).
 */

if (!defined('DMS_RUNNING')) {
    die('Direct access prohibited.');
}

require_once INCLUDES_PATH . '/accounting_functions.php';
require_once INCLUDES_PATH . '/inventory_functions.php';

/**
 * Whether current user is authorized to act as Head Office reviewer for Mobile handovers & recoveries.
 */
function can_review_field_approvals(): bool {
    return has_any_permission([
        'mobile_verify_cashier',
        'mobile_reports_view',
        'settlements_create',
        'payments_manage',
    ]);
}

/**
 * Approve & finalize a Salesman Delivery Run handover:
 * - Settles run invoices (splitting bill clearance cash vs excess customer balance credit)
 * - Records excess cash (> bill amount) as customer_payments + balanced AR credit GL
 * - Posts settlement double-entry GL & recalculates affected customer ledger balances
 * - Marks run completed & handover_status = 'approved'
 *
 * @throws Exception on validation or database error
 */
function finalize_delivery_run_approval(
    int $runId,
    float $cashReceived,
    string $remarks,
    int $reviewerUserId,
    int $cashAccountId = 0
): array {
    if ($runId <= 0) {
        throw new Exception('Invalid delivery run ID.');
    }

    $cashAccId = $cashAccountId > 0 ? $cashAccountId : resolve_default_cash_account_id();
    $startedTx = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $startedTx = true;
    }

    try {
        $run = db_fetch_one("SELECT * FROM delivery_runs WHERE id = ? FOR UPDATE", [$runId]);
        if (!$run) {
            throw new Exception('Delivery run not found.');
        }
        if (($run['status'] ?? '') === 'completed' || ($run['handover_status'] ?? '') === 'approved') {
            throw new Exception("Delivery run #{$run['run_number']} is already approved and completed.");
        }

        $bills = db_fetch_all("
            SELECT drb.*,
                   inv.invoice_number AS inv_number,
                   inv.net_amount AS inv_net_amount,
                   inv.customer_id AS inv_customer_id,
                   c.shop_name,
                   c.owner_name,
                   c.customer_code
            FROM delivery_run_bills drb
            LEFT JOIN sales_invoices inv ON inv.id = drb.invoice_id
            LEFT JOIN customers c ON c.id = COALESCE(inv.customer_id, drb.customer_id)
            WHERE drb.delivery_run_id = ?
            ORDER BY drb.stop_sequence ASC, drb.id ASC
        ", [$runId]);

        if (empty($bills)) {
            throw new Exception('No bills found in this delivery run.');
        }

        $totalInvoiced   = 0.0;
        $totalBillCash   = 0.0;
        $totalExcessCash = 0.0;
        $totalCredit     = 0.0;
        $totalReturns    = 0.0;
        $affectedCustIds = [];
        $invoicedItems   = [];
        $excessReceipts  = [];

        $stmtUpdBill = db()->prepare("
            UPDATE delivery_run_bills
            SET excess_collected = ?
            WHERE id = ?
        ");

        foreach ($bills as $b) {
            $invId = !empty($b['invoice_id']) ? (int)$b['invoice_id'] : 0;
            $custId = (int)($b['inv_customer_id'] ?: ($b['customer_id'] ?? 0));
            if ($custId > 0) {
                $affectedCustIds[$custId] = $custId;
            }

            $cashCollected = max(0.0, round((float)($b['cash_collected'] ?? 0), 2));
            $retValue      = max(0.0, round((float)($b['return_value'] ?? 0), 2));

            if ($invId > 0) {
                $billAmt = ($b['inv_net_amount'] !== null)
                    ? (float)$b['inv_net_amount']
                    : (float)($b['bill_amount'] ?? 0);
                $billAmt = max(0.0, round($billAmt, 2));

                $billClearCap = max(0.0, round($billAmt - $retValue, 2));
                $billCash     = min($cashCollected, $billClearCap);
                $excessCash   = max(0.0, round($cashCollected - $billCash, 2));
                $billCredit   = max(0.0, round($billClearCap - $billCash, 2));

                $totalInvoiced   += $billAmt;
                $totalBillCash   += $billCash;
                $totalExcessCash += $excessCash;
                $totalCredit     += $billCredit;
                $totalReturns    += $retValue;

                $invoicedItems[] = [
                    'run_bill_id'       => (int)$b['id'],
                    'invoice_id'        => $invId,
                    'invoice_number'    => (string)($b['inv_number'] ?: ($b['bill_number'] ?? "INV#{$invId}")),
                    'customer_id'       => $custId,
                    'shop_name'         => (string)($b['shop_name'] ?? "Customer #{$custId}"),
                    'bill_amount'       => $billAmt,
                    'cash_amount'       => $billCash,
                    'credit_amount'     => $billCredit,
                    'return_amount'     => $retValue,
                    'excess_cash'       => $excessCash,
                    'difference_amount' => round($billAmt - ($billCash + $billCredit + $retValue), 2),
                    'return_items_json' => $b['return_items_json'] ?? '',
                    'remarks'           => (string)($b['remarks'] ?? ''),
                ];
            } else {
                // Manual recovery sheet bill without invoice_id: collected cash posts to customer ledger recovery
                $excessCash = $cashCollected;
                $totalExcessCash += $excessCash;
            }

            $stmtUpdBill->execute([$excessCash, (int)$b['id']]);

            if ($excessCash > 0 && $custId > 0) {
                $excessReceipts[] = [
                    'customer_id'    => $custId,
                    'shop_name'      => (string)($b['shop_name'] ?? "Customer #{$custId}"),
                    'owner_name'     => (string)($b['owner_name'] ?? ''),
                    'customer_code'  => (string)($b['customer_code'] ?? ''),
                    'amount'         => $excessCash,
                    'invoice_number' => (string)($b['inv_number'] ?: ($b['bill_number'] ?? $run['run_number'])),
                ];
            }
        }

        $totalExpectedCash = round($totalBillCash + $totalExcessCash, 2);
        $diff = round($totalInvoiced - ($totalBillCash + $totalCredit + $totalReturns), 2);
        $settlementDate = date('Y-m-d');
        $existingSet = db_fetch_one("
            SELECT id, settlement_number, remarks
            FROM settlements
            WHERE delivery_run_id = ? AND COALESCE(remarks, '') NOT LIKE 'Direct Settlement%'
            LIMIT 1
        ", [$runId]);
        $setStatus = (abs($diff) <= 0.01) ? 'finalized' : 'reconciled';

        if ($existingSet) {
            $settlementId = (int)$existingSet['id'];
            $settlementNumber = (string)$existingSet['settlement_number'];
            db()->prepare("
                UPDATE settlements
                SET total_invoices_amount = ?, total_cash_received = ?, total_credit_given = ?,
                    total_returns_amount = ?, difference_amount = ?, status = ?,
                    remarks = ?, reconciled_by = ?, finalized_at = NOW(), updated_at = NOW()
                WHERE id = ?
            ")->execute([
                $totalInvoiced, $totalBillCash, $totalCredit,
                $totalReturns, $diff, $setStatus,
                $remarks, $reviewerUserId, $settlementId
            ]);
            db()->prepare("DELETE FROM settlement_items WHERE settlement_id = ?")->execute([$settlementId]);
        } else {
            $settlementNumber = generate_document_number(PREFIX_SETTLEMENT, 'settlements', 'settlement_number');
            db()->prepare("
                INSERT INTO settlements (
                    settlement_number, settlement_date, delivery_run_id, salesman_id, load_sheet_id,
                    total_invoices_amount, total_cash_received, total_credit_given, total_returns_amount,
                    difference_amount, status, remarks, created_by, reconciled_by, finalized_at, created_at
                ) VALUES (
                    ?, ?, ?, ?, ?,
                    ?, ?, ?, ?,
                    ?, ?, ?, ?, ?, NOW(), NOW()
                )
            ")->execute([
                $settlementNumber, $settlementDate, $runId, $run['salesman_id'], $run['load_sheet_id'],
                $totalInvoiced, $totalBillCash, $totalCredit, $totalReturns,
                $diff, $setStatus, $remarks, $reviewerUserId, $reviewerUserId
            ]);
            $settlementId = (int)db()->lastInsertId();
        }

        $settledInvIds = [];
        if (!empty($invoicedItems)) {
            $stmtItem = db()->prepare("
                INSERT INTO settlement_items (
                    settlement_id, invoice_id, customer_id, bill_amount,
                    cash_amount, credit_amount, return_amount, difference_amount, remarks, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ");
            $stmtUpdInv = db()->prepare("
                UPDATE sales_invoices
                SET paid_amount = ?, credit_amount = ?, return_amount = ?,
                    status = 'settled', reconciliation_status = 'settled', payment_status = ?, updated_at = NOW()
                WHERE id = ?
            ");
            $stmtRetStub = db()->prepare("
                INSERT INTO sales_returns (
                    return_number, invoice_id, customer_id, settlement_id, return_date,
                    total_amount, reason, condition_type, status, stock_settled, created_by, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, 'Route Return', 'saleable', 'processed', 0, ?, NOW())
            ");

            foreach ($invoicedItems as $vi) {
                $stmtItem->execute([
                    $settlementId, $vi['invoice_id'], $vi['customer_id'], $vi['bill_amount'],
                    $vi['cash_amount'], $vi['credit_amount'], $vi['return_amount'],
                    $vi['difference_amount'], $vi['remarks']
                ]);

                $payStatus = 'unpaid';
                if ($vi['cash_amount'] >= ($vi['bill_amount'] - $vi['return_amount'] - 0.01) && $vi['cash_amount'] > 0) {
                    $payStatus = 'paid';
                } elseif ($vi['cash_amount'] > 0) {
                    $payStatus = 'partial';
                }

                $stmtUpdInv->execute([
                    $vi['cash_amount'], $vi['credit_amount'], $vi['return_amount'],
                    $payStatus, $vi['invoice_id']
                ]);
                $settledInvIds[] = $vi['invoice_id'];

                if ($vi['return_amount'] > 0) {
                    $hasRet = db_fetch_val("SELECT id FROM sales_returns WHERE invoice_id = ? AND settlement_id = ? LIMIT 1", [$vi['invoice_id'], $settlementId]);
                    if (!$hasRet) {
                        $retNum = generate_document_number(PREFIX_RETURN, 'sales_returns', 'return_number');
                        $stmtRetStub->execute([
                            $retNum, $vi['invoice_id'], $vi['customer_id'], $settlementId,
                            $settlementDate, $vi['return_amount'], $reviewerUserId
                        ]);
                    }
                }
            }

            // Close related load sheet if all its non-cancelled invoices are now settled
            if (!empty($settledInvIds)) {
                $ph = implode(',', array_fill(0, count($settledInvIds), '?'));
                $candidateSheets = db_fetch_all("
                    SELECT DISTINCT load_sheet_id
                    FROM sales_invoices
                    WHERE id IN ({$ph}) AND load_sheet_id IS NOT NULL
                ", $settledInvIds);
                foreach ($candidateSheets as $cs) {
                    $lsId = (int)$cs['load_sheet_id'];
                    $pendingLs = (int)db_fetch_val("
                        SELECT COUNT(*) FROM sales_invoices
                        WHERE load_sheet_id = ? AND status NOT IN ('cancelled', 'settled')
                    ", [$lsId]);
                    if ($pendingLs === 0) {
                        db()->prepare("UPDATE load_sheets SET status = 'returned_closed', updated_at = NOW() WHERE id = ?")->execute([$lsId]);
                    }
                }
            }

            // Post balanced settlement GL only for bills that do not already have posted Sales/Invoice GL entries
            $existingJe = db_fetch_val("SELECT id FROM journal_entries WHERE reference_type = 'settlement' AND reference_id = ? LIMIT 1", [$settlementId]);
            $glItems = [];
            foreach ($invoicedItems as $vi) {
                $hasBillSalesGl = (bool)db_fetch_val("
                    SELECT id FROM journal_entries
                    WHERE is_posted = 1 AND reference_type IN ('invoice', 'sales_invoice') AND reference_id = ?
                    LIMIT 1
                ", [$vi['invoice_id']]);
                if (!$hasBillSalesGl) {
                    $glItems[] = $vi;
                }
            }
            $glCash    = round(array_sum(array_column($glItems, 'cash_amount')), 2);
            $glCredit  = round(array_sum(array_column($glItems, 'credit_amount')), 2);
            $glReturns = round(array_sum(array_column($glItems, 'return_amount')), 2);
            if (!$existingJe && ($glCash + $glCredit + $glReturns) > 0) {
                $journalLines = [];
                if ($glCash > 0) {
                    $journalLines[] = [
                        'account_id'  => $cashAccId,
                        'debit'       => $glCash,
                        'credit'      => 0.00,
                        'description' => "Cash collected from route handover #{$settlementNumber}"
                    ];
                }
                foreach ($glItems as $vi) {
                    if ($vi['credit_amount'] > 0 && $vi['customer_id'] > 0) {
                        $journalLines[] = [
                            'account_id'  => ACC_RECEIVABLES,
                            'debit'       => $vi['credit_amount'],
                            'credit'      => 0.00,
                            'party_type'  => 'customer',
                            'party_id'    => $vi['customer_id'],
                            'description' => "Route Credit - {$vi['invoice_number']} ({$vi['shop_name']}) [Settlement #{$settlementNumber}]"
                        ];
                    }
                }
                if ($glReturns > 0) {
                    $journalLines[] = [
                        'account_id'  => ACC_RETURNS,
                        'debit'       => $glReturns,
                        'credit'      => 0.00,
                        'description' => "Goods returns from route handover #{$settlementNumber}"
                    ];
                }
                $creditedAmt = round($glCash + $glCredit + $glReturns, 2);
                if ($creditedAmt > 0) {
                    $journalLines[] = [
                        'account_id'  => ACC_SALES,
                        'debit'       => 0.00,
                        'credit'      => $creditedAmt,
                        'description' => "Sales realized from route handover #{$settlementNumber}"
                    ];
                    post_journal_entry([
                        'entry_date'     => $settlementDate,
                        'reference_type' => 'settlement',
                        'reference_id'   => $settlementId,
                        'narration'      => "Mobile Handover Route Settlement #{$settlementNumber}"
                    ], $journalLines);
                }
            }
        }

        // Post excess cash collected over bill amount as Customer Balance Receipts (Udhaar recovery / Advance credit)
        $excessPaymentIds = [];
        if (!empty($excessReceipts)) {
            $stmtCp = db()->prepare("
                INSERT INTO customer_payments (
                    payment_number, payment_date, customer_id, salesman_id,
                    amount, discount_amount, payment_mode, account_id, reference_no,
                    remarks, created_by, created_at
                ) VALUES (
                    ?, ?, ?, ?,
                    ?, 0.00, 'cash', ?, ?,
                    ?, ?, NOW()
                )
            ");
            foreach ($excessReceipts as $er) {
                $payNum = generate_document_number(PREFIX_PAYMENT, 'customer_payments', 'payment_number');
                $custLabel = $er['shop_name'] . ($er['owner_name'] ? " - {$er['owner_name']}" : '');
                $cpNote = "Excess route collection on {$er['invoice_number']} saved to customer ledger [Run #{$run['run_number']}]";
                $stmtCp->execute([
                    $payNum, $settlementDate, $er['customer_id'], $run['salesman_id'],
                    $er['amount'], $cashAccId, $er['invoice_number'],
                    $cpNote, $reviewerUserId
                ]);
                $payId = (int)db()->lastInsertId();
                $excessPaymentIds[] = $payId;

                $cpLines = build_customer_receipt_journal_lines(
                    $er['customer_id'],
                    $custLabel,
                    $er['amount'],
                    0.00,
                    $cashAccId,
                    'cash',
                    $er['invoice_number']
                );
                post_journal_entry([
                    'entry_date'     => $settlementDate,
                    'reference_type' => 'cash_receipt',
                    'reference_id'   => $payId,
                    'narration'      => "Excess Route Payment ({$custLabel}) from {$er['invoice_number']}"
                ], $cpLines);
            }
        }

        // Record cash handover drawer entry
        $actualPhysicalCash = $cashReceived > 0 ? round($cashReceived, 2) : $totalExpectedCash;
        if ($actualPhysicalCash > 0) {
            $subNumber = generate_document_number('SUB', 'cash_submissions', 'submission_number');
            $shortage  = max(0.0, round($totalExpectedCash - $actualPhysicalCash, 2));
            $excess    = max(0.0, round($actualPhysicalCash - $totalExpectedCash, 2));
            db()->prepare("
                INSERT INTO cash_submissions (
                    submission_number, submission_date, salesman_id, settlement_id, amount,
                    cash_account_id, received_by, shortage_amount, excess_amount, remarks, created_at
                ) VALUES (
                    ?, ?, ?, ?, ?,
                    ?, ?, ?, ?, ?, NOW()
                )
            ")->execute([
                $subNumber, $settlementDate, $run['salesman_id'], $settlementId, $actualPhysicalCash,
                $cashAccId, $reviewerUserId, $shortage, $excess, $remarks
            ]);
        }

        // Recalculate balances for all customers touched by this run
        foreach ($affectedCustIds as $cid) {
            recalculate_customer_balance($cid);
        }

        // Mark run approved & completed
        db()->prepare("
            UPDATE delivery_runs
            SET status = 'completed',
                handover_status = 'approved',
                handover_reviewed_by = ?,
                handover_reviewed_at = NOW(),
                handover_notes = ?,
                updated_at = NOW()
            WHERE id = ?
        ")->execute([$reviewerUserId, $remarks, $runId]);

        log_audit(
            'approve_handover',
            'delivery_runs',
            (string)$runId,
            "Approved Handover for Run #{$run['run_number']} (Bill Cash: {$totalBillCash}, Excess Ledger Credit: {$totalExcessCash}, Physical: {$actualPhysicalCash}, Settlement #{$settlementNumber})"
        );

        if ($startedTx) {
            db()->commit();
        }

        return [
            'run_id'             => $runId,
            'run_number'         => $run['run_number'],
            'settlement_id'      => $settlementId,
            'settlement_number'  => $settlementNumber,
            'total_invoiced'     => $totalInvoiced,
            'total_cash'         => $totalBillCash,
            'total_excess_credit'=> $totalExcessCash,
            'total_credit'       => $totalCredit,
            'total_returns'      => $totalReturns,
            'physical_cash'      => $actualPhysicalCash,
            'difference'         => $diff,
            'status'             => $setStatus,
            'excess_payment_ids' => $excessPaymentIds,
        ];
    } catch (Throwable $e) {
        if ($startedTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

/**
 * Approve a pending field recovery submission and post customer_payments + balanced GL entry.
 *
 * @throws Exception on validation or database error
 */
function approve_field_recovery(
    int $recoveryId,
    int $reviewerUserId,
    int $overrideAccountId = 0,
    string $reviewNotes = ''
): array {
    if ($recoveryId <= 0) {
        throw new Exception('Invalid field recovery ID.');
    }

    $startedTx = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $startedTx = true;
    }

    try {
        $rec = db_fetch_one("
            SELECT fr.*, c.shop_name, c.owner_name, c.customer_code
            FROM field_recoveries fr
            JOIN customers c ON c.id = fr.customer_id
            WHERE fr.id = ?
            FOR UPDATE
        ", [$recoveryId]);
        if (!$rec) {
            throw new Exception('Field recovery entry not found.');
        }
        if (($rec['status'] ?? '') !== 'pending_approval') {
            throw new Exception("Recovery #{$rec['receipt_ref']} is already {$rec['status']}.");
        }

        $amount   = round((float)$rec['amount'], 2);
        $discount = round((float)$rec['discount_amount'], 2);
        $mode     = (string)($rec['payment_mode'] ?: 'cash');

        $accountId = $overrideAccountId > 0
            ? $overrideAccountId
            : ((int)$rec['account_id'] > 0
                ? (int)$rec['account_id']
                : ($mode === 'cash' ? resolve_default_cash_account_id() : resolve_default_bank_account_id()));

        $paymentNumber = generate_document_number(PREFIX_PAYMENT, 'customer_payments', 'payment_number');
        $noteParts = ["Field Recovery #{$rec['receipt_ref']}"];
        if (!empty($rec['notes'])) {
            $noteParts[] = $rec['notes'];
        }
        if ($reviewNotes !== '') {
            $noteParts[] = "Approved: {$reviewNotes}";
        }
        $finalNote = implode(' | ', $noteParts);

        db()->prepare("
            INSERT INTO customer_payments (
                payment_number, payment_date, customer_id, salesman_id,
                amount, discount_amount, payment_mode, account_id, reference_no,
                remarks, created_by, created_at
            ) VALUES (
                ?, ?, ?, ?,
                ?, ?, ?, ?, ?,
                ?, ?, NOW()
            )
        ")->execute([
            $paymentNumber,
            $rec['recovery_date'],
            $rec['customer_id'],
            !empty($rec['salesman_id']) ? (int)$rec['salesman_id'] : null,
            $amount,
            $discount,
            $mode,
            $accountId,
            $rec['reference_no'] ?: $rec['receipt_ref'],
            $finalNote,
            $reviewerUserId
        ]);
        $paymentId = (int)db()->lastInsertId();

        $custLabel = $rec['shop_name'] . ($rec['owner_name'] ? " - {$rec['owner_name']}" : '');
        $journalLines = build_customer_receipt_journal_lines(
            (int)$rec['customer_id'],
            $custLabel,
            $amount,
            $discount,
            $accountId,
            $mode
        );
        post_journal_entry([
            'entry_date'     => $rec['recovery_date'],
            'reference_type' => 'cash_receipt',
            'reference_id'   => $paymentId,
            'narration'      => "Approved Field Recovery #{$rec['receipt_ref']} ({$custLabel}) -> Receipt {$paymentNumber}"
        ], $journalLines);

        $newBalance = recalculate_customer_balance((int)$rec['customer_id']);

        db()->prepare("
            UPDATE field_recoveries
            SET status = 'approved',
                reviewed_by = ?,
                reviewed_at = NOW(),
                review_notes = ?,
                account_id = ?,
                customer_payment_id = ?
            WHERE id = ?
        ")->execute([$reviewerUserId, $reviewNotes, $accountId, $paymentId, $recoveryId]);

        log_audit(
            'approve_field_recovery',
            'field_recoveries',
            (string)$recoveryId,
            "Approved Field Recovery #{$rec['receipt_ref']} (Rs. {$amount}" . ($discount > 0 ? ", Disc: {$discount}" : '') . ") -> Payment #{$paymentNumber}"
        );

        if ($startedTx) {
            db()->commit();
        }

        return [
            'recovery_id'         => $recoveryId,
            'receipt_ref'         => $rec['receipt_ref'],
            'customer_payment_id' => $paymentId,
            'payment_number'      => $paymentNumber,
            'amount'              => $amount,
            'discount_amount'     => $discount,
            'customer_balance'    => $newBalance,
        ];
    } catch (Throwable $e) {
        if ($startedTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}
