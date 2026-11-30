<?php
/**
 * Migration: Repair Ledger Integrity, Missing ENUM Values, Cancelled Invoice JVs,
 * Account 4020 Party Tagging, Edited Invoice JVs, and Customer / GL Balances.
 *
 * Completely idempotent and safe to run on both localhost and production server
 * without modifying any stock_balances or stock_movements quantities.
 */

if (!defined('DMS_RUNNING')) {
    define('DMS_RUNNING', true);
}
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/accounting_functions.php';

try {
    $db = Database::getConnection();

    // 1. Expand ENUMs (Note: DDL causes implicit commit in MySQL, so run BEFORE transaction)
    echo "--- 1. Updating reference_type ENUMs on journal_entries and stock_movements ---\n";
    $db->exec("
        ALTER TABLE journal_entries 
        MODIFY COLUMN reference_type ENUM(
            'opening',
            'sales_invoice',
            'invoice',
            'sales_return',
            'purchase_return',
            'settlement',
            'cash_receipt',
            'supplier_payment',
            'grn',
            'expense',
            'manual_journal',
            'stock_adjustment',
            'partner_drawing',
            'sales_cash_handover',
            'partner_cash_received'
        ) NOT NULL DEFAULT 'manual_journal'
    ");

    $db->exec("
        ALTER TABLE stock_movements 
        MODIFY COLUMN reference_type ENUM(
            'opening',
            'grn',
            'load_sheet',
            'sales_invoice',
            'invoice',
            'sales_return',
            'purchase_return',
            'adjustment',
            'transfer'
        ) NOT NULL
    ");
    echo "Updated journal_entries & stock_movements reference_type ENUMs.\n\n";

    $db->beginTransaction();

    // 2. Normalize legacy empty/NULL reference_type in journal_entries
    echo "--- 2. Normalizing legacy reference_type values ---\n";
    $retFixed = $db->exec("
        UPDATE journal_entries je
        SET je.reference_type = 'sales_return'
        WHERE (je.reference_type = '' OR je.reference_type IS NULL)
          AND (
              je.narration LIKE '%Sales Return%'
              OR EXISTS (
                  SELECT 1 FROM journal_entry_lines jel
                  WHERE jel.journal_entry_id = je.id
                    AND (jel.description LIKE '%Sales Return%' OR jel.description LIKE '%#RET-%')
              )
          )
    ");

    $invFixed = $db->exec("
        UPDATE journal_entries je
        SET je.reference_type = 'sales_invoice'
        WHERE (je.reference_type = '' OR je.reference_type IS NULL OR je.reference_type = 'invoice')
          AND (
              je.narration LIKE '%Sale Invoice%'
              OR EXISTS (
                  SELECT 1 FROM journal_entry_lines jel
                  WHERE jel.journal_entry_id = je.id
                    AND jel.description LIKE '%invoice #INV-%'
              )
          )
    ");
    echo "Normalized JVs: sales_return={$retFixed}, sales_invoice={$invFixed}.\n\n";

    // Also normalize empty reference_type in stock_movements for sales_dispatch rows
    $smFixed = $db->exec("
        UPDATE stock_movements
        SET reference_type = 'invoice'
        WHERE (reference_type = '' OR reference_type IS NULL)
          AND movement_type = 'sales_dispatch'
    ");
    echo "Normalized stock_movements (sales_dispatch -> invoice): {$smFixed}.\n\n";

    // 3. Remove orphaned Journal Entries belonging to cancelled sales_invoices
    echo "--- 3. Cleaning orphaned Journal Entries for cancelled invoices ---\n";
    $cancelledInvoices = $db->query("
        SELECT id, invoice_number, customer_id
        FROM sales_invoices
        WHERE status = 'cancelled'
        ORDER BY id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $deletedJeCount = 0;
    $stmtFindCancelJe = $db->prepare("
        SELECT je.id, je.entry_number
        FROM journal_entries je
        WHERE je.reference_id = ?
          AND (
              je.reference_type IN ('sales_invoice', 'invoice')
              OR (
                  (je.reference_type = '' OR je.reference_type IS NULL)
                  AND (
                      je.narration LIKE ?
                      OR EXISTS (
                          SELECT 1 FROM journal_entry_lines jel
                          WHERE jel.journal_entry_id = je.id AND jel.description LIKE ?
                      )
                  )
              )
          )
    ");
    $stmtDelJe = $db->prepare("DELETE FROM journal_entries WHERE id = ?");

    foreach ($cancelledInvoices as $ci) {
        $pattern = "%#{$ci['invoice_number']}%";
        $stmtFindCancelJe->execute([(int)$ci['id'], $pattern, $pattern]);
        $orphans = $stmtFindCancelJe->fetchAll(PDO::FETCH_ASSOC);
        foreach ($orphans as $oJe) {
            $stmtDelJe->execute([(int)$oJe['id']]);
            $deletedJeCount++;
            echo "Deleted orphaned JE #{$oJe['id']} ({$oJe['entry_number']}) for cancelled {$ci['invoice_number']}.\n";
        }
    }
    echo "Total cancelled-invoice JVs deleted: {$deletedJeCount}.\n\n";

    // 4. Clear customer party tagging from Account 4020 (Sales Discounts Allowed)
    echo "--- 4. Removing erroneous customer party tags from Account 4020 (Sales Discounts Allowed) ---\n";
    $cleared4020 = $db->exec("
        UPDATE journal_entry_lines
        SET party_type = NULL, party_id = NULL
        WHERE account_id = 4020 AND (party_type IS NOT NULL OR party_id IS NOT NULL)
    ");
    echo "Cleared customer party tags from {$cleared4020} discount line(s).\n\n";

    // 5. Reconcile active sales_invoices whose JVs drifted after edit (e.g. INV-2026-00038)
    echo "--- 5. Synchronizing active invoice JVs with sales_invoices totals ---\n";
    $activeInvoices = $db->query("
        SELECT id, invoice_number, gross_amount, item_discount_amount, extra_discount_amount, net_amount
        FROM sales_invoices
        WHERE status != 'cancelled'
        ORDER BY id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $syncedInvCount = 0;
    foreach ($activeInvoices as $inv) {
        $invId = (int)$inv['id'];
        $gross = round((float)$inv['gross_amount'], 2);
        $net   = round((float)$inv['net_amount'], 2);
        $disc  = min($gross, round((float)$inv['item_discount_amount'] + (float)$inv['extra_discount_amount'], 2));

        $je = $db->prepare("
            SELECT id FROM journal_entries
            WHERE reference_type IN ('sales_invoice', 'invoice') AND reference_id = ?
            LIMIT 1
        ");
        $je->execute([$invId]);
        $jeRow = $je->fetch(PDO::FETCH_ASSOC);
        if (!$jeRow) {
            continue;
        }
        $jeId = (int)$jeRow['id'];

        $lines = $db->prepare("SELECT id, account_id, debit, credit FROM journal_entry_lines WHERE journal_entry_id = ?");
        $lines->execute([$jeId]);
        $jeLines = $lines->fetchAll(PDO::FETCH_ASSOC);

        $cur4010 = 0.0; $cur4020 = 0.0; $curRecv = 0.0;
        $id4010 = null; $id4020 = null; $idRecv = null;
        foreach ($jeLines as $l) {
            $aid = (int)$l['account_id'];
            if ($aid === 4010) {
                $cur4010 = (float)$l['credit'];
                $id4010 = (int)$l['id'];
            } elseif ($aid === 4020) {
                $cur4020 = (float)$l['debit'];
                $id4020 = (int)$l['id'];
            } else {
                $curRecv = (float)$l['debit'];
                $idRecv = (int)$l['id'];
            }
        }

        if (abs($cur4010 - $gross) > 0.01 || abs($curRecv - $net) > 0.01 || abs($cur4020 - $disc) > 0.01) {
            if ($id4010) {
                $db->prepare("UPDATE journal_entry_lines SET debit = 0.00, credit = ? WHERE id = ?")->execute([$gross, $id4010]);
            }
            if ($idRecv) {
                $db->prepare("UPDATE journal_entry_lines SET debit = ?, credit = 0.00 WHERE id = ?")->execute([$net, $idRecv]);
            }
            if ($disc > 0) {
                if ($id4020) {
                    $db->prepare("UPDATE journal_entry_lines SET debit = ?, credit = 0.00, party_type = NULL, party_id = NULL WHERE id = ?")
                        ->execute([$disc, $id4020]);
                } else {
                    $db->prepare("INSERT INTO journal_entry_lines (journal_entry_id, account_id, debit, credit, description, party_type, party_id, created_at) VALUES (?, 4020, ?, 0.00, ?, NULL, NULL, NOW())")
                        ->execute([$jeId, $disc, "Sales discount allowed on invoice #{$inv['invoice_number']}"]);
                }
            } elseif ($id4020) {
                $db->prepare("DELETE FROM journal_entry_lines WHERE id = ?")->execute([$id4020]);
            }

            $db->prepare("UPDATE journal_entries SET reference_type = 'sales_invoice', total_debit = ?, total_credit = ? WHERE id = ?")
                ->execute([$gross, $gross, $jeId]);
            $syncedInvCount++;
            echo "Synced JV #{$jeId} for {$inv['invoice_number']} (Gross: {$gross}, Net: {$net}, Disc: {$disc}).\n";
        }
    }
    echo "Total active invoice JVs synchronized: {$syncedInvCount}.\n\n";

    // 6. Repair return_amount / credit_amount / payment_status on invoices with processed sales_returns
    echo "--- 6. Repairing invoice return_amount & payment_status from sales_returns ---\n";
    $retInvs = $db->query("
        SELECT DISTINCT si.id, si.invoice_number, si.net_amount, si.paid_amount, si.return_amount, si.credit_amount, si.payment_status
        FROM sales_invoices si
        WHERE si.return_amount > 0
           OR EXISTS (SELECT 1 FROM sales_returns sr WHERE sr.invoice_id = si.id AND sr.status = 'processed')
    ")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($retInvs as $ri) {
        $sumStmt = $db->prepare("SELECT COALESCE(SUM(total_amount), 0) FROM sales_returns WHERE invoice_id = ? AND status = 'processed'");
        $sumStmt->execute([(int)$ri['id']]);
        $sumReturns = round((float)$sumStmt->fetchColumn(), 2);

        $invNet  = (float)$ri['net_amount'];
        $invPaid = (float)$ri['paid_amount'];
        $newCredit = max(0.0, round($invNet - $invPaid - $sumReturns, 2));
        $covered = round($invPaid + $sumReturns, 2);
        $newStatus = ($covered >= $invNet) ? 'paid' : ($covered > 0 ? 'partial' : 'unpaid');

        if (abs((float)$ri['return_amount'] - $sumReturns) > 0.01
            || abs((float)$ri['credit_amount'] - $newCredit) > 0.01
            || $ri['payment_status'] !== $newStatus) {
            $db->prepare("UPDATE sales_invoices SET return_amount = ?, credit_amount = ?, payment_status = ?, updated_at = NOW() WHERE id = ?")
                ->execute([$sumReturns, $newCredit, $newStatus, (int)$ri['id']]);
            echo "Fixed {$ri['invoice_number']}: return={$sumReturns}, credit={$newCredit}, status={$newStatus}.\n";
        }
    }
    echo "\n";

    // 7. Re-audit previous_balance on non-cancelled invoices chronologically
    echo "--- 7. Auditing previous_balance on non-cancelled sales_invoices ---\n";
    $allValidInvs = $db->query("
        SELECT id, invoice_number, invoice_date, customer_id, load_sheet_id, previous_balance
        FROM sales_invoices
        WHERE status != 'cancelled'
        ORDER BY invoice_date ASC, id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $prevFixed = 0;
    foreach ($allValidInvs as $inv) {
        $cid = (int)$inv['customer_id'];
        $invId = (int)$inv['id'];

        $hasOJ = (bool)db_fetch_val("
            SELECT jel.id FROM journal_entry_lines jel
            JOIN journal_entries je ON je.id = jel.journal_entry_id
            WHERE jel.party_type = 'customer' AND jel.party_id = ? AND je.reference_type = 'opening' AND je.is_posted = 1
        ", [$cid]);
        $baseOpening = (!$hasOJ) ? (float)db_fetch_val("SELECT opening_balance FROM customers WHERE id = ?", [$cid]) : 0.0;

        $invJe = db_fetch_one("
            SELECT je.id, je.entry_date
            FROM journal_entries je
            WHERE je.is_posted = 1
              AND (
                  (je.reference_type IN ('sales_invoice', 'invoice') AND je.reference_id = ?)
                  OR (je.reference_type = 'settlement' AND je.reference_id IN (SELECT settlement_id FROM settlement_items WHERE invoice_id = ?))
              )
            ORDER BY je.id ASC LIMIT 1
        ", [$invId, $invId]);

        if (!$invJe) {
            continue;
        }

        $preDebits = (float)db_fetch_val("
            SELECT COALESCE(SUM(jel.debit), 0)
            FROM journal_entry_lines jel
            JOIN journal_entries je ON je.id = jel.journal_entry_id
            WHERE jel.party_type = 'customer' AND jel.party_id = ? AND je.is_posted = 1
              AND (je.entry_date < ? OR (je.entry_date = ? AND je.id < ?))
        ", [$cid, $invJe['entry_date'], $invJe['entry_date'], (int)$invJe['id']]);

        $preCredits = (float)db_fetch_val("
            SELECT COALESCE(SUM(jel.credit), 0)
            FROM journal_entry_lines jel
            JOIN journal_entries je ON je.id = jel.journal_entry_id
            WHERE jel.party_type = 'customer' AND jel.party_id = ? AND je.is_posted = 1
              AND (je.entry_date < ? OR (je.entry_date = ? AND je.id < ?))
        ", [$cid, $invJe['entry_date'], $invJe['entry_date'], (int)$invJe['id']]);

        $truePrev = round($baseOpening + $preDebits - $preCredits, 2);
        $oldPrev  = $inv['previous_balance'] !== null ? (float)$inv['previous_balance'] : null;

        if ($oldPrev === null || abs($oldPrev - $truePrev) > 0.01) {
            $db->prepare("UPDATE sales_invoices SET previous_balance = ? WHERE id = ?")->execute([$truePrev, $invId]);
            $prevFixed++;
            echo "Updated {$inv['invoice_number']} previous_balance: " . ($oldPrev ?? 'NULL') . " -> {$truePrev}.\n";
        }
    }
    echo "Updated previous_balance on {$prevFixed} invoice(s).\n\n";

    // 8. Recalculate ALL active customers' current_balance
    echo "--- 8. Recalculating all customer balances ---\n";
    $custRows = $db->query("SELECT id, shop_name, current_balance FROM customers WHERE is_deleted = 0 ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    $custChanged = 0;
    foreach ($custRows as $cr) {
        $oldBal = (float)$cr['current_balance'];
        $newBal = recalculate_customer_balance((int)$cr['id']);
        if (abs($newBal - $oldBal) > 0.01) {
            $custChanged++;
            echo "  [FIXED] Cust#{$cr['id']} {$cr['shop_name']}: {$oldBal} -> {$newBal}\n";
        }
    }
    echo "Checked " . count($custRows) . " customers; updated {$custChanged}.\n\n";

    // 9. Recalculate ALL GL accounts' current_balance
    echo "--- 9. Recalculating all GL account balances ---\n";
    $accRows = $db->query("SELECT id, account_code, account_name, current_balance FROM accounts ORDER BY account_code ASC")->fetchAll(PDO::FETCH_ASSOC);
    $accChanged = 0;
    foreach ($accRows as $ar) {
        $oldAccBal = (float)$ar['current_balance'];
        $newAccBal = recalculate_account_balance((int)$ar['id']);
        if (abs($newAccBal - $oldAccBal) > 0.01) {
            $accChanged++;
            echo "  [FIXED] Acct {$ar['account_code']} ({$ar['account_name']}): {$oldAccBal} -> {$newAccBal}\n";
        }
    }
    echo "Checked " . count($accRows) . " accounts; updated {$accChanged}.\n\n";

    // 10. Double-Entry GL Verification
    $glCheck = $db->query("SELECT COALESCE(SUM(debit),0) as d, COALESCE(SUM(credit),0) as c FROM journal_entry_lines")->fetch(PDO::FETCH_ASSOC);
    $totD = round((float)$glCheck['d'], 2);
    $totC = round((float)$glCheck['c'], 2);
    echo "GL Double-Entry Verification: Total Debit = {$totD} | Total Credit = {$totC}\n";
    if (abs($totD - $totC) > 0.01) {
        throw new Exception("General Ledger is unbalanced (Debit={$totD}, Credit={$totC})! Rolling back.");
    }

    $db->commit();
    echo "\n[SUCCESS] All customer ledgers, invoice JVs, ENUMs, and GL balances repaired cleanly.\n";

} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    echo "[ERROR] Migration failed: " . $e->getMessage() . "\n";
    if (php_sapi_name() === 'cli') {
        exit(1);
    }
    throw $e;
}
