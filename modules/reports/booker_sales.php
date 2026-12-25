<?php
/**
 * DMS - Distribution Management System
 * Order Booker Sales Performance Register
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';

require_login();
require_permission('reports_booker_sales');

$pageTitle = "Booker Sales Performance";
$activeMenu = "rpt_daily";

$today = date('Y-m-d');
$firstOfMonth = date('Y-m-01');

$fromDate = clean_input($_GET['from_date'] ?? $firstOfMonth);
$toDate   = clean_input($_GET['to_date'] ?? $today);
$bookerId = !empty($_GET['booker_id']) ? (int)$_GET['booker_id'] : null;

$dateParams = [$fromDate, $toDate];
$invWhere = "si.invoice_date >= ? AND si.invoice_date <= ? AND si.status != 'cancelled'";
$invParams = $dateParams;

if ($bookerId) {
    $invWhere .= " AND si.booker_id = ?";
    $invParams[] = $bookerId;
}

// Fetch Booker Aggregates (Sales, Cash Collected, Returns Made, Live Market Credit)
$queryParams = array_merge(
    $invParams,      // inv
    $invParams,      // items
    $dateParams, $dateParams, // cp_extra (cp.payment_date + excluded si_d.invoice_date)
    $dateParams, $dateParams, // cp_excess (cp2.payment_date + si_o.invoice_date)
    $dateParams      // ret (sr.return_date)
);

$bookerPerformance = db_fetch_all("
    SELECT 
        b.id as booker_id,
        b.booker_name,
        b.booker_code,
        b.phone,
        b.commission_rate,
        COALESCE(inv.total_bills, 0) as total_bills,
        COALESCE(items.total_cartons, 0) as total_cartons,
        COALESCE(items.total_packs, 0) as total_packs,
        COALESCE(items.total_pieces, 0) as total_pieces,
        COALESCE(inv.gross_sales, 0) as gross_sales,
        COALESCE(inv.total_discounts, 0) as total_discounts,
        COALESCE(inv.net_sales, 0) as net_sales,
        (COALESCE(inv.cash_collected, 0) + COALESCE(cp_extra.extra_cash, 0) + COALESCE(cp_excess.excess_cash, 0)) as cash_collected,
        COALESCE(ret.total_returns, 0) as total_returns,
        COALESCE(cred.market_credit, 0) as market_credit
    FROM bookers b
    LEFT JOIN (
        SELECT 
            si.booker_id,
            COUNT(si.id) as total_bills,
            SUM(si.gross_amount) as gross_sales,
            SUM(si.item_discount_amount + si.extra_discount_amount) as total_discounts,
            SUM(si.net_amount) as net_sales,
            SUM(si.paid_amount) as cash_collected
        FROM sales_invoices si
        WHERE {$invWhere}
        GROUP BY si.booker_id
    ) inv ON b.id = inv.booker_id
    LEFT JOIN (
        SELECT 
            si.booker_id,
            SUM(sii.carton_qty) as total_cartons,
            SUM(sii.pack_qty) as total_packs,
            SUM(sii.pcs_qty) as total_pieces
        FROM sales_invoice_items sii
        JOIN sales_invoices si ON sii.invoice_id = si.id
        WHERE {$invWhere}
        GROUP BY si.booker_id
    ) items ON b.id = items.booker_id
    LEFT JOIN (
        SELECT
            c.booker_id,
            SUM(cp.amount) as extra_cash
        FROM customer_payments cp
        JOIN customers c ON c.id = cp.customer_id
        WHERE cp.payment_date >= ? AND cp.payment_date <= ?
          AND c.booker_id IS NOT NULL
          AND NOT EXISTS (
              SELECT 1
              FROM sales_invoices si_d
              WHERE si_d.invoice_number = cp.reference_no
                AND si_d.invoice_date >= ? AND si_d.invoice_date <= ?
                AND si_d.status != 'cancelled'
                AND cp.remarks LIKE 'Direct Settlement on Bill #%'
          )
        GROUP BY c.booker_id
    ) cp_extra ON b.id = cp_extra.booker_id
    LEFT JOIN (
        SELECT
            si_o.booker_id,
            SUM(GREATEST(0, cp_sum.total_cp - si_o.paid_amount)) as excess_cash
        FROM sales_invoices si_o
        JOIN (
            SELECT cp2.reference_no, SUM(cp2.amount) as total_cp
            FROM customer_payments cp2
            WHERE cp2.payment_date >= ? AND cp2.payment_date <= ?
              AND cp2.remarks LIKE 'Direct Settlement on Bill #%'
            GROUP BY cp2.reference_no
        ) cp_sum ON cp_sum.reference_no = si_o.invoice_number
        WHERE si_o.invoice_date >= ? AND si_o.invoice_date <= ?
          AND si_o.status != 'cancelled'
        GROUP BY si_o.booker_id
    ) cp_excess ON b.id = cp_excess.booker_id
    LEFT JOIN (
        SELECT
            COALESCE(si_r.booker_id, c_r.booker_id) as booker_id,
            SUM(sr.total_amount) as total_returns
        FROM sales_returns sr
        JOIN customers c_r ON c_r.id = sr.customer_id
        LEFT JOIN sales_invoices si_r ON si_r.id = sr.invoice_id
        WHERE sr.status != 'cancelled'
          AND sr.return_date >= ? AND sr.return_date <= ?
        GROUP BY COALESCE(si_r.booker_id, c_r.booker_id)
    ) ret ON b.id = ret.booker_id
    LEFT JOIN (
        SELECT
            c.booker_id,
            SUM(CASE WHEN c.current_balance > 0 THEN c.current_balance ELSE 0 END) as market_credit
        FROM customers c
        WHERE c.is_deleted = 0 AND c.booker_id IS NOT NULL
        GROUP BY c.booker_id
    ) cred ON b.id = cred.booker_id
    WHERE b.is_deleted = 0 " . ($bookerId ? " AND b.id = " . (int)$bookerId : "") . "
    ORDER BY net_sales DESC, market_credit DESC
", $queryParams);

// Overall Totals
$totals = [
    'bills'         => 0,
    'cartons'       => 0.0,
    'packs'         => 0.0,
    'pieces'        => 0.0,
    'gross'         => 0.0,
    'discounts'     => 0.0,
    'net'           => 0.0,
    'cash'          => 0.0,
    'returns'       => 0.0,
    'market_credit' => 0.0,
    'commission'    => 0.0
];

foreach ($bookerPerformance as &$bp) {
    $comm = ($bp['net_sales'] * (float)$bp['commission_rate']) / 100;
    $bp['commission_earned'] = $comm;

    $totals['bills']         += (int)$bp['total_bills'];
    $totals['cartons']       += (float)$bp['total_cartons'];
    $totals['packs']         += (float)$bp['total_packs'];
    $totals['pieces']        += (float)$bp['total_pieces'];
    $totals['gross']         += (float)$bp['gross_sales'];
    $totals['discounts']     += (float)$bp['total_discounts'];
    $totals['net']           += (float)$bp['net_sales'];
    $totals['cash']          += (float)$bp['cash_collected'];
    $totals['returns']       += (float)$bp['total_returns'];
    $totals['market_credit'] += (float)$bp['market_credit'];
    $totals['commission']    += $comm;
}
unset($bp);

$allBookers = db_fetch_all("SELECT id, booker_name FROM bookers WHERE is_active = 1 AND is_deleted = 0 ORDER BY booker_name ASC");

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
require_once INCLUDES_PATH . '/topbar.php';
?>

<div class="content-wrapper">
    <div class="container-fluid py-3">
        
        <!-- Header -->
        <div class="d-flex justify-content-between align-items-center mb-3 no-print">
            <div>
                <h4 class="mb-1 text-navy fw-bold">
                    <i class="bi bi-person-badge me-2"></i>Order Booker Performance Register
                </h4>
                <p class="text-muted small mb-0">Market booking volumes, cartons booked, revenue generation, and commission calculations.</p>
            </div>
            <div class="d-flex gap-2">
                <a href="../excel/index.php" class="btn btn-outline-success btn-sm">
                    <i class="bi bi-file-earmark-excel me-1"></i> Export Excel
                </a>
                <button type="button" class="btn btn-primary btn-sm" onclick="window.print()">
                    <i class="bi bi-printer me-1"></i> Print Register (Ctrl+P)
                </button>
            </div>
        </div>

        <!-- Filter Bar -->
        <div class="card border-0 shadow-sm mb-4 no-print">
            <div class="card-body py-2">
                <form method="GET" action="booker_sales.php" class="row g-2 align-items-end">
                    <div class="col-md-3 col-sm-6">
                        <label class="form-label small text-muted mb-1">From Date</label>
                        <input type="date" name="from_date" class="form-control form-control-sm" value="<?= htmlspecialchars($fromDate) ?>">
                    </div>
                    <div class="col-md-3 col-sm-6">
                        <label class="form-label small text-muted mb-1">To Date</label>
                        <input type="date" name="to_date" class="form-control form-control-sm" value="<?= htmlspecialchars($toDate) ?>">
                    </div>
                    <div class="col-md-4 col-sm-6">
                        <label class="form-label small text-muted mb-1">Select Booker</label>
                        <select name="booker_id" class="form-select form-select-sm">
                            <option value="">-- All Bookers --</option>
                            <?php foreach ($allBookers as $b): ?>
                                <option value="<?= $b['id'] ?>" <?= $bookerId === (int)$b['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($b['booker_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2 col-sm-6 d-flex gap-2">
                        <button type="submit" class="btn btn-primary btn-sm w-100">
                            <i class="bi bi-funnel"></i> Filter
                        </button>
                        <a href="booker_sales.php" class="btn btn-outline-secondary btn-sm" title="Reset">
                            <i class="bi bi-arrow-counterclockwise"></i>
                        </a>
                    </div>
                </form>
            </div>
        </div>

        <!-- Printable Report Card -->
        <div class="card border shadow-sm print-container bg-white">
            <div class="card-body p-4">
                
                <div class="text-center border-bottom pb-3 mb-3">
                    <h4 class="fw-bold mb-0 text-uppercase tracking-wider"><?= CLIENT_NAME ?></h4>
                    <div class="text-muted small">Wholesale & FMCG Distribution • Gujranwala</div>
                    <div class="mt-2">
                        <span class="badge bg-primary text-white px-3 py-1 fs-6 text-uppercase">ORDER BOOKER PERFORMANCE REGISTER</span>
                    </div>
                    <div class="small text-muted mt-1">
                        Period: <strong><?= format_date($fromDate) ?></strong> to <strong><?= format_date($toDate) ?></strong>
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table table-bordered align-middle text-nowrap mb-0 dms-datatable" data-dt-page-length="-1">
                        <thead class="table-light">
                            <tr>
                                <th style="width: 50px;" class="text-center">#</th>
                                <th>Booker Code</th>
                                <th>Booker Name</th>
                                <th class="text-center">Bills</th>
                                <th class="text-center">Cartons</th>
                                <th class="text-center">Packs</th>
                                <th class="text-end">Gross Sales</th>
                                <th class="text-end">Discounts</th>
                                <th class="text-end fw-bold text-navy">Net Sales</th>
                                <th class="text-end text-success">Cash Collected</th>
                                <th class="text-end text-warning-emphasis">Returns</th>
                                <th class="text-end text-danger fw-bold">Market Credit</th>
                                <th class="text-center">Rate</th>
                                <th class="text-end">Commission (Rs.)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($bookerPerformance)): ?>
                                <tr>
                                    <td colspan="14" class="text-center py-4 text-muted">No booking records found.</td>
                                </tr>
                            <?php else: ?>
                                <?php $sn = 1; foreach ($bookerPerformance as $row): ?>
                                    <tr>
                                        <td class="text-center text-muted small"><?= $sn++ ?></td>
                                        <td class="fw-bold text-navy"><?= htmlspecialchars($row['booker_code']) ?></td>
                                        <td class="fw-semibold"><?= htmlspecialchars($row['booker_name']) ?></td>
                                        <td class="text-center"><?= (int)$row['total_bills'] ?></td>
                                        <td class="text-center fw-semibold"><?= number_format($row['total_cartons'], 1) ?></td>
                                        <td class="text-center"><?= number_format($row['total_packs'], 0) ?></td>
                                        <td class="text-end text-muted"><?= format_currency($row['gross_sales']) ?></td>
                                        <td class="text-end text-danger"><?= format_currency($row['total_discounts']) ?></td>
                                        <td class="text-end fw-bold text-navy fs-6"><?= format_currency($row['net_sales']) ?></td>
                                        <td class="text-end fw-semibold text-success"><?= format_currency($row['cash_collected']) ?></td>
                                        <td class="text-end text-warning-emphasis"><?= format_currency($row['total_returns']) ?></td>
                                        <td class="text-end fw-bold text-danger"><?= format_currency($row['market_credit']) ?></td>
                                        <td class="text-center small text-muted"><?= number_format($row['commission_rate'], 1) ?>%</td>
                                        <td class="text-end fw-semibold text-success"><?= format_currency($row['commission_earned']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                        <tfoot class="table-light fw-bold fs-6">
                            <tr>
                                <td colspan="3" class="text-end">Grand Total:</td>
                                <td class="text-center"><?= (int)$totals['bills'] ?></td>
                                <td class="text-center"><?= number_format($totals['cartons'], 1) ?></td>
                                <td class="text-center"><?= number_format($totals['packs'], 0) ?></td>
                                <td class="text-end"><?= format_currency($totals['gross']) ?></td>
                                <td class="text-end text-danger"><?= format_currency($totals['discounts']) ?></td>
                                <td class="text-end text-navy"><?= format_currency($totals['net']) ?></td>
                                <td class="text-end text-success"><?= format_currency($totals['cash']) ?></td>
                                <td class="text-end text-warning-emphasis"><?= format_currency($totals['returns']) ?></td>
                                <td class="text-end text-danger"><?= format_currency($totals['market_credit']) ?></td>
                                <td></td>
                                <td class="text-end text-success"><?= format_currency($totals['commission']) ?></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                <div class="row pt-5 mt-4 text-center">
                    <div class="col-6">
                        <div class="border-top border-dark pt-1 small fw-semibold">
                            Prepared By (Computer Operator)
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="border-top border-dark pt-1 small fw-semibold">
                            Verified By (Sales Incharge)
                        </div>
                    </div>
                </div>

            </div>
        </div>

    </div>
</div>

<style>
@media print {
    @page { size: auto; margin: 8mm; }
    body { background-color: #fff !important; font-size: 11px !important; }
    .no-print, .dms-sidebar, .dms-topbar { display: none !important; }
    .content-wrapper { margin-left: 0 !important; padding: 0 !important; width: 100% !important; }
    .card { border: none !important; box-shadow: none !important; }
    .print-container { width: 100% !important; max-width: 100% !important; padding: 0 !important; }
    .table-responsive { overflow: visible !important; }
    .print-container table { font-size: 10px !important; width: 100% !important; }
    .print-container th, .print-container td { padding: 3px 4px !important; white-space: normal !important; }
}
</style>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
