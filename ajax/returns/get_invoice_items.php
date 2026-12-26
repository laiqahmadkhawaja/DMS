<?php
/**
 * DMS - Distribution Management System
 * AJAX: Fetch Detailed Invoice Line Items for Direct Bill-Wise Return
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/response.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';

header('Content-Type: application/json; charset=utf-8');

if (!is_logged_in()) {
    json_error('Unauthenticated', [], 401);
}

$invoiceId = isset($_GET['invoice_id']) ? (int)$_GET['invoice_id'] : 0;
$invoiceNumber = isset($_GET['invoice_number']) ? trim((string)$_GET['invoice_number']) : '';

if ($invoiceId <= 0 && empty($invoiceNumber)) {
    json_error('Valid invoice ID or Invoice Number is required.', [], 400);
}

try {
    $where = ["inv.status != 'cancelled'"];
    $params = [];
    if ($invoiceId > 0) {
        $where[] = "inv.id = ?";
        $params[] = $invoiceId;
    } else {
        $where[] = "inv.invoice_number = ?";
        $params[] = $invoiceNumber;
    }

    $whereSql = implode(' AND ', $where);

    $invoice = db_fetch_one("
        SELECT 
            inv.id, 
            inv.invoice_number, 
            inv.invoice_date, 
            inv.customer_id, 
            inv.load_sheet_id,
            inv.order_id,
            inv.booker_id,
            inv.salesman_id,
            inv.gross_amount,
            inv.discount_mode,
            inv.item_discount_amount,
            inv.extra_discount_amount,
            inv.subtotal_discount_percent,
            inv.net_amount, 
            inv.paid_amount,
            inv.credit_amount,
            inv.return_amount,
            inv.status,
            c.shop_name,
            c.customer_code,
            c.current_balance,
            c.phone as customer_phone,
            c.address as customer_address,
            a.area_name,
            b.booker_name,
            sm.salesman_name,
            ls.load_number,
            ls.load_date,
            o.order_number
        FROM sales_invoices inv
        JOIN customers c ON inv.customer_id = c.id
        LEFT JOIN areas a ON inv.area_id = a.id
        LEFT JOIN bookers b ON inv.booker_id = b.id
        LEFT JOIN salesmen sm ON inv.salesman_id = sm.id
        LEFT JOIN load_sheets ls ON inv.load_sheet_id = ls.id
        LEFT JOIN orders o ON inv.order_id = o.id
        WHERE {$whereSql}
    ", $params);

    if (!$invoice) {
        json_error('Invoice not found.', [], 404);
    }

    $invId = (int)$invoice['id'];

    // Fetch existing *settled* returns for this invoice to calculate previous returned quantities.
    // Pending settlement stubs (stock_settled = 0) must not block physical item check-in.
    $prevReturns = db_fetch_all("
        SELECT 
            sri.product_id,
            COALESCE(SUM(sri.carton_qty), 0) as returned_cartons,
            COALESCE(SUM(sri.pack_qty), 0) as returned_packs,
            COALESCE(SUM(sri.pcs_qty), 0) as returned_pcs,
            COALESCE(SUM(sri.quantity), 0) as returned_base_qty,
            COALESCE(SUM(sri.amount), 0) as returned_amount
        FROM sales_returns sr
        JOIN sales_return_items sri ON sr.id = sri.sales_return_id
        WHERE sr.invoice_id = ? AND sr.status != 'cancelled' AND COALESCE(sr.stock_settled, 1) = 1
        GROUP BY sri.product_id
    ", [$invId]);

    $returnSummary = db_fetch_one("
        SELECT
            COALESCE(SUM(CASE WHEN COALESCE(stock_settled, 1) = 1 THEN total_amount ELSE 0 END), 0) AS settled_return_amount,
            COALESCE(SUM(CASE WHEN stock_settled = 0 THEN total_amount ELSE 0 END), 0) AS pending_return_amount,
            MAX(CASE WHEN stock_settled = 0 THEN COALESCE(settlement_id, 0) ELSE 0 END) AS pending_settlement_id
        FROM sales_returns
        WHERE invoice_id = ? AND status != 'cancelled'
    ", [$invId]);

    $prevReturnsMap = [];
    foreach ($prevReturns as $pr) {
        $prevReturnsMap[(int)$pr['product_id']] = [
            'returned_cartons'  => (float)$pr['returned_cartons'],
            'returned_packs'    => (float)$pr['returned_packs'],
            'returned_pcs'      => (float)$pr['returned_pcs'],
            'returned_base_qty' => (float)$pr['returned_base_qty'],
            'returned_amount'   => (float)$pr['returned_amount'],
        ];
    }

    // Fetch invoice items
    $items = db_fetch_all("
        SELECT 
            sii.id as line_id,
            sii.product_id,
            sii.unit_id,
            p.product_code,
            p.product_name,
            p.carton_qty as packs_per_ctn,
            p.pack_qty as pcs_per_pack,
            p.carton_rate,
            p.piece_rate,
            p.packing_description,
            u.symbol as unit_symbol,
            u.unit_code,
            sii.carton_qty,
            sii.pack_qty,
            sii.pcs_qty,
            sii.quantity as total_cartons,
            sii.rate,
            sii.discount_percent,
            sii.discount_amount,
            sii.line_total
        FROM sales_invoice_items sii
        JOIN products p ON sii.product_id = p.id
        LEFT JOIN units u ON sii.unit_id = u.id
        WHERE sii.invoice_id = ?
        ORDER BY sii.id ASC
    ", [$invId]);

    // Calculate overall invoice discounts for proportional return rates
    $extraDisc = (float)($invoice['extra_discount_amount'] ?? 0);
    $itemDiscTotal = (float)($invoice['item_discount_amount'] ?? 0);
    $grossTotal = (float)($invoice['gross_amount'] ?? 0);
    $subtotalDiscPercent = (float)($invoice['subtotal_discount_percent'] ?? 0);
    $sumLineTotals = 0.0;
    foreach ($items as $tmpIt) {
        $sumLineTotals += (float)($tmpIt['line_total'] ?? 0);
    }
    if ($subtotalDiscPercent <= 0 && $sumLineTotals > 0 && $extraDisc > 0) {
        $subtotalDiscPercent = round(($extraDisc / $sumLineTotals) * 100, 2);
    } elseif ($subtotalDiscPercent <= 0 && $grossTotal > 0 && $extraDisc > 0) {
        $subtotalDiscPercent = round(($extraDisc / $grossTotal) * 100, 2);
    }
    $subtotalNetRatio = ($extraDisc > 0 && $sumLineTotals > 0)
        ? max(0.0, ($sumLineTotals - $extraDisc) / $sumLineTotals)
        : (($subtotalDiscPercent > 0) ? max(0.0, 1.0 - ($subtotalDiscPercent / 100.0)) : 1.0);
    $totalDiscAmount = $extraDisc + $itemDiscTotal;
    $overallDiscPercent = $grossTotal > 0 ? round(($totalDiscAmount / $grossTotal) * 100, 2) : 0.0;

    // Enhance items with packaging ratios and previous returns
    $enrichedItems = [];
    foreach ($items as $it) {
        $pid = (int)$it['product_id'];
        $packsPerCtn = (float)$it['packs_per_ctn'] > 0 ? (float)$it['packs_per_ctn'] : 1.0;
        $pcsPerPack  = (float)$it['pcs_per_pack'] > 0 ? (float)$it['pcs_per_pack'] : 1.0;
        $pcsPerCtn   = $packsPerCtn * $pcsPerPack;

        $billedCartons = (float)$it['carton_qty'];
        $billedPacks   = (float)$it['pack_qty'];
        $billedPcs     = (float)$it['pcs_qty'];
        $billedRate    = (float)$it['rate'];
        $discPct       = (float)$it['discount_percent'];
        $lineDiscAmt   = (float)($it['discount_amount'] ?? 0);
        $lineTotal     = (float)$it['line_total'];

        $prev = $prevReturnsMap[$pid] ?? [
            'returned_cartons'  => 0.0,
            'returned_packs'    => 0.0,
            'returned_pcs'      => 0.0,
            'returned_base_qty' => 0.0,
            'returned_amount'   => 0.0,
        ];

        // Total base pieces billed
        $billedBasePieces = ($billedCartons * $pcsPerCtn) + ($billedPacks * $pcsPerPack) + $billedPcs;
        if ($billedBasePieces <= 0 && (float)$it['total_cartons'] > 0) {
            $billedBasePieces = (float)$it['total_cartons'];
        }

        // Total base pieces previously returned
        $returnedBasePieces = ($prev['returned_cartons'] * $pcsPerCtn) + ($prev['returned_packs'] * $pcsPerPack) + $prev['returned_pcs'];
        if ($returnedBasePieces <= 0 && $prev['returned_base_qty'] > 0) {
            $returnedBasePieces = $prev['returned_base_qty'];
        }

        $remBasePieces = max(0, $billedBasePieces - $returnedBasePieces);

        // Determine billed unit code and proportional rates
        $unitCodeRaw = strtolower(trim((string)($it['unit_code'] ?? '')));
        $unitId = (int)$it['unit_id'];

        if ($billedCartons > 0) {
            $unitCode   = 'ctn';
            $cartonRate = $billedRate;
            $packRate   = $packsPerCtn > 0 ? ($billedRate / $packsPerCtn) : $billedRate;
            $pieceRate  = $pcsPerCtn > 0 ? ($billedRate / $pcsPerCtn) : $billedRate;
        } elseif ($billedPacks > 0) {
            $unitCode   = 'pack';
            $packRate   = $billedRate;
            $cartonRate = $billedRate * $packsPerCtn;
            $pieceRate  = $pcsPerPack > 0 ? ($billedRate / $pcsPerPack) : $billedRate;
        } elseif ($billedPcs > 0) {
            $unitCode   = 'pcs';
            $pieceRate  = $billedRate;
            $packRate   = $billedRate * $pcsPerPack;
            $cartonRate = $billedRate * $pcsPerCtn;
        } elseif ($unitId === 3 || $unitCodeRaw === 'pck' || $unitCodeRaw === 'pack') {
            $unitCode   = 'pack';
            $packRate   = $billedRate;
            $cartonRate = $billedRate * $packsPerCtn;
            $pieceRate  = $pcsPerPack > 0 ? ($billedRate / $pcsPerPack) : $billedRate;
        } elseif ($unitId === 4 || $unitCodeRaw === 'pcs') {
            $unitCode   = 'pcs';
            $pieceRate  = $billedRate;
            $packRate   = $billedRate * $pcsPerPack;
            $cartonRate = $billedRate * $pcsPerCtn;
        } else {
            $unitCode   = 'ctn';
            $cartonRate = $billedRate;
            $packRate   = $packsPerCtn > 0 ? ($billedRate / $packsPerCtn) : $billedRate;
            $pieceRate  = $pcsPerCtn > 0 ? ($billedRate / $pcsPerCtn) : $billedRate;
        }

        // Available remaining quantities per unit
        // 1. Direct remaining against what was billed
        $remCartons = max(0, $billedCartons - $prev['returned_cartons']);
        $remPacks   = max(0, $billedPacks - $prev['returned_packs']);
        $remPcs     = max(0, $billedPcs - $prev['returned_pcs']);

        // 2. If entire bill was in one unit, allow partial return in smaller units up to remaining base pieces
        if ($remCartons > 0 && $remPacks == 0 && $remPcs == 0) {
            $maxPossiblePacks  = floor($remBasePieces / $pcsPerPack);
            $maxPossiblePieces = $remBasePieces;
            $remPacks = $maxPossiblePacks;
            $remPcs   = $maxPossiblePieces;
        } elseif ($remPacks > 0 && $remCartons == 0 && $remPcs == 0) {
            $remPcs = $remBasePieces;
        }

        // Proportional discount and rate calculation in the item's billed unit
        $billedQtyInUnit = $pcsPerCtn > 0 ? ($billedBasePieces / $pcsPerCtn) : 0.0;
        if ($unitCode === 'pcs') {
            $billedQtyInUnit = $billedBasePieces;
        } elseif ($unitCode === 'pack') {
            $billedQtyInUnit = $pcsPerPack > 0 ? ($billedBasePieces / $pcsPerPack) : $billedBasePieces;
        }
        $lineGross = round($billedQtyInUnit * $billedRate, 4);
        $lineNetAfterItem = ($lineTotal > 0 || $lineGross <= 0)
            ? $lineTotal
            : max(0.0, $lineGross - ($lineDiscAmt > 0 ? $lineDiscAmt : (($lineGross * $discPct) / 100.0)));
        $effectiveLineNet = round($lineNetAfterItem * $subtotalNetRatio, 2);
        $effectiveLineDiscAmt = max(0.0, round($lineGross - $effectiveLineNet, 2));
        $effectiveUnitDiscAmt = $billedQtyInUnit > 0 ? ($effectiveLineDiscAmt / $billedQtyInUnit) : 0.0;
        $effectiveDiscPerPiece = $billedBasePieces > 0 ? ($effectiveLineDiscAmt / $billedBasePieces) : 0.0;
        $effectiveRate = $billedQtyInUnit > 0 ? round($effectiveLineNet / $billedQtyInUnit, 2) : $billedRate;
        $effectiveDiscPct = $lineGross > 0 ? round(($effectiveLineDiscAmt / $lineGross) * 100, 2) : 0.0;

        $enrichedItems[] = [
            'line_id'                           => (int)$it['line_id'],
            'product_id'                        => $pid,
            'product_code'                      => $it['product_code'],
            'product_name'                      => $it['product_name'],
            'unit_id'                           => $unitId,
            'unit_code'                         => $unitCode,
            'unit_symbol'                       => $it['unit_symbol'] ?: ($unitCode === 'pack' ? 'Pck' : ($unitCode === 'pcs' ? 'Pcs' : 'Ctn')),
            'packs_per_ctn'                     => $packsPerCtn,
            'pcs_per_pack'                      => $pcsPerPack,
            'pcs_per_ctn'                       => $pcsPerCtn,
            'packing_desc'                      => $it['packing_description'] ?: "{$packsPerCtn}x{$pcsPerPack}",
            'billed_carton_qty'                 => $billedCartons,
            'billed_pack_qty'                   => $billedPacks,
            'billed_pcs_qty'                    => $billedPcs,
            'billed_qty_in_unit'                => round($billedQtyInUnit, 4),
            'billed_base_pieces'                => round($billedBasePieces, 4),
            'rate'                              => $billedRate,
            'carton_rate'                       => $cartonRate,
            'pack_rate'                         => $packRate,
            'piece_rate'                        => $pieceRate,
            'discount_percent'                  => $discPct,
            'discount_amount'                   => round($lineDiscAmt, 2),
            'invoice_subtotal_discount_percent' => $subtotalDiscPercent,
            'invoice_extra_discount_amount'     => $extraDisc,
            'effective_discount_percent'        => $effectiveDiscPct,
            'effective_line_discount_amount'    => $effectiveLineDiscAmt,
            'effective_unit_discount_amount'    => round($effectiveUnitDiscAmt, 4),
            'effective_disc_per_piece'          => round($effectiveDiscPerPiece, 6),
            'effective_rate'                    => $effectiveRate,
            'line_total'                        => $lineTotal,
            'returned_cartons'                  => $prev['returned_cartons'],
            'returned_packs'                    => $prev['returned_packs'],
            'returned_pcs'                      => $prev['returned_pcs'],
            'returned_amount'                   => $prev['returned_amount'],
            'remaining_cartons'                 => $remCartons,
            'remaining_packs'                   => $remPacks,
            'remaining_pcs'                     => $remPcs,
            'remaining_base_pieces'             => $remBasePieces,
            'is_fully_returned'                 => ($remBasePieces <= 0)
        ];
    }

    $invoiceData = array_merge($invoice, [
        'subtotal_discount_percent' => $subtotalDiscPercent,
        'extra_discount_amount'     => $extraDisc,
        'item_discount_amount'      => $itemDiscTotal,
        'total_discount_amount'     => $totalDiscAmount,
        'overall_discount_percent'  => $overallDiscPercent,
        'settled_return_amount'     => round((float)($returnSummary['settled_return_amount'] ?? 0), 2),
        'pending_return_amount'     => round((float)($returnSummary['pending_return_amount'] ?? 0), 2),
        'pending_settlement_id'     => (int)($returnSummary['pending_settlement_id'] ?? 0)
    ]);

    json_success('Invoice items loaded successfully', [
        'invoice' => $invoiceData,
        'items'   => $enrichedItems
    ]);

} catch (Exception $e) {
    error_log("Error in get_invoice_items AJAX: " . $e->getMessage());
    json_error("Database error occurred while fetching invoice items: " . $e->getMessage());
}
