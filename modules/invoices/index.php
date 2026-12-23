<?php
/**
 * DMS - Distribution Management System
 * Sales Invoices - Index Listing
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';
require_once INCLUDES_PATH . '/accounting_functions.php';

require_login();
require_permission('invoices_view');

$pageTitle = 'Sales Invoices & Bills';
$activeMenu = 'invoices';
$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => APP_URL . '/dashboard.php'],
    ['label' => 'Sales Invoices', 'url' => '']
];

// Handle Direct Settle Modal Submission (POST)
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'direct_settle_invoice') {
    if (!has_any_permission(['invoices_direct_recovery', 'invoices_create', 'settlements_create', 'payments_manage'])) {
        set_flash('danger', 'Access denied. You do not have permission to settle invoices.');
        redirect('index.php');
    }

    $invId          = (int)($_POST['invoice_id'] ?? 0);
    $settleDate     = sanitize_input($_POST['settle_date'] ?? date('Y-m-d'));
    $depositAccId   = (int)($_POST['deposit_account_id'] ?? 0);
    if ($depositAccId <= 0) {
        $depositAccId = resolve_default_cash_account_id();
    }
    $paymentMode    = sanitize_input($_POST['payment_mode'] ?? 'cash');
    $amountReceived = (float)($_POST['amount_received'] ?? 0);
    $returnAmount   = (float)($_POST['return_amount'] ?? 0);
    $discountAmount = (float)($_POST['discount_amount'] ?? 0);
    $remarks        = sanitize_input($_POST['remarks'] ?? '');
    $returnQuery    = trim((string)($_POST['return_query'] ?? ''));

    try {
        $res = settle_invoice_directly(
            $invId,
            $amountReceived,
            $settleDate,
            $depositAccId,
            $paymentMode,
            $remarks,
            (int)current_user_id(),
            $discountAmount,
            $returnAmount
        );

        $msg = "Bill <strong>{$res['invoice_number']}</strong> ({$res['customer_name']}) settled!";
        if ($res['cash_received'] > 0) {
            $msg .= " Received: <strong>" . format_currency($res['cash_received']) . "</strong>";
        }
        if ($res['return_amount'] > 0) {
            $msg .= " | Return: <strong class=\"text-warning-emphasis\">" . format_currency($res['return_amount']) . "</strong> (<code>{$res['return_number']}</code> &mdash; <a href=\"../returns/create.php?invoice_id={$res['invoice_id']}&customer_id={$res['customer_id']}&amount={$res['return_amount']}\" class=\"alert-link\">Settle Stock Return now</a> or click <i class=\"bi bi-box-seam\"></i> in Actions)";
        }
        if ($res['discount_amount'] > 0) {
            $msg .= " | Discount: <strong class=\"text-info\">" . format_currency($res['discount_amount']) . "</strong>";
        }
        if (!empty($res['payment_number'])) {
            $msg .= " (Receipt: <code>{$res['payment_number']}</code>)";
        }
        if ($res['excess_credit'] > 0) {
            $msg .= " &mdash; Excess <strong>" . format_currency($res['excess_credit']) . "</strong> applied to customer ledger.";
        } elseif ($res['remaining_balance'] > 0) {
            $msg .= " &mdash; Remaining balance on bill: <strong class=\"text-danger\">" . format_currency($res['remaining_balance']) . "</strong>.";
        }
        set_flash('success', $msg);
    } catch (Exception $e) {
        set_flash('danger', 'Settlement failed: ' . htmlspecialchars($e->getMessage()));
    }

    $redirectUrl = 'index.php' . ($returnQuery !== '' ? ('?' . ltrim($returnQuery, '?')) : '');
    redirect($redirectUrl);
}

// Filters
$startDate  = !empty($_GET['start_date']) ? sanitize_input($_GET['start_date']) : date('Y-m-d');
$endDate    = !empty($_GET['end_date']) ? sanitize_input($_GET['end_date']) : date('Y-m-d');
$customerId = isset($_GET['customer_id']) ? (int)$_GET['customer_id'] : 0;
$bookerId   = isset($_GET['booker_id']) ? (int)$_GET['booker_id'] : 0;
$salesmanId = isset($_GET['salesman_id']) ? (int)$_GET['salesman_id'] : 0;
$status     = sanitize_input($_GET['status'] ?? '');
$recStatus  = sanitize_input($_GET['rec_status'] ?? '');
$creditOnly = !empty($_GET['credit_only']) && (string)$_GET['credit_only'] === '1';
$search     = sanitize_input($_GET['q'] ?? '');

$where = ["inv.invoice_date BETWEEN ? AND ?"];
$params = [$startDate, $endDate];

if ($customerId > 0) {
    $where[] = "inv.customer_id = ?";
    $params[] = $customerId;
}
if ($bookerId > 0) {
    $where[] = "inv.booker_id = ?";
    $params[] = $bookerId;
}
if ($salesmanId > 0) {
    $where[] = "inv.salesman_id = ?";
    $params[] = $salesmanId;
}
if (!empty($status)) {
    $where[] = "inv.status = ?";
    $params[] = $status;
} else {
    $where[] = "inv.status != 'cancelled'";
}
if (!empty($recStatus)) {
    $where[] = "inv.reconciliation_status = ?";
    $params[] = $recStatus;
}
if ($creditOnly) {
    $where[] = "inv.credit_amount > 0";
}
if (!empty($search)) {
    $where[] = "(inv.invoice_number LIKE ? OR c.shop_name LIKE ?)";
    $params[] = "%{$search}%";
    $params[] = "%{$search}%";
}

$whereClause = implode(" AND ", $where);

// Summary Stats
$statsSql = "
    SELECT 
        COUNT(inv.id) as total_bills,
        SUM(CASE WHEN inv.status = 'finalized' THEN 1 ELSE 0 END) as in_route_count,
        SUM(CASE WHEN inv.status = 'settled' THEN 1 ELSE 0 END) as settled_count,
        SUM(inv.net_amount) as total_gross_value,
        SUM(inv.paid_amount) as total_cash_received,
        SUM(inv.credit_amount) as total_credit_given,
        SUM(inv.return_amount) as total_returns_val
    FROM sales_invoices inv
    JOIN customers c ON inv.customer_id = c.id
    WHERE {$whereClause}
";
$stats = db_fetch_one($statsSql, $params) ?: [
    'total_bills' => 0,
    'in_route_count' => 0,
    'settled_count' => 0,
    'total_gross_value' => 0.0,
    'total_cash_received' => 0.0,
    'total_credit_given' => 0.0,
    'total_returns_val' => 0.0
];

// Fetch Invoices for DataTable (all records in filtered period, capped safely at 2000)
$totalRows = (int)db_fetch_val("
    SELECT COUNT(inv.id)
    FROM sales_invoices inv
    JOIN customers c ON inv.customer_id = c.id
    WHERE {$whereClause}
", $params);

if (function_exists('ensure_sales_invoices_edit_count_column')) {
    ensure_sales_invoices_edit_count_column();
}

$invoices = db_fetch_all("
    SELECT 
        inv.id,
        inv.invoice_number,
        inv.invoice_date,
        inv.order_id,
        inv.load_sheet_id,
        COALESCE(inv.edit_count, 0) as edit_count,
        inv.customer_id,
        c.shop_name as customer_name,
        c.phone as customer_phone,
        c.current_balance as customer_balance,
        a.area_name,
        b.booker_name,
        s.salesman_name,
        inv.gross_amount,
        inv.net_amount,
        inv.paid_amount,
        inv.credit_amount,
        inv.return_amount,
        COALESCE(inv.settlement_discount, 0) as settlement_discount,
        inv.status,
        inv.reconciliation_status,
        inv.payment_status,
        inv.created_at,
        (SELECT COUNT(*) FROM settlement_items si_chk JOIN settlements st_chk ON st_chk.id = si_chk.settlement_id WHERE si_chk.invoice_id = inv.id AND COALESCE(st_chk.remarks, '') NOT LIKE 'Direct Settlement%') as settled_item_cnt,
        (
            EXISTS (
                SELECT 1
                FROM delivery_run_bills drb_chk
                JOIN delivery_runs dr_chk ON dr_chk.id = drb_chk.delivery_run_id
                WHERE drb_chk.invoice_id = inv.id AND dr_chk.status != 'cancelled'
                  AND COALESCE(dr_chk.route_notes, '') != 'Direct Settlement Credit Sheet'
            )
            OR (
                inv.load_sheet_id IS NOT NULL AND EXISTS (
                    SELECT 1
                    FROM delivery_runs dr_ls
                    WHERE dr_ls.load_sheet_id = inv.load_sheet_id AND dr_ls.status != 'cancelled'
                      AND COALESCE(dr_ls.route_notes, '') != 'Direct Settlement Credit Sheet'
                )
            )
            OR (
                inv.order_id IS NOT NULL AND EXISTS (
                    SELECT 1
                    FROM load_sheet_orders lso_chk
                    JOIN delivery_runs dr_ord ON dr_ord.load_sheet_id = lso_chk.load_sheet_id
                    WHERE lso_chk.order_id = inv.order_id AND dr_ord.status != 'cancelled'
                      AND COALESCE(dr_ord.route_notes, '') != 'Direct Settlement Credit Sheet'
                )
            )
        ) as has_active_credit_sheet,
        (SELECT COUNT(*) FROM sales_returns sr_all WHERE sr_all.invoice_id = inv.id AND sr_all.status != 'cancelled') as sr_total_cnt,
        (SELECT sr_p.id FROM sales_returns sr_p WHERE sr_p.invoice_id = inv.id AND sr_p.status != 'cancelled' AND COALESCE(sr_p.stock_settled, 1) = 0 ORDER BY sr_p.id DESC LIMIT 1) as sr_pending_id,
        (SELECT sr_p.settlement_id FROM sales_returns sr_p WHERE sr_p.invoice_id = inv.id AND sr_p.status != 'cancelled' AND COALESCE(sr_p.stock_settled, 1) = 0 ORDER BY sr_p.id DESC LIMIT 1) as sr_pending_settlement_id,
        (SELECT COALESCE(sr_p.total_amount, 0) FROM sales_returns sr_p WHERE sr_p.invoice_id = inv.id AND sr_p.status != 'cancelled' AND COALESCE(sr_p.stock_settled, 1) = 0 ORDER BY sr_p.id DESC LIMIT 1) as sr_pending_amount
    FROM sales_invoices inv
    JOIN customers c ON inv.customer_id = c.id
    JOIN areas a ON inv.area_id = a.id
    JOIN bookers b ON inv.booker_id = b.id
    LEFT JOIN salesmen s ON inv.salesman_id = s.id
    WHERE {$whereClause}
    ORDER BY inv.invoice_number ASC, inv.id ASC
    LIMIT 2000
", $params);

// Dropdown lists
$customers = db_fetch_all("SELECT id, shop_name FROM customers WHERE is_deleted = 0 ORDER BY shop_name ASC");
$bookers   = db_fetch_all("SELECT id, booker_name FROM bookers WHERE is_active = 1 ORDER BY booker_name ASC");
$salesmen  = db_fetch_all("SELECT id, salesman_name FROM salesmen WHERE is_active = 1 ORDER BY salesman_name ASC");
$liquidAccounts = db_fetch_all("
    SELECT id, account_code, account_name, sub_type
    FROM accounts
    WHERE sub_type IN ('cash', 'bank', 'wallet') AND is_active = 1
    ORDER BY CASE sub_type WHEN 'cash' THEN 1 WHEN 'bank' THEN 2 WHEN 'wallet' THEN 3 END, account_code ASC
");

require_once INCLUDES_PATH . '/header.php';
require_once INCLUDES_PATH . '/sidebar.php';
require_once INCLUDES_PATH . '/topbar.php';

?>

<div class="content-wrapper">
    <div class="container-fluid">
        <!-- Page Title & Header Actions -->
        <div class="d-flex justify-content-between align-items-center mb-4">
            <div>
                <h4 class="mb-1 text-navy fw-bold">
                    <i class="bi bi-receipt me-2"></i>Sales Invoices & Bills
                </h4>
                <p class="text-muted small mb-0">Manage customer sales memos, route dispatch billing, printouts and recovery status</p>
            </div>
            <div class="d-flex gap-2">
                <button type="button" id="btnBatchPrintSelected" class="btn btn-success fw-bold shadow-sm" onclick="batchPrintSelected()" style="display: none;">
                    <i class="bi bi-printer-fill me-1"></i> Print Selected (<span id="selectedCountSpan">0</span> Bills)
                </button>
                <a href="batch_print.php?date=<?= urlencode($startDate) ?>" target="_blank" class="btn btn-outline-primary shadow-sm" title="Batch Print Bills for Selected Date">
                    <i class="bi bi-printer me-1"></i> Batch Print Date
                </a>
                <?php if (has_permission('invoices_create')): ?>
                    <a href="recovery.php" class="btn btn-navy shadow-sm fw-bold">
                        <i class="bi bi-cash-stack me-1"></i> Evening Recovery Sheet
                    </a>
                    <a href="create.php" class="btn btn-primary shadow-sm">
                        <i class="bi bi-plus-circle me-1"></i> Direct Invoice <kbd class="bg-navy ms-1">F7</kbd>
                    </a>
                <?php endif; ?>
            </div>
        </div>

        <!-- Metric Cards -->
        <div class="row g-3 mb-4">
            <div class="col-sm-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100 border-start border-primary border-4">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase fw-bold">Total Bills</div>
                        <div class="fs-4 fw-bold text-dark mt-1"><?= number_format($stats['total_bills']) ?></div>
                        <div class="small text-muted mt-1">Total Invoiced: <?= format_currency((float)$stats['total_gross_value']) ?></div>
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100 border-start border-warning border-4">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase fw-bold">Active in Route</div>
                        <div class="fs-4 fw-bold text-warning mt-1"><?= number_format($stats['in_route_count']) ?></div>
                        <div class="small text-muted mt-1">Pending route settlement</div>
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100 border-start border-success border-4">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase fw-bold">Settled Bills</div>
                        <div class="fs-4 fw-bold text-success mt-1"><?= number_format($stats['settled_count']) ?></div>
                        <div class="small text-success mt-1">Cash: <?= format_currency((float)$stats['total_cash_received']) ?></div>
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100 border-start border-danger border-4 <?= $creditOnly ? 'bg-danger-subtle' : '' ?>" role="button" onclick="toggleCreditOnlyFilter()" title="Click to toggle Credit Bills Only">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center">
                            <div class="text-muted small text-uppercase fw-bold">Credit Given & Returns</div>
                            <span class="badge <?= $creditOnly ? 'bg-danger' : 'bg-danger-subtle text-danger border border-danger-subtle' ?>">
                                <?= $creditOnly ? 'Filtered' : 'Click to Filter' ?>
                            </span>
                        </div>
                        <div class="fs-5 fw-bold text-danger mt-1">Cr: <?= format_currency((float)$stats['total_credit_given']) ?></div>
                        <div class="small text-muted mt-1">Ret: <?= format_currency((float)$stats['total_returns_val']) ?></div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Filter Card -->
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-body">
                <form method="GET" action="index.php" id="invoiceFilterForm" class="row g-2 align-items-end">
                    <input type="hidden" name="credit_only" id="creditOnlyInput" value="<?= $creditOnly ? '1' : '' ?>">
                    <div class="col-md-2">
                        <label class="form-label small fw-bold">From Date</label>
                        <input type="date" name="start_date" class="form-control form-control-sm" value="<?= htmlspecialchars($startDate) ?>">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-bold">To Date</label>
                        <input type="date" name="end_date" class="form-control form-control-sm" value="<?= htmlspecialchars($endDate) ?>">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-bold">Customer</label>
                        <select name="customer_id" class="form-select form-select-sm">
                            <option value="">-- All Customers --</option>
                            <?php foreach ($customers as $c): ?>
                                <option value="<?= $c['id'] ?>" <?= $customerId === (int)$c['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($c['shop_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-bold">Booker</label>
                        <select name="booker_id" class="form-select form-select-sm">
                            <option value="">-- All Bookers --</option>
                            <?php foreach ($bookers as $b): ?>
                                <option value="<?= $b['id'] ?>" <?= $bookerId === (int)$b['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($b['booker_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-bold">Status</label>
                        <select name="status" class="form-select form-select-sm">
                            <option value="">-- All Statuses --</option>
                            <option value="draft" <?= $status === 'draft' ? 'selected' : '' ?>>Draft</option>
                            <option value="finalized" <?= $status === 'finalized' ? 'selected' : '' ?>>In Route (Dispatched)</option>
                            <option value="settled" <?= $status === 'settled' ? 'selected' : '' ?>>Settled</option>
                            <option value="cancelled" <?= $status === 'cancelled' ? 'selected' : '' ?>>Cancelled</option>
                        </select>
                    </div>
                    <div class="col-md-2 d-flex gap-2">
                        <button type="submit" class="btn btn-sm btn-primary flex-grow-1">
                            <i class="bi bi-filter"></i> Filter
                        </button>
                        <a href="index.php" class="btn btn-sm btn-outline-secondary" title="Reset Filters">
                            <i class="bi bi-arrow-counterclockwise"></i>
                        </a>
                    </div>
                </form>
            </div>
        </div>

        <!-- Invoices Table -->
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                <span class="fw-bold text-navy">
                    <i class="bi bi-receipt-cutoff me-1"></i> Sales Bills (<?= number_format($totalRows) ?>)
                    <?php if ($creditOnly): ?>
                        <span class="badge bg-danger ms-2">Credit Bills Only</span>
                    <?php endif; ?>
                </span>
                <div class="d-flex align-items-center gap-2">
                    <button type="button" id="btnToggleStatusCol" onclick="toggleStatusColumn()" class="btn btn-sm btn-outline-secondary">
                        <i class="bi bi-eye me-1"></i> Show Status
                    </button>
                    <button type="button" onclick="toggleCreditOnlyFilter()" class="btn btn-sm <?= $creditOnly ? 'btn-danger fw-bold' : 'btn-outline-danger' ?>">
                        <i class="bi <?= $creditOnly ? 'bi-x-circle' : 'bi-funnel' ?> me-1"></i>
                        <?= $creditOnly ? 'Credit Bills Only (Clear)' : 'Credit Bills Only' ?>
                    </button>
                </div>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 dms-datatable">
                        <thead class="table-light text-muted small text-uppercase">
                            <tr>
                                <th style="width: 36px;" class="ps-3 text-center" data-orderable="false">
                                    <input type="checkbox" id="selectAllBills" class="form-check-input" onclick="toggleSelectAllBills(this)" title="Select All">
                                </th>
                                <th class="ps-2">Bill #</th>
                                <th data-dt-type="date">Date</th>
                                <th>Customer / Shop</th>
                                <th>Route / Area</th>
                                <th>Booker</th>
                                <th>Salesman</th>
                                <th class="text-end" data-dt-type="number">Bill Net</th>
                                <th class="text-end" data-dt-type="number">Cash</th>
                                <th class="text-end" data-dt-type="number">Credit</th>
                                <th class="text-center status-col d-none">Status</th>
                                <th class="text-end pe-3" data-orderable="false">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($invoices)): ?>
                                <tr>
                                    <td colspan="12" class="text-center py-5 text-muted">
                                        <i class="bi bi-inbox fs-2 d-block mb-2 text-secondary"></i>
                                        No sales invoices found matching the selected criteria.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($invoices as $inv): ?>
                                    <tr>
                                        <td class="ps-3 text-center">
                                            <?php if ($inv['status'] !== 'cancelled'): ?>
                                                <input type="checkbox" name="selected_invoices[]" value="<?= $inv['id'] ?>" class="form-check-input bill-select-cb" onchange="updateSelectedCount()">
                                            <?php endif; ?>
                                        </td>
                                        <td class="ps-2 fw-bold text-navy">
                                            <a href="view.php?id=<?= $inv['id'] ?>" class="text-decoration-none">
                                                <?= htmlspecialchars($inv['invoice_number']) ?>
                                            </a>
                                        </td>
                                        <td data-sort="<?= strtotime($inv['invoice_date']) ?>"><?= date('d-M-Y', strtotime($inv['invoice_date'])) ?></td>
                                        <td>
                                            <div class="fw-semibold text-dark"><?= customer_ledger_link($inv['customer_id'], (string)$inv['customer_name']) ?></div>
                                        </td>
                                        <td><span class="badge bg-light text-dark border"><?= htmlspecialchars($inv['area_name']) ?></span></td>
                                        <td class="small text-muted"><?= htmlspecialchars($inv['booker_name']) ?></td>
                                        <td class="small text-muted"><?= htmlspecialchars($inv['salesman_name'] ?: 'Route Delivery') ?></td>
                                        <td class="text-end fw-bold text-dark" data-sort="<?= (float)$inv['net_amount'] ?>">
                                            <?= format_currency((float)$inv['net_amount']) ?>
                                        </td>
                                        <td class="text-end text-success fw-semibold" data-sort="<?= (float)$inv['paid_amount'] ?>">
                                            <?= (float)$inv['paid_amount'] > 0 ? format_currency((float)$inv['paid_amount']) : '-' ?>
                                        </td>
                                        <td class="text-end text-danger fw-semibold" data-sort="<?= (float)$inv['credit_amount'] ?>">
                                            <?= (float)$inv['credit_amount'] > 0 ? format_currency((float)$inv['credit_amount']) : '-' ?>
                                        </td>
                                        <td class="text-center status-col d-none" data-sort="<?= htmlspecialchars($inv['status']) ?>">
                                            <?php if ($inv['status'] === 'settled'): ?>
                                                <span class="badge bg-success"><i class="bi bi-check2-circle me-1"></i>Settled</span>
                                            <?php elseif ($inv['status'] === 'finalized'): ?>
                                                <span class="badge bg-warning text-dark"><i class="bi bi-truck me-1"></i>In Route</span>
                                            <?php elseif ($inv['status'] === 'draft'): ?>
                                                <span class="badge bg-secondary">Draft</span>
                                            <?php else: ?>
                                                <span class="badge bg-danger"><?= htmlspecialchars($inv['status']) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end pe-3">
                                            <?php
                                                $invNetAmt        = round((float)$inv['net_amount'], 2);
                                                $invPaidAmt       = round((float)$inv['paid_amount'], 2);
                                                $invReturnAmt     = round((float)$inv['return_amount'], 2);
                                                $invDiscAmt       = round((float)($inv['settlement_discount'] ?? 0), 2);
                                                $invRemBal        = max(0.00, round($invNetAmt - $invPaidAmt - $invReturnAmt - $invDiscAmt, 2));
                                                $wasSettledBefore = ($inv['status'] === 'settled' || $inv['reconciliation_status'] === 'settled' || (int)($inv['settled_item_cnt'] ?? 0) > 0 || $invPaidAmt > 0.009 || $invDiscAmt > 0.009);
                                                $canDirectSettle  = has_any_permission(['invoices_direct_recovery', 'invoices_create', 'settlements_create', 'payments_manage']);
                                            ?>
                                            <div class="btn-group btn-group-sm">
                                                <a href="view.php?id=<?= $inv['id'] ?>" class="btn btn-outline-primary" title="View Bill Details">
                                                    <i class="bi bi-eye"></i>
                                                </a>
                                                <?php if ($canDirectSettle && !in_array($inv['status'], ['cancelled', 'draft'], true) && $invRemBal > 0.009): ?>
                                                    <button type="button"
                                                        class="btn <?= $wasSettledBefore ? 'btn-danger' : 'btn-success' ?>"
                                                        title="<?= $wasSettledBefore ? 'Settle Remaining Balance (' . format_currency($invRemBal) . ')' : 'Direct Settle Invoice (' . format_currency($invRemBal) . ')' ?>"
                                                        onclick='openDirectSettleModal(<?= json_encode([
                                                            "id"              => (int)$inv["id"],
                                                            "invoice_no"      => (string)$inv["invoice_number"],
                                                            "customer"        => (string)$inv["customer_name"],
                                                            "cust_balance"    => round((float)($inv["customer_balance"] ?? 0), 2),
                                                            "net_amount"      => $invNetAmt,
                                                            "paid_amount"     => $invPaidAmt,
                                                            "return_amount"   => $invReturnAmt,
                                                            "discount_amount" => $invDiscAmt,
                                                            "remaining"       => $invRemBal,
                                                            "is_partial"      => $wasSettledBefore
                                                        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>)'>
                                                        <i class="bi bi-cash-coin"></i>
                                                    </button>
                                                <?php endif; ?>
                                                <?php if ($inv['status'] !== 'cancelled'): ?>
                                                    <?php
                                                        $invEditLock = get_invoice_edit_lock_status(
                                                            $inv,
                                                            (int)($inv['settled_item_cnt'] ?? 0),
                                                            !empty($inv['has_active_credit_sheet'])
                                                        );
                                                        $editTitle = empty($inv['order_id'])
                                                            ? 'Edit Direct Bill (' . (int)($inv['edit_count'] ?? 0) . '/2 edits used)'
                                                            : 'Edit Bill & Pricing';
                                                    ?>
                                                    <?php if ($invEditLock['editable'] && has_permission('invoices_edit')): ?>
                                                    <a href="edit.php?id=<?= $inv['id'] ?>" class="btn btn-outline-warning" title="<?= htmlspecialchars($editTitle) ?>">
                                                        <i class="bi bi-pencil"></i>
                                                    </a>
                                                    <?php elseif (!$invEditLock['editable'] && has_permission('invoices_reopen')): ?>
                                                        <?php $invReopenSt = get_invoice_reopen_status($inv, (int)($inv['settled_item_cnt'] ?? 0), !empty($inv['has_active_credit_sheet']), (int)($inv['sr_total_cnt'] ?? 0), true); ?>
                                                        <?php if ($invReopenSt['reopenable']): ?>
                                                        <a href="action.php?action=reopen&id=<?= $inv['id'] ?>" class="btn btn-outline-warning" title="Reopen Settled Credit Bill for Editing"
                                                           onclick="return confirm('Reopen settled bill #<?= htmlspecialchars(addslashes($inv['invoice_number'])) ?> for editing?');">
                                                            <i class="bi bi-unlock"></i>
                                                        </a>
                                                        <?php endif; ?>
                                                    <?php endif; ?>
                                                    <a href="print.php?id=<?= $inv['id'] ?>" target="_blank" class="btn btn-outline-secondary" title="Print Customer Memo">
                                                        <i class="bi bi-printer"></i>
                                                    </a>
                                                    <?php if (function_exists('is_whatsapp_feature_enabled') && is_whatsapp_feature_enabled()): ?>
                                                    <button type="button" class="btn btn-outline-success" title="Send WhatsApp Bill via Open-WA" onclick="openWhatsAppDrawer({
                                                        invoiceId: <?= $inv['id'] ?>,
                                                        phone: '<?= addslashes(htmlspecialchars($inv['customer_phone'] ?? '')) ?>',
                                                        recipientName: '<?= addslashes(htmlspecialchars($inv['customer_name'] ?? '')) ?>',
                                                        title: 'WhatsApp Invoice #<?= addslashes(htmlspecialchars($inv['invoice_number'])) ?>',
                                                        contextNote: 'Bill #<?= addslashes(htmlspecialchars($inv['invoice_number'])) ?> (<?= format_currency((float)$inv['net_amount']) ?>)'
                                                    })">
                                                        <i class="bi bi-whatsapp"></i>
                                                    </button>
                                                    <?php endif; ?>
                                                    <?php
                                                        $srTotalCnt            = (int)($inv['sr_total_cnt'] ?? 0);
                                                        $srPendingId           = (int)($inv['sr_pending_id'] ?? 0);
                                                        $srPendingSettlementId = (int)($inv['sr_pending_settlement_id'] ?? 0);
                                                        $srPendingAmt          = (float)($inv['sr_pending_amount'] ?? 0);
                                                    ?>
                                                    <?php if ($srPendingId > 0): ?>
                                                        <a href="../returns/create.php?settlement_id=<?= $srPendingSettlementId ?>&invoice_id=<?= $inv['id'] ?>&customer_id=<?= $inv['customer_id'] ?>&amount=<?= $srPendingAmt ?>"
                                                           class="btn btn-warning text-dark fw-semibold"
                                                           title="Return Recorded — Stock Settlement Pending (<?= format_currency($srPendingAmt) ?>). Click to Settle Return Stock">
                                                            <i class="bi bi-box-seam"></i>
                                                        </a>
                                                    <?php elseif ($srTotalCnt === 0 && $invReturnAmt <= 0.009): ?>
                                                        <a href="../returns/create.php?invoice_id=<?= $inv['id'] ?>" class="btn btn-outline-danger" title="Sales Return">
                                                            <i class="bi bi-arrow-return-left"></i>
                                                        </a>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                                <?php if ($inv['status'] !== 'cancelled' && $inv['status'] !== 'settled' && has_permission('invoices_cancel')): ?>
                                                    <a href="action.php?action=cancel&id=<?= $inv['id'] ?>" class="btn btn-outline-danger" title="Cancel Invoice" onclick="return confirm('Are you sure you want to cancel this invoice?');">
                                                        <i class="bi bi-x-circle"></i>
                                                    </a>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('keydown', function(e) {
    if (e.key === 'F7') {
        e.preventDefault();
        window.location.href = 'create.php';
    }
});

function applyStatusColumnVisibility(show) {
    document.querySelectorAll('.status-col').forEach(function(el) {
        el.classList.toggle('d-none', !show);
    });
    var btn = document.getElementById('btnToggleStatusCol');
    if (btn) {
        btn.className = show ? 'btn btn-sm btn-secondary fw-bold' : 'btn btn-sm btn-outline-secondary';
        btn.innerHTML = show
            ? '<i class="bi bi-eye-slash me-1"></i> Status: Shown'
            : '<i class="bi bi-eye me-1"></i> Show Status';
    }
}

function toggleStatusColumn() {
    var currentlyShown = false;
    try {
        currentlyShown = localStorage.getItem('dms_invoices_show_status') === '1';
    } catch (_) {}
    var next = !currentlyShown;
    try {
        localStorage.setItem('dms_invoices_show_status', next ? '1' : '0');
    } catch (_) {}
    applyStatusColumnVisibility(next);
}

(function() {
    var show = false;
    try {
        show = localStorage.getItem('dms_invoices_show_status') === '1';
    } catch (_) {}
    applyStatusColumnVisibility(show);
})();

function toggleCreditOnlyFilter() {
    var form = document.getElementById('invoiceFilterForm');
    var input = document.getElementById('creditOnlyInput');
    if (!form || !input) return;
    input.value = (input.value === '1') ? '' : '1';
    form.submit();
}

function toggleSelectAllBills(master) {
    var cbs = document.querySelectorAll('.bill-select-cb');
    cbs.forEach(function(cb) {
        var row = cb.closest('tr');
        if (!row || !row.classList.contains('dms-dt-hidden')) {
            cb.checked = master.checked;
        }
    });
    updateSelectedCount();
}

function updateSelectedCount() {
    var checked = document.querySelectorAll('.bill-select-cb:checked');
    var count = checked.length;
    var btn = document.getElementById('btnBatchPrintSelected');
    var span = document.getElementById('selectedCountSpan');
    if (span) span.innerText = count;
    if (btn) {
        btn.style.display = count > 0 ? 'inline-block' : 'none';
    }
}

function batchPrintSelected() {
    var checked = document.querySelectorAll('.bill-select-cb:checked');
    if (checked.length === 0) {
        alert('Please select at least one invoice to print.');
        return;
    }
    var ids = [];
    checked.forEach(function(cb) {
        ids.push(cb.value);
    });
    var url = 'batch_print.php?ids=' + encodeURIComponent(ids.join(',')) + '&layout=auto';
    window.open(url, '_blank');
}
</script>

<!-- Direct Invoice Settlement Modal -->
<div class="modal fade" id="modalDirectSettle" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <form method="POST" action="index.php" id="directSettleForm">
                <input type="hidden" name="action" value="direct_settle_invoice">
                <input type="hidden" name="invoice_id" id="dsInvoiceId" value="">
                <input type="hidden" name="return_query" value="<?= e($_SERVER['QUERY_STRING'] ?? '') ?>">

                <div class="modal-header bg-navy text-white py-3" id="dsModalHeader">
                    <div>
                        <h5 class="modal-title fw-bold mb-0">
                            <i class="bi bi-cash-coin me-2"></i>Direct Settle Invoice <span id="dsHeaderInvNo"></span>
                        </h5>
                        <small class="text-white-50" id="dsHeaderBadgeText"></small>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>

                <div class="modal-body">
                    <div class="p-3 rounded bg-light border mb-3">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <span class="fw-bold text-navy" id="dsCustomerName">-</span>
                            <span class="badge bg-secondary-subtle text-dark border">
                                Ledger Bal: <span id="dsCustBalance">Rs. 0.00</span>
                            </span>
                        </div>
                        <div class="row g-2 small text-center mt-2 pt-2 border-top">
                            <div class="col-4">
                                <div class="text-muted">Bill Net</div>
                                <div class="fw-bold text-dark" id="dsNetAmount">Rs. 0.00</div>
                            </div>
                            <div class="col-4">
                                <div class="text-muted">Paid / Ret / Disc</div>
                                <div class="fw-bold text-success" id="dsPaidAmount">Rs. 0.00</div>
                            </div>
                            <div class="col-4">
                                <div class="text-muted">Remaining Bal</div>
                                <div class="fw-bold text-danger fs-6" id="dsRemainingAmount">Rs. 0.00</div>
                            </div>
                        </div>
                    </div>

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">Settlement Date <span class="text-danger">*</span></label>
                            <input type="date" name="settle_date" id="dsSettleDate" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">Payment Mode</label>
                            <select name="payment_mode" id="dsPaymentMode" class="form-select form-select-sm">
                                <option value="cash" selected>Cash</option>
                                <option value="bank_transfer">Bank Transfer</option>
                                <option value="online">Online / Wallet</option>
                                <option value="cheque">Cheque</option>
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-bold">Deposit Into Account <span class="text-danger">*</span></label>
                            <select name="deposit_account_id" id="dsDepositAccount" class="form-select form-select-sm" required>
                                <?php $defaultCashId = resolve_default_cash_account_id(); ?>
                                <?php foreach ($liquidAccounts as $acc): ?>
                                    <option value="<?= (int)$acc['id'] ?>" <?= ((int)$acc['id'] === $defaultCashId) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($acc['account_code'] . ' - ' . $acc['account_name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <div class="d-flex justify-content-between align-items-center mb-1 gap-1 flex-wrap">
                                <label class="form-label small fw-bold mb-0">Amount Received (Rs.) <span class="text-danger">*</span></label>
                                <div class="d-flex gap-2">
                                    <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none" onclick="fillFullDirectSettleAmount()" title="Fill this bill remaining balance">
                                        Bill (<span id="dsFillRemainingTxt">0.00</span>)
                                    </button>
                                    <button type="button" id="dsBtnFillLedger" class="btn btn-link btn-sm p-0 text-decoration-none text-primary d-none" onclick="fillLedgerDirectSettleAmount()" title="Fill overall customer ledger balance">
                                        Ledger (<span id="dsFillLedgerTxt">0.00</span>)
                                    </button>
                                </div>
                            </div>
                            <input type="number" step="0.01" min="0" name="amount_received" id="dsAmountInput" class="form-control form-control-lg fw-bold text-success" required oninput="updateDirectSettlePreview()">
                        </div>
                        <div class="col-md-6">
                            <div class="d-flex justify-content-between align-items-center mb-1 gap-1 flex-wrap">
                                <label class="form-label small fw-bold mb-0">Return Amount (Rs.)</label>
                                <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none text-warning-emphasis fw-semibold" onclick="fillRemainingAsReturn()" title="Mark full remaining bill amount as return (stock pending)">
                                    Full Rem
                                </button>
                            </div>
                            <input type="number" step="0.01" min="0" name="return_amount" id="dsReturnInput" class="form-control form-control-lg fw-bold text-warning-emphasis" value="0.00" oninput="onDirectSettleReturnInput()">
                        </div>
                        <div class="col-md-5">
                            <div class="d-flex justify-content-between align-items-center mb-1 gap-1 flex-wrap">
                                <label class="form-label small fw-bold mb-0">Discount (Rs.)</label>
                                <div class="d-flex gap-2">
                                    <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none text-info" onclick="fillRemainingAsDiscount('bill')" title="Set remaining bill balance as discount">
                                        Bill Diff
                                    </button>
                                    <button type="button" id="dsBtnDiscLedger" class="btn btn-link btn-sm p-0 text-decoration-none text-info d-none" onclick="fillRemainingAsDiscount('ledger')" title="Set remaining overall ledger balance as discount">
                                        Ledger Diff
                                    </button>
                                </div>
                            </div>
                            <input type="number" step="0.01" min="0" name="discount_amount" id="dsDiscountInput" class="form-control form-control-sm fw-bold text-info" value="0.00" oninput="updateDirectSettlePreview()">
                        </div>
                        <div class="col-md-7">
                            <label class="form-label small fw-bold mb-1">Remarks / Notes</label>
                            <input type="text" name="remarks" id="dsRemarks" class="form-control form-control-sm" placeholder="Optional note or receipt ref...">
                        </div>
                        <div class="col-12 mt-1">
                            <div id="dsPreviewNote" class="form-text fw-semibold"></div>
                        </div>
                    </div>
                </div>

                <div class="modal-footer bg-light py-2">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-sm btn-success fw-bold px-3" id="dsSubmitBtn">
                        <i class="bi bi-check2-circle me-1"></i> Confirm Settlement
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
var _dsState = { remaining: 0, custBalance: 0, isPartial: false };

function fmtRs(val) {
    return 'Rs. ' + Number(val || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function openDirectSettleModal(data) {
    _dsState.remaining = Number(data.remaining || 0);
    _dsState.custBalance = Number(data.cust_balance || 0);
    _dsState.isPartial = !!data.is_partial;

    document.getElementById('dsInvoiceId').value = data.id;
    document.getElementById('dsHeaderInvNo').textContent = '#' + data.invoice_no;
    document.getElementById('dsHeaderBadgeText').textContent = data.is_partial
        ? 'Partially settled earlier — settle remaining credit balance'
        : 'Unsettled invoice — direct bill settlement';

    var hdr = document.getElementById('dsModalHeader');
    var btn = document.getElementById('dsSubmitBtn');
    if (data.is_partial) {
        hdr.className = 'modal-header bg-danger text-white py-3';
        btn.className = 'btn btn-sm btn-danger fw-bold px-3';
    } else {
        hdr.className = 'modal-header bg-success text-white py-3';
        btn.className = 'btn btn-sm btn-success fw-bold px-3';
    }

    document.getElementById('dsCustomerName').textContent = data.customer || '-';
    document.getElementById('dsCustBalance').textContent = fmtRs(_dsState.custBalance);
    document.getElementById('dsNetAmount').textContent = fmtRs(data.net_amount);
    document.getElementById('dsPaidAmount').textContent = fmtRs(
        Number(data.paid_amount || 0) + Number(data.return_amount || 0) + Number(data.discount_amount || 0)
    );
    document.getElementById('dsRemainingAmount').textContent = fmtRs(_dsState.remaining);
    document.getElementById('dsFillRemainingTxt').textContent = _dsState.remaining.toFixed(2);

    var btnLedger = document.getElementById('dsBtnFillLedger');
    var btnDiscLedger = document.getElementById('dsBtnDiscLedger');
    if (_dsState.custBalance > 0.009) {
        document.getElementById('dsFillLedgerTxt').textContent = _dsState.custBalance.toFixed(2);
        btnLedger.classList.remove('d-none');
        btnDiscLedger.classList.remove('d-none');
    } else {
        btnLedger.classList.add('d-none');
        btnDiscLedger.classList.add('d-none');
    }

    var amtInput  = document.getElementById('dsAmountInput');
    var retInput  = document.getElementById('dsReturnInput');
    var discInput = document.getElementById('dsDiscountInput');
    amtInput.value = _dsState.remaining.toFixed(2);
    amtInput.min = '0';
    retInput.value = '0.00';
    retInput.max = _dsState.remaining.toFixed(2);
    discInput.value = '0.00';
    document.getElementById('dsRemarks').value = '';

    updateDirectSettlePreview();

    var modalEl = document.getElementById('modalDirectSettle');
    var modal = bootstrap.Modal.getOrCreateInstance(modalEl);
    modal.show();
    setTimeout(function() {
        amtInput.focus();
        amtInput.select();
    }, 220);
}

function onDirectSettleReturnInput() {
    var retVal = parseFloat(document.getElementById('dsReturnInput').value);
    var discVal = parseFloat(document.getElementById('dsDiscountInput').value) || 0;
    if (!isNaN(retVal) && retVal >= 0) {
        var remCash = Math.max(0, Math.round((_dsState.remaining - retVal - discVal) * 100) / 100);
        document.getElementById('dsAmountInput').value = remCash.toFixed(2);
    }
    updateDirectSettlePreview();
}

function fillFullDirectSettleAmount() {
    var ret = parseFloat(document.getElementById('dsReturnInput').value) || 0;
    var amtInput = document.getElementById('dsAmountInput');
    amtInput.value = Math.max(0, Math.round((_dsState.remaining - ret) * 100) / 100).toFixed(2);
    document.getElementById('dsDiscountInput').value = '0.00';
    updateDirectSettlePreview();
    amtInput.focus();
}

function fillLedgerDirectSettleAmount() {
    var ret = parseFloat(document.getElementById('dsReturnInput').value) || 0;
    var amtInput = document.getElementById('dsAmountInput');
    amtInput.value = Math.max(0, Math.round((_dsState.custBalance - ret) * 100) / 100).toFixed(2);
    document.getElementById('dsDiscountInput').value = '0.00';
    updateDirectSettlePreview();
    amtInput.focus();
}

function fillRemainingAsReturn() {
    var retInput = document.getElementById('dsReturnInput');
    retInput.value = _dsState.remaining.toFixed(2);
    document.getElementById('dsDiscountInput').value = '0.00';
    onDirectSettleReturnInput();
    retInput.focus();
    retInput.select();
}

function fillRemainingAsDiscount(target) {
    var cash = parseFloat(document.getElementById('dsAmountInput').value) || 0;
    var ret  = parseFloat(document.getElementById('dsReturnInput').value) || 0;
    var base = (target === 'ledger' && _dsState.custBalance > 0) ? _dsState.custBalance : _dsState.remaining;
    var disc = Math.max(0, Math.round((base - cash - ret) * 100) / 100);
    document.getElementById('dsDiscountInput').value = disc.toFixed(2);
    updateDirectSettlePreview();
}

function updateDirectSettlePreview() {
    var cash = parseFloat(document.getElementById('dsAmountInput').value);
    var ret  = parseFloat(document.getElementById('dsReturnInput').value);
    var disc = parseFloat(document.getElementById('dsDiscountInput').value);
    if (isNaN(ret)) ret = 0;
    if (isNaN(disc)) disc = 0;
    var noteEl = document.getElementById('dsPreviewNote');
    var btnSub = document.getElementById('dsSubmitBtn');
    if (btnSub) btnSub.disabled = false;

    if (isNaN(cash) || cash < 0 || ret < 0 || disc < 0) {
        noteEl.className = 'form-text text-danger fw-semibold';
        noteEl.textContent = 'Please enter valid non-negative Cash, Return, and Discount amounts.';
        if (btnSub) btnSub.disabled = true;
        return;
    }

    var rem = _dsState.remaining;
    var billAfterRet = Math.max(0, Math.round((rem - Math.max(0, ret)) * 100) / 100);
    var fillBillTxt = document.getElementById('dsFillRemainingTxt');
    if (fillBillTxt) fillBillTxt.textContent = billAfterRet.toFixed(2);

    if (ret > rem + 0.009) {
        noteEl.className = 'form-text text-danger fw-semibold';
        noteEl.innerHTML = '<i class="bi bi-x-circle me-1"></i>Return amount cannot exceed remaining bill balance (' + fmtRs(rem) + ').';
        if (btnSub) btnSub.disabled = true;
        return;
    }

    var totalCovered = Math.round((cash + ret + disc) * 100) / 100;
    var diff = Math.round((totalCovered - rem) * 100) / 100;

    var parts = [];
    if (cash > 0) parts.push('Cash ' + fmtRs(cash));
    if (ret > 0)  parts.push('Return ' + fmtRs(ret));
    if (disc > 0) parts.push('Disc ' + fmtRs(disc));
    var partsTxt = parts.length ? ' (' + parts.join(' + ') + ')' : '';
    var stockHint = ret > 0
        ? ' <span class="d-block text-warning-emphasis mt-1"><i class="bi bi-box-seam me-1"></i>Stock Return Settlement button will appear in Actions to check in ' + fmtRs(ret) + ' physical stock &amp; auto-adjust balance.</span>'
        : '';

    if (_dsState.isPartial && totalCovered <= 0) {
        noteEl.className = 'form-text text-danger fw-semibold';
        noteEl.textContent = 'Please enter an amount received, return amount, or discount greater than 0.';
        if (btnSub) btnSub.disabled = true;
        return;
    }

    if (Math.abs(diff) <= 0.009) {
        noteEl.className = 'form-text text-success fw-semibold';
        noteEl.innerHTML = '<i class="bi bi-check-circle me-1"></i>Full invoice balance settled' + partsTxt + ' (bill marked Paid).' + stockHint;
    } else if (diff > 0) {
        var newLedger = Math.round((_dsState.custBalance - totalCovered) * 100) / 100;
        noteEl.className = 'form-text text-primary fw-semibold';
        noteEl.innerHTML = '<i class="bi bi-info-circle me-1"></i>Bill ' + fmtRs(rem) + ' settled' + partsTxt + ' + Excess <strong>' + fmtRs(diff) + '</strong> applied to Customer Ledger (Est. Ledger Bal: <strong>' + fmtRs(newLedger) + '</strong>).' + stockHint;
    } else {
        var left = Math.round((rem - totalCovered) * 100) / 100;
        noteEl.className = 'form-text text-danger fw-semibold';
        noteEl.innerHTML = '<i class="bi bi-exclamation-triangle me-1"></i>Partial settlement' + partsTxt + ' — remaining <strong>' + fmtRs(left) + '</strong> will stay on credit.' + stockHint;
    }
}
</script>

<?php
require_once INCLUDES_PATH . '/footer.php';
?>
