<?php
/**
 * DMS - Distribution Management System
 * Profit & Loss Statement (Income Statement)
 */

if (!defined('DMS_RUNNING')) {
    define('DMS_RUNNING', true);
}
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';

require_login();
require_permission('reports_financial');

require_once INCLUDES_PATH . '/partner_functions.php';

$pageTitle = "Profit & Loss Statement";
$activeMenu = "reports";

$today = date('Y-m-d');
$firstOfMonth = date('Y-m-01');

$fromDate       = clean_input($_GET['from_date'] ?? $firstOfMonth);
$toDate         = clean_input($_GET['to_date'] ?? $today);
$supplierFilter = !empty($_GET['supplier_id']) ? (int)$_GET['supplier_id'] : 0;

$suppliers = db_fetch_all("SELECT id, supplier_name, company_name FROM suppliers WHERE is_deleted = 0 ORDER BY id ASC");

// Helper function to calculate net movement for an account during period
if (!function_exists('get_account_period_net')) {
    function get_account_period_net(int $accountId, string $from, string $to): float {
        $row = db_fetch_one("
            SELECT 
                COALESCE(SUM(jel.debit), 0) as d,
                COALESCE(SUM(jel.credit), 0) as c
            FROM journal_entry_lines jel
            JOIN journal_entries je ON jel.journal_entry_id = je.id
            WHERE jel.account_id = ? AND je.entry_date >= ? AND je.entry_date <= ? AND je.is_posted = 1
        ", [$accountId, $from, $to]);

        $d = (float)$row['d'];
        $c = (float)$row['c'];

        // Contra-revenue accounts (Discounts Allowed 4020, Returns & Allowances 4030) carry a normal debit balance
        if (in_array($accountId, [ACC_DISCOUNTS, ACC_RETURNS, 4020, 4030], true)) {
            return max(0.0, $d - $c);
        }

        $type = db_fetch_val("SELECT account_type FROM accounts WHERE id = ?", [$accountId]);
        if (in_array($type, ['asset', 'expense'], true)) {
            return $d - $c;
        } else {
            return $c - $d;
        }
    }
}

// Fetch dynamic company summaries for all active suppliers
$suppliersPnl = [];
$totalSupplierNetSales = 0.0;
$totalSupplierGrossSales = 0.0;
$totalSupplierDiscounts = 0.0;
$totalSupplierReturns = 0.0;
$totalSupplierCogs = 0.0;

foreach ($suppliers as $s) {
    $sId = (int)$s['id'];
    $linkedPartner = db_fetch_one("SELECT id FROM partners WHERE is_active = 1 AND supplier_id = ? LIMIT 1", [$sId]);
    $pIdToQuery = $linkedPartner ? (int)$linkedPartner['id'] : $sId;
    $pnl = get_partner_sales_profit_summary($pIdToQuery, $fromDate, $toDate);
    $pnl['supplier_name'] = $s['supplier_name'];
    $pnl['company_name']  = $s['company_name'];
    $suppliersPnl[$sId] = $pnl;
    $totalSupplierNetSales   += $pnl['net_sales'];
    $totalSupplierGrossSales += $pnl['gross_sales'];
    $totalSupplierDiscounts  += ($pnl['discount_amount'] ?? 0.0);
    $totalSupplierReturns    += $pnl['return_amount'];
    $totalSupplierCogs       += $pnl['cogs'];
}

// Backward compatibility:
$ujabPnl = $suppliersPnl[1] ?? get_partner_sales_profit_summary(1, $fromDate, $toDate);
$smsPnl  = $suppliersPnl[2] ?? get_partner_sales_profit_summary(2, $fromDate, $toDate);

// Base Operating Expenses from GL
$fuelExp   = get_account_period_net(6010, $fromDate, $toDate);
$salaryExp = get_account_period_net(6020, $fromDate, $toDate);
$rentExp   = get_account_period_net(6030, $fromDate, $toDate);
$maintExp  = get_account_period_net(6040, $fromDate, $toDate);
$officeExp = get_account_period_net(6050, $fromDate, $toDate);
$totalExpenses = $fuelExp + $salaryExp + $rentExp + $maintExp + $officeExp;

if ($supplierFilter > 0 && isset($suppliersPnl[$supplierFilter])) {
    $curPnl = $suppliersPnl[$supplierFilter];
    $grossSales  = $curPnl['gross_sales'];
    $discounts   = $curPnl['discount_amount'] ?? 0.0;
    $returns     = $curPnl['return_amount'];
    $netSales    = $curPnl['net_sales'];
    $cogs        = $curPnl['cogs'];
    $grossProfit = $curPnl['gross_profit'];
    $grossMargin = $curPnl['profit_margin'];

    $expShareRatio = $totalSupplierNetSales > 0 ? ($curPnl['net_sales'] / $totalSupplierNetSales) : (1.0 / max(1, count($suppliers)));
    $fuelExp   = round($fuelExp * $expShareRatio, 2);
    $salaryExp = round($salaryExp * $expShareRatio, 2);
    $rentExp   = round($rentExp * $expShareRatio, 2);
    $maintExp  = round($maintExp * $expShareRatio, 2);
    $officeExp = round($officeExp * $expShareRatio, 2);
    $totalExpenses = $fuelExp + $salaryExp + $rentExp + $maintExp + $officeExp;
    $netProfit = $grossProfit - $totalExpenses;
    $netMargin = $netSales > 0 ? round(($netProfit / $netSales) * 100, 1) : 0;
} else {
    // 1. Combined Revenues from GL & Invoice Operational Summaries
    $grossSales  = get_account_period_net(ACC_SALES, $fromDate, $toDate);
    $discounts   = get_account_period_net(ACC_DISCOUNTS, $fromDate, $toDate);
    $returns     = get_account_period_net(ACC_RETURNS, $fromDate, $toDate);

    if ($grossSales <= 0 && $totalSupplierGrossSales > 0) {
        $grossSales = $totalSupplierGrossSales;
    }
    if ($discounts <= 0 && $totalSupplierDiscounts > 0) {
        $discounts = $totalSupplierDiscounts;
    }
    if ($returns <= 0 && $totalSupplierReturns > 0) {
        $returns = $totalSupplierReturns;
    }

    $netSales = max(0.0, $grossSales - $discounts - $returns);

    // 2. Cost of Goods Sold
    // Primary: Invoice COGS calculated from operational items (matching Roznamcha and Supplier breakdowns)
    $glCogs = get_account_period_net(ACC_COGS, $fromDate, $toDate);
    $operationalCogs = $totalSupplierCogs;
    if ($operationalCogs > 0) {
        $cogs = $operationalCogs;
    } else {
        $cogs = $glCogs;
    }

    $grossProfit = $netSales - $cogs;
    $grossMargin = $netSales > 0 ? round(($grossProfit / $netSales) * 100, 1) : 0;

    $netProfit = $grossProfit - $totalExpenses;
    $netMargin = $netSales > 0 ? round(($netProfit / $netSales) * 100, 1) : 0;
}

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
                    <i class="bi bi-currency-dollar me-2"></i>Profit & Loss Statement (Income Statement)
                </h4>
                <p class="text-muted small mb-0">Operational profitability, gross trade margin, and operating overhead breakdown.</p>
            </div>
            <div class="d-flex gap-2">
                <button type="button" class="btn btn-primary btn-sm" onclick="window.print()">
                    <i class="bi bi-printer me-1"></i> Print P&L (Ctrl+P)
                </button>
            </div>
        </div>

        <!-- Filter Bar -->
        <?php
        $activeSupName = '';
        if ($supplierFilter > 0) {
            foreach ($suppliers as $s) {
                if ((int)$s['id'] === $supplierFilter) {
                    $activeSupName = $s['supplier_name'];
                    break;
                }
            }
        }
        ?>
        <div class="card border-0 shadow-sm mb-4 no-print">
            <div class="card-body py-3">
                <!-- Quick Company Switcher Pills -->
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 pb-3 mb-3 border-bottom">
                    <div class="d-flex align-items-center gap-2">
                        <span class="text-muted small fw-bold"><i class="bi bi-buildings me-1"></i>کمپنی سوئچر:</span>
                        <div class="btn-group btn-group-sm" role="group">
                            <a href="profit_loss.php?from_date=<?= urlencode($fromDate) ?>&to_date=<?= urlencode($toDate) ?>&supplier_id=0" 
                               class="btn <?= $supplierFilter === 0 ? 'btn-primary fw-bold' : 'btn-outline-secondary' ?>">
                                <i class="bi bi-collection me-1"></i> تمام کمپنیاں اکٹھا (Combined)
                            </a>
                            <?php 
                            $palette = ['success', 'info', 'warning', 'dark', 'secondary', 'primary'];
                            foreach ($suppliers as $sIdx => $s): 
                                $btnColor = $palette[$sIdx % count($palette)];
                                $isBtnActive = ($supplierFilter === (int)$s['id']);
                            ?>
                                <a href="profit_loss.php?from_date=<?= urlencode($fromDate) ?>&to_date=<?= urlencode($toDate) ?>&supplier_id=<?= $s['id'] ?>" 
                                   class="btn <?= $isBtnActive ? "btn-{$btnColor} text-white fw-bold" : 'btn-outline-secondary' ?>">
                                    <i class="bi bi-box-seam me-1"></i> <?= htmlspecialchars($s['supplier_name']) ?>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php if ($supplierFilter > 0): ?>
                        <span class="badge bg-warning text-dark px-3 py-2 border fs-7">
                            <i class="bi bi-funnel-fill me-1"></i> فلٹر چالو ہے: <strong><?= htmlspecialchars($activeSupName ?: "Company #{$supplierFilter}") ?></strong>
                        </span>
                    <?php endif; ?>
                </div>

                <form method="GET" action="profit_loss.php" class="row g-2 align-items-end">
                    <div class="col-md-3 col-sm-6">
                        <label class="form-label small text-muted mb-1">Company / Supplier (کمپنی)</label>
                        <select name="supplier_id" class="form-select form-select-sm">
                            <option value="0">-- All Companies (تمام کمپنیاں اکٹھا) --</option>
                            <?php foreach ($suppliers as $s): ?>
                                <option value="<?= $s['id'] ?>" <?= $supplierFilter === (int)$s['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($s['supplier_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3 col-sm-6">
                        <label class="form-label small text-muted mb-1">From Date</label>
                        <input type="date" name="from_date" class="form-control form-control-sm" value="<?= htmlspecialchars($fromDate) ?>">
                    </div>
                    <div class="col-md-3 col-sm-6">
                        <label class="form-label small text-muted mb-1">To Date</label>
                        <input type="date" name="to_date" class="form-control form-control-sm" value="<?= htmlspecialchars($toDate) ?>">
                    </div>
                    <div class="col-md-3 col-sm-6 d-flex gap-2">
                        <button type="submit" class="btn btn-primary btn-sm w-100">
                            <i class="bi bi-calculator"></i> Calculate
                        </button>
                        <a href="profit_loss.php" class="btn btn-outline-secondary btn-sm" title="Reset">
                            <i class="bi bi-arrow-counterclockwise"></i>
                        </a>
                    </div>
                </form>
            </div>
        </div>

        <!-- Comparative Company Gross Margins Cards -->
        <?php 
        $cardPalette = ['success', 'info', 'warning', 'dark', 'secondary', 'primary'];
        $numCards = count($suppliersPnl) + 1;
        $cardColClass = ($numCards <= 3) ? 'col-md-4' : 'col-md-3 col-sm-6';
        ?>
        <div class="row g-3 mb-4 no-print">
            <?php foreach ($suppliersPnl as $sId => $sp): 
                $cardIdx = array_search($sId, array_keys($suppliersPnl));
                $cTheme = $cardPalette[$cardIdx % count($cardPalette)];
            ?>
                <div class="<?= $cardColClass ?>">
                    <div class="card border-0 shadow-sm border-start border-4 border-<?= $cTheme ?> bg-white h-100">
                        <div class="card-body p-3">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="badge bg-<?= $cTheme ?>-subtle text-<?= $cTheme ?> border border-<?= $cTheme ?>-subtle fw-bold"><?= htmlspecialchars($sp['supplier_name']) ?></span>
                                <span class="badge bg-light text-dark border">Margin: <?= $sp['profit_margin'] ?>%</span>
                            </div>
                            <div class="row g-1 text-center">
                                <div class="col-4 border-end">
                                    <div class="text-muted small">Net Sales</div>
                                    <div class="fw-bold fs-7 text-dark"><?= format_currency($sp['net_sales']) ?></div>
                                </div>
                                <div class="col-4 border-end">
                                    <div class="text-muted small">COGS</div>
                                    <div class="fw-bold fs-7 text-muted"><?= format_currency($sp['cogs']) ?></div>
                                </div>
                                <div class="col-4">
                                    <div class="text-muted small">Gross Profit</div>
                                    <div class="fw-bold fs-7 <?= $sp['gross_profit'] >= 0 ? 'text-' . $cTheme : 'text-danger' ?>"><?= format_currency($sp['gross_profit']) ?></div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>

            <div class="<?= $cardColClass ?>">
                <div class="card border-0 shadow-sm border-start border-4 border-primary bg-white h-100">
                    <div class="card-body p-3">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="badge bg-primary text-white fw-bold">Combined Operations</span>
                            <span class="badge bg-light text-dark border">Net Margin: <?= $netMargin ?>%</span>
                        </div>
                        <div class="row g-1 text-center">
                            <div class="col-4 border-end">
                                <div class="text-muted small">Combined Sales</div>
                                <div class="fw-bold fs-7 text-navy"><?= format_currency($netSales) ?></div>
                            </div>
                            <div class="col-4 border-end">
                                <div class="text-muted small">Gross Profit</div>
                                <div class="fw-bold fs-7 <?= $grossProfit >= 0 ? 'text-success' : 'text-danger' ?>"><?= format_currency($grossProfit) ?></div>
                            </div>
                            <div class="col-4">
                                <div class="text-muted small">Net Profit</div>
                                <div class="fw-bold fs-7 <?= $netProfit >= 0 ? 'text-success' : 'text-danger' ?>"><?= format_currency($netProfit) ?></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Summary Metric Cards -->
        <div class="row g-3 mb-4 no-print">
            <div class="col-md-3 col-sm-6">
                <div class="card border-0 shadow-sm bg-white p-3 h-100 border-start border-4 border-primary">
                    <div class="text-muted small fw-semibold text-uppercase">
                        <?= $supplierFilter > 0 ? htmlspecialchars($activeSupName) . ' Net Sales' : 'Net Sales Revenue' ?>
                    </div>
                    <div class="h5 fw-bold text-navy mt-1 mb-0"><?= format_currency($netSales) ?></div>
                </div>
            </div>
            <div class="col-md-3 col-sm-6">
                <div class="card border-0 shadow-sm bg-white p-3 h-100 border-start border-4 <?= $grossProfit >= 0 ? 'border-success' : 'border-danger' ?>">
                    <div class="text-muted small fw-semibold text-uppercase">Gross <?= $grossProfit >= 0 ? 'Profit' : 'Loss' ?></div>
                    <div class="h5 fw-bold <?= $grossProfit >= 0 ? 'text-success' : 'text-danger' ?> mt-1 mb-0"><?= format_currency($grossProfit) ?></div>
                    <div class="small text-muted mt-1">Margin: <?= $grossMargin ?>%</div>
                </div>
            </div>
            <div class="col-md-3 col-sm-6">
                <div class="card border-0 shadow-sm bg-white p-3 h-100 border-start border-4 border-warning">
                    <div class="text-muted small fw-semibold text-uppercase">
                        <?= $supplierFilter > 0 ? 'Allocated Overhead' : 'Total Operating Costs' ?>
                    </div>
                    <div class="h5 fw-bold text-warning-emphasis mt-1 mb-0"><?= format_currency($totalExpenses) ?></div>
                </div>
            </div>
            <div class="col-md-3 col-sm-6">
                <div class="card border-0 shadow-sm bg-white p-3 h-100 border-start border-4 <?= $netProfit >= 0 ? 'border-success' : 'border-danger' ?>">
                    <div class="text-muted small fw-semibold text-uppercase">Net Operating Income</div>
                    <div class="h5 fw-bold <?= $netProfit >= 0 ? 'text-success' : 'text-danger' ?> mt-1 mb-0"><?= format_currency($netProfit) ?></div>
                    <div class="small text-muted mt-1">Net Margin: <?= $netMargin ?>%</div>
                </div>
            </div>
        </div>

        <!-- Printable Financial Statement -->
        <div class="row justify-content-center">
            <div class="col-lg-9 col-md-11">
                <div class="card border shadow-sm print-container bg-white p-4">
                    
                    <div class="text-center border-bottom pb-3 mb-3">
                        <h4 class="fw-bold mb-0 text-uppercase tracking-wider"><?= CLIENT_NAME ?></h4>
                        <div class="text-muted small">Wholesale & FMCG Distribution • Gujranwala</div>
                        <div class="mt-2">
                            <span class="badge bg-success text-white px-3 py-1 fs-6 text-uppercase">
                                STATEMENT OF PROFIT & LOSS <?= $supplierFilter > 0 ? ('- ' . strtoupper(htmlspecialchars($activeSupName))) : '(COMBINED OPERATIONS)' ?>
                            </span>
                        </div>
                        <div class="small text-muted mt-1">
                            For the Period: <strong><?= format_date($fromDate) ?></strong> to <strong><?= format_date($toDate) ?></strong>
                            <?php if ($supplierFilter > 0): ?>
                                | Filter: <strong><?= htmlspecialchars($activeSupName) ?></strong>
                            <?php endif; ?>
                        </div>
                    </div>

                    <table class="table table-sm table-bordered align-middle mb-4">
                        <thead class="table-light">
                            <tr>
                                <th>Account Particulars</th>
                                <th style="width: 160px;" class="text-end">Sub-Total (Rs.)</th>
                                <th style="width: 180px;" class="text-end">Amount (Rs.)</th>
                            </tr>
                        </thead>
                        <tbody>
                            
                            <!-- 1. Revenue Section -->
                            <tr class="table-light fw-bold">
                                <td colspan="3"><i class="bi bi-graph-up me-1 text-primary"></i> 1. OPERATING REVENUE</td>
                            </tr>
                            <tr>
                                <td class="ps-4">Gross Sales Revenue (4010)</td>
                                <td class="text-end"><?= format_currency($grossSales) ?></td>
                                <td></td>
                            </tr>
                            <tr>
                                <td class="ps-4 text-muted">Less: Sales Discounts Allowed (4020)</td>
                                <td class="text-end text-danger">(<?= format_currency($discounts) ?>)</td>
                                <td></td>
                            </tr>
                            <tr>
                                <td class="ps-4 text-muted">Less: Sales Returns & Allowances (4030)</td>
                                <td class="text-end text-danger">(<?= format_currency($returns) ?>)</td>
                                <td></td>
                            </tr>
                            <tr class="fw-bold bg-light">
                                <td class="ps-3 text-navy">NET SALES REVENUE:</td>
                                <td></td>
                                <td class="text-end text-navy fs-6"><?= format_currency($netSales) ?></td>
                            </tr>

                            <!-- 2. Cost of Sales -->
                            <tr class="table-light fw-bold">
                                <td colspan="3"><i class="bi bi-boxes me-1 text-secondary"></i> 2. COST OF GOODS SOLD</td>
                            </tr>
                            <tr>
                                <td class="ps-4">Cost of Goods Sold (COGS - 5010)</td>
                                <td class="text-end text-muted">(<?= format_currency($cogs) ?>)</td>
                                <td></td>
                            </tr>
                            <tr class="fw-bold" style="background-color: <?= $grossProfit >= 0 ? '#e8f5e9' : '#f8d7da' ?>;">
                                <td class="ps-3 <?= $grossProfit >= 0 ? 'text-success' : 'text-danger' ?> fs-6">GROSS <?= $grossProfit >= 0 ? 'PROFIT' : 'LOSS' ?>:</td>
                                <td class="text-end text-muted small">Margin: <?= $grossMargin ?>%</td>
                                <td class="text-end <?= $grossProfit >= 0 ? 'text-success' : 'text-danger' ?> fs-5"><?= format_currency($grossProfit) ?></td>
                            </tr>

                            <!-- 3. Operating Expenses -->
                            <tr class="table-light fw-bold">
                                <td colspan="3"><i class="bi bi-wallet2 me-1 text-danger"></i> 3. OPERATING EXPENSES</td>
                            </tr>
                            <tr>
                                <td class="ps-4">Fuel & Van Transport (6010)</td>
                                <td class="text-end"><?= format_currency($fuelExp) ?></td>
                                <td></td>
                            </tr>
                            <tr>
                                <td class="ps-4">Staff Salaries & Daily Wages (6020)</td>
                                <td class="text-end"><?= format_currency($salaryExp) ?></td>
                                <td></td>
                            </tr>
                            <tr>
                                <td class="ps-4">Warehouse Rent & Utilities (6030)</td>
                                <td class="text-end"><?= format_currency($rentExp) ?></td>
                                <td></td>
                            </tr>
                            <tr>
                                <td class="ps-4">Vehicle Maintenance & Repairs (6040)</td>
                                <td class="text-end"><?= format_currency($maintExp) ?></td>
                                <td></td>
                            </tr>
                            <tr>
                                <td class="ps-4">General Office & Tea Expenses (6050)</td>
                                <td class="text-end"><?= format_currency($officeExp) ?></td>
                                <td></td>
                            </tr>
                            <tr class="fw-bold bg-light">
                                <td class="ps-3 text-danger">TOTAL OPERATING OVERHEAD:</td>
                                <td></td>
                                <td class="text-end text-danger fs-6">(<?= format_currency($totalExpenses) ?>)</td>
                            </tr>

                            <!-- 4. Net Profit -->
                            <tr class="fw-bold border-top-2" style="background-color: <?= $netProfit >= 0 ? '#d4edda' : '#f8d7da' ?>;">
                                <td class="ps-3 <?= $netProfit >= 0 ? 'text-success' : 'text-danger' ?> fs-5">
                                    NET OPERATING <?= $netProfit >= 0 ? 'PROFIT' : 'LOSS' ?>:
                                </td>
                                <td class="text-end text-muted small">Net Margin: <?= $netMargin ?>%</td>
                                <td class="text-end <?= $netProfit >= 0 ? 'text-success' : 'text-danger' ?> fs-4">
                                    <?= format_currency($netProfit) ?>
                                </td>
                            </tr>

                        </tbody>
                    </table>

                    <div class="row pt-5 mt-4 text-center">
                        <div class="col-4">
                            <div class="border-top border-dark pt-1 small fw-semibold">
                                Prepared By (Chief Accountant)
                            </div>
                        </div>
                        <div class="col-4">
                            <div class="border-top border-dark pt-1 small fw-semibold">
                                Audited By
                            </div>
                        </div>
                        <div class="col-4">
                            <div class="border-top border-dark pt-1 small fw-semibold">
                                Approved By (Proprietor)
                            </div>
                        </div>
                    </div>

                </div>
            </div>
        </div>

    </div>
</div>

<style>
@media print {
    body { background-color: #fff !important; }
    .no-print, .dms-sidebar, .dms-topbar { display: none !important; }
    .content-wrapper { margin-left: 0 !important; padding: 0 !important; width: 100% !important; }
    .card { border: none !important; box-shadow: none !important; }
    .print-container { width: 100% !important; max-width: 100% !important; padding: 0 !important; }
}
</style>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
