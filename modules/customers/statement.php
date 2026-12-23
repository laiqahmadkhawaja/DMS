<?php
/**
 * DMS - Customer Ledger Statement & Parties Credit Summary
 * Matches Image 6 (Parties Credit) and PRD Section 20
 */

require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/accounting_functions.php';
require_permission('customers_statement');

$customerId = (int)($_GET['id'] ?? 0);
$viewMode = clean_input($_GET['view'] ?? ($customerId > 0 ? 'single' : 'parties_credit'));

$scopedBookerId = get_scoped_booker_id();
$scopedBooker   = get_scoped_booker_record();

if ($customerId > 0 && !can_user_access_customer($customerId)) {
    set_flash_message('danger', 'Access denied: You can only view ledgers and balances for customers linked to your Order Booker account.');
    redirect(APP_URL . '/modules/customers/statement.php?view=parties_credit');
}

[$fromDate, $toDate] = resolve_customer_ledger_date_range(
    $customerId,
    $_GET['from_date'] ?? null,
    $_GET['to_date'] ?? null
);

$allCustParams = [];
$allCustWhere  = "c.is_deleted = 0" . apply_customer_booker_scope_sql('c', $allCustParams, $scopedBookerId);
$allCustomers = db_fetch_all("
    SELECT c.id, c.shop_name, c.customer_code, a.area_name, c.current_balance 
    FROM customers c 
    JOIN areas a ON a.id = c.area_id 
    WHERE {$allCustWhere}
    ORDER BY c.shop_name ASC
", $allCustParams);

// 1. PARTIES CREDIT VIEW (Matching Image 6)
if ($viewMode === 'parties_credit') {
    $areaFilter    = (int)($_GET['area_id'] ?? 0);
    $bookerFilter  = $scopedBookerId !== 0 ? ($scopedBookerId > 0 ? $scopedBookerId : 0) : (int)($_GET['booker_id'] ?? 0);
    $balanceFilter = clean_input($_GET['balance_type'] ?? 'all_balances');

    $sqlParties = "
        SELECT 
            c.id, c.customer_code, c.shop_name, c.owner_name, c.phone, c.address, c.current_balance,
            a.area_name, 
            b.booker_name
        FROM customers c
        JOIN areas a ON a.id = c.area_id
        LEFT JOIN bookers b ON b.id = c.booker_id
        WHERE c.is_deleted = 0
    ";
    $paramsParties = [];

    $sqlParties .= apply_customer_booker_scope_sql('c', $paramsParties, $scopedBookerId);

    if ($balanceFilter === 'debit_only') {
        $sqlParties .= " AND c.current_balance > 0";
    } elseif ($balanceFilter === 'credit_only') {
        $sqlParties .= " AND c.current_balance < 0";
    } elseif ($balanceFilter === 'all_customers') {
        // No balance constraint
    } else {
        // Default: all non-zero balances (both positive receivables and negative advance credits)
        $sqlParties .= " AND c.current_balance != 0";
    }

    if ($areaFilter > 0) {
        $sqlParties .= " AND c.area_id = ?";
        $paramsParties[] = $areaFilter;
    }
    if ($scopedBookerId === 0 && $bookerFilter > 0) {
        $sqlParties .= " AND c.booker_id = ?";
        $paramsParties[] = $bookerFilter;
    }

    $sqlParties .= " ORDER BY c.current_balance DESC, c.shop_name ASC";
    $creditParties = db_fetch_all($sqlParties, $paramsParties);

    $totalPartiesCredit = 0;
    $totalReceivables = 0;
    $totalAdvances = 0;
    foreach ($creditParties as $cp) {
        $bal = (float)$cp['current_balance'];
        $totalPartiesCredit += $bal;
        if ($bal > 0) {
            $totalReceivables += $bal;
        } else {
            $totalAdvances += abs($bal);
        }
    }

    $pageTitle = 'Parties Credit List — ' . APP_NAME;
    $activeMenu = 'cust_ledger';

    $areas = db_fetch_all("SELECT id, area_name FROM areas WHERE is_deleted = 0 AND is_active = 1 ORDER BY area_name ASC");
    $bookers = db_fetch_all("SELECT id, booker_name FROM bookers WHERE is_deleted = 0 AND is_active = 1 ORDER BY booker_name ASC");

    require_once INCLUDES_PATH . '/header.php';
    require_once INCLUDES_PATH . '/sidebar.php';
    require_once INCLUDES_PATH . '/topbar.php';
    ?>

    <div class="d-flex align-items-center justify-content-between mb-3 pb-2 border-bottom">
        <div>
            <h5 class="mb-0 fw-bold text-dark"><i class="bi bi-person-lines-fill me-2 text-primary"></i>Parties Credit (Market Debtors)</h5>
            <small class="text-muted">Master list of customer outstanding balances, credit terms, and shop addresses</small>
        </div>
        <div class="d-flex gap-2 no-print">
            <button type="button" class="btn btn-sm btn-danger" onclick="exportPartiesCreditPdf('download', this)" title="Download Parties Credit Report as PDF">
                <i class="bi bi-file-earmark-pdf me-1"></i> Download PDF
            </button>
            <button type="button" class="btn btn-sm btn-outline-danger" onclick="exportPartiesCreditPdf('share', this)" title="Share PDF via device share menu or download">
                <i class="bi bi-share me-1"></i> Share PDF
            </button>
            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="window.print()">
                <i class="bi bi-printer me-1"></i> Print List (F10)
            </button>
        </div>
    </div>
    <script>
    function exportPartiesCreditPdf(mode, btn) {
        const dtInput = document.querySelector('.dms-dt-search, #partiesCreditTable_filter input');
        const q = dtInput ? dtInput.value.trim() : '';
        const params = new URLSearchParams({
            mode: 'parties_credit',
            area_id: <?= json_encode((int)$areaFilter) ?>,
            booker_id: <?= json_encode((int)$bookerFilter) ?>,
            balance_type: <?= json_encode((string)$balanceFilter) ?>
        });
        if (q) params.set('q', q);
        window.dmsExportPdf({
            url: <?= json_encode(APP_URL . '/modules/customers/export_pdf.php') ?> + '?' + params.toString(),
            mode: mode,
            filename: 'Parties_Credit_Report.pdf',
            title: 'Parties Credit Report',
            btn: btn
        });
    }
    </script>

    <?php if ($scopedBookerId < 0): ?>
    <div class="alert alert-warning py-2 small mb-3 no-print">
        <i class="bi bi-exclamation-triangle-fill me-1"></i>
        Your account has the <strong>SRO / Order Booker</strong> role, but is not linked to any Order Booker profile yet. Contact your administrator in <strong>Users &amp; Roles</strong> to link your Order Booker record.
    </div>
    <?php endif; ?>

    <!-- Filter Bar -->
    <div class="card-dms p-2 mb-3 no-print">
        <form method="GET" action="<?= APP_URL ?>/modules/customers/statement.php" class="row g-2 align-items-center">
            <input type="hidden" name="view" value="parties_credit">
            <div class="col-md-3">
                <select name="area_id" class="form-select form-select-sm" onchange="this.form.submit()">
                    <option value="0">All Areas / Routes</option>
                    <?php foreach ($areas as $ar): ?>
                        <option value="<?= $ar['id'] ?>" <?= $ar['id'] == $areaFilter ? 'selected' : '' ?>>
                            <?= e($ar['area_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <?php if ($scopedBookerId !== 0): ?>
                    <input type="text" class="form-control form-control-sm bg-light fw-semibold" value="<?= $scopedBooker ? ('Booker: ' . e($scopedBooker['booker_name'])) : 'No Booker Linked' ?>" readonly title="Restricted to your linked Order Booker's customers">
                <?php else: ?>
                    <select name="booker_id" class="form-select form-select-sm" onchange="this.form.submit()">
                        <option value="0">All Bookers</option>
                        <?php foreach ($bookers as $bk): ?>
                            <option value="<?= $bk['id'] ?>" <?= $bk['id'] == $bookerFilter ? 'selected' : '' ?>>
                                <?= e($bk['booker_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
            </div>
            <div class="col-md-3">
                <select name="balance_type" class="form-select form-select-sm" onchange="this.form.submit()">
                    <option value="all_balances" <?= $balanceFilter === 'all_balances' ? 'selected' : '' ?>>All Outstanding (Non-Zero)</option>
                    <option value="debit_only" <?= $balanceFilter === 'debit_only' ? 'selected' : '' ?>>Market Debtors (Receivables &gt; 0)</option>
                    <option value="credit_only" <?= $balanceFilter === 'credit_only' ? 'selected' : '' ?>>Advances / In Credit (Balance &lt; 0)</option>
                    <option value="all_customers" <?= $balanceFilter === 'all_customers' ? 'selected' : '' ?>>All Customers (Incl. Zero)</option>
                </select>
            </div>
            <div class="col-md-1">
                <button type="submit" class="btn btn-sm btn-primary w-100">Filter</button>
            </div>
            <div class="col-md-2 text-end">
                <a href="<?= APP_URL ?>/modules/customers/statement.php?view=single" class="btn btn-sm btn-outline-primary">
                    Single Ledger Statement &rarr;
                </a>
            </div>
        </form>
    </div>

    <!-- Parties Credit Table (Sortable DataTable) -->
    <style>
        table.dms-datatable thead.parties-credit-thead th {
            background-color: #334155;
            color: #f8fafc;
        }
        table.dms-datatable thead.parties-credit-thead th.dms-dt-sortable:hover {
            background-color: #1e293b !important;
            color: #ffffff !important;
        }
        table.dms-datatable thead.parties-credit-thead th.dms-dt-sort-asc,
        table.dms-datatable thead.parties-credit-thead th.dms-dt-sort-desc {
            background-color: #0f172a !important;
            color: #93c5fd !important;
        }
        table.dms-datatable thead.parties-credit-thead th.dms-dt-sortable .dms-dt-sort-icon {
            color: #cbd5e1;
            opacity: 0.75;
        }
        table.dms-datatable thead.parties-credit-thead th.dms-dt-sort-asc .dms-dt-sort-icon,
        table.dms-datatable thead.parties-credit-thead th.dms-dt-sort-desc .dms-dt-sort-icon {
            color: #60a5fa;
            opacity: 1;
        }
        @media print {
            table.dms-datatable thead.parties-credit-thead th {
                background-color: #d1b80d !important;
                color: #000000 !important;
            }
            #partiesCreditTable tbody tr.parties-credit-row.dms-dt-hidden {
                display: table-row !important;
            }
        }
    </style>
    <div class="card-dms">
        <div class="card-dms-header" style="background-color: #3b82f6; color: #fff;">
            <span class="fs-6 fw-bold">Parties Credit Summary</span>
            <span>Total Parties: <?= count($creditParties) ?></span>
        </div>
        <div class="table-responsive">
            <table id="partiesCreditTable" class="table table-compact table-hover align-middle mb-0 dms-datatable">
                <thead class="parties-credit-thead">
                    <tr>
                        <th data-dt-type="text">Shop / Retailer</th>
                        <th data-dt-type="text">Booker</th>
                        <th data-dt-type="text">Area / Route</th>
                        <th data-dt-type="text">Address</th>
                        <th class="text-end" data-dt-type="number" style="width: 220px;">Amount (<?= DEFAULT_CURRENCY ?>)</th>
                        <th class="text-end no-print" data-orderable="false" style="width: 110px;">Statement</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($creditParties)): ?>
                        <tr>
                            <td colspan="6" class="text-center py-4 text-muted">
                                <i class="bi bi-check-circle fs-4 d-block text-success mb-1"></i>
                                No customer outstanding balances in this selection.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($creditParties as $party): 
                            $bal = (float)$party['current_balance'];
                            $bookerName = trim((string)($party['booker_name'] ?? ''));
                        ?>
                            <tr class="parties-credit-row">
                                <td class="fw-semibold text-dark" data-sort="<?= e(strtolower((string)$party['shop_name'])) ?>">
                                    <?= customer_ledger_link($party['id'], (string)$party['shop_name']) ?>
                                </td>
                                <td class="small text-muted" data-sort="<?= e(strtolower($bookerName)) ?>">
                                    <?= $bookerName !== '' ? e($bookerName) : '<span class="text-muted">—</span>' ?>
                                </td>
                                <td data-sort="<?= e(strtolower((string)$party['area_name'])) ?>">
                                    <span class="badge bg-light text-dark border"><?= e($party['area_name']) ?></span>
                                </td>
                                <td data-sort="<?= e(strtolower((string)$party['address'])) ?>"><?= e($party['address']) ?></td>
                                <td class="text-end fw-bold fs-6" data-sort="<?= $bal ?>">
                                    <?php if ($bal < 0): ?>
                                        <span class="badge bg-info-subtle text-primary border border-primary-subtle me-1" style="font-size: 0.72rem;">Advance / Cr</span>
                                        <span class="text-primary"><?= format_currency($bal, false) ?></span>
                                    <?php elseif ($bal > 0): ?>
                                        <span class="badge bg-danger-subtle text-danger border border-danger-subtle me-1" style="font-size: 0.72rem;">Receivable / Dr</span>
                                        <span class="text-danger"><?= format_currency($bal, false) ?></span>
                                    <?php else: ?>
                                        <span class="text-muted">0.00</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end no-print text-nowrap">
                                    <?php if (function_exists('is_whatsapp_feature_enabled') && is_whatsapp_feature_enabled()): ?>
                                    <button type="button" class="btn btn-xs btn-outline-success py-0 px-2 me-1" title="Send WhatsApp Statement via Open-WA" onclick="openWhatsAppDrawer({
                                        customerId: <?= $party['id'] ?>,
                                        phone: '<?= addslashes(htmlspecialchars($party['phone'] ?? '')) ?>',
                                        recipientName: '<?= addslashes(htmlspecialchars($party['shop_name'] ?? '')) ?>',
                                        title: 'WhatsApp Statement: <?= addslashes(htmlspecialchars($party['shop_name'])) ?>',
                                        contextNote: 'Balance: <?= format_currency($bal) ?>'
                                    })">
                                        <i class="bi bi-whatsapp"></i>
                                    </button>
                                    <?php endif; ?>
                                    <a href="<?= APP_URL ?>/modules/customers/statement.php?view=single&id=<?= $party['id'] ?>" class="btn btn-xs btn-outline-primary py-0 px-2">
                                        View Ledger
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
                <tfoot class="table-fmcg-total">
                    <tr style="font-size: 1rem;">
                        <th colspan="4" class="text-end">
                            Total Outstanding Balance:
                            <?php if ($totalAdvances > 0 && $totalReceivables > 0): ?>
                                <small class="text-muted fw-normal ms-2">(Receivables: <?= format_currency($totalReceivables) ?> | Advances: <?= format_currency($totalAdvances) ?>)</small>
                            <?php endif; ?>
                        </th>
                        <th class="text-end <?= $totalPartiesCredit < 0 ? 'text-primary' : 'text-dark' ?>">
                            <?= format_currency($totalPartiesCredit) ?>
                        </th>
                        <th class="no-print"></th>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>

    <?php
    require_once INCLUDES_PATH . '/footer.php';
    exit;
}

// 2. SINGLE CUSTOMER LEDGER STATEMENT VIEW
$selectedCust = null;
if ($customerId > 0) {
    $selectedCust = db_fetch_one("
        SELECT c.*, a.area_name, b.booker_name 
        FROM customers c 
        JOIN areas a ON a.id = c.area_id 
        LEFT JOIN bookers b ON b.id = c.booker_id 
        WHERE c.id = ?
    ", [$customerId]);
}

$ledgerEntries = [];
$ledgerInvoiceMap = [];
$openingBal = 0.0;

if ($selectedCust) {
    // Ensure customer balance is synced with audit first
    $currentAudited = recalculate_customer_balance($customerId);
    $selectedCust['current_balance'] = $currentAudited;

    $ledgerData = get_customer_ledger_statement($customerId, $fromDate, $toDate);
    $openingBal = $ledgerData['opening_balance'];
    $ledgerEntries = $ledgerData['entries'];
    $ledgerInvoiceMap = build_ledger_invoice_map($ledgerEntries);
}

$pageTitle = 'Customer Statement: ' . ($selectedCust['shop_name'] ?? '') . ' — ' . APP_NAME;
$activeMenu = 'cust_ledger';

require_once INCLUDES_PATH . '/header.php';
require_once INCLUDES_PATH . '/sidebar.php';
require_once INCLUDES_PATH . '/topbar.php';
?>

<div class="d-flex align-items-center justify-content-between mb-3 pb-2 border-bottom">
    <div>
        <h5 class="mb-0 fw-bold text-dark"><i class="bi bi-journal-text me-2 text-primary"></i>Customer Account Statement</h5>
        <small class="text-muted">Itemized debit and credit ledger statement with running balance</small>
    </div>
    <div class="d-flex gap-2 no-print">
        <a href="<?= APP_URL ?>/modules/customers/statement.php?view=parties_credit" class="btn btn-sm btn-outline-primary">
            &larr; Parties Credit Summary
        </a>
        <?php if ($selectedCust): ?>
            <button type="button" class="btn btn-sm btn-danger" onclick="exportSingleLedgerPdf('download', this)" title="Download Customer Statement PDF">
                <i class="bi bi-file-earmark-pdf me-1"></i> Download PDF
            </button>
            <button type="button" class="btn btn-sm btn-outline-danger" onclick="exportSingleLedgerPdf('share', this)" title="Share PDF Statement">
                <i class="bi bi-share me-1"></i> Share PDF
            </button>
            <?php if (function_exists('is_whatsapp_feature_enabled') && is_whatsapp_feature_enabled()): ?>
                <button type="button" class="btn btn-sm btn-success" title="Send WhatsApp Statement via Open-WA" onclick="openWhatsAppDrawer({
                    customerId: <?= $selectedCust['id'] ?>,
                    phone: '<?= addslashes(htmlspecialchars($selectedCust['phone'] ?? '')) ?>',
                    recipientName: '<?= addslashes(htmlspecialchars($selectedCust['shop_name'] ?? '')) ?>',
                    title: 'WhatsApp Statement: <?= addslashes(htmlspecialchars($selectedCust['shop_name'])) ?>',
                    contextNote: 'Balance: <?= format_currency((float)$selectedCust['current_balance']) ?>'
                })">
                    <i class="bi bi-whatsapp me-1"></i> WhatsApp Statement
                </button>
            <?php endif; ?>
            <script>
            function exportSingleLedgerPdf(mode, btn) {
                const params = new URLSearchParams({
                    mode: 'single',
                    id: <?= json_encode((int)$selectedCust['id']) ?>,
                    from_date: <?= json_encode((string)$fromDate) ?>,
                    to_date: <?= json_encode((string)$toDate) ?>
                });
                window.dmsExportPdf({
                    url: <?= json_encode(APP_URL . '/modules/customers/export_pdf.php') ?> + '?' + params.toString(),
                    mode: mode,
                    filename: 'Customer_Ledger_<?= (int)$selectedCust['id'] ?>.pdf',
                    title: <?= json_encode('Account Statement - ' . (string)$selectedCust['shop_name']) ?>,
                    btn: btn
                });
            }
            </script>
        <?php endif; ?>
        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="window.print()">
            <i class="bi bi-printer me-1"></i> Print Statement (F10)
        </button>
    </div>
