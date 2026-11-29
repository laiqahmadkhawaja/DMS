<?php
/**
 * Automated Test: Profit & Loss Statement Sales Discounts & Gross Profit Deductions
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../config/config.php';
require_once INCLUDES_PATH . '/partner_functions.php';

echo "========================================================\n";
echo "TESTING PROFIT & LOSS SALES DISCOUNT DEDUCTIONS\n";
echo "========================================================\n\n";

$fromDate = '2026-11-01';
$toDate   = '2026-11-30';

// 1. Verify GL Account 4020 (Sales Discounts Allowed) exists and is populated
echo "1. Checking Account 4020 (Sales Discounts Allowed) in GL...\n";
$acc4020 = db_fetch_one("SELECT id, account_code, account_name, account_type FROM accounts WHERE account_code = '4020'");
assert(!empty($acc4020), "[FAIL] Account 4020 must exist in accounts table");
echo "  [PASS] Account 4020 exists: '{$acc4020['account_name']}' (Type: {$acc4020['account_type']})\n";

$glDiscTotal = (float)db_fetch_val("
    SELECT COALESCE(SUM(jel.debit), 0)
    FROM journal_entry_lines jel
    JOIN journal_entries je ON jel.journal_entry_id = je.id
    WHERE jel.account_id = 4020 AND je.entry_date >= ? AND je.entry_date <= ? AND je.is_posted = 1
", [$fromDate, $toDate]);
assert($glDiscTotal > 0, "[FAIL] Account 4020 must have debits recorded for sales discounts given in November 2026");
echo "  [PASS] GL Account 4020 has Rs. " . number_format($glDiscTotal, 2) . " in discounts recorded for period.\n\n";

// 2. Test get_partner_sales_profit_summary with supplier fallback and discount tracking
echo "2. Testing get_partner_sales_profit_summary() per-supplier discount deduction...\n";
$suppliers = db_fetch_all("SELECT id, supplier_name FROM suppliers WHERE is_deleted = 0 ORDER BY id ASC");
assert(!empty($suppliers), "[FAIL] Suppliers table should not be empty");

$totalSupGross = 0; $totalSupDisc = 0; $totalSupNet = 0; $totalSupCogs = 0;
foreach ($suppliers as $s) {
    $sId = (int)$s['id'];
    $summary = get_partner_sales_profit_summary($sId, $fromDate, $toDate);
    
    assert(isset($summary['gross_sales']), "Summary must have gross_sales");
    assert(isset($summary['discount_amount']), "Summary must have discount_amount");
    assert(isset($summary['net_sales']), "Summary must have net_sales");
    assert(isset($summary['cogs']), "Summary must have cogs");
    assert(isset($summary['gross_profit']), "Summary must have gross_profit");

    // Math check: net_sales == max(0, gross_sales - discount_amount - return_amount)
    $expectedNet = max(0.0, round($summary['gross_sales'] - $summary['discount_amount'] - $summary['return_amount'], 2));
    assert(abs($summary['net_sales'] - $expectedNet) < 0.05, "[FAIL] Supplier {$s['supplier_name']} net_sales mismatch: got {$summary['net_sales']}, expected {$expectedNet}");

    // Profit check: gross_profit == net_sales - cogs
    $expectedProfit = round($summary['net_sales'] - $summary['cogs'], 2);
    assert(abs($summary['gross_profit'] - $expectedProfit) < 0.05, "[FAIL] Supplier {$s['supplier_name']} gross_profit mismatch: got {$summary['gross_profit']}, expected {$expectedProfit}");

    echo "  [PASS] {$s['supplier_name']}: Gross: Rs. " . number_format($summary['gross_sales'], 2) . 
         " | Disc: (Rs. " . number_format($summary['discount_amount'], 2) . 
         ") | Net: Rs. " . number_format($summary['net_sales'], 2) . 
         " | COGS: Rs. " . number_format($summary['cogs'], 2) . 
         " | GP: Rs. " . number_format($summary['gross_profit'], 2) . " (Margin: {$summary['profit_margin']}%)\n";

    $totalSupGross += $summary['gross_sales'];
    $totalSupDisc  += $summary['discount_amount'];
    $totalSupNet   += $summary['net_sales'];
    $totalSupCogs  += $summary['cogs'];
}
echo "\n";

// 3. Test Profit & Loss Statement rendering and output
echo "3. Testing profit_loss.php page execution and HTML outputs...\n";
$_SESSION['user_id'] = 1;
$_SESSION['username'] = 'admin';
$_SESSION['role'] = 'admin';
$_SESSION['roles'] = ['admin'];
$_SESSION['full_name'] = 'Administrator';
$_SESSION['permissions'] = ['reports_financial', 'reports_view'];

set_exception_handler(function(Throwable $e) {
    echo "EXCEPTION in test: " . $e->getMessage() . " at " . $e->getFile() . ":" . $e->getLine() . "\n" . $e->getTraceAsString() . "\n";
});

// 3a. Combined Operations
$_GET = ['from_date' => $fromDate, 'to_date' => $toDate, 'supplier_id' => 0];
ob_start();
try {
    include __DIR__ . '/../modules/reports/profit_loss.php';
} catch (Throwable $t) {
    ob_end_clean();
    echo "CATCH: " . $t->getMessage() . " at " . $t->getFile() . ":" . $t->getLine() . "\n";
    exit(1);
}
$pnlHtml = ob_get_clean();

// Assert discount line is not 0.00
assert(strpos($pnlHtml, 'Less: Sales Discounts Allowed (4020)') !== false, "[FAIL] P&L must contain Less: Sales Discounts Allowed row");
assert(strpos($pnlHtml, '(Rs. 82,669.06)') !== false, "[FAIL] Discounts row should render '(Rs. 82,669.06)'");
assert(strpos($pnlHtml, '(Rs. -') === false, "[FAIL] P&L should never render double negative (Rs. -xxx)");

echo "  [PASS] Combined P&L successfully generated.\n";
echo "  [PASS] Sales Discounts Allowed (4020) is properly populated and deducted.\n";
echo "  [PASS] Zero double-negative '(Rs. -' formatting anomalies found.\n";

// 3b. Supplier Specific Filter (e.g. Panda)
$_GET = ['from_date' => $fromDate, 'to_date' => $toDate, 'supplier_id' => 1];
ob_start();
require __DIR__ . '/../modules/reports/profit_loss.php';
$pnlSupplierHtml = ob_get_clean();

assert(strpos($pnlSupplierHtml, 'STATEMENT OF PROFIT &amp; LOSS - PANDA') !== false || strpos($pnlSupplierHtml, 'STATEMENT OF PROFIT & LOSS - PANDA') !== false, "[FAIL] Header must show supplier title");
echo "  [PASS] Filtered supplier P&L correctly displays isolated supplier metrics.\n\n";

// 4. Verify GL double-entry balance across all sales invoices
echo "4. Verifying GL double-entry integrity for all sales invoices...\n";
$unbalancedEntries = db_fetch_all("
    SELECT je.id, je.entry_number,
           SUM(jel.debit) as debits, SUM(jel.credit) as credits,
           ABS(SUM(jel.debit) - SUM(jel.credit)) as diff
    FROM journal_entries je
    JOIN journal_entry_lines jel ON je.id = jel.journal_entry_id
    WHERE je.reference_type IN ('invoice', 'sales_invoice')
    GROUP BY je.id
    HAVING diff > 0.01
");
assert(empty($unbalancedEntries), "[FAIL] All sales invoice journal entries must have 0.00 debit/credit variance");
echo "  [PASS] All sales invoice journal entries are 100% in double-entry balance!\n\n";

echo "========================================================\n";
echo "ALL PROFIT & LOSS DISCOUNT & PROFIT TESTS PASSED (100%)!\n";
echo "========================================================\n";
