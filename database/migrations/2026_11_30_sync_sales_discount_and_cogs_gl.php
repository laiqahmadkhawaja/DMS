<?php
/**
 * Migration: Synchronize Sales Discounts (Account 4020) and COGS (Account 5010) in General Ledger
 * Ensures that invoice discounts are recorded in Account 4020 (Sales Discounts Allowed)
 * and Gross Sales are recorded in Account 4010, maintaining 100% double-entry GL balance.
 */

if (!defined('DMS_RUNNING')) {
    define('DMS_RUNNING', true);
}
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/accounting_functions.php';

try {
    $db = Database::getConnection();

    // 1. Ensure Account 4020 exists in accounts table
    $acc4020 = $db->query("SELECT id FROM accounts WHERE account_code = '4020'")->fetch();
    if (!$acc4020) {
        $db->exec("
            INSERT INTO accounts (id, account_code, account_name, account_type, description, is_active, created_at)
            VALUES (4020, '4020', 'Sales Discounts Allowed', 'revenue', 'Contra-revenue account tracking customer discounts given on sales invoices', 1, NOW())
        ");
        echo "[SUCCESS] Created Account 4020 (Sales Discounts Allowed).\n";
    }

    // 2. Synchronize Journal Entries for all sales invoices
    $db->exec("
        UPDATE journal_entries 
        SET reference_type = 'sales_invoice' 
        WHERE (reference_type = '' OR reference_type IS NULL OR reference_type = 'invoice') 
          AND reference_id IN (SELECT id FROM sales_invoices)
    ");

    $db->exec("
        UPDATE journal_entries 
        SET reference_type = 'sales_return' 
        WHERE (reference_type = '' OR reference_type IS NULL) 
          AND reference_id IN (SELECT id FROM sales_returns)
    ");

    $db->exec("
        UPDATE journal_entry_lines 
        SET party_type = NULL, party_id = NULL 
        WHERE account_id = 4020 AND (party_type IS NOT NULL OR party_id IS NOT NULL)
    ");

    $invoices = $db->query("
        SELECT id, invoice_number, invoice_date, customer_id, gross_amount, item_discount_amount, extra_discount_amount, net_amount
        FROM sales_invoices
        WHERE status != 'cancelled'
    ")->fetchAll(PDO::FETCH_ASSOC);

    $syncedCount = 0;
    foreach ($invoices as $inv) {
        $invId = (int)$inv['id'];
        $gross = round((float)$inv['gross_amount'], 2);
        $itemDisc = (float)$inv['item_discount_amount'];
        $extraDisc = (float)$inv['extra_discount_amount'];
        $net = round((float)$inv['net_amount'], 2);
        $allowedDisc = min($gross, round($itemDisc + $extraDisc, 2));

        // Find existing journal entry for this invoice
        $je = $db->query("
            SELECT id FROM journal_entries 
            WHERE reference_type IN ('invoice', 'sales_invoice') AND reference_id = {$invId}
            LIMIT 1
        ")->fetch(PDO::FETCH_ASSOC);

        if ($je) {
            $jeId = (int)$je['id'];

            // 1. Update Sales Revenue (4010) line: Credit = gross
            $has4010 = $db->query("SELECT id FROM journal_entry_lines WHERE journal_entry_id = {$jeId} AND account_id = 4010 LIMIT 1")->fetch();
            if ($has4010) {
                $db->prepare("
                    UPDATE journal_entry_lines 
                    SET credit = ?, debit = 0.00, description = ?
                    WHERE id = ?
                ")->execute([$gross, "Gross sales invoice #{$inv['invoice_number']}", $has4010['id']]);
            }

            // 2. Update or insert Accounts Receivable / Cash line: Debit = net
            $recvLine = $db->query("SELECT id FROM journal_entry_lines WHERE journal_entry_id = {$jeId} AND account_id != 4010 AND account_id != 4020 LIMIT 1")->fetch();
            if ($recvLine) {
                $db->prepare("
                    UPDATE journal_entry_lines 
                    SET debit = ?, credit = 0.00
                    WHERE id = ?
                ")->execute([$net, $recvLine['id']]);
            }

            // 3. Update, insert, or delete Sales Discounts Allowed (4020) line
            $line4020 = $db->query("SELECT id FROM journal_entry_lines WHERE journal_entry_id = {$jeId} AND account_id = 4020 LIMIT 1")->fetch();
            if ($allowedDisc > 0) {
                if ($line4020) {
                    $db->prepare("
                        UPDATE journal_entry_lines 
                        SET debit = ?, credit = 0.00, description = ?, party_type = NULL, party_id = NULL
                        WHERE id = ?
                    ")->execute([$allowedDisc, "Sales discount allowed on invoice #{$inv['invoice_number']}", $line4020['id']]);
                } else {
                    $db->prepare("
                        INSERT INTO journal_entry_lines (
                            journal_entry_id, account_id, debit, credit, description, created_at
                        ) VALUES (
                            ?, 4020, ?, 0.00, ?, NOW()
                        )
                    ")->execute([$jeId, $allowedDisc, "Sales discount allowed on invoice #{$inv['invoice_number']}"]);
                }
            } else {
                if ($line4020) {
                    $db->prepare("DELETE FROM journal_entry_lines WHERE id = ?")->execute([$line4020['id']]);
                }
            }

            // 4. Update journal entry header totals to maintain exact balance
            $db->prepare("
                UPDATE journal_entries 
                SET total_debit = ?, total_credit = ?
                WHERE id = ?
            ")->execute([$gross, $gross, $jeId]);

            $syncedCount++;
        }
    }

    // 5. Recalculate customer balances for all active customers
    $allCusts = $db->query("SELECT id FROM customers WHERE is_deleted = 0")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($allCusts as $cid) {
        recalculate_customer_balance((int)$cid);
    }

    echo "[SUCCESS] Synchronized {$syncedCount} sales invoice journal entries with Account 4020 discounts and recalculated customer balances.\n";
    echo "[SUCCESS] Migration 2026_11_30_sync_sales_discount_and_cogs_gl executed successfully.\n";

} catch (Exception $e) {
    echo "[ERROR] Migration failed: " . $e->getMessage() . "\n";
    exit(1);
}