</div>

<!-- Customer & Date Selector -->
<div class="card-dms p-2 mb-3 no-print">
    <form method="GET" action="<?= APP_URL ?>/modules/customers/statement.php" class="row g-2 align-items-center">
        <input type="hidden" name="view" value="single">
        <div class="col-md-5">
            <label class="form-label small fw-semibold mb-1">Select Customer / Shop</label>
            <select name="id" class="form-select form-select-sm searchable-customer" onchange="this.form.from_date.value=''; this.form.to_date.value=''; this.form.submit()">
                <option value="">-- Choose Retailer --</option>
                <?php foreach ($allCustomers as $ac): ?>
                    <option value="<?= $ac['id'] ?>" <?= $ac['id'] == $customerId ? 'selected' : '' ?>>
                        <?= e($ac['shop_name']) ?> (<?= e($ac['area_name']) ?>) — Bal: <?= format_currency($ac['current_balance']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label small fw-semibold mb-1">From Date</label>
            <input type="date" name="from_date" class="form-control form-control-sm" value="<?= e($fromDate) ?>">
        </div>
        <div class="col-md-3">
            <label class="form-label small fw-semibold mb-1">To Date</label>
            <input type="date" name="to_date" class="form-control form-control-sm" value="<?= e($toDate) ?>">
        </div>
        <div class="col-md-1 d-flex align-items-end">
            <button type="submit" class="btn btn-sm btn-primary w-100">Apply</button>
        </div>
    </form>
</div>

<?php if ($selectedCust): ?>
    <!-- Statement Header Details -->
    <div class="card-dms p-3 mb-3">
        <div class="row align-items-center">
            <div class="col-md-6">
                <h4 class="fw-bold mb-1 text-dark"><?= e($selectedCust['shop_name']) ?></h4>
                <div class="text-secondary small">
                    <i class="bi bi-geo-alt me-1"></i><?= e($selectedCust['address']) ?> (<?= e($selectedCust['area_name']) ?>)
                </div>
                <div class="text-secondary small">
                    <i class="bi bi-telephone me-1"></i><?= e($selectedCust['phone']) ?> | Code: <span class="font-monospace fw-semibold"><?= e($selectedCust['customer_code']) ?></span>
                </div>
            </div>
            <div class="col-md-6 text-md-end mt-2 mt-md-0">
                <div class="small text-muted">Current Ledger Balance:</div>
                <h3 class="fw-bold mb-0 <?= (float)$selectedCust['current_balance'] > 0 ? 'text-danger' : 'text-success' ?>">
                    <?= format_currency($selectedCust['current_balance']) ?>
                </h3>
                <small class="text-muted">Credit Limit: <?= format_currency($selectedCust['credit_limit']) ?></small>
            </div>
        </div>
    </div>

    <!-- Statement Table -->
    <div class="card-dms">
        <div class="card-dms-header">
            <span>Statement Period: <strong><?= format_date($fromDate) ?></strong> to <strong><?= format_date($toDate) ?></strong></span>
        </div>
        <div class="table-responsive">
            <table class="table table-compact mb-0">
                <thead class="table-fmcg-header">
                    <tr>
                        <th style="width: 100px;">Date</th>
                        <th style="width: 130px;">Voucher #</th>
                        <th>Transaction Description</th>
                        <th class="text-end" style="width: 130px;">Debit (Invoice)</th>
                        <th class="text-end" style="width: 130px;">Credit (Recovery)</th>
                        <th class="text-end" style="width: 140px;">Running Balance</th>
                    </tr>
                </thead>
                <tbody>
                    <!-- Opening Balance Row -->
                    <tr class="table-light">
                        <td><?= format_date($fromDate) ?></td>
                        <td><span class="badge bg-secondary-subtle text-dark border">OPENING</span></td>
                        <td><em>Opening balance brought forward</em></td>
                        <td class="text-end">-</td>
                        <td class="text-end">-</td>
                        <td class="text-end fw-bold"><?= format_currency($openingBal) ?></td>
                    </tr>

                    <?php
                    $runningBal = $openingBal;
                    $periodDebit = 0;
                    $periodCredit = 0;

                    if (empty($ledgerEntries)):
                    ?>
                        <tr>
                            <td colspan="6" class="text-center py-4 text-muted">
                                No ledger transactions recorded in this period.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($ledgerEntries as $entry): 
                            $debit  = (float)$entry['debit'];
                            $credit = (float)$entry['credit'];
                            $runningBal += ($debit - $credit);
                            $periodDebit += $debit;
                            $periodCredit += $credit;
                        ?>
                            <tr>
                                <td><?= format_date($entry['entry_date']) ?></td>
                                <td><?= format_ledger_voucher_badge($entry) ?></td>
                                <td><?= format_ledger_description($entry, $ledgerInvoiceMap) ?></td>
                                <td class="text-end text-danger fw-semibold"><?= $debit > 0 ? format_currency($debit) : '-' ?></td>
                                <td class="text-end text-success fw-semibold"><?= $credit > 0 ? format_currency($credit) : '-' ?></td>
                                <td class="text-end fw-bold <?= $runningBal > 0 ? 'text-danger' : 'text-success' ?>">
                                    <?= format_currency($runningBal) ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
                <tfoot class="table-fmcg-total">
                    <tr>
                        <th colspan="3" class="text-end">Period Totals:</th>
                        <th class="text-end"><?= format_currency($periodDebit) ?></th>
                        <th class="text-end"><?= format_currency($periodCredit) ?></th>
                        <th class="text-end"><?= format_currency($runningBal) ?></th>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>
<?php else: ?>
    <div class="alert alert-info py-4 text-center">
        <i class="bi bi-person-bounding-box fs-3 d-block mb-2"></i>
        Please select a customer from the dropdown above to display their account ledger statement.
    </div>
<?php endif; ?>

<?php
require_once INCLUDES_PATH . '/footer.php';
?>
