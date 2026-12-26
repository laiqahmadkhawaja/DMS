<?php
/**
 * DMS - Sales Returns - Edit Return Voucher
 * Allows modifying return quantities, return rates, discount percentages, stock condition, and remarks.
 * Safely reverses previous stock movements, customer balance, and GL entries before applying updates.
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';
require_once INCLUDES_PATH . '/inventory_functions.php';
require_once INCLUDES_PATH . '/accounting_functions.php';

require_login();
require_permission('returns_edit');
ensure_sales_return_discount_amount_column();

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    set_flash('danger', 'Invalid return voucher ID.');
    redirect(APP_URL . '/modules/returns/index.php');
}

$ret = db_fetch_one("
    SELECT 
        sr.*,
        c.shop_name as customer_name,
        c.customer_code,
        c.address as customer_address,
        c.current_balance as customer_current_balance,
        inv.invoice_number,
        inv.invoice_date,
        inv.gross_amount as invoice_gross_amount,
        inv.net_amount as invoice_net_amount,
        inv.item_discount_amount as invoice_item_discount,
        inv.extra_discount_amount as invoice_extra_discount,
        inv.subtotal_discount_percent as invoice_subtotal_discount_pct,
        inv.load_sheet_id,
        ls.load_number,
        st.settlement_number
    FROM sales_returns sr
    JOIN customers c ON sr.customer_id = c.id
    LEFT JOIN sales_invoices inv ON sr.invoice_id = inv.id
    LEFT JOIN load_sheets ls ON inv.load_sheet_id = ls.id
    LEFT JOIN settlements st ON sr.settlement_id = st.id
    WHERE sr.id = ?
", [$id]);

if (!$ret) {
    set_flash('danger', 'Return voucher not found.');
    redirect(APP_URL . '/modules/returns/index.php');
}

// Check if linked settlement is already closed
$isSettlementLocked = false;
if (!empty($ret['settlement_id'])) {
    $stStatus = db_fetch_val("SELECT status FROM settlements WHERE id = ?", [$ret['settlement_id']]);
    if (in_array($stStatus, ['finalized', 'reconciled'], true)) {
        $isSettlementLocked = true;
    }
}

$existingItems = db_fetch_all("
    SELECT 
        sri.*,
        p.product_code,
        p.product_name,
        p.carton_rate,
        p.piece_rate,
        p.carton_qty as packs_per_ctn,
        p.pack_qty as pcs_per_pack,
        u.unit_code,
        u.unit_name
    FROM sales_return_items sri
    JOIN products p ON sri.product_id = p.id
    JOIN units u ON sri.unit_id = u.id
    WHERE sri.sales_return_id = ?
    ORDER BY sri.id ASC
", [$id]);

// If this return is bill-wise, fetch invoice line items
$invoiceItems = [];
$invoiceDiscountInfo = [
    'has_discount' => false,
    'item_discount' => 0.0,
    'extra_discount' => 0.0,
    'subtotal_pct' => 0.0,
    'effective_pct' => 0.0
];

if (!empty($ret['invoice_id'])) {
    $invId = (int)$ret['invoice_id'];
    $itemDiscTotal = (float)$ret['invoice_item_discount'];
    $extraDiscTotal = (float)$ret['invoice_extra_discount'];
    $grossTotal = (float)$ret['invoice_gross_amount'];
    $totalDisc = $itemDiscTotal + $extraDiscTotal;
    $overallDiscPct = ($grossTotal > 0 && $totalDisc > 0) ? round(($totalDisc / $grossTotal) * 100, 2) : 0.0;

    $invoiceDiscountInfo = [
        'has_discount' => ($totalDisc > 0),
        'item_discount' => $itemDiscTotal,
        'extra_discount' => $extraDiscTotal,
        'subtotal_pct' => (float)$ret['invoice_subtotal_discount_pct'],
        'effective_pct' => $overallDiscPct
    ];

    $invRows = db_fetch_all("
        SELECT 
            sii.*,
            p.product_code,
            p.product_name,
            p.carton_qty as packs_per_ctn,
            p.pack_qty as pcs_per_pack,
            p.carton_rate,
            p.piece_rate,
            u.unit_code,
            u.unit_name
        FROM sales_invoice_items sii
        JOIN products p ON sii.product_id = p.id
        JOIN units u ON sii.unit_id = u.id
        WHERE sii.invoice_id = ?
        ORDER BY sii.id ASC
    ", [$invId]);

    // Index existing return items by product_id
    $existingByProd = [];
    foreach ($existingItems as $ei) {
        $existingByProd[$ei['product_id']] = $ei;
    }

    foreach ($invRows as $row) {
        $prodId = (int)$row['product_id'];
        $packsPerCtn = (float)($row['packs_per_ctn'] > 0 ? $row['packs_per_ctn'] : 1);
        $pcsPerPack  = (float)($row['pcs_per_pack'] > 0 ? $row['pcs_per_pack'] : 1);
        $pcsPerCtn   = $packsPerCtn * $pcsPerPack;
        if ($pcsPerCtn <= 0) $pcsPerCtn = 1.0;

        // Billed carton equivalent
        $billedCtn = (float)$row['quantity'];
        if (strtolower($row['unit_code'] ?? '') === 'pcs') {
            $billedCtn = $row['quantity'] / $pcsPerCtn;
        } elseif (in_array(strtolower($row['unit_code'] ?? ''), ['pack', 'pck'], true)) {
            $billedCtn = $row['quantity'] / $packsPerCtn;
        }

        // Previous returns on OTHER vouchers
        $prevOtherRetPcs = (float)db_fetch_val("
            SELECT COALESCE(SUM(
                (sri.carton_qty * ?) + (sri.pack_qty * ?) + sri.pcs_qty
            ), 0)
            FROM sales_return_items sri
            JOIN sales_returns sr ON sr.id = sri.sales_return_id
            WHERE sr.invoice_id = ? AND sri.product_id = ? AND sr.id != ? AND sr.status != 'cancelled'
        ", [$pcsPerCtn, $pcsPerPack, $invId, $prodId, $id]);

        $prevOtherCtn = $pcsPerCtn > 0 ? round($prevOtherRetPcs / $pcsPerCtn, 2) : 0;
        $maxAvailCtn = max(0, round($billedCtn - $prevOtherCtn, 2));

        $itemDiscPct = (float)$row['discount_percent'];
        $effectiveDiscPct = max($itemDiscPct, $overallDiscPct);
        $grossRate = (float)$row['rate'];
        $effectiveRate = round($grossRate * (1 - ($effectiveDiscPct / 100)), 2);

        $curReturn = $existingByProd[$prodId] ?? null;
        $rowUnitCode = $curReturn ? strtolower($curReturn['unit_code'] ?? 'ctn') : strtolower($row['unit_code'] ?? 'ctn');

        $curDiscAmt = 0.0;
        if ($curReturn) {
            if (isset($curReturn['discount_amount']) && (float)$curReturn['discount_amount'] > 0) {
                $curDiscAmt = (float)$curReturn['discount_amount'];
            } elseif ((float)($curReturn['discount_percent'] ?? 0) > 0) {
                $cGross = (float)$curReturn['quantity'] * (float)$curReturn['rate'];
                $curDiscAmt = round(($cGross * (float)$curReturn['discount_percent']) / 100.0, 2);
            }
        }
        $invoiceItems[] = [
            'product_id'        => $prodId,
            'product_name'      => $row['product_name'],
            'product_code'      => $row['product_code'],
            'unit_code'         => $rowUnitCode,
            'unit_id'           => $curReturn ? $curReturn['unit_id'] : $row['unit_id'],
            'packs_per_ctn'     => $packsPerCtn,
            'pcs_per_pack'      => $pcsPerPack,
            'pcs_per_ctn'       => $pcsPerCtn,
            'billed_qty'        => $row['quantity'],
            'billed_ctn'        => $billedCtn,
            'gross_rate'        => $grossRate,
            'item_disc_pct'     => $itemDiscPct,
            'effective_disc_pct'=> $effectiveDiscPct,
            'effective_rate'    => $effectiveRate,
            'prev_ret_ctn'      => $prevOtherCtn,
            'max_avail_ctn'     => $maxAvailCtn,
            // Pre-fill existing return values if present
            'current_carton'    => $curReturn ? (float)$curReturn['carton_qty'] : 0,
            'current_pack'      => $curReturn ? (float)$curReturn['pack_qty'] : 0,
            'current_pcs'       => $curReturn ? (float)$curReturn['pcs_qty'] : 0,
            'current_rate'      => $curReturn ? (float)$curReturn['rate'] : $effectiveRate,
            'current_disc_pct'  => $curReturn ? (float)$curReturn['discount_percent'] : 0,
            'current_disc_amt'  => round($curDiscAmt, 2),
            'current_condition' => $curReturn ? $curReturn['condition_type'] : $ret['condition_type'],
            'current_reason'    => $curReturn ? $curReturn['reason'] : $ret['reason'],
            'current_amount'    => $curReturn ? (float)$curReturn['amount'] : 0.0
        ];
    }
}

$errors = [];

// Handle POST Update
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $returnDate      = sanitize_input($_POST['return_date'] ?? $ret['return_date']);
    $conditionType   = sanitize_input($_POST['condition_type'] ?? 'saleable');
    $freeLoosePieces = !empty($_POST['free_loose_pieces']) ? 1 : 0;
    $reason          = sanitize_input($_POST['reason'] ?? '');

    $itemProductIds = $_POST['item_product_id'] ?? [];
    $itemCartonQtys = $_POST['item_carton_qty'] ?? [];
    $itemPackQtys   = $_POST['item_pack_qty'] ?? [];
    $itemPcsQtys    = $_POST['item_pcs_qty'] ?? [];
    $itemUnits      = $_POST['item_unit'] ?? [];
    $itemRates           = $_POST['item_rate'] ?? [];
    $itemDiscountAmounts = $_POST['item_discount_amount'] ?? [];
    $itemDiscounts       = $_POST['item_discount_percent'] ?? [];
    $itemConditions      = $_POST['item_condition'] ?? [];
    $itemReasons    = $_POST['item_reason'] ?? [];

    $validItems = [];
    $totalAmount = 0.0;
    $totalCartons = 0.0;
    $totalPieces = 0.0;

    foreach ($itemProductIds as $idx => $pid) {
        $prodId    = (int)$pid;
        $cartonQty = (float)($itemCartonQtys[$idx] ?? 0);
        $packQty   = (float)($itemPackQtys[$idx] ?? 0);
        $pcsQty    = (float)($itemPcsQtys[$idx] ?? 0);
        $unitCode  = strtolower(trim((string)($itemUnits[$idx] ?? 'ctn')));
        $rate      = (float)($itemRates[$idx] ?? 0);
        $hasDiscAmt = array_key_exists($idx, $itemDiscountAmounts);
        $discAmtIn  = $hasDiscAmt ? (float)$itemDiscountAmounts[$idx] : 0.0;
        $discPctIn  = (float)($itemDiscounts[$idx] ?? 0);
        $lineCond  = sanitize_input($itemConditions[$idx] ?? $conditionType);
        $lineReas  = sanitize_input($itemReasons[$idx] ?? $reason);

        if ($prodId <= 0 || ($cartonQty <= 0 && $packQty <= 0 && $pcsQty <= 0)) {
            continue;
        }

        $prod = db_fetch_one("SELECT * FROM products WHERE id = ?", [$prodId]);
        if (!$prod) continue;

        $ratios = get_product_packaging_ratios($prod);
        $packsPerCtn = $ratios['packs_per_ctn'];
        $pcsPerPack  = $ratios['pcs_per_pack'];

        $basePieces   = calculate_base_pieces($cartonQty, $packQty, $pcsQty, $packsPerCtn, $pcsPerPack);
        $equivCartons = calculate_carton_equivalent($cartonQty, $packQty, $pcsQty, $packsPerCtn, $pcsPerPack);

        $billablePcs = $freeLoosePieces ? 0 : $pcsQty;
        $billableBasePieces = calculate_base_pieces($cartonQty, $packQty, $billablePcs, $packsPerCtn, $pcsPerPack);
        $billableCartons    = calculate_carton_equivalent($cartonQty, $packQty, $billablePcs, $packsPerCtn, $pcsPerPack);

        if ($unitCode === 'pcs') {
            $lineGross = $billableBasePieces * $rate;
            $unitId = 4;
            $itemQty = $billableBasePieces;
        } elseif ($unitCode === 'pack' || $unitCode === 'pck') {
            $packsEquivalent = $pcsPerPack > 0 ? ($billableBasePieces / $pcsPerPack) : 0;
            $lineGross = $packsEquivalent * $rate;
            $unitId = 3;
            $itemQty = $packsEquivalent;
        } else {
            $lineGross = $billableCartons * $rate;
            $unitId = 1;
            $itemQty = $billableCartons;
        }

        if ($hasDiscAmt) {
            $lineDiscount = min($lineGross, max(0.0, round($discAmtIn, 2)));
            $discPct      = $lineGross > 0 ? round(($lineDiscount / $lineGross) * 100.0, 2) : 0.0;
        } else {
            $discPct      = max(0.0, min(100.0, $discPctIn));
            $lineDiscount = round(($lineGross * $discPct) / 100.0, 2);
        }
        $lineNet = max(0, round($lineGross - $lineDiscount, 2));

        $totalAmount  += $lineNet;
        $totalCartons += $cartonQty;
        $totalPieces  += $pcsQty;

        $validItems[] = [
            'product_id'       => $prodId,
            'unit_id'          => $unitId,
            'carton_qty'       => $cartonQty,
            'pack_qty'         => $packQty,
            'pcs_qty'          => $pcsQty,
            'quantity'         => $itemQty,
            'base_pieces'      => $basePieces,
            'rate'             => $rate,
            'discount_percent' => $discPct,
            'discount_amount'  => $lineDiscount,
            'amount'           => $lineNet,
            'reason'           => $lineReas,
            'condition_type'   => $lineCond
        ];
    }

    if (empty($validItems)) {
        $errors[] = "Please specify at least one product with quantity greater than zero to return.";
    }

    if (empty($errors)) {
        try {
            db()->beginTransaction();
            $userId = current_user_id();
            $customerId = (int)$ret['customer_id'];
            $invoiceId  = !empty($ret['invoice_id']) ? (int)$ret['invoice_id'] : 0;
            $oldTotal   = (float)$ret['total_amount'];

            // 1. REVERSE OLD STOCK MOVEMENTS & BALANCES
            foreach ($existingItems as $oi) {
                $pInfo = db_fetch_one("SELECT carton_qty, pack_qty FROM products WHERE id = ?", [$oi['product_id']]);
                $ratios = get_product_packaging_ratios($pInfo);
                $oldBasePcs = calculate_base_pieces($oi['carton_qty'], $oi['pack_qty'], $oi['pcs_qty'], $ratios['packs_per_ctn'], $ratios['pcs_per_pack']);

                $col = 'saleable_qty';
                if ($oi['condition_type'] === 'damaged') {
                    $col = 'damaged_qty';
                } elseif ($oi['condition_type'] === 'expired') {
                    $col = 'expired_qty';
                }

                db_execute("
                    UPDATE stock_balances 
                    SET {$col} = GREATEST(0, {$col} - ?),
                        total_qty = GREATEST(0, total_qty - ?),
                        total_value = total_qty * avg_unit_cost,
                        last_updated_at = NOW()
                    WHERE warehouse_id = 1 AND product_id = ?
                ", [$oldBasePcs, $oldBasePcs, $oi['product_id']]);
            }
            db_execute("DELETE FROM stock_movements WHERE reference_type = 'sales_return' AND reference_id = ?", [$id]);

            // 2. REVERSE OLD CUSTOMER BALANCE & JOURNAL ENTRY
            $affectedJeAccounts = [ACC_RETURNS => true, ACC_RECEIVABLES => true];
            if (!$isSettlementLocked && $ret['status'] === 'processed') {
                update_customer_balance($customerId, $oldTotal, 'increase');

                // Delete old Journal Entry (including legacy empty reference_type)
                $retNumPattern = "%#{$ret['return_number']}%";
                $oldJE = db_fetch_one("
                    SELECT id FROM journal_entries
                    WHERE reference_id = ?
                      AND (
                          reference_type = 'sales_return'
                          OR (
                              (reference_type = '' OR reference_type IS NULL)
                              AND (
                                  narration LIKE ?
                                  OR EXISTS (
                                      SELECT 1 FROM journal_entry_lines jel
                                      WHERE jel.journal_entry_id = journal_entries.id AND jel.description LIKE ?
                                  )
                              )
                          )
                      )
                    LIMIT 1
                ", [$id, $retNumPattern, $retNumPattern]);
                if ($oldJE) {
                    $oldAccs = db_fetch_all("SELECT DISTINCT account_id FROM journal_entry_lines WHERE journal_entry_id = ?", [$oldJE['id']]);
                    foreach ($oldAccs as $oa) {
                        $affectedJeAccounts[(int)$oa['account_id']] = true;
                    }
                    db_execute("DELETE FROM journal_entry_lines WHERE journal_entry_id = ?", [$oldJE['id']]);
                    db_execute("DELETE FROM journal_entries WHERE id = ?", [$oldJE['id']]);
                }
            }

            // Reverse old Load Sheet returned_qty if applicable
            $linkedLsId = (int)db_fetch_val("
                SELECT COALESCE(inv.load_sheet_id, lso.load_sheet_id) 
                FROM sales_invoices inv
                LEFT JOIN load_sheet_orders lso ON inv.order_id = lso.order_id
                WHERE inv.id = ?
                LIMIT 1
            ", [$invoiceId]);

            if ($linkedLsId > 0) {
                foreach ($existingItems as $oi) {
                    $pInfo = db_fetch_one("SELECT carton_qty, pack_qty FROM products WHERE id = ?", [$oi['product_id']]);
                    $pPerC = (float)($pInfo['carton_qty'] ?? 1);
                    $pcPerP = (float)($pInfo['pack_qty'] ?? 1);
                    if ($pPerC <= 0) $pPerC = 1.0;
                    if ($pcPerP <= 0) $pcPerP = 1.0;
                    $pcsPerCtnTotal = $pPerC * $pcPerP;
                    $oldCtnEquiv = (float)$oi['carton_qty'] + ((float)$oi['pack_qty'] / $pPerC) + ((float)$oi['pcs_qty'] / $pcsPerCtnTotal);

                    db_execute("
                        UPDATE load_sheet_items 
                        SET returned_qty = GREATEST(0, returned_qty - ?)
                        WHERE load_sheet_id = ? AND product_id = ?
                    ", [$oldCtnEquiv, $linkedLsId, $oi['product_id']]);
                }
            }

            // 3. DELETE OLD RETURN ITEMS
            db_execute("DELETE FROM sales_return_items WHERE sales_return_id = ?", [$id]);

            // 4. UPDATE SALES RETURNS HEADER
            db_execute("
                UPDATE sales_returns 
                SET return_date = ?, total_amount = ?, free_loose_pieces = ?, reason = ?, condition_type = ?, updated_at = NOW() 
                WHERE id = ?
            ", [$returnDate, $totalAmount, $freeLoosePieces, $reason, $conditionType, $id]);

            // 5. INSERT NEW RETURN ITEMS & RECORD STOCK MOVEMENTS
            $stmtItem = db()->prepare("
                INSERT INTO sales_return_items (
                    sales_return_id, product_id, unit_id, carton_qty, pack_qty, pcs_qty, 
                    quantity, rate, discount_percent, discount_amount, amount, reason, condition_type, created_at
                ) VALUES (
                    ?, ?, ?, ?, ?, ?, 
                    ?, ?, ?, ?, ?, ?, ?, NOW()
                )
            ");

            foreach ($validItems as $vi) {
                $stmtItem->execute([
                    $id, $vi['product_id'], $vi['unit_id'],
                    $vi['carton_qty'], $vi['pack_qty'], $vi['pcs_qty'],
                    $vi['quantity'], $vi['rate'], $vi['discount_percent'], $vi['discount_amount'],
                    $vi['amount'], $vi['reason'], $vi['condition_type']
                ]);

                $movementType = ($vi['condition_type'] === 'damaged' || $vi['condition_type'] === 'expired') ? 'sales_return_damaged' : 'sales_return_saleable';
                $retQty = (float)$vi['base_pieces'];
                $retAmt = (float)$vi['amount'];
                $pieceCost = $retQty > 0 ? round($retAmt / $retQty, 6) : 0;

                record_stock_movement([
                    'product_id'     => $vi['product_id'],
                    'warehouse_id'   => 1,
                    'movement_type'  => $movementType,
                    'reference_type' => 'sales_return',
                    'reference_id'   => $id,
                    'qty_in'         => $retQty,
                    'qty_out'        => 0,
                    'unit_cost'      => $pieceCost,
                    'total_cost'     => $retAmt,
                    'remarks'        => "Sales return #{$ret['return_number']} edited ({$vi['condition_type']})",
                    'condition_type' => $vi['condition_type']
                ]);
            }

            // 6. APPLY NEW FINANCIAL ADJUSTMENTS & GENERAL LEDGER
            if (!$isSettlementLocked && $ret['status'] === 'processed') {
                update_customer_balance($customerId, $totalAmount, 'decrease');

                post_journal_entry([
                    'entry_date'     => $returnDate,
                    'reference_type' => 'sales_return',
                    'reference_id'   => $id,
                    'narration'      => "Sales Return #{$ret['return_number']} ({$conditionType}) - Edited"
                ], [
                    ['account_id' => ACC_RETURNS, 'debit' => $totalAmount, 'credit' => 0.00, 'description' => "Sales Return Voucher #{$ret['return_number']}"],
                    ['account_id' => ACC_RECEIVABLES, 'debit' => 0.00, 'credit' => $totalAmount, 'party_type' => 'customer', 'party_id' => $customerId, 'description' => "Credit note for goods returned #{$ret['return_number']}"]
                ]);

                if (function_exists('recalculate_account_balance')) {
                    foreach (array_keys($affectedJeAccounts) as $accId) {
                        recalculate_account_balance((int)$accId);
                    }
                }
                recalculate_customer_balance($customerId);
            }

            // 7. UPDATE SALES INVOICE & LOAD SHEET FROM AUTHORITATIVE RETURN SUM
            if ($invoiceId > 0 && $ret['status'] === 'processed') {
                $invFin = db_fetch_one("SELECT net_amount, paid_amount FROM sales_invoices WHERE id = ?", [$invoiceId]);
                if ($invFin) {
                    $sumReturns = round((float)db_fetch_val("
                        SELECT COALESCE(SUM(total_amount), 0)
                        FROM sales_returns
                        WHERE invoice_id = ? AND status = 'processed'
                    ", [$invoiceId]), 2);
                    $invNet  = (float)$invFin['net_amount'];
                    $invPaid = (float)$invFin['paid_amount'];
                    $newCreditAmt = max(0.0, round($invNet - $invPaid - $sumReturns, 2));
                    $covered      = round($invPaid + $sumReturns, 2);
                    $newPayStatus = ($covered >= $invNet) ? 'paid' : ($covered > 0 ? 'partial' : 'unpaid');

                    db_execute("
                        UPDATE sales_invoices 
                        SET return_amount = ?, credit_amount = ?, payment_status = ?, updated_at = NOW()
                        WHERE id = ?
                    ", [$sumReturns, $newCreditAmt, $newPayStatus, $invoiceId]);
                }

                if ($linkedLsId > 0) {
                    foreach ($validItems as $vi) {
                        $pInfo = db_fetch_one("SELECT carton_qty, pack_qty FROM products WHERE id = ?", [$vi['product_id']]);
                        $pPerC = (float)($pInfo['carton_qty'] ?? 1);
                        $pcPerP = (float)($pInfo['pack_qty'] ?? 1);
                        if ($pPerC <= 0) $pPerC = 1.0;
                        if ($pcPerP <= 0) $pcPerP = 1.0;
                        $pcsPerCtnTotal = $pPerC * $pcPerP;
                        $newCtnEquiv = (float)$vi['carton_qty'] + ((float)$vi['pack_qty'] / $pPerC) + ((float)$vi['pcs_qty'] / $pcsPerCtnTotal);

                        $existsLsi = db_fetch_val("SELECT id FROM load_sheet_items WHERE load_sheet_id = ? AND product_id = ?", [$linkedLsId, $vi['product_id']]);
                        if ($existsLsi) {
                            db_execute("
                                UPDATE load_sheet_items 
                                SET returned_qty = returned_qty + ?
                                WHERE load_sheet_id = ? AND product_id = ?
                            ", [$newCtnEquiv, $linkedLsId, $vi['product_id']]);
                        } else {
                            db_execute("
                                INSERT INTO load_sheet_items (load_sheet_id, product_id, unit_id, carton_qty, pack_qty, pcs_qty, ordered_qty, required_qty, loaded_qty, short_qty, returned_qty, rate, total_amount, created_at)
                                VALUES (?, ?, ?, 0, 0, 0, 0, 0, 0, 0, ?, ?, ?, NOW())
                            ", [$linkedLsId, $vi['product_id'], $vi['unit_id'], $newCtnEquiv, $vi['rate'], $vi['amount']]);
                        }
                    }
                }
            }

            if (function_exists('audit_log')) {
                audit_log('edit_return', 'sales_returns', (string)$id, "Updated sales return {$ret['return_number']} to {$totalAmount} Rs. (Reversed old {$oldTotal} Rs.)");
            }

            db()->commit();
            set_flash('success', "Return voucher #{$ret['return_number']} has been successfully updated.");
            redirect(APP_URL . '/modules/returns/view.php?id=' . $id);

        } catch (Exception $e) {
            db()->rollBack();
            error_log("Error editing sales return: " . $e->getMessage());
            $errors[] = "Error updating return: " . $e->getMessage();
        }
    }
}

$pageTitle = 'Edit Return Voucher: ' . $ret['return_number'];
$activeMenu = 'returns';
$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => APP_URL . '/dashboard.php'],
    ['label' => 'Sales Returns', 'url' => 'index.php'],
    ['label' => $ret['return_number'], 'url' => 'view.php?id=' . $id],
    ['label' => 'Edit', 'url' => '']
];

require_once INCLUDES_PATH . '/header.php';
require_once INCLUDES_PATH . '/sidebar.php';
require_once INCLUDES_PATH . '/topbar.php';
?>

<div class="d-flex align-items-center justify-content-between mb-3 pb-2 border-bottom">
    <div>
        <h5 class="mb-0 fw-bold text-dark"><i class="bi bi-pencil-square me-2 text-primary"></i>Edit Sales Return Voucher</h5>
        <small class="text-muted">Modify return quantities, rates, discount percentages, or restocking conditions</small>
    </div>
    <div class="d-flex gap-2">
        <a href="<?= APP_URL ?>/modules/returns/view.php?id=<?= $id ?>" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-arrow-left me-1"></i> Back to Return View
        </a>
    </div>
</div>

<?php if (!empty($errors)): ?>
    <div class="alert alert-danger py-2">
        <ul class="mb-0 ps-3">
            <?php foreach ($errors as $err): ?>
                <li><?= htmlspecialchars($err) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<?php if ($isSettlementLocked): ?>
    <div class="alert alert-warning py-2 mb-3">
        <i class="bi bi-lock-fill me-1"></i> <strong>Notice:</strong> This return was processed as part of a finalized route settlement (<?= htmlspecialchars($ret['settlement_number'] ?? '') ?>). Financial adjustments cannot be re-applied to the closed route settlement.
    </div>
<?php endif; ?>

<form method="POST" id="editReturnForm" action="<?= APP_URL ?>/modules/returns/edit.php?id=<?= $id ?>">
    <!-- Voucher Top Meta Card -->
    <div class="card-dms p-3 mb-3">
        <div class="row g-3">
            <div class="col-md-3">
                <label class="form-label text-muted small mb-1 fw-bold">Return Voucher #</label>
                <input type="text" class="form-control form-control-sm bg-light fw-bold text-primary" value="<?= htmlspecialchars($ret['return_number']) ?>" readonly>
            </div>
            <div class="col-md-3">
                <label class="form-label text-muted small mb-1 fw-bold">Customer / Shop</label>
                <input type="text" class="form-control form-control-sm bg-light fw-bold" value="<?= htmlspecialchars($ret['customer_name']) ?> (<?= htmlspecialchars($ret['customer_code']) ?>)" readonly>
                <input type="hidden" name="customer_id" value="<?= $ret['customer_id'] ?>">
            </div>
            <div class="col-md-2">
                <label class="form-label text-muted small mb-1 fw-bold">Return Date</label>
                <input type="date" name="return_date" class="form-control form-control-sm" value="<?= htmlspecialchars($ret['return_date']) ?>" required>
            </div>
            <div class="col-md-2">
                <label class="form-label text-muted small mb-1 fw-bold">Default Condition</label>
                <select name="condition_type" id="defaultCondition" class="form-select form-select-sm" onchange="onDefaultConditionChange(this.value)">
                    <option value="saleable" <?= $ret['condition_type'] === 'saleable' ? 'selected' : '' ?>>Saleable (Warehouse Restock)</option>
                    <option value="damaged" <?= $ret['condition_type'] === 'damaged' ? 'selected' : '' ?>>Damaged / Leaked</option>
                    <option value="expired" <?= $ret['condition_type'] === 'expired' ? 'selected' : '' ?>>Expired / Spoiled</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label text-muted small mb-1 fw-bold">Loose Scheme</label>
                <div class="form-check form-switch mt-1">
                    <input class="form-check-input" type="checkbox" name="free_loose_pieces" id="freeLoosePieces" value="1" <?= !empty($ret['free_loose_pieces']) ? 'checked' : '' ?> onchange="recalculateAllRows()">
                    <label class="form-check-label small" for="freeLoosePieces">Free Loose Pcs</label>
                </div>
            </div>
            <div class="col-md-8">
                <label class="form-label text-muted small mb-1 fw-bold">Return Reason / Notes</label>
                <input type="text" name="reason" class="form-control form-control-sm" value="<?= htmlspecialchars($ret['reason'] ?? '') ?>" placeholder="e.g. Route return, Customer rejected excess, damaged packaging">
            </div>
            <div class="col-md-4">
                <label class="form-label text-muted small mb-1 fw-bold">Linked Bill / Load Sheet</label>
                <div class="form-control form-control-sm bg-light text-muted">
                    <?php if (!empty($ret['invoice_number'])): ?>
                        <span class="text-dark fw-bold">#<?= htmlspecialchars($ret['invoice_number']) ?></span> (<?= htmlspecialchars($ret['invoice_date'] ?? '') ?>)
                        <?php if (!empty($ret['load_number'])): ?>
                            &bull; LS: <?= htmlspecialchars($ret['load_number']) ?>
                        <?php endif; ?>
                    <?php else: ?>
                        <span class="text-muted">Loose Market Return (No specific bill)</span>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Bill Discount Banner (If bill had discount) -->
    <?php if ($invoiceDiscountInfo['has_discount']): ?>
        <div class="alert alert-info py-2 px-3 mb-3 border-info-subtle d-flex flex-wrap align-items-center justify-content-between gap-2 shadow-sm">
            <div class="d-flex align-items-center gap-2">
                <i class="bi bi-info-circle-fill fs-5 text-info"></i>
                <div>
                    <span class="fw-bold">Original Bill Discount Detected:</span>
                    <span>This bill had <strong><?= number_format($invoiceDiscountInfo['effective_pct'], 2) ?>%</strong> discount (Subtotal: Rs. <?= number_format($invoiceDiscountInfo['extra_discount'], 2) ?>).</span>
                </div>
            </div>
            <div class="d-flex gap-2">
                <button type="button" class="btn btn-xs btn-primary shadow-sm" onclick="applyBillDiscount(<?= $invoiceDiscountInfo['effective_pct'] ?>)">
                    <i class="bi bi-percent me-1"></i> Apply Bill Discount (<?= number_format($invoiceDiscountInfo['effective_pct'], 2) ?>%)
                </button>
                <button type="button" class="btn btn-xs btn-outline-secondary" onclick="resetToGrossRates()">
                    <i class="bi bi-arrow-counterclockwise me-1"></i> Reset to Gross Rates
                </button>
            </div>
        </div>
    <?php endif; ?>

    <!-- Return Items Table Card -->
    <div class="card-dms mb-3 shadow-sm">
        <div class="card-dms-header d-flex justify-content-between align-items-center py-2 px-3" style="background-color: #1e293b; color: #fff;">
            <span class="fw-bold fs-6"><i class="bi bi-box-arrow-in-left me-2"></i>Return Items</span>
            <span class="small text-muted">Edit return cartons, packs, pieces, return rates, or discounts</span>
        </div>
        <div class="table-responsive">
            <table class="table table-sm table-bordered align-middle mb-0" id="returnItemsTable">
                <thead class="table-light text-center small">
                    <tr>
                        <th style="width: 40px;">#</th>
                        <th class="text-start" style="min-width: 200px;">Product Description</th>
                        <?php if (!empty($ret['invoice_id'])): ?>
                            <th style="width: 90px;">Billed Qty</th>
                            <th style="width: 90px;">Prev. Ret</th>
                        <?php endif; ?>
                        <th style="width: 100px;">Return Ctns</th>
                        <th style="width: 100px;">Return Packs</th>
                        <th style="width: 100px;">Return Pcs</th>
                        <th style="width: 110px;">Return Rate</th>
                        <th style="width: 100px;">Disc (Rs.)</th>
                        <th style="width: 130px;">Condition</th>
                        <th class="text-end" style="width: 120px;">Credit Total</th>
                        <?php if (empty($ret['invoice_id'])): ?>
                            <th style="width: 50px;">Action</th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody id="returnTableBody">
                    <?php if (!empty($ret['invoice_id'])): ?>
                        <?php foreach ($invoiceItems as $idx => $it): ?>
                            <tr id="row_<?= $idx ?>" class="<?= ($it['current_carton'] > 0 || $it['current_pack'] > 0 || $it['current_pcs'] > 0) ? 'table-warning-subtle' : '' ?>">
                                <td class="text-center text-muted small"><?= $idx + 1 ?></td>
                                <td>
                                    <input type="hidden" name="item_product_id[]" value="<?= $it['product_id'] ?>">
                                    <input type="hidden" name="item_unit[]" id="unit_<?= $idx ?>" value="<?= htmlspecialchars($it['unit_code']) ?>">
                                    <input type="hidden" id="gross_rate_<?= $idx ?>" value="<?= $it['gross_rate'] ?>">
                                    <input type="hidden" id="eff_rate_<?= $idx ?>" value="<?= $it['effective_rate'] ?>">
                                    <input type="hidden" id="eff_disc_<?= $idx ?>" value="<?= $it['effective_disc_pct'] ?>">
                                    <input type="hidden" id="packs_per_ctn_<?= $idx ?>" value="<?= $it['packs_per_ctn'] ?>">
                                    <input type="hidden" id="pcs_per_pack_<?= $idx ?>" value="<?= $it['pcs_per_pack'] ?>">
                                    <input type="hidden" id="pcs_per_ctn_<?= $idx ?>" value="<?= $it['pcs_per_ctn'] ?>">
                                    <div class="fw-bold text-dark"><?= htmlspecialchars($it['product_name']) ?></div>
                                    <small class="text-muted"><?= htmlspecialchars($it['product_code']) ?> &bull; Packing: <?= (int)$it['packs_per_ctn'] ?>&times;<?= (int)$it['pcs_per_pack'] ?></small>
                                </td>
                                <td class="text-center">
                                    <span class="badge bg-light text-dark border"><?= (float)$it['billed_ctn'] ?> Ctn</span>
                                </td>
                                <td class="text-center">
                                    <span class="badge bg-light text-secondary border"><?= (float)$it['prev_ret_ctn'] ?> Ctn</span>
                                </td>
                                <td>
                                    <input type="number" step="any" min="0" name="item_carton_qty[]" id="carton_<?= $idx ?>" class="form-control form-control-sm text-center fw-bold" value="<?= $it['current_carton'] ?>" oninput="recalcRow(<?= $idx ?>)">
                                </td>
                                <td>
                                    <input type="number" step="any" min="0" name="item_pack_qty[]" id="pack_<?= $idx ?>" class="form-control form-control-sm text-center" value="<?= $it['current_pack'] ?>" oninput="recalcRow(<?= $idx ?>)">
                                </td>
                                <td>
                                    <input type="number" step="any" min="0" name="item_pcs_qty[]" id="pcs_<?= $idx ?>" class="form-control form-control-sm text-center" value="<?= $it['current_pcs'] ?>" oninput="recalcRow(<?= $idx ?>)">
                                </td>
                                <td>
                                    <input type="number" step="any" min="0" name="item_rate[]" id="rate_<?= $idx ?>" class="form-control form-control-sm text-end fw-bold" value="<?= $it['current_rate'] ?>" oninput="recalcRow(<?= $idx ?>)">
                                </td>
                                <td>
                                    <div class="input-group input-group-sm">
                                        <span class="input-group-text px-1" style="font-size:10px;">Rs</span>
                                        <input type="number" step="0.01" min="0" name="item_discount_amount[]" id="disc_<?= $idx ?>" class="form-control form-control-sm text-end" value="<?= number_format((float)$it['current_disc_amt'], 2, '.', '') ?>" oninput="recalcRow(<?= $idx ?>)">
                                    </div>
                                </td>
                                <td>
                                    <select name="item_condition[]" id="cond_<?= $idx ?>" class="form-select form-select-sm">
                                        <option value="saleable" <?= $it['current_condition'] === 'saleable' ? 'selected' : '' ?>>Saleable</option>
                                        <option value="damaged" <?= $it['current_condition'] === 'damaged' ? 'selected' : '' ?>>Damaged</option>
                                        <option value="expired" <?= $it['current_condition'] === 'expired' ? 'selected' : '' ?>>Expired</option>
                                    </select>
                                </td>
                                <td class="text-end fw-bold text-dark pe-3">
                                    <span id="line_total_<?= $idx ?>"><?= number_format($it['current_amount'], 2) ?></span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <!-- General / Loose Market Return Items -->
                        <?php foreach ($existingItems as $idx => $ei): ?>
                            <tr id="row_<?= $idx ?>">
                                <td class="text-center text-muted small"><?= $idx + 1 ?></td>
                                <td>
                                    <input type="hidden" name="item_product_id[]" value="<?= $ei['product_id'] ?>">
                                    <input type="hidden" name="item_unit[]" id="unit_<?= $idx ?>" value="<?= htmlspecialchars($ei['unit_code']) ?>">
                                    <input type="hidden" id="gross_rate_<?= $idx ?>" value="<?= $ei['carton_rate'] ?>">
                                    <input type="hidden" id="packs_per_ctn_<?= $idx ?>" value="<?= $ei['packs_per_ctn'] ?>">
                                    <input type="hidden" id="pcs_per_pack_<?= $idx ?>" value="<?= $ei['pcs_per_pack'] ?>">
                                    <input type="hidden" id="pcs_per_ctn_<?= $idx ?>" value="<?= ($ei['packs_per_ctn'] * $ei['pcs_per_pack']) ?>">
                                    <div class="fw-bold text-dark"><?= htmlspecialchars($ei['product_name']) ?></div>
                                    <small class="text-muted"><?= htmlspecialchars($ei['product_code']) ?></small>
                                </td>
                                <td>
                                    <input type="number" step="any" min="0" name="item_carton_qty[]" id="carton_<?= $idx ?>" class="form-control form-control-sm text-center fw-bold" value="<?= (float)$ei['carton_qty'] ?>" oninput="recalcRow(<?= $idx ?>)">
                                </td>
                                <td>
                                    <input type="number" step="any" min="0" name="item_pack_qty[]" id="pack_<?= $idx ?>" class="form-control form-control-sm text-center" value="<?= (float)$ei['pack_qty'] ?>" oninput="recalcRow(<?= $idx ?>)">
                                </td>
                                <td>
                                    <input type="number" step="any" min="0" name="item_pcs_qty[]" id="pcs_<?= $idx ?>" class="form-control form-control-sm text-center" value="<?= (float)$ei['pcs_qty'] ?>" oninput="recalcRow(<?= $idx ?>)">
                                </td>
                                <td>
                                    <input type="number" step="any" min="0" name="item_rate[]" id="rate_<?= $idx ?>" class="form-control form-control-sm text-end fw-bold" value="<?= (float)$ei['rate'] ?>" oninput="recalcRow(<?= $idx ?>)">
                                </td>
                                <?php
                                    $eiDiscAmt = isset($ei['discount_amount']) && (float)$ei['discount_amount'] > 0
                                        ? (float)$ei['discount_amount']
                                        : ((float)($ei['discount_percent'] ?? 0) > 0 ? round(((float)$ei['quantity'] * (float)$ei['rate']) * ((float)$ei['discount_percent'] / 100.0), 2) : 0.0);
                                ?>
                                <td>
                                    <div class="input-group input-group-sm">
                                        <span class="input-group-text px-1" style="font-size:10px;">Rs</span>
                                        <input type="number" step="0.01" min="0" name="item_discount_amount[]" id="disc_<?= $idx ?>" class="form-control form-control-sm text-end" value="<?= number_format($eiDiscAmt, 2, '.', '') ?>" oninput="recalcRow(<?= $idx ?>)">
                                    </div>
                                </td>
                                <td>
                                    <select name="item_condition[]" id="cond_<?= $idx ?>" class="form-select form-select-sm">
                                        <option value="saleable" <?= $ei['condition_type'] === 'saleable' ? 'selected' : '' ?>>Saleable</option>
                                        <option value="damaged" <?= $ei['condition_type'] === 'damaged' ? 'selected' : '' ?>>Damaged</option>
                                        <option value="expired" <?= $ei['condition_type'] === 'expired' ? 'selected' : '' ?>>Expired</option>
                                    </select>
                                </td>
                                <td class="text-end fw-bold text-dark pe-3">
                                    <span id="line_total_<?= $idx ?>"><?= number_format((float)$ei['amount'], 2) ?></span>
                                </td>
                                <td class="text-center">
                                    <button type="button" class="btn btn-xs btn-outline-danger" onclick="removeRow(<?= $idx ?>)">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Summary Footer Card -->
    <div class="card-dms p-3 mb-4 shadow-sm" style="background: #f8fafc;">
        <div class="row align-items-center">
            <div class="col-md-3">
                <span class="text-muted small d-block">Total Return Quantities:</span>
                <span class="fw-bold fs-6 text-dark" id="summaryTotalQty">0 Ctns, 0 Packs, 0 Pcs</span>
            </div>
            <div class="col-md-3">
                <span class="text-muted small d-block">Customer Current Balance:</span>
                <span class="fw-bold fs-6 text-primary"><?= format_currency((float)$ret['customer_current_balance']) ?></span>
                <small class="d-block text-muted" id="expectedBalText">Expected: <?= format_currency((float)$ret['customer_current_balance']) ?></small>
            </div>
            <div class="col-md-3 text-end">
                <span class="text-muted small d-block">Total Return Credit Amount:</span>
                <span class="fs-4 fw-bold text-success" id="summaryTotalAmount"><?= format_currency((float)$ret['total_amount']) ?></span>
            </div>
            <div class="col-md-3 text-end">
                <button type="submit" class="btn btn-primary px-4 py-2 fw-bold shadow-sm">
                    <i class="bi bi-check2-circle me-1"></i> Save Changes &amp; Update Stock
                </button>
            </div>
        </div>
    </div>
</form>

<script>
const rowCount = <?= !empty($ret['invoice_id']) ? count($invoiceItems) : count($existingItems) ?>;
const initialCustBalance = <?= (float)$ret['customer_current_balance'] ?>;
const oldReturnTotal = <?= (float)$ret['total_amount'] ?>;

function calcRowNetAmount(idx) {
    const ctn  = parseFloat(document.getElementById('carton_' + idx)?.value) || 0;
    const pack = parseFloat(document.getElementById('pack_' + idx)?.value) || 0;
    const pcs  = parseFloat(document.getElementById('pcs_' + idx)?.value) || 0;
    const rate = parseFloat(document.getElementById('rate_' + idx)?.value) || 0;
    const disc = parseFloat(document.getElementById('disc_' + idx)?.value) || 0;

    const pPerC = parseFloat(document.getElementById('packs_per_ctn_' + idx)?.value) || 1;
    const pcPerP = parseFloat(document.getElementById('pcs_per_pack_' + idx)?.value) || 1;
    const pcsPerCtn = (pPerC * pcPerP) > 0 ? (pPerC * pcPerP) : 1;

    const isFreeLoose = document.getElementById('freeLoosePieces')?.checked;
    const billablePcs = isFreeLoose ? 0 : pcs;
    const unitCode = (document.getElementById('unit_' + idx)?.value || 'ctn').toLowerCase();

    let billableUnits = 0;
    if (unitCode === 'pcs') {
        billableUnits = (ctn * pcsPerCtn) + (pack * pcPerP) + billablePcs;
    } else if (unitCode === 'pack' || unitCode === 'pck') {
        billableUnits = (ctn * pPerC) + pack + (pcPerP > 0 ? (billablePcs / pcPerP) : 0);
    } else {
        billableUnits = ctn + (pack / pPerC) + (billablePcs / pcsPerCtn);
    }

    const gross = billableUnits * rate;
    const discountAmt = Math.min(gross, Math.max(0, disc));
    const net = Math.max(0, Math.round((gross - discountAmt) * 100) / 100);
    return { ctn, pack, pcs, net };
}

function recalcRow(idx) {
    const ctnInput  = document.getElementById('carton_' + idx);
    const rateInput = document.getElementById('rate_' + idx);
    const lineTotalSpan = document.getElementById('line_total_' + idx);
    const rowElem = document.getElementById('row_' + idx);

    if (!ctnInput || !rateInput) return;

    const { ctn, pack, pcs, net } = calcRowNetAmount(idx);

    if (lineTotalSpan) {
        lineTotalSpan.innerText = net.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    }

    if (rowElem) {
        if (ctn > 0 || pack > 0 || pcs > 0) {
            rowElem.classList.add('table-warning-subtle');
        } else {
            rowElem.classList.remove('table-warning-subtle');
        }
    }

    recalcAllSummary();
}

function recalcAllSummary() {
    let totCtns = 0;
    let totPacks = 0;
    let totPcs = 0;
    let grandTotal = 0;

    for (let i = 0; i < rowCount; i++) {
        const ctnInput  = document.getElementById('carton_' + i);
        if (!ctnInput) continue;

        const { ctn, pack, pcs, net } = calcRowNetAmount(i);
        totCtns += ctn;
        totPacks += pack;
        totPcs += pcs;
        grandTotal += net;
    }

    const summaryQtySpan = document.getElementById('summaryTotalQty');
    if (summaryQtySpan) {
        summaryQtySpan.innerText = `${totCtns} Ctns, ${totPacks} Packs, ${totPcs} Pcs`;
    }

    const summaryAmtSpan = document.getElementById('summaryTotalAmount');
    if (summaryAmtSpan) {
        summaryAmtSpan.innerText = 'Rs. ' + grandTotal.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    }

    // Expected customer balance calculation:
    // Old return was subtracted from balance. Since we are editing, reversing old return adds oldTotal, subtracting new return subtracts grandTotal.
    const expectedBal = initialCustBalance + oldReturnTotal - grandTotal;
    const expectedBalSpan = document.getElementById('expectedBalText');
    if (expectedBalSpan) {
        expectedBalSpan.innerText = 'Expected: Rs. ' + expectedBal.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    }
}

function applyBillDiscount(discPct) {
    for (let i = 0; i < rowCount; i++) {
        const rateInput = document.getElementById('rate_' + i);
        const grossRate = parseFloat(document.getElementById('gross_rate_' + i)?.value) || 0;
        if (rateInput && grossRate > 0) {
            rateInput.value = grossRate;
            const ctn  = parseFloat(document.getElementById('carton_' + i)?.value) || 0;
            const pack = parseFloat(document.getElementById('pack_' + i)?.value) || 0;
            const pcs  = parseFloat(document.getElementById('pcs_' + i)?.value) || 0;
            const pPerC = parseFloat(document.getElementById('packs_per_ctn_' + i)?.value) || 1;
            const pcPerP = parseFloat(document.getElementById('pcs_per_pack_' + i)?.value) || 1;
            const pcsPerCtn = (pPerC * pcPerP) > 0 ? (pPerC * pcPerP) : 1;
            const unitCode = (document.getElementById('unit_' + i)?.value || 'ctn').toLowerCase();
            let billableUnits = ctn + (pack / pPerC) + (pcs / pcsPerCtn);
            if (unitCode === 'pcs') billableUnits = (ctn * pcsPerCtn) + (pack * pcPerP) + pcs;
            else if (unitCode === 'pack' || unitCode === 'pck') billableUnits = (ctn * pPerC) + pack + (pcPerP > 0 ? (pcs / pcPerP) : 0);
            const rowDiscAmt = Math.round((billableUnits * grossRate * (discPct / 100.0)) * 100) / 100;
            const discInput = document.getElementById('disc_' + i);
            if (discInput) discInput.value = rowDiscAmt.toFixed(2);
            recalcRow(i);
        }
    }
}

function resetToGrossRates() {
    for (let i = 0; i < rowCount; i++) {
        const rateInput = document.getElementById('rate_' + i);
        const grossRate = parseFloat(document.getElementById('gross_rate_' + i)?.value) || 0;
        if (rateInput && grossRate > 0) {
            rateInput.value = grossRate;
            const discInput = document.getElementById('disc_' + i);
            if (discInput) discInput.value = '0.00';
            recalcRow(i);
        }
    }
}

function onDefaultConditionChange(cond) {
    for (let i = 0; i < rowCount; i++) {
        const condSel = document.getElementById('cond_' + i);
        if (condSel) {
            condSel.value = cond;
        }
    }
}

function recalculateAllRows() {
    for (let i = 0; i < rowCount; i++) {
        recalcRow(i);
    }
}

function removeRow(idx) {
    const row = document.getElementById('row_' + idx);
    if (row) {
        row.remove();
        recalcAllSummary();
    }
}

// Initial calculation on page load
document.addEventListener('DOMContentLoaded', function() {
    recalcAllSummary();
});
</script>

<?php
require_once INCLUDES_PATH . '/footer.php';
