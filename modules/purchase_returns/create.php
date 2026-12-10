<?php
/**
 * DMS - Vendor / Purchase Returns - Create Return Voucher
 * Supports:
 *   1. GRN-Wise Return (select a posted GRN and return specific received items)
 *   2. Direct Vendor Return (select supplier & warehouse, auto-matches latest purchased rates)
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';
require_once INCLUDES_PATH . '/inventory_functions.php';
require_once INCLUDES_PATH . '/accounting_functions.php';

require_login();
require_permission('purchase_returns_create');

$preGrnId      = isset($_GET['grn_id']) ? (int)$_GET['grn_id'] : 0;
$preSupplierId = isset($_GET['supplier_id']) ? (int)$_GET['supplier_id'] : 0;

$preGrn = null;
if ($preGrnId > 0) {
    $preGrn = db_fetch_one("
        SELECT gr.*, s.supplier_name, s.supplier_code, s.current_balance, w.warehouse_name
        FROM goods_receipts gr
        JOIN suppliers s ON gr.supplier_id = s.id
        LEFT JOIN warehouses w ON gr.warehouse_id = w.id
        WHERE gr.id = ? AND gr.status = 'posted'
    ", [$preGrnId]);
    if ($preGrn) {
        $preSupplierId = (int)$preGrn['supplier_id'];
    } else {
        $preGrnId = 0;
    }
}

$suppliers = db_fetch_all("
    SELECT id, supplier_code, supplier_name, company_name, phone, current_balance
    FROM suppliers
    WHERE is_deleted = 0 AND is_active = 1
    ORDER BY supplier_name ASC
");

$warehouses = db_fetch_all("SELECT id, warehouse_name FROM warehouses WHERE is_active = 1 ORDER BY id ASC");

$recentGrns = db_fetch_all("
    SELECT gr.id, gr.grn_number, gr.grn_date, gr.supplier_id, gr.supplier_bill_no, gr.warehouse_id, gr.total_amount,
           s.supplier_name, s.supplier_code, w.warehouse_name, po.purchase_number
    FROM goods_receipts gr
    JOIN suppliers s ON gr.supplier_id = s.id
    LEFT JOIN warehouses w ON gr.warehouse_id = w.id
    LEFT JOIN purchase_orders po ON gr.purchase_order_id = po.id
    WHERE gr.status = 'posted'
    ORDER BY gr.grn_date DESC, gr.id DESC
    LIMIT 60
");

$categories = db_fetch_all("SELECT id, category_name FROM product_categories WHERE is_active = 1 ORDER BY category_name ASC");

$products = db_fetch_all("
    SELECT
        p.id, p.product_name, p.product_code, p.barcode, p.category_id, p.supplier_id,
        cat.category_name, p.purchase_rate, p.purchase_carton_rate, p.purchase_piece_rate,
        p.carton_qty, p.pack_qty, p.packing_description, p.base_unit_id, u.symbol as unit_symbol
    FROM products p
    JOIN units u ON u.id = p.base_unit_id
    LEFT JOIN product_categories cat ON cat.id = p.category_id
    WHERE p.is_deleted = 0 AND p.is_active = 1
    ORDER BY p.product_name ASC
");

// Live warehouse stock map keyed by warehouse_id -> product_id -> {saleable, damaged, expired}
$stockRows = db_fetch_all("SELECT warehouse_id, product_id, saleable_qty, damaged_qty, expired_qty FROM stock_balances");
$stockMap = [];
foreach ($stockRows as $sr) {
    $wid = (int)$sr['warehouse_id'];
    $pid = (int)$sr['product_id'];
    $stockMap[$wid][$pid] = [
        'saleable' => (float)$sr['saleable_qty'],
        'damaged'  => (float)$sr['damaged_qty'],
        'expired'  => (float)$sr['expired_qty'],
    ];
}

// Track which products have been purchased from each supplier via GRN/PO for quick filtering
$supProductRows = db_fetch_all("
    SELECT DISTINCT gr.supplier_id, gri.product_id
    FROM goods_receipt_items gri
    JOIN goods_receipts gr ON gr.id = gri.goods_receipt_id
    WHERE gr.status = 'posted'
    UNION
    SELECT DISTINCT po.supplier_id, poi.product_id
    FROM purchase_order_items poi
    JOIN purchase_orders po ON po.id = poi.purchase_order_id
    WHERE po.status != 'cancelled'
");
$supplierProductMap = [];
foreach ($supProductRows as $sp) {
    $supplierProductMap[(int)$sp['supplier_id']][] = (int)$sp['product_id'];
}

$nextReturnNumber = generate_document_number(PREFIX_PURCHASE_RETURN, 'purchase_returns', 'return_number');
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $returnNumber    = clean_input($_POST['return_number'] ?? $nextReturnNumber);
    $returnDate      = sanitize_input($_POST['return_date'] ?? date('Y-m-d'));
    $supplierId      = (int)($_POST['supplier_id'] ?? 0);
    $grnId           = !empty($_POST['grn_id']) ? (int)$_POST['grn_id'] : null;
    $warehouseId     = max(1, (int)($_POST['warehouse_id'] ?? 1));
    $conditionType   = sanitize_input($_POST['condition_type'] ?? 'saleable');
    if (!in_array($conditionType, ['saleable', 'damaged', 'expired'], true)) {
        $conditionType = 'saleable';
    }
    $freeLoosePieces = !empty($_POST['free_loose_pieces']) ? 1 : 0;
    $reason          = sanitize_input($_POST['reason'] ?? '');
    $status          = isset($_POST['save_draft']) ? 'draft' : 'processed';

    if ($supplierId <= 0) {
        $errors[] = "Please select a supplier / vendor.";
    } else {
        $suppExists = db_fetch_one("SELECT id, supplier_name FROM suppliers WHERE id = ? AND is_deleted = 0", [$supplierId]);
        if (!$suppExists) {
            $errors[] = "Selected supplier does not exist.";
        }
    }

    if ($grnId !== null && $grnId > 0) {
        $grnCheck = db_fetch_one("SELECT id, supplier_id FROM goods_receipts WHERE id = ? AND status = 'posted'", [$grnId]);
        if (!$grnCheck) {
            $errors[] = "Selected GRN does not exist or is not posted.";
        } elseif ($supplierId <= 0) {
            $supplierId = (int)$grnCheck['supplier_id'];
        }
    } else {
        $grnId = null;
    }

    $parsed = parse_purchase_return_post_items($_POST, $conditionType, $reason, (bool)$freeLoosePieces);
    $validItems  = $parsed['items'];
    $totalAmount = (float)$parsed['total_amount'];

    if (empty($validItems)) {
        $errors[] = "Please add at least one product line with quantity greater than zero.";
    }

    if (empty($errors)) {
        try {
            db()->beginTransaction();
            $userId = (int)current_user_id();

            // Prevent duplicate return_number race conditions
            $dup = db_fetch_val("SELECT id FROM purchase_returns WHERE return_number = ?", [$returnNumber]);
            if ($dup) {
                $returnNumber = generate_document_number(PREFIX_PURCHASE_RETURN, 'purchase_returns', 'return_number');
            }

            $stmt = db()->prepare("
                INSERT INTO purchase_returns (
                    return_number, supplier_id, grn_id, warehouse_id, return_date,
                    total_amount, reason, condition_type, free_loose_pieces, status, created_by, created_at
                ) VALUES (
                    ?, ?, ?, ?, ?,
                    ?, ?, ?, ?, ?, ?, NOW()
                )
            ");
            $stmt->execute([
                $returnNumber, $supplierId, $grnId, $warehouseId, $returnDate,
                $totalAmount, $reason, $conditionType, $freeLoosePieces, $status, $userId
            ]);
            $returnId = (int)db()->lastInsertId();

            apply_purchase_return_items_and_accounting(
                $returnId,
                $returnNumber,
                $returnDate,
                $supplierId,
                $warehouseId,
                $conditionType,
                $totalAmount,
                $status,
                $validItems
            );

            if (function_exists('log_audit')) {
                log_audit(
                    'create_purchase_return',
                    'purchase_returns',
                    (string)$returnId,
                    "Created vendor return {$returnNumber} ({$status}) for " . format_currency($totalAmount)
                );
            }

            db()->commit();
            set_flash(
                'success',
                $status === 'processed'
                    ? "Vendor return <strong>{$returnNumber}</strong> processed! Warehouse stock deducted and Supplier Payable reduced."
                    : "Vendor return <strong>{$returnNumber}</strong> saved as Draft."
            );
            redirect(APP_URL . '/modules/purchase_returns/view.php?id=' . $returnId);
        } catch (Exception $e) {
            if (db()->inTransaction()) {
                db()->rollBack();
            }
            error_log("Error saving purchase return: " . $e->getMessage());
            $errors[] = "Error saving vendor return: " . $e->getMessage();
        }
    }
}

$pageTitle = 'Create Vendor Return Voucher';
$activeMenu = 'purchase_returns';
$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => APP_URL . '/dashboard.php'],
    ['label' => 'Vendor Returns', 'url' => 'index.php'],
    ['label' => 'New Return', 'url' => '']
];

require_once INCLUDES_PATH . '/header.php';
require_once INCLUDES_PATH . '/sidebar.php';
require_once INCLUDES_PATH . '/topbar.php';
?>

<style>
.grn-dropdown-item { cursor: pointer; transition: background-color 0.1s ease-in-out; }
.grn-dropdown-item:hover { background-color: #f0f7ff !important; }
.prod-pick-item { cursor: pointer; transition: background-color 0.1s ease-in-out; }
.prod-pick-item:hover { background-color: #f0f7ff !important; }
</style>

<div class="content-wrapper">
    <div class="container-fluid">
        <div class="d-flex align-items-center justify-content-between mb-3 pb-2 border-bottom">
            <div>
                <h5 class="mb-0 fw-bold text-navy">
                    <i class="bi bi-arrow-return-right me-2 text-danger"></i>Create Vendor Return Voucher (Debit Note)
                </h5>
                <small class="text-muted">Return saleable, damaged, or expired stock to factory/vendor &mdash; automatically updates warehouse stock, GL (2010 AP / 1030 Inventory), and Supplier Khata</small>
            </div>
            <div>
                <a href="<?= APP_URL ?>/modules/purchase_returns/index.php" class="btn btn-sm btn-outline-secondary">
                    <i class="bi bi-arrow-left me-1"></i> Return List (ESC)
                </a>
            </div>
        </div>

        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger shadow-sm border-0 mb-3 py-2 px-3">
                <div class="fw-bold mb-1"><i class="bi bi-exclamation-triangle me-1"></i> Validation Error:</div>
                <ul class="mb-0 ps-3 small">
                    <?php foreach ($errors as $err): ?>
                        <li><?= htmlspecialchars($err) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <form method="POST" action="<?= APP_URL ?>/modules/purchase_returns/create.php" id="vendorReturnForm" autocomplete="off">
            <input type="hidden" name="return_number" value="<?= e($nextReturnNumber) ?>">
            <input type="hidden" name="supplier_id" id="hiddenSupplierId" value="<?= (int)$preSupplierId ?>">
            <input type="hidden" name="grn_id" id="hiddenGrnId" value="<?= (int)$preGrnId ?>">

            <!-- Mode Switcher & Common Header -->
            <div class="card border-0 shadow-sm mb-3">
                <div class="card-body py-2 px-3">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div class="d-flex align-items-center gap-2">
                            <span class="small fw-bold text-muted text-uppercase me-1"><i class="bi bi-shuffle me-1"></i> Mode:</span>
                            <div class="btn-group btn-group-sm" role="group">
                                <button type="button" class="btn btn-primary fw-bold" id="tabBtnGrnWise" onclick="switchMode('grn_wise')">
                                    <i class="bi bi-box-arrow-in-down me-1"></i> GRN-Wise Return
                                </button>
                                <button type="button" class="btn btn-outline-secondary" id="tabBtnDirect" onclick="switchMode('direct')">
                                    <i class="bi bi-grid me-1"></i> Direct Vendor Return
                                </button>
                            </div>
                        </div>

                        <div class="d-flex align-items-center gap-2 flex-wrap">
                            <div class="d-flex align-items-center gap-1">
                                <span class="small text-muted fw-bold">Date:</span>
                                <input type="date" name="return_date" id="commonReturnDate" class="form-control form-control-sm" style="width: 140px;" value="<?= date('Y-m-d') ?>" required>
                            </div>
                            <div class="d-flex align-items-center gap-1">
                                <span class="small text-muted fw-bold">Warehouse:</span>
                                <select name="warehouse_id" id="warehouseSelect" class="form-select form-select-sm" style="width: 165px;" onchange="onWarehouseChange()">
                                    <?php foreach ($warehouses as $w): ?>
                                        <option value="<?= (int)$w['id'] ?>" <?= ($preGrn && (int)$preGrn['warehouse_id'] === (int)$w['id']) ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($w['warehouse_name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="d-flex align-items-center gap-1">
                                <span class="small text-muted fw-bold">Condition:</span>
                                <select name="condition_type" id="globalConditionSelect" class="form-select form-select-sm" style="width: 170px;" onchange="onGlobalConditionChange()">
                                    <option value="saleable">Saleable (Good Stock)</option>
                                    <option value="damaged">Damaged / Leaked</option>
                                    <option value="expired">Expired Stock</option>
                                </select>
                            </div>
                            <div class="form-check form-switch ms-1 mb-0" title="Do not credit price for loose pieces">
                                <input class="form-check-input" type="checkbox" name="free_loose_pieces" id="freeLooseToggle" value="1" onchange="recalcAllRows()">
                                <label class="form-check-label small fw-semibold" for="freeLooseToggle">Free Loose Pcs</label>
                            </div>
                            <span class="badge bg-navy text-white font-monospace py-2 px-2" style="font-size: 11px;">Voucher: <?= e($nextReturnNumber) ?></span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ========================================== -->
            <!-- MODE 1: GRN-WISE RETURN                    -->
            <!-- ========================================== -->
            <div id="viewGrnWise">
                <div class="card border-0 shadow-sm mb-3 border-start border-4 border-primary" style="position: relative; overflow: visible;">
                    <div class="card-body p-3" style="overflow: visible;">
                        <div class="row g-2 align-items-center" style="overflow: visible;">
                            <div class="col-md-7 position-relative" style="z-index: 1050;">
                                <label class="form-label small fw-bold mb-1 text-primary d-flex justify-content-between align-items-center">
                                    <span><i class="bi bi-box-arrow-in-down me-1"></i> Select Posted GRN <span class="text-danger">*</span></span>
                                    <span class="text-muted fw-normal" style="font-size: 11px;">Search by GRN #, Supplier, Bill #, or PO #</span>
                                </label>
                                <div class="input-group input-group-sm">
                                    <span class="input-group-text bg-white border-end-0 text-primary"><i class="bi bi-search"></i></span>
                                    <input type="text" id="grnSearchInput" class="form-control border-start-0 ps-0 fw-semibold"
                                           placeholder="Click or type to search GRN #, Supplier Name, Vendor Bill #..."
                                           autocomplete="off"
                                           value="<?= $preGrn ? '#' . htmlspecialchars($preGrn['grn_number']) . ' (' . date('d-M', strtotime($preGrn['grn_date'])) . ') - ' . htmlspecialchars($preGrn['supplier_name']) . ' - Rs. ' . number_format((float)$preGrn['total_amount'], 0) : '' ?>">
                                    <button type="button" class="btn btn-outline-secondary" id="btnToggleGrnDropdown" title="Toggle GRN list">
                                        <i class="bi bi-chevron-down"></i>
                                    </button>
                                    <button type="button" class="btn btn-outline-danger <?= empty($preGrnId) ? 'd-none' : '' ?>" id="btnClearGrnSelection" onclick="clearGrnSelection()" title="Clear selection">
                                        <i class="bi bi-x-lg"></i>
                                    </button>
                                </div>
                                <div id="grnDropdownList"
                                     class="shadow-lg border rounded-2 p-0 mt-1"
                                     style="display: none; position: absolute; top: 100%; left: 0; right: 0; max-height: 320px; overflow-y: auto; z-index: 9999; background: #ffffff;">
                                </div>
                            </div>
                            <div class="col-md-5">
                                <label class="form-label small fw-bold mb-1 text-secondary">Return Reason / Remarks</label>
                                <input type="text" id="grnReasonInput" class="form-control form-control-sm" placeholder="e.g. Expired Claim, Factory Damage Return, Excess Stock" oninput="syncReason(this.value)">
                            </div>
                        </div>
                    </div>
                </div>

                <!-- GRN Meta Banner -->
                <div id="grnMetaPanel" class="card border-0 shadow-sm mb-3 d-none bg-light">
                    <div class="card-body py-2 px-3">
                        <div class="row g-2 align-items-center small">
                            <div class="col-md-4">
                                <div class="text-muted text-uppercase fw-bold" style="font-size: 10px;">Supplier / Vendor</div>
                                <div class="fw-bold text-navy fs-6" id="grnMetaSupplier">-</div>
                                <div class="text-muted" id="grnMetaDocs">-</div>
                            </div>
                            <div class="col-md-4">
                                <div class="text-muted text-uppercase fw-bold" style="font-size: 10px;">GRN &amp; Prior Returns</div>
                                <div>GRN Value: <strong id="grnMetaTotal">Rs. 0.00</strong> | Prior Returns: <strong class="text-danger" id="grnMetaPriorRet">Rs. 0.00</strong></div>
                                <div class="text-muted" id="grnMetaDate">-</div>
                            </div>
                            <div class="col-md-4 text-md-end">
                                <div class="text-muted text-uppercase fw-bold" style="font-size: 10px;">Supplier Payable Khata</div>
                                <div>Current: <strong id="grnMetaPayable">Rs. 0.00</strong> &rarr; Projected: <strong class="text-success" id="grnMetaProjPayable">Rs. 0.00</strong></div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- GRN Items Table -->
                <div class="card border-0 shadow-sm mb-3">
                    <div class="card-header bg-white py-2 d-flex justify-content-between align-items-center">
                        <span class="fw-bold small text-navy"><i class="bi bi-list-check me-1"></i> Received Items to Return</span>
                        <span class="small text-muted">Enter Carton / Pack / Pcs to return per item</span>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered align-middle mb-0" id="grnItemsTable">
                                <thead class="table-light text-muted small text-uppercase text-center">
                                    <tr>
                                        <th class="text-start ps-2">Product</th>
                                        <th style="width: 11%;">Recv / Prev Ret</th>
                                        <th style="width: 11%;">Whse Stock</th>
                                        <th style="width: 10%;">Condition</th>
                                        <th style="width: 7%;">Ctn</th>
                                        <th style="width: 7%;">Pack</th>
                                        <th style="width: 7%;">Pcs</th>
                                        <th style="width: 8%;">Unit</th>
                                        <th style="width: 10%;">Rate</th>
                                        <th style="width: 6%;">Disc%</th>
                                        <th style="width: 11%;" class="text-end pe-2">Line Total</th>
                                    </tr>
                                </thead>
                                <tbody id="grnItemsBody">
                                    <tr>
                                        <td colspan="11" class="text-center py-4 text-muted small">
                                            Select a posted GRN above to load its items, rates, and live warehouse stock.
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ========================================== -->
            <!-- MODE 2: DIRECT VENDOR RETURN               -->
            <!-- ========================================== -->
            <div id="viewDirect" class="d-none">
                <div class="card border-0 shadow-sm mb-3 border-start border-4 border-danger">
                    <div class="card-body p-3">
                        <div class="row g-2 align-items-end">
                            <div class="col-md-5">
                                <label class="form-label small fw-bold mb-1 text-danger">Select Supplier / Vendor <span class="text-danger">*</span></label>
                                <select id="directSupplierSelect" class="form-select form-select-sm" onchange="onDirectSupplierChange(this.value)">
                                    <option value="">-- Select Supplier / Factory --</option>
                                    <?php foreach ($suppliers as $s): ?>
                                        <option value="<?= (int)$s['id'] ?>" <?= $preSupplierId === (int)$s['id'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($s['supplier_name']) ?> (<?= htmlspecialchars($s['supplier_code']) ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <div id="directSupplierInfo" class="small text-muted mt-1">Select supplier to load purchase rate history &amp; Khata balance.</div>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-bold mb-1">Optional Link to Recent GRN</label>
                                <select id="directOptionalGrnSelect" class="form-select form-select-sm" onchange="if(this.value){ document.getElementById('hiddenGrnId').value = this.value; } else { document.getElementById('hiddenGrnId').value = ''; }">
                                    <option value="">-- Direct Return (No Specific GRN) --</option>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-bold mb-1">Reason / Remarks</label>
                                <input type="text" id="directReasonInput" class="form-control form-control-sm" placeholder="e.g. Damaged / Expiry Claim" oninput="syncReason(this.value)">
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Product Picker Bar -->
                <div class="card border-0 shadow-sm mb-3" style="position: relative; overflow: visible;">
                    <div class="card-body p-3" style="overflow: visible;">
                        <div class="row g-2 align-items-end" style="overflow: visible;">
                            <div class="col-md-6 position-relative" style="z-index: 1040;">
                                <label class="form-label small fw-bold mb-1 d-flex justify-content-between">
                                    <span><i class="bi bi-box-seam me-1"></i> Add Product to Vendor Return Cart</span>
                                    <span class="form-check form-check-inline m-0 small fw-normal">
                                        <input type="checkbox" class="form-check-input" id="chkOnlySupplierProducts" checked>
                                        <label class="form-check-label" for="chkOnlySupplierProducts">Only this supplier's products</label>
                                    </span>
                                </label>
                                <div class="input-group input-group-sm">
                                    <span class="input-group-text bg-white border-end-0"><i class="bi bi-search"></i></span>
                                    <input type="text" id="directProductSearch" class="form-control border-start-0 ps-0" placeholder="Type product name, SKU, or barcode to add...">
                                </div>
                                <div id="directProductDropdown"
                                     class="shadow-lg border rounded-2 mt-1"
                                     style="display: none; position: absolute; top: 100%; left: 0; right: 0; max-height: 280px; overflow-y: auto; z-index: 9999; background: #fff;">
                                </div>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-bold mb-1">Category Quick Filter</label>
                                <select id="directCatFilter" class="form-select form-select-sm">
                                    <option value="">-- All Categories --</option>
                                    <?php foreach ($categories as $cat): ?>
                                        <option value="<?= (int)$cat['id'] ?>"><?= htmlspecialchars($cat['category_name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-3 text-end small text-muted">
                                Tip: Click any product from the search dropdown to add it below.
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Direct Cart Table -->
                <div class="card border-0 shadow-sm mb-3">
                    <div class="card-header bg-white py-2 d-flex justify-content-between align-items-center">
                        <span class="fw-bold small text-navy"><i class="bi bi-cart-dash me-1"></i> Vendor Return Items Cart</span>
                        <button type="button" class="btn btn-outline-danger btn-xs" onclick="clearDirectCart()">Clear Cart</button>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered align-middle mb-0" id="directCartTable">
                                <thead class="table-light text-muted small text-uppercase text-center">
                                    <tr>
                                        <th class="text-start ps-2">Product</th>
                                        <th style="width: 11%;">Whse Stock</th>
                                        <th style="width: 10%;">Condition</th>
                                        <th style="width: 8%;">Ctn</th>
                                        <th style="width: 8%;">Pack</th>
                                        <th style="width: 8%;">Pcs</th>
                                        <th style="width: 9%;">Unit</th>
                                        <th style="width: 11%;">Rate</th>
                                        <th style="width: 7%;">Disc%</th>
                                        <th style="width: 11%;" class="text-end pe-2">Line Total</th>
                                        <th style="width: 4%;"></th>
                                    </tr>
                                </thead>
                                <tbody id="directCartBody">
                                    <tr id="directCartEmptyRow">
                                        <td colspan="11" class="text-center py-4 text-muted small">No products added yet. Search a product above to add to return cart.</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <input type="hidden" name="reason" id="hiddenReasonInput" value="">

            <!-- Sticky Summary & Action Footer -->
            <div class="card border-0 shadow-sm bg-white border-top border-3 border-navy">
                <div class="card-body py-3 px-4 d-flex flex-wrap justify-content-between align-items-center gap-3">
                    <div class="d-flex flex-wrap gap-4 align-items-center">
                        <div>
                            <div class="text-muted small text-uppercase fw-bold" style="font-size: 10px;">Total Return Qty</div>
                            <div class="fw-bold text-dark fs-6" id="summaryQtyText">0 Ctns, 0 Pcs</div>
                        </div>
                        <div>
                            <div class="text-muted small text-uppercase fw-bold" style="font-size: 10px;">Net Debit Note Amount</div>
                            <div class="fw-bold text-danger fs-4" id="summaryNetAmount"><?= DEFAULT_CURRENCY ?> 0.00</div>
                        </div>
                        <div id="summaryStockWarning" class="d-none">
                            <span class="badge bg-danger-subtle text-danger border border-danger px-2 py-1">
                                <i class="bi bi-exclamation-triangle-fill me-1"></i> Exceeds Warehouse Stock on 1+ lines
                            </span>
                        </div>
                    </div>

                    <div class="d-flex gap-2">
                        <button type="submit" name="save_draft" value="1" class="btn btn-outline-secondary btn-sm fw-semibold" onclick="allowSubmitDirectly = true;">
                            <i class="bi bi-file-earmark me-1"></i> Save as Draft
                        </button>
                        <button type="button" class="btn btn-danger fw-bold px-4 shadow-sm" onclick="submitVendorReturn()">
                            <i class="bi bi-check2-circle me-1"></i> Process Vendor Return (F9)
                        </button>
                    </div>
                </div>
            </div>
        </form>
    </div>
</div>

<script>
const APP_URL_BASE      = <?= json_encode(APP_URL) ?>;
const CURRENCY_LABEL    = <?= json_encode(DEFAULT_CURRENCY) ?>;
const ALL_PRODUCTS      = <?= json_encode($products, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
const RECENT_GRNS       = <?= json_encode($recentGrns, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
const STOCK_MAP         = <?= json_encode($stockMap, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
const SUP_PRODUCT_MAP   = <?= json_encode($supplierProductMap, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

let activeMode          = 'grn_wise';
let supplierLatestRates = {};
let currentSupplierPayable = 0;
let allowSubmitDirectly = false;

function escHtml(str) {
    if (str === null || str === undefined) return '';
    return String(str).replace(/[&<>"']/g, s => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[s]));
}

function getStockBucket(productId, conditionType) {
    const wid = parseInt(document.getElementById('warehouseSelect').value, 10) || 1;
    const rec = (STOCK_MAP[wid] && STOCK_MAP[wid][productId]) ? STOCK_MAP[wid][productId] : { saleable: 0, damaged: 0, expired: 0 };
    if (conditionType === 'damaged') return parseFloat(rec.damaged || 0);
    if (conditionType === 'expired') return parseFloat(rec.expired || 0);
    return parseFloat(rec.saleable || 0);
}

function getPackaging(prod) {
    const packsPerCtn = Math.max(1, parseFloat(prod.packs_per_ctn ?? prod.carton_qty ?? 1) || 1);
    const pcsPerPack  = Math.max(1, parseFloat(prod.pcs_per_pack ?? prod.pack_qty ?? 1) || 1);
    return { packsPerCtn, pcsPerPack, pcsPerCtn: packsPerCtn * pcsPerPack };
}

function switchMode(mode) {
    activeMode = mode;
    const vGrn = document.getElementById('viewGrnWise');
    const vDir = document.getElementById('viewDirect');
    const bGrn = document.getElementById('tabBtnGrnWise');
    const bDir = document.getElementById('tabBtnDirect');

    // Disable hidden view inputs so they don't submit duplicate item arrays
    if (mode === 'grn_wise') {
        vGrn.classList.remove('d-none');
        vDir.classList.add('d-none');
        bGrn.className = 'btn btn-primary fw-bold';
        bDir.className = 'btn btn-outline-secondary';
        vGrn.querySelectorAll('input, select').forEach(el => el.disabled = false);
        vDir.querySelectorAll('input, select').forEach(el => el.disabled = true);
    } else {
        vDir.classList.remove('d-none');
        vGrn.classList.add('d-none');
        bDir.className = 'btn btn-primary fw-bold';
        bGrn.className = 'btn btn-outline-secondary';
        vDir.querySelectorAll('input, select').forEach(el => el.disabled = false);
        vGrn.querySelectorAll('input, select').forEach(el => el.disabled = true);
    }
    recalcAllRows();
}

function syncReason(val) {
    document.getElementById('hiddenReasonInput').value = val;
}

function onWarehouseChange() {
    refreshStockBadgesInActiveView();
    recalcAllRows();
}

function onGlobalConditionChange() {
    const val = document.getElementById('globalConditionSelect').value;
    const container = activeMode === 'grn_wise' ? document.getElementById('grnItemsBody') : document.getElementById('directCartBody');
    container.querySelectorAll('.row-cond').forEach(sel => {
        sel.value = val;
    });
    refreshStockBadgesInActiveView();
    recalcAllRows();
}

function refreshStockBadgesInActiveView() {
    document.querySelectorAll('tr.return-line-row').forEach(row => {
        const pid  = parseInt(row.getAttribute('data-product-id'), 10);
        const cond = row.querySelector('.row-cond').value;
        const avail = getStockBucket(pid, cond);
        const stockBadge = row.querySelector('.wh-stock-badge');
        if (stockBadge) {
            stockBadge.textContent = `${avail.toLocaleString('en-US', {maximumFractionDigits:2})} Pcs`;
            stockBadge.className = 'badge wh-stock-badge ' + (avail > 0 ? 'bg-info-subtle text-info border border-info' : 'bg-danger-subtle text-danger border border-danger');
        }
    });
}

function computeRowTotal(row) {
    const pid = parseInt(row.getAttribute('data-product-id'), 10);
    const packsPerCtn = Math.max(1, parseFloat(row.getAttribute('data-packs-per-ctn')) || 1);
    const pcsPerPack  = Math.max(1, parseFloat(row.getAttribute('data-pcs-per-pack')) || 1);
    const pcsPerCtn   = packsPerCtn * pcsPerPack;

    const ctn  = Math.max(0, parseFloat(row.querySelector('.inp-ctn').value) || 0);
    const pack = Math.max(0, parseFloat(row.querySelector('.inp-pack').value) || 0);
    const pcs  = Math.max(0, parseFloat(row.querySelector('.inp-pcs').value) || 0);
    const unit = row.querySelector('.sel-unit').value;
    const rate = Math.max(0, parseFloat(row.querySelector('.inp-rate').value) || 0);
    const disc = Math.max(0, Math.min(100, parseFloat(row.querySelector('.inp-disc').value) || 0));
    const cond = row.querySelector('.row-cond').value;
    const freeLoose = document.getElementById('freeLooseToggle').checked;

    const totalBasePcs = (ctn * pcsPerCtn) + (pack * pcsPerPack) + pcs;
    const billablePcs  = freeLoose ? 0 : pcs;
    const billBasePcs  = (ctn * pcsPerCtn) + (pack * pcsPerPack) + billablePcs;
    const billCartons  = pcsPerCtn > 0 ? (billBasePcs / pcsPerCtn) : billBasePcs;

    let gross = 0;
    if (unit === 'pcs') {
        gross = billBasePcs * rate;
    } else if (unit === 'pack') {
        gross = (pcsPerPack > 0 ? (billBasePcs / pcsPerPack) : 0) * rate;
    } else {
        gross = billCartons * rate;
    }

    const net = Math.max(0, gross * (1 - disc / 100));
    row.querySelector('.line-total-cell').textContent = `${CURRENCY_LABEL} ${net.toLocaleString('en-US', {minimumFractionDigits:2, maximumFractionDigits:2})}`;

    // Stock warning highlight
    const avail = getStockBucket(pid, cond);
    const warnEl = row.querySelector('.row-stock-warn');
    const isShort = totalBasePcs > avail + 0.001;
    if (warnEl) {
        if (isShort) {
            warnEl.classList.remove('d-none');
            warnEl.textContent = `Short: ${totalBasePcs.toLocaleString()} > ${avail.toLocaleString()}`;
        } else {
            warnEl.classList.add('d-none');
        }
    }

    return { ctn, pack, pcs, totalBasePcs, net, isShort, productName: row.getAttribute('data-product-name') || 'Product' };
}

function recalcAllRows() {
    const container = activeMode === 'grn_wise' ? document.getElementById('grnItemsBody') : document.getElementById('directCartBody');
    let totCtn = 0, totPack = 0, totPcs = 0, netAmt = 0, hasShort = false;

    container.querySelectorAll('tr.return-line-row').forEach(row => {
        const res = computeRowTotal(row);
        totCtn  += res.ctn;
        totPack += res.pack;
        totPcs  += res.pcs;
        netAmt  += res.net;
        if (res.isShort) hasShort = true;
    });

    document.getElementById('summaryQtyText').textContent = `${totCtn} Ctns, ${totPack} Pcks, ${totPcs} Pcs`;
    document.getElementById('summaryNetAmount').textContent = `${CURRENCY_LABEL} ${netAmt.toLocaleString('en-US', {minimumFractionDigits:2, maximumFractionDigits:2})}`;
    document.getElementById('summaryStockWarning').classList.toggle('d-none', !hasShort);

    if (activeMode === 'grn_wise') {
        const proj = currentSupplierPayable - netAmt;
        const projEl = document.getElementById('grnMetaProjPayable');
        if (projEl) {
            projEl.textContent = `Rs. ${proj.toLocaleString('en-US', {minimumFractionDigits:2, maximumFractionDigits:2})}`;
        }
    }
}

function onRowUnitChange(row) {
    const ctnRate = parseFloat(row.getAttribute('data-ctn-rate')) || 0;
    const packsPerCtn = Math.max(1, parseFloat(row.getAttribute('data-packs-per-ctn')) || 1);
    const pcsPerPack  = Math.max(1, parseFloat(row.getAttribute('data-pcs-per-pack')) || 1);
    const pcsPerCtn   = packsPerCtn * pcsPerPack;

    const unit = row.querySelector('.sel-unit').value;
    const rateInp = row.querySelector('.inp-rate');
    if (unit === 'pcs') {
        rateInp.value = (ctnRate / pcsPerCtn).toFixed(2);
    } else if (unit === 'pack') {
        rateInp.value = (ctnRate / packsPerCtn).toFixed(2);
    } else {
        rateInp.value = ctnRate.toFixed(2);
    }
    recalcAllRows();
}

// ==========================================
// MODE 1: GRN SEARCH & LOADING
// ==========================================
function renderGrnDropdown(list) {
    const box = document.getElementById('grnDropdownList');
    if (!list || list.length === 0) {
        box.innerHTML = '<div class="p-3 text-center text-muted small">No posted GRNs matching your search.</div>';
        box.style.display = 'block';
        return;
    }
    box.innerHTML = list.map(g => `
        <div class="p-2 border-bottom grn-dropdown-item" onclick="selectGrn(${g.id}, ${escHtml(JSON.stringify('#' + g.grn_number + ' (' + g.grn_date + ') - ' + g.supplier_name + ' - Rs. ' + parseFloat(g.total_amount).toLocaleString()))})">
            <div class="d-flex justify-content-between fw-bold small text-navy">
                <span><i class="bi bi-box-arrow-in-down me-1"></i>${escHtml(g.grn_number)} ${g.supplier_bill_no ? '<span class="badge bg-light text-dark border ms-1">Bill: ' + escHtml(g.supplier_bill_no) + '</span>' : ''}</span>
                <span class="text-danger">Rs. ${parseFloat(g.total_amount).toLocaleString('en-US',{minimumFractionDigits:2})}</span>
            </div>
            <div class="small text-muted d-flex justify-content-between">
                <span>${escHtml(g.supplier_name)} (${escHtml(g.warehouse_name || 'Main')})</span>
                <span>${escHtml(g.grn_date)}</span>
            </div>
        </div>
    `).join('');
    box.style.display = 'block';
}

function selectGrn(grnId, labelText) {
    document.getElementById('grnDropdownList').style.display = 'none';
    document.getElementById('grnSearchInput').value = labelText;
    document.getElementById('hiddenGrnId').value = grnId;
    document.getElementById('btnClearGrnSelection').classList.remove('d-none');
    loadGrnItems(grnId);
}

function clearGrnSelection() {
    document.getElementById('hiddenGrnId').value = '';
    document.getElementById('hiddenSupplierId').value = '';
    document.getElementById('grnSearchInput').value = '';
    document.getElementById('btnClearGrnSelection').classList.add('d-none');
    document.getElementById('grnMetaPanel').classList.add('d-none');
    document.getElementById('grnItemsBody').innerHTML = '<tr><td colspan="11" class="text-center py-4 text-muted small">Select a posted GRN above to load its items.</td></tr>';
    currentSupplierPayable = 0;
    recalcAllRows();
}

function loadGrnItems(grnId) {
    const tbody = document.getElementById('grnItemsBody');
    tbody.innerHTML = '<tr><td colspan="11" class="text-center py-4 text-primary small"><i class="bi bi-arrow-repeat me-1"></i> Loading GRN items...</td></tr>';

    fetch(`${APP_URL_BASE}/ajax/purchase_returns/get_grn_items.php?grn_id=${encodeURIComponent(grnId)}`)
        .then(r => r.json())
        .then(res => {
            if (!res.success) {
                tbody.innerHTML = `<tr><td colspan="11" class="text-center py-4 text-danger small">${escHtml(res.message || 'Failed to load GRN.')}</td></tr>`;
                return;
            }
            const grn = res.data.grn;
            const items = res.data.items || [];

            document.getElementById('hiddenSupplierId').value = grn.supplier_id;
            if (grn.warehouse_id) {
                document.getElementById('warehouseSelect').value = grn.warehouse_id;
            }

            currentSupplierPayable = parseFloat(grn.current_balance || 0);
            document.getElementById('grnMetaSupplier').textContent = `${grn.supplier_name} (${grn.supplier_code})`;
            document.getElementById('grnMetaDocs').textContent = `GRN: ${grn.grn_number}` + (grn.supplier_bill_no ? ` | Bill #: ${grn.supplier_bill_no}` : '') + (grn.purchase_number ? ` | PO: ${grn.purchase_number}` : '');
            document.getElementById('grnMetaTotal').textContent = `Rs. ${parseFloat(grn.total_amount || 0).toLocaleString('en-US',{minimumFractionDigits:2})}`;
            document.getElementById('grnMetaPriorRet').textContent = `Rs. ${parseFloat(grn.returned_total_amount || 0).toLocaleString('en-US',{minimumFractionDigits:2})}`;
            document.getElementById('grnMetaDate').textContent = `GRN Date: ${grn.grn_date} | Depot: ${grn.warehouse_name || 'Main'}`;
            document.getElementById('grnMetaPayable').textContent = `Rs. ${currentSupplierPayable.toLocaleString('en-US',{minimumFractionDigits:2})}`;
            document.getElementById('grnMetaPanel').classList.remove('d-none');

            const defaultCond = document.getElementById('globalConditionSelect').value;

            if (items.length === 0) {
                tbody.innerHTML = '<tr><td colspan="11" class="text-center py-4 text-muted small">No items found on this GRN.</td></tr>';
                return;
            }

            tbody.innerHTML = items.map(it => {
                const avail = getStockBucket(it.product_id, defaultCond);
                return `
                <tr class="return-line-row"
                    data-product-id="${it.product_id}"
                    data-product-name="${escHtml(it.product_name)}"
                    data-packs-per-ctn="${it.packs_per_ctn}"
                    data-pcs-per-pack="${it.pcs_per_pack}"
                    data-ctn-rate="${it.carton_rate}">
                    <td class="ps-2">
                        <input type="hidden" name="item_product_id[]" value="${it.product_id}">
                        <div class="fw-bold text-dark small">${escHtml(it.product_name)}</div>
                        <div class="text-muted" style="font-size: 11px;">${escHtml(it.product_code)} &bull; ${escHtml(it.packing_desc)}</div>
                        <span class="badge bg-danger text-white row-stock-warn d-none" style="font-size:10px;"></span>
                    </td>
                    <td class="text-center small">
                        <div>Recv: <strong>${it.recv_carton_qty}C ${it.recv_pack_qty}Pk ${it.recv_pcs_qty}Pc</strong></div>
                        ${it.returned_amount > 0 ? `<div class="text-danger" style="font-size:10px;">Prev Ret: Rs. ${parseFloat(it.returned_amount).toLocaleString()}</div>` : ''}
                    </td>
                    <td class="text-center">
                        <span class="badge wh-stock-badge ${avail > 0 ? 'bg-info-subtle text-info border border-info' : 'bg-danger-subtle text-danger border border-danger'}">
                            ${avail.toLocaleString('en-US',{maximumFractionDigits:2})} Pcs
                        </span>
                    </td>
                    <td>
                        <select name="item_condition[]" class="form-select form-select-sm row-cond" onchange="refreshStockBadgesInActiveView(); recalcAllRows();">
                            <option value="saleable" ${defaultCond==='saleable'?'selected':''}>Saleable</option>
                            <option value="damaged" ${defaultCond==='damaged'?'selected':''}>Damaged</option>
                            <option value="expired" ${defaultCond==='expired'?'selected':''}>Expired</option>
                        </select>
                    </td>
                    <td><input type="number" step="1" min="0" name="item_carton_qty[]" class="form-control form-control-sm text-center inp-ctn" value="0" oninput="recalcAllRows()"></td>
                    <td><input type="number" step="1" min="0" name="item_pack_qty[]" class="form-control form-control-sm text-center inp-pack" value="0" oninput="recalcAllRows()"></td>
                    <td><input type="number" step="1" min="0" name="item_pcs_qty[]" class="form-control form-control-sm text-center inp-pcs" value="0" oninput="recalcAllRows()"></td>
                    <td>
                        <select name="item_unit[]" class="form-select form-select-sm sel-unit" onchange="onRowUnitChange(this.closest('tr'))">
                            <option value="ctn" selected>Ctn</option>
                            <option value="pack">Pack</option>
                            <option value="pcs">Pcs</option>
                        </select>
                    </td>
                    <td><input type="number" step="0.01" min="0" name="item_rate[]" class="form-control form-control-sm text-end inp-rate" value="${parseFloat(it.carton_rate).toFixed(2)}" oninput="recalcAllRows()"></td>
                    <td><input type="number" step="0.01" min="0" max="100" name="item_discount_percent[]" class="form-control form-control-sm text-center inp-disc" value="0" oninput="recalcAllRows()"></td>
                    <td class="text-end pe-2 fw-bold text-dark line-total-cell">${CURRENCY_LABEL} 0.00</td>
                </tr>`;
            }).join('');

            recalcAllRows();
        })
        .catch(() => {
            tbody.innerHTML = '<tr><td colspan="11" class="text-center py-4 text-danger small">Network error loading GRN items.</td></tr>';
        });
}

// ==========================================
// MODE 2: DIRECT VENDOR RETURN
// ==========================================
function onDirectSupplierChange(supplierId) {
    document.getElementById('hiddenSupplierId').value = supplierId || '';
    supplierLatestRates = {};
    const infoEl = document.getElementById('directSupplierInfo');
    const grnSel = document.getElementById('directOptionalGrnSelect');
    grnSel.innerHTML = '<option value="">-- Direct Return (No Specific GRN) --</option>';

    if (!supplierId) {
        infoEl.textContent = 'Select supplier to load purchase rate history & Khata balance.';
        return;
    }

    infoEl.innerHTML = '<span class="text-primary"><i class="bi bi-arrow-repeat me-1"></i> Loading supplier rate history...</span>';
    fetch(`${APP_URL_BASE}/ajax/purchase_returns/get_supplier_rates.php?supplier_id=${encodeURIComponent(supplierId)}`)
        .then(r => r.json())
        .then(res => {
            if (!res.success) {
                infoEl.textContent = 'Unable to fetch supplier info.';
                return;
            }
            const sup = res.data.supplier;
            supplierLatestRates = res.data.latest_rates || {};
            currentSupplierPayable = parseFloat(sup.current_balance || 0);
            infoEl.innerHTML = `<i class="bi bi-wallet2 me-1"></i> Payable Khata: <strong class="text-danger">${CURRENCY_LABEL} ${currentSupplierPayable.toLocaleString('en-US',{minimumFractionDigits:2})}</strong> &bull; <span class="badge bg-success-subtle text-success border">Latest GRN/PO Purchase Rates Loaded</span>`;

            (res.data.recent_grns || []).forEach(g => {
                const opt = document.createElement('option');
                opt.value = g.id;
                opt.textContent = `${g.grn_number} (${g.grn_date}) - Rs. ${parseFloat(g.total_amount).toLocaleString()}`;
                grnSel.appendChild(opt);
            });
        });
}

function renderDirectProductDropdown(term) {
    const box = document.getElementById('directProductDropdown');
    const supId = parseInt(document.getElementById('directSupplierSelect').value, 10) || 0;
    const onlySup = document.getElementById('chkOnlySupplierProducts').checked;
    const catId = parseInt(document.getElementById('directCatFilter').value, 10) || 0;
    const t = (term || '').trim().toLowerCase();
    const cond = document.getElementById('globalConditionSelect').value;

    const supSet = new Set(SUP_PRODUCT_MAP[supId] || []);

    const matches = ALL_PRODUCTS.filter(p => {
        if (catId > 0 && parseInt(p.category_id, 10) !== catId) return false;
        if (onlySup && supId > 0 && parseInt(p.supplier_id, 10) !== supId && !supSet.has(parseInt(p.id, 10))) {
            return false;
        }
        if (t !== '') {
            return (p.product_name || '').toLowerCase().includes(t)
                || (p.product_code || '').toLowerCase().includes(t)
                || (p.barcode || '').toLowerCase().includes(t);
        }
        return true;
    }).slice(0, 35);

    if (matches.length === 0) {
        box.innerHTML = '<div class="p-3 text-center text-muted small">No matching products found. Try unchecking "Only this supplier\'s products".</div>';
        box.style.display = 'block';
        return;
    }

    box.innerHTML = matches.map(p => {
        const avail = getStockBucket(p.id, cond);
        const rInfo = supplierLatestRates[p.id];
        const dispRate = rInfo ? parseFloat(rInfo.carton_rate) : parseFloat(p.purchase_carton_rate > 0 ? p.purchase_carton_rate : p.purchase_rate);
        return `
            <div class="p-2 border-bottom prod-pick-item d-flex justify-content-between align-items-center" onclick="addProductToDirectCart(${p.id})">
                <div>
                    <div class="fw-bold small text-dark">${escHtml(p.product_name)}</div>
                    <div class="text-muted" style="font-size:11px;">${escHtml(p.product_code)} &bull; Rate: Rs. ${dispRate.toLocaleString('en-US',{minimumFractionDigits:2})} ${rInfo ? '<span class="badge bg-success-subtle text-success">' + escHtml(rInfo.source) + '</span>' : ''}</div>
                </div>
                <span class="badge ${avail > 0 ? 'bg-info-subtle text-info border border-info' : 'bg-danger-subtle text-danger border border-danger'}">${avail} Pcs (${escHtml(cond)})</span>
            </div>
        `;
    }).join('');
    box.style.display = 'block';
}

function addProductToDirectCart(productId) {
    document.getElementById('directProductDropdown').style.display = 'none';
    document.getElementById('directProductSearch').value = '';

    const prod = ALL_PRODUCTS.find(p => parseInt(p.id, 10) === parseInt(productId, 10));
    if (!prod) return;

    const existingRow = document.querySelector(`#directCartBody tr.return-line-row[data-product-id="${productId}"]`);
    if (existingRow) {
        const cInp = existingRow.querySelector('.inp-ctn');
        cInp.value = (parseFloat(cInp.value) || 0) + 1;
        cInp.focus();
        cInp.select();
        recalcAllRows();
        return;
    }

    document.getElementById('directCartEmptyRow')?.classList.add('d-none');

    const pkg = getPackaging(prod);
    const rInfo = supplierLatestRates[productId];
    const ctnRate = rInfo
        ? parseFloat(rInfo.carton_rate || 0)
        : parseFloat(prod.purchase_carton_rate > 0 ? prod.purchase_carton_rate : (prod.purchase_rate > 0 ? prod.purchase_rate : (parseFloat(prod.purchase_piece_rate || 0) * pkg.pcsPerCtn)));

    const cond  = document.getElementById('globalConditionSelect').value;
    const avail = getStockBucket(productId, cond);

    const tr = document.createElement('tr');
    tr.className = 'return-line-row';
    tr.setAttribute('data-product-id', productId);
    tr.setAttribute('data-product-name', prod.product_name);
    tr.setAttribute('data-packs-per-ctn', pkg.packsPerCtn);
    tr.setAttribute('data-pcs-per-pack', pkg.pcsPerPack);
    tr.setAttribute('data-ctn-rate', ctnRate);

    tr.innerHTML = `
        <td class="ps-2">
            <input type="hidden" name="item_product_id[]" value="${productId}">
            <div class="fw-bold text-dark small">${escHtml(prod.product_name)}</div>
            <div class="text-muted" style="font-size:11px;">${escHtml(prod.product_code)} &bull; 1*${pkg.packsPerCtn}${pkg.pcsPerPack > 1 ? '*' + pkg.pcsPerPack : ''}</div>
            <span class="badge bg-danger text-white row-stock-warn d-none" style="font-size:10px;"></span>
        </td>
        <td class="text-center">
            <span class="badge wh-stock-badge ${avail > 0 ? 'bg-info-subtle text-info border border-info' : 'bg-danger-subtle text-danger border border-danger'}">${avail.toLocaleString('en-US',{maximumFractionDigits:2})} Pcs</span>
        </td>
        <td>
            <select name="item_condition[]" class="form-select form-select-sm row-cond" onchange="refreshStockBadgesInActiveView(); recalcAllRows();">
                <option value="saleable" ${cond==='saleable'?'selected':''}>Saleable</option>
                <option value="damaged" ${cond==='damaged'?'selected':''}>Damaged</option>
                <option value="expired" ${cond==='expired'?'selected':''}>Expired</option>
            </select>
        </td>
        <td><input type="number" step="1" min="0" name="item_carton_qty[]" class="form-control form-control-sm text-center inp-ctn" value="1" oninput="recalcAllRows()"></td>
        <td><input type="number" step="1" min="0" name="item_pack_qty[]" class="form-control form-control-sm text-center inp-pack" value="0" oninput="recalcAllRows()"></td>
        <td><input type="number" step="1" min="0" name="item_pcs_qty[]" class="form-control form-control-sm text-center inp-pcs" value="0" oninput="recalcAllRows()"></td>
        <td>
            <select name="item_unit[]" class="form-select form-select-sm sel-unit" onchange="onRowUnitChange(this.closest('tr'))">
                <option value="ctn" selected>Ctn</option>
                <option value="pack">Pack</option>
                <option value="pcs">Pcs</option>
            </select>
        </td>
        <td><input type="number" step="0.01" min="0" name="item_rate[]" class="form-control form-control-sm text-end inp-rate" value="${ctnRate.toFixed(2)}" oninput="recalcAllRows()"></td>
        <td><input type="number" step="0.01" min="0" max="100" name="item_discount_percent[]" class="form-control form-control-sm text-center inp-disc" value="0" oninput="recalcAllRows()"></td>
        <td class="text-end pe-2 fw-bold text-dark line-total-cell">${CURRENCY_LABEL} 0.00</td>
        <td class="text-center">
            <button type="button" class="btn btn-outline-danger btn-xs" onclick="this.closest('tr').remove(); if(!document.querySelector('#directCartBody tr.return-line-row')){ document.getElementById('directCartEmptyRow')?.classList.remove('d-none'); } recalcAllRows();"><i class="bi bi-x"></i></button>
        </td>
    `;
    document.getElementById('directCartBody').appendChild(tr);
    recalcAllRows();
    tr.querySelector('.inp-ctn').focus();
    tr.querySelector('.inp-ctn').select();
}

function clearDirectCart() {
    document.querySelectorAll('#directCartBody tr.return-line-row').forEach(r => r.remove());
    document.getElementById('directCartEmptyRow')?.classList.remove('d-none');
    recalcAllRows();
}

function submitVendorReturn() {
    const form = document.getElementById('vendorReturnForm');
    const supId = parseInt(document.getElementById('hiddenSupplierId').value, 10) || 0;
    if (supId <= 0) {
        alert('Please select a Supplier / GRN first.');
        return;
    }

    const container = activeMode === 'grn_wise' ? document.getElementById('grnItemsBody') : document.getElementById('directCartBody');
    let lineCount = 0;
    const shortWarnings = [];

    container.querySelectorAll('tr.return-line-row').forEach(row => {
        const res = computeRowTotal(row);
        if (res.totalBasePcs > 0) {
            lineCount++;
            if (res.isShort) {
                shortWarnings.push(res.productName);
            }
        }
    });

    if (lineCount === 0) {
        alert('Please enter return quantity (> 0) for at least one product.');
        return;
    }

    if (shortWarnings.length > 0) {
        const msg = 'Stock Warning: Return quantity exceeds current warehouse stock for:\n\n• ' + shortWarnings.join('\n• ') + '\n\nProceeding will drive that stock bucket negative. Continue anyway?';
        dmsConfirm(msg, function() {
            form.submit();
        });
        return;
    }

    form.submit();
}

// ==========================================
// INITIALIZATION & EVENT BINDINGS
// ==========================================
document.addEventListener('DOMContentLoaded', function() {
    const grnInp = document.getElementById('grnSearchInput');
    const btnTog = document.getElementById('btnToggleGrnDropdown');
    const grnBox = document.getElementById('grnDropdownList');

    let grnTimer = null;
    grnInp.addEventListener('focus', () => renderGrnDropdown(RECENT_GRNS));
    btnTog.addEventListener('click', () => {
        if (grnBox.style.display === 'block') grnBox.style.display = 'none';
        else renderGrnDropdown(RECENT_GRNS);
    });
    grnInp.addEventListener('input', function() {
        clearTimeout(grnTimer);
        const q = this.value.trim();
        grnTimer = setTimeout(() => {
            fetch(`${APP_URL_BASE}/ajax/purchase_returns/search_grns.php?q=${encodeURIComponent(q)}`)
                .then(r => r.json())
                .then(res => { if (res.success) renderGrnDropdown(res.data || []); });
        }, 200);
    });

    const prodInp = document.getElementById('directProductSearch');
    const prodBox = document.getElementById('directProductDropdown');
    prodInp.addEventListener('focus', () => renderDirectProductDropdown(prodInp.value));
    prodInp.addEventListener('input', () => renderDirectProductDropdown(prodInp.value));
    document.getElementById('directCatFilter').addEventListener('change', () => renderDirectProductDropdown(prodInp.value));
    document.getElementById('chkOnlySupplierProducts').addEventListener('change', () => renderDirectProductDropdown(prodInp.value));

    document.addEventListener('click', function(e) {
        if (!e.target.closest('#viewGrnWise .position-relative')) {
            grnBox.style.display = 'none';
        }
        if (!e.target.closest('#viewDirect .position-relative')) {
            prodBox.style.display = 'none';
        }
    });

    // Keyboard shortcuts F9 & ESC
    document.addEventListener('keydown', function(e) {
        if (e.key === 'F9') {
            e.preventDefault();
            submitVendorReturn();
        } else if (e.key === 'Escape') {
            window.location.href = `${APP_URL_BASE}/modules/purchase_returns/index.php`;
        }
    });

    // Startup mode based on URL params
    const preGrnId = <?= (int)$preGrnId ?>;
    const preSupId = <?= (int)$preSupplierId ?>;
    if (preGrnId > 0) {
        switchMode('grn_wise');
        loadGrnItems(preGrnId);
    } else if (preSupId > 0) {
        switchMode('direct');
        onDirectSupplierChange(preSupId);
    } else {
        switchMode('grn_wise');
    }
});
</script>

<?php
require_once INCLUDES_PATH . '/footer.php';
?>
