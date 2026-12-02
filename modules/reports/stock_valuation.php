<?php
/**
 * DMS - Distribution Management System
 * Stock & Inventory Valuation Report (Excel-Style Print & Native XLSX Export)
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';

require_login();
if (!has_permission('reports_daily') && !has_permission('inventory_view')) {
    set_flash_message('danger', 'Access denied. You do not possess permission to view Stock & Valuation Reports.');
    redirect(APP_URL . '/dashboard.php');
}

$pageTitle  = "Stock & Valuation Report";
$activeMenu = "rpt_stock_valuation";

// -----------------------------------------------------------------------------
// Filter Inputs
// -----------------------------------------------------------------------------
$warehouseId   = isset($_GET['warehouse_id']) ? (int)$_GET['warehouse_id'] : 0; // 0 = All Warehouses
$supplierId    = isset($_GET['supplier_id']) ? (int)$_GET['supplier_id'] : 0;
$categoryId    = isset($_GET['category_id']) ? (int)$_GET['category_id'] : 0;
$brandId       = isset($_GET['brand_id']) ? (int)$_GET['brand_id'] : 0;
$stockStatus   = clean_input($_GET['stock_status'] ?? 'all'); // all | in_stock | low_stock | out_of_stock | damaged
$groupBy       = clean_input($_GET['group_by'] ?? 'company'); // company | category | none
$sortBy        = clean_input($_GET['sort'] ?? 'name_asc');    // name_asc | code_asc | val_desc | qty_desc | qty_asc
$layoutMode    = clean_input($_GET['layout'] ?? 'full');      // full | compact | audit
$paperOrient   = clean_input($_GET['orient'] ?? 'auto');      // auto | landscape | portrait
$search        = clean_input($_GET['q'] ?? '');
$includeZero   = ($stockStatus !== 'in_stock');

if (!in_array($stockStatus, ['all', 'in_stock', 'low_stock', 'out_of_stock', 'damaged'], true)) {
    $stockStatus = 'all';
}
if (!in_array($groupBy, ['company', 'category', 'none'], true)) {
    $groupBy = 'company';
}
if (!in_array($sortBy, ['name_asc', 'code_asc', 'val_desc', 'qty_desc', 'qty_asc'], true)) {
    $sortBy = 'name_asc';
}
if (!in_array($layoutMode, ['full', 'compact', 'audit'], true)) {
    $layoutMode = 'full';
}
if (!in_array($paperOrient, ['auto', 'landscape', 'portrait'], true)) {
    $paperOrient = 'auto';
}
$effectiveOrient = ($paperOrient === 'auto')
    ? ($layoutMode === 'compact' ? 'portrait' : 'landscape')
    : $paperOrient;

// -----------------------------------------------------------------------------
// Reference Lookups for Dropdowns & Company Switcher
// -----------------------------------------------------------------------------
$warehouses = db_fetch_all("SELECT id, warehouse_code, warehouse_name FROM warehouses WHERE is_deleted = 0 AND is_active = 1 ORDER BY is_primary DESC, warehouse_name ASC");
$suppliers  = db_fetch_all("SELECT id, supplier_code, supplier_name, company_name FROM suppliers WHERE is_deleted = 0 ORDER BY supplier_name ASC");
$categories = db_fetch_all("SELECT id, category_name FROM product_categories WHERE is_deleted = 0 ORDER BY category_name ASC");
$brands     = db_fetch_all("SELECT id, brand_name FROM brands WHERE is_deleted = 0 ORDER BY brand_name ASC");

$activeWarehouseLabel = 'All Warehouses Combined';
foreach ($warehouses as $w) {
    if ((int)$w['id'] === $warehouseId) {
        $activeWarehouseLabel = $w['warehouse_name'];
        break;
    }
}

$activeSupplierLabel = 'All Companies Combined';
foreach ($suppliers as $s) {
    if ((int)$s['id'] === $supplierId) {
        $activeSupplierLabel = $s['supplier_name'];
        break;
    }
}

$activeCategoryLabel = 'All Categories';
foreach ($categories as $c) {
    if ((int)$c['id'] === $categoryId) {
        $activeCategoryLabel = $c['category_name'];
        break;
    }
}

// -----------------------------------------------------------------------------
// Build Stock & Valuation Query (Safe Aggregation Across Warehouses)
// -----------------------------------------------------------------------------
$sbWhere  = $warehouseId > 0 ? "WHERE warehouse_id = ?" : "";
$params   = $warehouseId > 0 ? [$warehouseId] : [];

$where    = ["p.is_deleted = 0", "(p.is_active = 1 OR COALESCE(sb.saleable_qty, 0) > 0 OR COALESCE(sb.damaged_qty, 0) > 0 OR COALESCE(sb.expired_qty, 0) > 0)"];
if ($supplierId > 0) {
    $where[]  = "p.supplier_id = ?";
    $params[] = $supplierId;
}
if ($categoryId > 0) {
    $where[]  = "p.category_id = ?";
    $params[] = $categoryId;
}
if ($brandId > 0) {
    $where[]  = "p.brand_id = ?";
    $params[] = $brandId;
}
if ($search !== '') {
    $where[]  = "(p.product_name LIKE ? OR p.product_code LIKE ? OR p.barcode LIKE ? OR s.supplier_name LIKE ? OR pc.category_name LIKE ?)";
    $like     = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like, $like);
}

$whereSql = implode(' AND ', $where);

$rawRows = db_fetch_all("
    SELECT
        p.id,
        p.product_code,
        p.barcode,
        p.product_name,
        p.packing_description,
        p.carton_qty,
        p.pack_qty,
        p.is_active,
        p.min_stock_level,
        p.purchase_rate,
        p.purchase_carton_rate,
        p.purchase_piece_rate,
        p.default_sale_rate,
        p.wholesale_rate,
        p.carton_rate,
        p.retail_rate,
        p.retail_carton_rate,
        COALESCE(s.id, 0) AS supplier_id,
        COALESCE(s.supplier_name, 'Unassigned Company') AS supplier_name,
        COALESCE(pc.id, 0) AS category_id,
        COALESCE(pc.category_name, 'Uncategorized') AS category_name,
        COALESCE(b.brand_name, '') AS brand_name,
        COALESCE(u.symbol, 'Ctn') AS major_unit_symbol,
        COALESCE(sb.saleable_qty, 0) AS saleable_qty,
        COALESCE(sb.damaged_qty, 0)  AS damaged_qty,
        COALESCE(sb.expired_qty, 0)  AS expired_qty,
        COALESCE(sb.total_value, 0)  AS total_value,
        sb.last_updated_at
    FROM products p
    LEFT JOIN (
        SELECT
            product_id,
            COALESCE(SUM(saleable_qty), 0) AS saleable_qty,
            COALESCE(SUM(damaged_qty), 0)  AS damaged_qty,
            COALESCE(SUM(expired_qty), 0)  AS expired_qty,
            COALESCE(SUM(total_value), 0)  AS total_value,
            MAX(last_updated_at)           AS last_updated_at
        FROM stock_balances
        {$sbWhere}
        GROUP BY product_id
    ) sb ON p.id = sb.product_id
    LEFT JOIN suppliers s ON p.supplier_id = s.id
    LEFT JOIN product_categories pc ON p.category_id = pc.id
    LEFT JOIN brands b ON p.brand_id = b.id
    LEFT JOIN units u ON p.base_unit_id = u.id
    WHERE {$whereSql}
    ORDER BY p.product_name ASC
", $params);

// -----------------------------------------------------------------------------
// Normalize Quantities, Unit Rates, Valuations & Statuses
// -----------------------------------------------------------------------------
/**
 * Build normalized stock & valuation metrics for a product row.
 */
