<?php
/**
 * DMS - Products & Pricing Catalog
 */

require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/inventory_functions.php';
require_permission('products_view');

$pageTitle = 'Products & Pricing Catalog — ' . APP_NAME;
$activeMenu = 'products';

$search = clean_input($_GET['search'] ?? '');
$dtSearch = clean_input($_GET['dt_search'] ?? '');
$combinedSearch = trim($search . ' ' . $dtSearch);
$categoryFilter = (int)($_GET['category_id'] ?? 0);
$supplierFilter = (int)($_GET['supplier_id'] ?? 0);
$statusFilter = clean_input($_GET['status'] ?? 'all');

$allowedLengths = [25, 50, 100, 250];
$perPage = (int)($_GET['dt_len'] ?? 25);
if (!in_array($perPage, $allowedLengths, true)) {
    $perPage = 25;
}
$page = max(1, (int)($_GET['dt_page'] ?? 1));

$sortMap = [
    'code'      => 'p.product_code',
    'name'      => 'p.product_name',
    'supplier'  => 's.supplier_name',
    'category'  => 'c.category_name',
    'packing'   => '(p.carton_qty * p.pack_qty)',
    'cost'      => 'COALESCE(NULLIF(p.purchase_carton_rate, 0), p.purchase_rate)',
    'wholesale' => 'COALESCE(NULLIF(p.carton_rate, 0), p.wholesale_rate)',
    'stock'     => 'COALESCE(sb.saleable_qty, 0)',
    'status'    => 'p.is_active',
];
$sortKey = clean_input($_GET['dt_sort'] ?? '');
$sortDir = strtolower(clean_input($_GET['dt_dir'] ?? 'asc')) === 'desc' ? 'DESC' : 'ASC';
$orderBy = isset($sortMap[$sortKey])
    ? ($sortMap[$sortKey] . ' ' . $sortDir . ', p.id ASC')
    : 's.supplier_name ASC, c.category_name ASC, p.product_name ASC';

$fromAndWhere = "
    FROM products p
    JOIN product_categories c ON c.id = p.category_id
    LEFT JOIN brands b ON b.id = p.brand_id
    LEFT JOIN suppliers s ON s.id = p.supplier_id
    JOIN units u ON u.id = p.base_unit_id
    WHERE p.is_deleted = 0
";
$params = [];

if ($combinedSearch !== '') {
    $rawTokens = preg_split('/\s+/', $combinedSearch);
    $tokens = array_filter(array_unique($rawTokens));
    foreach ($tokens as $token) {
        $cleanToken = trim($token, "()[]{}.,-_#");
        if ($cleanToken === '') {
            $cleanToken = $token;
        }
        $fromAndWhere .= " AND (
            p.product_name LIKE ? 
            OR COALESCE(p.generic_name, '') LIKE ?
            OR p.product_code LIKE ? 
            OR p.barcode LIKE ? 
            OR p.packing_description LIKE ? 
            OR b.brand_name LIKE ? 
            OR c.category_name LIKE ? 
            OR s.supplier_name LIKE ?
        )";
        $like = "%{$cleanToken}%";
        array_push($params, $like, $like, $like, $like, $like, $like, $like, $like);
    }
}

if ($categoryFilter > 0) {
    $fromAndWhere .= " AND p.category_id = ?";
    $params[] = $categoryFilter;
}

if ($supplierFilter > 0) {
    $fromAndWhere .= " AND p.supplier_id = ?";
    $params[] = $supplierFilter;
}

if ($statusFilter === 'active') {
    $fromAndWhere .= " AND p.is_active = 1";
} elseif ($statusFilter === 'inactive') {
    $fromAndWhere .= " AND p.is_active = 0";
}

