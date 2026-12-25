<?php
/**
 * DMS - Distribution Management System
 * Inventory - Real-time Stock Overview & Valuation
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';
require_once INCLUDES_PATH . '/inventory_functions.php';

require_login();
require_permission('inventory_view');

$pageTitle = 'Warehouse Inventory Overview';
$activeMenu = 'inventory';
$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => APP_URL . '/dashboard.php'],
    ['label' => 'Inventory', 'url' => '']
];

// Filters
$warehouseId = isset($_GET['warehouse_id']) ? (int)$_GET['warehouse_id'] : 1;
$categoryId  = isset($_GET['category_id']) ? (int)$_GET['category_id'] : 0;
$supplierId  = isset($_GET['supplier_id']) ? (int)$_GET['supplier_id'] : 0;
$stockFilter = sanitize_input($_GET['stock_filter'] ?? ''); // 'low', 'out', 'available'
$search      = sanitize_input($_GET['q'] ?? '');
$dtSearch    = sanitize_input($_GET['dt_search'] ?? '');
$combinedSearch = trim($search . ' ' . $dtSearch);

$allowedLengths = [25, 50, 100, 250];
$perPage = (int)($_GET['dt_len'] ?? 25);
if (!in_array($perPage, $allowedLengths, true)) {
    $perPage = 25;
}
$page = max(1, (int)($_GET['dt_page'] ?? 1));

$sortMap = [
    'code'      => 'p.product_code',
    'name'      => 'p.product_name',
    'category'  => 'c.category_name',
    'stock'     => 'COALESCE(sb.saleable_qty, 0)',
    'cost'      => 'p.purchase_rate',
    'wholesale' => 'p.wholesale_rate',
    'valuation' => 'COALESCE(sb.total_value, 0)',
    'status'    => '(CASE WHEN COALESCE(sb.saleable_qty, 0) <= 0 THEN 0 WHEN COALESCE(sb.saleable_qty, 0) <= p.min_stock_level THEN 1 ELSE 2 END)',
];
$sortKey = sanitize_input($_GET['dt_sort'] ?? '');
$sortDir = strtolower(sanitize_input($_GET['dt_dir'] ?? 'asc')) === 'desc' ? 'DESC' : 'ASC';
$orderBy = isset($sortMap[$sortKey])
    ? ($sortMap[$sortKey] . ' ' . $sortDir . ', p.id ASC')
    : 'c.category_name ASC, p.product_name ASC';

$where = ["p.is_active = 1", "p.is_deleted = 0"];
$params = [$warehouseId];

if ($categoryId > 0) {
    $where[] = "p.category_id = ?";
    $params[] = $categoryId;
}
if ($supplierId > 0) {
    $where[] = "p.supplier_id = ?";
    $params[] = $supplierId;
}
if ($combinedSearch !== '') {
    $rawTokens = preg_split('/\s+/', $combinedSearch);
    $tokens = array_filter(array_unique($rawTokens));
    foreach ($tokens as $token) {
        $cleanToken = trim($token, "()[]{}.,-_#");
        if ($cleanToken === '') {
            $cleanToken = $token;
        }
        $where[] = "(p.product_name LIKE ? OR COALESCE(p.generic_name, '') LIKE ? OR p.product_code LIKE ? OR p.barcode LIKE ? OR p.packing_description LIKE ?)";
        $like = "%{$cleanToken}%";
        array_push($params, $like, $like, $like, $like, $like);
    }
}

$whereClause = implode(" AND ", $where);

// Summary metrics across inventory (skip during lightweight AJAX table refreshes)
$stats = [
    'total_products' => 0,
    'total_inventory_valuation' => 0.0,
    'total_units_in_stock' => 0.0,
    'low_stock_count' => 0,
    'damaged_stock_valuation' => 0.0
];
if (!isset($_GET['ajax']) || $_GET['ajax'] !== '1') {
    $statsSql = "
        SELECT 
            COUNT(p.id) as total_products,
            SUM(sb.total_value) as total_inventory_valuation,
            SUM(sb.saleable_qty) as total_units_in_stock,
            SUM(CASE WHEN sb.saleable_qty <= p.min_stock_level THEN 1 ELSE 0 END) as low_stock_count,
            SUM(sb.damaged_qty * (CASE WHEN p.purchase_piece_rate > 0 THEN p.purchase_piece_rate ELSE (p.purchase_rate / GREATEST(p.carton_qty * p.pack_qty, 1)) END)) as damaged_stock_valuation
        FROM products p
        LEFT JOIN stock_balances sb ON p.id = sb.product_id AND sb.warehouse_id = ?
        WHERE {$whereClause}
    ";
    $stats = db_fetch_one($statsSql, $params) ?: $stats;
}

// Fetch Products Stock with Server-Side Pagination
$totalRows = (int)db_fetch_val("
    SELECT COUNT(p.id)
    FROM products p
    LEFT JOIN stock_balances sb ON p.id = sb.product_id AND sb.warehouse_id = ?
    WHERE {$whereClause}
", $params);
$totalPages = max(1, (int)ceil($totalRows / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$products = db_fetch_all("
    SELECT 
        p.id,
        p.product_code,
        p.product_name,
        p.generic_name,
        p.rack_location,
        p.carton_qty,
        p.pack_qty,
        p.packing_description,
        p.carton_qty as ctn_ratio,
        p.purchase_rate as cost_price,
        p.wholesale_rate,
        p.min_stock_level,
        c.category_name,
        u.unit_code as base_unit_code,
        u.unit_name as unit_name,
        u.symbol as unit_symbol,
        COALESCE(u.symbol, 'Ctn') as major_unit_symbol,
        COALESCE(sb.saleable_qty, 0) as saleable_qty,
        COALESCE(sb.damaged_qty, 0) as damaged_qty,
        COALESCE(sb.expired_qty, 0) as expired_qty,
        COALESCE(sb.total_qty, 0) as total_qty,
        COALESCE(sb.total_value, 0) as total_value,
        sb.last_updated_at
    FROM products p
    LEFT JOIN stock_balances sb ON p.id = sb.product_id AND sb.warehouse_id = ?
    LEFT JOIN product_categories c ON p.category_id = c.id
    LEFT JOIN units u ON p.base_unit_id = u.id
    WHERE {$whereClause}
    ORDER BY {$orderBy}
    LIMIT {$perPage} OFFSET {$offset}
", $params);

$canAdjustInv = has_permission('inventory_adjust');
$pharmaOn = function_exists('is_pharma_feature_enabled') && is_pharma_feature_enabled();

$renderInventoryRows = static function (array $rows) use ($canAdjustInv, $pharmaOn): string {
    ob_start();
    if (empty($rows)): ?>
        <tr>
            <td colspan="10" class="text-center py-5 text-muted">
                <i class="bi bi-inbox fs-2 d-block mb-2 text-secondary"></i>
                No stock records found for the selected criteria.
            </td>
        </tr>
    <?php else:
        foreach ($rows as $p):
            $saleable = (float)$p['saleable_qty'];
            $packsPerCtn = (float)$p['carton_qty'] > 0 ? (float)$p['carton_qty'] : 1;
            $pcsPerPack  = (float)$p['pack_qty'] > 0 ? (float)$p['pack_qty'] : 1;
            $breakdown = $pharmaOn
                ? pharma_breakdown_product_stock($saleable, $p)
                : breakdown_base_pieces($saleable, $packsPerCtn, $pcsPerPack, $p['major_unit_symbol'] ?? 'Ctn');
            $isLow = ($saleable <= (float)$p['min_stock_level']);
            $pcsPerCtn = ($packsPerCtn * $pcsPerPack) > 0 ? ($packsPerCtn * $pcsPerPack) : 1;
            $itemVal = (float)$p['total_value'];
            if ($itemVal > ($saleable * (float)$p['cost_price'] * 0.9) && $pcsPerCtn > 1) {
                $itemVal = round(($saleable / $pcsPerCtn) * (float)$p['cost_price'], 2);
            } elseif ($itemVal <= 0 && $saleable > 0) {
                $itemVal = round(($saleable / $pcsPerCtn) * (float)$p['cost_price'], 2);
            }
    ?>
        <tr>
            <td class="ps-3 fw-bold text-navy small"><?= htmlspecialchars($p['product_code']) ?></td>
            <td>
                <div class="fw-bold text-dark"><?= htmlspecialchars($p['product_name']) ?></div>
                <?php if ($pharmaOn && (!empty($p['generic_name']) || !empty($p['rack_location']))): ?>
                    <div class="text-muted" style="font-size: 0.72rem;">
                        <?= !empty($p['generic_name']) ? htmlspecialchars($p['generic_name']) : '' ?>
                        <?= (!empty($p['generic_name']) && !empty($p['rack_location'])) ? ' &bull; ' : '' ?>
                        <?= !empty($p['rack_location']) ? 'Rack: ' . htmlspecialchars($p['rack_location']) : '' ?>
                    </div>
                <?php endif; ?>
                <?php if ($pcsPerPack > 1): ?>
                    <small class="text-muted">Pack: 1*<?= (int)$packsPerCtn ?>*<?= (int)$pcsPerPack ?></small>
                <?php else: ?>
                    <small class="text-muted">Pack: 1*<?= (int)$packsPerCtn ?></small>
                <?php endif; ?>
            </td>
            <td><span class="badge bg-light text-dark border"><?= htmlspecialchars((string)$p['category_name']) ?></span></td>
            <td class="text-center fw-bold text-dark"><?= $breakdown['formatted'] ?></td>
            <td class="text-center fw-bold fs-6 <?= $saleable <= 0 ? 'text-danger' : 'text-success' ?>"><?= number_format($saleable) ?></td>
            <td class="text-end"><?= format_currency((float)$p['cost_price']) ?></td>
            <td class="text-end fw-semibold"><?= format_currency((float)$p['wholesale_rate']) ?></td>
            <td class="text-end fw-bold text-navy"><?= format_currency($itemVal) ?></td>
            <td class="text-center">
                <?php if ($saleable <= 0): ?>
                    <span class="badge bg-danger">Out of Stock</span>
                <?php elseif ($isLow): ?>
                    <span class="badge bg-warning text-dark"><i class="bi bi-exclamation-triangle me-1"></i>Low Stock</span>
                <?php else: ?>
                    <span class="badge bg-success-subtle text-success border border-success">In Stock</span>
                <?php endif; ?>
            </td>
            <td class="text-end pe-3">
                <div class="btn-group btn-group-sm">
                    <a href="ledger.php?product_id=<?= $p['id'] ?>" class="btn btn-outline-primary" title="View Stock Movement Audit Trail">
                        <i class="bi bi-journal-text"></i> Ledger
                    </a>
                    <?php if ($canAdjustInv): ?>
                        <a href="adjust.php?product_id=<?= $p['id'] ?>" class="btn btn-outline-warning" title="Perform Stock Adjustment">
                            <i class="bi bi-sliders"></i>
                        </a>
                    <?php endif; ?>
                </div>
            </td>
        </tr>
    <?php endforeach;
    endif;
    return ob_get_clean();
};

if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'rows_html'   => $renderInventoryRows($products),
        'total_rows'  => $totalRows,
        'page'        => $page,
        'per_page'    => $perPage,
        'total_pages' => $totalPages,
    ]);
    exit;
}

$warehouses = db_fetch_all("SELECT id, warehouse_name FROM warehouses WHERE is_active = 1 ORDER BY id ASC");
$categories = db_fetch_all("SELECT id, category_name FROM product_categories ORDER BY category_name ASC");
$suppliers  = db_fetch_all("SELECT id, supplier_name, company_name FROM suppliers WHERE is_active = 1 ORDER BY supplier_name ASC");

require_once INCLUDES_PATH . '/header.php';
require_once INCLUDES_PATH . '/sidebar.php';
require_once INCLUDES_PATH . '/topbar.php';

?>

<div class="content-wrapper">
    <div class="container-fluid">
        <!-- Header -->
        <div class="d-flex justify-content-between align-items-center mb-4">
            <div>
                <h4 class="mb-1 text-navy fw-bold">
                    <i class="bi bi-boxes me-2"></i>Warehouse Inventory & Stock Overview
                </h4>
                <p class="text-muted small mb-0">Real-time carton/pack stock balances, inventory valuation, and stock health alerts</p>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <?php if (has_permission('reports_stock_valuation')): ?>
                    <a href="../reports/stock_valuation.php" class="btn btn-success shadow-sm fw-bold">
                        <i class="bi bi-clipboard-data me-1"></i> Stock &amp; Valuation Report
                    </a>
                <?php endif; ?>
                <?php if (has_permission('inventory_ledger')): ?>
                <a href="ledger.php" class="btn btn-outline-primary shadow-sm">
                    <i class="bi bi-journal-text me-1"></i> Stock Movement Ledger
                </a>
                <?php endif; ?>
                <?php if (has_permission('inventory_import_opening')): ?>
                    <a href="import_stock.php" class="btn btn-outline-success shadow-sm">
                        <i class="bi bi-file-earmark-arrow-up me-1"></i> Import Opening Stock
                    </a>
                <?php endif; ?>
                <?php if (has_permission('inventory_adjust')): ?>
                    <a href="adjust.php" class="btn btn-warning text-dark shadow-sm fw-bold">
                        <i class="bi bi-sliders me-1"></i> Stock Audit / Adjust
                    </a>
                <?php endif; ?>
            </div>
        </div>

        <!-- Metric Cards -->
        <div class="row g-3 mb-4">
            <div class="col-sm-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100 border-start border-primary border-4">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase fw-bold">Total Stock Valuation</div>
                        <div class="fs-4 fw-bold text-navy mt-1"><?= format_currency((float)$stats['total_inventory_valuation']) ?></div>
                        <div class="small text-muted mt-1">Based on purchase cost</div>
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100 border-start border-success border-4">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase fw-bold">Total Active SKUs</div>
                        <div class="fs-4 fw-bold text-dark mt-1"><?= number_format($stats['total_products']) ?></div>
                        <div class="small text-success mt-1"><?= number_format((float)$stats['total_units_in_stock']) ?> total units in warehouse</div>
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100 border-start border-warning border-4">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase fw-bold">Low Stock Warning</div>
                        <div class="fs-4 fw-bold text-warning mt-1"><?= number_format($stats['low_stock_count']) ?></div>
                        <div class="small text-muted mt-1">Below minimum threshold</div>
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100 border-start border-danger border-4">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase fw-bold">Quarantine / Damaged</div>
                        <div class="fs-4 fw-bold text-danger mt-1"><?= format_currency((float)$stats['damaged_stock_valuation']) ?></div>
                        <div class="small text-danger mt-1">Non-saleable stock</div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Filter Card -->
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-body">
                <form method="GET" action="index.php" id="inventoryFilterForm" class="row g-2 align-items-end">
                    <div class="col-md-2">
                        <label class="form-label small fw-bold">Warehouse</label>
                        <select name="warehouse_id" class="form-select form-select-sm">
                            <?php foreach ($warehouses as $wh): ?>
                                <option value="<?= $wh['id'] ?>" <?= $warehouseId === (int)$wh['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($wh['warehouse_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">Company / Supplier</label>
                        <select name="supplier_id" class="form-select form-select-sm">
                            <option value="">-- All Suppliers --</option>
                            <?php foreach ($suppliers as $sup): ?>
                                <option value="<?= $sup['id'] ?>" <?= $supplierId === (int)$sup['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($sup['supplier_name']) ?><?= !empty($sup['company_name']) ? ' (' . htmlspecialchars($sup['company_name']) . ')' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-bold">Category</label>
                        <select name="category_id" class="form-select form-select-sm">
                            <option value="">-- All Categories --</option>
                            <?php foreach ($categories as $cat): ?>
                                <option value="<?= $cat['id'] ?>" <?= $categoryId === (int)$cat['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($cat['category_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">Search Product / SKU</label>
                        <input type="text" name="q" class="form-control form-control-sm" placeholder="Name or code..." value="<?= htmlspecialchars($search) ?>">
                    </div>
                    <div class="col-md-2 d-flex gap-2">
                        <button type="submit" class="btn btn-sm btn-primary flex-grow-1">
                            <i class="bi bi-filter"></i> Filter
                        </button>
                        <a href="index.php" class="btn btn-sm btn-outline-secondary" title="Reset Filters">
                            <i class="bi bi-arrow-counterclockwise"></i>
                        </a>
                    </div>
                </form>
            </div>
        </div>

        <!-- Stock Balances Table (Server-Side Paginated DataTable) -->
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                <span class="fw-bold text-navy">
                    <i class="bi bi-box-seam me-1"></i> Stock Ledger Register (<span id="inventoryTotalBadge"><?= number_format($totalRows) ?></span> Items)
                </span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 dms-server-datatable"
                           data-dt-total="<?= $totalRows ?>"
                           data-dt-page="<?= $page ?>"
                           data-dt-page-length="<?= $perPage ?>"
                           data-dt-sort="<?= htmlspecialchars($sortKey) ?>"
                           data-dt-dir="<?= strtolower($sortDir) ?>"
                           data-dt-search="<?= htmlspecialchars($dtSearch) ?>"
                           data-dt-filter-form="#inventoryFilterForm"
                           data-dt-total-target="#inventoryTotalBadge">
                        <thead class="table-light text-muted small text-uppercase">
                            <tr>
                                <th class="ps-3" data-sort-key="code">SKU</th>
                                <th data-sort-key="name">Product Description</th>
                                <th data-sort-key="category">Category</th>
                                <th class="text-center" data-sort-key="stock">Cartons / Packs / Pcs</th>
                                <th class="text-center" data-sort-key="stock">Total Units</th>
                                <th class="text-end" data-sort-key="cost">Cost (Ctn)</th>
                                <th class="text-end" data-sort-key="wholesale">Wholesale (Ctn)</th>
                                <th class="text-end" data-sort-key="valuation">Valuation</th>
                                <th class="text-center" data-sort-key="status">Status</th>
                                <th class="text-end pe-3">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?= $renderInventoryRows($products) ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<?php
require_once INCLUDES_PATH . '/footer.php';
?>