function build_stock_valuation_row(array $r): array {
    $ratios     = get_product_packaging_ratios($r);
    $packsPerCtn = $ratios['packs_per_ctn'];
    $pcsPerPack  = $ratios['pcs_per_pack'];
    $pcsPerCtn   = $ratios['pcs_per_ctn'];

    $saleable    = (float)$r['saleable_qty'];
    $damaged     = (float)$r['damaged_qty'];
    $expired     = (float)$r['expired_qty'];
    $dmgExpQty   = $damaged + $expired;
    $minStock    = (float)$r['min_stock_level'];

    $ctnEquiv    = $pcsPerCtn > 0 ? round($saleable / $pcsPerCtn, 4) : 0.0;
    $breakdown   = breakdown_base_pieces($saleable, $packsPerCtn, $pcsPerPack, $r['major_unit_symbol'] ?? 'Ctn');

    // Packing label (e.g. 1*5 or 1*10*100)
    $packingStr  = trim((string)($r['packing_description'] ?? ''));
    if ($packingStr === '') {
        $packingStr = $pcsPerPack > 1
            ? '1*' . (int)$packsPerCtn . '*' . (int)$pcsPerPack
            : '1*' . (int)$packsPerCtn;
    }

    // Carton-level rates with safe fallbacks
    $purCtnRate = (float)$r['purchase_carton_rate'] > 0
        ? (float)$r['purchase_carton_rate']
        : ((float)$r['purchase_rate'] > 0
            ? (float)$r['purchase_rate']
            : ((float)$r['purchase_piece_rate'] * $pcsPerCtn));

    $whsCtnRate = (float)$r['carton_rate'] > 0
        ? (float)$r['carton_rate']
        : ((float)$r['wholesale_rate'] > 0 ? (float)$r['wholesale_rate'] : (float)$r['default_sale_rate']);

    $mrpCtnRate = (float)$r['retail_carton_rate'] > 0
        ? (float)$r['retail_carton_rate']
        : (float)$r['retail_rate'];

    // Valuations
    $purValue    = round($ctnEquiv * $purCtnRate, 2);
    $ledgerValue = round((float)$r['total_value'], 2);
    if ($saleable > 0 && $ledgerValue <= 0 && $purCtnRate > 0) {
        $ledgerValue = $purValue;
    }
    $avgUnitCost = $saleable > 0 ? ($ledgerValue / $saleable) : ($pcsPerCtn > 0 ? ($purCtnRate / $pcsPerCtn) : 0.0);
    $avgCtnCost  = round($avgUnitCost * $pcsPerCtn, 2);

    $whsValue    = round($ctnEquiv * $whsCtnRate, 2);
    $mrpValue    = round($ctnEquiv * $mrpCtnRate, 2);
    $dmgValue    = round($dmgExpQty * $avgUnitCost, 2);

    $isOut = ($saleable <= 0.0001);
    $isLow = (!$isOut && $minStock > 0 && $saleable <= $minStock);
    $statusKey = $isOut ? 'out' : ($isLow ? 'low' : 'ok');

    return [
        'id'              => (int)$r['id'],
        'product_code'    => (string)$r['product_code'],
        'product_name'    => (string)$r['product_name'],
        'supplier_id'     => (int)$r['supplier_id'],
        'supplier_name'   => (string)$r['supplier_name'],
        'category_id'     => (int)$r['category_id'],
        'category_name'   => (string)$r['category_name'],
        'brand_name'      => (string)$r['brand_name'],
        'packing_str'     => $packingStr,
        'packs_per_ctn'   => $packsPerCtn,
        'pcs_per_pack'    => $pcsPerPack,
        'pcs_per_ctn'     => $pcsPerCtn,
        'saleable_qty'    => $saleable,
        'damaged_qty'     => $damaged,
        'expired_qty'     => $expired,
        'dmg_exp_qty'     => $dmgExpQty,
        'ctn_equiv'       => $ctnEquiv,
        'cartons_whole'   => (int)($breakdown['cartons'] ?? 0),
        'packs_whole'     => (int)($breakdown['packs'] ?? 0),
        'pcs_loose'       => (int)($breakdown['pieces'] ?? 0),
        'stock_formatted' => (string)$breakdown['formatted'],
        'min_stock_level' => $minStock,
        'pur_ctn_rate'    => $purCtnRate,
        'avg_ctn_cost'    => $avgCtnCost,
        'whs_ctn_rate'    => $whsCtnRate,
        'mrp_ctn_rate'    => $mrpCtnRate,
        'pur_value'       => $purValue,
        'ledger_value'    => $ledgerValue,
        'whs_value'       => $whsValue,
        'mrp_value'       => $mrpValue,
        'dmg_value'       => $dmgValue,
        'status_key'      => $statusKey,
        'is_active'       => (int)($r['is_active'] ?? 1),
    ];
}

/**
 * Accumulate row metrics into a subtotal/grand-total bucket.
 */
function add_row_to_totals(array &$totals, array $row): void {
    $totals['skus']++;
    if ($row['saleable_qty'] > 0) {
        $totals['in_stock_skus']++;
    } else {
        $totals['out_stock_skus']++;
    }
    if ($row['status_key'] === 'low') {
        $totals['low_stock_skus']++;
    }
    $totals['saleable_qty'] += $row['saleable_qty'];
    $totals['dmg_exp_qty']  += $row['dmg_exp_qty'];
    $totals['ctn_equiv']    += $row['ctn_equiv'];
    $totals['pur_value']    += $row['pur_value'];
    $totals['ledger_value'] += $row['ledger_value'];
    $totals['whs_value']    += $row['whs_value'];
    $totals['mrp_value']    += $row['mrp_value'];
    $totals['dmg_value']    += $row['dmg_value'];
}

function empty_totals_bucket(): array {
    return [
        'skus'           => 0,
        'in_stock_skus'  => 0,
        'low_stock_skus' => 0,
        'out_stock_skus' => 0,
        'saleable_qty'   => 0.0,
        'dmg_exp_qty'    => 0.0,
        'ctn_equiv'      => 0.0,
        'pur_value'      => 0.0,
        'ledger_value'   => 0.0,
        'whs_value'      => 0.0,
        'mrp_value'      => 0.0,
        'dmg_value'      => 0.0,
    ];
}

$reportRows     = [];
$companySummary = [];
$grandTotals    = empty_totals_bucket();

foreach ($rawRows as $r) {
    $row = build_stock_valuation_row($r);

    // Apply Stock Status Filter
    if ($stockStatus === 'in_stock' && $row['saleable_qty'] <= 0.0001) {
        continue;
    }
    if ($stockStatus === 'low_stock' && $row['status_key'] !== 'low') {
        continue;
    }
    if ($stockStatus === 'out_of_stock' && $row['status_key'] !== 'out') {
        continue;
    }
    if ($stockStatus === 'damaged' && $row['dmg_exp_qty'] <= 0.0001) {
        continue;
    }

    $reportRows[] = $row;
    add_row_to_totals($grandTotals, $row);

    $compKey = $row['supplier_name'];
    if (!isset($companySummary[$compKey])) {
        $companySummary[$compKey] = empty_totals_bucket();
        $companySummary[$compKey]['supplier_id'] = $row['supplier_id'];
        $companySummary[$compKey]['supplier_name'] = $compKey;
    }
    add_row_to_totals($companySummary[$compKey], $row);
}

// Sort rows deterministically
usort($reportRows, function ($a, $b) use ($groupBy, $sortBy) {
    if ($groupBy === 'company') {
        $cmp = strcasecmp($a['supplier_name'], $b['supplier_name']);
        if ($cmp !== 0) return $cmp;
    } elseif ($groupBy === 'category') {
        $cmp = strcasecmp($a['category_name'], $b['category_name']);
        if ($cmp !== 0) return $cmp;
    }

    switch ($sortBy) {
        case 'code_asc':
            return strnatcasecmp($a['product_code'], $b['product_code']);
        case 'val_desc':
            return $b['ledger_value'] <=> $a['ledger_value'];
        case 'qty_desc':
            return $b['ctn_equiv'] <=> $a['ctn_equiv'];
        case 'qty_asc':
            return $a['ctn_equiv'] <=> $b['ctn_equiv'];
        case 'name_asc':
        default:
            return strnatcasecmp($a['product_name'], $b['product_name']);
    }
});

// Sort Company Summary by Ledger Value desc
uasort($companySummary, fn($a, $b) => $b['ledger_value'] <=> $a['ledger_value']);

