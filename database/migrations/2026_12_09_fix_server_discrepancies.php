<?php
/**
 * One-Time Idempotent Cleanup Script (CLI + Authenticated Admin Browser):
 *   1. Cleans any unverified return stubs (stock_settled = 0) & residual "(Unverified item check-in)" stock movements.
 *   2. Hash Pan Shop (INV-2026-00077): Removes duplicate PAY-2026-00003 & compensating JV-2026-00068,
 *      restoring INV-2026-00077 to paid=2000.00, credit=560.00, status='partial'.
 *   3. Boss Pan Shop (INV-2026-00013 / RET-2026-00004): Reopens over-returned Rs. 660 return back to
 *      pending Rs. 330.00 check-in (matching SET-2026-00003), reverses its stock/load-sheet/delivery-run lines.
 *   4. Shahid Sweet & Bakers (INV-2026-00093 / RET-2026-00032): Reconciles Rs. 738.00 pack rounding down to
 *      Rs. 736.00 exact (matching SET-2026-00009: 740 cash + 736 return = 1,476).
 *
 * Usage:
 *   CLI:     php database/migrations/2026_12_09_fix_server_discrepancies.php
 *   Browser: Open /database/migrations/2026_12_09_fix_server_discrepancies.php while logged in with edit permissions
 */

if (!defined('DMS_RUNNING')) {
    define('DMS_RUNNING', true);
}
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/inventory_functions.php';
require_once __DIR__ . '/../../includes/accounting_functions.php';

$isCli = (PHP_SAPI === 'cli');
if (!$isCli) {
    require_once INCLUDES_PATH . '/auth.php';
    require_once INCLUDES_PATH . '/permission.php';
    require_login();
    require_permission('settlements_edit');
    header('Content-Type: text/plain; charset=utf-8');
}

$log = [];
$addLog = static function (string $msg) use (&$log): void {
    $log[] = $msg;
};