$totalRows = (int)db_fetch_val("SELECT COUNT(p.id) {$fromAndWhere}", $params);
$totalPages = max(1, (int)ceil($totalRows / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$sql = "
    SELECT 
        p.*, 
        c.category_name, 
        s.supplier_name,
        u.symbol as unit_symbol,
        u.unit_name as unit_name,
        COALESCE(sb.saleable_qty, 0) as saleable_qty,
        COALESCE(sb.damaged_qty, 0) as damaged_qty,
        COALESCE(sb.total_qty, 0) as total_qty,
        COALESCE(sb.total_value, 0) as total_stock_value
    " . str_replace(
        "    WHERE p.is_deleted = 0",
        "    LEFT JOIN stock_balances sb ON sb.product_id = p.id AND sb.warehouse_id = 1\n    WHERE p.is_deleted = 0",
        $fromAndWhere
    ) . "
    ORDER BY {$orderBy}
    LIMIT {$perPage} OFFSET {$offset}
";
$products = db_fetch_all($sql, $params);

$pharmaOn = function_exists('is_pharma_feature_enabled') && is_pharma_feature_enabled();
$canEditProduct = has_permission('products_edit');
$canDeleteProduct = has_permission('products_delete');

$renderProductRows = static function (array $rows) use ($pharmaOn, $canEditProduct, $canDeleteProduct): string {
    ob_start();
    if (empty($rows)): ?>
        <tr>
            <td colspan="10" class="text-center py-4 text-muted">
                <i class="bi bi-inbox fs-4 d-block text-secondary mb-1"></i>
                No products found in catalog. Click "Add Product" or "Import / Export Excel" to populate inventory items.
            </td>
        </tr>
    <?php else:
        foreach ($rows as $p):
            $packsPerCtn = (float)$p['carton_qty'] > 0 ? (float)$p['carton_qty'] : 1;
            $pcsPerPack  = (float)$p['pack_qty'] > 0 ? (float)$p['pack_qty'] : 1;
            $totalPcsPerCtn = $packsPerCtn * $pcsPerPack;
            $uLbl = $pharmaOn ? pharma_product_unit_labels($p) : ['major' => 'Ctn', 'mid' => 'Pck', 'base' => 'Pcs'];
            $stkBk = $pharmaOn
                ? pharma_breakdown_product_stock((float)$p['saleable_qty'], $p)
                : breakdown_base_pieces((float)$p['saleable_qty'], $packsPerCtn, $pcsPerPack, $p['unit_symbol'] ?? 'Ctn');
            $isOutOfStock = (float)$p['saleable_qty'] <= 0;
            $isLowStock   = ((float)$p['saleable_qty'] <= (float)$p['min_stock_level']);
    ?>
        <tr>
            <td><span class="badge bg-light text-dark border font-monospace"><?= e($p['product_code']) ?></span></td>
            <td>
                <div class="fw-semibold text-dark">
                    <?= e($p['product_name']) ?>
                    <?php if ($pharmaOn): ?>
                        <?php if (!empty($p['is_narcotic'])): ?><span class="badge bg-danger ms-1" style="font-size:9px;">Narcotic</span><?php endif; ?>
                        <?php if (!empty($p['rx_required'])): ?><span class="badge bg-info-subtle text-dark border ms-1" style="font-size:9px;">Rx</span><?php endif; ?>
                    <?php endif; ?>
                </div>
                <?php if ($pharmaOn && (!empty($p['generic_name']) || !empty($p['rack_location']))): ?>
                    <div class="text-muted" style="font-size: 0.72rem;">
                        <?= !empty($p['generic_name']) ? e($p['generic_name']) : '' ?>
                        <?= (!empty($p['generic_name']) && !empty($p['rack_location'])) ? ' &bull; ' : '' ?>
                        <?= !empty($p['rack_location']) ? 'Rack: ' . e($p['rack_location']) : '' ?>
                    </div>
                <?php endif; ?>
                <?php if (!empty($p['barcode']) && $p['barcode'] !== $p['product_code']): ?>
                    <small class="text-muted"><i class="bi bi-upc me-1"></i><?= e($p['barcode']) ?></small>
                <?php endif; ?>
            </td>
            <td>
                <span class="badge bg-primary-subtle text-primary border border-primary-subtle">
                    <i class="bi bi-building me-1"></i><?= e($p['supplier_name'] ?: 'General') ?>
                </span>
            </td>
            <td><span class="badge bg-secondary-subtle text-dark border"><?= e($p['category_name']) ?></span></td>
            <td class="text-center small">
                <?php if (!empty($p['packing_description'])): ?>
                    <span class="badge bg-dark-subtle text-dark font-monospace mb-1"><?= e($p['packing_description']) ?></span>
                <?php endif; ?>
                <?php if ($pcsPerPack > 1): ?>
                    <div class="text-muted" style="font-size: 0.72rem;"><?= format_qty($packsPerCtn) ?> <?= e($uLbl['mid']) ?> &times; <?= format_qty($pcsPerPack) ?> <?= e($uLbl['base']) ?> (<?= number_format($totalPcsPerCtn) ?> <?= e($uLbl['base']) ?>/<?= e($uLbl['major']) ?>)</div>
                <?php else: ?>
                    <div class="text-muted" style="font-size: 0.72rem;">1 <?= e($uLbl['major']) ?> = <?= format_qty($packsPerCtn) ?> <?= e($uLbl['base']) ?></div>
                <?php endif; ?>
            </td>
            <td class="text-end small">
                <div><?= format_currency((float)($p['purchase_carton_rate'] ?? 0) > 0 ? $p['purchase_carton_rate'] : $p['purchase_rate']) ?> <span class="text-muted" style="font-size:0.7rem;">/<?= e($uLbl['major']) ?></span></div>
                <?php if ((float)($p['purchase_piece_rate'] ?? 0) > 0): ?>
                    <div class="text-muted" style="font-size:0.7rem;"><?= format_currency($p['purchase_piece_rate']) ?> /<?= e($uLbl['base']) ?></div>
                <?php endif; ?>
            </td>
            <td class="text-end">
                <div class="fw-bold text-navy"><?= format_currency((float)($p['carton_rate'] ?? 0) > 0 ? $p['carton_rate'] : $p['wholesale_rate']) ?> <span class="text-muted fw-normal" style="font-size:0.7rem;">/<?= e($uLbl['major']) ?></span></div>
                <?php if ((float)($p['piece_rate'] ?? 0) > 0): ?>
                    <div class="text-secondary small" style="font-size:0.75rem;"><?= format_currency($p['piece_rate']) ?> /<?= e($uLbl['base']) ?></div>
                <?php endif; ?>
            </td>
            <td class="text-end">
                <span class="badge bg-<?= $isOutOfStock ? 'secondary' : ($isLowStock ? 'warning' : 'success') ?>-subtle text-<?= $isOutOfStock ? 'dark' : ($isLowStock ? 'warning-emphasis' : 'success') ?> border" title="<?= number_format((float)$p['saleable_qty']) ?> Total <?= e($uLbl['base']) ?>">
                    <?= $stkBk['formatted'] ?>
                </span>
                <?php if (!$isOutOfStock && $totalPcsPerCtn > 1): ?>
                    <div class="text-muted" style="font-size:0.7rem;"><?= number_format((float)$p['saleable_qty']) ?> <?= e($uLbl['base']) ?></div>
                <?php endif; ?>
            </td>
            <td class="text-center">
                <span class="badge bg-<?= $p['is_active'] ? 'success' : 'secondary' ?>-subtle text-<?= $p['is_active'] ? 'success' : 'dark' ?> border">
                    <?= $p['is_active'] ? 'Active' : 'Inactive' ?>
                </span>
            </td>
            <td class="text-end">
                <?php if ($canEditProduct): ?>
                <a href="<?= APP_URL ?>/modules/products/edit.php?id=<?= $p['id'] ?>" class="btn btn-xs btn-outline-secondary py-0 px-2" title="Edit Product">
                    <i class="bi bi-pencil"></i>
                </a>
                <?php endif; ?>
                <?php if ($canDeleteProduct): ?>
                <a href="javascript:void(0)" onclick="dmsConfirm('Are you sure you want to remove this product from active catalog?', function(){ window.location.href='<?= APP_URL ?>/modules/products/delete.php?id=<?= $p['id'] ?>'; })" class="btn btn-xs btn-outline-danger py-0 px-2" title="Delete Product">
                    <i class="bi bi-trash"></i>
                </a>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach;
    endif;
    return ob_get_clean();
};

if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'rows_html'   => $renderProductRows($products),
        'total_rows'  => $totalRows,
        'page'        => $page,
        'per_page'    => $perPage,
        'total_pages' => $totalPages,
    ]);
    exit;
}

