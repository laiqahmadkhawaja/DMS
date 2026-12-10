<?php
/**
 * DMS - Vendor / Purchase Returns - Edit Return Voucher
 * Safely reverses previous stock movements, supplier payable, and GL entries
 * before applying updated quantities, rates, condition types, or status.
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';
require_once INCLUDES_PATH . '/inventory_functions.php';
require_once INCLUDES_PATH . '/accounting_functions.php';

require_login();
require_permission('purchase_returns_edit');

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    set_flash('danger', 'Invalid vendor return voucher ID.');
    redirect(APP_URL . '/modules/purchase_returns/index.php');
}

$ret = db_fetch_one("
    SELECT pr.*, s.supplier_name, s.supplier_code, s.current_balance as supplier_balance,
           gr.grn_number, w.warehouse_name
    FROM purchase_returns pr
    JOIN suppliers s ON pr.supplier_id = s.id
    LEFT JOIN goods_receipts gr ON pr.grn_id = gr.id
    LEFT JOIN warehouses w ON pr.warehouse_id = w.id
    WHERE pr.id = ?
", [$id]);

if (!$ret) {
    set_flash('danger', 'Vendor return voucher not found.');
    redirect(APP_URL . '/modules/purchase_returns/index.php');
}

$existingItems = db_fetch_all("
    SELECT pri.*, p.product_code, p.product_name, p.carton_qty as packs_per_ctn, p.pack_qty as pcs_per_pack,
           p.purchase_rate, p.purchase_carton_rate, p.purchase_piece_rate, p.packing_description,
           u.unit_code, u.symbol as unit_symbol
    FROM purchase_return_items pri
    JOIN products p ON pri.product_id = p.id
    JOIN units u ON pri.unit_id = u.id
    WHERE pri.purchase_return_id = ?
    ORDER BY pri.id ASC
", [$id]);

$suppliers  = db_fetch_all("SELECT id, supplier_code, supplier_name, current_balance FROM suppliers WHERE is_deleted = 0 ORDER BY supplier_name ASC");
$warehouses = db_fetch_all("SELECT id, warehouse_name FROM warehouses WHERE is_active = 1 ORDER BY id ASC");
$products   = db_fetch_all("
    SELECT p.id, p.product_name, p.product_code, p.barcode, p.supplier_id,
           p.purchase_rate, p.purchase_carton_rate, p.purchase_piece_rate,
           p.carton_qty, p.pack_qty, p.packing_description
    FROM products p
    WHERE p.is_deleted = 0 AND p.is_active = 1
    ORDER BY p.product_name ASC
");

$stockRows = db_fetch_all("SELECT warehouse_id, product_id, saleable_qty, damaged_qty, expired_qty FROM stock_balances");
$stockMap = [];
foreach ($stockRows as $sr) {
    $stockMap[(int)$sr['warehouse_id']][(int)$sr['product_id']] = [
        'saleable' => (float)$sr['saleable_qty'],
        'damaged'  => (float)$sr['damaged_qty'],
        'expired'  => (float)$sr['expired_qty'],
    ];
}

// Track old base pieces per product if this return is currently 'processed' so available stock check adds back old deduction
$oldDeductedPiecesByProd = [];
if (($ret['status'] ?? 'processed') === 'processed') {
    foreach ($existingItems as $ei) {
        $ratios = get_product_packaging_ratios(['carton_qty' => $ei['packs_per_ctn'], 'pack_qty' => $ei['pcs_per_pack']]);
        $pcs = calculate_base_pieces((float)$ei['carton_qty'], (float)$ei['pack_qty'], (float)$ei['pcs_qty'], $ratios['packs_per_ctn'], $ratios['pcs_per_pack']);
        $cond = (string)($ei['condition_type'] ?? ($ret['condition_type'] ?? 'saleable'));
        $key = (int)$ei['product_id'] . ':' . $cond;
        $oldDeductedPiecesByProd[$key] = ($oldDeductedPiecesByProd[$key] ?? 0.0) + $pcs;
    }
}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $returnDate      = sanitize_input($_POST['return_date'] ?? $ret['return_date']);
    $supplierId      = (int)($_POST['supplier_id'] ?? $ret['supplier_id']);
    $warehouseId     = max(1, (int)($_POST['warehouse_id'] ?? $ret['warehouse_id'] ?? 1));
    $conditionType   = sanitize_input($_POST['condition_type'] ?? ($ret['condition_type'] ?? 'saleable'));
    if (!in_array($conditionType, ['saleable', 'damaged', 'expired'], true)) {
        $conditionType = 'saleable';
    }
    $freeLoosePieces = !empty($_POST['free_loose_pieces']) ? 1 : 0;
    $reason          = sanitize_input($_POST['reason'] ?? '');
    $status          = (($_POST['status'] ?? 'processed') === 'draft') ? 'draft' : 'processed';

    if ($supplierId <= 0) {
        $errors[] = "Please select a valid supplier.";
    }

    $parsed      = parse_purchase_return_post_items($_POST, $conditionType, $reason, (bool)$freeLoosePieces);
    $validItems  = $parsed['items'];
    $totalAmount = (float)$parsed['total_amount'];

    if (empty($validItems)) {
        $errors[] = "Please specify at least one product line with quantity greater than zero.";
    }

    if (empty($errors)) {
        try {
            db()->beginTransaction();

            reverse_purchase_return_effects($id, (int)($ret['warehouse_id'] ?? 1));
            db_execute("DELETE FROM purchase_return_items WHERE purchase_return_id = ?", [$id]);

            db_execute("
                UPDATE purchase_returns
                SET supplier_id = ?,
                    warehouse_id = ?,
                    return_date = ?,
                    total_amount = ?,
                    reason = ?,
                    condition_type = ?,
                    free_loose_pieces = ?,
                    status = ?,
                    updated_at = NOW()
                WHERE id = ?
            ", [
                $supplierId, $warehouseId, $returnDate, $totalAmount,
                $reason, $conditionType, $freeLoosePieces, $status, $id
            ]);

            apply_purchase_return_items_and_accounting(
                $id,
                (string)$ret['return_number'],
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
                    'edit_purchase_return',
                    'purchase_returns',
                    (string)$id,
                    "Updated vendor return {$ret['return_number']} ({$status}) to " . format_currency($totalAmount)
                );
            }

            db()->commit();
            set_flash('success', "Vendor return <strong>" . htmlspecialchars($ret['return_number']) . "</strong> updated cleanly! Warehouse stock, GL, and supplier payable synced.");
            redirect(APP_URL . '/modules/purchase_returns/view.php?id=' . $id);
        } catch (Exception $e) {
            if (db()->inTransaction()) {
                db()->rollBack();
            }
            error_log("Error updating purchase return #{$id}: " . $e->getMessage());
            $errors[] = "Error updating vendor return: " . $e->getMessage();
        }
    }
}

$pageTitle = 'Edit Vendor Return ' . $ret['return_number'];
$activeMenu = 'purchase_returns';
$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => APP_URL . '/dashboard.php'],
    ['label' => 'Vendor Returns', 'url' => 'index.php'],
    ['label' => $ret['return_number'], 'url' => 'view.php?id=' . $id],
    ['label' => 'Edit', 'url' => '']
];

require_once INCLUDES_PATH . '/header.php';
require_once INCLUDES_PATH . '/sidebar.php';
require_once INCLUDES_PATH . '/topbar.php';
?>

<style>
.prod-pick-item { cursor: pointer; transition: background-color 0.1s ease-in-out; }
.prod-pick-item:hover { background-color: #f0f7ff !important; }
</style>

<div class="content-wrapper">
    <div class="container-fluid">
        <div class="d-flex align-items-center justify-content-between mb-3 pb-2 border-bottom">
            <div>
                <h5 class="mb-0 fw-bold text-navy">
                    <i class="bi bi-pencil-square me-2 text-warning"></i>Edit Vendor Return: <?= htmlspecialchars($ret['return_number']) ?>
                </h5>
                <small class="text-muted">Safely reverses previous stock &amp; accounting entries and posts updated debit note</small>
            </div>
            <div class="d-flex gap-2">
                <a href="view.php?id=<?= (int)$id ?>" class="btn btn-sm btn-outline-secondary">
                    <i class="bi bi-arrow-left me-1"></i> Back to Voucher (ESC)
                </a>
            </div>
        </div>

        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger shadow-sm border-0 mb-3 py-2 px-3">
                <ul class="mb-0 ps-3 small">
                    <?php foreach ($errors as $err): ?>
                        <li><?= htmlspecialchars($err) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <form method="POST" action="edit.php?id=<?= (int)$id ?>" id="editVendorReturnForm" autocomplete="off">
            <!-- Header Card -->
            <div class="card border-0 shadow-sm mb-3">
                <div class="card-body p-3">
                    <div class="row g-2 align-items-end">
                        <div class="col-md-3">
                            <label class="form-label small fw-bold mb-1">Supplier / Vendor</label>
                            <select name="supplier_id" id="supplierSelect" class="form-select form-select-sm" required>
                                <?php foreach ($suppliers as $s): ?>
                                    <option value="<?= (int)$s['id'] ?>" <?= (int)$ret['supplier_id'] === (int)$s['id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($s['supplier_name']) ?> (<?= htmlspecialchars($s['supplier_code']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-bold mb-1">Return Date</label>
                            <input type="date" name="return_date" class="form-control form-control-sm" value="<?= htmlspecialchars($ret['return_date']) ?>" required>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-bold mb-1">Warehouse</label>
                            <select name="warehouse_id" id="warehouseSelect" class="form-select form-select-sm" onchange="refreshStockBadges()">
                                <?php foreach ($warehouses as $w): ?>
                                    <option value="<?= (int)$w['id'] ?>" <?= (int)($ret['warehouse_id'] ?? 1) === (int)$w['id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($w['warehouse_name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-bold mb-1">Default Condition</label>
                            <select name="condition_type" id="globalConditionSelect" class="form-select form-select-sm">
                                <option value="saleable" <?= ($ret['condition_type'] ?? 'saleable') === 'saleable' ? 'selected' : '' ?>>Saleable</option>
                                <option value="damaged" <?= ($ret['condition_type'] ?? '') === 'damaged' ? 'selected' : '' ?>>Damaged</option>
                                <option value="expired" <?= ($ret['condition_type'] ?? '') === 'expired' ? 'selected' : '' ?>>Expired</option>
                            </select>
                        </div>
                        <div class="col-md-1">
                            <label class="form-label small fw-bold mb-1">Status</label>
                            <select name="status" class="form-select form-select-sm">
                                <option value="processed" <?= ($ret['status'] ?? 'processed') === 'processed' ? 'selected' : '' ?>>Processed</option>
                                <option value="draft" <?= ($ret['status'] ?? '') === 'draft' ? 'selected' : '' ?>>Draft</option>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <div class="form-check form-switch mt-3">
                                <input class="form-check-input" type="checkbox" name="free_loose_pieces" id="freeLooseToggle" value="1" <?= !empty($ret['free_loose_pieces']) ? 'checked' : '' ?> onchange="recalcEditTotals()">
                                <label class="form-check-label small fw-semibold" for="freeLooseToggle">Free Loose Pcs</label>
                            </div>
                        </div>
                        <div class="col-md-12 mt-2">
                            <label class="form-label small fw-bold mb-1">Reason / Remarks</label>
                            <input type="text" name="reason" class="form-control form-control-sm" value="<?= htmlspecialchars($ret['reason'] ?? '') ?>" placeholder="Optional notes or claim reference...">
                        </div>
                    </div>
                </div>
            </div>

            <!-- Add More Product Search -->
            <div class="card border-0 shadow-sm mb-3" style="position: relative; overflow: visible;">
                <div class="card-body p-2 px-3" style="overflow: visible;">
                    <div class="row g-2 align-items-center" style="overflow: visible;">
                        <div class="col-md-7 position-relative" style="z-index: 1040;">
                            <div class="input-group input-group-sm">
                                <span class="input-group-text bg-white border-end-0"><i class="bi bi-plus-circle text-primary"></i></span>
                                <input type="text" id="editProductSearch" class="form-control border-start-0 ps-0" placeholder="Add another product to this vendor return by name or SKU...">
                            </div>
                            <div id="editProductDropdown" class="shadow-lg border rounded-2 mt-1" style="display:none; position:absolute; top:100%; left:0; right:0; max-height:260px; overflow-y:auto; z-index:9999; background:#fff;"></div>
                        </div>
                        <div class="col-md-5 text-end small text-muted">
                            <?= !empty($ret['grn_number']) ? 'Linked GRN: <strong class="text-navy">' . htmlspecialchars($ret['grn_number']) . '</strong>' : 'Direct Vendor Return' ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Items Table -->
            <div class="card border-0 shadow-sm mb-3">
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-sm table-bordered align-middle mb-0">
                            <thead class="table-light text-muted small text-uppercase text-center">
                                <tr>
                                    <th class="text-start ps-2">Product</th>
                                    <th style="width: 11%;">Avail Stock</th>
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
                            <tbody id="editCartBody">
                                <?php foreach ($existingItems as $ei):
                                    $pid = (int)$ei['product_id'];
                                    $ratios = get_product_packaging_ratios(['carton_qty' => $ei['packs_per_ctn'], 'pack_qty' => $ei['pcs_per_pack']]);
                                    $uCode = strtolower(trim((string)($ei['unit_code'] ?? 'ctn')));
                                    if ((int)$ei['unit_id'] === 4 || $uCode === 'pcs') {
                                        $unitVal = 'pcs';
                                        $ctnRateApprox = round((float)$ei['rate'] * $ratios['pcs_per_ctn'], 2);
                                    } elseif ((int)$ei['unit_id'] === 3 || $uCode === 'pck' || $uCode === 'pack') {
                                        $unitVal = 'pack';
                                        $ctnRateApprox = round((float)$ei['rate'] * $ratios['packs_per_ctn'], 2);
                                    } else {
                                        $unitVal = 'ctn';
                                        $ctnRateApprox = (float)$ei['rate'];
                                    }
                                    $cond = (string)($ei['condition_type'] ?? ($ret['condition_type'] ?? 'saleable'));
                                ?>
                                    <tr class="edit-line-row"
                                        data-product-id="<?= $pid ?>"
                                        data-product-name="<?= htmlspecialchars($ei['product_name']) ?>"
                                        data-packs-per-ctn="<?= $ratios['packs_per_ctn'] ?>"
                                        data-pcs-per-pack="<?= $ratios['pcs_per_pack'] ?>"
                                        data-ctn-rate="<?= $ctnRateApprox ?>">
                                        <td class="ps-2">
                                            <input type="hidden" name="item_product_id[]" value="<?= $pid ?>">
                                            <div class="fw-bold text-dark small"><?= htmlspecialchars($ei['product_name']) ?></div>
                                            <div class="text-muted" style="font-size:11px;"><?= htmlspecialchars($ei['product_code']) ?> &bull; 1*<?= $ratios['packs_per_ctn'] ?><?= $ratios['pcs_per_pack'] > 1 ? '*' . $ratios['pcs_per_pack'] : '' ?></div>
                                        </td>
                                        <td class="text-center">
                                            <span class="badge wh-stock-badge bg-info-subtle text-info border border-info">-</span>
                                        </td>
                                        <td>
                                            <select name="item_condition[]" class="form-select form-select-sm row-cond" onchange="refreshStockBadges(); recalcEditTotals();">
                                                <option value="saleable" <?= $cond === 'saleable' ? 'selected' : '' ?>>Saleable</option>
                                                <option value="damaged" <?= $cond === 'damaged' ? 'selected' : '' ?>>Damaged</option>
                                                <option value="expired" <?= $cond === 'expired' ? 'selected' : '' ?>>Expired</option>
                                            </select>
                                        </td>
                                        <td><input type="number" step="1" min="0" name="item_carton_qty[]" class="form-control form-control-sm text-center inp-ctn" value="<?= (float)$ei['carton_qty'] ?>" oninput="recalcEditTotals()"></td>
                                        <td><input type="number" step="1" min="0" name="item_pack_qty[]" class="form-control form-control-sm text-center inp-pack" value="<?= (float)$ei['pack_qty'] ?>" oninput="recalcEditTotals()"></td>
                                        <td><input type="number" step="1" min="0" name="item_pcs_qty[]" class="form-control form-control-sm text-center inp-pcs" value="<?= (float)$ei['pcs_qty'] ?>" oninput="recalcEditTotals()"></td>
                                        <td>
                                            <select name="item_unit[]" class="form-select form-select-sm sel-unit" onchange="onEditRowUnitChange(this.closest('tr'))">
                                                <option value="ctn" <?= $unitVal === 'ctn' ? 'selected' : '' ?>>Ctn</option>
                                                <option value="pack" <?= $unitVal === 'pack' ? 'selected' : '' ?>>Pack</option>
                                                <option value="pcs" <?= $unitVal === 'pcs' ? 'selected' : '' ?>>Pcs</option>
                                            </select>
                                        </td>
                                        <td><input type="number" step="0.01" min="0" name="item_rate[]" class="form-control form-control-sm text-end inp-rate" value="<?= number_format((float)$ei['rate'], 2, '.', '') ?>" oninput="recalcEditTotals()"></td>
                                        <td><input type="number" step="0.01" min="0" max="100" name="item_discount_percent[]" class="form-control form-control-sm text-center inp-disc" value="<?= number_format((float)($ei['discount_percent'] ?? 0), 2, '.', '') ?>" oninput="recalcEditTotals()"></td>
                                        <td class="text-end pe-2 fw-bold text-dark line-total-cell"><?= DEFAULT_CURRENCY ?> <?= number_format((float)$ei['amount'], 2) ?></td>
                                        <td class="text-center">
                                            <button type="button" class="btn btn-outline-danger btn-xs" onclick="this.closest('tr').remove(); recalcEditTotals();"><i class="bi bi-x"></i></button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Footer -->
            <div class="card border-0 shadow-sm border-top border-3 border-warning">
                <div class="card-body py-3 px-4 d-flex flex-wrap justify-content-between align-items-center gap-3">
                    <div>
                        <div class="text-muted small text-uppercase fw-bold" style="font-size:10px;">Updated Debit Note Total</div>
                        <div class="fw-bold text-danger fs-4" id="editSummaryTotal"><?= DEFAULT_CURRENCY ?> <?= number_format((float)$ret['total_amount'], 2) ?></div>
                    </div>
                    <div class="d-flex gap-2">
                        <a href="view.php?id=<?= (int)$id ?>" class="btn btn-outline-secondary btn-sm">Cancel</a>
                        <button type="button" class="btn btn-warning text-dark fw-bold px-4 shadow-sm" onclick="submitEditForm()">
                            <i class="bi bi-save me-1"></i> Save Changes (F9)
                        </button>
                    </div>
                </div>
            </div>
        </form>
    </div>
</div>

<script>
const CURRENCY_LABEL    = <?= json_encode(DEFAULT_CURRENCY) ?>;
const ALL_PRODUCTS      = <?= json_encode($products, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
const STOCK_MAP         = <?= json_encode($stockMap, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
const OLD_WH_ID         = <?= (int)($ret['warehouse_id'] ?? 1) ?>;
const OLD_DEDUCTED_MAP  = <?= json_encode($oldDeductedPiecesByProd, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

function escHtml(str) {
    if (str === null || str === undefined) return '';
    return String(str).replace(/[&<>"']/g, s => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[s]));
}

function getAvailStockForEdit(pid, cond) {
    const wid = parseInt(document.getElementById('warehouseSelect').value, 10) || 1;
    const rec = (STOCK_MAP[wid] && STOCK_MAP[wid][pid]) ? STOCK_MAP[wid][pid] : { saleable: 0, damaged: 0, expired: 0 };
    let base = parseFloat(rec[cond] || 0);
    if (wid === OLD_WH_ID) {
        base += parseFloat(OLD_DEDUCTED_MAP[`${pid}:${cond}`] || 0);
    }
    return base;
}

function refreshStockBadges() {
    document.querySelectorAll('#editCartBody tr.edit-line-row').forEach(row => {
        const pid  = parseInt(row.getAttribute('data-product-id'), 10);
        const cond = row.querySelector('.row-cond').value;
        const avail = getAvailStockForEdit(pid, cond);
        const badge = row.querySelector('.wh-stock-badge');
        badge.textContent = `${avail.toLocaleString('en-US', {maximumFractionDigits:2})} Pcs`;
        badge.className = 'badge wh-stock-badge ' + (avail > 0 ? 'bg-info-subtle text-info border border-info' : 'bg-danger-subtle text-danger border border-danger');
    });
}

function recalcEditTotals() {
    const freeLoose = document.getElementById('freeLooseToggle').checked;
    let grand = 0;

    document.querySelectorAll('#editCartBody tr.edit-line-row').forEach(row => {
        const packsPerCtn = Math.max(1, parseFloat(row.getAttribute('data-packs-per-ctn')) || 1);
        const pcsPerPack  = Math.max(1, parseFloat(row.getAttribute('data-pcs-per-pack')) || 1);
        const pcsPerCtn   = packsPerCtn * pcsPerPack;

        const ctn  = Math.max(0, parseFloat(row.querySelector('.inp-ctn').value) || 0);
        const pack = Math.max(0, parseFloat(row.querySelector('.inp-pack').value) || 0);
        const pcs  = Math.max(0, parseFloat(row.querySelector('.inp-pcs').value) || 0);
        const unit = row.querySelector('.sel-unit').value;
        const rate = Math.max(0, parseFloat(row.querySelector('.inp-rate').value) || 0);
        const disc = Math.max(0, Math.min(100, parseFloat(row.querySelector('.inp-disc').value) || 0));

        const billPcs     = freeLoose ? 0 : pcs;
        const billBasePcs = (ctn * pcsPerCtn) + (pack * pcsPerPack) + billPcs;
        const billCtns    = pcsPerCtn > 0 ? (billBasePcs / pcsPerCtn) : billBasePcs;

        let gross = 0;
        if (unit === 'pcs') gross = billBasePcs * rate;
        else if (unit === 'pack') gross = (pcsPerPack > 0 ? (billBasePcs / pcsPerPack) : 0) * rate;
        else gross = billCtns * rate;

        const net = Math.max(0, gross * (1 - disc / 100));
        row.querySelector('.line-total-cell').textContent = `${CURRENCY_LABEL} ${net.toLocaleString('en-US', {minimumFractionDigits:2, maximumFractionDigits:2})}`;
        grand += net;
    });

    document.getElementById('editSummaryTotal').textContent = `${CURRENCY_LABEL} ${grand.toLocaleString('en-US', {minimumFractionDigits:2, maximumFractionDigits:2})}`;
}

function onEditRowUnitChange(row) {
    const ctnRate = parseFloat(row.getAttribute('data-ctn-rate')) || 0;
    const packsPerCtn = Math.max(1, parseFloat(row.getAttribute('data-packs-per-ctn')) || 1);
    const pcsPerPack  = Math.max(1, parseFloat(row.getAttribute('data-pcs-per-pack')) || 1);
    const pcsPerCtn   = packsPerCtn * pcsPerPack;
    const unit = row.querySelector('.sel-unit').value;
    const rateInp = row.querySelector('.inp-rate');
    if (unit === 'pcs') rateInp.value = (ctnRate / pcsPerCtn).toFixed(2);
    else if (unit === 'pack') rateInp.value = (ctnRate / packsPerCtn).toFixed(2);
    else rateInp.value = ctnRate.toFixed(2);
    recalcEditTotals();
}

function renderEditProductDropdown(term) {
    const box = document.getElementById('editProductDropdown');
    const t = (term || '').trim().toLowerCase();
    const cond = document.getElementById('globalConditionSelect').value;

    const matches = ALL_PRODUCTS.filter(p => {
        if (!t) return true;
        return (p.product_name || '').toLowerCase().includes(t) || (p.product_code || '').toLowerCase().includes(t) || (p.barcode || '').toLowerCase().includes(t);
    }).slice(0, 30);

    if (matches.length === 0) {
        box.innerHTML = '<div class="p-3 text-center text-muted small">No matching products found.</div>';
        box.style.display = 'block';
        return;
    }

    box.innerHTML = matches.map(p => {
        const avail = getAvailStockForEdit(p.id, cond);
        const rate = parseFloat(p.purchase_carton_rate > 0 ? p.purchase_carton_rate : p.purchase_rate);
        return `
            <div class="p-2 border-bottom prod-pick-item d-flex justify-content-between align-items-center" onclick="addEditProductRow(${p.id})">
                <div>
                    <div class="fw-bold small text-dark">${escHtml(p.product_name)}</div>
                    <div class="text-muted" style="font-size:11px;">${escHtml(p.product_code)} &bull; Rate: Rs. ${rate.toLocaleString()}</div>
                </div>
                <span class="badge ${avail > 0 ? 'bg-info-subtle text-info' : 'bg-danger-subtle text-danger'}">${avail} Pcs</span>
            </div>
        `;
    }).join('');
    box.style.display = 'block';
}

function addEditProductRow(pid) {
    document.getElementById('editProductDropdown').style.display = 'none';
    document.getElementById('editProductSearch').value = '';

    const prod = ALL_PRODUCTS.find(p => parseInt(p.id, 10) === parseInt(pid, 10));
    if (!prod) return;

    const existing = document.querySelector(`#editCartBody tr.edit-line-row[data-product-id="${pid}"]`);
    if (existing) {
        const c = existing.querySelector('.inp-ctn');
        c.value = (parseFloat(c.value) || 0) + 1;
        recalcEditTotals();
        return;
    }

    const packsPerCtn = Math.max(1, parseFloat(prod.carton_qty) || 1);
    const pcsPerPack  = Math.max(1, parseFloat(prod.pack_qty) || 1);
    const ctnRate = parseFloat(prod.purchase_carton_rate > 0 ? prod.purchase_carton_rate : prod.purchase_rate) || 0;
    const cond = document.getElementById('globalConditionSelect').value;

    const tr = document.createElement('tr');
    tr.className = 'edit-line-row';
    tr.setAttribute('data-product-id', pid);
    tr.setAttribute('data-product-name', prod.product_name);
    tr.setAttribute('data-packs-per-ctn', packsPerCtn);
    tr.setAttribute('data-pcs-per-pack', pcsPerPack);
    tr.setAttribute('data-ctn-rate', ctnRate);
    tr.innerHTML = `
        <td class="ps-2">
            <input type="hidden" name="item_product_id[]" value="${pid}">
            <div class="fw-bold text-dark small">${escHtml(prod.product_name)}</div>
            <div class="text-muted" style="font-size:11px;">${escHtml(prod.product_code)} &bull; 1*${packsPerCtn}${pcsPerPack > 1 ? '*' + pcsPerPack : ''}</div>
        </td>
        <td class="text-center"><span class="badge wh-stock-badge bg-info-subtle text-info border border-info">-</span></td>
        <td>
            <select name="item_condition[]" class="form-select form-select-sm row-cond" onchange="refreshStockBadges(); recalcEditTotals();">
                <option value="saleable" ${cond==='saleable'?'selected':''}>Saleable</option>
                <option value="damaged" ${cond==='damaged'?'selected':''}>Damaged</option>
                <option value="expired" ${cond==='expired'?'selected':''}>Expired</option>
            </select>
        </td>
        <td><input type="number" step="1" min="0" name="item_carton_qty[]" class="form-control form-control-sm text-center inp-ctn" value="1" oninput="recalcEditTotals()"></td>
        <td><input type="number" step="1" min="0" name="item_pack_qty[]" class="form-control form-control-sm text-center inp-pack" value="0" oninput="recalcEditTotals()"></td>
        <td><input type="number" step="1" min="0" name="item_pcs_qty[]" class="form-control form-control-sm text-center inp-pcs" value="0" oninput="recalcEditTotals()"></td>
        <td>
            <select name="item_unit[]" class="form-select form-select-sm sel-unit" onchange="onEditRowUnitChange(this.closest('tr'))">
                <option value="ctn" selected>Ctn</option>
                <option value="pack">Pack</option>
                <option value="pcs">Pcs</option>
            </select>
        </td>
        <td><input type="number" step="0.01" min="0" name="item_rate[]" class="form-control form-control-sm text-end inp-rate" value="${ctnRate.toFixed(2)}" oninput="recalcEditTotals()"></td>
        <td><input type="number" step="0.01" min="0" max="100" name="item_discount_percent[]" class="form-control form-control-sm text-center inp-disc" value="0" oninput="recalcEditTotals()"></td>
        <td class="text-end pe-2 fw-bold text-dark line-total-cell">${CURRENCY_LABEL} 0.00</td>
        <td class="text-center"><button type="button" class="btn btn-outline-danger btn-xs" onclick="this.closest('tr').remove(); recalcEditTotals();"><i class="bi bi-x"></i></button></td>
    `;
    document.getElementById('editCartBody').appendChild(tr);
    refreshStockBadges();
    recalcEditTotals();
}

function submitEditForm() {
    const form = document.getElementById('editVendorReturnForm');
    let lineCount = 0;
    const shortWarnings = [];

    document.querySelectorAll('#editCartBody tr.edit-line-row').forEach(row => {
        const pid = parseInt(row.getAttribute('data-product-id'), 10);
        const cond = row.querySelector('.row-cond').value;
        const packsPerCtn = Math.max(1, parseFloat(row.getAttribute('data-packs-per-ctn')) || 1);
        const pcsPerPack  = Math.max(1, parseFloat(row.getAttribute('data-pcs-per-pack')) || 1);
        const ctn  = Math.max(0, parseFloat(row.querySelector('.inp-ctn').value) || 0);
        const pack = Math.max(0, parseFloat(row.querySelector('.inp-pack').value) || 0);
        const pcs  = Math.max(0, parseFloat(row.querySelector('.inp-pcs').value) || 0);
        const basePcs = (ctn * packsPerCtn * pcsPerPack) + (pack * pcsPerPack) + pcs;
        if (basePcs > 0) {
            lineCount++;
            const avail = getAvailStockForEdit(pid, cond);
            if (basePcs > avail + 0.001) {
                shortWarnings.push(row.getAttribute('data-product-name') || 'Product');
            }
        }
    });

    if (lineCount === 0) {
        alert('Please keep at least one item with quantity greater than zero.');
        return;
    }

    if (shortWarnings.length > 0) {
        dmsConfirm('Stock Warning: Return quantity exceeds available warehouse stock for:\n\n• ' + shortWarnings.join('\n• ') + '\n\nContinue anyway?', function() {
            form.submit();
        });
        return;
    }

    form.submit();
}

document.addEventListener('DOMContentLoaded', function() {
    refreshStockBadges();
    recalcEditTotals();

    const inp = document.getElementById('editProductSearch');
    const box = document.getElementById('editProductDropdown');
    inp.addEventListener('focus', () => renderEditProductDropdown(inp.value));
    inp.addEventListener('input', () => renderEditProductDropdown(inp.value));
    document.addEventListener('click', (e) => {
        if (!e.target.closest('.position-relative')) box.style.display = 'none';
    });

    document.addEventListener('keydown', function(e) {
        if (e.key === 'F9') {
            e.preventDefault();
            submitEditForm();
        } else if (e.key === 'Escape') {
            window.location.href = 'view.php?id=<?= (int)$id ?>';
        }
    });
});
</script>

<?php
require_once INCLUDES_PATH . '/footer.php';
?>
