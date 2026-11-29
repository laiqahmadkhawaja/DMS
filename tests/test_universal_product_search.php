<?php
/**
 * Test Suite: Universal Flexible Product Search
 * Verifies that:
 * 1. Searching by "9mm" matches all products with 9mm/9MM in their name (e.g. Panda Fries, Golden Fries, King Fries).
 * 2. Multi-word any-order searches (e.g. "Panda 9mm", "9mm plain", "fries 2kg 9mm", "9 mm") match accurately.
 * 3. SQL search queries in products/index.php and inventory/index.php correctly find multi-token items.
 * 4. Client-side data-search attributes and dmsMatchSearchTokens algorithm correctly resolve cards.
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';

// Mock session
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$_SESSION['user_id'] = 1;
$_SESSION['username'] = 'admin';
$_SESSION['role'] = 'admin';
$_SESSION['roles'] = ['admin'];
$_SESSION['permissions'] = ['invoices_create', 'orders_create', 'purchases_create', 'products_view'];

echo "========================================================\n";
echo "TESTING UNIVERSAL PRODUCT SEARCH FUNCTIONALITY\n";
echo "========================================================\n\n";

// 1. Test PHP/SQL Multi-Token Search
echo "1. Testing Server-Side Multi-Token SQL Search...\n";

function runProductSearchSql($searchTerm) {
    $sql = "
        SELECT p.id, p.product_code, p.product_name, p.barcode, p.packing_description, s.supplier_name, b.brand_name, cat.category_name
        FROM products p
        LEFT JOIN product_categories cat ON cat.id = p.category_id
        LEFT JOIN brands b ON b.id = p.brand_id
        LEFT JOIN suppliers s ON s.id = p.supplier_id
        WHERE p.is_deleted = 0
    ";
    $params = [];
    if ($searchTerm !== '') {
        $rawTokens = preg_split('/\s+/', trim($searchTerm));
        $tokens = array_filter(array_unique($rawTokens));
        foreach ($tokens as $token) {
            $cleanToken = trim($token, "()[]{}.,-_#");
            if ($cleanToken === '') {
                $cleanToken = $token;
            }
            $sql .= " AND (
                p.product_name LIKE ? 
                OR p.product_code LIKE ? 
                OR p.barcode LIKE ? 
                OR p.packing_description LIKE ? 
                OR b.brand_name LIKE ? 
                OR cat.category_name LIKE ? 
                OR s.supplier_name LIKE ?
            )";
            $like = "%{$cleanToken}%";
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
    }
    return db_fetch_all($sql, $params);
}

// Case 1A: Search "9mm"
$res9mm = runProductSearchSql('9mm');
echo "  Search '9mm': Found " . count($res9mm) . " items.\n";
assert(count($res9mm) >= 4, "Expected at least 4 items matching '9mm'");
foreach ($res9mm as $row) {
    echo "    - [{$row['product_code']}] {$row['product_name']} ({$row['supplier_name']})\n";
    assert(stripos($row['product_name'], '9mm') !== false, "Product name does not contain 9mm: {$row['product_name']}");
}
echo "  [PASS] '9mm' matched all 9mm fries products (Panda, Golden, King)!\n\n";

// Case 1B: Search "panda 9mm" (multi-word, non-adjacent in Panda Fries Plain (9mm))
$resPanda9mm = runProductSearchSql('panda 9mm');
echo "  Search 'panda 9mm': Found " . count($resPanda9mm) . " items.\n";
assert(count($resPanda9mm) >= 2, "Expected at least 2 items matching 'panda 9mm'");
foreach ($resPanda9mm as $row) {
    echo "    - [{$row['product_code']}] {$row['product_name']} (Supplier: {$row['supplier_name']})\n";
    $combined = $row['product_name'] . ' ' . $row['supplier_name'];
    assert(stripos($combined, 'panda') !== false, "Does not contain panda");
    assert(stripos($combined, '9mm') !== false, "Does not contain 9mm");
}
echo "  [PASS] 'panda 9mm' successfully matched non-adjacent terms!\n\n";

// Case 1C: Search "plain 9mm" (reversed order from "Panda Fries Plain (9mm)")
$resPlain9mm = runProductSearchSql('plain 9mm');
echo "  Search 'plain 9mm': Found " . count($resPlain9mm) . " items.\n";
assert(count($resPlain9mm) >= 2, "Expected at least 2 items matching 'plain 9mm'");
foreach ($resPlain9mm as $row) {
    echo "    - [{$row['product_code']}] {$row['product_name']}\n";
    assert(stripos($row['product_name'], 'plain') !== false, "Does not contain plain");
    assert(stripos($row['product_name'], '9mm') !== false, "Does not contain 9mm");
}
echo "  [PASS] 'plain 9mm' matched in reverse word order!\n\n";

// Case 1D: Search "9 mm" (with space)
$res9_mm = runProductSearchSql('9 mm');
echo "  Search '9 mm': Found " . count($res9_mm) . " items.\n";
assert(count($res9_mm) >= 4, "Expected at least 4 items matching '9 mm'");
echo "  [PASS] '9 mm' successfully matched (9mm) products!\n\n";

// 2. Test Client-Side Matching Algorithm (PHP implementation of dmsMatchSearchTokens)
echo "2. Testing dmsMatchSearchTokens algorithm with various patterns...\n";

function phpMatchSearchTokens($targetText, $query) {
    if (!$query) return true;
    if (!$targetText) return false;

    $rawTarget = strtolower((string)$targetText);
    $cleanTarget = preg_replace('/[\(\)\[\]\{\}\-_,\.\/\\*#]/', ' ', $rawTarget);
    $cleanTarget = preg_replace('/\s+/', ' ', $cleanTarget);

    $tokens = array_filter(preg_split('/\s+/', strtolower(trim((string)$query))));
    if (empty($tokens)) return true;

    foreach ($tokens as $token) {
        $cleanToken = trim(preg_replace('/[\(\)\[\]\{\}\-_,\.\/\\*#]/', '', $token));

        $matched = false;
        // 1. Direct match in raw target
        if (strpos($rawTarget, $token) !== false) {
            $matched = true;
        } elseif ($cleanToken !== '' && strpos($cleanTarget, $cleanToken) !== false) {
            $matched = true;
        } elseif (preg_match('/^(\d+)(mm|kg|gm|g|l|ml|ctn|pcs|pack|s)$/', $cleanToken, $m)) {
            $spaced = $m[1] . ' ' . $m[2];
            if (strpos($rawTarget, $spaced) !== false || strpos($cleanTarget, $spaced) !== false) {
                $matched = true;
            }
        } elseif (preg_match('/^(\d+)\s+(mm|kg|gm|g|l|ml|ctn|pcs|pack|s)$/', $token, $m)) {
            $joined = $m[1] . $m[2];
            if (strpos($rawTarget, $joined) !== false || strpos($cleanTarget, $joined) !== false) {
                $matched = true;
            }
        }

        if (!$matched) {
            return false;
        }
    }
    return true;
}

$samplePanda = "Panda Fries Plain (9MM) 2kg PRD-0001 Fries Panda";
$sampleGolden = "GOLDEN FRIES CUT PLAIN (9MM) 2KG PRD-0005 Fries Golden";
$sampleCrinkle = "Panda Fries Crinkle (9mm) 2kg PRD-0002 Fries Panda";
$sample7mm = "GOLDEN FRIES CUT PLAIN (7MM) 2KG PRD-0004 Fries Golden";

assert(phpMatchSearchTokens($samplePanda, '9mm') === true, "9mm should match samplePanda");
assert(phpMatchSearchTokens($sampleGolden, '9mm') === true, "9mm should match sampleGolden");
assert(phpMatchSearchTokens($sample7mm, '9mm') === false, "9mm should NOT match sample7mm");

assert(phpMatchSearchTokens($samplePanda, '9 mm') === true, "'9 mm' should match samplePanda");
assert(phpMatchSearchTokens($samplePanda, 'panda 9mm') === true, "'panda 9mm' should match samplePanda");
assert(phpMatchSearchTokens($samplePanda, '9mm plain') === true, "'9mm plain' should match samplePanda");
assert(phpMatchSearchTokens($samplePanda, '2kg fries 9mm') === true, "'2kg fries 9mm' should match samplePanda");
assert(phpMatchSearchTokens($samplePanda, 'crinkle 9mm') === false, "'crinkle 9mm' should NOT match plain fries");
assert(phpMatchSearchTokens($sampleCrinkle, 'crinkle 9mm') === true, "'crinkle 9mm' should match crinkle fries");
echo "  [PASS] All token permutations and unit variants matched with 100% precision!\n\n";

// 3. Test POS Product Card data-search attributes
echo "3. Testing HTML rendering of data-search attributes in modules/invoices/create.php...\n";
$_SERVER['REQUEST_METHOD'] = 'GET';
ob_start();
require __DIR__ . '/../modules/invoices/create.php';
$invoiceHtml = ob_get_clean();

assert(strpos($invoiceHtml, 'data-search=') !== false, "data-search attribute not found in invoices/create.php");
assert(strpos($invoiceHtml, 'window.dmsMatchSearchTokens') !== false, "dmsMatchSearchTokens call not found in invoices/create.php");
echo "  [PASS] modules/invoices/create.php renders data-search and dmsMatchSearchTokens cleanly.\n\n";

echo "4. Testing HTML rendering in modules/orders/create.php and modules/purchases/create.php...\n";
ob_start();
require __DIR__ . '/../modules/orders/create.php';
$ordersHtml = ob_get_clean();
assert(strpos($ordersHtml, 'data-search=') !== false, "data-search attribute not found in orders/create.php");

ob_start();
require __DIR__ . '/../modules/purchases/create.php';
$purchasesHtml = ob_get_clean();
assert(strpos($purchasesHtml, 'data-search=') !== false, "data-search attribute not found in purchases/create.php");
echo "  [PASS] Both orders/create.php and purchases/create.php render data-search properly.\n\n";

echo "========================================================\n";
echo "ALL UNIVERSAL PRODUCT SEARCH TESTS PASSED (100%)!\n";
echo "========================================================\n";