// Prepare Grouped Structure for Table & XLSX Rendering
$groupedSections = [];
if ($groupBy === 'company') {
    foreach ($reportRows as $row) {
        $gKey = $row['supplier_name'];
        if (!isset($groupedSections[$gKey])) {
            $groupedSections[$gKey] = ['label' => $gKey, 'rows' => [], 'totals' => empty_totals_bucket()];
        }
        $groupedSections[$gKey]['rows'][] = $row;
        add_row_to_totals($groupedSections[$gKey]['totals'], $row);
    }
} elseif ($groupBy === 'category') {
    foreach ($reportRows as $row) {
        $gKey = $row['category_name'];
        if (!isset($groupedSections[$gKey])) {
            $groupedSections[$gKey] = ['label' => $gKey, 'rows' => [], 'totals' => empty_totals_bucket()];
        }
        $groupedSections[$gKey]['rows'][] = $row;
        add_row_to_totals($groupedSections[$gKey]['totals'], $row);
    }
} else {
    $groupedSections['__all__'] = ['label' => '', 'rows' => $reportRows, 'totals' => $grandTotals];
}

$statusLabels = [
    'all'          => 'All Active Products',
    'in_stock'     => 'Available Stock Only (> 0)',
    'low_stock'    => 'Low Stock / Reorder Alert',
    'out_of_stock' => 'Out of Stock Items Only',
    'damaged'      => 'Damaged / Expired Stock Only',
];
$activeStatusLabel = $statusLabels[$stockStatus] ?? 'All Active Products';

