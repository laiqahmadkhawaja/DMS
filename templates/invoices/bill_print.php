<?php
/**
 * DMS - Distribution Management System
 * Invoice Printable Template (Matches Client Photo 2 & Photo 7)
 * 
 * Required variables when included:
 * $invoice - Array of invoice header data
 * $invoiceItems - Array of invoice line items
 * 
 * Optional variables:
 * $copyLabel - Optional string like 'Customer Copy', 'Office Copy', 'Delivery Copy'
 * $padRows - Integer for blank row padding (default 8 for 1-up, 4 for 2-up, 2 for 3-up)
 * $compactMode - Boolean for tighter margins and smaller fonts (default false)
 */

if (!defined('DMS_RUNNING')) {
    exit('Direct access not permitted.');
}

$copyLabel = $copyLabel ?? '';
$compactMode = !empty($compactMode);
$defaultPad = $compactMode ? 4 : 8;
$padRows = isset($padRows) ? (int)$padRows : $defaultPad;
$fontSize = $compactMode ? '10.5px' : '12px';
$headerFontSize = $compactMode ? '15px' : '18px';
$lineHeight = $compactMode ? '19px' : '23px';
?>

<div class="invoice-box <?= $compactMode ? 'invoice-box-compact' : '' ?>" style="width: 100%; box-sizing: border-box; margin-bottom: 2px;">
    <!-- Header: Business Title & Phone & Address -->
    <div class="invoice-header text-center pt-0 pb-1 position-relative">
        <?php if (!empty($copyLabel)): ?>
            <div class="position-absolute end-0 top-0">
                <span class="copy-badge" style="display: inline-block; font-size: 10px; font-weight: bold; padding: 2px 7px; border: 1.5px solid #000; background: #fff; text-transform: uppercase; letter-spacing: 0.5px;">
                    <?= htmlspecialchars($copyLabel) ?>
                </span>
            </div>
        <?php endif; ?>
        
        <h4 class="fw-bold mb-0 text-uppercase tracking-wider client-name" style="font-family: Arial, Helvetica, sans-serif; font-size: <?= $headerFontSize ?>; letter-spacing: 0.8px; line-height: 1.15; color: #000;">
            <?= CLIENT_NAME ?>
        </h4>
        <?php
            $headerContact = array_map('htmlspecialchars', array_filter([CLIENT_PHONE, CLIENT_ADDRESS]));
        ?>
        <?php if (!empty($headerContact)): ?>
        <div class="fw-bold text-dark client-contact" style="font-size: <?= $compactMode ? '10px' : '11px' ?>; margin-top: 2px;">
            <?= implode(' &nbsp;&bull;&nbsp; ', $headerContact) ?>
        </div>
        <?php endif; ?>
    </div>

    <!-- Metadata Section (Matches Photo 2 & 7 layout) -->
    <div class="metadata-table my-1">
        <table class="table table-borderless table-sm mb-0 fw-bold" style="width: 100% !important; table-layout: fixed; border-collapse: collapse !important; font-size: <?= $fontSize ?>; color: #000; line-height: 1.3;">
            <tbody>
                <tr>
                    <td style="width: 14%; padding: 1px 3px;">BILL NO.</td>
                    <td style="width: 42%; padding: 1px 3px; font-weight: bold;">
                        <?= htmlspecialchars($invoice['invoice_number']) ?>
                        <?php if (($invoice['pricing_mode'] ?? 'wholesale') === 'mrp'): ?>
                            <span style="font-size: 8.5px; border: 1px solid #198754; color: #198754; padding: 0 4px; border-radius: 2px; background: #fff; margin-left: 4px; font-weight: bold;">MRP PRICE</span>
                        <?php endif; ?>
                        <?php if (!empty($invoice['free_loose_pieces'])): ?>
                            <span style="font-size: 8.5px; border: 1px solid #000; padding: 0 4px; border-radius: 2px; background: #fff; margin-left: 4px; font-weight: bold;">BONUS/سکیم</span>
                        <?php endif; ?>
                    </td>
                    <td colspan="2" class="text-end pe-0" style="width: 44%; padding: 1px 0px; text-align: right;">
                        booker: <span class="fw-bold"><?= htmlspecialchars($invoice['booker_name'] ?? '') ?></span>
                    </td>
                </tr>
                <tr>
                    <td style="padding: 1px 3px;">Name :</td>
                    <td style="padding: 1px 3px; font-weight: bold;"><?= htmlspecialchars($invoice['customer_name'] ?? ($invoice['shop_name'] ?? '')) ?></td>
                    <td colspan="2" class="text-end pe-0" style="padding: 1px 0px; text-align: right;">
                        Date: <span class="date-badge" style="background-color: #c99c04; color: #000; font-weight: bold; padding: 1px 7px; border-radius: 2px; font-size: <?= $fontSize ?>; display: inline-block;">
                            <?= !empty($invoice['invoice_date']) ? date('d-m-y', strtotime($invoice['invoice_date'])) : date('d-m-y') ?>
                        </span>
                    </td>
                </tr>
                <tr>
                    <td style="padding: 1px 3px; vertical-align: top;">Address :</td>
                    <td style="padding: 1px 3px; vertical-align: top;"><?= htmlspecialchars($invoice['customer_address'] ?? ($invoice['address'] ?? ($invoice['area_name'] ?? ''))) ?></td>
                    <td colspan="2" class="text-end pe-0" style="padding: 1px 0px; text-align: right; vertical-align: top; white-space: nowrap;">
                        <?php $custPhone = trim((string)($invoice['customer_phone'] ?? ($invoice['phone'] ?? ''))); ?>
                        Phone: <span class="fw-bold"><?= $custPhone !== '' ? htmlspecialchars($custPhone) : '-' ?></span>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>

    <!-- Line Items Table (Matches Photo 2 & 7: Product | Carton | Con. Pkng | Box/Packets | Qty | Unit Prize | Total) -->
    <table class="table table-bordered table-sm invoice-items-table mb-1" style="width: 100% !important; table-layout: fixed; border: 1.5px solid #000 !important; border-collapse: collapse !important; font-size: <?= $fontSize ?>; color: #000;">
        <thead>
            <tr style="background-color: #f8f9fa; border-bottom: 1.5px solid #000 !important;" class="text-center fw-bold">
                <th style="width: 35%; border: 1px solid #000 !important; padding: 3px 5px; text-align: left;" class="text-start ps-1">Product</th>
                <th style="width: 9%; border: 1px solid #000 !important; padding: 3px 2px; text-align: center;">Carton</th>
                <th style="width: 10%; border: 1px solid #000 !important; padding: 3px 2px; text-align: center;">Con. Pkng</th>
                <th style="width: 11%; border: 1px solid #000 !important; padding: 3px 2px; text-align: center;">Box / Packets</th>
                <th style="width: 8%; border: 1px solid #000 !important; padding: 3px 2px; text-align: center;">Qty</th>
                <th style="width: 12%; border: 1px solid #000 !important; padding: 3px 4px; text-align: right; padding-right: 5px;">Unit Prize</th>
                <th style="width: 15%; border: 1px solid #000 !important; padding: 3px 5px; text-align: right;" class="text-end pe-1">Total</th>
            </tr>
        </thead>
        <tbody>
            <?php 
            $printedRows = 0;
            foreach ($invoiceItems as $item): 
                $printedRows++;
                $ctnQty  = (float)($item['carton_qty'] ?? 0);
                $packQty = (float)($item['pack_qty'] ?? 0);
                $pcsQty  = (float)($item['pcs_qty'] ?? 0);
                $packsPerCtn = (float)($item['ctn_ratio'] ?? 1) > 0 ? (int)$item['ctn_ratio'] : 1;
                $pcsPerPack  = (float)($item['pack_ratio'] ?? 1) > 0 ? (int)$item['pack_ratio'] : 1;
                $conPkg = $pcsPerPack > 1 ? "1*{$packsPerCtn}*{$pcsPerPack}" : "1*{$packsPerCtn}";
            ?>
                <tr style="height: <?= $lineHeight ?>;">
                    <td class="text-start ps-1 fw-semibold text-truncate" style="border: 1px solid #000 !important; padding: 1px 5px; text-align: left;">
                        <?= htmlspecialchars($item['product_name']) ?>
                        <?php if (function_exists('is_pharma_feature_enabled') && is_pharma_feature_enabled() && pharma_show_batch_on_print() && (!empty($item['batch_no']) || !empty($item['expiry_date']))): ?>
                            <span style="font-size: <?= $compactMode ? '8.5px' : '9.5px' ?>; color: #333; font-weight: normal; margin-left: 4px;">
                                [B:<?= htmlspecialchars((string)($item['batch_no'] ?: '-')) ?><?= !empty($item['expiry_date']) ? ' | Exp:' . date('m/y', strtotime((string)$item['expiry_date'])) : '' ?>]
                            </span>
                        <?php endif; ?>
                    </td>
                    <td class="text-center" style="border: 1px solid #000 !important; padding: 1px 2px; text-align: center;">
                        <?= $ctnQty > 0 ? (float)$ctnQty : '' ?>
                    </td>
                    <td class="text-center" style="border: 1px solid #000 !important; padding: 1px 2px; text-align: center;">
                        <?= htmlspecialchars($conPkg) ?>
                    </td>
                    <td class="text-center" style="border: 1px solid #000 !important; padding: 1px 2px; text-align: center;">
                        <?= $packQty > 0 ? (float)$packQty : (!empty($item['pack_code']) ? htmlspecialchars($item['pack_code']) : '') ?>
                    </td>
                    <td class="text-center fw-semibold" style="border: 1px solid #000 !important; padding: 1px 2px; text-align: center;">
                        <?= $pcsQty > 0 ? (float)$pcsQty : ((float)$item['quantity'] > 0 ? (float)$item['quantity'] : '') ?>
                    </td>
                    <td class="text-end pe-1" style="border: 1px solid #000 !important; padding: 1px 5px; text-align: right;">
                        <?= number_format((float)$item['rate'], 0) ?><?= (($item['unit_code'] ?? '') === 'PCS' || (int)($item['unit_id'] ?? 0) === 4) ? ' <span style="font-size:8.5px;">/Pc</span>' : (((int)($item['unit_id'] ?? 0) === 3 || (int)($item['unit_id'] ?? 0) === 2 || in_array(strtolower($item['unit_code'] ?? ''), ['pck', 'pack', 'box'])) ? ' <span style="font-size:8.5px;">/Pack</span>' : '') ?>
                    </td>
                    <td class="text-end pe-1 fw-bold" style="border: 1px solid #000 !important; padding: 1px 5px; text-align: right;">
                        <?= number_format((float)$item['line_total'], 0) ?>
                    </td>
                </tr>
            <?php endforeach; ?>

            <!-- Pad with blank rows for consistent paper height like in physical books -->
            <?php for ($padIdx = $printedRows; $padIdx < $padRows; $padIdx++): ?>
                <tr style="height: <?= $lineHeight ?>;">
                    <td style="border: 1px solid #000 !important; padding: 1px 5px;">&nbsp;</td>
                    <td style="border: 1px solid #000 !important; padding: 1px 2px;"></td>
                    <td style="border: 1px solid #000 !important; padding: 1px 2px;"></td>
                    <td style="border: 1px solid #000 !important; padding: 1px 2px;"></td>
                    <td style="border: 1px solid #000 !important; padding: 1px 2px;"></td>
                    <td style="border: 1px solid #000 !important; padding: 1px 5px;"></td>
                    <td style="border: 1px solid #000 !important; padding: 1px 5px;"></td>
                </tr>
            <?php endfor; ?>
        </tbody>
        <tfoot>
            <?php 
            $totDiscount = (float)($invoice['extra_discount_amount'] ?? 0) + (float)($invoice['item_discount_amount'] ?? 0);
            $prevBal = isset($invoice['previous_balance']) && $invoice['previous_balance'] !== null && $invoice['previous_balance'] !== ''
                ? (float)$invoice['previous_balance']
                : (function_exists('calculate_invoice_previous_balance') ? calculate_invoice_previous_balance($invoice) : (float)($invoice['customer_current_balance'] ?? 0));
            $billNet = (float)$invoice['net_amount'];
            $totalPayable = round($prevBal + $billNet, 2);
            $paidAmt = (float)($invoice['paid_amount'] ?? 0);
            $remBalance = round($totalPayable - $paidAmt, 2);
            $grossAmt = (float)$invoice['gross_amount'];

            // Compute total cartons & pieces
            $sumCtns = 0; $sumPacks = 0; $sumPcs = 0;
            foreach ($invoiceItems as $it) {
                $sumCtns += (float)($it['carton_qty'] ?? 0);
                $sumPacks += (float)($it['pack_qty'] ?? 0);
                $sumPcs += (float)($it['pcs_qty'] ?? 0);
            }
            $qtySummary = [];
            if ($sumCtns > 0) $qtySummary[] = "{$sumCtns} Ctns";
            if ($sumPacks > 0) $qtySummary[] = "{$sumPacks} Pck";
            if ($sumPcs > 0) $qtySummary[] = "{$sumPcs} Pcs";
            ?>
            <!-- Subtotal Row -->
            <tr style="background-color: #fff; color: #000; border-top: 1.5px solid #000 !important; border-bottom: 1px solid #000 !important;" class="fw-bold">
                <td colspan="4" class="text-start ps-2 text-uppercase" style="border: 1px solid #000 !important; padding: 2px 5px; font-size: <?= $fontSize ?>;">
                    <?= !empty($qtySummary) ? 'Total Qty: ' . implode(' + ', $qtySummary) : 'SUBTOTAL' ?>
                </td>
                <td colspan="2" class="text-end pe-2 text-uppercase" style="border: 1px solid #000 !important; padding: 2px 6px; font-size: <?= $fontSize ?>; white-space: nowrap;">
                    Subtotal:
                </td>
                <td class="text-end pe-1 fw-bold" style="border: 1px solid #000 !important; padding: 2px 5px; font-size: <?= $fontSize ?>; white-space: nowrap;">
                    <?= number_format($grossAmt, 0) ?>
                </td>
            </tr>

            <!-- Last Row: Multi-Column Summary (Total Discount | Current Bill | Previous Balance | TOTAL NET PAYABLE) -->
            <tr style="background-color: #fff; color: #000; border-top: 1px solid #000 !important; border-bottom: 1.5px solid #000 !important;" class="fw-bold">
                <!-- 1. Total Discount -->
                <td colspan="1" class="text-center" style="border: 1px solid #000 !important; padding: 3px 2px; vertical-align: middle; background-color: #fff;">
                    <div style="font-size: <?= $compactMode ? '8.5px' : '9.5px' ?>; color: #555; text-transform: uppercase;">Total Discount</div>
                    <div style="font-size: <?= $compactMode ? '11px' : '12px' ?>; font-weight: bold; color: <?= $totDiscount > 0 ? '#dc2626' : '#000' ?>;">
                        <?= DEFAULT_CURRENCY ?> <?= number_format($totDiscount, 0) ?>
                    </div>
                </td>
                <!-- 2. Current Bill -->
                <td colspan="2" class="text-center" style="border: 1px solid #000 !important; padding: 3px 2px; vertical-align: middle; background-color: #fff;">
                    <div style="font-size: <?= $compactMode ? '8.5px' : '9.5px' ?>; color: #555; text-transform: uppercase;">Current Bill</div>
                    <div style="font-size: <?= $compactMode ? '11px' : '12px' ?>; font-weight: bold; color: #0f172a;">
                        <?= DEFAULT_CURRENCY ?> <?= number_format($billNet, 0) ?>
                    </div>
                </td>
                <!-- 3. Previous Balance -->
                <td colspan="2" class="text-center" style="border: 1px solid #000 !important; padding: 3px 2px; vertical-align: middle; background-color: #fff;">
                    <div style="font-size: <?= $compactMode ? '8.5px' : '9.5px' ?>; color: #555; text-transform: uppercase;">Previous Balance</div>
                    <div style="font-size: <?= $compactMode ? '11px' : '12px' ?>; font-weight: bold; color: <?= $prevBal > 0 ? '#dc2626' : ($prevBal < 0 ? '#16a34a' : '#000') ?>;">
                        <?= DEFAULT_CURRENCY ?> <?= number_format($prevBal, 0) ?>
                    </div>
                </td>
                <!-- 4. TOTAL NET PAYABLE -->
                <td colspan="2" class="text-center" style="background-color: #fef3c7 !important; border: 1.5px solid #d97706 !important; padding: 3px 2px; vertical-align: middle;">
                    <div style="font-size: <?= $compactMode ? '8.5px' : '9.5px' ?>; font-weight: bold; color: #000; text-transform: uppercase; letter-spacing: 0.5px;">TOTAL NET PAYABLE</div>
                    <div style="font-size: <?= $compactMode ? '12px' : '13px' ?>; font-weight: 800; color: #000;">
                        <?= DEFAULT_CURRENCY ?> <?= number_format($totalPayable, 0) ?>
                    </div>
                </td>
            </tr>

            <?php if ($paidAmt > 0): ?>
            <tr style="background-color: #fff; color: #000; border-top: 1px solid #000 !important;" class="fw-bold">
                <td colspan="3" class="text-end text-uppercase text-success" style="border: 1px solid #000 !important; padding: 1.5px 5px; font-size: <?= $fontSize ?>;">
                    Cash Paid: -<?= DEFAULT_CURRENCY ?> <?= number_format($paidAmt, 0) ?>
                </td>
                <td colspan="4" class="text-end text-uppercase text-danger" style="border: 1px solid #000 !important; padding: 1.5px 5px; font-size: <?= $fontSize ?>;">
                    Net Balance Due: <?= DEFAULT_CURRENCY ?> <?= number_format($remBalance, 0) ?>
                </td>
            </tr>
            <?php endif; ?>
        </tfoot>
    </table>

    <!-- Footer Instructions / Terms (if configured in Settings) -->
    <?php 
        $billInstructions = get_setting('bill_instructions', 'نوٹ: برائے مہربانی مال گن کر اور چیک کر کے وصول کریں۔ بعد میں کسی کمی بیشی کی شکایت قابل قبول نہیں ہوگی۔');
    ?>
    <?php if (!empty($billInstructions)): ?>
        <div class="bill-instructions text-center mt-1 mb-1 px-1 py-1" style="font-size: <?= $compactMode ? '12px' : '14px' ?>; border-top: 1px dashed #555; border-bottom: 1px dashed #555; color: #000; font-weight: 600; line-height: 1.25;">
            <?= nl2br(htmlspecialchars($billInstructions)) ?>
        </div>
    <?php endif; ?>

    <!-- Footer Note & Signatures -->
    <div class="d-flex justify-content-between pt-1 small fw-bold" style="font-size: <?= $compactMode ? '9px' : '10.5px' ?>; color: #000; margin-top: <?= $compactMode ? '12px' : '28px' ?>; padding-top: 3px;">
        <div>Customer Signature: __________________</div>
        <div>Salesman: <?= htmlspecialchars($invoice['salesman_name'] ?? 'Route Delivery') ?></div>
        <div>Authorized: __________________</div>
    </div>
</div>
