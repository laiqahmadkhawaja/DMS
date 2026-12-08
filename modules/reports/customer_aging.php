<?php
/**
 * DMS - Distribution Management System
 * Customer Receivables Aging & Parties Credit Analysis
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';

require_login();
require_permission('customers_statement');

$pageTitle = "Customer Aging & Parties Credit";
$activeMenu = "rpt_daily";

$areaId         = !empty($_GET['area_id']) ? (int)$_GET['area_id'] : null;
$bookerId       = !empty($_GET['booker_id']) ? (int)$_GET['booker_id'] : null;
$supplierFilter = !empty($_GET['supplier_id']) ? (int)$_GET['supplier_id'] : 0;
$minBal         = isset($_GET['min_balance']) ? (float)$_GET['min_balance'] : 1.0; // Default to customers with balance > 0

$suppliers = db_fetch_all("SELECT id, supplier_name, company_name FROM suppliers WHERE is_deleted = 0 ORDER BY id ASC");

// Fetch open invoices with remaining credit partitioned by supplier in a single fast query
$openInvoicesRaw = db_fetch_all("
    SELECT 
        si.id,
        si.customer_id,
        si.invoice_date,
        (si.net_amount - si.paid_amount - si.return_amount) as total_outstanding,
        p.supplier_id,
        COALESCE(SUM((sii.line_total / NULLIF(si.gross_amount, 0)) * (si.net_amount - si.paid_amount - si.return_amount)), 0) as supplier_credit
    FROM sales_invoices si
    JOIN sales_invoice_items sii ON si.id = sii.invoice_id
    JOIN products p ON sii.product_id = p.id
    WHERE si.status != 'cancelled' AND (si.net_amount - si.paid_amount - si.return_amount) > 0.01
    GROUP BY si.id, si.customer_id, si.invoice_date, si.net_amount, si.paid_amount, si.return_amount, p.supplier_id
    ORDER BY si.invoice_date DESC
");

$customerInvoicesMap = [];
$customerSupplierTotals = [];

foreach ($openInvoicesRaw as $row) {
    $cid = (int)$row['customer_id'];
    $invId = (int)$row['id'];
    $supId = (int)$row['supplier_id'];
    $supCredit = (float)$row['supplier_credit'];
    
    if (!isset($customerInvoicesMap[$cid][$invId])) {
        $customerInvoicesMap[$cid][$invId] = [
            'id' => $invId,
            'customer_id' => $cid,
            'invoice_date' => $row['invoice_date'],
            'total_outstanding' => (float)$row['total_outstanding'],
            'supplier_credits' => []
        ];
    }
    $customerInvoicesMap[$cid][$invId]['supplier_credits'][$supId] = $supCredit;
    
    if (!isset($customerSupplierTotals[$cid])) {
        $customerSupplierTotals[$cid] = ['suppliers' => [], 'total' => 0.0];
    }
    if (!isset($customerSupplierTotals[$cid]['suppliers'][$supId])) {
        $customerSupplierTotals[$cid]['suppliers'][$supId] = 0.0;
    }
    $customerSupplierTotals[$cid]['suppliers'][$supId] += $supCredit;
}

foreach ($customerInvoicesMap as $cid => $invs) {
    foreach ($invs as $inv) {
        $customerSupplierTotals[$cid]['total'] += (float)$inv['total_outstanding'];
    }
}

// Fetch non-invoice customer receivable debits (e.g. manual_journal, opening JVs) so they age by entry_date
$nonInvoiceDebitsRaw = db_fetch_all("
    SELECT
        jel.party_id as customer_id,
        je.entry_date,
        jel.debit
    FROM journal_entry_lines jel
    JOIN journal_entries je ON je.id = jel.journal_entry_id
    WHERE jel.party_type = 'customer'
      AND jel.party_id IS NOT NULL
      AND jel.debit > 0.01
      AND je.is_posted = 1
      AND je.reference_type NOT IN ('sales_invoice', 'invoice', 'settlement')
    ORDER BY je.entry_date DESC, je.id DESC
");

$customerNonInvDebitsMap = [];
foreach ($nonInvoiceDebitsRaw as $nd) {
    $cid = (int)$nd['customer_id'];
    $customerNonInvDebitsMap[$cid][] = [
        'entry_date' => $nd['entry_date'],
        'debit'      => (float)$nd['debit']
    ];
}

$params = [];
$where = "c.is_deleted = 0";

if ($supplierFilter == 0) {
    $where .= " AND c.current_balance >= ?";
    $params[] = $minBal;
}

if ($areaId) {
    $where .= " AND c.area_id = ?";
    $params[] = $areaId;
}
if ($bookerId) {
    $where .= " AND c.booker_id = ?";
    $params[] = $bookerId;
}

// Fetch Customers with balances
$customersRaw = db_fetch_all("
    SELECT 
        c.id as customer_id,
        c.customer_code,
        c.shop_name,
        c.owner_name,
        c.phone,
        c.address,
        c.credit_limit,
        c.current_balance,
        a.area_name,
        b.booker_name
    FROM customers c
    LEFT JOIN areas a ON c.area_id = a.id
    LEFT JOIN bookers b ON c.booker_id = b.id
    WHERE {$where}
    ORDER BY c.current_balance DESC
", $params);

// Calculate Aging Buckets for each customer from unpaid/partial sales invoices
$today = date('Y-m-d');
$todayTs = strtotime($today);

$grandTotals = [
    'suppliers'     => [],
    'sms_total'     => 0.0,
    'ujab_total'    => 0.0,
    'current_15'    => 0.0,
    'days_16_30'    => 0.0,
    'days_31_60'    => 0.0,
    'days_60_plus'  => 0.0,
    'total_balance' => 0.0
];
foreach ($suppliers as $s) {
    $grandTotals['suppliers'][(int)$s['id']] = 0.0;
}

$customers = [];

foreach ($customersRaw as $c) {
    $cid = (int)$c['customer_id'];
    $c['supplier_balances'] = [];
    foreach ($suppliers as $s) {
        $sId = (int)$s['id'];
        $sBal = round($customerSupplierTotals[$cid]['suppliers'][$sId] ?? 0.0, 2);
        $c['supplier_balances'][$sId] = $sBal;
        $grandTotals['suppliers'][$sId] = ($grandTotals['suppliers'][$sId] ?? 0.0) + $sBal;
    }
    // Backward compatibility keys
    $c['sms_balance']  = $c['supplier_balances'][2] ?? 0.0;
    $c['ujab_balance'] = $c['supplier_balances'][1] ?? 0.0;

    // If filtering by specific company
    if ($supplierFilter > 0) {
        $activeBal = $c['supplier_balances'][$supplierFilter] ?? 0.0;
        if ($activeBal < $minBal) continue;
        $c['display_balance'] = $activeBal;
    } else {
        $c['display_balance'] = (float)$c['current_balance'];
    }

    $bal = (float)$c['display_balance'];
    $grandTotals['total_balance'] += $bal;
    $grandTotals['sms_total']     += $c['sms_balance'];
    $grandTotals['ujab_total']    += $c['ujab_balance'];

    $openInvoices = $customerInvoicesMap[$cid] ?? [];

    $c15 = 0.0;
    $c30 = 0.0;
    $c60 = 0.0;
    $cPlus = 0.0;
    $allocated = 0.0;

    foreach ($openInvoices as $inv) {
        $invTs = strtotime($inv['invoice_date']);
        $days = max(0, (int)floor(($todayTs - $invTs) / 86400));
        
        if ($supplierFilter > 0) {
            $amt = (float)($inv['supplier_credits'][$supplierFilter] ?? 0.0);
        } else {
            $amt = (float)$inv['total_outstanding'];
            $amt = min($amt, max(0.0, $bal - $allocated));
        }

        if ($amt <= 0.01) continue;

        if ($days <= 15) {
            $c15 += $amt;
        } elseif ($days <= 30) {
            $c30 += $amt;
        } elseif ($days <= 60) {
            $c60 += $amt;
        } else {
            $cPlus += $amt;
        }
        $allocated += $amt;
    }

    // Allocate any remaining balance (e.g. Manual Journal / Opening JV) by its entry_date before defaulting to 60+ days
    $remainder = round($bal - $allocated, 2);
    if ($remainder > 0.01) {
        $nonInvDebits = $customerNonInvDebitsMap[$cid] ?? [];
        foreach ($nonInvDebits as $nd) {
            if ($remainder <= 0.01) break;
            $take = min($remainder, (float)$nd['debit']);
            $days = max(0, (int)floor(($todayTs - strtotime($nd['entry_date'])) / 86400));
            if ($days <= 15) {
                $c15 += $take;
            } elseif ($days <= 30) {
                $c30 += $take;
            } elseif ($days <= 60) {
                $c60 += $take;
            } else {
                $cPlus += $take;
            }
            $remainder = round($remainder - $take, 2);
        }
        if ($remainder > 0.01) {
            $cPlus += $remainder;
        }
    }

    $c['b_15']   = max(0, $c15);
    $c['b_30']   = max(0, $c30);
    $c['b_60']   = max(0, $c60);
    $c['b_plus'] = max(0, $cPlus);

    $grandTotals['current_15']   += $c['b_15'];
    $grandTotals['days_16_30']   += $c['b_30'];
    $grandTotals['days_31_60']   += $c['b_60'];
    $grandTotals['days_60_plus'] += $c['b_plus'];

    $customers[] = $c;
}

$areas = db_fetch_all("SELECT id, area_name FROM areas WHERE is_deleted = 0 ORDER BY area_name ASC");
$bookers = db_fetch_all("SELECT id, booker_name FROM bookers WHERE is_deleted = 0 ORDER BY booker_name ASC");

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
                    <i class="bi bi-hourglass-split me-2"></i>Parties Credit & Aging Analysis
                </h4>
                <p class="text-muted small mb-0">Track customer receivables, overdue aging brackets, and pending credit balances.</p>
            </div>
            <div class="d-flex gap-2">
                <a href="../customers/statement.php" class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-person-lines-fill me-1"></i> Customer Statements
                </a>
                <a href="../excel/index.php" class="btn btn-outline-success btn-sm">
                    <i class="bi bi-file-earmark-excel me-1"></i> Export Excel
                </a>
                <button type="button" class="btn btn-primary btn-sm" onclick="window.print()">
                    <i class="bi bi-printer me-1"></i> Print Parties Credit (Ctrl+P)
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
                        <span class="text-muted small fw-bold"><i class="bi bi-buildings me-1"></i>Company Filter:</span>
                        <div class="btn-group btn-group-sm" role="group">
                            <a href="customer_aging.php?area_id=<?= $areaId ?>&booker_id=<?= $bookerId ?>&min_balance=<?= $minBal ?>&supplier_id=0" 
                               class="btn <?= $supplierFilter === 0 ? 'btn-primary fw-bold' : 'btn-outline-secondary' ?>">
                                <i class="bi bi-collection me-1"></i> All Companies (Combined)
                            </a>
                            <?php 
                            $palette = ['success', 'info', 'warning', 'dark', 'secondary', 'primary'];
                            foreach ($suppliers as $sIdx => $s): 
                                $btnColor = $palette[$sIdx % count($palette)];
                                $isBtnActive = ($supplierFilter === (int)$s['id']);
                            ?>
                                <a href="customer_aging.php?area_id=<?= $areaId ?>&booker_id=<?= $bookerId ?>&min_balance=<?= $minBal ?>&supplier_id=<?= $s['id'] ?>" 
                                   class="btn <?= $isBtnActive ? "btn-{$btnColor} text-white fw-bold" : 'btn-outline-secondary' ?>">
                                    <i class="bi bi-box-seam me-1"></i> <?= htmlspecialchars($s['supplier_name']) ?>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php if ($supplierFilter > 0): ?>
                        <span class="badge bg-warning text-dark px-3 py-2 border fs-7">
                            <i class="bi bi-funnel-fill me-1"></i> Showing outstanding credit for <strong><?= htmlspecialchars($activeSupName ?: "Company #{$supplierFilter}") ?></strong> only
                        </span>
                    <?php endif; ?>
                </div>

                <form method="GET" action="customer_aging.php" class="row g-2 align-items-end">
                    <div class="col-md-3 col-sm-6">
                        <label class="form-label small text-muted mb-1">Company / Supplier</label>
                        <select name="supplier_id" class="form-select form-select-sm">
                            <option value="0">-- All Companies (Combined) --</option>
                            <?php foreach ($suppliers as $s): ?>
                                <option value="<?= $s['id'] ?>" <?= $supplierFilter === (int)$s['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($s['supplier_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3 col-sm-6">
                        <label class="form-label small text-muted mb-1">Route / Area</label>
                        <select name="area_id" class="form-select form-select-sm">
                            <option value="">-- All Routes --</option>
                            <?php foreach ($areas as $a): ?>
                                <option value="<?= $a['id'] ?>" <?= $areaId === (int)$a['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($a['area_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2 col-sm-6">
                        <label class="form-label small text-muted mb-1">Order Booker</label>
                        <select name="booker_id" class="form-select form-select-sm">
                            <option value="">-- All Bookers --</option>
                            <?php foreach ($bookers as $b): ?>
                                <option value="<?= $b['id'] ?>" <?= $bookerId === (int)$b['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($b['booker_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2 col-sm-6">
                        <label class="form-label small text-muted mb-1">Minimum Balance (Rs.)</label>
                        <input type="number" step="1" name="min_balance" class="form-control form-control-sm" value="<?= htmlspecialchars($minBal) ?>">
                    </div>
                    <div class="col-md-2 col-sm-6 d-flex gap-2">
                        <button type="submit" class="btn btn-primary btn-sm w-100">
                            <i class="bi bi-funnel"></i> Filter
                        </button>
                        <a href="customer_aging.php" class="btn btn-outline-secondary btn-sm" title="Reset">
                            <i class="bi bi-arrow-counterclockwise"></i>
                        </a>
                    </div>
                </form>
            </div>
        </div>

        <!-- Metric Cards -->
        <div class="row g-3 mb-4 aging-kpi-row">
            <div class="col-md-3 col-sm-6">
                <div class="card border-0 shadow-sm bg-white p-3 h-100 border-start border-4 border-warning">
                    <div class="text-muted small fw-semibold text-uppercase">
                        <?= $supplierFilter > 0 ? htmlspecialchars($activeSupName) . ' Market Credit' : 'Total Market Credit' ?>
                    </div>
                    <div class="h5 fw-bold text-navy mt-1 mb-0"><?= format_currency($grandTotals['total_balance']) ?></div>
                    <div class="small text-muted mt-1"><?= count($customers) ?> parties with balances</div>
                </div>
            </div>
            <?php if ($supplierFilter === 0 && !empty($suppliers)): ?>
                <?php 
                $cardColors = ['info', 'success', 'primary', 'dark', 'secondary'];
                $displaySups = array_slice($suppliers, 0, 2);
                foreach ($displaySups as $cIdx => $s):
                    $cColor = $cardColors[$cIdx % count($cardColors)];
                    $sTotal = $grandTotals['suppliers'][(int)$s['id']] ?? 0.0;
                ?>
                    <div class="col-md-3 col-sm-6">
                        <div class="card border-0 shadow-sm bg-white p-3 h-100 border-start border-4 border-<?= $cColor ?>">
                            <div class="text-muted small fw-semibold text-uppercase"><?= htmlspecialchars($s['supplier_name']) ?> Share</div>
                            <div class="h5 fw-bold text-<?= $cColor ?> mt-1 mb-0"><?= format_currency($sTotal) ?></div>
                            <div class="small text-muted mt-1"><?= htmlspecialchars($s['company_name'] ?: $s['supplier_name']) ?></div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
            <div class="col-md-3 col-sm-6">
                <div class="card border-0 shadow-sm bg-white p-3 h-100 border-start border-4 border-danger">
                    <div class="text-muted small fw-semibold text-uppercase">Overdue (31+ Days Risk)</div>
                    <div class="h5 fw-bold text-danger mt-1 mb-0"><?= format_currency($grandTotals['days_31_60'] + $grandTotals['days_60_plus']) ?></div>
                    <div class="small text-muted mt-1">Aging risk recovery</div>
                </div>
            </div>
        </div>

        <!-- Printable Parties Credit Table -->
        <div class="card border shadow-sm print-container bg-white">
            <div class="card-body p-4">
                
                <div class="text-center border-bottom pb-3 mb-3">
                    <h4 class="fw-bold mb-0 text-uppercase tracking-wider"><?= CLIENT_NAME ?></h4>
                    <div class="text-muted small">Wholesale & FMCG Distribution • Gujranwala</div>
                    <div class="mt-2">
                        <span class="badge bg-secondary text-white px-3 py-1 fs-6 text-uppercase fw-bold">
                            Parties Credit & Aging Register <?= $supplierFilter > 0 ? ('- ' . htmlspecialchars($activeSupName)) : '(Combined / All Companies)' ?>
                        </span>
                    </div>
                    <div class="small text-muted mt-1">
                        Report Date: <strong><?= date('d-m-Y') ?></strong> | Filter: <strong><?= $supplierFilter > 0 ? htmlspecialchars($activeSupName . ' Only') : 'All Companies Combined' ?></strong>
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table table-bordered align-middle text-nowrap mb-0 aging-table">
                        <thead class="table-secondary border-dark text-dark fw-bold">
                            <tr>
                                <th style="width: 36px;" class="text-center">Sr.</th>
                                <th>Booker / Shop Name</th>
                                <th>Address / Route</th>
                                <?php if ($supplierFilter === 0): ?>
                                    <?php foreach ($suppliers as $s): ?>
                                        <th class="text-end bg-light text-dark num-col" style="width: 105px;"><?= htmlspecialchars($s['supplier_name']) ?> Udhar</th>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                                <th class="text-end num-col">0 - 15 Days</th>
                                <th class="text-end num-col">16 - 30 Days</th>
                                <th class="text-end num-col">31 - 60 Days</th>
                                <th class="text-end num-col">60+ Days</th>
                                <th class="text-end num-col" style="background-color: #e5b800; color: #000; width: 130px;">Total Udhar</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($customers)): ?>
                                <tr>
                                    <td colspan="<?= $supplierFilter === 0 ? (7 + count($suppliers)) : 7 ?>" class="text-center py-4 text-muted">No parties found with outstanding balances.</td>
                                </tr>
                            <?php else: ?>
                                <?php $sn = 1; foreach ($customers as $row): ?>
                                    <tr>
                                        <td class="text-center text-muted"><?= $sn++ ?></td>
                                        <td>
                                            <div class="fw-bold text-navy"><?= customer_ledger_link($row['customer_id'], (string)$row['shop_name']) ?></div>
                                            <div class="small text-muted"><?= htmlspecialchars($row['owner_name'] ?: $row['customer_code']) ?></div>
                                        </td>
                                        <td class="small text-muted">
                                            <?= htmlspecialchars($row['address'] ?: $row['area_name']) ?>
                                        </td>
                                        <?php if ($supplierFilter === 0): ?>
                                            <?php foreach ($suppliers as $s): 
                                                $sBal = $row['supplier_balances'][(int)$s['id']] ?? 0.0;
                                            ?>
                                                <td class="text-end fw-semibold small num-col">
                                                    <?= $sBal > 0 ? number_format($sBal, 0) : '—' ?>
                                                </td>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                        <td class="text-end text-muted small num-col">
                                            <?= $row['b_15'] > 0 ? number_format($row['b_15'], 0) : '—' ?>
                                        </td>
                                        <td class="text-end text-muted small num-col">
                                            <?= $row['b_30'] > 0 ? number_format($row['b_30'], 0) : '—' ?>
                                        </td>
                                        <td class="text-end text-muted small num-col">
                                            <?= $row['b_60'] > 0 ? number_format($row['b_60'], 0) : '—' ?>
                                        </td>
                                        <td class="text-end text-danger fw-semibold small num-col">
                                            <?= $row['b_plus'] > 0 ? number_format($row['b_plus'], 0) : '—' ?>
                                        </td>
                                        <td class="text-end fw-bold text-navy fs-6 num-col" style="background-color: #fff9e6;">
                                            <?= number_format($row['display_balance'], 0) ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                        <tfoot class="border-dark fw-bold">
                            <tr style="background-color: #d49a00; color: #000;">
                                <td colspan="3" class="text-center text-uppercase fs-6">Total Parties Credit:</td>
                                <?php if ($supplierFilter === 0): ?>
                                    <?php foreach ($suppliers as $s): ?>
                                        <td class="text-end num-col"><?= number_format($grandTotals['suppliers'][(int)$s['id']] ?? 0.0, 0) ?></td>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                                <td class="text-end num-col"><?= number_format($grandTotals['current_15'], 0) ?></td>
                                <td class="text-end num-col"><?= number_format($grandTotals['days_16_30'], 0) ?></td>
                                <td class="text-end num-col"><?= number_format($grandTotals['days_31_60'], 0) ?></td>
                                <td class="text-end text-danger num-col"><?= number_format($grandTotals['days_60_plus'], 0) ?></td>
                                <td class="text-end fs-5 num-col" style="background-color: #e5b800; color: #000;">
                                    <?= number_format($grandTotals['total_balance'], 0) ?>
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                <div class="row pt-5 mt-4 text-center">
                    <div class="col-6">
                        <div class="border-top border-dark pt-1 small fw-semibold">
                            Recovery Supervisor / Booker Signature
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="border-top border-dark pt-1 small fw-semibold">
                            Authorized Signature / Proprietor
                        </div>
                    </div>
                </div>

            </div>
        </div>

    </div>
</div>

<style>
@media print {
    /* Let the user freely switch between Portrait and Landscape in the browser Print dialog */
    @page {
        size: auto;
        margin: 5mm !important;
    }
    body { background-color: #fff !important; }
    .no-print, .dms-sidebar, .dms-topbar { display: none !important; }
    .content-wrapper { margin-left: 0 !important; padding: 0 !important; width: 100% !important; }
    .card { border: none !important; box-shadow: none !important; }
    .print-container { width: 100% !important; max-width: 100% !important; padding: 0 !important; }
    .aging-kpi-row { display: flex !important; flex-wrap: nowrap !important; margin-bottom: 8px !important; }
    .aging-kpi-row > div { flex: 1 1 0 !important; width: auto !important; max-width: 25% !important; padding: 0 4px !important; }
    .aging-kpi-row .card { padding: 6px 8px !important; border: 1px solid #ddd !important; }
    .table-responsive { overflow: visible !important; width: 100% !important; }
    .aging-table {
        width: 100% !important;
        table-layout: auto !important;
        font-size: 9px !important;
    }
    .aging-table th,
    .aging-table td {
        white-space: normal !important;
        word-break: break-word;
        padding: 2px 3px !important;
        font-size: 9px !important;
    }
    .aging-table th.num-col,
    .aging-table td.num-col {
        white-space: nowrap !important;
        width: 1% !important;
    }
    .aging-table .fs-5,
    .aging-table .fs-6 {
        font-size: 10px !important;
    }
}
</style>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
