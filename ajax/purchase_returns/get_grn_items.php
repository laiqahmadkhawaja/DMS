<?php
/**
 * DMS - Distribution Management System
 * AJAX: Fetch Detailed GRN Line Items & Live Stock Balances for GRN-Wise Vendor Return
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/response.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';
require_once INCLUDES_PATH . '/inventory_functions.php';

header('Content-Type: application/json; charset=utf-8');

if (!is_logged_in()) {
    json_error('Unauthenticated', [], 401);
}
if (!has_any_permission(['purchase_returns_view', 'purchase_returns_create', 'purchase_returns_edit'])) {
    json_error('Permission denied.', [], 403);
}

$grnId     = isset($_GET['grn_id']) ? (int)$_GET['grn_id'] : 0;
$grnNumber = isset($_GET['grn_number']) ? trim((string)$_GET['grn_number']) : '';

if ($grnId <= 0 && $grnNumber === '') {
    json_error('Valid GRN ID or GRN Number is required.', [], 400);
}

try {
    $where = ["gr.status = 'posted'"];
    $params = [];
    if ($grnId > 0) {
        $where[] = "gr.id = ?";
        $params[] = $grnId;
    } else {
        $where[] = "gr.grn_number = ?";
        $params[] = $grnNumber;
    }

    $grn = db_fetch_one("
        SELECT
            gr.*,
            s.supplier_name,
            s.supplier_code,
            s.company_name,
            s.current_balance,
            s.phone as supplier_phone,
            s.address as supplier_address,
            w.warehouse_name,
            po.purchase_number
        FROM goods_receipts gr
        JOIN suppliers s ON gr.supplier_id = s.id
        LEFT JOIN warehouses w ON gr.warehouse_id = w.id
        LEFT JOIN purchase_orders po ON gr.purchase_order_id = po.id
        WHERE " . implode(' AND ', $where) . "
        LIMIT 1
    ", $params);

    if (!$grn) {
        json_error('Posted GRN not found.', [], 404);
    }

    $gid = (int)$grn['id'];
    $warehouseId = max(1, (int)($grn['warehouse_id'] ?? 1));

    // Previous processed returns against this GRN
    $prevReturns = db_fetch_all("
        SELECT
            pri.product_id,
            COALESCE(SUM(pri.carton_qty), 0) as returned_cartons,
            COALESCE(SUM(pri.pack_qty), 0) as returned_packs,
            COALESCE(SUM(pri.pcs_qty), 0) as returned_pcs,
            COALESCE(SUM(pri.amount), 0) as returned_amount
        FROM purchase_returns pr
        JOIN purchase_return_items pri ON pr.id = pri.purchase_return_id
        WHERE pr.grn_id = ? AND pr.status = 'processed'
        GROUP BY pri.product_id
    ", [$gid]);

    $prevReturnsMap = [];
    foreach ($prevReturns as $pr) {
        $prevReturnsMap[(int)$pr['product_id']] = [
            'returned_cartons' => (float)$pr['returned_cartons'],
            'returned_packs'   => (float)$pr['returned_packs'],
            'returned_pcs'     => (float)$pr['returned_pcs'],
            'returned_amount'  => (float)$pr['returned_amount'],
        ];
    }

    $returnTotalAmt = (float)db_fetch_val("
        SELECT COALESCE(SUM(total_amount), 0)
        FROM purchase_returns
        WHERE grn_id = ? AND status = 'processed'
    ", [$gid]);

    $items = db_fetch_all("
        SELECT
            gri.id as line_id,
            gri.product_id,
            gri.unit_id,
            p.product_code,
            p.product_name,
            p.carton_qty as packs_per_ctn,
            p.pack_qty as pcs_per_pack,
            p.purchase_rate,
            p.purchase_carton_rate,
            p.purchase_piece_rate,
            p.packing_description,
            u.symbol as unit_symbol,
            u.unit_code,
            gri.carton_qty,
            gri.pack_qty,
            gri.pcs_qty,
            gri.received_qty,
            gri.damaged_qty as grn_damaged_qty,
            gri.unit_rate,
            gri.line_total,
            COALESCE(sb.saleable_qty, 0) as saleable_qty,
            COALESCE(sb.damaged_qty, 0) as wh_damaged_qty,
            COALESCE(sb.expired_qty, 0) as wh_expired_qty
        FROM goods_receipt_items gri
        JOIN products p ON gri.product_id = p.id
        LEFT JOIN units u ON gri.unit_id = u.id
        LEFT JOIN stock_balances sb ON sb.product_id = gri.product_id AND sb.warehouse_id = ?
        WHERE gri.goods_receipt_id = ?
        ORDER BY gri.id ASC
    ", [$warehouseId, $gid]);

    $enrichedItems = [];
    foreach ($items as $it) {
        $pid = (int)$it['product_id'];
        $ratios = get_product_packaging_ratios($it['packs_per_ctn'] > 0 ? ['carton_qty' => $it['packs_per_ctn'], 'pack_qty' => $it['pcs_per_pack']] : $pid);
        $packsPerCtn = $ratios['packs_per_ctn'];
        $pcsPerPack  = $ratios['pcs_per_pack'];
        $pcsPerCtn   = $ratios['pcs_per_ctn'];

        $recvCartons = (float)$it['carton_qty'];
        $recvPacks   = (float)$it['pack_qty'];
        $recvPcs     = (float)$it['pcs_qty'];
        $unitRate    = (float)$it['unit_rate']; // GRN unit_rate is carton rate
        $lineTotal   = (float)$it['line_total'];

        $recvBasePieces = ($recvCartons * $pcsPerCtn) + ($recvPacks * $pcsPerPack) + $recvPcs;
        if ($recvBasePieces <= 0 && (float)$it['received_qty'] > 0) {
            $recvBasePieces = (float)$it['received_qty'] * $pcsPerCtn;
        }

        // GRN unit_rate is stored per carton in goods_receiving/create.php
        $cartonRate = $unitRate > 0 ? $unitRate : (float)($it['purchase_carton_rate'] > 0 ? $it['purchase_carton_rate'] : $it['purchase_rate']);
        $packRate   = $packsPerCtn > 0 ? round($cartonRate / $packsPerCtn, 4) : $cartonRate;
        $pieceRate  = $pcsPerCtn > 0 ? round($cartonRate / $pcsPerCtn, 4) : $cartonRate;

        $prev = $prevReturnsMap[$pid] ?? [
            'returned_cartons' => 0.0,
            'returned_packs'   => 0.0,
            'returned_pcs'     => 0.0,
            'returned_amount'  => 0.0,
        ];
        $returnedBasePieces = ($prev['returned_cartons'] * $pcsPerCtn) + ($prev['returned_packs'] * $pcsPerPack) + $prev['returned_pcs'];
        $remBasePieces = max(0, $recvBasePieces - $returnedBasePieces);
        $remCartons    = $pcsPerCtn > 0 ? round($remBasePieces / $pcsPerCtn, 2) : $remBasePieces;

        $enrichedItems[] = [
            'line_id'               => (int)$it['line_id'],
            'product_id'            => $pid,
            'product_code'          => $it['product_code'],
            'product_name'          => $it['product_name'],
            'packs_per_ctn'         => $packsPerCtn,
            'pcs_per_pack'          => $pcsPerPack,
            'pcs_per_ctn'           => $pcsPerCtn,
            'packing_desc'          => $it['packing_description'] ?: "{$packsPerCtn}x{$pcsPerPack}",
            'recv_carton_qty'       => $recvCartons,
            'recv_pack_qty'         => $recvPacks,
            'recv_pcs_qty'          => $recvPcs,
            'recv_base_pieces'      => $recvBasePieces,
            'grn_damaged_qty'       => (float)$it['grn_damaged_qty'],
            'carton_rate'           => $cartonRate,
            'pack_rate'             => $packRate,
            'piece_rate'            => $pieceRate,
            'line_total'            => $lineTotal,
            'returned_cartons'      => $prev['returned_cartons'],
            'returned_packs'        => $prev['returned_packs'],
            'returned_pcs'          => $prev['returned_pcs'],
            'returned_amount'       => $prev['returned_amount'],
            'remaining_cartons'     => $remCartons,
            'remaining_base_pieces' => $remBasePieces,
            'saleable_qty'          => (float)$it['saleable_qty'],
            'damaged_qty'           => (float)$it['wh_damaged_qty'],
            'expired_qty'           => (float)$it['wh_expired_qty'],
            'is_fully_returned'     => ($remBasePieces <= 0)
        ];
    }

    $grn['returned_total_amount'] = round($returnTotalAmt, 2);

    json_success('GRN items loaded successfully', [
        'grn'   => $grn,
        'items' => $enrichedItems
    ]);
} catch (Exception $e) {
    error_log("Error in get_grn_items AJAX: " . $e->getMessage());
    json_error("Database error occurred while fetching GRN items: " . $e->getMessage());
}
