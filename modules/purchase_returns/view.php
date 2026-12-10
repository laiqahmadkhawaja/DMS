<?php
/**
 * DMS - Distribution Management System
 * Vendor / Purchase Returns - View Debit Note & Accounting Details
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';

require_login();
require_permission('purchase_returns_view');

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    set_flash('danger', 'Invalid vendor return voucher ID.');
    redirect(APP_URL . '/modules/purchase_returns/index.php');
}

$ret = db_fetch_one("
    SELECT
        pr.*,
        s.supplier_name,
        s.supplier_code,
        s.phone as supplier_phone,
        s.address as supplier_address,
        s.current_balance as supplier_balance,
        gr.grn_number,
        gr.grn_date,
        gr.supplier_bill_no,
        w.warehouse_name,
        u.full_name as creator_name
    FROM purchase_returns pr
    JOIN suppliers s ON pr.supplier_id = s.id
    LEFT JOIN goods_receipts gr ON pr.grn_id = gr.id
    LEFT JOIN warehouses w ON pr.warehouse_id = w.id
    LEFT JOIN users u ON pr.created_by = u.id
    WHERE pr.id = ?
", [$id]);

if (!$ret) {
    set_flash('danger', 'Vendor return voucher not found.');
    redirect(APP_URL . '/modules/purchase_returns/index.php');
}

$items = db_fetch_all("
    SELECT
        pri.*,
        p.product_code,
        p.product_name,
        p.carton_qty as packs_per_ctn,
        p.pack_qty as pcs_per_pack,
        u.unit_code,
        u.symbol as unit_symbol,
        u.unit_name
    FROM purchase_return_items pri
    JOIN products p ON pri.product_id = p.id
    JOIN units u ON pri.unit_id = u.id
    WHERE pri.purchase_return_id = ?
    ORDER BY pri.id ASC
", [$id]);

$journalEntry = db_fetch_one("
    SELECT * FROM journal_entries
    WHERE reference_type = 'purchase_return' AND reference_id = ?
", [$id]);

$jeLines = [];
if ($journalEntry) {
    $jeLines = db_fetch_all("
        SELECT jel.*, a.account_code, a.account_name
        FROM journal_entry_lines jel
        JOIN accounts a ON a.id = jel.account_id
        WHERE jel.journal_entry_id = ?
        ORDER BY jel.id ASC
    ", [(int)$journalEntry['id']]);
}

$pageTitle = 'Vendor Return ' . $ret['return_number'];
$activeMenu = 'purchase_returns';
$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => APP_URL . '/dashboard.php'],
    ['label' => 'Vendor Returns', 'url' => 'index.php'],
    ['label' => $ret['return_number'], 'url' => '']
];

require_once INCLUDES_PATH . '/header.php';
require_once INCLUDES_PATH . '/sidebar.php';
require_once INCLUDES_PATH . '/topbar.php';
?>

<div class="content-wrapper">
    <div class="container-fluid">
        <!-- Top Action Bar -->
        <div class="d-flex justify-content-between align-items-center mb-4">
            <div>
                <h4 class="mb-1 text-navy fw-bold">
                    <i class="bi bi-arrow-return-right me-2 text-danger"></i>Vendor Return: <?= htmlspecialchars($ret['return_number']) ?>
                </h4>
                <div class="d-flex gap-2 align-items-center flex-wrap">
                    <?php if (($ret['status'] ?? 'processed') === 'draft'): ?>
                        <span class="badge bg-secondary">Draft (Stock &amp; GL Pending)</span>
                    <?php else: ?>
                        <span class="badge bg-success"><i class="bi bi-check2-circle me-1"></i>Processed</span>
                        <span class="badge bg-success-subtle text-success border border-success"><i class="bi bi-box-seam me-1"></i>Deducted from Warehouse &amp; Posted to GL</span>
                    <?php endif; ?>
                    <?php if (!empty($ret['free_loose_pieces'])): ?>
                        <span class="badge bg-info-subtle text-info border border-info"><i class="bi bi-gift-fill me-1"></i>Free Loose Pieces Included</span>
                    <?php endif; ?>
                    <span class="text-muted small">Date: <?= date('d-M-Y', strtotime($ret['return_date'])) ?></span>
                </div>
            </div>
            <div class="d-flex gap-2">
                <a href="index.php" class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-arrow-left me-1"></i> Back to Returns
                </a>
                <?php if (has_permission('purchase_returns_edit')): ?>
                    <a href="edit.php?id=<?= (int)$ret['id'] ?>" class="btn btn-warning btn-sm text-dark fw-bold shadow-sm">
                        <i class="bi bi-pencil-square me-1"></i> Edit Return
                    </a>
                <?php endif; ?>
                <?php if (has_permission('purchase_returns_delete')): ?>
                    <button type="button"
                        class="btn btn-outline-danger btn-sm shadow-sm fw-bold"
                        onclick="dmsConfirm(<?= json_encode('Are you sure you want to permanently delete vendor return ' . $ret['return_number'] . ' (' . format_currency((float)$ret['total_amount']) . ')? This will restore warehouse stock and reverse GL & supplier payable balances.') ?>, function(){ document.getElementById('deletePurchaseReturnViewForm').submit(); })">
                        <i class="bi bi-trash me-1"></i> Delete Return
                    </button>
                <?php endif; ?>
                <?php if (has_permission('purchase_returns_print')): ?>
                    <a href="print.php?id=<?= (int)$ret['id'] ?>" target="_blank" class="btn btn-primary btn-sm shadow-sm">
                        <i class="bi bi-printer me-1"></i> Print Debit Note
                    </a>
                <?php endif; ?>
            </div>
        </div>

        <div class="card border-0 shadow-sm mb-4">
            <div class="card-body p-4">
                <div class="row g-3 mb-4 pb-3 border-bottom">
                    <div class="col-md-4">
                        <div class="text-muted small text-uppercase fw-bold">Supplier / Vendor</div>
                        <div class="fs-5 fw-bold text-dark mt-1">
                            <a href="../suppliers/ledger.php?id=<?= (int)$ret['supplier_id'] ?>" class="text-decoration-none text-dark">
                                <?= htmlspecialchars($ret['supplier_name']) ?>
                            </a>
                            <span class="badge bg-light text-secondary border font-monospace ms-1"><?= htmlspecialchars($ret['supplier_code']) ?></span>
                        </div>
                        <div class="small text-muted"><?= htmlspecialchars($ret['supplier_address'] ?: 'N/A') ?></div>
                        <div class="small text-muted mt-1">Current Payable: <strong class="<?= (float)$ret['supplier_balance'] > 0 ? 'text-danger' : 'text-success' ?>"><?= format_currency((float)$ret['supplier_balance']) ?></strong></div>
                    </div>
                    <div class="col-md-3">
                        <div class="text-muted small text-uppercase fw-bold">Linked Document &amp; Depot</div>
                        <div class="mt-1 small">
                            <?php if (!empty($ret['grn_number'])): ?>
                                <div>GRN: <a href="../goods_receiving/view.php?id=<?= (int)$ret['grn_id'] ?>" class="fw-bold text-decoration-none"><i class="bi bi-box-arrow-in-down me-1"></i><?= htmlspecialchars($ret['grn_number']) ?></a></div>
                                <?php if (!empty($ret['supplier_bill_no'])): ?>
                                    <div>Vendor Bill #: <span class="fw-semibold"><?= htmlspecialchars($ret['supplier_bill_no']) ?></span></div>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="text-muted">Direct Vendor Return</span>
                            <?php endif; ?>
                            <div class="mt-1">Warehouse: <strong><?= htmlspecialchars($ret['warehouse_name'] ?? 'Main Warehouse') ?></strong></div>
                        </div>
                    </div>
                    <div class="col-md-2">
                        <div class="text-muted small text-uppercase fw-bold">Classification</div>
                        <div class="mt-1">
                            <?php if (($ret['condition_type'] ?? 'saleable') === 'saleable'): ?>
                                <span class="badge bg-success">Saleable Return</span>
                            <?php elseif ($ret['condition_type'] === 'damaged'): ?>
                                <span class="badge bg-danger">Damaged / Leaked</span>
                            <?php else: ?>
                                <span class="badge bg-warning text-dark">Expired Claim</span>
                            <?php endif; ?>
                        </div>
                        <div class="small text-muted mt-1">Reason: <?= htmlspecialchars($ret['reason'] ?: 'None specified') ?></div>
                    </div>
                    <div class="col-md-3 text-md-end">
                        <div class="text-muted small text-uppercase fw-bold">Debit Note Total</div>
                        <div class="fs-4 fw-bold text-navy mt-1"><?= format_currency((float)$ret['total_amount']) ?></div>
                        <div class="small text-muted">
                            <?= ($ret['status'] ?? 'processed') === 'processed' ? 'Deducted from Supplier Payable' : 'Draft - Not Yet Posted' ?>
                        </div>
                    </div>
                </div>

                <!-- Items Table -->
                <div class="table-responsive mb-4">
                    <table class="table table-bordered align-middle mb-0">
                        <thead class="table-light text-muted small text-uppercase text-center">
                            <tr>
                                <th style="width: 40px;">#</th>
                                <th class="text-start ps-3">Product Description</th>
                                <th style="width: 9%;">Condition</th>
                                <th style="width: 8%;">Ctn</th>
                                <th style="width: 8%;">Pack</th>
                                <th style="width: 8%;">Pcs</th>
                                <th style="width: 11%;">Billable Qty</th>
                                <th style="width: 12%;">Rate</th>
                                <th style="width: 8%;">Disc %</th>
                                <th style="width: 16%;" class="text-end pe-3">Return Amount</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $sr = 1;
                            $totCtn = 0; $totPack = 0; $totPcs = 0;
                            foreach ($items as $item):
                                $cQty  = (float)($item['carton_qty'] ?? 0);
                                $pkQty = (float)($item['pack_qty'] ?? 0);
                                $pQty  = (float)($item['pcs_qty'] ?? 0);
                                $totCtn  += $cQty;
                                $totPack += $pkQty;
                                $totPcs  += $pQty;
                                $cond = $item['condition_type'] ?? ($ret['condition_type'] ?? 'saleable');
                            ?>
                                <tr>
                                    <td class="text-center text-muted small"><?= $sr++ ?></td>
                                    <td class="ps-3">
                                        <div class="fw-bold text-dark"><?= htmlspecialchars($item['product_name']) ?></div>
                                        <small class="text-muted font-monospace"><?= htmlspecialchars($item['product_code']) ?></small>
                                        <?php if (!empty($item['reason'])): ?>
                                            <div class="small text-muted fst-italic">Note: <?= htmlspecialchars($item['reason']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($cond === 'damaged'): ?>
                                            <span class="badge bg-danger-subtle text-danger border border-danger">Damaged</span>
                                        <?php elseif ($cond === 'expired'): ?>
                                            <span class="badge bg-warning-subtle text-warning border border-warning">Expired</span>
                                        <?php else: ?>
                                            <span class="badge bg-success-subtle text-success border border-success">Saleable</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center fw-bold"><?= $cQty > 0 ? number_format($cQty, 0) : '-' ?></td>
                                    <td class="text-center fw-bold"><?= $pkQty > 0 ? number_format($pkQty, 0) : '-' ?></td>
                                    <td class="text-center fw-bold"><?= $pQty > 0 ? number_format($pQty, 0) : '-' ?></td>
                                    <td class="text-center small text-muted">
                                        <?= number_format((float)$item['quantity'], 2) ?> <?= htmlspecialchars($item['unit_symbol'] ?? 'Ctn') ?>
                                    </td>
                                    <td class="text-end font-monospace"><?= number_format((float)$item['rate'], 2) ?></td>
                                    <td class="text-center small"><?= (float)($item['discount_percent'] ?? 0) > 0 ? number_format((float)$item['discount_percent'], 2) . '%' : '-' ?></td>
                                    <td class="text-end pe-3 fw-bold text-dark"><?= format_currency((float)$item['amount']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot class="table-light fw-bold">
                            <tr>
                                <td colspan="3" class="text-end pe-3">TOTALS:</td>
                                <td class="text-center"><?= number_format($totCtn, 0) ?></td>
                                <td class="text-center"><?= number_format($totPack, 0) ?></td>
                                <td class="text-center"><?= number_format($totPcs, 0) ?></td>
                                <td colspan="3" class="text-end pe-3">Net Debit Note Value:</td>
                                <td class="text-end pe-3 fs-6 text-navy"><?= format_currency((float)$ret['total_amount']) ?></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                <?php if ($journalEntry): ?>
                    <div class="border rounded p-3 bg-light">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="fw-bold small text-navy text-uppercase">
                                <i class="bi bi-journal-check me-1"></i> Posted General Ledger Entry: <span class="font-monospace"><?= htmlspecialchars($journalEntry['entry_number']) ?></span>
                            </span>
                            <span class="badge bg-success">Balanced (Dr = Cr)</span>
                        </div>
                        <table class="table table-sm table-bordered bg-white mb-0 small">
                            <thead class="table-light">
                                <tr>
                                    <th>Account</th>
                                    <th>Description</th>
                                    <th class="text-end" style="width: 140px;">Debit</th>
                                    <th class="text-end" style="width: 140px;">Credit</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($jeLines as $jl): ?>
                                    <tr>
                                        <td><span class="font-monospace"><?= htmlspecialchars($jl['account_code']) ?></span> - <?= htmlspecialchars($jl['account_name']) ?></td>
                                        <td><?= htmlspecialchars($jl['description'] ?? '') ?></td>
                                        <td class="text-end fw-semibold text-success"><?= (float)$jl['debit'] > 0 ? format_currency((float)$jl['debit']) : '-' ?></td>
                                        <td class="text-end fw-semibold text-danger"><?= (float)$jl['credit'] > 0 ? format_currency((float)$jl['credit']) : '-' ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<form method="POST" action="delete.php" id="deletePurchaseReturnViewForm" class="d-none">
    <input type="hidden" name="id" value="<?= (int)$ret['id'] ?>">
</form>

<?php
require_once INCLUDES_PATH . '/footer.php';
?>