try {
    $addLog('=== Starting One-Time Server Discrepancy Cleanup ===');
    db()->beginTransaction();

    // ------------------------------------------------------------------
    // 1. Clean any unsettled return stubs & residual unverified movements
    // ------------------------------------------------------------------
    $pendingIds = array_map(
        static fn($r) => (int)$r['id'],
        db_fetch_all("SELECT id FROM sales_returns WHERE stock_settled = 0")
    );
    $affectedStockPairs = [];
    $deletedStubItems = 0;
    $deletedStubMovements = 0;

    if (!empty($pendingIds)) {
        $ph = implode(',', array_fill(0, count($pendingIds), '?'));
        foreach (db_fetch_all("
            SELECT DISTINCT product_id, warehouse_id
            FROM stock_movements
            WHERE reference_type = 'sales_return' AND reference_id IN ($ph)
        ", $pendingIds) as $p) {
            $k = (int)$p['product_id'] . ':' . (int)($p['warehouse_id'] ?: 1);
            $affectedStockPairs[$k] = [(int)$p['product_id'], (int)($p['warehouse_id'] ?: 1)];
        }

        $s1 = db()->prepare("DELETE FROM sales_return_items WHERE sales_return_id IN ($ph)");
        $s1->execute($pendingIds);
        $deletedStubItems = $s1->rowCount();

        $s2 = db()->prepare("DELETE FROM stock_movements WHERE reference_type = 'sales_return' AND reference_id IN ($ph)");
        $s2->execute($pendingIds);
        $deletedStubMovements = $s2->rowCount();
    }

    foreach (db_fetch_all("
        SELECT DISTINCT product_id, warehouse_id
        FROM stock_movements
        WHERE reference_type = 'sales_return' AND remarks LIKE '%(Unverified item check-in)%'
    ") as $p) {
        $k = (int)$p['product_id'] . ':' . (int)($p['warehouse_id'] ?: 1);
        $affectedStockPairs[$k] = [(int)$p['product_id'], (int)($p['warehouse_id'] ?: 1)];
    }
    $sUnv = db()->prepare("
        DELETE FROM stock_movements
        WHERE reference_type = 'sales_return' AND remarks LIKE '%(Unverified item check-in)%'
    ");
    $sUnv->execute();
    $deletedUnverifiedMovements = $sUnv->rowCount();

    $addLog("[1] Unsettled stubs checked: " . count($pendingIds)
        . " | stub items removed: {$deletedStubItems}"
        . " | stub movements removed: {$deletedStubMovements}"
        . " | residual unverified movements removed: {$deletedUnverifiedMovements}");

    // ------------------------------------------------------------------
    // 2. Hash Pan Shop (INV-2026-00077): PAY-2026-00003 + JV-2026-00068
    // ------------------------------------------------------------------
    $dupPay = db_fetch_one("SELECT * FROM customer_payments WHERE payment_number = 'PAY-2026-00003' LIMIT 1");
    $offsetJv = db_fetch_one("
        SELECT * FROM journal_entries
        WHERE entry_number = 'JV-2026-00068'
          AND reference_type = 'manual_journal'
        LIMIT 1
    ");
    $inv77 = db_fetch_one("SELECT * FROM sales_invoices WHERE invoice_number = 'INV-2026-00077' AND status != 'cancelled' LIMIT 1");

    if ($dupPay && $offsetJv && $inv77 && (int)$dupPay['customer_id'] === (int)$inv77['customer_id']) {
        $hashCustId = (int)$inv77['customer_id'];
        $dupPayId   = (int)$dupPay['id'];
        $offsetJeId = (int)$offsetJv['id'];

        $touchedAccounts = [(int)$dupPay['account_id'] => true, ACC_RECEIVABLES => true];

        // Delete JE for PAY-2026-00003
        $payJes = db_fetch_all("
            SELECT id FROM journal_entries
            WHERE reference_type = 'cash_receipt' AND reference_id = ?
        ", [$dupPayId]);
        foreach ($payJes as $pje) {
            foreach (db_fetch_all("SELECT DISTINCT account_id FROM journal_entry_lines WHERE journal_entry_id = ?", [(int)$pje['id']]) as $al) {
                $touchedAccounts[(int)$al['account_id']] = true;
            }
            db_execute("DELETE FROM journal_entry_lines WHERE journal_entry_id = ?", [(int)$pje['id']]);
            db_execute("DELETE FROM journal_entries WHERE id = ?", [(int)$pje['id']]);
        }

        // Delete PAY-2026-00003
        db_execute("DELETE FROM customer_payments WHERE id = ?", [$dupPayId]);

        // Delete JV-2026-00068
        foreach (db_fetch_all("SELECT DISTINCT account_id FROM journal_entry_lines WHERE journal_entry_id = ?", [$offsetJeId]) as $al) {
            $touchedAccounts[(int)$al['account_id']] = true;
        }
        db_execute("DELETE FROM journal_entry_lines WHERE journal_entry_id = ?", [$offsetJeId]);
        db_execute("DELETE FROM journal_entries WHERE id = ?", [$offsetJeId]);

        // Restore INV-2026-00077 from remaining valid payments (PAY-2026-00002 = 2000.00)
        $validPaid = round((float)db_fetch_val("
            SELECT COALESCE(SUM(amount + COALESCE(discount_amount, 0)), 0)
            FROM customer_payments
            WHERE customer_id = ? AND reference_no = 'INV-2026-00077'
        ", [$hashCustId]), 2);
        $invNet77  = round((float)$inv77['net_amount'], 2);
        $invRet77  = round((float)$inv77['return_amount'], 2);
        $newPaid77 = min($invNet77, $validPaid);
        $newCred77 = max(0.0, round($invNet77 - $newPaid77 - $invRet77, 2));
        $newStat77 = $newCred77 <= 0.01 ? 'paid' : ($newPaid77 + $invRet77 > 0 ? 'partial' : 'unpaid');

        db_execute("
            UPDATE sales_invoices
            SET paid_amount = ?, credit_amount = ?, payment_status = ?, updated_at = NOW()
            WHERE id = ?
        ", [$newPaid77, $newCred77, $newStat77, (int)$inv77['id']]);

        foreach (array_keys($touchedAccounts) as $aid) {
            recalculate_account_balance((int)$aid);
        }
        recalculate_customer_balance($hashCustId);

        $addLog("[2] Hash Pan Shop fixed: removed PAY-2026-00003 & JV-2026-00068; INV-2026-00077 set to paid={$newPaid77}, credit={$newCred77}, status={$newStat77}.");
    } else {
        $addLog("[2] Hash Pan Shop: already cleaned or PAY-2026-00003 / JV-2026-00068 not present (skipped).");
    }

    // ------------------------------------------------------------------
    // 3. Boss Pan Shop (INV-2026-00013 / RET-2026-00004): 660 -> pending 330
    // ------------------------------------------------------------------
    $inv13 = db_fetch_one("SELECT * FROM sales_invoices WHERE invoice_number = 'INV-2026-00013' AND status != 'cancelled' LIMIT 1");
    if ($inv13) {
        $inv13Id = (int)$inv13['id'];
        $si13Ret = round((float)db_fetch_val("
            SELECT COALESCE(SUM(return_amount), 0)
            FROM settlement_items
            WHERE invoice_id = ?
        ", [$inv13Id]), 2);
        $ret4 = db_fetch_one("
            SELECT * FROM sales_returns
            WHERE invoice_id = ? AND status != 'cancelled'
            ORDER BY id ASC LIMIT 1
        ", [$inv13Id]);

        $gap13 = round((float)$inv13['paid_amount'] + (float)$inv13['return_amount'] - (float)$inv13['net_amount'], 2);
        if ($ret4 && $si13Ret > 0 && $gap13 > 0.01 && abs((float)$ret4['total_amount'] - $si13Ret) > 0.01) {
            $ret4Id = (int)$ret4['id'];
            $oldRetAmt = round((float)$ret4['total_amount'], 2);

            // Reverse load_sheet_items returned_qty added by RET-2026-00004
            $linkedLs13 = (int)db_fetch_val("
                SELECT COALESCE(inv.load_sheet_id, lso.load_sheet_id)
                FROM sales_invoices inv
                LEFT JOIN load_sheet_orders lso ON inv.order_id = lso.order_id
                WHERE inv.id = ? LIMIT 1
            ", [$inv13Id]);
            $ret4Items = db_fetch_all("SELECT * FROM sales_return_items WHERE sales_return_id = ?", [$ret4Id]);
            if ($linkedLs13 > 0 && !empty($ret4Items)) {
                foreach ($ret4Items as $rIt) {
                    $pInfo = db_fetch_one("SELECT carton_qty, pack_qty FROM products WHERE id = ?", [(int)$rIt['product_id']]);
                    $pPerC = max(1.0, (float)($pInfo['carton_qty'] ?? 1));
                    $pcPerP = max(1.0, (float)($pInfo['pack_qty'] ?? 1));
                    $ctnEq = (float)$rIt['carton_qty'] + ((float)$rIt['pack_qty'] / $pPerC) + ((float)$rIt['pcs_qty'] / ($pPerC * $pcPerP));
                    db_execute("
                        UPDATE load_sheet_items
                        SET returned_qty = GREATEST(0, ROUND(returned_qty - ?, 4))
                        WHERE load_sheet_id = ? AND product_id = ?
                    ", [$ctnEq, $linkedLs13, (int)$rIt['product_id']]);
                }
            }

            // Collect affected stock products & remove over-returned items/movements
            foreach (db_fetch_all("
                SELECT DISTINCT product_id, warehouse_id
                FROM stock_movements
                WHERE reference_type = 'sales_return' AND reference_id = ?
            ", [$ret4Id]) as $p) {
                $k = (int)$p['product_id'] . ':' . (int)($p['warehouse_id'] ?: 1);
                $affectedStockPairs[$k] = [(int)$p['product_id'], (int)($p['warehouse_id'] ?: 1)];
            }
            db_execute("DELETE FROM stock_movements WHERE reference_type = 'sales_return' AND reference_id = ?", [$ret4Id]);
            db_execute("DELETE FROM sales_return_items WHERE sales_return_id = ?", [$ret4Id]);

            // Reset sales_returns row to pending check-in at settlement target (330.00)
            db_execute("
                UPDATE sales_returns
                SET total_amount = ?, stock_settled = 0, updated_at = NOW()
                WHERE id = ?
            ", [$si13Ret, $ret4Id]);

            // Reverse delivery_run_bills increment so re-settling adds 330.00 cleanly
            db_execute("
                UPDATE delivery_run_bills
                SET return_value = GREATEST(0, ROUND(return_value - ?, 2))
                WHERE invoice_id = ?
            ", [$oldRetAmt, $inv13Id]);

            // Sync INV-2026-00013 financials
            $newCred13 = max(0.0, round((float)$inv13['net_amount'] - (float)$inv13['paid_amount'] - $si13Ret, 2));
            $newStat13 = $newCred13 <= 0.01 ? 'paid' : 'partial';
            db_execute("
                UPDATE sales_invoices
                SET return_amount = ?, credit_amount = ?, payment_status = ?, updated_at = NOW()
                WHERE id = ?
            ", [$si13Ret, $newCred13, $newStat13, $inv13Id]);

            $addLog("[3] Boss Pan Shop fixed: {$ret4['return_number']} (INV-2026-00013) reopened to stock_settled=0 with target={$si13Ret}; stock/load-sheet/delivery-run reversed for accurate physical check-in.");
        } else {
            $addLog("[3] Boss Pan Shop (INV-2026-00013): already reconciled (skipped).");
        }
    }

    // ------------------------------------------------------------------
    // 4. Shahid Sweet & Bakers (INV-2026-00093 / RET-2026-00032): 738 -> 736
    // ------------------------------------------------------------------
    $inv93 = db_fetch_one("SELECT * FROM sales_invoices WHERE invoice_number = 'INV-2026-00093' AND status != 'cancelled' LIMIT 1");
    if ($inv93) {
        $inv93Id = (int)$inv93['id'];
        $si93Ret = round((float)db_fetch_val("
            SELECT COALESCE(SUM(return_amount), 0)
            FROM settlement_items
            WHERE invoice_id = ?
        ", [$inv93Id]), 2);
        $ret32 = db_fetch_one("
            SELECT * FROM sales_returns
            WHERE invoice_id = ? AND status != 'cancelled'
            ORDER BY id ASC LIMIT 1
        ", [$inv93Id]);

        if ($ret32 && $si93Ret > 0 && abs((float)$ret32['total_amount'] - $si93Ret) > 0.01) {
            $ret32Id = (int)$ret32['id'];
            $ret32Items = db_fetch_all("SELECT * FROM sales_return_items WHERE sales_return_id = ?", [$ret32Id]);
            if (count($ret32Items) === 1 && (float)$ret32Items[0]['quantity'] > 0) {
                $item0 = $ret32Items[0];
                $newUnitRate = round($si93Ret / (float)$item0['quantity'], 2);
                db_execute("
                    UPDATE sales_return_items
                    SET rate = ?, discount_percent = 0.00, amount = ?
                    WHERE id = ?
                ", [$newUnitRate, $si93Ret, (int)$item0['id']]);

                $sm93 = db_fetch_one("
                    SELECT * FROM stock_movements
                    WHERE reference_type = 'sales_return' AND reference_id = ? AND product_id = ?
                    ORDER BY id ASC LIMIT 1
                ", [$ret32Id, (int)$item0['product_id']]);
                if ($sm93) {
                    $qtyIn = (float)$sm93['qty_in'];
                    $newPieceCost = $qtyIn > 0 ? round($si93Ret / $qtyIn, 6) : 0;
                    db_execute("
                        UPDATE stock_movements
                        SET unit_cost = ?, total_cost = ?
                        WHERE id = ?
                    ", [$newPieceCost, $si93Ret, (int)$sm93['id']]);
                    $k = (int)$sm93['product_id'] . ':' . (int)($sm93['warehouse_id'] ?: 1);
                    $affectedStockPairs[$k] = [(int)$sm93['product_id'], (int)($sm93['warehouse_id'] ?: 1)];
                }

                db_execute("UPDATE sales_returns SET total_amount = ?, updated_at = NOW() WHERE id = ?", [$si93Ret, $ret32Id]);
                db_execute("UPDATE delivery_run_bills SET return_value = ? WHERE invoice_id = ?", [$si93Ret, $inv93Id]);
                $newCred93 = max(0.0, round((float)$inv93['net_amount'] - (float)$inv93['paid_amount'] - $si93Ret, 2));
                $newStat93 = $newCred93 <= 0.01 ? 'paid' : 'partial';
                db_execute("
                    UPDATE sales_invoices
                    SET return_amount = ?, credit_amount = ?, payment_status = ?, updated_at = NOW()
                    WHERE id = ?
                ", [$si93Ret, $newCred93, $newStat93, $inv93Id]);

                $addLog("[4] Shahid Sweet & Bakers fixed: {$ret32['return_number']} (INV-2026-00093) adjusted from " . number_format((float)$ret32['total_amount'], 2) . " to {$si93Ret} exact (rate={$newUnitRate}).");
            } else {
                $addLog("[4] Shahid Sweet & Bakers (INV-2026-00093): unexpected item layout, skipped manual touch.");
            }
        } else {
            $addLog("[4] Shahid Sweet & Bakers (INV-2026-00093): already reconciled at {$si93Ret} (skipped).");
        }
    }

    // Recalculate all touched stock balances
    foreach ($affectedStockPairs as [$pid, $wid]) {
        recalculate_stock_balance($pid, $wid);
    }
    $addLog('[5] Stock balances recalculated for ' . count($affectedStockPairs) . ' product-warehouse pairs.');

    db()->commit();
    $addLog('=== Cleanup Completed Successfully ===');

    echo implode("\n", $log) . "\n";
} catch (Throwable $e) {
    if (db()->inTransaction()) {
        db()->rollBack();
    }
    if (!$isCli) {
        http_response_code(500);
    }
    echo implode("\n", $log) . "\nERROR: " . $e->getMessage() . "\n";
    exit(1);
}
