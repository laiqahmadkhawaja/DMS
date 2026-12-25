<?php
/**
 * DMS - Distribution Management System
 * Operations Dashboard
 */

require_once __DIR__ . '/config/config.php';
require_login();

// Booker-scoped roles (e.g. SRO) see only their own linked customers' balances & ledgers on ERP Dashboard
if (is_booker_scoped_user()) {
    $scopedBookerId = get_scoped_booker_id();
    $scopedBooker   = get_scoped_booker_record();
    $custParams     = [];
    $custScopeSql   = apply_customer_booker_scope_sql('c', $custParams, $scopedBookerId);

    $myCustomers = db_fetch_all("
        SELECT c.id, c.customer_code, c.shop_name, c.owner_name, c.phone, c.current_balance, c.credit_limit, a.area_name
        FROM customers c
        LEFT JOIN areas a ON a.id = c.area_id
        WHERE c.is_deleted = 0 {$custScopeSql}
        ORDER BY c.current_balance DESC, c.shop_name ASC
    ", $custParams);

    $totalAssigned   = count($myCustomers);
    $totalReceivable = 0.0;
    $totalAdvance    = 0.0;
    $debtorCount     = 0;
    foreach ($myCustomers as $mc) {
        $b = (float)$mc['current_balance'];
        if ($b > 0.01) {
            $totalReceivable += $b;
            $debtorCount++;
        } elseif ($b < -0.01) {
            $totalAdvance += abs($b);
        }
    }
    $netBalance = round($totalReceivable - $totalAdvance, 2);

    $pageTitle  = 'SRO Customer Balances — ' . APP_NAME;
    $activeMenu = 'dashboard';
    require_once INCLUDES_PATH . '/header.php';
    require_once INCLUDES_PATH . '/sidebar.php';
    require_once INCLUDES_PATH . '/topbar.php';
    ?>

    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3 pb-2 border-bottom">
        <div>
            <h5 class="mb-0 fw-bold text-dark">
                <i class="bi bi-person-badge-fill me-2 text-primary"></i>
                My Linked Customers &amp; Khata Overview
            </h5>
            <small class="text-muted">
                <?= $scopedBooker ? ('Order Booker: <strong>' . e($scopedBooker['booker_name']) . '</strong> (' . e($scopedBooker['booker_code']) . ')') : 'Scoped Customer Access' ?>
            </small>
        </div>
        <div class="d-flex gap-2">
            <?php if (has_permission('customers_statement')): ?>
            <a href="<?= APP_URL ?>/modules/customers/statement.php" class="btn btn-sm btn-primary">
                <i class="bi bi-journal-text me-1"></i> Customer Ledgers / Khata
            </a>
            <?php endif; ?>
            <?php if (has_permission('customers_view')): ?>
            <a href="<?= APP_URL ?>/modules/customers/index.php" class="btn btn-sm btn-outline-secondary">
                <i class="bi bi-shop me-1"></i> Customer Directory
            </a>
            <?php endif; ?>
            <?php if (can_access_mobile_app()): ?>
            <a href="<?= APP_URL ?>/modules/app/index.php" class="btn btn-sm btn-outline-info text-dark">
                <i class="bi bi-phone me-1"></i> Open Mobile App
            </a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($scopedBookerId < 0): ?>
        <div class="alert alert-warning small">
            <i class="bi bi-exclamation-triangle-fill me-1"></i>
            Your SRO user account is not linked to an Order Booker profile yet. Contact your administrator to link your Order Booker in <strong>Users &amp; Roles</strong>.
        </div>
    <?php endif; ?>

    <div class="row g-2 mb-3">
        <div class="col-md-3 col-6">
            <div class="card-dms p-3">
                <div class="text-muted small fw-semibold text-uppercase">Assigned Customers</div>
                <h4 class="mb-0 fw-bold text-primary mt-1"><?= $totalAssigned ?> Shops</h4>
                <small class="text-muted"><?= $debtorCount ?> with open udhaar</small>
            </div>
        </div>
        <div class="col-md-3 col-6">
            <div class="card-dms p-3">
                <div class="text-muted small fw-semibold text-uppercase">Market Receivables (Dr)</div>
                <h4 class="mb-0 fw-bold text-danger mt-1"><?= format_currency($totalReceivable) ?></h4>
                <small class="text-muted">Total receivable from your shops</small>
            </div>
        </div>
        <div class="col-md-3 col-6">
            <div class="card-dms p-3">
                <div class="text-muted small fw-semibold text-uppercase">Customer Advances (Cr)</div>
                <h4 class="mb-0 fw-bold text-success mt-1"><?= format_currency($totalAdvance) ?></h4>
                <small class="text-muted">Prepaid / advance balances</small>
            </div>
        </div>
        <div class="col-md-3 col-6">
            <div class="card-dms p-3">
                <div class="text-muted small fw-semibold text-uppercase">Net Linked Balance</div>
                <h4 class="mb-0 fw-bold text-dark mt-1"><?= format_currency($netBalance) ?></h4>
                <small class="text-muted">Strictly scoped to your booker</small>
            </div>
        </div>
    </div>

    <div class="card-dms">
        <div class="card-dms-header">
            <span><i class="bi bi-journal-bookmark-fill me-1 text-primary"></i> My Linked Customers &amp; Live Balances (<?= $totalAssigned ?>)</span>
        </div>
        <div class="table-responsive">
            <table class="table table-compact table-hover align-middle mb-0 dms-datatable">
                <thead class="table-light text-muted small text-uppercase">
                    <tr>
                        <th>Code</th>
                        <th>Shop / Retailer</th>
                        <th>Area / Route</th>
                        <th>Phone</th>
                        <th class="text-end" data-dt-type="number">Current Balance</th>
                        <th class="text-end" data-orderable="false">Ledger</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($myCustomers)): ?>
                        <tr>
                            <td colspan="6" class="text-center py-4 text-muted">
                                No customers are currently linked to your Order Booker profile.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($myCustomers as $mc):
                            $bal = (float)$mc['current_balance'];
                        ?>
                            <tr>
                                <td><span class="badge bg-light text-dark border font-monospace"><?= e($mc['customer_code']) ?></span></td>
                                <td>
                                    <div class="fw-semibold text-dark"><?= e($mc['shop_name']) ?></div>
                                    <?php if (!empty($mc['owner_name'])): ?>
                                        <small class="text-muted"><?= e($mc['owner_name']) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge bg-light text-dark border"><?= e($mc['area_name'] ?? '-') ?></span></td>
                                <td class="small"><?= e($mc['phone'] ?: '-') ?></td>
                                <td class="text-end fw-bold" data-sort="<?= $bal ?>">
                                    <?php if ($bal > 0): ?>
                                        <span class="text-danger"><?= format_currency($bal) ?></span>
                                    <?php elseif ($bal < 0): ?>
                                        <span class="text-primary"><?= format_currency($bal) ?> <small>(Adv)</small></span>
                                    <?php else: ?>
                                        <span class="text-muted">0.00</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end text-nowrap">
                                    <?php if (has_permission('customers_statement')): ?>
                                    <a href="<?= APP_URL ?>/modules/customers/statement.php?view=single&id=<?= $mc['id'] ?>" class="btn btn-xs btn-outline-primary py-0 px-2">
                                        <i class="bi bi-journal-text me-1"></i>View Ledger
                                    </a>
                                    <?php endif; ?>
                                    <?php if (has_permission('customers_view')): ?>
                                    <a href="<?= APP_URL ?>/modules/customers/view.php?id=<?= $mc['id'] ?>" class="btn btn-xs btn-outline-secondary py-0 px-2" title="Customer 360 Profile">
                                        <i class="bi bi-person-bounding-box"></i>
                                    </a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php
    require_once INCLUDES_PATH . '/footer.php';
    exit;
}

