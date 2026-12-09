<?php
/**
 * DMS - Distribution Management System
 * Direct Sales Evening Recovery & Spot Settlement Sheet
 * 
 * Specifically designed for fast food & direct supply operations:
 * Settles direct dispatched invoices (load_sheet_id IS NULL) in bulk,
 * records customer payments, updates customer ledgers, and moves bills
 * from 'In Route' to 'Settled' without requiring Load Sheets or Credit Sheets.
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';
require_once INCLUDES_PATH . '/accounting_functions.php';

require_login();
require_permission('invoices_direct_recovery');

$pageTitle = 'Direct Sales Recovery Sheet';
$activeMenu = 'direct_recovery';
$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => APP_URL . '/dashboard.php'],
    ['label' => 'Sales Invoices', 'url' => APP_URL . '/modules/invoices/index.php'],
    ['label' => 'Recovery Sheet', 'url' => '']
];

$errors = [];
$successMessage = '';

// Handle Evening Recovery Submission (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_recovery') {
    if (!has_any_permission(['invoices_direct_recovery', 'invoices_create', 'settlements_create', 'payments_manage'])) {
        set_flash('danger', 'You do not have permission to record recoveries.');
        redirect('recovery.php');
    }

    $recoveryDate     = sanitize_input($_POST['recovery_date'] ?? date('Y-m-d'));
    $depositAccountId = (int)($_POST['deposit_account_id'] ?? 0);
    $selectedInvoices = $_POST['selected_invoices'] ?? [];
    $itemsData        = $_POST['items'] ?? [];

    if ($depositAccountId <= 0) {
        $errors[] = "Please select a valid cash/bank deposit account.";
    }

    if (empty($selectedInvoices) || !is_array($selectedInvoices)) {
        $errors[] = "Please select at least one direct invoice to settle.";
    }

    $account = db_fetch_one("SELECT * FROM accounts WHERE id = ? AND is_active = 1", [$depositAccountId]);
    if (!$account) {
        $errors[] = "Selected deposit account was not found or is inactive.";
    }

    if (empty($errors)) {
        try {
            db()->beginTransaction();

            $totalCashRecovered = 0.00;
            $settledCount       = 0;
            $userId             = current_user_id();

            foreach ($selectedInvoices as $invIdStr) {
                $invId = (int)$invIdStr;
                if ($invId <= 0) continue;

                $inv = db_fetch_one("
                    SELECT inv.*, c.shop_name, c.owner_name, c.customer_code
                    FROM sales_invoices inv
                    JOIN customers c ON inv.customer_id = c.id
                    WHERE inv.id = ? AND inv.load_sheet_id IS NULL AND inv.status != 'cancelled'
                    FOR UPDATE
                ", [$invId]);

                if (!$inv) continue;

                $rowData = $itemsData[$invId] ?? [];
                $cash    = isset($rowData['cash']) ? round((float)$rowData['cash'], 2) : 0.00;
                $remarks = sanitize_input($rowData['remarks'] ?? '');

                $billNet      = (float)$inv['net_amount'];
                $currentPaid  = (float)$inv['paid_amount'];
                $returnAmount = (float)$inv['return_amount'];
                $balanceDue   = max(0.00, round($billNet - $currentPaid - $returnAmount, 2));

                // Portion of cash that clears this bill (cannot exceed balanceDue)
                $cashForBill = min($cash, $balanceDue);
                $extraOldBalanceRecovery = max(0.00, round($cash - $cashForBill, 2));

                if ($cash > 0) {
                    // 1. Generate Payment Receipt Number
                    $paymentNumber = generate_document_number(PREFIX_PAYMENT, 'customer_payments', 'payment_number');

                    // 2. Insert into customer_payments with full collected amount
                    $stmtCp = db()->prepare("
                        INSERT INTO customer_payments (
                            payment_number, payment_date, customer_id, salesman_id,
                            amount, payment_mode, account_id, reference_no,
                            remarks, created_by, created_at
                        ) VALUES (
                            ?, ?, ?, ?,
                            ?, 'cash', ?, ?,
                            ?, ?, NOW()
                        )
                    ");
                    $note = "Direct Recovery on Bill #{$inv['invoice_number']}";
                    if ($extraOldBalanceRecovery > 0) {
                        $note .= " (Bill: " . format_currency($cashForBill) . " + Purana Udhaar Recovery: " . format_currency($extraOldBalanceRecovery) . ")";
                    }
                    if ($remarks) {
                        $note .= " | {$remarks}";
                    }
                    $stmtCp->execute([
                        $paymentNumber, $recoveryDate, $inv['customer_id'], $inv['salesman_id'],
                        $cash, $depositAccountId, $inv['invoice_number'],
                        $note, $userId
                    ]);
                    $paymentId = (int)db()->lastInsertId();

                    // 3. Atomically decrease customer ledger balance by the FULL cash collected!
                    update_customer_balance($inv['customer_id'], $cash, 'decrease');

                    // 4. Post Balanced General Ledger Journal Entry for FULL cash collected!
                    // Debit: Cash / Bank Account (Increases Liquid Asset by Full Cash)
                    // Credit: Accounts Receivable 1020 (Decreases Receivables Asset by Full Cash)
                    $customerLabel = $inv['shop_name'] . ($inv['owner_name'] ? " ({$inv['owner_name']})" : "");
                    $journalHeader = [
                        'entry_date'     => $recoveryDate,
                        'reference_type' => 'cash_receipt',
                        'reference_id'   => $paymentId,
                        'narration'      => "Direct Recovery Bill #{$inv['invoice_number']}: {$customerLabel}" . ($remarks ? " | {$remarks}" : "")
                    ];

                    $journalLines = [
                        [
                            'account_id'  => $depositAccountId,
                            'debit'       => $cash,
                            'credit'      => 0.00,
                            'description' => "Cash collected for Bill #{$inv['invoice_number']} from {$customerLabel}" . ($extraOldBalanceRecovery > 0 ? " (includes " . format_currency($extraOldBalanceRecovery) . " old debt recovery)" : ""),
                            'party_type'  => null,
                            'party_id'    => null
                        ],
                        [
                            'account_id'  => ACC_RECEIVABLES,
                            'debit'       => 0.00,
                            'credit'      => $cash,
                            'description' => "Credit recovery for {$customerLabel} on Bill #{$inv['invoice_number']}",
                            'party_type'  => 'customer',
                            'party_id'    => $inv['customer_id']
                        ]
                    ];
                    post_journal_entry($journalHeader, $journalLines);

                    if (function_exists('recalculate_customer_balance')) {
                        recalculate_customer_balance((int)$inv['customer_id']);
                    }

                    $totalCashRecovered += $cash;
                }

                // Update invoice status & amounts (applied cash strictly capped to billNet so invoice remains balanced)
                $newPaidAmount = round($currentPaid + $cashForBill, 2);
                $newCreditAmount = max(0.00, round($billNet - $newPaidAmount - $returnAmount, 2));
                $settledCovered = round($newPaidAmount + $returnAmount, 2);
                $newPaymentStatus = ($settledCovered >= $billNet) ? 'paid' : ($settledCovered > 0 ? 'partial' : 'unpaid');

                $stmtUpd = db()->prepare("
                    UPDATE sales_invoices 
                    SET paid_amount = ?, credit_amount = ?, status = 'settled', 
                        reconciliation_status = 'settled', payment_status = ?, updated_at = NOW()
                    WHERE id = ?
                ");
                $stmtUpd->execute([$newPaidAmount, $newCreditAmount, $newPaymentStatus, $invId]);

                $settledCount++;
            }

            db()->commit();

            if (function_exists('audit_log')) {
                audit_log('direct_recovery', 'sales_invoices', (string)$settledCount, "Settled {$settledCount} direct bills. Total Cash: " . format_currency($totalCashRecovered));
            }

            set_flash('success', "Successfully settled <strong>{$settledCount}</strong> direct bills! Total Cash Recovered: <strong>" . format_currency($totalCashRecovered) . "</strong> deposited to <strong>{$account['account_name']}</strong>.");
            redirect('recovery.php?date=' . urlencode($recoveryDate));
        } catch (Exception $e) {
            db()->rollBack();
            $errors[] = "Recovery processing failed: " . $e->getMessage();
        }
    }
}

// Filters (GET)
$filterDate   = sanitize_input($_GET['date'] ?? date('Y-m-d'));
$salesmanId   = isset($_GET['salesman_id']) ? (int)$_GET['salesman_id'] : 0;
$areaId       = isset($_GET['area_id']) ? (int)$_GET['area_id'] : 0;
$statusFilter = sanitize_input($_GET['status'] ?? 'pending');
$search       = sanitize_input($_GET['q'] ?? '');

$where = ["inv.load_sheet_id IS NULL", "inv.status != 'cancelled'"];
$params = [];

if (!empty($filterDate)) {
    $where[] = "inv.invoice_date = ?";
    $params[] = $filterDate;
}

if ($salesmanId > 0) {
    $where[] = "inv.salesman_id = ?";
    $params[] = $salesmanId;
}

if ($areaId > 0) {
    $where[] = "inv.area_id = ?";
    $params[] = $areaId;
}

if ($statusFilter === 'pending') {
    $where[] = "(inv.status = 'finalized' OR (inv.status = 'settled' AND inv.payment_status != 'paid'))";
} elseif ($statusFilter === 'settled') {
    $where[] = "inv.status = 'settled'";
}

if (!empty($search)) {
    $where[] = "(inv.invoice_number LIKE ? OR c.shop_name LIKE ? OR c.owner_name LIKE ?)";
    $params[] = "%{$search}%";
    $params[] = "%{$search}%";
    $params[] = "%{$search}%";
}

$whereClause = implode(" AND ", $where);

// Fetch Direct Invoices for recovery
$invoices = db_fetch_all("
    SELECT 
        inv.id, inv.invoice_number, inv.invoice_date, inv.customer_id, inv.salesman_id,
        inv.gross_amount, inv.net_amount, inv.paid_amount, inv.credit_amount, inv.return_amount,
        inv.status, inv.payment_status, inv.remarks,
        c.shop_name as customer_name, c.owner_name, c.customer_code, c.current_balance, c.phone,
        a.area_name,
        sm.salesman_name
    FROM sales_invoices inv
    JOIN customers c ON inv.customer_id = c.id
    LEFT JOIN areas a ON inv.area_id = a.id
    LEFT JOIN salesmen sm ON inv.salesman_id = sm.id
    WHERE {$whereClause}
    ORDER BY inv.id DESC
", $params);

// Fetch Active Liquid Accounts (Cash / Bank / Wallet)
$liquidAccounts = db_fetch_all("
    SELECT id, account_code, account_name, sub_type, bank_name, current_balance 
    FROM accounts 
    WHERE sub_type IN ('cash', 'bank', 'wallet') AND is_active = 1 
    ORDER BY CASE sub_type WHEN 'cash' THEN 1 WHEN 'bank' THEN 2 WHEN 'wallet' THEN 3 END, account_code ASC
");

// Fetch Salesmen & Areas for Filters
$salesmen = db_fetch_all("SELECT id, salesman_name FROM salesmen WHERE is_active = 1 ORDER BY salesman_name ASC");
$areas    = db_fetch_all("SELECT id, area_name FROM areas WHERE is_deleted = 0 ORDER BY area_name ASC");

// Calculate Page Metrics
$totalBillCount   = count($invoices);
$totalGrossSum    = array_sum(array_column($invoices, 'net_amount'));
$totalAlreadyPaid = array_sum(array_column($invoices, 'paid_amount'));
$totalBalanceDue  = 0.0;
foreach ($invoices as $i) {
    $totalBalanceDue += max(0, (float)$i['net_amount'] - (float)$i['paid_amount'] - (float)$i['return_amount']);
}

require_once INCLUDES_PATH . '/header.php';
require_once INCLUDES_PATH . '/sidebar.php';
require_once INCLUDES_PATH . '/topbar.php';
?>

<div class="content-wrapper">
    <div class="container-fluid">
        <!-- Header -->
        <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
            <div>
                <h4 class="mb-1 text-navy fw-bold">
                    <i class="bi bi-cash-stack me-2 text-primary"></i>Direct Sales Recovery Sheet
                </h4>
                <p class="text-muted small mb-0">
                    Reconcile direct deliveries, record cash collections, and settle customer accounts
                </p>
            </div>
            <div class="d-flex gap-2">
                <a href="<?= APP_URL ?>/modules/invoices/create.php" class="btn btn-outline-primary btn-sm shadow-sm">
                    <i class="bi bi-plus-circle me-1"></i> New Direct Bill <kbd class="bg-navy ms-1">F7</kbd>
                </a>
                <a href="<?= APP_URL ?>/modules/invoices/index.php" class="btn btn-outline-secondary btn-sm shadow-sm">
                    <i class="bi bi-receipt me-1"></i> All Sales Invoices
                </a>
            </div>
        </div>

        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger shadow-sm border-0 mb-4">
                <div class="fw-bold mb-1"><i class="bi bi-exclamation-triangle me-1"></i> Please resolve the following errors:</div>
                <ul class="mb-0 ps-3">
                    <?php foreach ($errors as $err): ?>
                        <li><?= htmlspecialchars($err) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <!-- Metric Cards -->
        <div class="row g-3 mb-4">
            <div class="col-sm-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100 border-start border-primary border-4">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase fw-bold">Direct Bills Loaded</div>
                        <div class="fs-4 fw-bold text-dark mt-1"><?= number_format($totalBillCount) ?></div>
                        <div class="small text-muted mt-1">Total Net: <?= format_currency($totalGrossSum) ?></div>
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100 border-start border-warning border-4">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase fw-bold">Pending Balance to Recover</div>
                        <div class="fs-4 fw-bold text-warning mt-1"><?= format_currency($totalBalanceDue) ?></div>
                        <div class="small text-muted mt-1">Already Paid: <?= format_currency($totalAlreadyPaid) ?></div>
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100 border-start border-success border-4">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase fw-bold">Cash Collecting Today</div>
                        <div class="fs-4 fw-bold text-success mt-1" id="metricCashTotal"><?= DEFAULT_CURRENCY ?> 0.00</div>
                        <div class="small text-success mt-1" id="metricSelectedCount">0 bills selected</div>
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100 border-start border-danger border-4">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase fw-bold">Balance Leaving on Credit</div>
                        <div class="fs-4 fw-bold text-danger mt-1" id="metricRemainingCredit"><?= format_currency($totalBalanceDue) ?></div>
                        <div class="small text-muted mt-1">Customer ledger balance</div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Filter Card -->
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-body">
                <form method="GET" action="recovery.php" class="row g-2 align-items-end">
                    <div class="col-md-2">
                        <label class="form-label small fw-bold">Bill Date</label>
                        <input type="date" name="date" class="form-control form-control-sm" value="<?= htmlspecialchars($filterDate) ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">Delivery Salesman / Rider</label>
                        <select name="salesman_id" class="form-select form-select-sm">
                            <option value="">-- All Salesmen / Direct --</option>
                            <?php foreach ($salesmen as $sm): ?>
                                <option value="<?= $sm['id'] ?>" <?= ($salesmanId === (int)$sm['id']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($sm['salesman_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-bold">Area / Route</label>
                        <select name="area_id" class="form-select form-select-sm">
                            <option value="">-- All Areas --</option>
                            <?php foreach ($areas as $a): ?>
                                <option value="<?= $a['id'] ?>" <?= ($areaId === (int)$a['id']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($a['area_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-bold">Status</label>
                        <select name="status" class="form-select form-select-sm">
                            <option value="pending" <?= $statusFilter === 'pending' ? 'selected' : '' ?>>Pending Recovery</option>
                            <option value="settled" <?= $statusFilter === 'settled' ? 'selected' : '' ?>>Settled</option>
                            <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>All Direct Bills</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-bold">Search Shop / Bill</label>
                        <input type="text" name="q" id="recoverySearchInput" class="form-control form-control-sm" placeholder="Bill #, Shop... (Live)" value="<?= htmlspecialchars($search) ?>" autocomplete="off">
                    </div>
                    <div class="col-md-1 d-flex gap-1">
                        <button type="submit" class="btn btn-primary btn-sm flex-grow-1" title="Apply Filter">
                            <i class="bi bi-filter"></i>
                        </button>
                        <a href="recovery.php" class="btn btn-outline-secondary btn-sm" title="Reset">
                            <i class="bi bi-x-lg"></i>
                        </a>
                    </div>
                </form>
            </div>
        </div>

        <!-- Main Recovery Entry Form -->
        <form method="POST" action="recovery.php" id="recoveryForm" autocomplete="off">
            <input type="hidden" name="action" value="save_recovery">

            <!-- Deposit Parameter Bar -->
            <div class="card border-0 shadow-sm mb-4 border-top border-primary border-3">
                <div class="card-body bg-light py-3">
                    <div class="row g-3 align-items-center">
                        <div class="col-md-3">
                            <label class="form-label small fw-bold text-navy mb-1">
                                <i class="bi bi-calendar-event me-1"></i> Recovery / Payment Date <span class="text-danger">*</span>
                            </label>
                            <input type="date" name="recovery_date" class="form-control form-control-sm bg-white" value="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold text-navy mb-1">
                                <i class="bi bi-safe me-1"></i> Deposit Cash Recovered Into <span class="text-danger">*</span>
                            </label>
                            <select name="deposit_account_id" id="depositAccountSelect" class="form-select form-select-sm bg-white" required>
                                <?php foreach ($liquidAccounts as $acc): ?>
                                    <option value="<?= $acc['id'] ?>" <?= ($acc['sub_type'] === 'cash') ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($acc['account_name']) ?> (<?= ucfirst($acc['sub_type']) ?>) — Bal: <?= format_currency((float)$acc['current_balance']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-5 d-flex gap-2 justify-content-md-end align-items-end mt-md-0 mt-3">
                            <button type="button" class="btn btn-sm btn-outline-primary fw-semibold" onclick="fillFullCashForSelected()">
                                <i class="bi bi-check2-all me-1"></i> Fill Full Cash
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-danger fw-semibold" onclick="markCreditForSelected()">
                                <i class="bi bi-clock-history me-1"></i> Zero Cash (Credit)
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="clearInputs()">
                                <i class="bi bi-arrow-counterclockwise"></i> Clear
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Invoices Table Card -->
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <h6 class="mb-0 fw-bold text-navy">
                        <i class="bi bi-table me-2"></i>Dispatched Direct Invoices Pending Evening Settlement
                    </h6>
                    <div class="d-flex align-items-center gap-2">
                        <div class="input-group input-group-sm" style="width: 240px;">
                            <span class="input-group-text bg-light"><i class="bi bi-search"></i></span>
                            <input type="text" id="recoveryLiveTableSearch" class="form-control form-control-sm" placeholder="Instant filter shop / bill #..." autocomplete="off">
                            <button type="button" id="btnClearLiveSearch" class="btn btn-outline-secondary d-none" title="Clear Search">
                                <i class="bi bi-x"></i>
                            </button>
                        </div>
                        <span class="badge bg-light text-dark border" id="recoveryBillsCountBadge">
                            <?= count($invoices) ?> Direct Bills Found
                        </span>
                    </div>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0" id="recoveryTable">
                            <thead class="table-light text-muted small text-uppercase text-nowrap">
                                <tr>
                                    <th style="width: 36px;" class="ps-3 text-center">
                                        <input type="checkbox" id="selectAllCheckbox" class="form-check-input" onclick="toggleSelectAll(this)" title="Select All">
                                    </th>
                                    <th style="width: 40px;" class="text-center">#</th>
                                    <th class="text-nowrap">Bill #</th>
                                    <th class="text-nowrap">Date</th>
                                    <th>Customer / Shop</th>
                                    <th class="text-nowrap">Area</th>
                                    <th class="text-nowrap">Delivery By</th>
                                    <th class="text-end text-nowrap">Bill Net</th>
                                    <th class="text-end text-nowrap">Paid So Far</th>
                                    <th class="text-end text-nowrap">Balance Due</th>
                                    <th class="text-center text-nowrap" style="min-width: 150px;">Cash Collected Today</th>
                                    <th class="text-end text-nowrap" style="min-width: 130px;">Bill Status</th>
                                    <th style="min-width: 140px;">Remarks</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($invoices)): ?>
                                    <tr>
                                        <td colspan="13" class="text-center py-5 text-muted">
                                            <i class="bi bi-check-circle fs-1 text-success d-block mb-2"></i>
                                            <div class="fw-bold fs-6">No unsettled direct bills found!</div>
                                            <div class="small">All direct sales for the selected date are already settled or no bills exist.</div>
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($invoices as $idx => $inv): 
                                        $netAmount   = (float)$inv['net_amount'];
                                        $paidAmount  = (float)$inv['paid_amount'];
                                        $returnAmt   = (float)$inv['return_amount'];
                                        $balanceDue  = max(0.00, round($netAmount - $paidAmount - $returnAmt, 2));
                                        $isSettled   = ($inv['status'] === 'settled');
                                        $searchHaystack = strtolower(trim(
                                            ($inv['invoice_number'] ?? '') . ' ' .
                                            ($inv['customer_name'] ?? '') . ' ' .
                                            ($inv['owner_name'] ?? '') . ' ' .
                                            ($inv['customer_code'] ?? '') . ' ' .
                                            ($inv['area_name'] ?? '') . ' ' .
                                            ($inv['salesman_name'] ?? '')
                                        ));
                                    ?>
                                        <tr class="recovery-row" id="row_<?= $inv['id'] ?>" data-balance="<?= $balanceDue ?>" data-net="<?= $netAmount ?>" data-custbal="<?= (float)$inv['current_balance'] ?>" data-search="<?= htmlspecialchars($searchHaystack, ENT_QUOTES, 'UTF-8') ?>">
                                            <td class="ps-3 text-center">
                                                <input type="checkbox" name="selected_invoices[]" value="<?= $inv['id'] ?>" 
                                                       class="form-check-input row-select-cb" 
                                                       id="cb_<?= $inv['id'] ?>" 
                                                       <?= (!$isSettled || $balanceDue > 0) ? 'checked' : '' ?>
                                                       onchange="onRowSelectionChange(<?= $inv['id'] ?>)">
                                            </td>
                                            <td class="text-center text-muted small"><?= $idx + 1 ?></td>
                                            <td class="fw-bold text-navy text-nowrap">
                                                <a href="<?= APP_URL ?>/modules/invoices/view.php?id=<?= $inv['id'] ?>" target="_blank" class="text-decoration-none">
                                                    <?= htmlspecialchars($inv['invoice_number']) ?>
                                                </a>
                                            </td>
                                            <td class="small text-nowrap"><?= date('d-M-y', strtotime($inv['invoice_date'])) ?></td>
                                            <td>
                                                <div class="fw-bold text-dark"><?= customer_ledger_link($inv['customer_id'], (string)$inv['customer_name']) ?></div>
                                                <small class="text-muted"><?= htmlspecialchars($inv['owner_name'] ?: '') ?> &bull; Total Ledger: <span class="<?= (float)$inv['current_balance'] > 0 ? 'text-danger fw-bold' : 'text-success' ?>" id="lbl_cust_curr_<?= $inv['id'] ?>"><?= format_currency((float)$inv['current_balance']) ?></span></small>
                                            </td>
                                            <td class="small text-nowrap"><span class="badge bg-light text-dark border"><?= htmlspecialchars($inv['area_name'] ?: '-') ?></span></td>
                                            <td class="small text-muted text-nowrap"><?= htmlspecialchars($inv['salesman_name'] ?: 'Direct Supply') ?></td>
                                            <td class="text-end fw-bold text-dark text-nowrap"><?= format_currency($netAmount) ?></td>
                                            <td class="text-end text-success small text-nowrap"><?= $paidAmount > 0 ? format_currency($paidAmount) : '-' ?></td>
                                            <td class="text-end fw-bold text-primary text-nowrap" id="lbl_bal_<?= $inv['id'] ?>"><?= format_currency($balanceDue) ?></td>
                                            <td>
                                                <div class="input-group input-group-sm">
                                                    <span class="input-group-text bg-light text-muted py-0 px-2">Rs</span>
                                                    <input type="number" step="0.01" min="0" 
                                                           name="items[<?= $inv['id'] ?>][cash]" 
                                                           id="cash_<?= $inv['id'] ?>" 
                                                           class="form-control form-control-sm text-end fw-bold text-success cash-input" 
                                                           placeholder="0"
                                                           value="<?= $balanceDue > 0 ? number_format($balanceDue, 2, '.', '') : '0.00' ?>"
                                                           oninput="recalcRow(<?= $inv['id'] ?>)">
                                                </div>
                                            </td>
                                            <td class="text-end text-nowrap" id="lbl_rem_credit_<?= $inv['id'] ?>">
                                                <span class="badge bg-success"><i class="bi bi-check2-circle me-1"></i>100% Paid</span>
                                            </td>
                                            <td>
                                                <input type="text" name="items[<?= $inv['id'] ?>][remarks]" 
                                                       class="form-control form-control-sm" 
                                                       placeholder="Recovery note...">
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    <tr id="recoveryNoMatchRow" class="d-none">
                                        <td colspan="13" class="text-center py-4 text-muted">
                                            <i class="bi bi-search me-1"></i> No matching shops or bills found for your search.
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                            <?php if (!empty($invoices)): ?>
                                <tfoot class="table-light fw-bold text-nowrap">
                                    <tr>
                                        <td colspan="7" class="text-end text-uppercase ps-3">Total Direct Recovery Summary:</td>
                                        <td class="text-end text-dark"><?= format_currency($totalGrossSum) ?></td>
                                        <td class="text-end text-success"><?= format_currency($totalAlreadyPaid) ?></td>
                                        <td class="text-end text-primary"><?= format_currency($totalBalanceDue) ?></td>
                                        <td class="text-end text-success fs-6" id="footCashTotal">Rs 0.00</td>
                                        <td class="text-end text-danger fs-6" id="footRemCreditTotal">Rs 0.00</td>
                                        <td></td>
                                    </tr>
                                </tfoot>
                            <?php endif; ?>
                        </table>
                    </div>
                </div>
                <?php if (!empty($invoices)): ?>
                    <div class="card-footer bg-white py-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <div class="text-muted small">
                            <i class="bi bi-info-circle me-1 text-primary"></i>
                            Checked bills will be marked <strong>Settled</strong>. Cash collected will automatically post customer receipts & decrease balance.
                        </div>
                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-success fw-bold px-4 shadow-sm" id="btnSubmitRecovery">
                                <i class="bi bi-check2-circle me-1"></i> Save Evening Recovery & Settle Bills
                            </button>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>

<script>
function toggleSelectAll(masterCb) {
    const cbs = document.querySelectorAll('.row-select-cb');
    cbs.forEach(cb => {
        const row = cb.closest('tr');
        if (row && row.style.display === 'none') {
            return;
        }
        cb.checked = masterCb.checked;
        if (cb.checked) {
            row.classList.remove('opacity-50');
        } else {
            row.classList.add('opacity-50');
        }
    });
    recalcAll();
}

function onRowSelectionChange(invId) {
    const cb = document.getElementById('cb_' + invId);
    const row = document.getElementById('row_' + invId);
    if (cb && row) {
        if (cb.checked) {
            row.classList.remove('opacity-50');
        } else {
            row.classList.add('opacity-50');
        }
    }
    recalcAll();
}

function recalcRow(invId) {
    const row = document.getElementById('row_' + invId);
    if (!row) return;

    const balanceDue   = parseFloat(row.getAttribute('data-balance')) || 0;
    const custTotalBal = parseFloat(row.getAttribute('data-custbal')) || 0;
    const cashInp      = document.getElementById('cash_' + invId);
    let cash           = parseFloat(cashInp.value) || 0;

    if (cash < 0) {
        cash = 0;
        cashInp.value = '0.00';
    }

    const cashForBill    = Math.min(cash, balanceDue);
    const extraForOldBal = Math.max(0, cash - balanceDue);
    const remBillCredit  = Math.max(0, balanceDue - cash);

    const lblStatus = document.getElementById('lbl_rem_credit_' + invId);
    if (lblStatus) {
        if (cash >= balanceDue && balanceDue > 0) {
            let badgeHtml = '<span class="badge bg-success"><i class="bi bi-check2-circle me-1"></i>100% Paid</span>';
            if (extraForOldBal > 0) {
                badgeHtml += `<small class="text-success fw-bold d-block mt-1">+Rs ${extraForOldBal.toLocaleString('en-US', {minimumFractionDigits:2})} to old ledger</small>`;
            }
            lblStatus.innerHTML = badgeHtml;
        } else if (cash > 0 && cash < balanceDue) {
            lblStatus.innerHTML = `<span class="badge bg-warning text-dark">Partial</span><small class="text-danger fw-semibold d-block mt-1">Bill Bal: Rs ${remBillCredit.toLocaleString('en-US', {minimumFractionDigits:2})}</small>`;
        } else {
            lblStatus.innerHTML = `<span class="badge bg-danger">Full Credit</span><small class="text-muted d-block mt-1">Rs ${remBillCredit.toLocaleString('en-US', {minimumFractionDigits:2})}</small>`;
        }
    }

    recalcAll();
}

function recalcAll() {
    let totalCashCollected = 0.0;
    let totalRemCredit = 0.0;
    let selectedCount = 0;

    document.querySelectorAll('.recovery-row').forEach(row => {
        const cb = row.querySelector('.row-select-cb');
        const balanceDue = parseFloat(row.getAttribute('data-balance')) || 0;
        const cashInp = row.querySelector('.cash-input');
        const cash = parseFloat(cashInp.value) || 0;

        if (cb && cb.checked) {
            selectedCount++;
            totalCashCollected += cash;
            totalRemCredit += Math.max(0, balanceDue - cash);
        }
    });

    const curr = "<?= DEFAULT_CURRENCY ?>";
    const metricCash = document.getElementById('metricCashTotal');
    const metricCount = document.getElementById('metricSelectedCount');
    const metricCredit = document.getElementById('metricRemainingCredit');
    const footCash = document.getElementById('footCashTotal');
    const footCredit = document.getElementById('footRemCreditTotal');

    if (metricCash) metricCash.innerText = curr + ' ' + totalCashCollected.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    if (metricCount) metricCount.innerText = selectedCount + ' bill' + (selectedCount === 1 ? '' : 's') + ' selected';
    if (metricCredit) metricCredit.innerText = curr + ' ' + totalRemCredit.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    if (footCash) footCash.innerText = curr + ' ' + totalCashCollected.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    if (footCredit) footCredit.innerText = curr + ' ' + totalRemCredit.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
}

function fillFullCashForSelected() {
    document.querySelectorAll('.recovery-row').forEach(row => {
        if (row.style.display === 'none') return;
        const cb = row.querySelector('.row-select-cb');
        if (cb && cb.checked) {
            const balanceDue = parseFloat(row.getAttribute('data-balance')) || 0;
            const cashInp = row.querySelector('.cash-input');
            if (cashInp) {
                cashInp.value = balanceDue.toFixed(2);
            }
            const invId = cb.value;
            recalcRow(invId);
        }
    });
    recalcAll();
}

function markCreditForSelected() {
    document.querySelectorAll('.recovery-row').forEach(row => {
        if (row.style.display === 'none') return;
        const cb = row.querySelector('.row-select-cb');
        if (cb && cb.checked) {
            const cashInp = row.querySelector('.cash-input');
            if (cashInp) {
                cashInp.value = '0.00';
            }
            const invId = cb.value;
            recalcRow(invId);
        }
    });
    recalcAll();
}

function clearInputs() {
    document.querySelectorAll('.cash-input').forEach(inp => {
        inp.value = '0.00';
    });
    document.querySelectorAll('.recovery-row').forEach(row => {
        const balanceDue = parseFloat(row.getAttribute('data-balance')) || 0;
        const cb = row.querySelector('.row-select-cb');
        const invId = cb.value;
        const lblCredit = document.getElementById('lbl_rem_credit_' + invId);
        if (lblCredit) {
            lblCredit.innerText = 'Rs ' + balanceDue.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
        }
    });
    recalcAll();
}

function filterRecoveryRows(query) {
    const q = (query || '').trim();
    const rows = document.querySelectorAll('.recovery-row');
    let visibleCount = 0;

    rows.forEach(row => {
        const hay = row.getAttribute('data-search') || '';
        const matched = q === ''
            ? true
            : (typeof window.dmsMatchSearchTokens === 'function'
                ? window.dmsMatchSearchTokens(hay, q)
                : hay.includes(q.toLowerCase()));
        row.style.display = matched ? '' : 'none';
        if (matched) visibleCount++;
    });

    const noMatchRow = document.getElementById('recoveryNoMatchRow');
    if (noMatchRow) {
        noMatchRow.classList.toggle('d-none', visibleCount > 0 || rows.length === 0);
    }

    const badge = document.getElementById('recoveryBillsCountBadge');
    if (badge) {
        badge.innerText = q === ''
            ? `${rows.length} Direct Bills Found`
            : `${visibleCount} of ${rows.length} Bills Shown`;
    }

    const btnClear = document.getElementById('btnClearLiveSearch');
    if (btnClear) {
        btnClear.classList.toggle('d-none', q === '');
    }
}

document.addEventListener('DOMContentLoaded', function() {
    // Initial calculation on load
    document.querySelectorAll('.recovery-row').forEach(row => {
        const cb = row.querySelector('.row-select-cb');
        if (cb) {
            recalcRow(cb.value);
        }
    });

    const topSearch = document.getElementById('recoverySearchInput');
    const tableSearch = document.getElementById('recoveryLiveTableSearch');
    const btnClearLive = document.getElementById('btnClearLiveSearch');

    if (tableSearch) {
        tableSearch.addEventListener('input', function() {
            filterRecoveryRows(this.value);
        });
        tableSearch.addEventListener('keydown', function(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
            } else if (e.key === 'Escape') {
                this.value = '';
                filterRecoveryRows('');
            }
        });
    }

    if (topSearch) {
        topSearch.addEventListener('input', function() {
            if (tableSearch) tableSearch.value = this.value;
            filterRecoveryRows(this.value);
        });
        topSearch.addEventListener('keydown', function(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
            } else if (e.key === 'Escape') {
                this.value = '';
                if (tableSearch) tableSearch.value = '';
                filterRecoveryRows('');
            }
        });
    }

    if (btnClearLive) {
        btnClearLive.addEventListener('click', function() {
            if (tableSearch) tableSearch.value = '';
            if (topSearch) topSearch.value = '';
            filterRecoveryRows('');
            if (tableSearch) tableSearch.focus();
        });
    }

    const form = document.getElementById('recoveryForm');
    if (form) {
        form.addEventListener('submit', function(e) {
            const checkedCount = document.querySelectorAll('.row-select-cb:checked').length;
            if (checkedCount === 0) {
                e.preventDefault();
                alert('Please select at least one bill to settle.');
                return false;
            }

            const totalCash = document.getElementById('footCashTotal')?.innerText || 'Rs 0.00';
            if (!confirm(`Are you sure you want to finalize recovery for ${checkedCount} bill(s)?\nTotal Cash to Deposit: ${totalCash}`)) {
                e.preventDefault();
                return false;
            }
        });
    }
});
</script>

<?php require_once INCLUDES_PATH . '/footer.php'; ?>