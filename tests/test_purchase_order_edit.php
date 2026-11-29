<?php
/**
 * Test Suite: Purchase Order Edit Capability & Integrity
 * Verifies that purchase orders can be edited cleanly with all calculations, packaging ratios,
 * discount modes, and received-goods safety guards working properly.
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../config/config.php';
require_once INCLUDES_PATH . '/inventory_functions.php';

// Mock Admin Session
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$_SESSION['user_id'] = 1;
$_SESSION['username'] = 'admin';
$_SESSION['role'] = 'admin';
$_SESSION['roles'] = ['admin'];
$_SESSION['permissions'] = ['purchases_view', 'purchases_create', 'purchases_edit', 'purchases_receive'];

echo "========================================================\n";
echo "TESTING PURCHASE ORDER EDIT WORKFLOW\n";
echo "========================================================\n\n";

$db = Database::getConnection();

// Pick an active supplier and 2 active products
$supplier = db_fetch_one("SELECT * FROM suppliers WHERE is_deleted = 0 AND is_active = 1 LIMIT 1");
if (!$supplier) {
    die("[FAIL] No active supplier found for testing.\n");
}
$products = db_fetch_all("SELECT * FROM products WHERE is_deleted = 0 AND is_active = 1 LIMIT 3");
if (count($products) < 2) {
    die("[FAIL] Need at least 2 active products for testing.\n");
}

$p1 = $products[0];
$p2 = $products[1];

echo "Using Supplier: {$supplier['supplier_name']} (ID: {$supplier['id']})\n";
echo "Product 1: {$p1['product_name']} (ID: {$p1['id']})\n";
echo "Product 2: {$p2['product_name']} (ID: {$p2['id']})\n\n";

$testPoNumber = 'PO-TEST-' . time();

// 1. Create a Test Purchase Order in 'ordered' status
echo "1. Creating mock Purchase Order ({$testPoNumber})...\n";
$db->beginTransaction();
$stmtPo = $db->prepare("
    INSERT INTO purchase_orders (
        purchase_number, supplier_id, supplier_invoice_no, discount_mode, free_loose_pieces,
        order_date, expected_delivery_date, total_amount, discount_amount,
        subtotal_discount_percent, subtotal_discount_amount, total_cartons, total_units,
        net_amount, status, remarks, created_by, created_at
    ) VALUES (
        ?, ?, 'INV-TEST-001', 'item_rate', 0,
        CURDATE(), DATE_ADD(CURDATE(), INTERVAL 3 DAY), 10000.00, 500.00,
        0, 0, 10.00, 120.00,
        9500.00, 'ordered', 'Initial test purchase order remarks', 1, NOW()
    )
");
$stmtPo->execute([$testPoNumber, $supplier['id']]);
$testPoId = (int)$db->lastInsertId();

// Add Item 1
$stmtItem = $db->prepare("
    INSERT INTO purchase_order_items (
        purchase_order_id, product_id, unit_id, carton_qty, pack_qty, pcs_qty,
        quantity, rate, discount_percent, discount_amount, line_total, received_quantity, created_at
    ) VALUES (
        ?, ?, 1, 10.00, 0.00, 0.00,
        10.00, 1000.00, 5.00, 500.00, 9500.00, 0.00, NOW()
    )
");
$stmtItem->execute([$testPoId, $p1['id']]);
$db->commit();

echo "  [PASS] Purchase Order created successfully with ID: {$testPoId}\n\n";

// 2. Test GET edit.php
echo "2. Testing GET modules/purchases/edit.php?id={$testPoId}...\n";
$_GET['id'] = $testPoId;
$_SERVER['REQUEST_METHOD'] = 'GET';
ob_start();
require __DIR__ . '/../modules/purchases/edit.php';
$htmlOutput = ob_get_clean();

assert(strpos($htmlOutput, $testPoNumber) !== false, "PO number not found in edit page HTML");
assert(strpos($htmlOutput, "EXISTING_PURCHASE_ITEMS") !== false, "EXISTING_PURCHASE_ITEMS script not found in edit page");
assert(strpos($htmlOutput, "Update Order (F9)") !== false, "Submit button not found");
echo "  [PASS] Edit page rendered cleanly with existing purchase order data & scripts!\n\n";

// 3. Test POST edit.php (Modify Item 1, Add Item 2, Switch to Subtotal Discount) via subprocess
echo "3. Testing POST update on modules/purchases/edit.php?id={$testPoId}...\n";

$editScriptPath = addslashes(str_replace('\\', '/', BASE_PATH . '/modules/purchases/edit.php'));
$postDataScript = '
session_start();
$_SESSION["user_id"] = 1;
$_SESSION["username"] = "admin";
$_SESSION["role"] = "admin";
$_SESSION["roles"] = ["admin"];
$_SESSION["permissions"] = ["purchases_view", "purchases_create", "purchases_edit", "purchases_receive"];
$_SERVER["REQUEST_METHOD"] = "POST";
$_POST = [
    "id" => ' . $testPoId . ',
    "purchase_number" => "' . $testPoNumber . '",
    "supplier_id" => ' . $supplier['id'] . ',
    "order_date" => "' . date('Y-m-d') . '",
    "expected_delivery_date" => "' . date('Y-m-d', strtotime('+5 days')) . '",
    "supplier_invoice_no" => "BILTY-MODIFIED-999",
    "status" => "ordered",
    "remarks" => "Updated remarks with revised quantities",
    "discount_mode" => "subtotal",
    "subtotal_discount_percent" => 10,
    "subtotal_discount_amount" => 0,
    "free_loose_pieces" => 0,
    "item_product_id" => [' . $p1['id'] . ', ' . $p2['id'] . '],
    "item_unit" => ["ctn", "ctn"],
    "item_carton_qty" => [5, 8],
    "item_pack_qty" => [0, 0],
    "item_pcs_qty" => [0, 0],
    "item_rate" => [1200, 800],
    "item_discount_percent" => [0, 0]
];
require "' . $editScriptPath . '";
';

$tempScriptFile = sys_get_temp_dir() . '/test_po_post_' . time() . '.php';
file_put_contents($tempScriptFile, "<?php\n" . $postDataScript);

$cmd = 'php ' . escapeshellarg($tempScriptFile);
exec($cmd, $cmdOutput, $exitCode);
@unlink($tempScriptFile);

// Check database update
$updatedPo = db_fetch_one("SELECT * FROM purchase_orders WHERE id = ?", [$testPoId]);
assert($updatedPo !== false, "PO record disappeared after update");
assert($updatedPo['supplier_invoice_no'] === 'BILTY-MODIFIED-999', "Supplier invoice no not updated");
assert($updatedPo['remarks'] === 'Updated remarks with revised quantities', "Remarks not updated");
assert($updatedPo['discount_mode'] === 'subtotal', "Discount mode not updated to subtotal");
assert((float)$updatedPo['total_cartons'] === 13.00, "Total cartons not updated to 13.00 (got {$updatedPo['total_cartons']})");

// Gross: (5 * 1200) + (8 * 800) = 6000 + 6400 = 12400
// 10% subtotal discount = 1240
// Net: 11160
assert((float)$updatedPo['total_amount'] === 12400.00, "Gross amount mismatch (got {$updatedPo['total_amount']}, expected 12400.00)");
assert((float)$updatedPo['discount_amount'] === 1240.00, "Discount amount mismatch (got {$updatedPo['discount_amount']}, expected 1240.00)");
assert((float)$updatedPo['net_amount'] === 11160.00, "Net amount mismatch (got {$updatedPo['net_amount']}, expected 11160.00)");

$updatedItems = db_fetch_all("SELECT * FROM purchase_order_items WHERE purchase_order_id = ? ORDER BY id ASC", [$testPoId]);
assert(count($updatedItems) === 2, "Expected 2 items in PO items table, found " . count($updatedItems));

echo "  [PASS] Purchase Order header and items updated with 100% calculation accuracy!\n";
echo "         Gross: Rs. {$updatedPo['total_amount']}, Discount (10%): Rs. {$updatedPo['discount_amount']}, Net: Rs. {$updatedPo['net_amount']}\n\n";

// 4. Test Received Safety Guard
echo "4. Testing Partial Receiving / GRN Safety Guard...\n";
// Simulate 3 cartons of Product 1 received in purchase_order_items
$db->prepare("UPDATE purchase_order_items SET received_quantity = 3.00 WHERE purchase_order_id = ? AND product_id = ?")
   ->execute([$testPoId, $p1['id']]);
// Add a mock GRN record
$db->prepare("
    INSERT INTO goods_receipts (grn_number, purchase_order_id, supplier_id, grn_date, warehouse_id, total_amount, status, received_by, created_at)
    VALUES ('GRN-TEST-MOCK', ?, ?, CURDATE(), 1, 3600.00, 'posted', 1, NOW())
")->execute([$testPoId, $supplier['id']]);
$mockGrnId = (int)$db->lastInsertId();

// Now attempt to reduce Product 1 quantity below 3 (e.g. 2 ctns) via subprocess and assert validation error
$guardScript = '
session_start();
$_SESSION["user_id"] = 1;
$_SESSION["username"] = "admin";
$_SESSION["role"] = "admin";
$_SESSION["roles"] = ["admin"];
$_SESSION["permissions"] = ["purchases_view", "purchases_create", "purchases_edit", "purchases_receive"];
$_SERVER["REQUEST_METHOD"] = "POST";
$_POST = [
    "id" => ' . $testPoId . ',
    "purchase_number" => "' . $testPoNumber . '",
    "supplier_id" => ' . $supplier['id'] . ',
    "order_date" => "' . date('Y-m-d') . '",
    "status" => "ordered",
    "item_product_id" => [' . $p1['id'] . ', ' . $p2['id'] . '],
    "item_unit" => ["ctn", "ctn"],
    "item_carton_qty" => [2, 8],
    "item_pack_qty" => [0, 0],
    "item_pcs_qty" => [0, 0],
    "item_rate" => [1200, 800],
    "item_discount_percent" => [0, 0]
];
require "' . $editScriptPath . '";
';
$tempGuardFile = sys_get_temp_dir() . '/test_po_guard_' . time() . '.php';
file_put_contents($tempGuardFile, "<?php\n" . $guardScript);
$guardOutput = shell_exec('php ' . escapeshellarg($tempGuardFile));
@unlink($tempGuardFile);

assert(strpos($guardOutput, "cannot be less than already received quantity") !== false, "Guard failed: should prevent reducing below received qty");
echo "  [PASS] Safety Guard successfully blocked reducing ordered quantity below already received stock!\n\n";

// 5. Test Buttons in index.php and view.php
echo "5. Testing Edit Buttons in modules/purchases/index.php and view.php...\n";
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = ['q' => $testPoNumber];
ob_start();
require __DIR__ . '/../modules/purchases/index.php';
$indexOutput = ob_get_clean();
assert(strpos($indexOutput, "edit.php?id={$testPoId}") !== false, "Edit button link not rendered in index.php");
echo "  [PASS] Edit button correctly rendered in Orders Register table (index.php)\n";

$_GET = ['id' => $testPoId];
ob_start();
require __DIR__ . '/../modules/purchases/view.php';
$viewOutput = ob_get_clean();
assert(strpos($viewOutput, "edit.php?id={$testPoId}") !== false, "Edit Order button not rendered in view.php");
echo "  [PASS] Edit Order button correctly rendered in Top Action Bar (view.php)\n\n";

// Cleanup Test Artifacts
echo "6. Cleaning up test data...\n";
$db->prepare("DELETE FROM goods_receipts WHERE id = ?")->execute([$mockGrnId]);
$db->prepare("DELETE FROM purchase_order_items WHERE purchase_order_id = ?")->execute([$testPoId]);
$db->prepare("DELETE FROM purchase_orders WHERE id = ?")->execute([$testPoId]);
echo "  [PASS] Test records cleaned up successfully.\n\n";

echo "========================================================\n";
echo "ALL PURCHASE ORDER EDIT TESTS PASSED (100%)!\n";
echo "========================================================\n";
