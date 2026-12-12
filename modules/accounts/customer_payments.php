<?php
/**
 * DMS - Distribution Management System
 * Customer Payment Receipts Register
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';
require_once INCLUDES_PATH . '/mobile_app_helpers.php';

require_login();
require_permission('payments_manage');

// Handle Head Office approval/rejection of Mobile Field Recoveries
if ($_SERVER['REQUEST_METHOD'] === 'POST' && can_review_field_approvals()) {
    $frAction = sanitize_input($_POST['fr_action'] ?? '');
    $frId     = (int)($_POST['recovery_id'] ?? 0);
    if ($frId > 0 && $frAction === 'approve_recovery') {
        try {
            $accId = (int)($_POST['account_id'] ?? 0);
            $res = approve_field_recovery($frId, current_user_id(), $accId, 'Approved in ERP Receipts');
            set_flash('success', "Approved Field Recovery #" . htmlspecialchars($res['receipt_ref']) . " &amp; posted Receipt #" . htmlspecialchars($res['payment_number']) . ".");
        } catch (Throwable $e) {
            set_flash('danger', 'Failed to approve recovery: ' . $e->getMessage());
        }
        redirect(APP_URL . '/modules/accounts/customer_payments.php?' . http_build_query($_GET));
    } elseif ($frId > 0 && $frAction === 'reject_recovery') {
        $reason = sanitize_input($_POST['review_notes'] ?? 'Rejected by Head Office');
        db()->prepare("UPDATE field_recoveries SET status = 'rejected', reviewed_by = ?, reviewed_at = NOW(), review_notes = ? WHERE id = ? AND status = 'pending_approval'")
            ->execute([current_user_id(), $reason, $frId]);
        log_audit('reject_field_recovery', 'field_recoveries', (string)$frId, "Rejected mobile recovery from ERP: {$reason}");
        set_flash('warning', 'Field recovery entry marked rejected.');
        redirect(APP_URL . '/modules/accounts/customer_payments.php?' . http_build_query($_GET));
    }
}

$pendingFieldRecoveries = can_review_field_approvals() ? db_fetch_all("
    SELECT fr.*, c.shop_name, a.area_name, u.full_name as collector_name
    FROM field_recoveries fr
    JOIN customers c ON c.id = fr.customer_id
    LEFT JOIN areas a ON a.id = c.area_id
    LEFT JOIN users u ON u.id = fr.collected_by_user_id
    WHERE fr.status = 'pending_approval'
    ORDER BY fr.created_at ASC
") : [];
$liquidAccountsList = db_fetch_all("SELECT id, account_code, account_name FROM accounts WHERE sub_type IN ('cash','bank','wallet') AND is_active = 1 ORDER BY FIELD(sub_type,'cash','bank','wallet'), account_code ASC");

$pageTitle = "Customer Payment Receipts";
$activeMenu = "customer_payments";

// Filters
$today = date('Y-m-d');

$fromDate   = !empty($_GET['from_date']) ? clean_input($_GET['from_date']) : $today;
$toDate     = !empty($_GET['to_date']) ? clean_input($_GET['to_date']) : $today;
$customerId = !empty($_GET['customer_id']) ? (int)$_GET['customer_id'] : null;
$mode       = clean_input($_GET['mode'] ?? '');

$params = [$fromDate, $toDate];
$whereClauses = ["cp.payment_date >= ? AND cp.payment_date <= ?"];

if ($customerId) {
    $whereClauses[] = "cp.customer_id = ?";
    $params[] = $customerId;
}
if ($mode) {
    $whereClauses[] = "cp.payment_mode = ?";
    $params[] = $mode;
}

$whereSql = implode(" AND ", $whereClauses);

// Fetch Summary
$summary = db_fetch_one("
    SELECT 
        COUNT(cp.id) as total_receipts,
        COALESCE(SUM(cp.amount), 0) as total_amount,
        COALESCE(SUM(cp.discount_amount), 0) as total_discount,
        COALESCE(SUM(CASE WHEN cp.payment_mode = 'cash' THEN cp.amount ELSE 0 END), 0) as cash_total,
        COALESCE(SUM(CASE WHEN cp.payment_mode IN ('bank_transfer', 'online') THEN cp.amount ELSE 0 END), 0) as bank_total,
        COALESCE(SUM(CASE WHEN cp.payment_mode = 'cheque' THEN cp.amount ELSE 0 END), 0) as cheque_total
    FROM customer_payments cp
    WHERE {$whereSql}
", $params);

// Fetch Payments List
$payments = db_fetch_all("
    SELECT 
        cp.*,
        c.shop_name,
        c.owner_name,
        c.customer_code,
        c.current_balance as customer_current_balance,
        a.area_name,
        acc.account_name as deposited_account_name,
        acc.account_code as deposited_account_code,
        sm.salesman_name,
        u.full_name as recorded_by_name
    FROM customer_payments cp
    JOIN customers c ON cp.customer_id = c.id
    LEFT JOIN areas a ON c.area_id = a.id
    JOIN accounts acc ON cp.account_id = acc.id
    LEFT JOIN salesmen sm ON cp.salesman_id = sm.id
    LEFT JOIN users u ON cp.created_by = u.id
    WHERE {$whereSql}
    ORDER BY cp.payment_date DESC, cp.id DESC
", $params);

// Customers for filter dropdown
$customers = db_fetch_all("SELECT id, customer_code, shop_name, owner_name FROM customers WHERE is_deleted = 0 ORDER BY shop_name ASC");

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
require_once INCLUDES_PATH . '/topbar.php';
?>

<div class="content-wrapper">
    <div class="container-fluid py-3">
        
        <!-- Header -->
        <div class="d-flex justify-content-between align-items-center mb-3">
            <div>
                <h4 class="mb-1 text-navy fw-bold">
                    <i class="bi bi-cash-stack me-2"></i>Customer Receipts & Recoveries
                </h4>
                <p class="text-muted small mb-0">Record and track credit recoveries, bank transfers, cheques, and office cash collections from retail shops.</p>
            </div>
            <div class="d-flex gap-2">
                <a href="../customers/statement.php" class="btn btn-outline-secondary">
                    <i class="bi bi-person-lines-fill me-1"></i> Customer Statements
                </a>
                <a href="create_customer_payment.php" class="btn btn-primary" title="Shortcut: F4">
                    <i class="bi bi-plus-circle me-1"></i> Record Customer Receipt <span class="badge bg-white text-primary ms-1">F4</span>
                </a>
            </div>
        </div>

        <!-- Metric Cards -->
        <div class="row g-3 mb-4">
            <div class="col-md-3 col-sm-6">
                <div class="card border-0 shadow-sm bg-white p-3 h-100 border-start border-4 border-primary">
                    <div class="text-muted small fw-semibold text-uppercase">Total Collections</div>
                    <div class="h5 fw-bold text-navy mt-1 mb-0"><?= format_currency($summary['total_amount'] ?? 0) ?></div>
                    <div class="small text-muted mt-1"><?= (int)($summary['total_receipts'] ?? 0) ?> payment receipts</div>
                </div>
            </div>
            <div class="col-md-3 col-sm-6">
                <div class="card border-0 shadow-sm bg-white p-3 h-100 border-start border-4 border-success">
                    <div class="text-muted small fw-semibold text-uppercase">Cash Receipts</div>
                    <div class="h5 fw-bold text-success mt-1 mb-0"><?= format_currency($summary['cash_total'] ?? 0) ?></div>
                    <div class="small text-muted mt-1">Cash drawer collections</div>
                </div>
            </div>
            <div class="col-md-3 col-sm-6">
                <div class="card border-0 shadow-sm bg-white p-3 h-100 border-start border-4 border-info">
                    <div class="text-muted small fw-semibold text-uppercase">Bank Transfers</div>
                    <div class="h5 fw-bold text-info mt-1 mb-0"><?= format_currency($summary['bank_total'] ?? 0) ?></div>
                    <div class="small text-muted mt-1">Online & Direct deposits</div>
                </div>
            </div>
            <div class="col-md-3 col-sm-6">
                <div class="card border-0 shadow-sm bg-white p-3 h-100 border-start border-4 border-warning">
                    <div class="text-muted small fw-semibold text-uppercase">Cheques Received</div>
                    <div class="h5 fw-bold text-warning mt-1 mb-0"><?= format_currency($summary['cheque_total'] ?? 0) ?></div>
                    <div class="small text-muted mt-1">Clearing / Party cheques</div>
                </div>
            </div>
        </div>

        <!-- Pending Mobile Field Recoveries Approval Queue -->
        <?php if (!empty($pendingFieldRecoveries)): ?>
        <div class="card border-0 shadow-sm mb-4 border-start border-warning border-4">
            <div class="card-header bg-warning-subtle py-2 d-flex justify-content-between align-items-center">
                <span class="fw-bold text-dark"><i class="bi bi-hourglass-split me-1"></i> Mobile Field Recoveries Pending Approval (<?= count($pendingFieldRecoveries) ?>)</span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead class="table-light small">
                            <tr>
                                <th class="ps-3">Ref #</th>
                                <th>Date</th>
                                <th>Shop / Route</th>
                                <th>Collector</th>
                                <th>Mode</th>
                                <th class="text-end">Amount</th>
                                <th class="text-end pe-3">Approve Deposit Account &amp; Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($pendingFieldRecoveries as $pfr): ?>
                            <tr>
                                <td class="ps-3 fw-bold text-navy"><?= htmlspecialchars($pfr['receipt_ref']) ?></td>
                                <td><?= date('d-M-Y', strtotime($pfr['recovery_date'])) ?></td>
                                <td><strong><?= htmlspecialchars($pfr['shop_name']) ?></strong> <small class="text-muted">(<?= htmlspecialchars($pfr['area_name'] ?: '-') ?>)</small></td>
                                <td><?= htmlspecialchars($pfr['collector_name'] ?: '-') ?></td>
                                <td><span class="badge bg-info-subtle text-dark text-uppercase"><?= htmlspecialchars($pfr['payment_mode']) ?></span></td>
                                <td class="text-end fw-bold text-success"><?= format_currency((float)$pfr['amount']) ?></td>
                                <td class="text-end pe-3">
                                    <form method="POST" class="d-inline-flex gap-1 align-items-center">
                                        <input type="hidden" name="fr_action" value="approve_recovery">
                                        <input type="hidden" name="recovery_id" value="<?= (int)$pfr['id'] ?>">
                                        <select name="account_id" class="form-select form-select-sm" style="width:180px;">
                                            <?php foreach ($liquidAccountsList as $la): ?>
                                                <option value="<?= (int)$la['id'] ?>" <?= (int)($pfr['account_id'] ?? 0) === (int)$la['id'] ? 'selected' : '' ?>>
                                                    <?= htmlspecialchars($la['account_code'] . ' - ' . $la['account_name']) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="submit" class="btn btn-xs btn-success fw-bold" onclick="return confirm('Approve recovery <?= htmlspecialchars(addslashes($pfr['receipt_ref'])) ?> & post to Customer Ledger?')">
                                            <i class="bi bi-check-circle me-1"></i>Approve
                                        </button>
                                    </form>
                                    <form method="POST" class="d-inline ms-1">
                                        <input type="hidden" name="fr_action" value="reject_recovery">
                                        <input type="hidden" name="recovery_id" value="<?= (int)$pfr['id'] ?>">
                                        <button type="submit" class="btn btn-xs btn-outline-danger" onclick="return confirm('Reject recovery <?= htmlspecialchars(addslashes($pfr['receipt_ref'])) ?>?')">
                                            <i class="bi bi-x-circle"></i>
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
            <div class="card-body py-2">
                <form method="GET" action="customer_payments.php" class="row g-2 align-items-end">
                    <div class="col-md-2 col-sm-6">
                        <label class="form-label small text-muted mb-1">From Date</label>
                        <input type="date" name="from_date" class="form-control form-control-sm" value="<?= htmlspecialchars($fromDate) ?>">
                    </div>
                    <div class="col-md-2 col-sm-6">
                        <label class="form-label small text-muted mb-1">To Date</label>
                        <input type="date" name="to_date" class="form-control form-control-sm" value="<?= htmlspecialchars($toDate) ?>">
                    </div>
                    <div class="col-md-4 col-sm-6">
                        <label class="form-label small text-muted mb-1">Customer / Shop</label>
                        <select name="customer_id" class="form-select form-select-sm">
                            <option value="">-- All Customers --</option>
                            <?php foreach ($customers as $c): ?>
                                <option value="<?= $c['id'] ?>" <?= $customerId === (int)$c['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($c['shop_name']) ?> (<?= htmlspecialchars($c['owner_name'] ?: $c['customer_code']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2 col-sm-6">
                        <label class="form-label small text-muted mb-1">Payment Mode</label>
                        <select name="mode" class="form-select form-select-sm">
                            <option value="">-- All Modes --</option>
                            <option value="cash" <?= $mode === 'cash' ? 'selected' : '' ?>>Cash</option>
                            <option value="bank_transfer" <?= $mode === 'bank_transfer' ? 'selected' : '' ?>>Bank Transfer</option>
                            <option value="cheque" <?= $mode === 'cheque' ? 'selected' : '' ?>>Cheque</option>
                            <option value="online" <?= $mode === 'online' ? 'selected' : '' ?>>Online</option>
                        </select>
                    </div>
                    <div class="col-md-2 col-sm-12 d-flex gap-2">
                        <button type="submit" class="btn btn-primary btn-sm w-100">
                            <i class="bi bi-funnel"></i> Filter
                        </button>
                        <a href="customer_payments.php" class="btn btn-outline-secondary btn-sm" title="Reset Filters">
                            <i class="bi bi-arrow-counterclockwise"></i>
                        </a>
                    </div>
                </form>
            </div>
        </div>

        <!-- Payments Table -->
        <div class="card border-0 shadow-sm">
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 dms-datatable">
                        <thead class="table-light text-nowrap">
                            <tr>
                                <th style="width: 50px;" class="text-center" data-dt-type="number">#</th>
                                <th data-dt-type="date">Date</th>
                                <th>Receipt #</th>
                                <th>Customer / Shop</th>
                                <th>Deposited To</th>
                                <th>Collector / Salesman</th>
                                <th class="text-center">Mode</th>
                                <th>Reference / Cheque</th>
                                <th class="text-end" data-dt-type="number">Amount Paid</th>
                                <th class="text-center" style="width: 120px;" data-orderable="false">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($payments)): ?>
                                <tr>
                                    <td colspan="10" class="text-center py-4 text-muted">
                                        <i class="bi bi-inbox fs-3 d-block mb-1"></i>
                                        No customer payment receipts found for the selected period.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php $sn = 1; foreach ($payments as $row): ?>
                                    <tr>
                                        <td class="text-center text-muted small" data-sort="<?= $sn ?>"><?= $sn++ ?></td>
                                        <td class="text-nowrap" data-sort="<?= strtotime($row['payment_date']) ?>"><?= format_date($row['payment_date']) ?></td>
                                        <td class="fw-bold text-navy text-nowrap"><?= htmlspecialchars($row['payment_number']) ?></td>
                                        <td>
                                            <div class="fw-semibold"><?= customer_ledger_link($row['customer_id'], (string)$row['shop_name']) ?></div>
                                            <div class="small text-muted"><?= htmlspecialchars($row['owner_name'] ?: $row['area_name'] ?: '—') ?></div>
                                        </td>
                                        <td class="small text-nowrap">
                                            <?= htmlspecialchars($row['deposited_account_name']) ?>
                                        </td>
                                        <td class="small">
                                            <?= htmlspecialchars($row['salesman_name'] ?: 'Office Direct') ?>
                                        </td>
                                        <td class="text-center">
                                            <span class="badge <?= $row['payment_mode'] === 'cash' ? 'bg-success' : 'bg-primary' ?>-subtle text-<?= $row['payment_mode'] === 'cash' ? 'success' : 'primary' ?> border text-uppercase">
                                                <?= htmlspecialchars(str_replace('_', ' ', $row['payment_mode'])) ?>
                                            </span>
                                        </td>
                                        <td class="small text-muted">
                                            <?= htmlspecialchars($row['reference_no'] ?: '—') ?>
                                        </td>
                                        <td class="text-end fw-bold text-success fs-6" data-sort="<?= (float)$row['amount'] ?>">
                                            <?= format_currency($row['amount']) ?>
                                            <?php if ((float)($row['discount_amount'] ?? 0) > 0.009): ?>
                                                <div class="small text-info fw-semibold" style="font-size: 11px;">+ Disc: <?= format_currency($row['discount_amount']) ?></div>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-center text-nowrap">
                                            <a href="view_customer_payment.php?id=<?= $row['id'] ?>" class="btn btn-sm btn-outline-info py-0 px-1 me-1" title="View Receipt">
                                                <i class="bi bi-eye"></i>
                                            </a>
                                            <a href="edit_customer_payment.php?id=<?= $row['id'] ?>" class="btn btn-sm btn-outline-warning py-0 px-1 me-1" title="Edit Receipt">
                                                <i class="bi bi-pencil"></i>
                                            </a>
                                            <a href="print_receipt.php?id=<?= $row['id'] ?>" target="_blank" class="btn btn-sm btn-outline-primary py-0 px-1" title="Print Slip">
                                                <i class="bi bi-printer"></i>
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                        <?php if (!empty($payments)): ?>
                            <tfoot class="table-light fw-bold">
                                <tr>
                                    <td colspan="8" class="text-end">Total Period Recovery:</td>
                                    <td class="text-end text-success fs-6">
                                        <?= format_currency($summary['total_amount'] ?? 0) ?>
                                        <?php if ((float)($summary['total_discount'] ?? 0) > 0.009): ?>
                                            <div class="small text-info" style="font-size: 11px;">+ Disc: <?= format_currency($summary['total_discount']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td></td>
                                </tr>
                            </tfoot>
                        <?php endif; ?>
                    </table>
                </div>
            </div>
        </div>

    </div>
</div>

<script>
document.addEventListener('keydown', function(e) {
    if (e.key === 'F4') {
        e.preventDefault();
        window.location.href = 'create_customer_payment.php';
    }
});
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