$pageTitle = 'Operations Dashboard — ' . APP_NAME;
$activeMenu = 'dashboard';

// Date filter handling (Defaults to today)
$dateFilter = clean_input($_GET['date_filter'] ?? 'today');
$customDate = clean_input($_GET['custom_date'] ?? date('Y-m-d'));

switch ($dateFilter) {
    case 'yesterday':
        $startDate = date('Y-m-d', strtotime('-1 day'));
        $endDate = $startDate;
        break;
    case 'this_week':
        $startDate = date('Y-m-d', strtotime('monday this week'));
        $endDate = date('Y-m-d');
        break;
    case 'this_month':
        $startDate = date('Y-m-01');
        $endDate = date('Y-m-d');
        break;
    case 'custom':
        $startDate = $customDate;
        $endDate = $customDate;
        break;
    case 'today':
    default:
        $startDate = date('Y-m-d');
        $endDate = date('Y-m-d');
        $dateFilter = 'today';
        break;
}

// 1. Order Booking Metrics
$stmtOrd = db()->prepare("
    SELECT 
        COUNT(*) as total_orders,
        COALESCE(SUM(net_amount), 0) as total_order_amount,
        COALESCE(SUM(total_cartons), 0) as total_cartons,
        SUM(CASE WHEN status = 'draft' THEN 1 ELSE 0 END) as draft_orders,
        SUM(CASE WHEN status = 'confirmed' THEN 1 ELSE 0 END) as confirmed_orders
    FROM orders 
    WHERE order_date BETWEEN ? AND ?
");
$stmtOrd->execute([$startDate, $endDate]);
$orderStats = $stmtOrd->fetch();

// 2. Warehouse Loading Metrics
$stmtLoad = db()->prepare("
    SELECT 
        COUNT(*) as total_loads,
        SUM(CASE WHEN status = 'issued' THEN 1 ELSE 0 END) as issued_loads,
        SUM(CASE WHEN status IN ('draft', 'approved') THEN 1 ELSE 0 END) as pending_loads
    FROM load_sheets 
    WHERE load_date BETWEEN ? AND ?
");
$stmtLoad->execute([$startDate, $endDate]);
$loadStats = $stmtLoad->fetch();

// 3. Sales Invoice Metrics
$stmtInv = db()->prepare("
    SELECT 
        COUNT(*) as total_invoices,
        COALESCE(SUM(gross_amount), 0) as gross_sales,
        COALESCE(SUM(net_amount), 0) as net_sales,
        COALESCE(SUM(paid_amount), 0) as cash_invoiced,
        COALESCE(SUM(credit_amount), 0) as credit_invoiced,
        COALESCE(SUM(return_amount), 0) as return_invoiced
    FROM sales_invoices 
    WHERE invoice_date BETWEEN ? AND ? AND status != 'cancelled'
");
$stmtInv->execute([$startDate, $endDate]);
$invStats = $stmtInv->fetch();

// 4. Daily Route Settlement Reconciliation
$stmtSet = db()->prepare("
    SELECT 
        COUNT(*) as total_settlements,
        COALESCE(SUM(total_invoices_amount), 0) as settled_invoices_amount,
        COALESCE(SUM(total_cash_received), 0) as total_cash_received,
        COALESCE(SUM(total_credit_given), 0) as total_credit_given,
        COALESCE(SUM(total_returns_amount), 0) as total_returns_amount,
        COALESCE(SUM(difference_amount), 0) as total_difference,
        SUM(CASE WHEN status != 'finalized' THEN 1 ELSE 0 END) as pending_settlements
    FROM settlements 
    WHERE settlement_date BETWEEN ? AND ?
");
$stmtSet->execute([$startDate, $endDate]);
$setStats = $stmtSet->fetch();

// 5. Total Market Receivables (Customer Outstanding)
$totalReceivables = (float)db_fetch_val("
    SELECT COALESCE(SUM(current_balance), 0) 
    FROM customers 
    WHERE current_balance > 0 AND is_deleted = 0
");

// 6. Total Supplier Payables
$totalPayables = (float)db_fetch_val("
    SELECT COALESCE(SUM(current_balance), 0) 
    FROM suppliers 
    WHERE current_balance > 0 AND is_deleted = 0
");

// 7. Inventory Stock Value
$totalStockValue = (float)db_fetch_val("
    SELECT COALESCE(SUM(total_value), 0) 
    FROM stock_balances
");

// 8. Low Stock Count
$lowStockCount = (int)db_fetch_val("
    SELECT COUNT(*) 
    FROM products p 
    LEFT JOIN stock_balances sb ON sb.product_id = p.id 
    WHERE p.is_active = 1 AND p.is_deleted = 0 
      AND COALESCE(sb.saleable_qty, 0) <= p.min_stock_level
");

// 9. Pending Orders Ready for Loading
$pendingOrders = db_fetch_all("
    SELECT o.id, o.order_number, o.order_date, c.shop_name, b.booker_name, a.area_name, o.net_amount, o.status
    FROM orders o
    JOIN customers c ON c.id = o.customer_id
    JOIN bookers b ON b.id = o.booker_id
    JOIN areas a ON a.id = o.area_id
    WHERE o.status IN ('draft', 'confirmed')
    ORDER BY o.id DESC 
    LIMIT 6
");

// 10. Unreconciled / Pending Settlements
$pendingSettlementRows = db_fetch_all("
    SELECT s.id, s.settlement_number, s.settlement_date, sm.salesman_name, s.total_invoices_amount, 
           s.total_cash_received, s.total_credit_given, s.total_returns_amount, s.difference_amount, s.status
    FROM settlements s
    JOIN salesmen sm ON sm.id = s.salesman_id
    WHERE s.status != 'finalized'
    ORDER BY s.id DESC 
    LIMIT 6
");

/**
 * Render KPI Value masked by default for privacy
 *
 * @param string $formattedVal
 * @param string $defaultMask
 * @return string
 */
function render_kpi_val(string $formattedVal, string $defaultMask = '••••••'): string {
    return '<span class="kpi-value-wrapper text-decoration-none" role="button" title="Click to reveal/hide">'
         . '<span class="kpi-masked font-monospace text-muted">Rs. ' . $defaultMask . '</span>'
         . '<span class="kpi-unmasked d-none">' . $formattedVal . '</span>'
         . '</span>';
}

require_once INCLUDES_PATH . '/header.php';
require_once INCLUDES_PATH . '/sidebar.php';
require_once INCLUDES_PATH . '/topbar.php';
?>

<div class="d-flex align-items-center justify-content-between mb-3 pb-2 border-bottom">
    <div>
        <h5 class="mb-0 fw-bold text-dark"><i class="bi bi-speedometer2 me-2 text-primary"></i>Distribution Control Center</h5>
        <small class="text-muted">Real-time daily operations, loading status, and field cash reconciliation</small>
    </div>
    
    <!-- Filter Toolbar & KPI Privacy Toggle -->
    <div class="d-flex align-items-center gap-2">
        <button type="button" class="btn btn-sm btn-outline-secondary d-flex align-items-center shadow-xs" id="btnToggleKpiPrivacy" title="Show / Hide Financial Figures">
            <i class="bi bi-eye-slash me-1 text-primary" id="kpiEyeIcon"></i>
            <span id="kpiPrivacyText" class="fw-semibold small">Show Figures</span>
        </button>

        <form method="GET" action="<?= APP_URL ?>/dashboard.php" class="d-flex align-items-center gap-2 mb-0">
            <select name="date_filter" class="form-select form-select-sm" onchange="if(this.value==='custom'){ document.getElementById('custom_date_div').style.display='block'; } else { document.getElementById('custom_date_div').style.display='none'; this.form.submit(); }">
                <option value="today" <?= $dateFilter === 'today' ? 'selected' : '' ?>>Today</option>
                <option value="yesterday" <?= $dateFilter === 'yesterday' ? 'selected' : '' ?>>Yesterday</option>
                <option value="this_week" <?= $dateFilter === 'this_week' ? 'selected' : '' ?>>This Week</option>
                <option value="this_month" <?= $dateFilter === 'this_month' ? 'selected' : '' ?>>This Month</option>
                <option value="custom" <?= $dateFilter === 'custom' ? 'selected' : '' ?>>Custom Date...</option>
            </select>
            
            <div id="custom_date_div" style="display: <?= $dateFilter === 'custom' ? 'block' : 'none' ?>;">
                <input type="date" name="custom_date" class="form-control form-control-sm" value="<?= e($customDate) ?>" onchange="this.form.submit()">
            </div>
        </form>
    </div>
</div>

<?php if (function_exists('is_pharma_feature_enabled') && is_pharma_feature_enabled() && has_permission('inventory_view')):
    $dashPharma = pharma_get_expiry_alerts();
    $dpCounts = $dashPharma['counts'] ?? [];
    if ((int)($dpCounts['total_alert_batches'] ?? 0) > 0):
?>
<div class="alert <?= (int)$dpCounts['expired_batches'] > 0 ? 'alert-danger' : 'alert-warning' ?> border-0 shadow-sm d-flex flex-wrap align-items-center justify-content-between gap-2 py-2 px-3 mb-3">
    <div class="small">
        <i class="bi bi-capsule-pill me-1"></i>
        <strong>Medicine Expiry Alerts:</strong>
        <?php if ((int)$dpCounts['expired_batches'] > 0): ?>
            <span class="badge bg-danger me-1"><?= (int)$dpCounts['expired_batches'] ?> Expired Batches</span>
        <?php endif; ?>
        <?php if ((int)$dpCounts['critical_batches'] > 0): ?>
            <span class="badge bg-warning text-dark me-1"><?= (int)$dpCounts['critical_batches'] ?> Critical (&le; <?= pharma_critical_alert_days() ?>d)</span>
        <?php endif; ?>
        <?php if ((int)$dpCounts['near_expiry_batches'] > 0): ?>
            <span class="badge bg-info-subtle text-dark border me-1"><?= (int)$dpCounts['near_expiry_batches'] ?> Near Expiry (&le; <?= pharma_expiry_alert_days() ?>d)</span>
        <?php endif; ?>
    </div>
    <a href="<?= APP_URL ?>/modules/inventory/batches.php?status=alerts" class="btn btn-xs <?= (int)$dpCounts['expired_batches'] > 0 ? 'btn-danger' : 'btn-dark' ?> fw-semibold">
        View Expiry Monitor &rarr;
    </a>
</div>
<?php endif; endif; ?>

<!-- Primary Distribution KPIs (4 Key Metrics) -->
<div class="row g-2 mb-3">
    <!-- Today's Billed Sales -->
    <div class="col-md-3">
        <div class="card-dms p-3">
            <div class="d-flex justify-content-between align-items-center mb-1">
                <span class="text-muted small fw-semibold text-uppercase">Sales Invoiced</span>
                <span class="badge bg-primary-subtle text-primary border border-primary-subtle"><?= (int)$invStats['total_invoices'] ?> Bills</span>
            </div>
            <h4 class="mb-1 fw-bold text-dark"><?= render_kpi_val(format_currency($invStats['net_sales'])) ?></h4>
            <div class="small text-muted">
                Gross: <?= render_kpi_val(format_currency($invStats['gross_sales'])) ?>
            </div>
        </div>
    </div>

    <!-- Route Cash Collected -->
    <div class="col-md-3">
        <div class="card-dms p-3">
            <div class="d-flex justify-content-between align-items-center mb-1">
                <span class="text-muted small fw-semibold text-uppercase">Cash Collected</span>
                <span class="badge bg-success-subtle text-success border border-success-subtle"><i class="bi bi-cash"></i> Field</span>
            </div>
            <h4 class="mb-1 fw-bold text-success"><?= render_kpi_val(format_currency($setStats['total_cash_received'])) ?></h4>
            <div class="small text-muted">
                From settled routes
            </div>
        </div>
    </div>

    <!-- Credit Given to Retailers -->
    <div class="col-md-3">
        <div class="card-dms p-3">
            <div class="d-flex justify-content-between align-items-center mb-1">
                <span class="text-muted small fw-semibold text-uppercase">Market Credit Added</span>
                <span class="badge bg-warning-subtle text-dark border border-warning-subtle"><i class="bi bi-clock"></i> Khata</span>
            </div>
            <h4 class="mb-1 fw-bold text-dark"><?= render_kpi_val(format_currency($setStats['total_credit_given'])) ?></h4>
            <div class="small text-muted">
                Total Market Balance: <?= render_kpi_val(format_currency($totalReceivables)) ?>
            </div>
        </div>
    </div>

    <!-- Field Returns Recorded -->
    <div class="col-md-3">
        <div class="card-dms p-3">
            <div class="d-flex justify-content-between align-items-center mb-1">
                <span class="text-muted small fw-semibold text-uppercase">Returns Recorded</span>
                <span class="badge bg-danger-subtle text-danger border border-danger-subtle"><i class="bi bi-arrow-counterclockwise"></i> Returns</span>
            </div>
            <h4 class="mb-1 fw-bold text-danger"><?= render_kpi_val(format_currency($setStats['total_returns_amount'])) ?></h4>
            <div class="small text-muted">
                Unreconciled diff: <?= render_kpi_val(format_currency($setStats['total_difference'])) ?>
            </div>
        </div>
    </div>
</div>

<!-- Secondary Operational Status Cards -->
<div class="row g-2 mb-3">
    <!-- Orders Status -->
    <div class="col-md-3">
        <div class="card-dms p-2">
            <div class="d-flex align-items-center">
                <div class="bg-primary text-white rounded p-2 me-2">
                    <i class="bi bi-card-checklist fs-5"></i>
                </div>
                <div>
                    <div class="text-muted small">Orders Booked</div>
                    <div class="fw-bold"><?= (int)$orderStats['total_orders'] ?> orders (<?= format_qty($orderStats['total_cartons']) ?> Ctns)</div>
                    <small class="text-primary"><?= (int)$orderStats['draft_orders'] ?> draft | <?= (int)$orderStats['confirmed_orders'] ?> confirmed</small>
                </div>
            </div>
        </div>
    </div>

    <!-- Loading Status -->
    <div class="col-md-3">
        <div class="card-dms p-2">
            <div class="d-flex align-items-center">
                <div class="bg-warning text-dark rounded p-2 me-2">
                    <i class="bi bi-truck-flatbed fs-5"></i>
                </div>
                <div>
                    <div class="text-muted small">Load Forms (لوڈ فارم)</div>
                    <div class="fw-bold"><?= (int)$loadStats['issued_loads'] ?> issued / <?= (int)$loadStats['total_loads'] ?> forms</div>
                    <small class="text-warning-emphasis"><?= (int)$loadStats['pending_loads'] ?> pending dispatch</small>
                </div>
            </div>
        </div>
    </div>

    <!-- Stock Valuation & Alerts -->
    <div class="col-md-3">
        <div class="card-dms p-2">
            <div class="d-flex align-items-center">
                <div class="bg-info text-white rounded p-2 me-2">
                    <i class="bi bi-boxes fs-5"></i>
                </div>
                <div>
                    <div class="text-muted small">Total Stock Value</div>
                    <div class="fw-bold"><?= render_kpi_val(format_currency($totalStockValue)) ?></div>
                    <small class="text-danger"><?= $lowStockCount ?> items below minimum level</small>
                </div>
            </div>
        </div>
    </div>

    <!-- Supplier Liabilities -->
    <div class="col-md-3">
        <div class="card-dms p-2">
            <div class="d-flex align-items-center">
                <div class="bg-secondary text-white rounded p-2 me-2">
                    <i class="bi bi-building fs-5"></i>
                </div>
                <div>
                    <div class="text-muted small">Supplier Payables</div>
                    <div class="fw-bold"><?= render_kpi_val(format_currency($totalPayables)) ?></div>
                    <small class="text-muted">Total trade creditor balances</small>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Operational Tables: Real-Time Pipelines -->
<div class="row g-2">
    <!-- Left: Pending Orders Pipeline -->
    <div class="col-md-6">
        <div class="card-dms">
            <div class="card-dms-header">
                <span><i class="bi bi-clock-history me-1 text-primary"></i> Pending / Confirmed Orders for Loading</span>
                <a href="<?= APP_URL ?>/modules/orders/index.php" class="btn btn-xs btn-outline-primary py-0 px-2 small">View All Orders</a>
            </div>
            <div class="table-responsive">
                <table class="table table-compact mb-0 dms-datatable" data-dt-page-length="10">
                    <thead>
                        <tr>
                            <th>Order #</th>
                            <th>Shop / Customer</th>
                            <th>Area</th>
                            <th>Booker</th>
                            <th class="text-end">Amount</th>
                            <th class="text-center">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($pendingOrders)): ?>
                            <tr>
                                <td colspan="6" class="text-center py-4 text-muted">
                                    <i class="bi bi-inbox fs-4 d-block text-secondary mb-1"></i>
                                    No pending orders awaiting loading.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($pendingOrders as $po): ?>
                                <tr>
                                    <td><a href="<?= APP_URL ?>/modules/orders/view.php?id=<?= $po['id'] ?>" class="fw-semibold text-primary"><?= e($po['order_number']) ?></a></td>
                                    <td><?= e($po['shop_name']) ?></td>
                                    <td><?= e($po['area_name']) ?></td>
                                    <td><?= e($po['booker_name']) ?></td>
                                    <td class="text-end fw-semibold"><?= format_currency($po['net_amount']) ?></td>
                                    <td class="text-center">
                                        <span class="badge bg-<?= $po['status'] === 'confirmed' ? 'success' : 'secondary' ?>-subtle text-<?= $po['status'] === 'confirmed' ? 'success' : 'dark' ?> border">
                                            <?= ucfirst($po['status']) ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Right: Active Route Settlements Pipeline -->
    <div class="col-md-6">
        <div class="card-dms">
            <div class="card-dms-header">
                <span><i class="bi bi-cash-coin me-1 text-warning"></i> Route Settlements Requiring Reconciliation</span>
                <a href="<?= APP_URL ?>/modules/settlements/index.php" class="btn btn-xs btn-outline-warning text-dark py-0 px-2 small">View Settlements</a>
            </div>
            <div class="table-responsive">
                <table class="table table-compact mb-0 dms-datatable" data-dt-page-length="10">
                    <thead>
                        <tr>
                            <th>Settlement #</th>
                            <th>Salesman</th>
                            <th class="text-end">Total Bills</th>
                            <th class="text-end">Cash In</th>
                            <th class="text-end">Diff</th>
                            <th class="text-center">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($pendingSettlementRows)): ?>
                            <tr>
                                <td colspan="6" class="text-center py-4 text-muted">
                                    <i class="bi bi-check2-circle fs-4 d-block text-success mb-1"></i>
                                    All route settlements are fully reconciled and finalized.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($pendingSettlementRows as $ps): ?>
                                <tr>
                                    <td><a href="<?= APP_URL ?>/modules/settlements/edit.php?id=<?= $ps['id'] ?>" class="fw-semibold text-dark"><?= e($ps['settlement_number']) ?></a></td>
                                    <td><?= e($ps['salesman_name']) ?></td>
                                    <td class="text-end"><?= format_currency($ps['total_invoices_amount']) ?></td>
                                    <td class="text-end text-success fw-semibold"><?= format_currency($ps['total_cash_received']) ?></td>
                                    <td class="text-end <?= (float)$ps['difference_amount'] != 0 ? 'text-danger fw-bold' : 'text-muted' ?>">
                                        <?= format_currency($ps['difference_amount']) ?>
                                    </td>
                                    <td class="text-center">
                                        <span class="badge bg-warning-subtle text-dark border">
                                            <?= ucfirst($ps['status']) ?>
                                        </span>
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

<style>
.kpi-value-wrapper {
    cursor: pointer;
    user-select: none;
    transition: opacity 0.15s ease-in-out;
    display: inline-block;
}
.kpi-value-wrapper:hover .kpi-masked {
    color: #0d6efd !important;
}
.kpi-masked {
    letter-spacing: 2px;
}
</style>

<script>
document.addEventListener('DOMContentLoaded', function() {
    let kpiVisible = false;

    function setKpiVisibility(show) {
        kpiVisible = show;
        document.querySelectorAll('.kpi-masked').forEach(el => {
            el.classList.toggle('d-none', show);
        });
        document.querySelectorAll('.kpi-unmasked').forEach(el => {
            el.classList.toggle('d-none', !show);
        });
        const icon = document.getElementById('kpiEyeIcon');
        const text = document.getElementById('kpiPrivacyText');
        if (icon && text) {
            if (show) {
                icon.className = 'bi bi-eye me-1 text-success';
                text.textContent = 'Hide Figures';
            } else {
                icon.className = 'bi bi-eye-slash me-1 text-primary';
                text.textContent = 'Show Figures';
            }
        }
    }

    document.getElementById('btnToggleKpiPrivacy')?.addEventListener('click', function() {
        setKpiVisibility(!kpiVisible);
    });

    // Allow individual click on any KPI card value to toggle only that value
    document.querySelectorAll('.kpi-value-wrapper').forEach(wrapper => {
        wrapper.addEventListener('click', function(e) {
            const masked = this.querySelector('.kpi-masked');
            const unmasked = this.querySelector('.kpi-unmasked');
            if (masked && unmasked) {
                const isMasked = !masked.classList.contains('d-none');
                masked.classList.toggle('d-none', isMasked);
                unmasked.classList.toggle('d-none', !isMasked);
            }
        });
    });
});
</script>

<?php
require_once INCLUDES_PATH . '/footer.php';
?>
