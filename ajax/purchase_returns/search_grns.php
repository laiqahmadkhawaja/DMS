<?php
/**
 * DMS - Distribution Management System
 * AJAX: Search Posted Goods Receipts (GRNs) for Vendor Returns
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
if (!has_any_permission(['purchase_returns_view', 'purchase_returns_create', 'purchase_returns_edit'])) {
    json_error('Permission denied.', [], 403);
}

$q = isset($_GET['q']) ? trim((string)$_GET['q']) : '';
$supplierId = isset($_GET['supplier_id']) ? (int)$_GET['supplier_id'] : 0;

try {
    $where = ["gr.status = 'posted'"];
    $params = [];

    if ($supplierId > 0) {
        $where[] = "gr.supplier_id = ?";
        $params[] = $supplierId;
    }

    if ($q !== '') {
        $where[] = "(gr.grn_number LIKE ? OR s.supplier_name LIKE ? OR s.supplier_code LIKE ? OR COALESCE(gr.supplier_bill_no, '') LIKE ? OR COALESCE(po.purchase_number, '') LIKE ?)";
        $term = "%{$q}%";
        array_push($params, $term, $term, $term, $term, $term);
    }

    $whereSql = implode(' AND ', $where);

    $grns = db_fetch_all("
        SELECT
            gr.id,
            gr.grn_number,
            gr.grn_date,
            gr.supplier_id,
            gr.supplier_bill_no,
            gr.warehouse_id,
            gr.total_amount,
            gr.purchase_order_id,
            s.supplier_name,
            s.supplier_code,
            s.current_balance,
            w.warehouse_name,
            po.purchase_number
        FROM goods_receipts gr
        JOIN suppliers s ON gr.supplier_id = s.id
        LEFT JOIN warehouses w ON gr.warehouse_id = w.id
        LEFT JOIN purchase_orders po ON gr.purchase_order_id = po.id
        WHERE {$whereSql}
        ORDER BY gr.grn_date DESC, gr.id DESC
        LIMIT 30
    ", $params);

    json_success('GRNs found', $grns);
} catch (Exception $e) {
    error_log("Error in search_grns AJAX: " . $e->getMessage());
    json_error("Database error while searching GRNs.");
}
