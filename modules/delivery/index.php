<?php
/**
 * DMS - Distribution Management System
 * Delivery Runs - Index Listing
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';
require_once INCLUDES_PATH . '/mobile_app_helpers.php';

require_login();
require_permission('delivery_view');

// Handle Head Office Handover Approval / Rejection from ERP
if ($_SERVER['REQUEST_METHOD'] === 'POST' && can_review_field_approvals()) {
    $hoAction = sanitize_input($_POST['ho_action'] ?? '');
    $hoRunId  = (int)($_POST['delivery_run_id'] ?? 0);
    if ($hoRunId > 0 && $hoAction === 'approve_handover') {
        try {
            $cashRecv = (float)($_POST['cash_received'] ?? 0);
            $hoNotes  = sanitize_input($_POST['remarks'] ?? 'Approved in ERP Credit Sheets');
            $res = finalize_delivery_run_approval($hoRunId, $cashRecv, $hoNotes, current_user_id());
            set_flash('success', "Approved Handover for <strong>" . htmlspecialchars($res['run_number']) . "</strong> &amp; posted Settlement #" . htmlspecialchars($res['settlement_number']) . ".");
        } catch (Throwable $e) {
            set_flash('danger', 'Failed to approve handover: ' . $e->getMessage());
        }
        redirect(APP_URL . '/modules/delivery/index.php?' . http_build_query($_GET));
    } elseif ($hoRunId > 0 && $hoAction === 'reject_handover') {
        $reason = sanitize_input($_POST['reason'] ?? 'Returned for correction by Head Office');
        db()->prepare("UPDATE delivery_runs SET handover_status = 'rejected', handover_reviewed_by = ?, handover_reviewed_at = NOW(), handover_notes = ?, updated_at = NOW() WHERE id = ? AND status != 'completed'")
            ->execute([current_user_id(), $reason, $hoRunId]);
        log_audit('reject_handover', 'delivery_runs', (string)$hoRunId, "Rejected mobile handover from ERP: {$reason}");
        set_flash('warning', 'Delivery run handover returned to salesman for revision.');
        redirect(APP_URL . '/modules/delivery/index.php?' . http_build_query($_GET));
    }
}

$pageTitle = 'Credit Sheets';
$activeMenu = 'delivery';
$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => APP_URL . '/dashboard.php'],
    ['label' => 'Credit Sheets', 'url' => '']
];

// Filters
$startDate  = !empty($_GET['start_date']) ? sanitize_input($_GET['start_date']) : date('Y-m-d');
$endDate    = !empty($_GET['end_date']) ? sanitize_input($_GET['end_date']) : date('Y-m-d');
$bookerId   = isset($_GET['booker_id']) ? (int)$_GET['booker_id'] : 0;
$salesmanId = isset($_GET['salesman_id']) ? (int)$_GET['salesman_id'] : 0;
$status     = sanitize_input($_GET['status'] ?? '');
$search     = sanitize_input($_GET['q'] ?? '');

$where = ["dr.run_date BETWEEN ? AND ?"];
$params = [$startDate, $endDate];

$settledExpr = delivery_run_settled_sql_expr('dr');

if ($bookerId > 0) {
    $where[] = "(EXISTS (
        SELECT 1
        FROM delivery_run_bills drb
        LEFT JOIN sales_invoices inv ON drb.invoice_id = inv.id
        LEFT JOIN orders ord_inv ON inv.order_id = ord_inv.id
        LEFT JOIN customers c_inv ON inv.customer_id = c_inv.id
        LEFT JOIN customers c_direct ON drb.customer_id = c_direct.id
        WHERE drb.delivery_run_id = dr.id
          AND COALESCE(inv.booker_id, ord_inv.booker_id, c_inv.booker_id, c_direct.booker_id) = ?
    ) OR (
        dr.load_sheet_id IS NOT NULL AND EXISTS (
            SELECT 1
            FROM load_sheet_orders lso
            JOIN orders o ON lso.order_id = o.id
            WHERE lso.load_sheet_id = dr.load_sheet_id AND o.booker_id = ?
        )
    ))";
    $params[] = $bookerId;
    $params[] = $bookerId;
}

if ($salesmanId > 0) {
    $where[] = "dr.salesman_id = ?";
    $params[] = $salesmanId;
}
if (!empty($status)) {
    if ($status === 'completed') {
        $where[] = $settledExpr;
    } elseif ($status === 'assigned') {
        $where[] = "(dr.status = 'assigned' AND NOT {$settledExpr})";
    } else {
        $where[] = "dr.status = ?";
        $params[] = $status;
    }
}
if (!empty($search)) {
    $where[] = "(dr.run_number LIKE ? OR s.salesman_name LIKE ?)";
    $params[] = "%{$search}%";
    $params[] = "%{$search}%";
}

$whereClause = implode(" AND ", $where);

// Summary Stats
$statsSql = "
    SELECT 
        COUNT(dr.id) as total_runs,
        SUM(CASE WHEN dr.status = 'assigned' AND NOT {$settledExpr} THEN 1 ELSE 0 END) as assigned_count,
        SUM(CASE WHEN {$settledExpr} THEN 1 ELSE 0 END) as completed_count,
        SUM(dr.total_amount) as total_run_value
    FROM delivery_runs dr
    JOIN salesmen s ON dr.salesman_id = s.id
    WHERE {$whereClause}
";
$stats = db_fetch_one($statsSql, $params) ?: [
    'total_runs' => 0,
    'assigned_count' => 0,
    'completed_count' => 0,
    'total_run_value' => 0.0
];

// Fetch Credit Sheets for DataTable (all records in filtered period, capped safely at 2000)
$totalRows = (int)db_fetch_val("
    SELECT COUNT(dr.id)
    FROM delivery_runs dr
    JOIN salesmen s ON dr.salesman_id = s.id
    WHERE {$whereClause}
", $params);

$runs = db_fetch_all("
    SELECT 
        dr.id,
        dr.run_number,
        dr.run_date,
        dr.salesman_id,
        dr.run_type,
        a.area_name,
        s.salesman_name,
        ls.load_number,
        dr.total_bills,
        dr.total_amount,
        dr.status,
        dr.handover_status,
        dr.handover_cash_declared,
        dr.handover_submitted_at,
        dr.handover_notes,
        dr.route_notes,
        dr.created_at,
        CASE WHEN {$settledExpr} THEN 1 ELSE 0 END as is_settled,
        COALESCE(
            NULLIF((
                SELECT GROUP_CONCAT(DISTINCT b.booker_name ORDER BY b.booker_name SEPARATOR ', ')
                FROM delivery_run_bills drb
                LEFT JOIN sales_invoices inv ON drb.invoice_id = inv.id
                LEFT JOIN orders ord_inv ON inv.order_id = ord_inv.id
                LEFT JOIN customers c_inv ON inv.customer_id = c_inv.id
                LEFT JOIN customers c_direct ON drb.customer_id = c_direct.id
                JOIN bookers b ON b.id = COALESCE(inv.booker_id, ord_inv.booker_id, c_inv.booker_id, c_direct.booker_id)
                WHERE drb.delivery_run_id = dr.id
            ), ''),
            (
                SELECT GROUP_CONCAT(DISTINCT b2.booker_name ORDER BY b2.booker_name SEPARATOR ', ')
                FROM load_sheet_orders lso
                JOIN orders o2 ON lso.order_id = o2.id
                JOIN bookers b2 ON o2.booker_id = b2.id
                WHERE lso.load_sheet_id = dr.load_sheet_id
            )
        ) as booker_names
    FROM delivery_runs dr
    JOIN salesmen s ON dr.salesman_id = s.id
    LEFT JOIN load_sheets ls ON dr.load_sheet_id = ls.id
    LEFT JOIN areas a ON dr.area_id = a.id
    WHERE {$whereClause}
    ORDER BY dr.run_number ASC, dr.id ASC
    LIMIT 2000
", $params);

$bookers  = db_fetch_all("SELECT id, booker_name FROM bookers WHERE is_deleted = 0 AND is_active = 1 ORDER BY booker_name ASC");
$salesmen = db_fetch_all("SELECT id, salesman_name FROM salesmen WHERE is_active = 1 ORDER BY salesman_name ASC");
$pendingMobileHandovers = can_review_field_approvals() ? db_fetch_all("
    SELECT dr.id, dr.run_number, dr.run_date, dr.total_bills, dr.total_amount,
           dr.handover_cash_declared, dr.handover_submitted_at, dr.handover_notes,
           s.salesman_name,
           COALESCE((SELECT SUM(drb.cash_collected) FROM delivery_run_bills drb WHERE drb.delivery_run_id = dr.id), 0) as collected_cash,
           COALESCE((SELECT SUM(drb.excess_collected) FROM delivery_run_bills drb WHERE drb.delivery_run_id = dr.id), 0) as excess_cash
    FROM delivery_runs dr
    JOIN salesmen s ON dr.salesman_id = s.id
    WHERE dr.handover_status = 'pending_approval' AND dr.status != 'completed'
    ORDER BY dr.handover_submitted_at ASC
") : [];

require_once INCLUDES_PATH . '/header.php';
require_once INCLUDES_PATH . '/sidebar.php';
require_once INCLUDES_PATH . '/topbar.php';

?>

<div class="content-wrapper">
    <div class="container-fluid">
        <!-- Title & Header Actions -->
        <div class="d-flex justify-content-between align-items-center mb-4">
            <div>
                <h4 class="mb-1 text-navy fw-bold">
                    <i class="bi bi-journal-check me-2"></i>Credit Sheets
                </h4>
                <p class="text-muted small mb-0">Salesman recovery sheets, credit given to shops, and field collection records</p>
            </div>
            <div class="d-flex gap-2">
                <?php if (has_permission('delivery_manage')): ?>
                    <a href="create.php" class="btn btn-outline-primary shadow-sm">
                        <i class="bi bi-truck-flatbed me-1"></i> From Load Sheet
                    </a>
                    <a href="create_manual.php" class="btn btn-primary shadow-sm fw-bold">
                        <i class="bi bi-pencil-square me-1"></i> New Manual Credit Sheet
                    </a>
                <?php endif; ?>
            </div>
        </div>

        <!-- Metric Cards -->
        <div class="row g-3 mb-4">
            <div class="col-sm-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100 border-start border-primary border-4">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase fw-bold">Total Credit Sheets</div>
                        <div class="fs-4 fw-bold text-dark mt-1"><?= number_format($stats['total_runs']) ?></div>
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100 border-start border-warning border-4">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase fw-bold">Assigned / In Route</div>
                        <div class="fs-4 fw-bold text-warning mt-1"><?= number_format($stats['assigned_count']) ?></div>
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100 border-start border-success border-4">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase fw-bold">Completed Runs</div>
                        <div class="fs-4 fw-bold text-success mt-1"><?= number_format($stats['completed_count']) ?></div>
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100 border-start border-info border-4">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase fw-bold">Total Dispatched Value</div>
                        <div class="fs-4 fw-bold text-navy mt-1"><?= format_currency((float)$stats['total_run_value']) ?></div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Pending Mobile Cash Handovers Approval Queue -->
        <?php if (!empty($pendingMobileHandovers)): ?>
        <div class="card border-0 shadow-sm mb-4 border-start border-warning border-4">
            <div class="card-header bg-warning-subtle py-2 d-flex justify-content-between align-items-center">
                <span class="fw-bold text-dark"><i class="bi bi-hourglass-split me-1"></i> Mobile Cash Handovers Waiting Head Office Approval (<?= count($pendingMobileHandovers) ?>)</span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead class="table-light small">
                            <tr>
                                <th class="ps-3">Run #</th>
                                <th>Date</th>
                                <th>Salesman</th>
                                <th class="text-end">Collected Cash (Incl. Excess)</th>
                                <th class="text-end">Declared Cash</th>
                                <th>Submitted</th>
                                <th class="text-end pe-3">Head Office Decision</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($pendingMobileHandovers as $pmh): ?>
                            <tr>
                                <td class="ps-3 fw-bold"><a href="view.php?id=<?= (int)$pmh['id'] ?>&mode=filled"><?= htmlspecialchars($pmh['run_number']) ?></a></td>
                                <td><?= date('d-M-Y', strtotime($pmh['run_date'])) ?></td>
                                <td><?= htmlspecialchars($pmh['salesman_name']) ?></td>
                                <td class="text-end fw-bold text-success">
                                    <?= format_currency((float)$pmh['collected_cash']) ?>
                                    <?php if ((float)$pmh['excess_cash'] > 0): ?>
                                        <small class="d-block text-primary">(Excess Ledger: <?= format_currency((float)$pmh['excess_cash']) ?>)</small>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end fw-bold"><?= format_currency((float)$pmh['handover_cash_declared']) ?></td>
                                <td class="small text-muted">
                                    <?= $pmh['handover_submitted_at'] ? date('d-M h:i A', strtotime($pmh['handover_submitted_at'])) : '-' ?>
                                    <?php if (!empty($pmh['handover_notes'])): ?><div class="text-truncate" style="max-width:200px;"><?= htmlspecialchars($pmh['handover_notes']) ?></div><?php endif; ?>
                                </td>
                                <td class="text-end pe-3">
                                    <form method="POST" class="d-inline">
                                        <input type="hidden" name="ho_action" value="approve_handover">
                                        <input type="hidden" name="delivery_run_id" value="<?= (int)$pmh['id'] ?>">
                                        <input type="hidden" name="cash_received" value="<?= (float)$pmh['handover_cash_declared'] ?>">
                                        <button type="submit" class="btn btn-xs btn-success fw-bold" onclick="return confirm('Approve handover & settle Run <?= htmlspecialchars(addslashes($pmh['run_number'])) ?>?')">
                                            <i class="bi bi-check-circle me-1"></i>Approve
                                        </button>
                                    </form>
                                    <form method="POST" class="d-inline ms-1">
                                        <input type="hidden" name="ho_action" value="reject_handover">
                                        <input type="hidden" name="delivery_run_id" value="<?= (int)$pmh['id'] ?>">
                                        <input type="hidden" name="reason" value="Returned for revision by Head Office">
                                        <button type="submit" class="btn btn-xs btn-outline-danger" onclick="return confirm('Return Run <?= htmlspecialchars(addslashes($pmh['run_number'])) ?> back to salesman?')">
                                            <i class="bi bi-x-circle"></i> Reject
                                        </button>
                                    </form>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <?php endif; ?>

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
                        <label class="form-label small fw-bold">Booker</label>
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

        <!-- Runs Table -->
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                <span class="fw-bold text-navy">
                    <i class="bi bi-journal-check me-1"></i> Credit Sheets Register (<?= number_format($totalRows) ?>)
                </span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 dms-datatable">
                        <thead class="table-light text-muted small text-uppercase">
                            <tr>
                                <th class="ps-3">Sheet #</th>
                                <th data-dt-type="date">Date</th>
                                <th>Booker</th>
                                <th>Salesman</th>
                                <th>Source / Type</th>
                                <th class="text-center" data-dt-type="number">Total Bills</th>
                                <th class="text-end" data-dt-type="number">Credit Value</th>
                                <th class="text-center">Status</th>
                                <th class="text-end pe-3" data-orderable="false">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($runs)): ?>
                                <tr>
                                    <td colspan="9" class="text-center py-5 text-muted">
                                        <i class="bi bi-inbox fs-2 d-block mb-2 text-secondary"></i>
                                        No credit sheets found for the selected criteria.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($runs as $r): ?>
                                    <tr>
                                        <td class="ps-3 fw-bold text-navy">
                                            <a href="view.php?id=<?= $r['id'] ?>" class="text-decoration-none">
                                                <?= htmlspecialchars($r['run_number']) ?>
                                            </a>
                                        </td>
                                        <td data-sort="<?= strtotime($r['run_date']) ?>"><?= date('d-M-Y', strtotime($r['run_date'])) ?></td>
                                        <td class="fw-semibold text-dark"><?= htmlspecialchars($r['booker_names'] ?: '-') ?></td>
                                        <td class="fw-semibold text-dark"><?= htmlspecialchars($r['salesman_name']) ?></td>
                                        <td>
                                            <?php if ($r['run_type'] === 'manual'): ?>
                                                <span class="badge bg-primary-subtle text-primary border border-primary-subtle">
                                                    <i class="bi bi-pencil-square me-1"></i>Manual Recovery
                                                </span>
                                                <?php if (!empty($r['area_name'])): ?>
                                                    <small class="d-block text-muted"><?= htmlspecialchars($r['area_name']) ?></small>
                                                <?php endif; ?>
                                            <?php elseif ($r['load_number']): ?>
                                                <span class="badge bg-light text-dark border"><i class="bi bi-truck me-1"></i><?= htmlspecialchars($r['load_number']) ?></span>
                                            <?php else: ?>
                                                <span class="text-muted small">Direct Run</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-center" data-sort="<?= (int)$r['total_bills'] ?>">
                                            <span class="badge bg-secondary rounded-pill px-2"><?= (int)$r['total_bills'] ?> bills</span>
                                        </td>
                                        <td class="text-end fw-bold text-dark" data-sort="<?= (float)$r['total_amount'] ?>"><?= format_currency((float)$r['total_amount']) ?></td>
                                        <td class="text-center">
                                            <?php $rowSettled = !empty($r['is_settled']) || $r['status'] === 'completed'; ?>
                                            <?php if ($rowSettled): ?>
                                                <span class="badge bg-success"><i class="bi bi-check2-all me-1"></i>Completed</span>
                                            <?php elseif (($r['handover_status'] ?? '') === 'pending_approval'): ?>
                                                <span class="badge bg-warning text-dark"><i class="bi bi-hourglass-split me-1"></i>Pending Approval</span>
                                            <?php elseif (($r['handover_status'] ?? '') === 'rejected'): ?>
                                                <span class="badge bg-danger"><i class="bi bi-x-octagon me-1"></i>Handover Rejected</span>
                                            <?php elseif ($r['status'] === 'assigned'): ?>
                                                <span class="badge bg-warning text-dark"><i class="bi bi-clock me-1"></i>Assigned</span>
                                            <?php elseif ($r['status'] === 'in_progress'): ?>
                                                <span class="badge bg-info text-dark"><i class="bi bi-truck me-1"></i>In Progress</span>
                                            <?php else: ?>
                                                <span class="badge bg-secondary"><?= htmlspecialchars($r['status']) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end pe-3">
                                            <div class="btn-group btn-group-sm">
                                                <a href="view.php?id=<?= $r['id'] ?>" class="btn btn-outline-primary" title="View & Print Field Recovery Sheet">
                                                    <i class="bi bi-printer"></i> Recovery Sheet
                                                </a>
                                                <?php if (!$rowSettled): ?>
                                                    <a href="../settlements/create.php?delivery_run_id=<?= $r['id'] ?>" class="btn btn-success" title="Settle Route (F8)">
                                                        <i class="bi bi-cash-stack"></i> Settle
                                                    </a>
                                                    <?php if (has_permission('delivery_manage')): ?>
                                                        <button type="button" class="btn btn-outline-danger" title="Delete Unsettled Sheet" onclick="dmsConfirm('Delete unsettled sheet <?= htmlspecialchars(addslashes($r['run_number'])) ?>?', function() { window.location.href = 'delete.php?id=<?= (int)$r['id'] ?>'; });">
                                                            <i class="bi bi-trash"></i>
                                                        </button>
                                                    <?php endif; ?>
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

<?php
require_once INCLUDES_PATH . '/footer.php';
?>
