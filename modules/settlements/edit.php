<?php
/**
 * DMS - Distribution Management System
 * Route Settlements & Daily Reconciliation - Edit Settlement
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';
require_once INCLUDES_PATH . '/inventory_functions.php';
require_once INCLUDES_PATH . '/accounting_functions.php';

require_login();
require_permission('settlements_edit');
ensure_settlement_discount_columns();

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    set_flash('danger', 'Invalid settlement ID.');
    redirect(APP_URL . '/modules/settlements/index.php');
}

$settlement = db_fetch_one("
    SELECT 
        st.*,
        s.salesman_name,
        dr.run_number,
        ls.load_number
    FROM settlements st
    JOIN salesmen s ON st.salesman_id = s.id
    LEFT JOIN delivery_runs dr ON st.delivery_run_id = dr.id
    LEFT JOIN load_sheets ls ON st.load_sheet_id = ls.id
    WHERE st.id = ?
", [$id]);

if (!$settlement) {
    set_flash('danger', 'Settlement record not found.');
    redirect(APP_URL . '/modules/settlements/index.php');
}

$hasSettlementJe = (bool)db_fetch_val("SELECT id FROM journal_entries WHERE reference_type = 'settlement' AND reference_id = ? LIMIT 1", [$id]);
if (strpos((string)($settlement['remarks'] ?? ''), 'Direct Settlement') === 0 && !$hasSettlementJe) {
    set_flash('warning', "Settlement #{$settlement['settlement_number']} was auto-created from Direct Bill Settlement receipts. To adjust it safely without breaking General Ledger balances, manage the individual invoice or receipt directly.");
    redirect(APP_URL . '/modules/settlements/view.php?id=' . $id);
}

// Fetch items
$items = db_fetch_all("
    SELECT 
        si.*,
        c.shop_name,
        c.customer_code,
        inv.invoice_number,
        inv.net_amount as invoice_net
    FROM settlement_items si
    JOIN customers c ON si.customer_id = c.id
    JOIN sales_invoices inv ON si.invoice_id = inv.id
    WHERE si.settlement_id = ?
    ORDER BY si.id ASC
", [$id]);

// Resolve active liquid deposit accounts and current settlement deposit account
$liquidAccounts = db_fetch_all("
    SELECT id, account_code, account_name, sub_type
    FROM accounts
    WHERE sub_type IN ('cash', 'bank', 'wallet') AND is_active = 1
    ORDER BY
        CASE sub_type WHEN 'cash' THEN 1 WHEN 'bank' THEN 2 WHEN 'wallet' THEN 3 ELSE 4 END,
        account_code ASC
");
$currentCashAccountId = (int)db_fetch_val("SELECT cash_account_id FROM cash_submissions WHERE settlement_id = ? LIMIT 1", [$id]);
if ($currentCashAccountId <= 0) {
    $currentCashAccountId = (int)db_fetch_val("
        SELECT jel.account_id
        FROM journal_entry_lines jel
        JOIN journal_entries je ON je.id = jel.journal_entry_id
        JOIN accounts a ON a.id = jel.account_id
        WHERE je.reference_type = 'settlement' AND je.reference_id = ?
          AND jel.debit > 0 AND a.sub_type IN ('cash', 'bank', 'wallet')
        LIMIT 1
    ", [$id]);
}
if ($currentCashAccountId <= 0) {
    $currentCashAccountId = resolve_default_cash_account_id();
}

$errors = [];

// Handle POST Edit Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $remarks   = sanitize_input($_POST['remarks'] ?? '');
    $itemsData = $_POST['items'] ?? [];
    $cashDepositAcc = (int)($_POST['cash_account_id'] ?? $currentCashAccountId);
    if ($cashDepositAcc <= 0 || !(int)db_fetch_val("SELECT id FROM accounts WHERE id = ? AND is_active = 1", [$cashDepositAcc])) {
        $cashDepositAcc = $currentCashAccountId;
    }

    $totalInvoiced = 0.0;
    $totalCash     = 0.0;
    $totalCredit   = 0.0;
    $totalReturns  = 0.0;
    $totalDiscount = 0.0;

    foreach ($items as $origItem) {
        $itemId = (int)$origItem['id'];
        if (isset($itemsData[$itemId])) {
            $row        = $itemsData[$itemId];
            $billAmount = round((float)$origItem['bill_amount'], 2);
            $cash       = round(max(0.0, (float)($row['cash'] ?? 0)), 2);
            $credit     = round(max(0.0, (float)($row['credit'] ?? 0)), 2);
            $return     = round(max(0.0, (float)($row['return'] ?? 0)), 2);
            $discount   = round(max(0.0, (float)($row['discount'] ?? 0)), 2);
        } else {
            $billAmount = round((float)$origItem['bill_amount'], 2);
            $cash       = round((float)$origItem['cash_amount'], 2);
            $credit     = round((float)$origItem['credit_amount'], 2);
            $return     = round((float)$origItem['return_amount'], 2);
            $discount   = round((float)($origItem['discount_amount'] ?? 0), 2);
        }

        $totalInvoiced = round($totalInvoiced + $billAmount, 2);
        $totalCash     = round($totalCash + $cash, 2);
        $totalCredit   = round($totalCredit + $credit, 2);
        $totalReturns  = round($totalReturns + $return, 2);
        $totalDiscount = round($totalDiscount + $discount, 2);
    }

    $netDifference = round($totalInvoiced - ($totalCash + $totalCredit + $totalReturns + $totalDiscount), 2);
    $status = (abs($netDifference) <= 0.01) ? 'finalized' : 'reconciled';
    $userId = current_user_id();

    try {
        db()->beginTransaction();

        // 1. Process items, adjust customer balances, update invoices
        $stmtUpdItem = db()->prepare("
            UPDATE settlement_items 
            SET cash_amount = ?, credit_amount = ?, return_amount = ?, discount_amount = ?, difference_amount = ?, remarks = ?
            WHERE id = ?
        ");

        $stmtUpdInv = db()->prepare("
            UPDATE sales_invoices 
            SET paid_amount = ?, credit_amount = ?, return_amount = ?, settlement_discount = ?, payment_status = ?, updated_at = NOW()
            WHERE id = ?
        ");

        foreach ($items as $origItem) {
            $itemId = (int)$origItem['id'];
            if (!isset($itemsData[$itemId])) continue;

            $row = $itemsData[$itemId];
            $billAmt = round((float)$origItem['bill_amount'], 2);
            $newCash = round(max(0.0, (float)($row['cash'] ?? 0)), 2);
            $newCredit = round(max(0.0, (float)($row['credit'] ?? 0)), 2);
            $newReturn = round(max(0.0, (float)($row['return'] ?? 0)), 2);
            $newDiscount = round(max(0.0, (float)($row['discount'] ?? 0)), 2);
            $rowRemarks = sanitize_input($row['remarks'] ?? '');
            $rowDiff = round($billAmt - ($newCash + $newCredit + $newReturn + $newDiscount), 2);

            // Update item row
            $stmtUpdItem->execute([
                $newCash, $newCredit, $newReturn, $newDiscount, $rowDiff, $rowRemarks, $itemId
            ]);

            // Update sales_invoice
            $payStatus = 'unpaid';
            $settledNoRet = $newCash + $newDiscount;
            if ($newCredit <= 0.009 && $settledNoRet > 0) {
                $payStatus = 'paid';
            } elseif ($settledNoRet > 0) {
                $payStatus = 'partial';
            }
            $stmtUpdInv->execute([$newCash, $newCredit, $newReturn, $newDiscount, $payStatus, $origItem['invoice_id']]);
        }

        // 2. Update settlement header
        $stmtUpdHeader = db()->prepare("
            UPDATE settlements 
            SET total_cash_received = ?, total_credit_given = ?, total_returns_amount = ?, total_discount_allowed = ?,
                difference_amount = ?, status = ?, remarks = ?, updated_at = NOW()
            WHERE id = ?
        ");
        $stmtUpdHeader->execute([
            $totalCash, $totalCredit, $totalReturns, $totalDiscount, $netDifference, $status, $remarks, $id
        ]);

        // 3. Update cash_submissions amount & account
        db()->prepare("
            UPDATE cash_submissions 
            SET amount = ?, cash_account_id = ? 
            WHERE settlement_id = ?
        ")->execute([$totalCash, $cashDepositAcc, $id]);

        // Ensure Delivery Run and Load Sheet status are synced
        if (!empty($settlement['delivery_run_id'])) {
            db()->prepare("UPDATE delivery_runs SET status = 'completed', updated_at = NOW() WHERE id = ?")
                ->execute([(int)$settlement['delivery_run_id']]);
        }
        $lsId = $settlement['load_sheet_id'];
        if (!$lsId && !empty($settlement['delivery_run_id'])) {
            $lsId = db_fetch_val("SELECT load_sheet_id FROM delivery_runs WHERE id = ?", [(int)$settlement['delivery_run_id']]);
            if ($lsId) {
                db()->prepare("UPDATE settlements SET load_sheet_id = ? WHERE id = ?")->execute([(int)$lsId, $id]);
            }
        }
        if ($lsId) {
            db()->prepare("UPDATE load_sheets SET status = 'returned_closed', updated_at = NOW() WHERE id = ?")
                ->execute([(int)$lsId]);
        }

        // 4. Reverse all existing journal entries for this settlement and re-post balanced entry
        $existingJEs = db_fetch_all("SELECT id FROM journal_entries WHERE reference_type = 'settlement' AND reference_id = ?", [$id]);
        $touchedAccountIds = [$cashDepositAcc => true, ACC_RECEIVABLES => true, ACC_RETURNS => true, ACC_DISCOUNTS => true, ACC_SALES => true];
        foreach ($existingJEs as $existingJE) {
            $jeId = (int)$existingJE['id'];
            $lines = db_fetch_all("SELECT DISTINCT account_id FROM journal_entry_lines WHERE journal_entry_id = ?", [$jeId]);
            foreach ($lines as $line) {
                $touchedAccountIds[(int)$line['account_id']] = true;
            }
            db()->prepare("DELETE FROM journal_entry_lines WHERE journal_entry_id = ?")->execute([$jeId]);
            db()->prepare("DELETE FROM journal_entries WHERE id = ?")->execute([$jeId]);
        }

        // Re-post balanced GL entry
        $journalLines = [];
        $touchedCustomerIds = [];
        if ($totalCash > 0) {
            $journalLines[] = [
                'account_id'  => $cashDepositAcc,
                'debit'       => $totalCash,
                'credit'      => 0.00,
                'description' => "Cash collected from route settlement #{$settlement['settlement_number']}"
            ];
        }
        // Post itemized customer credit lines to Accounts Receivable (1020) with customer party tags
        $sumPostedCredits = 0.0;
        foreach ($items as $origItem) {
            $itemId = (int)$origItem['id'];
            $touchedCustomerIds[(int)$origItem['customer_id']] = true;
            $newCredit = isset($itemsData[$itemId])
                ? round(max(0.0, (float)($itemsData[$itemId]['credit'] ?? 0)), 2)
                : round((float)$origItem['credit_amount'], 2);
            if ($newCredit > 0) {
                $inv = db_fetch_one("SELECT invoice_number, customer_id FROM sales_invoices WHERE id = ?", [(int)$origItem['invoice_id']]);
                $custId = $inv ? (int)$inv['customer_id'] : (int)$origItem['customer_id'];
                if ($custId > 0) {
                    $touchedCustomerIds[$custId] = true;
                }
                $cust = $custId ? db_fetch_one("SELECT shop_name FROM customers WHERE id = ?", [$custId]) : null;
                $invNum = $inv ? $inv['invoice_number'] : "Bill #{$origItem['invoice_id']}";
                $shopName = $cust ? $cust['shop_name'] : "Customer #{$custId}";

                $journalLines[] = [
                    'account_id'  => ACC_RECEIVABLES,
                    'debit'       => $newCredit,
                    'credit'      => 0.00,
                    'party_type'  => 'customer',
                    'party_id'    => $custId,
                    'description' => "Route Credit - {$invNum} ({$shopName}) [Settlement #{$settlement['settlement_number']}]"
                ];
                $sumPostedCredits = round($sumPostedCredits + $newCredit, 2);
            }
        }
        if ($totalReturns > 0) {
            $journalLines[] = [
                'account_id'  => ACC_RETURNS,
                'debit'       => $totalReturns,
                'credit'      => 0.00,
                'description' => "Goods returns from route settlement #{$settlement['settlement_number']}"
            ];
        }
        if ($totalDiscount > 0) {
            $journalLines[] = [
                'account_id'  => ACC_DISCOUNTS,
                'debit'       => $totalDiscount,
                'credit'      => 0.00,
                'party_type'  => null,
                'party_id'    => null,
                'description' => "Discounts allowed during route settlement #{$settlement['settlement_number']}"
            ];
        }
        $creditedAmount = round($totalCash + $sumPostedCredits + $totalReturns + $totalDiscount, 2);
        if ($creditedAmount > 0) {
            $journalLines[] = [
                'account_id'  => ACC_SALES,
                'debit'       => 0.00,
                'credit'      => $creditedAmount,
                'description' => "Sales realized from route settlement #{$settlement['settlement_number']}"
            ];

            post_journal_entry([
                'entry_date'     => $settlement['settlement_date'],
                'reference_type' => 'settlement',
                'reference_id'   => $id,
                'narration'      => "Daily Route Settlement #{$settlement['settlement_number']} (Adjusted)"
            ], $journalLines);
        }

        // Sync affected GL account balances & customer balances from journal entries
        foreach (array_keys($touchedAccountIds) as $accId) {
            recalculate_account_balance((int)$accId);
        }
        foreach (array_keys($touchedCustomerIds) as $custId) {
            if ($custId > 0) {
                recalculate_customer_balance((int)$custId);
            }
        }

        log_audit('update_settlement', 'settlements', (string)$id, "Updated Route Settlement #{$settlement['settlement_number']} (Cash: {$totalCash}, Credit: {$sumPostedCredits}, Return: {$totalReturns}, Discount: {$totalDiscount})");

        db()->commit();

        set_flash('success', "Settlement <strong>{$settlement['settlement_number']}</strong> updated successfully! Customer accounts and financial ledgers have been automatically updated.");
        redirect(APP_URL . '/modules/settlements/view.php?id=' . $id);

    } catch (Exception $e) {
        db()->rollBack();
        error_log("Error updating settlement: " . $e->getMessage());
        $errors[] = "Error updating settlement: " . $e->getMessage();
    }
}

$pageTitle = 'Edit Route Settlement: ' . $settlement['settlement_number'];
$activeMenu = 'settlements';
$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => APP_URL . '/dashboard.php'],
    ['label' => 'Settlements', 'url' => 'index.php'],
    ['label' => $settlement['settlement_number'], 'url' => 'view.php?id=' . $id],
    ['label' => 'Edit', 'url' => '']
];

require_once INCLUDES_PATH . '/header.php';
require_once INCLUDES_PATH . '/sidebar.php';
require_once INCLUDES_PATH . '/topbar.php';
?>

<div class="content-wrapper">
    <div class="container-fluid">
        <!-- Header -->
        <div class="d-flex justify-content-between align-items-center mb-4">
            <div>
                <h4 class="mb-1 text-navy fw-bold">
                    <i class="bi bi-pencil-square me-2"></i>Edit Route Settlement: <?= htmlspecialchars($settlement['settlement_number']) ?>
                </h4>
                <p class="text-muted small mb-0">Adjust cash, credit, or returns. Ledger balances and customer accounts update automatically.</p>
            </div>
            <div class="d-flex gap-2">
                <a href="view.php?id=<?= $settlement['id'] ?>" class="btn btn-outline-secondary">
                    <i class="bi bi-arrow-left me-1"></i> Back to View
                </a>
            </div>
        </div>

        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger shadow-sm border-0 mb-4">
                <div class="fw-bold mb-1"><i class="bi bi-exclamation-triangle me-1"></i> Unable to proceed:</div>
                <ul class="mb-0 ps-3">
                    <?php foreach ($errors as $err): ?>
                        <li><?= htmlspecialchars($err) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <form method="POST" action="edit.php?id=<?= $settlement['id'] ?>" id="settleEditForm">
            <!-- Parameters Overview -->
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white py-3">
                    <h6 class="mb-0 fw-bold text-navy"><i class="bi bi-info-circle me-1"></i> Settlement Parameters</h6>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-md-2">
                            <label class="form-label small fw-bold">Settlement Date</label>
                            <input type="text" class="form-control" value="<?= date('d-M-Y', strtotime($settlement['settlement_date'])) ?>" disabled>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-bold">Delivery Salesman</label>
                            <input type="text" class="form-control" value="<?= htmlspecialchars($settlement['salesman_name']) ?>" disabled>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-bold">Delivery Run / Load</label>
                            <input type="text" class="form-control" value="<?= htmlspecialchars($settlement['run_number'] ?: ($settlement['load_number'] ?: 'Direct')) ?>" disabled>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Cash Deposit Account</label>
                            <select name="cash_account_id" class="form-select">
                                <?php foreach ($liquidAccounts as $la): ?>
                                    <option value="<?= (int)$la['id'] ?>" <?= ((int)$la['id'] === (int)($_POST['cash_account_id'] ?? $currentCashAccountId)) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($la['account_code']) ?> - <?= htmlspecialchars($la['account_name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Settlement Remarks</label>
                            <input type="text" name="remarks" class="form-control" value="<?= htmlspecialchars($settlement['remarks'] ?? '') ?>" placeholder="e.g. Evening route reconciliation">
                        </div>
                    </div>
                </div>
            </div>

            <!-- Reconciliation Grid -->
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <div>
                        <h6 class="mb-0 fw-bold text-navy">
                            <i class="bi bi-table me-1"></i> Daily Sale Received + Credit
                        </h6>
                        <small class="text-muted">Enter cash, credit, or returns — values auto-adjust so the difference stays balanced.</small>
                    </div>
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-xs btn-outline-success" id="btnAutoBalance">
                            <i class="bi bi-magic me-1"></i> Auto-Balance Remaining into Credit
                        </button>
                    </div>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-bordered table-hover align-middle mb-0" id="settleEditTable">
                            <thead class="bg-navy text-white small text-uppercase text-center">
                                <tr>
                                    <th style="width: 50px;">Sr.</th>
                                    <th class="text-start" style="width: 230px;">Retailer / Shop Name</th>
                                    <th style="width: 130px;">Bill #</th>
                                    <th style="width: 120px;">Total Bill Amount</th>
                                    <th style="width: 125px;" class="bg-danger text-white">Party Credit</th>
                                    <th style="width: 120px;" class="bg-warning text-dark">Goods Return</th>
                                    <th style="width: 125px;" class="bg-success text-white">Cash Received</th>
                                    <th style="width: 115px;" class="bg-info text-dark">Discount</th>
                                    <th style="width: 110px;">Difference</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($items as $idx => $it): 
                                    $billVal = (float)$it['bill_amount'];
                                    $cashAmt = (float)$it['cash_amount'];
                                    $creditAmt = (float)$it['credit_amount'];
                                    $returnAmt = (float)$it['return_amount'];
                                    $discAmt = (float)($it['discount_amount'] ?? 0);
                                ?>
                                    <tr class="settle-row" data-index="<?= $idx ?>" data-amount="<?= $billVal ?>">
                                        <td class="text-center fw-bold text-muted"><?= $idx + 1 ?></td>
                                        <td class="ps-3 fw-bold text-dark">
                                            <?= customer_ledger_link($it['customer_id'], (string)$it['shop_name']) ?>
                                            <input type="hidden" name="items[<?= $it['id'] ?>][bill_amount]" value="<?= $billVal ?>">
                                        </td>
                                        <td class="text-center fw-semibold text-navy">
                                            <?= htmlspecialchars($it['invoice_number']) ?>
                                        </td>
                                        <td class="text-center fw-bold text-dark fs-6"><?= abs($billVal - round($billVal)) > 0.001 ? number_format($billVal, 2) : number_format($billVal, 0) ?></td>
                                        <td>
                                            <input type="number" name="items[<?= $it['id'] ?>][credit]" class="form-control form-control-sm text-center credit-inp fw-bold text-danger" step="0.01" min="0" value="<?= $creditAmt > 0 ? round($creditAmt, 2) : '' ?>" placeholder="0">
                                        </td>
                                        <td>
                                            <input type="number" name="items[<?= $it['id'] ?>][return]" class="form-control form-control-sm text-center return-inp" step="0.01" min="0" value="<?= $returnAmt > 0 ? round($returnAmt, 2) : '' ?>" placeholder="0">
                                        </td>
                                        <td>
                                            <input type="number" name="items[<?= $it['id'] ?>][cash]" class="form-control form-control-sm text-center cash-inp fw-bold text-success" step="0.01" min="0" value="<?= $cashAmt > 0 ? round($cashAmt, 2) : '' ?>" placeholder="0">
                                        </td>
                                        <td>
                                            <input type="number" name="items[<?= $it['id'] ?>][discount]" class="form-control form-control-sm text-center discount-inp fw-semibold text-info" step="0.01" min="0" value="<?= $discAmt > 0 ? round($discAmt, 2) : '' ?>" placeholder="0">
                                        </td>
                                        <td class="text-center fw-bold diff-cell text-muted">
                                            0
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot class="table-dark fw-bold fs-6">
                                <tr>
                                    <td colspan="3" class="text-end text-uppercase">TOTAL:</td>
                                    <td class="text-center" id="footTotalAmount">0</td>
                                    <td class="text-center text-danger" id="footCredit">0</td>
                                    <td class="text-center text-warning" id="footReturn">0</td>
                                    <td class="text-center text-success" id="footCash">0</td>
                                    <td class="text-center text-info" id="footDiscount">0</td>
                                    <td class="text-center" id="footDiff">0</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>
                <div class="card-footer bg-light py-3 px-4 d-flex justify-content-between align-items-center">
                    <div id="reconciliationAlert" class="alert alert-secondary py-2 px-3 mb-0 flex-grow-1">
                        <i class="bi bi-hourglass-split me-1"></i> Verifying balances...
                    </div>
                    <div class="ms-3">
                        <button type="submit" class="btn btn-success shadow-sm px-4 fw-bold" id="btnSaveSettlement">
                            <i class="bi bi-check-circle me-1"></i> Save Settlement & Update Balances <kbd class="bg-navy ms-1">F9</kbd>
                        </button>
                    </div>
                </div>
            </div>
        </form>
    </div>
</div>

<script>
function round2(v) {
    return Math.round((v + Number.EPSILON) * 100) / 100;
}

function fmtAmount(v) {
    const r = round2(v);
    return Math.abs(r - Math.round(r)) > 0.001
        ? r.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
        : r.toLocaleString('en-US', { minimumFractionDigits: 0, maximumFractionDigits: 0 });
}

function handleRowInput(row, changedField) {
    const billAmt = parseFloat(row.getAttribute('data-amount')) || 0;
    const cashInp = row.querySelector('.cash-inp');
    const creditInp = row.querySelector('.credit-inp');
    const returnInp = row.querySelector('.return-inp');
    const discInp = row.querySelector('.discount-inp');

    let cash = parseFloat(cashInp.value);
    let credit = parseFloat(creditInp.value);
    let ret = parseFloat(returnInp.value) || 0;
    let disc = parseFloat(discInp ? discInp.value : 0) || 0;

    if (changedField === 'cash') {
        if (!isNaN(cash)) {
            const rem = round2(billAmt - ret - disc - cash);
            creditInp.value = rem > 0 ? rem : '';
        }
    } else if (changedField === 'credit') {
        if (!isNaN(credit)) {
            const rem = round2(billAmt - ret - disc - credit);
            cashInp.value = rem > 0 ? rem : '';
        }
    } else if (changedField === 'discount') {
        const hasCash = !isNaN(cash);
        const hasCredit = !isNaN(credit);
        if (hasCash) {
            const rem = round2(billAmt - ret - disc - cash);
            if (rem >= 0) {
                creditInp.value = rem > 0 ? rem : '';
            } else {
                cashInp.value = Math.max(0, round2(billAmt - ret - disc)) || '';
                creditInp.value = '';
            }
        } else if (hasCredit) {
            const rem = round2(billAmt - ret - disc - credit);
            if (rem >= 0) {
                cashInp.value = rem > 0 ? rem : '';
            } else {
                creditInp.value = Math.max(0, round2(billAmt - ret - disc)) || '';
                cashInp.value = '';
            }
        } else {
            const rem = round2(billAmt - ret - disc);
            cashInp.value = rem > 0 ? rem : '';
        }
    } else if (changedField === 'return') {
        const hasCash = !isNaN(cash);
        const hasCredit = !isNaN(credit);
        if (hasCash) {
            const rem = round2(billAmt - ret - disc - cash);
            if (rem >= 0) {
                creditInp.value = rem > 0 ? rem : '';
            } else {
                cashInp.value = Math.max(0, round2(billAmt - ret - disc)) || '';
                creditInp.value = '';
            }
        } else if (hasCredit) {
            const rem = round2(billAmt - ret - disc - credit);
            if (rem >= 0) {
                cashInp.value = rem > 0 ? rem : '';
            } else {
                creditInp.value = Math.max(0, round2(billAmt - ret - disc)) || '';
                cashInp.value = '';
            }
        } else {
            const rem = round2(billAmt - ret - disc);
            cashInp.value = rem > 0 ? rem : '';
        }
    }

    recalcRow(row);
    recalcTotals();
}

function recalcRow(row) {
    const billAmt = parseFloat(row.getAttribute('data-amount')) || 0;
    const credit  = parseFloat(row.querySelector('.credit-inp').value) || 0;
    const retVal  = parseFloat(row.querySelector('.return-inp').value) || 0;
    const cash    = parseFloat(row.querySelector('.cash-inp').value) || 0;
    const discInp = row.querySelector('.discount-inp');
    const discVal = discInp ? (parseFloat(discInp.value) || 0) : 0;

    const diff = round2(billAmt - (credit + retVal + cash + discVal));
    const diffCell = row.querySelector('.diff-cell');

    if (Math.abs(diff) < 0.01) {
        diffCell.innerHTML = '<span class="text-success"><i class="bi bi-check-circle-fill"></i> 0</span>';
        row.classList.remove('table-warning', 'table-danger');
        row.classList.add('table-success-subtle');
    } else {
        const diffLabel = Math.abs(diff - Math.round(diff)) > 0.001 ? diff.toFixed(2) : diff.toFixed(0);
        diffCell.innerHTML = `<span class="badge ${diff > 0 ? 'bg-warning text-dark' : 'bg-danger'}">${diffLabel}</span>`;
        row.classList.remove('table-success-subtle');
        row.classList.add('table-warning');
    }
}

function recalcTotals() {
    let sumBill = 0;
    let sumCredit = 0;
    let sumReturn = 0;
    let sumCash = 0;
    let sumDisc = 0;

    document.querySelectorAll('.settle-row').forEach(row => {
        const billAmt = parseFloat(row.getAttribute('data-amount')) || 0;
        const credit  = parseFloat(row.querySelector('.credit-inp').value) || 0;
        const retVal  = parseFloat(row.querySelector('.return-inp').value) || 0;
        const cash    = parseFloat(row.querySelector('.cash-inp').value) || 0;
        const discInp = row.querySelector('.discount-inp');
        const discVal = discInp ? (parseFloat(discInp.value) || 0) : 0;

        sumBill += billAmt;
        sumCredit += credit;
        sumReturn += retVal;
        sumCash += cash;
        sumDisc += discVal;
    });

    const netDiff = round2(sumBill - (sumCredit + sumReturn + sumCash + sumDisc));

    document.getElementById('footTotalAmount').innerText = fmtAmount(sumBill);
    document.getElementById('footCredit').innerText = fmtAmount(sumCredit);
    document.getElementById('footReturn').innerText = fmtAmount(sumReturn);
    document.getElementById('footCash').innerText = fmtAmount(sumCash);
    const footDiscEl = document.getElementById('footDiscount');
    if (footDiscEl) footDiscEl.innerText = fmtAmount(sumDisc);
    document.getElementById('footDiff').innerText = fmtAmount(netDiff);

    const alertBox = document.getElementById('reconciliationAlert');
    if (Math.abs(netDiff) < 0.01) {
        alertBox.className = 'alert alert-success py-2 px-3 mb-0 flex-grow-1 fw-bold';
        alertBox.innerHTML = '<i class="bi bi-check-circle-fill me-1"></i> Reconciled! Difference is exactly 0.00. Ready to save.';
    } else {
        alertBox.className = 'alert alert-warning py-2 px-3 mb-0 flex-grow-1 fw-bold';
        alertBox.innerHTML = `<i class="bi bi-exclamation-triangle-fill me-1"></i> Difference of Rs. ${netDiff.toFixed(2)} detected. Values will be updated upon save.`;
    }
}

document.addEventListener('DOMContentLoaded', function() {
    document.querySelectorAll('.cash-inp').forEach(inp => {
        inp.addEventListener('input', function() {
            handleRowInput(this.closest('.settle-row'), 'cash');
        });
    });
    document.querySelectorAll('.credit-inp').forEach(inp => {
        inp.addEventListener('input', function() {
            handleRowInput(this.closest('.settle-row'), 'credit');
        });
    });
    document.querySelectorAll('.return-inp').forEach(inp => {
        inp.addEventListener('input', function() {
            handleRowInput(this.closest('.settle-row'), 'return');
        });
    });
    document.querySelectorAll('.discount-inp').forEach(inp => {
        inp.addEventListener('input', function() {
            handleRowInput(this.closest('.settle-row'), 'discount');
        });
    });

    document.getElementById('btnAutoBalance').addEventListener('click', function() {
        document.querySelectorAll('.settle-row').forEach(row => {
            const billAmt = parseFloat(row.getAttribute('data-amount')) || 0;
            const cash = parseFloat(row.querySelector('.cash-inp').value) || 0;
            const ret = parseFloat(row.querySelector('.return-inp').value) || 0;
            const disc = parseFloat(row.querySelector('.discount-inp')?.value) || 0;
            const rem = round2(billAmt - cash - ret - disc);
            if (rem > 0) {
                row.querySelector('.credit-inp').value = rem;
            } else if (rem < 0) {
                row.querySelector('.cash-inp').value = Math.max(0, round2(billAmt - ret - disc));
                row.querySelector('.credit-inp').value = '';
            }
            recalcRow(row);
        });
        recalcTotals();
    });

    document.querySelectorAll('.settle-row').forEach(row => recalcRow(row));
    recalcTotals();
});
</script>

<?php
require_once INCLUDES_PATH . '/footer.php';
?>
