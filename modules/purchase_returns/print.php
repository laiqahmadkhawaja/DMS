<?php
/**
 * DMS - Distribution Management System
 * Dedicated Vendor / Purchase Return (Debit Note) Print View
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';

require_login();
require_permission('purchase_returns_print');

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    exit('Invalid Vendor Return ID');
}

$ret = db_fetch_one("
    SELECT pr.*, s.supplier_name, s.supplier_code, s.phone as supplier_phone, s.address as supplier_address,
           gr.grn_number, gr.supplier_bill_no, w.warehouse_name, u.full_name as creator_name
    FROM purchase_returns pr
    JOIN suppliers s ON s.id = pr.supplier_id
    LEFT JOIN goods_receipts gr ON pr.grn_id = gr.id
    LEFT JOIN warehouses w ON pr.warehouse_id = w.id
    LEFT JOIN users u ON u.id = pr.created_by
    WHERE pr.id = ?
", [$id]);

if (!$ret) {
    exit('Vendor Return record not found');
}

$items = db_fetch_all("
    SELECT pri.*, p.product_name, p.product_code, p.carton_qty as ctn_ratio, p.pack_qty as pack_ratio,
           u.symbol as unit_symbol, u.unit_code
    FROM purchase_return_items pri
    JOIN products p ON p.id = pri.product_id
    JOIN units u ON u.id = pri.unit_id
    WHERE pri.purchase_return_id = ?
    ORDER BY pri.id ASC
", [$id]);

$padRows = max(8, count($items));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Print Vendor Return #<?= htmlspecialchars($ret['return_number']) ?> - <?= htmlspecialchars($ret['supplier_name']) ?></title>
    <link rel="stylesheet" href="<?= APP_URL ?>/assets/bootstrap/bootstrap.min.css">
    <link rel="stylesheet" href="<?= APP_URL ?>/assets/icons/bootstrap-icons.css">
    <style>
        body {
            background-color: #475569;
            font-family: Arial, Helvetica, sans-serif;
            color: #000;
            margin: 0;
            padding: 0;
            min-height: 100vh;
        }
        .print-toolbar {
            background-color: #0f172a;
            color: #fff;
            padding: 10px 24px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.3);
            position: sticky;
            top: 0;
            z-index: 1000;
        }
        .print-container {
            max-width: 820px;
            margin: 24px auto 40px auto;
            padding: 0 15px;
        }
        .a4-sheet {
            background: #ffffff;
            padding: 24px 28px;
            box-shadow: 0 8px 30px rgba(0,0,0,0.35);
            border-radius: 4px;
            margin-bottom: 25px;
            box-sizing: border-box;
            width: 100%;
        }
        .date-badge {
            background-color: #c99c04 !important;
            color: #000 !important;
            font-weight: bold;
            padding: 1px 7px;
            border-radius: 2px;
            display: inline-block;
        }
        @media print {
            @page {
                size: A4 portrait;
                margin: 6mm 8mm;
            }
            body {
                background: #fff !important;
                margin: 0 !important;
                padding: 0 !important;
                color: #000 !important;
            }
            .no-print, .print-toolbar {
                display: none !important;
            }
            .print-container {
                max-width: 100% !important;
                margin: 0 !important;
                padding: 0 !important;
                width: 100% !important;
            }
            .a4-sheet {
                box-shadow: none !important;
                border: none !important;
                border-radius: 0 !important;
                margin: 0 !important;
                padding: 3mm 4mm !important;
                width: 100% !important;
            }
            .date-badge, th, td, tr {
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }
        }
    </style>
</head>
<body>
    <!-- Top Interactive Toolbar -->
    <div class="no-print print-toolbar d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div class="d-flex align-items-center gap-3">
            <span class="fs-6 fw-bold">
                <i class="bi bi-arrow-return-right text-warning me-1"></i>
                Vendor Return #<?= htmlspecialchars($ret['return_number']) ?>
            </span>
            <span class="badge bg-secondary"><?= htmlspecialchars($ret['supplier_name']) ?></span>
            <span class="badge bg-danger">Debit Note: Rs. <?= number_format((float)$ret['total_amount'], 2) ?></span>
        </div>

        <div class="d-flex align-items-center gap-2">
            <a href="<?= APP_URL ?>/modules/purchase_returns/view.php?id=<?= $id ?>" class="btn btn-sm btn-outline-light">
                <i class="bi bi-arrow-left me-1"></i> Back to Return
            </a>
            <a href="<?= APP_URL ?>/modules/purchase_returns/index.php" class="btn btn-sm btn-outline-light">
                <i class="bi bi-list-ul me-1"></i> Vendor Return List
            </a>
            <button onclick="window.print();" class="btn btn-sm btn-primary fw-bold px-3">
                <i class="bi bi-printer me-1"></i> Print (Ctrl+P)
            </button>
            <button onclick="window.close();" class="btn btn-sm btn-outline-light">
                <i class="bi bi-x me-1"></i> Close
            </button>
        </div>
    </div>

    <!-- Paper Container -->
    <div class="print-container">
        <div class="a4-sheet">
            <div class="text-center pb-2 border-bottom border-dark position-relative">
                <div class="position-absolute end-0 top-0">
                    <span class="badge border border-dark text-dark bg-white text-uppercase" style="font-size: 10px; padding: 3px 6px;">
                        Status: <?= strtoupper($ret['status']) ?>
                    </span>
                </div>
                <h4 class="fw-bold mb-0 text-uppercase" style="letter-spacing: 0.5px;">
                    <?= CLIENT_NAME ?>
                </h4>
                <?php
                    $headerContact = array_map('htmlspecialchars', array_filter([CLIENT_PHONE, CLIENT_ADDRESS ?: CLIENT_LOCATION]));
                ?>
                <?php if (!empty($headerContact)): ?>
                <div class="fw-semibold text-dark" style="font-size: 11px; margin-top: 2px;">
                    <?= implode(' &nbsp;&bull;&nbsp; ', $headerContact) ?>
                </div>
                <?php endif; ?>
                <div class="fw-bold text-uppercase mt-1" style="font-size: 13px; letter-spacing: 1px;">
                    Vendor Purchase Return / Debit Note Voucher
                </div>
            </div>

            <div class="my-2">
                <table class="table table-borderless table-sm mb-0 fw-bold" style="width: 100% !important; table-layout: fixed; border-collapse: collapse !important; font-size: 11.5px; color: #000; line-height: 1.35;">
                    <tbody>
                        <tr>
                            <td style="width: 18%; padding: 1px 3px;">RETURN NO.</td>
                            <td style="width: 32%; padding: 1px 3px;"><?= htmlspecialchars($ret['return_number']) ?></td>
                            <td style="width: 18%; padding: 1px 3px;" class="text-end">Return Date:</td>
                            <td style="width: 32%; padding: 1px 3px;">
                                <span class="date-badge"><?= date('d-m-Y', strtotime($ret['return_date'])) ?></span>
                            </td>
                        </tr>
                        <tr>
                            <td style="padding: 1px 3px;">Supplier / Vendor:</td>
                            <td style="padding: 1px 3px;"><?= htmlspecialchars($ret['supplier_name']) ?> (<?= htmlspecialchars($ret['supplier_code']) ?>)</td>
                            <td style="padding: 1px 3px;" class="text-end">Condition Type:</td>
                            <td style="padding: 1px 3px;"><span class="text-uppercase"><?= htmlspecialchars($ret['condition_type'] ?? 'saleable') ?></span></td>
                        </tr>
                        <tr>
                            <td style="padding: 1px 3px;">Linked GRN / Bill:</td>
                            <td style="padding: 1px 3px;">
                                <?= !empty($ret['grn_number']) ? htmlspecialchars($ret['grn_number'] . (!empty($ret['supplier_bill_no']) ? ' (Bill: ' . $ret['supplier_bill_no'] . ')' : '')) : 'Direct Warehouse Return' ?>
                            </td>
                            <td style="padding: 1px 3px;" class="text-end">Warehouse:</td>
                            <td style="padding: 1px 3px;"><?= htmlspecialchars($ret['warehouse_name'] ?? 'Main Warehouse') ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <table class="table table-bordered table-sm mb-1" style="width: 100% !important; table-layout: fixed; border: 1.5px solid #000 !important; border-collapse: collapse !important; font-size: 11.5px; color: #000;">
                <thead>
                    <tr style="background-color: #f8f9fa; border-bottom: 1.5px solid #000 !important;" class="text-center fw-bold">
                        <th style="width: 6%; border: 1px solid #000 !important; padding: 3px 2px;">Sr.</th>
                        <th style="width: 40%; border: 1px solid #000 !important; padding: 3px 5px; text-align: left;">Product Description</th>
                        <th style="width: 12%; border: 1px solid #000 !important; padding: 3px 2px;">Pack Ratio</th>
                        <th style="width: 16%; border: 1px solid #000 !important; padding: 3px 2px;">Return Qty</th>
                        <th style="width: 13%; border: 1px solid #000 !important; padding: 3px 4px; text-align: right;">Rate</th>
                        <th style="width: 13%; border: 1px solid #000 !important; padding: 3px 5px; text-align: right;">Debit Total</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $sr = 1;
                    $printedRows = 0;
                    $totalQty = 0;
                    foreach ($items as $item):
                        $printedRows++;
                        $qty = (float)$item['quantity'];
                        $totalQty += $qty;
                        $packStr = ((int)($item['pack_ratio'] ?? 1) > 1)
                            ? ((int)($item['ctn_ratio'] ?? 1) . '*' . (int)$item['pack_ratio'])
                            : ('1*' . (int)($item['ctn_ratio'] ?? 1));
                    ?>
                        <tr style="height: 23px;">
                            <td class="text-center" style="border: 1px solid #000 !important; padding: 1px 2px;"><?= $sr++ ?></td>
                            <td class="text-start fw-semibold text-truncate" style="border: 1px solid #000 !important; padding: 1px 5px;">
                                <?= htmlspecialchars($item['product_name']) ?>
                            </td>
                            <td class="text-center" style="border: 1px solid #000 !important; padding: 1px 2px;"><?= $packStr ?></td>
                            <td class="text-center fw-bold" style="border: 1px solid #000 !important; padding: 1px 2px;">
                                <?= format_qty($qty) ?> <?= htmlspecialchars($item['unit_symbol'] ?? 'Ctn') ?>
                            </td>
                            <td class="text-end" style="border: 1px solid #000 !important; padding: 1px 5px;">
                                <?= number_format((float)$item['rate'], 2) ?>
                            </td>
                            <td class="text-end fw-bold" style="border: 1px solid #000 !important; padding: 1px 5px;">
                                <?= number_format((float)$item['amount'], 2) ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <?php for ($padIdx = $printedRows; $padIdx < $padRows; $padIdx++): ?>
                        <tr style="height: 23px;">
                            <td style="border: 1px solid #000 !important;">&nbsp;</td>
                            <td style="border: 1px solid #000 !important;"></td>
                            <td style="border: 1px solid #000 !important;"></td>
                            <td style="border: 1px solid #000 !important;"></td>
                            <td style="border: 1px solid #000 !important;"></td>
                            <td style="border: 1px solid #000 !important;"></td>
                        </tr>
                    <?php endfor; ?>
                </tbody>
                <tfoot>
                    <tr style="background-color: #c99c04 !important; color: #000 !important; border-top: 1.5px solid #000 !important; border-bottom: 1.5px solid #000 !important;" class="fw-bold">
                        <td colspan="3" class="text-center text-uppercase" style="border: 1px solid #000 !important; padding: 3px 5px; font-size: 11.5px; letter-spacing: 1px;">
                            Total Vendor Debit Note Value
                        </td>
                        <td class="text-center" style="border: 1px solid #000 !important; padding: 3px 2px;">
                            <?= format_qty($totalQty) ?>
                        </td>
                        <td style="border: 1px solid #000 !important;"></td>
                        <td class="text-end" style="border: 1px solid #000 !important; padding: 3px 5px; font-size: 12px;">
                            <?= number_format((float)$ret['total_amount'], 2) ?>
                        </td>
                    </tr>
                </tfoot>
            </table>

            <?php if (!empty($ret['reason'])): ?>
                <div class="p-1 px-2 border border-dark rounded mb-2 small fw-bold" style="font-size: 10.5px;">
                    Reason / Remarks: <?= htmlspecialchars($ret['reason']) ?>
                </div>
            <?php endif; ?>

            <div class="d-flex justify-content-between pt-4 small fw-bold" style="font-size: 10px; color: #000; margin-top: 20px;">
                <div>Prepared By: __________________</div>
                <div>Warehouse Dispatch: __________________</div>
                <div>Vendor / Receiver Sign: __________________</div>
            </div>
        </div>
    </div>

    <script>
        if (new URLSearchParams(window.location.search).get('autoprint') === '1') {
            window.onload = function() { window.print(); };
        }
    </script>
</body>
</html>
