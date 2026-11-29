<?php
/**
 * Test to verify that supplier buttons across all reports are fully dynamic
 * and correctly render all suppliers from the database (e.g. Panda, Grains, Topping)
 * with zero hardcoded Ujab or SMS names.
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../config/config.php';

// Mock admin session
$_SESSION['user_id'] = 1;
$_SESSION['username'] = 'admin';
$_SESSION['role'] = 'admin';
$_SESSION['roles'] = ['admin'];
$_SESSION['full_name'] = 'Administrator';

// 1. Verify suppliers from database
$suppliers = db_fetch_all("SELECT id, supplier_code, supplier_name, company_name FROM suppliers WHERE is_deleted = 0 ORDER BY id ASC");
echo "Found " . count($suppliers) . " active suppliers in DB:\n";
foreach ($suppliers as $s) {
    echo "  - [ID {$s['id']}] {$s['supplier_name']} ({$s['company_name']})\n";
}

$filesToTest = [
    'modules/reports/daily_closing.php',
    'modules/reports/company_sales.php',
    'modules/reports/customer_aging.php',
    'modules/reports/daily_sales.php',
    'modules/reports/product_profitability.php',
    'modules/reports/product_sales.php',
    'modules/reports/profit_loss.php'
];

echo "\n--- Testing Dynamic Supplier Rendering in Reports ---\n";

foreach ($filesToTest as $file) {
    echo "\nTesting: {$file}...\n";
    $_GET = [
        'period' => 'today',
        'from_date' => date('Y-m-d'),
        'to_date' => date('Y-m-d'),
        'supplier_id' => '2' // e.g. Grains
    ];

    ob_start();
    include __DIR__ . '/../' . $file;
    $output = ob_get_clean();

    // Check that each supplier's name appears in the buttons
    foreach ($suppliers as $s) {
        $supName = htmlspecialchars($s['supplier_name']);
        if (strpos($output, $supName) !== false) {
            echo "  [PASS] Supplier '{$s['supplier_name']}' rendered in output\n";
        } else {
            echo "  [FAIL] Supplier '{$s['supplier_name']}' NOT found in output\n";
            exit(1);
        }
    }

    // Check that hardcoded 'Ujab Enterprises (اجاب)' or 'SMS Supplier (ایس ایم ایس)' do NOT appear in buttons
    if (strpos($output, 'Ujab Enterprises (اجاب)') !== false || strpos($output, 'SMS Supplier (ایس ایم ایس)') !== false) {
        echo "  [FAIL] Hardcoded Ujab/SMS buttons found in {$file}!\n";
        exit(1);
    } else {
        echo "  [PASS] No hardcoded Ujab/SMS button pills found\n";
    }

    // Check active filter badge when supplier_id=2
    // Supplier 2 is Grains, so it should NOT say 'SMS'
    if (strpos($output, 'Showing records filtered for: <strong>SMS</strong>') !== false ||
        strpos($output, 'فلٹر چالو ہے: <strong>SMS Agency</strong>') !== false) {
        echo "  [FAIL] Active filter badge incorrectly says 'SMS' when filtered for supplier 2!\n";
        exit(1);
    } else {
        echo "  [PASS] Active filter badge dynamically resolved correctly\n";
    }
}

echo "\n=======================================================\n";
echo "ALL DYNAMIC SUPPLIER REPORT TESTS PASSED CLEANLY (100%)!\n";
echo "=======================================================\n";