// -----------------------------------------------------------------------------
// Native XLSX Excel Export (Filtered, Multi-Sheet)
// -----------------------------------------------------------------------------
if (isset($_GET['export']) && $_GET['export'] === 'xlsx') {
    $vendorAutoload = BASE_PATH . '/vendor/autoload.php';
    if (!file_exists($vendorAutoload)) {
        die("PhpSpreadsheet library is not installed.");
    }
    require_once $vendorAutoload;

    $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Stock & Valuation');

    $excelYellowHeader = [
        'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => '000000']],
        'alignment' => [
            'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER,
            'vertical'   => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER,
            'wrapText'   => true,
        ],
        'fill' => [
            'fillType'   => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
            'startColor' => ['rgb' => 'D1B80D'],
        ],
        'borders' => ['allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN]],
    ];
    $groupHeaderStyle = [
        'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => '1E3A8A']],
        'fill' => [
            'fillType'   => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
            'startColor' => ['rgb' => 'E2E8F0'],
        ],
        'borders' => ['allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN]],
    ];
    $subTotalStyle = [
        'font' => ['bold' => true, 'size' => 10],
        'fill' => [
            'fillType'   => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
            'startColor' => ['rgb' => 'FEF9C3'],
        ],
        'borders' => ['allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN]],
    ];
    $grandTotalStyle = [
        'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => '000000']],
        'fill' => [
            'fillType'   => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
            'startColor' => ['rgb' => 'E5B800'],
        ],
        'borders' => ['allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_MEDIUM]],
    ];

    // Report Header Block
    $sheet->setCellValue('A1', strtoupper(CLIENT_NAME) . ' — STOCK & INVENTORY VALUATION REPORT');
    $sheet->mergeCells('A1:O1');
    $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
    $sheet->getStyle('A1')->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);

    $metaLine = "Warehouse: {$activeWarehouseLabel} | Company: {$activeSupplierLabel} | Category: {$activeCategoryLabel} | Filter: {$activeStatusLabel} | Printed: " . date('d-m-Y h:i A');
    $sheet->setCellValue('A2', $metaLine);
    $sheet->mergeCells('A2:O2');
    $sheet->getStyle('A2')->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);

    $headers = [
        'Sr.', 'SKU', 'Product Description', 'Pack', 'Company', 'Category',
        'Available Stock (Ctn / Pck / Pcs)', 'Ctn Equiv.', 'Total Pcs', 'Dmg / Exp',
        'Pur. Rate (Ctn)', 'Purchase Value (Rs.)', 'Ledger Avg / Ctn', 'Ledger Stock Value (Rs.)', 'Wholesale Value (Rs.)'
    ];
    $cols = range('A', 'O');
    foreach ($headers as $idx => $label) {
        $sheet->setCellValue($cols[$idx] . '4', $label);
    }
    $sheet->getStyle('A4:O4')->applyFromArray($excelYellowHeader);
    $sheet->getRowDimension(4)->setRowHeight(26);
    $sheet->freezePane('A5');

    $rNum = 5;
    $sr   = 1;
    $showGroupRows = ($groupBy !== 'none' && count($groupedSections) > 1);

    foreach ($groupedSections as $section) {
        if ($showGroupRows) {
            $sheet->setCellValue('A' . $rNum, strtoupper($groupBy === 'company' ? 'Company: ' : 'Category: ') . $section['label']);
            $sheet->mergeCells("A{$rNum}:O{$rNum}");
            $sheet->getStyle("A{$rNum}:O{$rNum}")->applyFromArray($groupHeaderStyle);
            $rNum++;
        }

        foreach ($section['rows'] as $row) {
            $sheet->setCellValue("A{$rNum}", $sr++);
            $sheet->setCellValue("B{$rNum}", $row['product_code']);
            $sheet->setCellValue("C{$rNum}", $row['product_name']);
            $sheet->setCellValue("D{$rNum}", $row['packing_str']);
            $sheet->setCellValue("E{$rNum}", $row['supplier_name']);
            $sheet->setCellValue("F{$rNum}", $row['category_name']);
            $sheet->setCellValue("G{$rNum}", $row['stock_formatted']);
            $sheet->setCellValue("H{$rNum}", $row['ctn_equiv']);
            $sheet->setCellValue("I{$rNum}", $row['saleable_qty']);
            $sheet->setCellValue("J{$rNum}", $row['dmg_exp_qty']);
            $sheet->setCellValue("K{$rNum}", $row['pur_ctn_rate']);
            $sheet->setCellValue("L{$rNum}", $row['pur_value']);
            $sheet->setCellValue("M{$rNum}", $row['avg_ctn_cost']);
            $sheet->setCellValue("N{$rNum}", $row['ledger_value']);
            $sheet->setCellValue("O{$rNum}", $row['whs_value']);

            $sheet->getStyle("A{$rNum}:O{$rNum}")->getBorders()->getAllBorders()
                ->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN);
            $sheet->getStyle("A{$rNum}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("H{$rNum}")->getNumberFormat()->setFormatCode('#,##0.00');
            $sheet->getStyle("I{$rNum}:J{$rNum}")->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getStyle("K{$rNum}:O{$rNum}")->getNumberFormat()->setFormatCode('#,##0.00');
            $rNum++;
        }

        if ($showGroupRows) {
            $sub = $section['totals'];
            $sheet->setCellValue("A{$rNum}", "Subtotal — {$section['label']} ({$sub['skus']} Items)");
            $sheet->mergeCells("A{$rNum}:G{$rNum}");
            $sheet->setCellValue("H{$rNum}", $sub['ctn_equiv']);
            $sheet->setCellValue("I{$rNum}", $sub['saleable_qty']);
            $sheet->setCellValue("J{$rNum}", $sub['dmg_exp_qty']);
            $sheet->setCellValue("K{$rNum}", '');
            $sheet->setCellValue("L{$rNum}", $sub['pur_value']);
            $sheet->setCellValue("M{$rNum}", '');
            $sheet->setCellValue("N{$rNum}", $sub['ledger_value']);
            $sheet->setCellValue("O{$rNum}", $sub['whs_value']);
            $sheet->getStyle("A{$rNum}:O{$rNum}")->applyFromArray($subTotalStyle);
            $sheet->getStyle("H{$rNum}")->getNumberFormat()->setFormatCode('#,##0.00');
            $sheet->getStyle("I{$rNum}:J{$rNum}")->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getStyle("L{$rNum}")->getNumberFormat()->setFormatCode('#,##0.00');
            $sheet->getStyle("N{$rNum}:O{$rNum}")->getNumberFormat()->setFormatCode('#,##0.00');
            $rNum++;
        }
    }

    // Grand Total Row
    $sheet->setCellValue("A{$rNum}", "GRAND TOTAL ({$grandTotals['skus']} SKUs | {$grandTotals['in_stock_skus']} In Stock | {$grandTotals['out_stock_skus']} Out)");
    $sheet->mergeCells("A{$rNum}:G{$rNum}");
    $sheet->setCellValue("H{$rNum}", $grandTotals['ctn_equiv']);
    $sheet->setCellValue("I{$rNum}", $grandTotals['saleable_qty']);
    $sheet->setCellValue("J{$rNum}", $grandTotals['dmg_exp_qty']);
    $sheet->setCellValue("K{$rNum}", '');
    $sheet->setCellValue("L{$rNum}", $grandTotals['pur_value']);
    $sheet->setCellValue("M{$rNum}", '');
    $sheet->setCellValue("N{$rNum}", $grandTotals['ledger_value']);
    $sheet->setCellValue("O{$rNum}", $grandTotals['whs_value']);
    $sheet->getStyle("A{$rNum}:O{$rNum}")->applyFromArray($grandTotalStyle);
    $sheet->getStyle("H{$rNum}")->getNumberFormat()->setFormatCode('#,##0.00');
    $sheet->getStyle("I{$rNum}:J{$rNum}")->getNumberFormat()->setFormatCode('#,##0');
    $sheet->getStyle("L{$rNum}")->getNumberFormat()->setFormatCode('#,##0.00');
    $sheet->getStyle("N{$rNum}:O{$rNum}")->getNumberFormat()->setFormatCode('#,##0.00');

    foreach ($cols as $c) {
        $sheet->getColumnDimension($c)->setAutoSize(true);
    }
    $sheet->getPageSetup()
        ->setOrientation(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::ORIENTATION_LANDSCAPE)
        ->setPaperSize(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::PAPERSIZE_A4)
        ->setFitToWidth(1)
        ->setFitToHeight(0);

    // Sheet 2: Company Valuation Summary
    $sumSheet = $spreadsheet->createSheet();
    $sumSheet->setTitle('Company Summary');
    $sumSheet->setCellValue('A1', strtoupper(CLIENT_NAME) . ' — COMPANY-WISE STOCK VALUATION SUMMARY');
    $sumSheet->mergeCells('A1:I1');
    $sumSheet->getStyle('A1')->getFont()->setBold(true)->setSize(13);

    $sumHeaders = ['Sr.', 'Company / Supplier', 'SKUs', 'In Stock', 'Ctn Equiv.', 'Total Pcs', 'Purchase Value (Rs.)', 'Ledger Stock Value (Rs.)', 'Wholesale Value (Rs.)'];
    $sCols = range('A', 'I');
    foreach ($sumHeaders as $i => $h) {
        $sumSheet->setCellValue($sCols[$i] . '3', $h);
    }
    $sumSheet->getStyle('A3:I3')->applyFromArray($excelYellowHeader);
    $sr2 = 1;
    $ln2 = 4;
    foreach ($companySummary as $cs) {
        $sumSheet->setCellValue("A{$ln2}", $sr2++);
        $sumSheet->setCellValue("B{$ln2}", $cs['supplier_name']);
        $sumSheet->setCellValue("C{$ln2}", $cs['skus']);
        $sumSheet->setCellValue("D{$ln2}", $cs['in_stock_skus']);
        $sumSheet->setCellValue("E{$ln2}", $cs['ctn_equiv']);
        $sumSheet->setCellValue("F{$ln2}", $cs['saleable_qty']);
        $sumSheet->setCellValue("G{$ln2}", $cs['pur_value']);
        $sumSheet->setCellValue("H{$ln2}", $cs['ledger_value']);
        $sumSheet->setCellValue("I{$ln2}", $cs['whs_value']);
        $sumSheet->getStyle("A{$ln2}:I{$ln2}")->getBorders()->getAllBorders()
            ->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN);
        $sumSheet->getStyle("E{$ln2}")->getNumberFormat()->setFormatCode('#,##0.00');
        $sumSheet->getStyle("F{$ln2}")->getNumberFormat()->setFormatCode('#,##0');
        $sumSheet->getStyle("G{$ln2}:I{$ln2}")->getNumberFormat()->setFormatCode('#,##0.00');
        $ln2++;
    }
    $sumSheet->setCellValue("A{$ln2}", 'GRAND TOTAL');
    $sumSheet->mergeCells("A{$ln2}:B{$ln2}");
    $sumSheet->setCellValue("C{$ln2}", $grandTotals['skus']);
    $sumSheet->setCellValue("D{$ln2}", $grandTotals['in_stock_skus']);
    $sumSheet->setCellValue("E{$ln2}", $grandTotals['ctn_equiv']);
    $sumSheet->setCellValue("F{$ln2}", $grandTotals['saleable_qty']);
    $sumSheet->setCellValue("G{$ln2}", $grandTotals['pur_value']);
    $sumSheet->setCellValue("H{$ln2}", $grandTotals['ledger_value']);
    $sumSheet->setCellValue("I{$ln2}", $grandTotals['whs_value']);
    $sumSheet->getStyle("A{$ln2}:I{$ln2}")->applyFromArray($grandTotalStyle);
    $sumSheet->getStyle("E{$ln2}")->getNumberFormat()->setFormatCode('#,##0.00');
    $sumSheet->getStyle("F{$ln2}")->getNumberFormat()->setFormatCode('#,##0');
    $sumSheet->getStyle("G{$ln2}:I{$ln2}")->getNumberFormat()->setFormatCode('#,##0.00');
    foreach ($sCols as $c) {
        $sumSheet->getColumnDimension($c)->setAutoSize(true);
    }

    $spreadsheet->setActiveSheetIndex(0);
    $filename = 'Stock_Valuation_Report_' . date('Y-m-d_Hi') . '.xlsx';
    if (ob_get_length()) ob_end_clean();
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: max-age=0');
    $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
    $writer->save('php://output');
    exit;
}

// Helper for building URL with updated GET parameters
function sv_url(array $overrides = []): string {
    $params = [
        'warehouse_id' => $_GET['warehouse_id'] ?? 0,
        'supplier_id'  => $_GET['supplier_id'] ?? 0,
        'category_id'  => $_GET['category_id'] ?? 0,
        'brand_id'     => $_GET['brand_id'] ?? 0,
        'stock_status' => $_GET['stock_status'] ?? 'all',
        'group_by'     => $_GET['group_by'] ?? 'company',
        'sort'         => $_GET['sort'] ?? 'name_asc',
        'layout'       => $_GET['layout'] ?? 'full',
        'orient'       => $_GET['orient'] ?? 'auto',
        'q'            => $_GET['q'] ?? '',
    ];
    foreach ($overrides as $k => $v) {
        $params[$k] = $v;
    }
    return 'stock_valuation.php?' . http_build_query($params);
}

require_once INCLUDES_PATH . '/header.php';
require_once INCLUDES_PATH . '/sidebar.php';
require_once INCLUDES_PATH . '/topbar.php';
?>

<div class="content-wrapper">
    <div class="container-fluid py-3">

        <!-- Screen Header -->
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 no-print">
            <div>
                <h4 class="mb-1 text-navy fw-bold">
                    <i class="bi bi-clipboard-data-fill text-primary me-2"></i>Stock &amp; Valuation Report
                </h4>
                <p class="text-muted small mb-0">
                    Item-wise godown stock quantities (Cartons / Packs / Pcs), Purchase Rate Value, Ledger Cost Valuation &amp; Wholesale Worth.
                </p>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <a href="<?= e(sv_url(['export' => 'xlsx'])) ?>" class="btn btn-success btn-sm fw-bold shadow-sm">
                    <i class="bi bi-file-earmark-excel me-1"></i> Export Excel (.xlsx)
                </a>
                <button type="button" class="btn btn-primary btn-sm fw-bold shadow-sm" onclick="window.print()">
                    <i class="bi bi-printer me-1"></i> Print Excel Sheet (Ctrl+P)
                </button>
                <a href="../inventory/index.php" class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-box-seam me-1"></i> Stock Overview
                </a>
            </div>
        </div>

        <!-- Screen KPI Cards -->
        <div class="row g-3 mb-3 no-print">
            <div class="col-6 col-md-4 col-xl-2">
                <div class="card border-0 shadow-sm h-100 border-start border-4 border-primary">
                    <div class="card-body py-2 px-3">
                        <div class="text-muted small fw-semibold text-uppercase">Products Shown</div>
                        <div class="h5 fw-bold text-navy mb-0"><?= number_format($grandTotals['skus']) ?> SKUs</div>
                        <small class="text-muted"><?= number_format($grandTotals['in_stock_skus']) ?> In Stock / <?= number_format($grandTotals['out_stock_skus']) ?> Out</small>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-4 col-xl-2">
                <div class="card border-0 shadow-sm h-100 border-start border-4 border-info">
                    <div class="card-body py-2 px-3">
                        <div class="text-muted small fw-semibold text-uppercase">Total Stock Qty</div>
                        <div class="h5 fw-bold text-info-emphasis mb-0"><?= number_format($grandTotals['ctn_equiv'], 2) ?> Ctns</div>
                        <small class="text-muted"><?= number_format($grandTotals['saleable_qty']) ?> Base Pcs</small>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-4 col-xl-2">
                <div class="card border-0 shadow-sm h-100 border-start border-4 border-secondary">
                    <div class="card-body py-2 px-3">
                        <div class="text-muted small fw-semibold text-uppercase">Purchase Rate Val</div>
                        <div class="h5 fw-bold text-dark mb-0"><?= format_currency($grandTotals['pur_value']) ?></div>
                        <small class="text-muted">At Master Pur. Rate</small>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-4 col-xl-2">
                <div class="card border-0 shadow-sm h-100 border-start border-4 border-success">
                    <div class="card-body py-2 px-3">
                        <div class="text-muted small fw-semibold text-uppercase">Ledger Cost Val</div>
                        <div class="h5 fw-bold text-success mb-0"><?= format_currency($grandTotals['ledger_value']) ?></div>
                        <small class="text-muted">Inventory Asset (Avg)</small>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-4 col-xl-2">
                <div class="card border-0 shadow-sm h-100 border-start border-4 border-warning">
                    <div class="card-body py-2 px-3">
                        <div class="text-muted small fw-semibold text-uppercase">Wholesale Value</div>
                        <div class="h5 fw-bold text-warning-emphasis mb-0"><?= format_currency($grandTotals['whs_value']) ?></div>
                        <small class="text-muted">Potential Sale Worth</small>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-4 col-xl-2">
                <div class="card border-0 shadow-sm h-100 border-start border-4 border-danger">
                    <div class="card-body py-2 px-3">
                        <div class="text-muted small fw-semibold text-uppercase">MRP / Damaged</div>
                        <div class="h6 fw-bold text-navy mb-0"><?= format_currency($grandTotals['mrp_value']) ?></div>
                        <small class="text-danger">Dmg/Exp: <?= number_format($grandTotals['dmg_exp_qty']) ?> Pcs (<?= format_currency($grandTotals['dmg_value']) ?>)</small>
                    </div>
                </div>
            </div>
        </div>

        <!-- Filters & Excel Print Config Bar -->
        <div class="card border-0 shadow-sm mb-3 no-print">
            <div class="card-body py-3">
                <!-- Company Switcher Pills -->
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 pb-3 mb-3 border-bottom">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <span class="text-muted small fw-bold"><i class="bi bi-buildings me-1"></i>Company:</span>
                        <div class="btn-group btn-group-sm flex-wrap" role="group">
                            <a href="<?= e(sv_url(['supplier_id' => 0])) ?>"
                               class="btn <?= $supplierId === 0 ? 'btn-primary fw-bold' : 'btn-outline-secondary' ?>">
                                All Companies
                            </a>
                            <?php foreach ($suppliers as $sup): ?>
                                <a href="<?= e(sv_url(['supplier_id' => (int)$sup['id']])) ?>"
                                   class="btn <?= $supplierId === (int)$sup['id'] ? 'btn-primary fw-bold' : 'btn-outline-secondary' ?>">
                                    <?= e($sup['supplier_name']) ?>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <!-- Quick Layout & Stock Status Pills -->
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <div class="btn-group btn-group-sm" role="group" title="Quick Stock Filter">
                            <a href="<?= e(sv_url(['stock_status' => 'all'])) ?>" class="btn <?= $stockStatus === 'all' ? 'btn-dark fw-bold' : 'btn-outline-secondary' ?>">All</a>
                            <a href="<?= e(sv_url(['stock_status' => 'in_stock'])) ?>" class="btn <?= $stockStatus === 'in_stock' ? 'btn-success fw-bold' : 'btn-outline-secondary' ?>">In Stock Only</a>
                            <a href="<?= e(sv_url(['stock_status' => 'low_stock'])) ?>" class="btn <?= $stockStatus === 'low_stock' ? 'btn-warning text-dark fw-bold' : 'btn-outline-secondary' ?>">Low</a>
                            <a href="<?= e(sv_url(['stock_status' => 'out_of_stock'])) ?>" class="btn <?= $stockStatus === 'out_of_stock' ? 'btn-danger fw-bold' : 'btn-outline-secondary' ?>">Out (0)</a>
                        </div>
                    </div>
                </div>

                <form method="GET" action="stock_valuation.php" class="row g-2 align-items-end">
                    <div class="col-6 col-md-2">
                        <label class="form-label small fw-bold mb-1">Warehouse</label>
                        <select name="warehouse_id" class="form-select form-select-sm">
                            <option value="0" <?= $warehouseId === 0 ? 'selected' : '' ?>>All Warehouses</option>
                            <?php foreach ($warehouses as $w): ?>
                                <option value="<?= (int)$w['id'] ?>" <?= $warehouseId === (int)$w['id'] ? 'selected' : '' ?>>
                                    <?= e($w['warehouse_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label small fw-bold mb-1">Company</label>
                        <select name="supplier_id" class="form-select form-select-sm">
                            <option value="0">-- All Companies --</option>
                            <?php foreach ($suppliers as $sup): ?>
                                <option value="<?= (int)$sup['id'] ?>" <?= $supplierId === (int)$sup['id'] ? 'selected' : '' ?>>
                                    <?= e($sup['supplier_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label small fw-bold mb-1">Category</label>
                        <select name="category_id" class="form-select form-select-sm">
                            <option value="0">-- All Categories --</option>
                            <?php foreach ($categories as $cat): ?>
                                <option value="<?= (int)$cat['id'] ?>" <?= $categoryId === (int)$cat['id'] ? 'selected' : '' ?>>
                                    <?= e($cat['category_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php if (!empty($brands)): ?>
                    <div class="col-6 col-md-2">
                        <label class="form-label small fw-bold mb-1">Brand</label>
                        <select name="brand_id" class="form-select form-select-sm">
                            <option value="0">-- All Brands --</option>
                            <?php foreach ($brands as $br): ?>
                                <option value="<?= (int)$br['id'] ?>" <?= $brandId === (int)$br['id'] ? 'selected' : '' ?>>
                                    <?= e($br['brand_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php endif; ?>
                    <div class="col-6 col-md-2">
                        <label class="form-label small fw-bold mb-1">Stock Status</label>
                        <select name="stock_status" class="form-select form-select-sm">
                            <option value="all" <?= $stockStatus === 'all' ? 'selected' : '' ?>>All Active Products</option>
                            <option value="in_stock" <?= $stockStatus === 'in_stock' ? 'selected' : '' ?>>In Stock Only (&gt; 0)</option>
                            <option value="low_stock" <?= $stockStatus === 'low_stock' ? 'selected' : '' ?>>Low Stock Alert</option>
                            <option value="out_of_stock" <?= $stockStatus === 'out_of_stock' ? 'selected' : '' ?>>Out of Stock (0)</option>
                            <option value="damaged" <?= $stockStatus === 'damaged' ? 'selected' : '' ?>>Damaged / Expired (&gt; 0)</option>
                        </select>
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label small fw-bold mb-1">Group Rows By</label>
                        <select name="group_by" class="form-select form-select-sm">
                            <option value="company" <?= $groupBy === 'company' ? 'selected' : '' ?>>Company (With Subtotals)</option>
                            <option value="category" <?= $groupBy === 'category' ? 'selected' : '' ?>>Category (With Subtotals)</option>
                            <option value="none" <?= $groupBy === 'none' ? 'selected' : '' ?>>Flat Excel List (No Group)</option>
                        </select>
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label small fw-bold mb-1">Sort Items</label>
                        <select name="sort" class="form-select form-select-sm">
                            <option value="name_asc" <?= $sortBy === 'name_asc' ? 'selected' : '' ?>>Name (A - Z)</option>
                            <option value="code_asc" <?= $sortBy === 'code_asc' ? 'selected' : '' ?>>SKU Code</option>
                            <option value="val_desc" <?= $sortBy === 'val_desc' ? 'selected' : '' ?>>Highest Value First</option>
                            <option value="qty_desc" <?= $sortBy === 'qty_desc' ? 'selected' : '' ?>>Highest Ctns First</option>
                            <option value="qty_asc" <?= $sortBy === 'qty_asc' ? 'selected' : '' ?>>Lowest Stock First</option>
                        </select>
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label small fw-bold mb-1">Print Sheet Style</label>
                        <select name="layout" class="form-select form-select-sm">
                            <option value="full" <?= $layoutMode === 'full' ? 'selected' : '' ?>>Full Valuation (Landscape)</option>
                            <option value="compact" <?= $layoutMode === 'compact' ? 'selected' : '' ?>>Compact Valuation (Portrait)</option>
                            <option value="audit" <?= $layoutMode === 'audit' ? 'selected' : '' ?>>Godown Physical Audit Sheet</option>
                        </select>
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label small fw-bold mb-1">Paper Orientation</label>
                        <select name="orient" class="form-select form-select-sm">
                            <option value="auto" <?= $paperOrient === 'auto' ? 'selected' : '' ?>>Auto (Recommended)</option>
                            <option value="landscape" <?= $paperOrient === 'landscape' ? 'selected' : '' ?>>A4 Landscape</option>
                            <option value="portrait" <?= $paperOrient === 'portrait' ? 'selected' : '' ?>>A4 Portrait</option>
                        </select>
                    </div>
                    <div class="col-8 col-md-2">
                        <label class="form-label small fw-bold mb-1">Search SKU / Name</label>
                        <input type="text" name="q" class="form-control form-control-sm" placeholder="Product or code..." value="<?= e($search) ?>">
                    </div>
                    <div class="col-4 col-md-2 d-flex gap-1">
                        <button type="submit" class="btn btn-sm btn-primary flex-grow-1 fw-bold">
                            <i class="bi bi-funnel me-1"></i> Apply
                        </button>
                        <a href="stock_valuation.php" class="btn btn-sm btn-outline-secondary" title="Reset Filters">
                            <i class="bi bi-arrow-counterclockwise"></i>
                        </a>
                    </div>
                </form>
            </div>
        </div>

        <!-- Printable Excel-Style Sheet Container -->
        <div class="card border shadow-sm print-container bg-white">
            <div class="card-body p-3">

                <!-- Excel Print Document Header -->
                <div class="excel-doc-header text-center border-bottom border-dark pb-2 mb-2">
                    <h4 class="fw-bold mb-0 text-uppercase text-dark"><?= e(CLIENT_NAME) ?></h4>
                    <?php if (CLIENT_ADDRESS !== '' || CLIENT_PHONE !== ''): ?>
                        <div class="small text-muted">
                            <?= e(CLIENT_ADDRESS) ?><?= (CLIENT_ADDRESS !== '' && CLIENT_PHONE !== '') ? ' | ' : '' ?><?= CLIENT_PHONE !== '' ? 'Ph: ' . e(CLIENT_PHONE) : '' ?>
                        </div>
                    <?php endif; ?>
                    <div class="mt-1">
                        <span class="excel-report-title d-inline-block fw-bold text-uppercase px-3 py-1">
                            STOCK &amp; INVENTORY VALUATION REPORT
                        </span>
                    </div>
                    <div class="small text-dark mt-1">
                        Warehouse: <strong><?= e($activeWarehouseLabel) ?></strong> &nbsp;|&nbsp;
                        Company: <strong><?= e($activeSupplierLabel) ?></strong> &nbsp;|&nbsp;
                        Category: <strong><?= e($activeCategoryLabel) ?></strong> &nbsp;|&nbsp;
                        Filter: <strong><?= e($activeStatusLabel) ?></strong> &nbsp;|&nbsp;
                        Date: <strong><?= date('d-m-Y h:i A') ?></strong>
                    </div>
                </div>

                <!-- Compact Excel Summary Strip (Visible both Screen & Print) -->
                <table class="table table-bordered table-sm mb-2 excel-summary-strip">
                    <tbody>
                        <tr class="text-center align-middle">
                            <td><span class="text-muted small d-block">Total Items</span><strong><?= number_format($grandTotals['skus']) ?> SKUs</strong></td>
                            <td><span class="text-muted small d-block">Available Cartons</span><strong><?= number_format($grandTotals['ctn_equiv'], 2) ?> Ctns</strong></td>
                            <td><span class="text-muted small d-block">Total Base Units</span><strong><?= number_format($grandTotals['saleable_qty']) ?> Pcs</strong></td>
                            <td><span class="text-muted small d-block">Purchase Rate Value</span><strong><?= format_currency($grandTotals['pur_value']) ?></strong></td>
                            <td class="bg-warning-subtle"><span class="text-dark small fw-bold d-block">Ledger Stock Value (Cost)</span><strong class="fs-6 text-dark"><?= format_currency($grandTotals['ledger_value']) ?></strong></td>
                            <td><span class="text-muted small d-block">Wholesale Sale Value</span><strong><?= format_currency($grandTotals['whs_value']) ?></strong></td>
                            <td><span class="text-muted small d-block">Retail / MRP Value</span><strong><?= format_currency($grandTotals['mrp_value']) ?></strong></td>
                        </tr>
                    </tbody>
                </table>

                <!-- Company-Wise Summary Table (When Multiple Companies Shown & Not Audit Sheet) -->
                <?php if ($supplierId === 0 && count($companySummary) > 1 && $layoutMode !== 'audit'): ?>
                <div class="mb-2">
                    <div class="fw-bold small text-uppercase text-navy mb-1">
                        <i class="bi bi-building me-1 no-print"></i>Company-Wise Stock &amp; Valuation Summary
                    </div>
                    <div class="table-responsive">
                        <table class="table table-bordered table-sm align-middle mb-0 excel-print-table">
                            <thead>
                                <tr class="print-yellow-header">
                                    <th class="text-center" style="width: 36px;">Sr.</th>
                                    <th>Company / Supplier</th>
                                    <th class="text-center">SKUs</th>
                                    <th class="text-center">In Stock</th>
                                    <th class="text-end">Ctn Equiv.</th>
                                    <th class="text-end">Total Pcs</th>
                                    <th class="text-end">Purchase Value (Rs.)</th>
                                    <th class="text-end">Ledger Stock Value (Rs.)</th>
                                    <th class="text-end">Wholesale Value (Rs.)</th>
                                    <th class="text-end">MRP Value (Rs.)</th>
                                    <th class="text-end">Share %</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php $csSr = 1; foreach ($companySummary as $cs):
                                    $sharePct = $grandTotals['ledger_value'] > 0
                                        ? ($cs['ledger_value'] / $grandTotals['ledger_value']) * 100
                                        : 0.0;
                                ?>
                                <tr>
                                    <td class="text-center"><?= $csSr++ ?></td>
                                    <td class="fw-bold"><?= e($cs['supplier_name']) ?></td>
                                    <td class="text-center"><?= (int)$cs['skus'] ?></td>
                                    <td class="text-center"><?= (int)$cs['in_stock_skus'] ?></td>
                                    <td class="text-end fw-semibold"><?= number_format($cs['ctn_equiv'], 2) ?></td>
                                    <td class="text-end"><?= number_format($cs['saleable_qty']) ?></td>
                                    <td class="text-end"><?= number_format($cs['pur_value'], 2) ?></td>
                                    <td class="text-end fw-bold"><?= number_format($cs['ledger_value'], 2) ?></td>
                                    <td class="text-end"><?= number_format($cs['whs_value'], 2) ?></td>
                                    <td class="text-end"><?= number_format($cs['mrp_value'], 2) ?></td>
                                    <td class="text-end"><?= number_format($sharePct, 1) ?>%</td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot>
                                <tr class="print-yellow-total">
                                    <td colspan="2" class="text-end text-uppercase">Total (All Companies):</td>
                                    <td class="text-center"><?= (int)$grandTotals['skus'] ?></td>
                                    <td class="text-center"><?= (int)$grandTotals['in_stock_skus'] ?></td>
                                    <td class="text-end"><?= number_format($grandTotals['ctn_equiv'], 2) ?></td>
                                    <td class="text-end"><?= number_format($grandTotals['saleable_qty']) ?></td>
                                    <td class="text-end"><?= number_format($grandTotals['pur_value'], 2) ?></td>
                                    <td class="text-end"><?= number_format($grandTotals['ledger_value'], 2) ?></td>
                                    <td class="text-end"><?= number_format($grandTotals['whs_value'], 2) ?></td>
                                    <td class="text-end"><?= number_format($grandTotals['mrp_value'], 2) ?></td>
                                    <td class="text-end">100.0%</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Main Item-Wise Stock & Valuation Spreadsheet -->
                <div class="fw-bold small text-uppercase text-navy mb-1">
                    <i class="bi bi-table me-1 no-print"></i>Item-Wise Stock &amp; Valuation Register
                </div>
                <div class="table-responsive">
                    <?php
                    $showCompanyCol = ($supplierId === 0 && $groupBy !== 'company');
                    $colCount = $layoutMode === 'full'
                        ? ($showCompanyCol ? 15 : 14)
                        : ($layoutMode === 'audit' ? 10 : 9);
                    ?>
                    <table class="table table-bordered table-sm align-middle mb-0 excel-print-table">
                        <thead>
                            <tr class="print-yellow-header">
                                <th class="text-center" style="width: 32px;">Sr.</th>
                                <th style="width: 68px;">Code</th>
                                <th>Product Name</th>
                                <th class="text-center" style="width: 58px;">Pack</th>
                                <?php if ($layoutMode === 'full'): ?>
                                    <?php if ($showCompanyCol): ?>
                                        <th>Company</th>
                                    <?php endif; ?>
                                    <th>Category</th>
                                <?php endif; ?>
                                <th class="text-center">Stock (Ctn / Pck / Pcs)</th>
                                <th class="text-end" style="width: 62px;">Ctn Eq.</th>
                                <?php if ($layoutMode !== 'compact'): ?>
                                    <th class="text-end" style="width: 64px;">Total Pcs</th>
                                <?php endif; ?>
                                <?php if ($layoutMode === 'full'): ?>
                                    <th class="text-end" style="width: 56px;">Dmg/Exp</th>
                                    <th class="text-end" style="width: 72px;">Pur. Rate</th>
                                    <th class="text-end" style="width: 88px;">Pur. Value</th>
                                    <th class="text-end" style="width: 72px;">Avg/Ctn</th>
                                    <th class="text-end" style="width: 92px;">Ledger Value</th>
                                    <th class="text-end" style="width: 92px;">Whs. Value</th>
                                <?php elseif ($layoutMode === 'compact'): ?>
                                    <th class="text-end" style="width: 76px;">Pur. Rate</th>
                                    <th class="text-end" style="width: 95px;">Pur. Value</th>
                                    <th class="text-end" style="width: 98px;">Ledger Value</th>
                                <?php elseif ($layoutMode === 'audit'): ?>
                                    <th class="text-center" style="width: 85px;">Physical Ctns</th>
                                    <th class="text-center" style="width: 70px;">Loose Pcs</th>
                                    <th class="text-center" style="width: 75px;">Diff / Notes</th>
                                <?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($reportRows)): ?>
                                <tr>
                                    <td colspan="<?= $colCount ?>" class="text-center py-4 text-muted">
                                        No stock items matched the selected filter criteria.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php
                                $sn = 1;
                                $showGroupBanner = ($groupBy !== 'none' && count($groupedSections) > 1);
                                foreach ($groupedSections as $sec):
                                ?>
                                    <?php if ($showGroupBanner): ?>
                                        <tr class="excel-group-row">
                                            <td colspan="<?= $colCount ?>" class="fw-bold text-uppercase">
                                                <?= e(($groupBy === 'company' ? 'Company: ' : 'Category: ') . $sec['label']) ?>
                                                <span class="fw-normal text-muted ms-2">(<?= (int)$sec['totals']['skus'] ?> Items)</span>
                                            </td>
                                        </tr>
                                    <?php endif; ?>

                                    <?php foreach ($sec['rows'] as $row):
                                        $isOut = ($row['status_key'] === 'out');
                                        $isLow = ($row['status_key'] === 'low');
                                        $rowCls = $isOut ? 'excel-row-out' : ($isLow ? 'excel-row-low' : '');
                                    ?>
                                        <tr class="<?= $rowCls ?>">
                                            <td class="text-center"><?= $sn++ ?></td>
                                            <td class="font-monospace small">
                                                <a href="../inventory/ledger.php?product_id=<?= $row['id'] ?>" class="text-decoration-none text-dark ledger-doc-link" title="View Stock Ledger">
                                                    <?= e($row['product_code']) ?>
                                                </a>
                                            </td>
                                            <td class="fw-semibold">
                                                <?= e($row['product_name']) ?>
                                                <?php if (empty($row['is_active'])): ?>
                                                    <span class="badge bg-secondary ms-1 no-print" style="font-size: 9px;">INACTIVE</span>
                                                <?php endif; ?>
                                                <?php if ($isOut): ?>
                                                    <span class="badge bg-danger ms-1 no-print" style="font-size: 9px;">OUT</span>
                                                <?php elseif ($isLow): ?>
                                                    <span class="badge bg-warning text-dark ms-1 no-print" style="font-size: 9px;">LOW</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-center small"><?= e($row['packing_str']) ?></td>
                                            <?php if ($layoutMode === 'full'): ?>
                                                <?php if ($showCompanyCol): ?>
                                                    <td class="small"><?= e($row['supplier_name']) ?></td>
                                                <?php endif; ?>
                                                <td class="small"><?= e($row['category_name']) ?></td>
                                            <?php endif; ?>
                                            <td class="text-center fw-bold <?= $isOut ? 'text-danger' : '' ?>">
                                                <?= e($row['stock_formatted']) ?>
                                            </td>
                                            <td class="text-end fw-semibold"><?= number_format($row['ctn_equiv'], 2) ?></td>
                                            <?php if ($layoutMode !== 'compact'): ?>
                                                <td class="text-end"><?= number_format($row['saleable_qty']) ?></td>
                                            <?php endif; ?>
                                            <?php if ($layoutMode === 'full'): ?>
                                                <td class="text-end <?= $row['dmg_exp_qty'] > 0 ? 'text-danger fw-bold' : 'text-muted' ?>">
                                                    <?= $row['dmg_exp_qty'] > 0 ? number_format($row['dmg_exp_qty']) : '0' ?>
                                                </td>
                                                <td class="text-end"><?= number_format($row['pur_ctn_rate'], 0) ?></td>
                                                <td class="text-end"><?= number_format($row['pur_value'], 2) ?></td>
                                                <td class="text-end"><?= number_format($row['avg_ctn_cost'], 2) ?></td>
                                                <td class="text-end fw-bold excel-highlight-col"><?= number_format($row['ledger_value'], 2) ?></td>
                                                <td class="text-end"><?= number_format($row['whs_value'], 2) ?></td>
                                            <?php elseif ($layoutMode === 'compact'): ?>
                                                <td class="text-end"><?= number_format($row['pur_ctn_rate'], 0) ?></td>
                                                <td class="text-end"><?= number_format($row['pur_value'], 2) ?></td>
                                                <td class="text-end fw-bold excel-highlight-col"><?= number_format($row['ledger_value'], 2) ?></td>
                                            <?php elseif ($layoutMode === 'audit'): ?>
                                                <td>&nbsp;</td>
                                                <td>&nbsp;</td>
                                                <td>&nbsp;</td>
                                            <?php endif; ?>
                                        </tr>
                                    <?php endforeach; ?>

                                    <?php if ($showGroupBanner):
                                        $sub = $sec['totals'];
                                        $subLabelCols = $layoutMode === 'full' ? ($showCompanyCol ? 6 : 5) : 4;
                                    ?>
                                        <tr class="excel-subtotal-row fw-bold">
                                            <td colspan="<?= $subLabelCols ?>" class="text-end">
                                                Subtotal (<?= e($sec['label']) ?>):
                                            </td>
                                            <td class="text-center"><?= (int)$sub['in_stock_skus'] ?>/<?= (int)$sub['skus'] ?> Items</td>
                                            <td class="text-end"><?= number_format($sub['ctn_equiv'], 2) ?></td>
                                            <?php if ($layoutMode !== 'compact'): ?>
                                                <td class="text-end"><?= number_format($sub['saleable_qty']) ?></td>
                                            <?php endif; ?>
                                            <?php if ($layoutMode === 'full'): ?>
                                                <td class="text-end"><?= number_format($sub['dmg_exp_qty']) ?></td>
                                                <td></td>
                                                <td class="text-end"><?= number_format($sub['pur_value'], 2) ?></td>
                                                <td></td>
                                                <td class="text-end"><?= number_format($sub['ledger_value'], 2) ?></td>
                                                <td class="text-end"><?= number_format($sub['whs_value'], 2) ?></td>
                                            <?php elseif ($layoutMode === 'compact'): ?>
                                                <td></td>
                                                <td class="text-end"><?= number_format($sub['pur_value'], 2) ?></td>
                                                <td class="text-end"><?= number_format($sub['ledger_value'], 2) ?></td>
                                            <?php elseif ($layoutMode === 'audit'): ?>
                                                <td colspan="3"></td>
                                            <?php endif; ?>
                                        </tr>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                        <?php if (!empty($reportRows)):
                            $gtLabelCols = $layoutMode === 'full' ? ($showCompanyCol ? 6 : 5) : 4;
                        ?>
                        <tfoot>
                            <tr class="print-yellow-total fw-bold">
                                <td colspan="<?= $gtLabelCols ?>" class="text-end text-uppercase">
                                    Grand Total (<?= (int)$grandTotals['skus'] ?> SKUs):
                                </td>
                                <td class="text-center"><?= (int)$grandTotals['in_stock_skus'] ?> In Stock</td>
                                <td class="text-end"><?= number_format($grandTotals['ctn_equiv'], 2) ?></td>
                                <?php if ($layoutMode !== 'compact'): ?>
                                    <td class="text-end"><?= number_format($grandTotals['saleable_qty']) ?></td>
                                <?php endif; ?>
                                <?php if ($layoutMode === 'full'): ?>
                                    <td class="text-end"><?= number_format($grandTotals['dmg_exp_qty']) ?></td>
                                    <td></td>
                                    <td class="text-end"><?= number_format($grandTotals['pur_value'], 2) ?></td>
                                    <td></td>
                                    <td class="text-end"><?= number_format($grandTotals['ledger_value'], 2) ?></td>
                                    <td class="text-end"><?= number_format($grandTotals['whs_value'], 2) ?></td>
                                <?php elseif ($layoutMode === 'compact'): ?>
                                    <td></td>
                                    <td class="text-end"><?= number_format($grandTotals['pur_value'], 2) ?></td>
                                    <td class="text-end"><?= number_format($grandTotals['ledger_value'], 2) ?></td>
                                <?php elseif ($layoutMode === 'audit'): ?>
                                    <td colspan="3" class="text-center small">Checked &amp; Verified</td>
                                <?php endif; ?>
                            </tr>
                        </tfoot>
                        <?php endif; ?>
                    </table>
                </div>

                <!-- Print Signatures Footer -->
                <div class="row pt-4 mt-3 text-center excel-signatures">
                    <div class="col-4">
                        <div class="border-top border-dark pt-1 small fw-semibold">
                            Storekeeper / Warehouse Incharge
                        </div>
                    </div>
                    <div class="col-4">
                        <div class="border-top border-dark pt-1 small fw-semibold">
                            Accountant / Inventory Auditor
                        </div>
                    </div>
                    <div class="col-4">
                        <div class="border-top border-dark pt-1 small fw-semibold">
                            Proprietor / Authorized Signatory
                        </div>
                    </div>
                </div>

            </div>
        </div>

    </div>
</div>

<style>
/* Screen Excel Sheet Visual Polish */
.excel-report-title {
    background-color: #1e3a8a;
    color: #ffffff;
    border-radius: 3px;
    font-size: 0.9rem;
    letter-spacing: 0.4px;
}
.excel-print-table {
    font-size: 12.5px;
    border-color: #94a3b8;
}
.excel-print-table thead th {
    background-color: #d1b80d;
    color: #000000;
    border-color: #334155;
    font-weight: 700;
    vertical-align: middle;
    white-space: nowrap;
}
.excel-group-row td {
    background-color: #e2e8f0;
    color: #0f172a;
    padding: 4px 8px;
}
.excel-subtotal-row td {
    background-color: #fef9c3;
    color: #000000;
}
.excel-highlight-col {
    background-color: #fffbeb;
}
.excel-row-out td {
    background-color: #fff5f5;
    color: #6b7280;
}
.excel-row-low td {
    background-color: #fffdf0;
}
.excel-print-table tfoot td {
    background-color: #e5b800;
    color: #000000;
    border-color: #000000;
}

@media print {
    @page {
        size: A4 <?= $effectiveOrient ?>;
        margin: 5mm 5mm !important;
    }
    .excel-report-title {
        background-color: #e2e8f0 !important;
        color: #000000 !important;
        border: 1px solid #000000 !important;
        -webkit-print-color-adjust: exact !important;
        print-color-adjust: exact !important;
    }
    .excel-doc-header {
        margin-bottom: 4px !important;
        padding-bottom: 4px !important;
    }
    .excel-doc-header h4 {
        font-size: 14px !important;
    }
    .excel-summary-strip td {
        font-size: 9px !important;
        padding: 2px 4px !important;
        border: 1px solid #000000 !important;
    }
    .excel-print-table {
        font-size: 9.2px !important;
        width: 100% !important;
    }
    .excel-print-table th,
    .excel-print-table td {
        border: 1px solid #000000 !important;
        padding: 2px 4px !important;
        white-space: normal !important;
    }
    .excel-print-table thead {
        display: table-header-group !important;
    }
    .excel-print-table tfoot {
        display: table-row-group !important;
    }
    .excel-print-table tr {
        page-break-inside: avoid !important;
        break-inside: avoid !important;
    }
    .excel-group-row td {
        background-color: #e2e8f0 !important;
        -webkit-print-color-adjust: exact !important;
        print-color-adjust: exact !important;
    }
    .excel-subtotal-row td {
        background-color: #fef9c3 !important;
        -webkit-print-color-adjust: exact !important;
        print-color-adjust: exact !important;
    }
    .excel-highlight-col {
        background-color: #fefce8 !important;
        -webkit-print-color-adjust: exact !important;
        print-color-adjust: exact !important;
    }
    .excel-row-out td {
        background-color: #ffffff !important;
        color: #000000 !important;
    }
    .table-responsive {
        overflow: visible !important;
    }
    .excel-signatures {
        page-break-inside: avoid !important;
        break-inside: avoid !important;
        margin-top: 14px !important;
        padding-top: 8px !important;
    }
}
</style>

<?php require_once INCLUDES_PATH . '/footer.php'; ?>
