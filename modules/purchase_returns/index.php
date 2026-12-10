<?php
/**
 * DMS - Distribution Management System
 * Vendor / Purchase Returns - Index Listing
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';

require_login();
require_permission('purchase_returns_view');

$pageTitle = 'Vendor / Purchase Returns';
$activeMenu = 'purchase_returns';
$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => APP_URL . '/dashboard.php'],
    ['label' => 'Purchasing & Suppliers', 'url' => APP_URL . '/modules/suppliers/index.php'],
    ['label' => 'Vendor Returns', 'url' => '']
];

// Filters (default current month so recent vendor returns are always visible)
$startDate  = !empty($_GET['start_date']) ? sanitize_input($_GET['start_date']) : date('Y-m-01');
$endDate    = !empty($_GET['end_date']) ? sanitize_input($_GET['end_date']) : date('Y-m-d');
$supplierId = isset($_GET['supplier_id']) ? (int)$_GET['supplier_id'] : 0;
$condition  = sanitize_input($_GET['condition_type'] ?? '');
$statusFlt  = sanitize_input($_GET['status'] ?? '');

$where  = ["pr.return_date BETWEEN ? AND ?"];
$params = [$startDate, $endDate];

if ($supplierId > 0) {
    $where[] = "pr.supplier_id = ?";
    $params[] = $supplierId;
}
if (!empty($condition)) {
    $where[] = "pr.condition_type = ?";
    $params[] = $condition;
}
if (!empty($statusFlt)) {
    $where[] = "pr.status = ?";
    $params[] = $statusFlt;
}

$whereClause = implode(" AND ", $where);

// Summary Stats (processed only for valuation accuracy, plus total count)
$stats = db_fetch_one("
    SELECT
        COUNT(pr.id) as total_returns,
        COALESCE(SUM(CASE WHEN pr.status = 'processed' AND pr.condition_type = 'saleable' THEN pr.total_amount ELSE 0 END), 0) as saleable_val,
        COALESCE(SUM(CASE WHEN pr.status = 'processed' AND pr.condition_type = 'damaged' THEN pr.total_amount ELSE 0 END), 0) as damaged_val,
        COALESCE(SUM(CASE WHEN pr.status = 'processed' AND pr.condition_type = 'expired' THEN pr.total_amount ELSE 0 END), 0) as expired_val,
        COALESCE(SUM(CASE WHEN pr.status = 'processed' THEN pr.total_amount ELSE 0 END), 0) as grand_return_val
    FROM purchase_returns pr
    JOIN suppliers s ON pr.supplier_id = s.id
    WHERE {$whereClause}
", $params) ?: [
    'total_returns'    => 0,
    'saleable_val'     => 0.0,
    'damaged_val'      => 0.0,
    'expired_val'      => 0.0,
    'grand_return_val' => 0.0
];

$totalRows = (int)db_fetch_val("
    SELECT COUNT(pr.id)
    FROM purchase_returns pr
    JOIN suppliers s ON pr.supplier_id = s.id
    WHERE {$whereClause}
", $params);

$returns = db_fetch_all("
    SELECT
        pr.id,
        pr.return_number,
        pr.return_date,
        pr.supplier_id,
        pr.grn_id,
        pr.warehouse_id,
        pr.total_amount,
        pr.condition_type,
        pr.reason,
        pr.status,
        pr.created_at,
        s.supplier_name,
        s.supplier_code,
        gr.grn_number,
        w.warehouse_name
    FROM purchase_returns pr
    JOIN suppliers s ON pr.supplier_id = s.id
    LEFT JOIN goods_receipts gr ON pr.grn_id = gr.id
    LEFT JOIN warehouses w ON pr.warehouse_id = w.id
    WHERE {$whereClause}
    ORDER BY pr.return_date DESC, pr.id DESC
    LIMIT 2000
", $params);

$suppliers = db_fetch_all("SELECT id, supplier_name, company_name FROM suppliers WHERE is_deleted = 0 ORDER BY supplier_name ASC");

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
                    <i class="bi bi-arrow-return-right me-2 text-danger"></i>Vendor / Purchase Returns
                </h4>
                <p class="text-muted small mb-0">Track goods returned to factories &amp; suppliers: saleable returns, damaged claims, and expired write-back debit notes</p>
            </div>
            <div class="d-flex gap-2">
                <?php if (has_permission('purchase_returns_create')): ?>
                    <a href="create.php" class="btn btn-primary shadow-sm">
                        <i class="bi bi-plus-circle me-1"></i> New Vendor Return Voucher
                    </a>
                <?php endif; ?>
            </div>
        </div>

        <!-- Metric Cards -->
        <div class="row g-3 mb-4">
            <div class="col-sm-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100 border-start border-primary border-4">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase fw-bold">Total Returns</div>
                        <div class="fs-4 fw-bold text-dark mt-1"><?= number_format((int)$stats['total_returns']) ?></div>
                        <div class="small text-muted mt-1">Processed Value: <?= format_currency((float)$stats['grand_return_val']) ?></div>
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100 border-start border-success border-4">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase fw-bold">Saleable Stock Returned</div>
                        <div class="fs-4 fw-bold text-success mt-1"><?= format_currency((float)$stats['saleable_val']) ?></div>
                        <div class="small text-success mt-1">Deducted from saleable stock</div>
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100 border-start border-danger border-4">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase fw-bold">Damaged Claims</div>
                        <div class="fs-4 fw-bold text-danger mt-1"><?= format_currency((float)$stats['damaged_val']) ?></div>
                        <div class="small text-danger mt-1">Cleared from damaged stock</div>
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100 border-start border-warning border-4">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase fw-bold">Expired Claims</div>
                        <div class="fs-4 fw-bold text-warning mt-1"><?= format_currency((float)$stats['expired_val']) ?></div>
                        <div class="small text-muted mt-1">Returned / expired debit notes</div>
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
                        <label class="form-label small fw-bold">Supplier / Vendor</label>
                        <select name="supplier_id" class="form-select form-select-sm">
                            <option value="">-- All Suppliers --</option>
                            <?php foreach ($suppliers as $s): ?>
                                <option value="<?= (int)$s['id'] ?>" <?= $supplierId === (int)$s['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($s['supplier_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-bold">Condition</label>
                        <select name="condition_type" class="form-select form-select-sm">
                            <option value="">-- All Conditions --</option>
                            <option value="saleable" <?= $condition === 'saleable' ? 'selected' : '' ?>>Saleable</option>
                            <option value="damaged" <?= $condition === 'damaged' ? 'selected' : '' ?>>Damaged</option>
                            <option value="expired" <?= $condition === 'expired' ? 'selected' : '' ?>>Expired</option>
                        </select>
                    </div>
                    <div class="col-md-1">
                        <label class="form-label small fw-bold">Status</label>
                        <select name="status" class="form-select form-select-sm">
                            <option value="">All</option>
                            <option value="processed" <?= $statusFlt === 'processed' ? 'selected' : '' ?>>Processed</option>
                            <option value="draft" <?= $statusFlt === 'draft' ? 'selected' : '' ?>>Draft</option>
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

        <!-- Table -->
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                <span class="fw-bold text-navy">
                    <i class="bi bi-list-check me-1"></i> Vendor Return Vouchers (<?= number_format($totalRows) ?>)
                </span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 dms-datatable">
                        <thead class="table-light text-muted small text-uppercase">
                            <tr>
                                <th class="ps-3">Return #</th>
                                <th data-dt-type="date">Date</th>
                                <th>Supplier / Factory</th>
                                <th>Source / Warehouse</th>
                                <th class="text-center">Condition</th>
                                <th class="text-end" data-dt-type="number">Debit Note Value</th>
                                <th class="text-center">Status</th>
                                <th class="text-end pe-3" data-orderable="false">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($returns)): ?>
                                <tr>
                                    <td colspan="8" class="text-center py-5 text-muted">
                                        <i class="bi bi-inbox fs-2 d-block mb-2 text-secondary"></i>
                                        No vendor returns found for the selected criteria.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($returns as $r): ?>
                                    <tr>
                                        <td class="ps-3 fw-bold text-navy">
                                            <a href="view.php?id=<?= (int)$r['id'] ?>" class="text-decoration-none font-monospace">
                                                <?= htmlspecialchars($r['return_number']) ?>
                                            </a>
                                        </td>
                                        <td data-sort="<?= strtotime($r['return_date']) ?>"><?= date('d-M-Y', strtotime($r['return_date'])) ?></td>
                                        <td class="fw-semibold text-dark">
                                            <a href="<?= APP_URL ?>/modules/suppliers/ledger.php?id=<?= (int)$r['supplier_id'] ?>" class="text-decoration-none text-dark" title="Open Supplier Khata">
                                                <?= htmlspecialchars($r['supplier_name']) ?>
                                            </a>
                                            <div class="small text-muted font-monospace"><?= htmlspecialchars($r['supplier_code']) ?></div>
                                        </td>
                                        <td class="small text-muted">
                                            <?php if (!empty($r['grn_number'])): ?>
                                                <div>GRN: <a href="../goods_receiving/view.php?id=<?= (int)$r['grn_id'] ?>" class="fw-bold text-decoration-none"><?= htmlspecialchars($r['grn_number']) ?></a></div>
                                            <?php else: ?>
                                                <div>Direct Return</div>
                                            <?php endif; ?>
                                            <span class="badge bg-light text-secondary border"><?= htmlspecialchars($r['warehouse_name'] ?? 'Main') ?></span>
                                        </td>
                                        <td class="text-center">
                                            <?php if (($r['condition_type'] ?? 'saleable') === 'saleable'): ?>
                                                <span class="badge bg-success-subtle text-success border border-success">Saleable</span>
                                            <?php elseif ($r['condition_type'] === 'damaged'): ?>
                                                <span class="badge bg-danger-subtle text-danger border border-danger">Damaged</span>
                                            <?php else: ?>
                                                <span class="badge bg-warning-subtle text-warning border border-warning">Expired</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end fw-bold text-dark" data-sort="<?= (float)$r['total_amount'] ?>">
                                            <?= format_currency((float)$r['total_amount']) ?>
                                        </td>
                                        <td class="text-center">
                                            <?php if (($r['status'] ?? 'processed') === 'draft'): ?>
                                                <span class="badge bg-secondary">Draft</span>
                                            <?php else: ?>
                                                <span class="badge bg-success-subtle text-success border border-success"><i class="bi bi-check2"></i> Processed</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end pe-3 text-nowrap">
                                            <a href="view.php?id=<?= (int)$r['id'] ?>" class="btn btn-sm btn-outline-primary me-1" title="View Details">
                                                <i class="bi bi-eye"></i>
                                            </a>
                                            <?php if (has_permission('purchase_returns_edit')): ?>
                                                <a href="edit.php?id=<?= (int)$r['id'] ?>" class="btn btn-sm btn-outline-warning text-dark me-1" title="Edit Return Voucher">
                                                    <i class="bi bi-pencil-square"></i>
                                                </a>
                                            <?php endif; ?>
                                            <?php if (has_permission('purchase_returns_print')): ?>
                                                <a href="print.php?id=<?= (int)$r['id'] ?>" target="_blank" class="btn btn-sm btn-outline-secondary me-1" title="Print Debit Note">
                                                    <i class="bi bi-printer"></i>
                                                </a>
                                            <?php endif; ?>
                                            <?php if (has_permission('purchase_returns_delete')): ?>
                                                <button type="button"
                                                    class="btn btn-sm btn-outline-danger"
                                                    title="Delete Return &amp; Reverse Stock/Payable"
                                                    onclick="confirmDeletePurchaseReturn(<?= (int)$r['id'] ?>, <?= json_encode((string)$r['return_number']) ?>, <?= json_encode(format_currency((float)$r['total_amount'])) ?>)">
                                                    <i class="bi bi-trash"></i>
                                                </button>
                                            <?php endif; ?>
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

<form method="POST" action="delete.php" id="deletePurchaseReturnForm" class="d-none">
    <input type="hidden" name="id" id="deletePurchaseReturnId" value="">
</form>

<script>
function confirmDeletePurchaseReturn(id, returnNo, amountTxt) {
    var msg = 'Are you sure you want to permanently delete vendor return ' + returnNo + ' (' + amountTxt + ')?\n\nThis will restore warehouse stock, reverse the General Ledger entry (Inventory & Accounts Payable), and update the Supplier Payable balance.';
    dmsConfirm(msg, function() {
        document.getElementById('deletePurchaseReturnId').value = id;
        document.getElementById('deletePurchaseReturnForm').submit();
    });
}
</script>

<?php
require_once INCLUDES_PATH . '/footer.php';
?>