$categories = db_fetch_all("SELECT id, category_name FROM product_categories WHERE is_deleted = 0 AND is_active = 1 ORDER BY category_name ASC");
$suppliers  = db_fetch_all("SELECT id, supplier_name FROM suppliers WHERE is_active = 1 ORDER BY supplier_name ASC");
$units = db_fetch_all("SELECT id, unit_name, symbol FROM units WHERE is_deleted = 0 AND is_active = 1 ORDER BY id ASC");

require_once INCLUDES_PATH . '/header.php';
require_once INCLUDES_PATH . '/sidebar.php';
require_once INCLUDES_PATH . '/topbar.php';
?>

<div class="d-flex align-items-center justify-content-between mb-3 pb-2 border-bottom">
    <div>
        <h5 class="mb-0 fw-bold text-dark"><i class="bi bi-tag me-2 text-primary"></i>Product Catalog & Pricing</h5>
        <small class="text-muted">Master product list with carton packing, purchase/wholesale rates, and real-time stock</small>
    </div>
    <div class="d-flex gap-2">
        <?php if (function_exists('is_pharma_feature_enabled') && is_pharma_feature_enabled() && has_permission('inventory_view')): ?>
        <a href="<?= APP_URL ?>/modules/inventory/batches.php" class="btn btn-sm btn-outline-danger">
            <i class="bi bi-capsule-pill me-1"></i> Batches &amp; Expiry
        </a>
        <?php endif; ?>
        <?php if (has_permission('products_import')): ?>
        <a href="<?= APP_URL ?>/modules/products/import.php" class="btn btn-sm btn-outline-success">
            <i class="bi bi-file-earmark-excel me-1"></i> Import / Export Excel
        </a>
        <?php endif; ?>
        <?php if (has_permission('products_bulk_prices')): ?>
        <a href="<?= APP_URL ?>/modules/products/bulk_prices.php" class="btn btn-sm btn-outline-success">
            <i class="bi bi-currency-dollar me-1"></i> Bulk Price Setting
        </a>
        <?php endif; ?>
        <?php if (has_any_permission(['products_bulk_prices', 'masters_brands', 'masters_categories'])): ?>
        <div class="btn-group">
            <button type="button" class="btn btn-sm btn-outline-primary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">
                <i class="bi bi-pencil-square me-1"></i> Bulk Updaters
            </button>
            <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                <?php if (has_permission('products_bulk_prices')): ?>
                <li>
                    <a class="dropdown-item" href="<?= APP_URL ?>/modules/products/bulk_prices.php">
                        <i class="bi bi-currency-dollar text-success me-2"></i> Bulk Price &amp; Rates Setting
                    </a>
                </li>
                <li><hr class="dropdown-divider"></li>
                <?php endif; ?>
                <?php if (has_permission('masters_brands')): ?>
                <li>
                    <a class="dropdown-item" href="<?= APP_URL ?>/modules/brands/bulk_update.php">
                        <i class="bi bi-bookmark-star-fill text-warning me-2"></i> Bulk Brand Updater
                    </a>
                </li>
                <?php endif; ?>
                <?php if (has_permission('masters_categories')): ?>
                <li>
                    <a class="dropdown-item" href="<?= APP_URL ?>/modules/categories/bulk_update.php">
                        <i class="bi bi-tags-fill text-info me-2"></i> Bulk Category Updater
                    </a>
                </li>
                <?php endif; ?>
            </ul>
        </div>
        <?php endif; ?>
        <?php if (has_permission('masters_categories')): ?>
        <a href="<?= APP_URL ?>/modules/categories/index.php" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-tags me-1"></i> Manage Categories
        </a>
        <?php endif; ?>
        <?php if (has_permission('masters_brands')): ?>
        <a href="<?= APP_URL ?>/modules/brands/index.php" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-bookmark-star me-1"></i> Manage Brands
        </a>
        <?php endif; ?>
        <?php if (has_permission('products_create')): ?>
        <a href="<?= APP_URL ?>/modules/products/create.php" class="btn btn-sm btn-primary">
            <i class="bi bi-plus-lg me-1"></i> Add Product (Ctrl+N)
        </a>
        <?php endif; ?>
    </div>
