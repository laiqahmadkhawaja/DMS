<?php
/**
 * DMS - Pharmaceutical Batch Inventory & Expiry Alerts Manager
 * Active ONLY when `system_features.pharma_mode = 'on'`.
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';
require_once INCLUDES_PATH . '/inventory_functions.php';

require_login();
require_permission('inventory_view');

if (!function_exists('is_pharma_feature_enabled') || !is_pharma_feature_enabled()) {
    set_flash('info', 'Pharmaceutical Batch & Expiry module is disabled on this database.');
    redirect(APP_URL . '/modules/inventory/index.php');
}

$pageTitle = 'Medicine Batches & Expiry Alerts — ' . APP_NAME;
$activeMenu = 'pharma_batches';

// Handle POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = clean_input($_POST['action'] ?? '');

    if ($act === 'quarantine_batch') {
        $batchId = (int)($_POST['batch_id'] ?? 0);
        try {
            $res = pharma_quarantine_expired_batch($batchId, 'Quarantined from Batch Monitor');
            set_flash('success', "Moved {$res['qty_moved']} pcs of <strong>" . e($res['product_name']) . "</strong> (Batch " . e($res['batch_no']) . ") to Expired Stock.");
        } catch (Throwable $e) {
            set_flash('danger', $e->getMessage());
        }
        redirect(APP_URL . '/modules/inventory/batches.php?' . http_build_query($_GET));
    } elseif ($act === 'quarantine_all_expired') {
        require_permission('inventory_adjust');
        $whId = (int)($_POST['warehouse_id'] ?? 0);
        $whSql = $whId > 0 ? " AND warehouse_id = ?" : "";
        $whP = $whId > 0 ? [date('Y-m-d'), $whId] : [date('Y-m-d')];
        $expiredRows = db_fetch_all("
            SELECT id FROM product_batches
            WHERE is_active = 1 AND saleable_qty > 0.001 AND expiry_date <= ? {$whSql}
        ", $whP);
        $movedCnt = 0;
        foreach ($expiredRows as $er) {
            try {
                pharma_quarantine_expired_batch((int)$er['id'], 'Bulk Expired Sweep');
                $movedCnt++;
            } catch (Throwable $ex) {
                // Skip empty/problem batch
            }
        }
        set_flash('success', "Quarantined <strong>{$movedCnt}</strong> expired batch(es) out of saleable stock.");
        redirect(APP_URL . '/modules/inventory/batches.php');
    } elseif ($act === 'create_opening_batch') {
        require_permission('inventory_adjust');
        $productId   = (int)($_POST['product_id'] ?? 0);
        $warehouseId = max(1, (int)($_POST['warehouse_id'] ?? 1));
        $batchNo     = strtoupper(trim(clean_input($_POST['batch_no'] ?? '')));
        $mfgDate     = trim(clean_input($_POST['mfg_date'] ?? ''));
        $expiryDate  = trim(clean_input($_POST['expiry_date'] ?? ''));
        $ctnQty      = max(0, (float)($_POST['carton_qty'] ?? 0));
        $packQty     = max(0, (float)($_POST['pack_qty'] ?? 0));
        $pcsQty      = max(0, (float)($_POST['pcs_qty'] ?? 0));
        $rate        = max(0, (float)($_POST['unit_cost'] ?? 0));

        try {
            if ($productId <= 0 || $batchNo === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $expiryDate)) {
                throw new RuntimeException('Product, Batch #, and valid Expiry Date are required.');
            }
            $prod = db_fetch_one("SELECT * FROM products WHERE id = ? AND is_deleted = 0", [$productId]);
            if (!$prod) {
                throw new RuntimeException('Medicine not found.');
            }
            $ratios = get_product_packaging_ratios($prod);
            $basePieces = calculate_base_pieces($ctnQty, $packQty, $pcsQty, $ratios['packs_per_ctn'], $ratios['pcs_per_pack']);
            if ($basePieces <= 0) {
                throw new RuntimeException('Quantity must be greater than zero.');
            }

            db()->beginTransaction();
            $batchId = pharma_resolve_or_create_batch([
                'product_id'    => $productId,
                'warehouse_id'  => $warehouseId,
                'batch_no'      => $batchNo,
                'mfg_date'      => $mfgDate,
                'expiry_date'   => $expiryDate,
                'purchase_rate' => $rate,
            ]);
            record_stock_movement([
                'product_id'     => $productId,
                'warehouse_id'   => $warehouseId,
                'movement_type'  => 'opening_stock',
                'reference_type' => 'opening',
                'reference_id'   => $batchId,
                'qty_in'         => $basePieces,
                'qty_out'        => 0,
                'unit_cost'      => $rate,
                'remarks'        => "Batch Opening Stock ({$batchNo}, Exp: {$expiryDate})",
                'condition_type' => 'saleable',
                'batch_id'       => $batchId,
                'batch_no'       => $batchNo,
                'mfg_date'       => $mfgDate,
                'expiry_date'    => $expiryDate,
            ]);
            db()->commit();
            set_flash('success', "Batch <strong>" . e($batchNo) . "</strong> added with {$basePieces} base units.");
        } catch (Throwable $e) {
            if (db()->inTransaction()) db()->rollBack();
            set_flash('danger', $e->getMessage());
        }
        redirect(APP_URL . '/modules/inventory/batches.php');
    } elseif ($act === 'load_pakistan_medicines') {
        require_permission('products_create');
        try {
            $res = pharma_import_pakistan_medicines();
            set_flash('success', "Preloaded Medicines Catalog synced: <strong>{$res['inserted']}</strong> added, <strong>{$res['updated']}</strong> updated (Categories: +{$res['categories_created']}, Companies: +{$res['brands_created']}).");
        } catch (Throwable $e) {
            set_flash('danger', 'Catalog import failed: ' . $e->getMessage());
        }
        redirect(APP_URL . '/modules/inventory/batches.php');
    }
}

$warehouseFilter = (int)($_GET['warehouse_id'] ?? 0);
$statusFilter    = clean_input($_GET['status'] ?? 'alerts');
$search          = trim(clean_input($_GET['q'] ?? ''));

$alertsSummary = pharma_get_expiry_alerts($warehouseFilter);
$counts = $alertsSummary['counts'];
$warnDate = date('Y-m-d', strtotime('+' . pharma_expiry_alert_days() . ' days'));
$critDate = date('Y-m-d', strtotime('+' . pharma_critical_alert_days() . ' days'));
$today    = date('Y-m-d');

$where = ["pb.is_active = 1", "p.is_deleted = 0"];
$params = [];

if ($warehouseFilter > 0) {
    $where[] = "pb.warehouse_id = ?";
    $params[] = $warehouseFilter;
}

if ($statusFilter === 'expired') {
    $where[] = "pb.saleable_qty > 0.001 AND pb.expiry_date <= ?";
    $params[] = $today;
} elseif ($statusFilter === 'critical') {
    $where[] = "pb.saleable_qty > 0.001 AND pb.expiry_date > ? AND pb.expiry_date <= ?";
    $params[] = $today;
    $params[] = $critDate;
} elseif ($statusFilter === 'near_expiry') {
    $where[] = "pb.saleable_qty > 0.001 AND pb.expiry_date > ? AND pb.expiry_date <= ?";
    $params[] = $critDate;
    $params[] = $warnDate;
} elseif ($statusFilter === 'alerts') {
    $where[] = "pb.saleable_qty > 0.001 AND pb.expiry_date <= ?";
    $params[] = $warnDate;
} elseif ($statusFilter === 'valid') {
    $where[] = "pb.saleable_qty > 0.001 AND pb.expiry_date > ?";
    $params[] = $warnDate;
} elseif ($statusFilter === 'quarantined') {
    $where[] = "pb.expired_qty > 0.001";
} else {
    $where[] = "(pb.saleable_qty > 0.001 OR pb.damaged_qty > 0.001 OR pb.expired_qty > 0.001)";
}

if ($search !== '') {
    $like = '%' . $search . '%';
    $where[] = "(p.product_name LIKE ? OR p.generic_name LIKE ? OR p.product_code LIKE ? OR pb.batch_no LIKE ? OR p.rack_location LIKE ?)";
    array_push($params, $like, $like, $like, $like, $like);
}

$batches = db_fetch_all("
    SELECT
        pb.*,
        p.product_code, p.product_name, p.generic_name, p.rack_location,
        p.carton_qty, p.pack_qty, p.is_narcotic, p.rx_required,
        w.warehouse_name, s.supplier_name,
        DATEDIFF(pb.expiry_date, CURDATE()) AS days_left
    FROM product_batches pb
    JOIN products p ON p.id = pb.product_id
    LEFT JOIN warehouses w ON w.id = pb.warehouse_id
    LEFT JOIN suppliers s ON s.id = pb.supplier_id
    WHERE " . implode(' AND ', $where) . "
    ORDER BY pb.expiry_date ASC, p.product_name ASC
    LIMIT 400
", $params);

$warehouses = db_fetch_all("SELECT id, warehouse_name FROM warehouses WHERE is_active = 1 ORDER BY id ASC");
$allMedicines = db_fetch_all("SELECT id, product_code, product_name, generic_name, purchase_piece_rate, purchase_rate, carton_qty, pack_qty FROM products WHERE is_deleted = 0 AND is_active = 1 ORDER BY product_name ASC LIMIT 3500");
$medCount = count($allMedicines);
$catalogSeeded = get_setting('pharma_catalog_seeded', '0') === '1';

require_once INCLUDES_PATH . '/header.php';
require_once INCLUDES_PATH . '/sidebar.php';
require_once INCLUDES_PATH . '/topbar.php';
?>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3 pb-2 border-bottom">
    <div>
        <h5 class="mb-0 fw-bold text-navy"><i class="bi bi-capsule-pill me-2 text-danger"></i>Medicine Batches &amp; Expiry Alerts</h5>
        <small class="text-muted">FEFO batch ledger, near-expiry warnings (<?= pharma_expiry_alert_days() ?>d), expired quarantine &amp; preloaded medicines</small>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <?php if (has_permission('products_create') && !$catalogSeeded): ?>
        <form method="POST" class="d-inline" onsubmit="return confirm('Load 3,050 Pakistan Medicines into Product Catalog (zero stock, duplicate-safe)?');">
            <input type="hidden" name="action" value="load_pakistan_medicines">
            <button type="submit" class="btn btn-sm btn-outline-success fw-semibold">
                <i class="bi bi-database-add me-1"></i> Load 3,050 Medicines Catalog
            </button>
        </form>
        <?php endif; ?>
        <?php if (has_permission('inventory_adjust')): ?>
        <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#modalAddBatch">
            <i class="bi bi-plus-circle me-1"></i> Add Batch Stock
        </button>
        <?php if ($counts['expired_batches'] > 0): ?>
        <form method="POST" class="d-inline" onsubmit="return confirm('Move ALL <?= (int)$counts['expired_batches'] ?> expired batch(es) out of saleable stock into Expired Quarantine?');">
            <input type="hidden" name="action" value="quarantine_all_expired">
            <input type="hidden" name="warehouse_id" value="<?= $warehouseFilter ?>">
            <button type="submit" class="btn btn-sm btn-danger fw-bold">
                <i class="bi bi-shield-exclamation me-1"></i> Quarantine All Expired (<?= (int)$counts['expired_batches'] ?>)
            </button>
        </form>
        <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<!-- KPI Summary Strip -->
<div class="row g-2 mb-3">
    <div class="col-md-3 col-6">
        <a href="?status=expired&warehouse_id=<?= $warehouseFilter ?>" class="text-decoration-none">
            <div class="card-dms p-3 border-start border-4 border-danger">
                <div class="text-muted small fw-semibold text-uppercase">Already Expired (Saleable)</div>
                <h4 class="mb-0 fw-bold text-danger mt-1"><?= (int)$counts['expired_batches'] ?> Batches</h4>
                <small class="text-muted"><?= number_format((float)$counts['expired_qty']) ?> units (<?= format_currency((float)$counts['expired_value']) ?>)</small>
            </div>
        </a>
    </div>
    <div class="col-md-3 col-6">
        <a href="?status=critical&warehouse_id=<?= $warehouseFilter ?>" class="text-decoration-none">
            <div class="card-dms p-3 border-start border-4 border-warning">
                <div class="text-muted small fw-semibold text-uppercase">Critical (&le; <?= pharma_critical_alert_days() ?> Days)</div>
                <h4 class="mb-0 fw-bold text-warning-emphasis mt-1"><?= (int)$counts['critical_batches'] ?> Batches</h4>
                <small class="text-muted">Priority dispatch / return</small>
            </div>
        </a>
    </div>
    <div class="col-md-3 col-6">
        <a href="?status=near_expiry&warehouse_id=<?= $warehouseFilter ?>" class="text-decoration-none">
            <div class="card-dms p-3 border-start border-4 border-info">
                <div class="text-muted small fw-semibold text-uppercase">Near Expiry (&le; <?= pharma_expiry_alert_days() ?> Days)</div>
                <h4 class="mb-0 fw-bold text-info mt-1"><?= (int)$counts['near_expiry_batches'] ?> Batches</h4>
                <small class="text-muted">Early clearance watch</small>
            </div>
        </a>
    </div>
    <div class="col-md-3 col-6">
        <a href="?status=quarantined&warehouse_id=<?= $warehouseFilter ?>" class="text-decoration-none">
            <div class="card-dms p-3 border-start border-4 border-secondary">
                <div class="text-muted small fw-semibold text-uppercase">Expired Quarantine Bucket</div>
                <h4 class="mb-0 fw-bold text-dark mt-1"><?= (int)$counts['quarantined_batches'] ?> Batches</h4>
                <small class="text-muted"><?= number_format((float)$counts['quarantined_qty']) ?> units locked</small>
            </div>
        </a>
    </div>
</div>

<!-- Filters -->
<div class="card-dms p-2 mb-3">
    <form method="GET" class="row g-2 align-items-center">
        <div class="col-md-4">
            <input type="text" name="q" class="form-control form-control-sm" value="<?= e($search) ?>" placeholder="Search medicine, salt/generic, batch #, rack...">
        </div>
        <div class="col-md-3">
            <select name="status" class="form-select form-select-sm" onchange="this.form.submit()">
                <option value="alerts" <?= $statusFilter === 'alerts' ? 'selected' : '' ?>>All Expiry Alerts (Expired + Near Exp)</option>
                <option value="expired" <?= $statusFilter === 'expired' ? 'selected' : '' ?>>Already Expired Only</option>
                <option value="critical" <?= $statusFilter === 'critical' ? 'selected' : '' ?>>Critical (&le; <?= pharma_critical_alert_days() ?> Days)</option>
                <option value="near_expiry" <?= $statusFilter === 'near_expiry' ? 'selected' : '' ?>>Near Expiry (&le; <?= pharma_expiry_alert_days() ?> Days)</option>
                <option value="valid" <?= $statusFilter === 'valid' ? 'selected' : '' ?>>Valid / Safe Stock Only</option>
                <option value="quarantined" <?= $statusFilter === 'quarantined' ? 'selected' : '' ?>>Quarantined (Expired Bucket)</option>
                <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>All Active Batches</option>
            </select>
        </div>
        <div class="col-md-3">
            <select name="warehouse_id" class="form-select form-select-sm" onchange="this.form.submit()">
                <option value="0">All Warehouses</option>
                <?php foreach ($warehouses as $w): ?>
                    <option value="<?= (int)$w['id'] ?>" <?= $warehouseFilter === (int)$w['id'] ? 'selected' : '' ?>><?= e($w['warehouse_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <button type="submit" class="btn btn-sm btn-primary w-100">Filter</button>
        </div>
    </form>
</div>

<!-- Batches Table -->
<div class="card-dms">
    <div class="card-dms-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-list-ul me-1"></i> Batch Inventory (<?= count($batches) ?> Batches)</span>
        <small class="text-muted">Billing Policy: <strong><?= pharma_expired_sale_policy() === 'block' ? 'Strict Block on Expired' : 'Allow with Warning' ?></strong> | Catalog: <?= $medCount ?> items</small>
    </div>
    <div class="table-responsive">
        <table class="table table-compact table-hover align-middle mb-0 dms-datatable">
            <thead class="table-fmcg-header">
                <tr>
                    <th>Medicine / Salt</th>
                    <th>Batch #</th>
                    <th>Mfg / Expiry</th>
                    <th>Expiry Status</th>
                    <th class="text-end">Saleable Qty</th>
                    <th class="text-end">Quarantined Exp</th>
                    <th>Rack / Warehouse</th>
                    <th class="text-end" data-orderable="false">Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($batches)): ?>
                    <tr>
                        <td colspan="8" class="text-center py-4 text-muted">
                            No batches match the selected filter.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($batches as $b):
                        $cls = pharma_classify_expiry((string)$b['expiry_date']);
                        $ratios = get_product_packaging_ratios($b);
                        $bkSale = breakdown_base_pieces((float)$b['saleable_qty'], $ratios['packs_per_ctn'], $ratios['pcs_per_pack']);
                    ?>
                    <tr>
                        <td>
                            <div class="fw-bold text-dark">
                                <?= e($b['product_name']) ?>
                                <?php if (!empty($b['is_narcotic'])): ?><span class="badge bg-danger ms-1" style="font-size:9px;">Narcotic</span><?php endif; ?>
                                <?php if (!empty($b['rx_required'])): ?><span class="badge bg-info-subtle text-dark border ms-1" style="font-size:9px;">Rx</span><?php endif; ?>
                            </div>
                            <small class="text-muted"><?= e($b['product_code']) ?><?= !empty($b['generic_name']) ? ' &bull; ' . e($b['generic_name']) : '' ?></small>
                        </td>
                        <td><span class="badge bg-light text-dark border font-monospace"><?= e($b['batch_no']) ?></span></td>
                        <td data-sort="<?= e($b['expiry_date']) ?>">
                            <div class="fw-semibold text-dark">Exp: <?= format_date((string)$b['expiry_date']) ?></div>
                            <?php if (!empty($b['mfg_date'])): ?>
                                <small class="text-muted">Mfg: <?= format_date((string)$b['mfg_date']) ?></small>
                            <?php endif; ?>
                        </td>
                        <td><span class="badge <?= e($cls['badge_class']) ?>"><?= e($cls['label']) ?></span></td>
                        <td class="text-end fw-bold" data-sort="<?= (float)$b['saleable_qty'] ?>">
                            <div><?= e($bkSale['formatted']) ?></div>
                            <small class="text-muted"><?= number_format((float)$b['saleable_qty']) ?> base</small>
                        </td>
                        <td class="text-end text-danger fw-semibold" data-sort="<?= (float)$b['expired_qty'] ?>">
                            <?= (float)$b['expired_qty'] > 0 ? number_format((float)$b['expired_qty']) : '-' ?>
                        </td>
                        <td class="small">
                            <div><?= e($b['warehouse_name'] ?: 'Main') ?></div>
                            <?php if (!empty($b['rack_location'])): ?>
                                <small class="text-muted">Rack: <?= e($b['rack_location']) ?></small>
                            <?php endif; ?>
                        </td>
                        <td class="text-end text-nowrap">
                            <?php if (has_permission('inventory_adjust') && (float)$b['saleable_qty'] > 0.001 && $cls['status'] === 'expired'): ?>
                            <form method="POST" class="d-inline" onsubmit="return confirm('Move this expired batch out of saleable stock?');">
                                <input type="hidden" name="action" value="quarantine_batch">
                                <input type="hidden" name="batch_id" value="<?= (int)$b['id'] ?>">
                                <button type="submit" class="btn btn-xs btn-outline-danger py-0 px-2">Move to Expired</button>
                            </form>
                            <?php elseif (has_permission('purchase_returns_create') && ((float)$b['expired_qty'] > 0 || $cls['status'] !== 'ok')): ?>
                            <a href="<?= APP_URL ?>/modules/purchase_returns/create.php" class="btn btn-xs btn-outline-secondary py-0 px-2">Vendor Return</a>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Modal: Add Opening Batch Stock -->
<div class="modal fade" id="modalAddBatch" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" class="modal-content">
            <input type="hidden" name="action" value="create_opening_batch">
            <div class="modal-header bg-navy text-white py-2">
                <h6 class="modal-title fw-bold"><i class="bi bi-plus-circle me-1"></i> Add Medicine Batch &amp; Expiry</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-2">
                    <label class="form-label small fw-bold">Medicine / Product *</label>
                    <select name="product_id" class="form-select form-select-sm" required>
                        <option value="">-- Select Medicine --</option>
                        <?php foreach ($allMedicines as $am): ?>
                            <option value="<?= (int)$am['id'] ?>">
                                <?= e($am['product_name']) ?> (<?= e($am['product_code']) ?>)<?= !empty($am['generic_name']) ? ' - ' . e($am['generic_name']) : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-6">
                        <label class="form-label small fw-bold">Warehouse</label>
                        <select name="warehouse_id" class="form-select form-select-sm">
                            <?php foreach ($warehouses as $w): ?>
                                <option value="<?= (int)$w['id'] ?>"><?= e($w['warehouse_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-bold">Batch Number *</label>
                        <input type="text" name="batch_no" class="form-control form-control-sm text-uppercase" placeholder="e.g. BT-2026-A1" required>
                    </div>
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-6">
                        <label class="form-label small fw-bold">Mfg Date</label>
                        <input type="date" name="mfg_date" class="form-control form-control-sm">
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-bold">Expiry Date *</label>
                        <input type="date" name="expiry_date" class="form-control form-control-sm" required>
                    </div>
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-4">
                        <label class="form-label small fw-bold">Boxes / Ctn</label>
                        <input type="number" step="1" min="0" name="carton_qty" class="form-control form-control-sm" value="0">
                    </div>
                    <div class="col-4">
                        <label class="form-label small fw-bold">Packs / Strips</label>
                        <input type="number" step="1" min="0" name="pack_qty" class="form-control form-control-sm" value="0">
                    </div>
                    <div class="col-4">
                        <label class="form-label small fw-bold">Base Pcs/Tabs</label>
                        <input type="number" step="1" min="0" name="pcs_qty" class="form-control form-control-sm" value="0">
                    </div>
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-bold">Unit Cost (Per Base Unit)</label>
                    <input type="number" step="0.01" min="0" name="unit_cost" class="form-control form-control-sm" value="0.00">
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-sm btn-primary fw-bold">Save Batch Stock</button>
            </div>
        </form>
    </div>
</div>

<?php require_once INCLUDES_PATH . '/footer.php'; ?>
