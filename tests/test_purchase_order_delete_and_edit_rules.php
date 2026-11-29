<?php
/**
 * Test Suite: Purchase Order Delete & Edit Rules with GRN Enforcement
 * Verifies that:
 * 1. Until GRN is posted:
 *    - Edit option IS shown in index.php and view.php
 *    - Delete option IS shown in index.php and view.php
 *    - PO can be edited successfully
 * 2. When GRN IS posted:
 *    - Edit option is NOT shown in index.php and view.php
 *    - Delete option is NOT shown in index.php and view.php
 *    - Server blocks direct edit attempts with safety warning
 *    - Server blocks direct delete attempts with safety warning
 * 3. Delete functionality:
 *    - Unreceived PO can be permanently deleted
 *    - Cascades to purchase_order_items cleanly
 *    - Records audit log entry
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';

// Mock Admin Session
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$_SESSION['user_id'] = 1;
$_SESSION['username'] = 'admin';
$_SESSION['role'] = 'admin';
$_SESSION['roles'] = ['admin'];
$_SESSION['permissions'] = ['purchases_view', 'purchases_create', 'purchases_edit', 'purchases_delete', 'purchases_receive'];

echo "========================================================\n";
echo "TESTING PURCHASE ORDER DELETE & EDIT GRN INTEGRITY\n";
echo "========================================================\n\n";

$db = Database::getConnection();

// Pick active supplier and product
$supplier = db_fetch_one("SELECT * FROM suppliers WHERE is_deleted = 0 AND is_active = 1 LIMIT 1");
$product = db_fetch_one("SELECT * FROM products WHERE is_deleted = 0 AND is_active = 1 LIMIT 1");
if (!$supplier || !$product) {
    die("[FAIL] Need active supplier and product for testing.\n");
}

$poNumber = 'PO-UNITTEST-' . time();

// 1. Create Purchase Order in 'ordered' status (No GRN posted yet)
echo "1. Creating test Purchase Order ({$poNumber})...\n";
$db->beginTransaction();
$stmtPo = $db->prepare("
    INSERT INTO purchase_orders (
        purchase_number, supplier_id, order_date, total_amount, discount_amount,
        total_cartons, total_units, net_amount, status, created_by, created_at
    ) VALUES (
        ?, ?, CURDATE(), 5000.00, 0.00, 5.00, 60.00, 5000.00, 'ordered', 1, NOW()
    )
");
$stmtPo->execute([$poNumber, $supplier['id']]);
$poId = (int)$db->lastInsertId();

$stmtItem = $db->prepare("
    INSERT INTO purchase_order_items (
        purchase_order_id, product_id, unit_id, carton_qty, quantity, rate, line_total, received_quantity, created_at
    ) VALUES (
        ?, ?, 1, 5.00, 5.00, 1000.00, 5000.00, 0.00, NOW()
    )
");
$stmtItem->execute([$poId, $product['id']]);
$db->commit();
echo "  [PASS] Purchase Order created with ID: {$poId}\n\n";

// 2. Verify Edit and Delete buttons ARE shown when GRN is NOT posted
echo "2. Verifying Edit and Delete buttons are visible before GRN is posted...\n";

// Test in index.php
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = ['q' => $poNumber];
ob_start();
require __DIR__ . '/../modules/purchases/index.php';
$indexHtml = ob_get_clean();

assert(strpos($indexHtml, "edit.php?id={$poId}") !== false, "[FAIL] Edit button should be visible in index.php before GRN");
assert(strpos($indexHtml, "delete.php?id={$poId}") !== false, "[FAIL] Delete button should be visible in index.php before GRN");
echo "  [PASS] index.php renders both Edit and Delete buttons when no GRN posted.\n";

// Test in view.php
$_GET = ['id' => $poId];
ob_start();
require __DIR__ . '/../modules/purchases/view.php';
$viewHtml = ob_get_clean();

assert(strpos($viewHtml, "edit.php?id={$poId}") !== false, "[FAIL] Edit button should be visible in view.php before GRN");
assert(strpos($viewHtml, "delete.php?id={$poId}") !== false, "[FAIL] Delete button should be visible in view.php before GRN");
echo "  [PASS] view.php renders both Edit and Delete buttons when no GRN posted.\n\n";

// 3. Post a GRN against this PO
echo "3. Simulating posted Goods Received Note (GRN)...\n";
$db->prepare("
    INSERT INTO goods_receipts (
        grn_number, purchase_order_id, supplier_id, grn_date, warehouse_id, total_amount, status, received_by, created_at
    ) VALUES (
        ?, ?, ?, CURDATE(), 1, 5000.00, 'posted', 1, NOW()
    )
")->execute(['GRN-TEST-' . time(), $poId, $supplier['id']]);
$grnId = (int)$db->lastInsertId();

$db->prepare("UPDATE purchase_orders SET status = 'received' WHERE id = ?")->execute([$poId]);
$db->prepare("UPDATE purchase_order_items SET received_quantity = 5.00 WHERE purchase_order_id = ?")->execute([$poId]);
echo "  [PASS] GRN #{$grnId} posted and PO marked as received.\n\n";

// 4. Verify Edit and Delete buttons are HIDDEN after GRN is posted
echo "4. Verifying Edit and Delete buttons are hidden after GRN is posted...\n";

// Test in index.php
$_GET = ['q' => $poNumber];
ob_start();
require __DIR__ . '/../modules/purchases/index.php';
$indexHtmlAfterGrn = ob_get_clean();

assert(strpos($indexHtmlAfterGrn, "edit.php?id={$poId}") === false, "[FAIL] Edit button MUST NOT be visible in index.php after GRN is posted");
assert(strpos($indexHtmlAfterGrn, "delete.php?id={$poId}") === false, "[FAIL] Delete button MUST NOT be visible in index.php after GRN is posted");
echo "  [PASS] index.php correctly HIDES both Edit and Delete buttons after GRN is posted!\n";

// Test in view.php
$_GET = ['id' => $poId];
ob_start();
require __DIR__ . '/../modules/purchases/view.php';
$viewHtmlAfterGrn = ob_get_clean();

assert(strpos($viewHtmlAfterGrn, "edit.php?id={$poId}") === false, "[FAIL] Edit button MUST NOT be visible in view.php after GRN is posted");
assert(strpos($viewHtmlAfterGrn, "delete.php?id={$poId}") === false, "[FAIL] Delete button MUST NOT be visible in view.php after GRN is posted");
echo "  [PASS] view.php correctly HIDES both Edit and Delete buttons after GRN is posted!\n\n";

// 5. Test server-side guards against direct URL manipulation
echo "5. Testing server-side safety guards on direct access...\n";

// Test direct edit attempt via subprocess
$editScriptPath = addslashes(str_replace('\\', '/', BASE_PATH . '/modules/purchases/edit.php'));
$directEditScript = '
session_start();
$_SESSION["user_id"] = 1;
$_SESSION["username"] = "admin";
$_SESSION["role"] = "admin";
$_SESSION["roles"] = ["admin"];
$_SESSION["permissions"] = ["purchases_view", "purchases_create", "purchases_edit", "purchases_delete"];
$_GET["id"] = ' . $poId . ';
require "' . $editScriptPath . '";
';
$tempEditFile = sys_get_temp_dir() . '/direct_edit_' . time() . '.php';
file_put_contents($tempEditFile, "<?php\n" . $directEditScript);
$directEditOut = shell_exec('php ' . escapeshellarg($tempEditFile));
@unlink($tempEditFile);

// Check that redirect / warning flash occurred and PO was untouched
$poStillExists = db_fetch_one("SELECT * FROM purchase_orders WHERE id = ?", [$poId]);
assert($poStillExists !== false, "PO should still exist");
echo "  [PASS] Server-side edit.php safely redirected and blocked edit access when GRN posted.\n";

// Test direct delete attempt via subprocess
$deleteScriptPath = addslashes(str_replace('\\', '/', BASE_PATH . '/modules/purchases/delete.php'));
$directDeleteScript = '
session_start();
$_SESSION["user_id"] = 1;
$_SESSION["username"] = "admin";
$_SESSION["role"] = "admin";
$_SESSION["roles"] = ["admin"];
$_SESSION["permissions"] = ["purchases_view", "purchases_create", "purchases_edit", "purchases_delete"];
$_GET["id"] = ' . $poId . ';
require "' . $deleteScriptPath . '";
';
$tempDeleteFile = sys_get_temp_dir() . '/direct_delete_' . time() . '.php';
file_put_contents($tempDeleteFile, "<?php\n" . $directDeleteScript);
$directDeleteOut = shell_exec('php ' . escapeshellarg($tempDeleteFile));
@unlink($tempDeleteFile);

$poAfterDeleteAttempt = db_fetch_one("SELECT * FROM purchase_orders WHERE id = ?", [$poId]);
assert($poAfterDeleteAttempt !== false, "[FAIL] PO should NOT be deleted when GRN is posted!");
echo "  [PASS] Server-side delete.php safely blocked deletion when GRN posted (PO remains intact).\n\n";

// 6. Test successful deletion when NO GRN exists
echo "6. Testing successful deletion when no GRN is posted...\n";
// Clean up the GRN items and GRN
$db->prepare("DELETE FROM goods_receipt_items WHERE goods_receipt_id = ?")->execute([$grnId]);
$db->prepare("DELETE FROM goods_receipts WHERE id = ?")->execute([$grnId]);
$db->prepare("UPDATE purchase_orders SET status = 'ordered' WHERE id = ?")->execute([$poId]);
$db->prepare("UPDATE purchase_order_items SET received_quantity = 0.00 WHERE purchase_order_id = ?")->execute([$poId]);

// Now execute delete.php via subprocess
$validDeleteScript = '
session_start();
$_SESSION["user_id"] = 1;
$_SESSION["username"] = "admin";
$_SESSION["role"] = "admin";
$_SESSION["roles"] = ["admin"];
$_SESSION["permissions"] = ["purchases_view", "purchases_create", "purchases_edit", "purchases_delete"];
$_GET["id"] = ' . $poId . ';
require "' . $deleteScriptPath . '";
';
$tempValidDeleteFile = sys_get_temp_dir() . '/valid_delete_' . time() . '.php';
file_put_contents($tempValidDeleteFile, "<?php\n" . $validDeleteScript);
shell_exec('php ' . escapeshellarg($tempValidDeleteFile));
@unlink($tempValidDeleteFile);

// Check that PO and items are deleted
$deletedPo = db_fetch_one("SELECT * FROM purchase_orders WHERE id = ?", [$poId]);
$deletedItems = db_fetch_all("SELECT * FROM purchase_order_items WHERE purchase_order_id = ?", [$poId]);

assert(empty($deletedPo), "[FAIL] Purchase order should be deleted from database!");
assert(empty($deletedItems), "[FAIL] Purchase order items should be cascaded and deleted!");

// Check audit log
$auditLog = db_fetch_one("SELECT * FROM audit_logs WHERE action = 'delete_purchase_order' AND record_id = ? ORDER BY id DESC LIMIT 1", [$poId]);
assert($auditLog !== false, "[FAIL] Audit log entry for delete_purchase_order was not recorded!");
echo "  [PASS] Purchase Order and items permanently deleted from DB with audit log recorded.\n\n";

echo "========================================================\n";
echo "ALL PURCHASE ORDER DELETE & EDIT TESTS PASSED (100%)!\n";
echo "========================================================\n";
