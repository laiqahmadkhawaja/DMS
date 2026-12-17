<?php
/**
 * DMS - Distribution Management System
 * Route Settlements & Daily Reconciliation - Index Listing
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';

require_login();
require_permission('settlements_view');

$pageTitle = 'Route Settlements & Reconciliation';
$activeMenu = 'settlements';
$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => APP_URL . '/dashboard.php'],
    ['label' => 'Settlements', 'url' => '']
];

// Filters
$startDate  = !empty($_GET['start_date']) ? sanitize_input($_GET['start_date']) : date('Y-m-d');
$endDate    = !empty($_GET['end_date']) ? sanitize_input($_GET['end_date']) : date('Y-m-d');
$bookerId   = isset($_GET['booker_id']) ? (int)$_GET['booker_id'] : 0;
$salesmanId = isset($_GET['salesman_id']) ? (int)$_GET['salesman_id'] : 0;
$status     = sanitize_input($_GET['status'] ?? '');
$search     = sanitize_input($_GET['q'] ?? '');

$where = ["st.settlement_date BETWEEN ? AND ?"];
$params = [$startDate, $endDate];

if ($bookerId > 0) {
    $where[] = "(EXISTS (
        SELECT 1
        FROM settlement_items si
        JOIN sales_invoices inv ON si.invoice_id = inv.id
        LEFT JOIN orders ord_inv ON inv.order_id = ord_inv.id
        LEFT JOIN customers c_inv ON inv.customer_id = c_inv.id
        WHERE si.settlement_id = st.id
          AND COALESCE(inv.booker_id, ord_inv.booker_id, c_inv.booker_id) = ?
    ) OR (
        st.delivery_run_id IS NOT NULL AND EXISTS (
            SELECT 1
            FROM delivery_run_bills drb
            LEFT JOIN sales_invoices inv2 ON drb.invoice_id = inv2.id
            LEFT JOIN orders ord2 ON inv2.order_id = ord2.id
            LEFT JOIN customers c_inv2 ON inv2.customer_id = c_inv2.id
            LEFT JOIN customers c_dir2 ON drb.customer_id = c_dir2.id
            WHERE drb.delivery_run_id = st.delivery_run_id
              AND COALESCE(inv2.booker_id, ord2.booker_id, c_inv2.booker_id, c_dir2.booker_id) = ?
        )
    ) OR (
        st.load_sheet_id IS NOT NULL AND EXISTS (
            SELECT 1
            FROM load_sheet_orders lso
            JOIN orders o ON lso.order_id = o.id
            WHERE lso.load_sheet_id = st.load_sheet_id AND o.booker_id = ?
        )
    ))";
    $params[] = $bookerId;
    $params[] = $bookerId;
    $params[] = $bookerId;
}

if ($salesmanId > 0) {
    $where[] = "st.salesman_id = ?";
    $params[] = $salesmanId;
}
if (!empty($status)) {
    $where[] = "st.status = ?";
    $params[] = $status;
}
if (!empty($search)) {
    $where[] = "(st.settlement_number LIKE ? OR s.salesman_name LIKE ?)";
    $params[] = "%{$search}%";
    $params[] = "%{$search}%";
}

$whereClause = implode(" AND ", $where);

// Summary Stats
$statsSql = "
    SELECT 
        COUNT(st.id) as total_settlements,
        SUM(st.total_invoices_amount) as grand_invoices_val,
        SUM(st.total_cash_received) as grand_cash_val,
        SUM(st.total_credit_given) as grand_credit_val,
        SUM(st.total_returns_amount) as grand_returns_val,
        SUM(st.difference_amount) as grand_difference_val
    FROM settlements st
    JOIN salesmen s ON st.salesman_id = s.id
    WHERE {$whereClause}
";
$stats = db_fetch_one($statsSql, $params) ?: [
    'total_settlements' => 0,
    'grand_invoices_val' => 0.0,
    'grand_cash_val' => 0.0,
    'grand_credit_val' => 0.0,
    'grand_returns_val' => 0.0,
    'grand_difference_val' => 0.0
];

// Fetch Settlements for DataTable (all records in filtered period, capped safely at 2000)
$totalRows = (int)db_fetch_val("
    SELECT COUNT(st.id)
    FROM settlements st
    JOIN salesmen s ON st.salesman_id = s.id
    WHERE {$whereClause}
", $params);

$settlements = db_fetch_all("
    SELECT 
        st.id,
        st.settlement_number,
        st.settlement_date,
        st.salesman_id,
        s.salesman_name,
        dr.run_number,
        ls.load_number,
        st.total_invoices_amount,
        st.total_cash_received,
        st.total_credit_given,
        st.total_returns_amount,
        COALESCE(st.total_discount_allowed, 0) as total_discount_allowed,
        st.difference_amount,
        st.status,
        st.created_at,
        COALESCE(
            NULLIF((
                SELECT GROUP_CONCAT(DISTINCT b.booker_name ORDER BY b.booker_name SEPARATOR ', ')
                FROM settlement_items si
                JOIN sales_invoices inv ON si.invoice_id = inv.id
                LEFT JOIN orders ord_inv ON inv.order_id = ord_inv.id
                LEFT JOIN customers c_inv ON inv.customer_id = c_inv.id
                JOIN bookers b ON b.id = COALESCE(inv.booker_id, ord_inv.booker_id, c_inv.booker_id)
                WHERE si.settlement_id = st.id
            ), ''),
            NULLIF((
                SELECT GROUP_CONCAT(DISTINCT b2.booker_name ORDER BY b2.booker_name SEPARATOR ', ')
                FROM delivery_run_bills drb
                LEFT JOIN sales_invoices inv2 ON drb.invoice_id = inv2.id
                LEFT JOIN orders ord2 ON inv2.order_id = ord2.id
                LEFT JOIN customers c_inv2 ON inv2.customer_id = c_inv2.id
                LEFT JOIN customers c_dir2 ON drb.customer_id = c_dir2.id
                JOIN bookers b2 ON b2.id = COALESCE(inv2.booker_id, ord2.booker_id, c_inv2.booker_id, c_dir2.booker_id)
                WHERE drb.delivery_run_id = st.delivery_run_id
            ), ''),
            (
                SELECT GROUP_CONCAT(DISTINCT b3.booker_name ORDER BY b3.booker_name SEPARATOR ', ')
                FROM load_sheet_orders lso
                JOIN orders o3 ON lso.order_id = o3.id
                JOIN bookers b3 ON o3.booker_id = b3.id
                WHERE lso.load_sheet_id = st.load_sheet_id
            )
        ) as booker_names
    FROM settlements st
    JOIN salesmen s ON st.salesman_id = s.id
    LEFT JOIN delivery_runs dr ON st.delivery_run_id = dr.id
    LEFT JOIN load_sheets ls ON st.load_sheet_id = ls.id
    WHERE {$whereClause}
    ORDER BY st.settlement_date DESC, st.id DESC
    LIMIT 2000
", $params);

$bookers  = db_fetch_all("SELECT id, booker_name FROM bookers WHERE is_deleted = 0 AND is_active = 1 ORDER BY booker_name ASC");
$salesmen = db_fetch_all("SELECT id, salesman_name FROM salesmen WHERE is_active = 1 ORDER BY salesman_name ASC");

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
                    <i class="bi bi-cash-stack me-2"></i>Route Settlements & Daily Reconciliation
                </h4>
                <p class="text-muted small mb-0">Balance evening route returns: Invoices = Cash Collected + Credit Given + Returns</p>
            </div>
            <div class="d-flex gap-2">
                <?php if (has_permission('settlements_create')): ?>
                    <a href="create.php" class="btn btn-primary shadow-sm">
                        <i class="bi bi-plus-circle me-1"></i> New Route Settlement <kbd class="bg-navy ms-1">F8</kbd>
                    </a>
                <?php endif; ?>
            </div>
        </div>

        <!-- Metric Cards -->
        <div class="row g-3 mb-4">
            <div class="col-sm-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100 border-start border-primary border-4">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase fw-bold">Total Invoices Dispatched</div>
                        <div class="fs-4 fw-bold text-dark mt-1"><?= format_currency((float)$stats['grand_invoices_val']) ?></div>
                        <div class="small text-muted mt-1"><?= number_format($stats['total_settlements']) ?> settlements completed</div>
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100 border-start border-success border-4">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase fw-bold">Total Cash Recovered</div>
                        <div class="fs-4 fw-bold text-success mt-1"><?= format_currency((float)$stats['grand_cash_val']) ?></div>
                        <div class="small text-success mt-1"><i class="bi bi-cash"></i> Handed over to office cash drawer</div>
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100 border-start border-danger border-4">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase fw-bold">Parties Credit Added</div>
                        <div class="fs-4 fw-bold text-danger mt-1"><?= format_currency((float)$stats['grand_credit_val']) ?></div>
                        <div class="small text-muted mt-1">Posted to Customer Accounts Receivable</div>
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100 border-start border-warning border-4">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase fw-bold">Goods Returns</div>
                        <div class="fs-4 fw-bold text-warning mt-1"><?= format_currency((float)$stats['grand_returns_val']) ?></div>
                        <div class="small text-muted mt-1">Stock received back into warehouse</div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Filters -->
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-body">
                <form method="GET" action="index.php" class="row g-2 align-items-end">
                    <div class="col-md-2">
                        <label class="form-label small fw-bold">From Date</label>
                        <input type="date" name="start_date" class="form-control form-control-sm" value="<?= htmlspecialchars($startDate) ?>">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-bold">To Date</label>
                        <input type="date" name="end_date" class="form-control form-control-sm" value="<?= htmlspecialchars($endDate) ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">Order Booker</label>
                        <select name="booker_id" class="form-select form-select-sm">
                            <option value="">-- All Bookers --</option>
                            <?php foreach ($bookers as $bk): ?>
                                <option value="<?= $bk['id'] ?>" <?= $bookerId === (int)$bk['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($bk['booker_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">Salesman</label>
                        <select name="salesman_id" class="form-select form-select-sm">
                            <option value="">-- All Salesmen --</option>
                            <?php foreach ($salesmen as $s): ?>
                                <option value="<?= $s['id'] ?>" <?= $salesmanId === (int)$s['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($s['salesman_name']) ?>
                                </option>
                            <?php endforeach; ?>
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

        <!-- Settlements Table -->
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                <span class="fw-bold text-navy">
                    <i class="bi bi-journal-check me-1"></i> Settlements History (<?= number_format($totalRows) ?>)
                </span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 dms-datatable">
                        <thead class="table-light text-muted small text-uppercase">
                            <tr>
                                <th class="ps-3">Settlement #</th>
                                <th data-dt-type="date">Date</th>
                                <th>Order Booker</th>
                                <th>Salesman</th>
                                <th class="text-end" data-dt-type="number">Total Bills</th>
                                <th class="text-end text-success" data-dt-type="number">Cash Received</th>
                                <th class="text-end text-danger" data-dt-type="number">Credit Given</th>
                                <th class="text-end text-warning" data-dt-type="number">Returns</th>
                                <th class="text-end text-info" data-dt-type="number">Discount</th>
                                <th class="text-end" data-dt-type="number">Difference</th>
                                <th class="text-center">Status</th>
                                <th class="text-end pe-3" data-orderable="false">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($settlements)): ?>
                                <tr>
                                    <td colspan="12" class="text-center py-5 text-muted">
                                        <i class="bi bi-inbox fs-2 d-block mb-2 text-secondary"></i>
                                        No settlement records found for this period.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($settlements as $st): 
                                    $diff = (float)$st['difference_amount'];
                                ?>
                                    <tr>
                                        <td class="ps-3 fw-bold text-navy">
                                            <a href="view.php?id=<?= $st['id'] ?>" class="text-decoration-none">
                                                <?= htmlspecialchars($st['settlement_number']) ?>
                                            </a>
                                        </td>
                                        <td data-sort="<?= strtotime($st['settlement_date']) ?>"><?= date('d-M-Y', strtotime($st['settlement_date'])) ?></td>
                                        <td class="fw-semibold text-dark"><?= htmlspecialchars($st['booker_names'] ?: '-') ?></td>
                                        <td class="fw-semibold text-dark"><?= htmlspecialchars($st['salesman_name']) ?></td>
                                        <td class="text-end fw-bold text-dark" data-sort="<?= (float)$st['total_invoices_amount'] ?>"><?= format_currency((float)$st['total_invoices_amount']) ?></td>
                                        <td class="text-end fw-bold text-success" data-sort="<?= (float)$st['total_cash_received'] ?>"><?= format_currency((float)$st['total_cash_received']) ?></td>
                                        <td class="text-end fw-bold text-danger" data-sort="<?= (float)$st['total_credit_given'] ?>"><?= format_currency((float)$st['total_credit_given']) ?></td>
                                        <td class="text-end fw-bold text-warning" data-sort="<?= (float)$st['total_returns_amount'] ?>"><?= format_currency((float)$st['total_returns_amount']) ?></td>
                                        <td class="text-end fw-bold text-info" data-sort="<?= (float)$st['total_discount_allowed'] ?>"><?= (float)$st['total_discount_allowed'] > 0 ? format_currency((float)$st['total_discount_allowed']) : '-' ?></td>
                                        <td class="text-end fw-bold <?= abs($diff) > 0.01 ? 'text-danger' : 'text-success' ?>" data-sort="<?= $diff ?>">
                                            <?= abs($diff) > 0.01 ? format_currency($diff) : '<i class="bi bi-check-circle-fill text-success"></i> 0.00' ?>
                                        </td>
                                        <td class="text-center">
                                            <?php if ($st['status'] === 'finalized'): ?>
                                                <span class="badge bg-success"><i class="bi bi-check2-all me-1"></i>Finalized</span>
                                            <?php elseif ($st['status'] === 'reconciled'): ?>
                                                <span class="badge bg-info text-dark">Reconciled</span>
                                            <?php else: ?>
                                                <span class="badge bg-warning text-dark"><?= htmlspecialchars($st['status']) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end pe-3">
                                            <div class="btn-group btn-group-sm">
                                                <a href="edit.php?id=<?= $st['id'] ?>" class="btn btn-outline-secondary" title="Edit Settlement & Adjust Balances">
                                                    <i class="bi bi-pencil"></i>
                                                </a>
                                                <a href="view.php?id=<?= $st['id'] ?>" class="btn btn-outline-primary" title="View & Print Settlement Voucher">
                                                    <i class="bi bi-printer"></i>
                                                </a>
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
    if (e.key === 'F8') {
        e.preventDefault();
        window.location.href = 'create.php';
    }
});
</script>

<?php
require_once INCLUDES_PATH . '/footer.php';
?>