</div>

<!-- Search & Filter Bar -->
<div class="card-dms p-2 mb-3">
    <form method="GET" action="<?= APP_URL ?>/modules/products/index.php" id="productsFilterForm" class="row g-2 align-items-center">
        <div class="col-md-3">
            <div class="input-group input-group-sm">
                <span class="input-group-text bg-light"><i class="bi bi-search"></i></span>
                <input type="text" name="search" class="form-control dms-search-input" value="<?= e($search) ?>" placeholder="Search product, SKU... (F2)">
            </div>
        </div>
        <div class="col-md-3">
            <select name="supplier_id" class="form-select form-select-sm" onchange="this.form.submit()">
                <option value="0">All Companies / Suppliers</option>
                <?php foreach ($suppliers as $sup): ?>
                    <option value="<?= $sup['id'] ?>" <?= $sup['id'] == $supplierFilter ? 'selected' : '' ?>>
                        <?= e($sup['supplier_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-3">
            <select name="category_id" class="form-select form-select-sm" onchange="this.form.submit()">
                <option value="0">All Categories</option>
                <?php foreach ($categories as $cat): ?>
                    <option value="<?= $cat['id'] ?>" <?= $cat['id'] == $categoryFilter ? 'selected' : '' ?>>
                        <?= e($cat['category_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <select name="status" class="form-select form-select-sm" onchange="this.form.submit()">
                <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>All Statuses</option>
                <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active Only</option>
                <option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>Inactive Only</option>
            </select>
        </div>
        <div class="col-md-1">
            <button type="submit" class="btn btn-sm btn-outline-secondary w-100">Filter</button>
        </div>
        <?php if ($search !== '' || $categoryFilter > 0 || $supplierFilter > 0 || $statusFilter !== 'all'): ?>
            <div class="col-md-12 text-end">
                <a href="<?= APP_URL ?>/modules/products/index.php" class="btn btn-sm btn-link text-decoration-none text-muted py-0">Clear Filters</a>
            </div>
        <?php endif; ?>
    </form>
</div>

<!-- Products Table (Server-Side Paginated DataTable) -->
<div class="card-dms">
    <div class="card-dms-header">
        <span><i class="bi bi-box-seam me-1"></i> Products Catalog (<span id="productsTotalBadge"><?= number_format($totalRows) ?></span> Total)</span>
    </div>
    <div class="table-responsive">
        <table class="table table-compact mb-0 dms-server-datatable"
               data-dt-total="<?= $totalRows ?>"
               data-dt-page="<?= $page ?>"
               data-dt-page-length="<?= $perPage ?>"
               data-dt-sort="<?= e($sortKey) ?>"
               data-dt-dir="<?= strtolower($sortDir) ?>"
               data-dt-search="<?= e($dtSearch) ?>"
               data-dt-filter-form="#productsFilterForm"
               data-dt-total-target="#productsTotalBadge">
            <thead class="table-fmcg-header">
                <tr>
                    <th style="width: 95px;" data-sort-key="code">SKU / Code</th>
                    <th data-sort-key="name">Product Name</th>
                    <th data-sort-key="supplier">Company / Supplier</th>
                    <th data-sort-key="category">Category</th>
                    <th class="text-center" data-sort-key="packing">Packing / Ratio</th>
                    <th class="text-end" data-sort-key="cost">Cost Rate</th>
                    <th class="text-end" data-sort-key="wholesale">Wholesale Rate</th>
                    <th class="text-end" data-sort-key="stock">In Stock</th>
                    <th class="text-center" style="width: 75px;" data-sort-key="status">Status</th>
                    <th class="text-end" style="width: 95px;">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?= $renderProductRows($products) ?>
            </tbody>
        </table>
    </div>
</div>

<?php
require_once INCLUDES_PATH . '/footer.php';
?>
