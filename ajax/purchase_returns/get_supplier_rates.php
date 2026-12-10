<?php
/**
 * DMS - Distribution Management System
 * AJAX: Fetch Supplier Account Info, Recent GRNs & Latest Purchased Rates for Vendor Returns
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

$supplierId = isset($_GET['supplier_id']) ? (int)$_GET['supplier_id'] : 0;
if ($supplierId <= 0) {
    json_error('Valid supplier ID is required.', [], 400);
}

try {
    $supplier = db_fetch_one("
        SELECT id, supplier_code, supplier_name, company_name, phone, address, city, current_balance
        FROM suppliers
        WHERE id = ? AND is_deleted = 0
    ", [$supplierId]);

    if (!$supplier) {
        json_error('Supplier not found.', [], 404);
    }

    $recentGrns = db_fetch_all("
        SELECT id, grn_number, grn_date, supplier_bill_no, total_amount, warehouse_id
        FROM goods_receipts
        WHERE supplier_id = ? AND status = 'posted'
        ORDER BY grn_date DESC, id DESC
        LIMIT 25
    ", [$supplierId]);

    // Latest purchased carton rate per product from GRNs first
    $grnRates = db_fetch_all("
        SELECT
            gri.product_id,
            gri.unit_rate,
            gr.id as grn_id,
            gr.grn_number,
            gr.grn_date,
            p.carton_qty,
            p.pack_qty
        FROM goods_receipt_items gri
        JOIN goods_receipts gr ON gr.id = gri.goods_receipt_id
        JOIN products p ON p.id = gri.product_id
        WHERE gr.supplier_id = ? AND gr.status = 'posted'
        ORDER BY gr.grn_date DESC, gr.id DESC, gri.id DESC
    ", [$supplierId]);

    $latestRates = [];
    foreach ($grnRates as $r) {
        $pid = (int)$r['product_id'];
        if (isset($latestRates[$pid])) {
            continue;
        }
        $ratios = get_product_packaging_ratios($pid);
        $cartonRate = (float)$r['unit_rate'];
        $packRate   = $ratios['packs_per_ctn'] > 0 ? round($cartonRate / $ratios['packs_per_ctn'], 4) : $cartonRate;
        $pieceRate  = $ratios['pcs_per_ctn'] > 0 ? round($cartonRate / $ratios['pcs_per_ctn'], 4) : $cartonRate;

        $latestRates[$pid] = [
            'rate'        => $cartonRate,
            'carton_rate' => $cartonRate,
            'pack_rate'   => $packRate,
            'piece_rate'  => $pieceRate,
            'unit'        => 'ctn',
            'source'      => 'GRN ' . $r['grn_number'],
            'doc_date'    => $r['grn_date']
        ];
    }

    // Fallback to PO rates if any product was ordered from supplier without a GRN rate
    $poRates = db_fetch_all("
        SELECT
            poi.product_id,
            poi.rate,
            poi.unit_id,
            u.unit_code,
            po.purchase_number,
            po.order_date
        FROM purchase_order_items poi
        JOIN purchase_orders po ON po.id = poi.purchase_order_id
        LEFT JOIN units u ON u.id = poi.unit_id
        WHERE po.supplier_id = ? AND po.status != 'cancelled'
        ORDER BY po.order_date DESC, po.id DESC, poi.id DESC
    ", [$supplierId]);

    foreach ($poRates as $r) {
        $pid = (int)$r['product_id'];
        if (isset($latestRates[$pid])) {
            continue;
        }
        $ratios = get_product_packaging_ratios($pid);
        $rawRate = (float)$r['rate'];
        $uCode = strtolower(trim((string)($r['unit_code'] ?? 'ctn')));
        if ($uCode === 'pcs' || (int)$r['unit_id'] === 4) {
            $pieceRate  = $rawRate;
            $packRate   = round($rawRate * $ratios['pcs_per_pack'], 4);
            $cartonRate = round($rawRate * $ratios['pcs_per_ctn'], 4);
        } elseif ($uCode === 'pck' || $uCode === 'pack' || (int)$r['unit_id'] === 3) {
            $packRate   = $rawRate;
            $cartonRate = round($rawRate * $ratios['packs_per_ctn'], 4);
            $pieceRate  = $ratios['pcs_per_pack'] > 0 ? round($rawRate / $ratios['pcs_per_pack'], 4) : $rawRate;
        } else {
            $cartonRate = $rawRate;
            $packRate   = $ratios['packs_per_ctn'] > 0 ? round($rawRate / $ratios['packs_per_ctn'], 4) : $rawRate;
            $pieceRate  = $ratios['pcs_per_ctn'] > 0 ? round($rawRate / $ratios['pcs_per_ctn'], 4) : $rawRate;
        }

        $latestRates[$pid] = [
            'rate'        => $cartonRate,
            'carton_rate' => $cartonRate,
            'pack_rate'   => $packRate,
            'piece_rate'  => $pieceRate,
            'unit'        => 'ctn',
            'source'      => 'PO ' . $r['purchase_number'],
            'doc_date'    => $r['order_date']
        ];
    }

    json_success('Supplier rates loaded', [
        'supplier'     => $supplier,
        'recent_grns'  => $recentGrns,
        'latest_rates' => $latestRates
    ]);
} catch (Exception $e) {
    error_log("Error in get_supplier_rates AJAX: " . $e->getMessage());
    json_error("Database error while fetching supplier rates.");
}
