<?php
/**
 * DMS - Pharmaceutical Batch, Expiry, FEFO, Quarantine & 3000+ Medicine Catalog Helpers
 *
 * All hooks short-circuit cleanly unless `is_pharma_feature_enabled()` is true.
 */

if (!defined('DMS_RUNNING')) {
    exit('Direct access not permitted.');
}

/**
 * Format YYYY-MM-DD expiry date compactly as MM/YY or dd-M-yy for bills & badges.
 */
function pharma_format_expiry(?string $expiryDate, string $format = 'M Y'): string
{
    if (empty($expiryDate) || $expiryDate === '0000-00-00') {
        return '-';
    }
    $ts = strtotime($expiryDate);
    return $ts ? date($format, $ts) : $expiryDate;
}

/**
 * Classify a batch expiry date relative to today.
 *
 * @return array{status:string, label:string, badge_class:string, days_left:int}
 */
function pharma_classify_expiry(string $expiryDate): array
{
    $todayTs = strtotime(date('Y-m-d'));
    $expTs   = strtotime($expiryDate);
    if (!$expTs) {
        return ['status' => 'ok', 'label' => 'Valid', 'badge_class' => 'bg-success-subtle text-success', 'days_left' => 9999];
    }
    $daysLeft = (int)floor(($expTs - $todayTs) / 86400);
    $critDays = pharma_critical_alert_days();
    $warnDays = pharma_expiry_alert_days();

    if ($daysLeft < 0) {
        return [
            'status'      => 'expired',
            'label'       => 'EXPIRED (' . abs($daysLeft) . 'd ago)',
            'badge_class' => 'bg-danger text-white',
            'days_left'   => $daysLeft,
        ];
    }
    if ($daysLeft === 0) {
        return [
            'status'      => 'expired',
            'label'       => 'EXPIRES TODAY',
            'badge_class' => 'bg-danger text-white',
            'days_left'   => 0,
        ];
    }
    if ($daysLeft <= $critDays) {
        return [
            'status'      => 'critical',
            'label'       => "Critical ({$daysLeft}d left)",
            'badge_class' => 'bg-warning text-dark border border-danger',
            'days_left'   => $daysLeft,
        ];
    }
    if ($daysLeft <= $warnDays) {
        return [
            'status'      => 'near_expiry',
            'label'       => "Near Exp ({$daysLeft}d)",
            'badge_class' => 'bg-warning-subtle text-warning-emphasis border border-warning',
            'days_left'   => $daysLeft,
        ];
    }
    return [
        'status'      => 'ok',
        'label'       => "Valid ({$daysLeft}d)",
        'badge_class' => 'bg-success-subtle text-success border border-success-subtle',
        'days_left'   => $daysLeft,
    ];
}

/**
 * Find or create a batch record inside product_batches.
 */
function pharma_resolve_or_create_batch(array $args): ?int
{
    $productId   = (int)($args['product_id'] ?? 0);
    $warehouseId = (int)($args['warehouse_id'] ?? 1);
    $batchNo     = strtoupper(trim((string)($args['batch_no'] ?? '')));
    $expiryDate  = trim((string)($args['expiry_date'] ?? ''));
    $mfgDate     = trim((string)($args['mfg_date'] ?? ''));

    if (!empty($args['batch_id'])) {
        $existing = db_fetch_one("SELECT id FROM product_batches WHERE id = ?", [(int)$args['batch_id']]);
        if ($existing) {
            return (int)$existing['id'];
        }
    }

    if ($productId <= 0 || $batchNo === '' || $expiryDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $expiryDate)) {
        return null;
    }
    if ($mfgDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $mfgDate)) {
        $mfgDate = '';
    }

    $existing = db_fetch_one("
        SELECT id FROM product_batches
        WHERE warehouse_id = ? AND product_id = ? AND batch_no = ? AND expiry_date = ?
        LIMIT 1
    ", [$warehouseId, $productId, $batchNo, $expiryDate]);

    if ($existing) {
        return (int)$existing['id'];
    }

    $purchaseRate = round((float)($args['purchase_rate'] ?? 0), 2);
    $saleRate     = round((float)($args['sale_rate'] ?? 0), 2);
    $mrpRate      = round((float)($args['mrp_rate'] ?? 0), 2);
    $grnId        = !empty($args['grn_id']) ? (int)$args['grn_id'] : null;
    $supplierId   = !empty($args['supplier_id']) ? (int)$args['supplier_id'] : null;

    $stmt = db()->prepare("
        INSERT INTO product_batches (
            warehouse_id, product_id, batch_no, mfg_date, expiry_date,
            purchase_rate, sale_rate, mrp_rate,
            saleable_qty, damaged_qty, expired_qty,
            grn_id, supplier_id, is_active, created_at
        ) VALUES (
            ?, ?, ?, ?, ?,
            ?, ?, ?,
            0, 0, 0,
            ?, ?, 1, NOW()
        )
    ");
    $stmt->execute([
        $warehouseId, $productId, $batchNo, $mfgDate !== '' ? $mfgDate : null, $expiryDate,
        $purchaseRate, $saleRate, $mrpRate,
        $grnId, $supplierId,
    ]);

    return (int)db()->lastInsertId();
}

/**
 * Fetch available batches for a product sorted in strict FEFO order (earliest expiry first).
 */
function pharma_get_product_batches(int $productId, int $warehouseId = 1, bool $onlySaleable = true): array
{
    if (!is_pharma_feature_enabled() || $productId <= 0) {
        return [];
    }

    $where = ["pb.product_id = ?", "pb.warehouse_id = ?", "pb.is_active = 1"];
    $params = [$productId, $warehouseId];
    if ($onlySaleable) {
        $where[] = "pb.saleable_qty > 0.001";
    } else {
        $where[] = "(pb.saleable_qty > 0.001 OR pb.damaged_qty > 0.001 OR pb.expired_qty > 0.001)";
    }

    $rows = db_fetch_all("
        SELECT pb.*, s.supplier_name
        FROM product_batches pb
        LEFT JOIN suppliers s ON s.id = pb.supplier_id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY pb.expiry_date ASC, pb.id ASC
    ", $params);

    foreach ($rows as &$r) {
        $cls = pharma_classify_expiry((string)$r['expiry_date']);
        $r['days_left']     = $cls['days_left'];
        $r['expiry_status'] = $cls['status'];
        $r['expiry_label']  = $cls['label'];
        $r['badge_class']   = $cls['badge_class'];
        $r['expiry_short']  = pharma_format_expiry((string)$r['expiry_date'], 'M-Y');
        $r['is_expired']    = ($cls['status'] === 'expired');
    }
    unset($r);

    return $rows;
}

/**
 * Check whether a selected batch is valid to bill under current client settings.
 *
 * @throws RuntimeException when expired batch is blocked by policy
 * @return array{batch:array, is_expired:bool, is_near_expiry:bool, warning:string}
 */
function pharma_validate_batch_for_sale(int $batchId, float $qtyNeeded = 0): array
{
    $batch = db_fetch_one("
        SELECT pb.*, p.product_name
        FROM product_batches pb
        JOIN products p ON p.id = pb.product_id
        WHERE pb.id = ?
    ", [$batchId]);

    if (!$batch) {
        throw new RuntimeException("Selected batch #{$batchId} not found.");
    }

    $cls = pharma_classify_expiry((string)$batch['expiry_date']);
    $isExpired = ($cls['status'] === 'expired');
    $isNear    = ($cls['status'] === 'critical' || $cls['status'] === 'near_expiry');

    if ($isExpired && pharma_expired_sale_policy() === 'block') {
        throw new RuntimeException(
            "Cannot bill expired medicine '{$batch['product_name']}' (Batch: {$batch['batch_no']}, Expired: "
            . format_date((string)$batch['expiry_date']) . "). Move it to Expired Stock or adjust Pharma settings if override is allowed."
        );
    }

    $warning = '';
    if ($isExpired) {
        $warning = "Expired batch billed ({$batch['batch_no']}, Exp: " . format_date((string)$batch['expiry_date']) . ")";
    } elseif ($isNear) {
        $warning = "Near-expiry batch ({$batch['batch_no']}, {$cls['days_left']} days left)";
    }

    return [
        'batch'          => $batch,
        'is_expired'     => $isExpired,
        'is_near_expiry' => $isNear,
        'warning'        => $warning,
    ];
}

/**
 * Deduct stock across FEFO batches when caller did not pick a specific batch_id.
 * Only touches product_batches; if product has no batches at all, returns [] safely.
 *
 * @return array{primary_batch_id:?int, primary_batch_no:?string, primary_expiry_date:?string, summary:string}
 */
function pharma_auto_allocate_batch_out(int $productId, int $warehouseId, float $qtyOut, string $condition = 'saleable', bool $ignoreExpiryBlock = false): array
{
    if (!is_pharma_feature_enabled() || $qtyOut <= 0) {
        return ['primary_batch_id' => null, 'primary_batch_no' => null, 'primary_expiry_date' => null, 'summary' => ''];
    }

    $col = ($condition === 'damaged') ? 'damaged_qty' : (($condition === 'expired') ? 'expired_qty' : 'saleable_qty');
    $batches = db_fetch_all("
        SELECT * FROM product_batches
        WHERE product_id = ? AND warehouse_id = ? AND {$col} > 0.001 AND is_active = 1
        ORDER BY expiry_date ASC, id ASC
    ", [$productId, $warehouseId]);

    if (empty($batches)) {
        return ['primary_batch_id' => null, 'primary_batch_no' => null, 'primary_expiry_date' => null, 'summary' => ''];
    }

    $today = date('Y-m-d');
    $blockExpired = ($condition === 'saleable') && !$ignoreExpiryBlock && (pharma_expired_sale_policy() === 'block');

    $eligible = [];
    foreach ($batches as $b) {
        if ($blockExpired && $b['expiry_date'] <= $today) {
            continue;
        }
        $eligible[] = $b;
    }

    if (empty($eligible) && $blockExpired) {
        $prodName = (string)db_fetch_val("SELECT product_name FROM products WHERE id = ?", [$productId]);
        throw new RuntimeException(
            "All batches in stock for '{$prodName}' are expired and blocked from billing under Pharmaceutical Settings."
        );
    }

    if (empty($eligible)) {
        $eligible = $batches;
    }

    $remaining = $qtyOut;
    $primary = null;
    $usedParts = [];
    $upd = db()->prepare("UPDATE product_batches SET {$col} = GREATEST(0, {$col} - ?), updated_at = NOW() WHERE id = ?");

    foreach ($eligible as $b) {
        if ($remaining <= 0.0001) {
            break;
        }
        $avail = (float)$b[$col];
        if ($avail <= 0) {
            continue;
        }
        $take = min($remaining, $avail);
        $upd->execute([$take, (int)$b['id']]);
        if ($primary === null) {
            $primary = $b;
        }
        $usedParts[] = $b['batch_no'] . ' (' . date('m/y', strtotime($b['expiry_date'])) . ')';
        $remaining -= $take;
    }

    // If saleable qty exceeded tracked batches slightly (legacy opening stock without batch), allow last batch/stock_balances to cover cleanly
    return [
        'primary_batch_id'    => $primary ? (int)$primary['id'] : null,
        'primary_batch_no'    => $primary ? (string)$primary['batch_no'] : null,
        'primary_expiry_date' => $primary ? (string)$primary['expiry_date'] : null,
        'summary'             => implode(', ', $usedParts),
    ];
}

/**
 * Sync batch table alongside record_stock_movement(). Called internally by record_stock_movement().
 *
 * @return array{batch_id:?int, batch_no:?string, expiry_date:?string, summary:string}
 */
function pharma_sync_batch_for_movement(array $data, float $netQty, float $unitCost, string $condition): array
{
    if (!is_pharma_feature_enabled()) {
        return ['batch_id' => null, 'batch_no' => null, 'expiry_date' => null, 'summary' => ''];
    }

    $productId   = (int)($data['product_id'] ?? 0);
    $warehouseId = (int)($data['warehouse_id'] ?? 1);
    $qtyIn       = (float)($data['qty_in'] ?? 0);
    $qtyOut      = (float)($data['qty_out'] ?? 0);
    $batchId     = !empty($data['batch_id']) ? (int)$data['batch_id'] : null;
    $batchNo     = trim((string)($data['batch_no'] ?? ''));
    $expiryDate  = trim((string)($data['expiry_date'] ?? ''));
    $ignoreBlock = !empty($data['allow_expired_batch']);

    $col = 'saleable_qty';
    if ($condition === 'damaged') {
        $col = 'damaged_qty';
    } elseif ($condition === 'expired') {
        $col = 'expired_qty';
    }

    // Incoming stock with explicit batch info
    if ($qtyIn > 0) {
        if (!$batchId && ($batchNo !== '' && $expiryDate !== '')) {
            $batchId = pharma_resolve_or_create_batch([
                'product_id'    => $productId,
                'warehouse_id'  => $warehouseId,
                'batch_no'      => $batchNo,
                'mfg_date'      => $data['mfg_date'] ?? '',
                'expiry_date'   => $expiryDate,
                'purchase_rate' => $unitCost,
                'sale_rate'     => $data['sale_rate'] ?? 0,
                'mrp_rate'      => $data['mrp_rate'] ?? 0,
                'grn_id'        => ($data['reference_type'] ?? '') === 'grn' ? ($data['reference_id'] ?? null) : null,
                'supplier_id'   => $data['supplier_id'] ?? null,
            ]);
        }

        if ($batchId) {
            $bRow = db_fetch_one("SELECT id, batch_no, expiry_date FROM product_batches WHERE id = ?", [$batchId]);
            if ($bRow) {
                db()->prepare("UPDATE product_batches SET {$col} = {$col} + ?, updated_at = NOW() WHERE id = ?")
                    ->execute([$qtyIn, $batchId]);
                return [
                    'batch_id'    => (int)$bRow['id'],
                    'batch_no'    => (string)$bRow['batch_no'],
                    'expiry_date' => (string)$bRow['expiry_date'],
                    'summary'     => $bRow['batch_no'] . ' (' . date('m/y', strtotime((string)$bRow['expiry_date'])) . ')',
                ];
            }
        }
        return ['batch_id' => null, 'batch_no' => $batchNo ?: null, 'expiry_date' => $expiryDate ?: null, 'summary' => ''];
    }

    // Outgoing stock
    if ($qtyOut > 0) {
        if (!$batchId && $batchNo !== '' && $expiryDate !== '') {
            $batchId = (int)db_fetch_val("
                SELECT id FROM product_batches
                WHERE warehouse_id = ? AND product_id = ? AND batch_no = ? AND expiry_date = ?
                LIMIT 1
            ", [$warehouseId, $productId, strtoupper($batchNo), $expiryDate]);
        }

        if ($batchId) {
            if ($condition === 'saleable' && !$ignoreBlock && in_array($data['movement_type'] ?? '', ['sales_dispatch'], true)) {
                pharma_validate_batch_for_sale($batchId, $qtyOut);
            }
            $bRow = db_fetch_one("SELECT id, batch_no, expiry_date FROM product_batches WHERE id = ?", [$batchId]);
            if ($bRow) {
                db()->prepare("UPDATE product_batches SET {$col} = GREATEST(0, {$col} - ?), updated_at = NOW() WHERE id = ?")
                    ->execute([$qtyOut, $batchId]);
                return [
                    'batch_id'    => (int)$bRow['id'],
                    'batch_no'    => (string)$bRow['batch_no'],
                    'expiry_date' => (string)$bRow['expiry_date'],
                    'summary'     => $bRow['batch_no'] . ' (' . date('m/y', strtotime((string)$bRow['expiry_date'])) . ')',
                ];
            }
        }

        if (pharma_fefo_auto_pick()) {
            return pharma_auto_allocate_batch_out($productId, $warehouseId, $qtyOut, $condition, $ignoreBlock);
        }
    }

    return ['batch_id' => null, 'batch_no' => null, 'expiry_date' => null, 'summary' => ''];
}

/**
 * Compute live Expiry & Batch Alerts for Dashboard, Topbar, Reports, and Mobile Android Notifications.
 */
function pharma_get_expiry_alerts(int $warehouseId = 0, ?int $alertDays = null): array
{
    if (!is_pharma_feature_enabled()) {
        return [
            'enabled' => false,
            'counts'  => [
                'expired_batches'      => 0,
                'expired_qty'          => 0.0,
                'expired_value'        => 0.0,
                'critical_batches'     => 0,
                'near_expiry_batches'  => 0,
                'quarantined_batches'  => 0,
                'quarantined_qty'      => 0.0,
                'total_alert_batches'  => 0,
            ],
            'items' => [],
        ];
    }

    $warnDays = $alertDays ?? pharma_expiry_alert_days();
    $critDays = pharma_critical_alert_days();
    $today    = date('Y-m-d');
    $critDate = date('Y-m-d', strtotime("+{$critDays} days"));
    $warnDate = date('Y-m-d', strtotime("+{$warnDays} days"));

    $whFilter = $warehouseId > 0 ? " AND pb.warehouse_id = ?" : "";
    $params   = $warehouseId > 0 ? [$warehouseId, $warnDate] : [$warnDate];

    $rows = db_fetch_all("
        SELECT
            pb.*,
            p.product_name, p.product_code, p.generic_name, p.rack_location,
            p.carton_qty, p.pack_qty, p.purchase_rate, p.purchase_piece_rate,
            w.warehouse_name,
            s.supplier_name,
            DATEDIFF(pb.expiry_date, CURDATE()) AS days_left
        FROM product_batches pb
        JOIN products p ON p.id = pb.product_id AND p.is_deleted = 0
        LEFT JOIN warehouses w ON w.id = pb.warehouse_id
        LEFT JOIN suppliers s ON s.id = pb.supplier_id
        WHERE pb.is_active = 1
          AND pb.saleable_qty > 0.001
          {$whFilter}
          AND pb.expiry_date <= ?
        ORDER BY pb.expiry_date ASC, pb.saleable_qty DESC
        LIMIT 250
    ", $params);

    $counts = [
        'expired_batches'     => 0,
        'expired_qty'         => 0.0,
        'expired_value'       => 0.0,
        'critical_batches'    => 0,
        'near_expiry_batches' => 0,
        'quarantined_batches' => 0,
        'quarantined_qty'     => 0.0,
        'total_alert_batches' => 0,
    ];

    $quarParams = $warehouseId > 0 ? [$warehouseId] : [];
    $qRow = db_fetch_one("
        SELECT COUNT(*) AS cnt, COALESCE(SUM(pb.expired_qty), 0) AS qty
        FROM product_batches pb
        JOIN products p ON p.id = pb.product_id AND p.is_deleted = 0
        WHERE pb.expired_qty > 0.001" . ($warehouseId > 0 ? " AND pb.warehouse_id = ?" : ""),
        $quarParams
    ) ?: [];
    $counts['quarantined_batches'] = (int)($qRow['cnt'] ?? 0);
    $counts['quarantined_qty']     = round((float)($qRow['qty'] ?? 0), 2);

    $items = [];
    foreach ($rows as $r) {
        $daysLeft = (int)$r['days_left'];
        $qty = (float)$r['saleable_qty'];
        $pieceCost = (float)$r['purchase_rate'] > 0 ? (float)$r['purchase_rate'] : (float)$r['purchase_piece_rate'];
        if ($pieceCost <= 0 && (float)$r['carton_qty'] * (float)$r['pack_qty'] > 0 && (float)$r['purchase_rate'] > 0) {
            $pieceCost = (float)$r['purchase_rate'];
        }
        $val = round($qty * $pieceCost, 2);

        $cls = pharma_classify_expiry((string)$r['expiry_date']);
        if ($cls['status'] === 'expired') {
            $counts['expired_batches']++;
            $counts['expired_qty']   += $qty;
            $counts['expired_value'] += $val;
        } elseif ($cls['status'] === 'critical') {
            $counts['critical_batches']++;
        } else {
            $counts['near_expiry_batches']++;
        }
        $counts['total_alert_batches']++;

        $r['expiry_status'] = $cls['status'];
        $r['expiry_label']  = $cls['label'];
        $r['badge_class']   = $cls['badge_class'];
        $r['est_value']     = $val;
        $items[] = $r;
    }

    $counts['expired_qty']   = round($counts['expired_qty'], 2);
    $counts['expired_value'] = round($counts['expired_value'], 2);

    return [
        'enabled'       => true,
        'alert_days'    => $warnDays,
        'critical_days' => $critDays,
        'today'         => $today,
        'crit_date'     => $critDate,
        'warn_date'     => $warnDate,
        'counts'        => $counts,
        'items'         => $items,
    ];
}

/**
 * Atomically move expired batch saleable stock into `expired_qty` quarantine bucket
 * (both in product_batches and stock_balances via double-leg stock_movements).
 */
function pharma_quarantine_expired_batch(int $batchId, string $note = ''): array
{
    if (!is_pharma_feature_enabled()) {
        throw new RuntimeException('Pharmaceutical mode is not enabled.');
    }

    $batch = db_fetch_one("
        SELECT pb.*, p.product_name, p.purchase_piece_rate, p.purchase_rate, p.carton_qty, p.pack_qty
        FROM product_batches pb
        JOIN products p ON p.id = pb.product_id
        WHERE pb.id = ?
    ", [$batchId]);
    if (!$batch) {
        throw new RuntimeException('Batch not found.');
    }

    $qty = (float)$batch['saleable_qty'];
    if ($qty <= 0.001) {
        throw new RuntimeException('Batch has no remaining saleable stock to quarantine.');
    }

    $ratios = get_product_packaging_ratios($batch);
    $pieceCost = (float)$batch['purchase_rate'] > 0
        ? (float)$batch['purchase_rate']
        : ((float)$batch['purchase_piece_rate'] > 0 ? (float)$batch['purchase_piece_rate'] : 0.0);
    $totalCost = round($qty * $pieceCost, 2);
    $labelNote = $note !== '' ? " - {$note}" : '';
    $remark    = "Expired quarantine: Batch {$batch['batch_no']} (Exp: {$batch['expiry_date']}){$labelNote}";

    $startedTx = !db()->inTransaction();
    if ($startedTx) {
        db()->beginTransaction();
    }
    try {
        // 1. Subtract from saleable_qty (both stock_balances and this batch)
        record_stock_movement([
            'product_id'          => (int)$batch['product_id'],
            'warehouse_id'        => (int)$batch['warehouse_id'],
            'movement_type'       => 'stock_adjustment_sub',
            'reference_type'      => 'adjustment',
            'reference_id'        => $batchId,
            'qty_in'              => 0,
            'qty_out'             => $qty,
            'unit_cost'           => $pieceCost,
            'total_cost'          => $totalCost,
            'remarks'             => $remark . ' [Out of Saleable]',
            'condition_type'      => 'saleable',
            'batch_id'            => $batchId,
            'batch_no'            => $batch['batch_no'],
            'expiry_date'         => $batch['expiry_date'],
            'allow_expired_batch' => true,
        ]);

        // 2. Add to expired_qty (both stock_balances and this batch)
        record_stock_movement([
            'product_id'          => (int)$batch['product_id'],
            'warehouse_id'        => (int)$batch['warehouse_id'],
            'movement_type'       => 'stock_adjustment_add',
            'reference_type'      => 'adjustment',
            'reference_id'        => $batchId,
            'qty_in'              => $qty,
            'qty_out'             => 0,
            'unit_cost'           => $pieceCost,
            'total_cost'          => $totalCost,
            'remarks'             => $remark . ' [Moved to Expired]',
            'condition_type'      => 'expired',
            'batch_id'            => $batchId,
            'batch_no'            => $batch['batch_no'],
            'expiry_date'         => $batch['expiry_date'],
        ]);

        if (function_exists('log_audit')) {
            log_audit('quarantine_expired_batch', 'product_batches', (string)$batchId, $remark . " ({$qty} pcs)");
        }
        if ($startedTx) {
            db()->commit();
        }
    } catch (Throwable $e) {
        if ($startedTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }

    return [
        'batch_id'     => $batchId,
        'product_name' => $batch['product_name'],
        'batch_no'     => $batch['batch_no'],
        'qty_moved'    => $qty,
    ];
}

/**
 * Generate the next sequential unique uppercase code not present in $usedCodes.
 *
 * @param array<string, bool> $usedCodes Lowercased code set updated by reference.
 */
function pharma_next_unique_code(string $prefix, array &$usedCodes, int &$seq, int $padLen = 4, int $maxLen = 20): string
{
    do {
        $code = substr($prefix . str_pad((string)$seq, $padLen, '0', STR_PAD_LEFT), 0, $maxLen);
        $seq++;
    } while (isset($usedCodes[strtolower($code)]));
    $usedCodes[strtolower($code)] = true;
    return $code;
}

/**
 * Import the bundled Pakistan 3,050 Medicines catalog into `products` (only when Pharma Mode is ON).
 * Idempotent & duplicate-safe: matches by barcode or exact product_name.
 *
 * @return array{inserted:int, updated:int, categories_created:int, brands_created:int, units_created:int, total_read:int}
 */
function pharma_import_pakistan_medicines(int $limit = 0): array
{
    if (!is_pharma_feature_enabled()) {
        throw new RuntimeException('Enable pharma_mode in system_features before loading the preloaded medicine catalog.');
    }

    $seedFile = BASE_PATH . '/database/seeds/pakistan_3000_medicines.json';
    if (!file_exists($seedFile)) {
        throw new RuntimeException('Medicine catalog file not found at database/seeds/pakistan_3000_medicines.json');
    }

    $raw = json_decode((string)file_get_contents($seedFile), true);
    $medicines = is_array($raw['medicines'] ?? null) ? $raw['medicines'] : (is_array($raw) ? $raw : []);
    if (empty($medicines)) {
        throw new RuntimeException('Medicine catalog JSON is empty or invalid.');
    }
    if ($limit > 0) {
        $medicines = array_slice($medicines, 0, $limit);
    }

    $pdo = db();
    $startedTx = !$pdo->inTransaction();
    if ($startedTx) {
        $pdo->beginTransaction();
    }

    try {
        // Cache existing categories, brands, units, and all occupied UNIQUE codes (including soft-deleted rows)
        $catMap = [];
        $usedCatCodes = [];
        foreach ($pdo->query("SELECT id, category_code, category_name, is_deleted FROM product_categories")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            if (!empty($c['category_code'])) {
                $usedCatCodes[strtolower(trim((string)$c['category_code']))] = true;
            }
            if ((int)$c['is_deleted'] === 0) {
                $catMap[strtolower(trim((string)$c['category_name']))] = (int)$c['id'];
            }
        }
        $brandMap = [];
        $usedBrandCodes = [];
        foreach ($pdo->query("SELECT id, brand_code, brand_name, is_deleted FROM brands")->fetchAll(PDO::FETCH_ASSOC) as $b) {
            if (!empty($b['brand_code'])) {
                $usedBrandCodes[strtolower(trim((string)$b['brand_code']))] = true;
            }
            if ((int)$b['is_deleted'] === 0) {
                $brandMap[strtolower(trim((string)$b['brand_name']))] = (int)$b['id'];
            }
        }
        $unitMap = [];
        $usedUnitCodes = [];
        foreach ($pdo->query("SELECT id, unit_name, unit_code, symbol, is_deleted FROM units")->fetchAll(PDO::FETCH_ASSOC) as $u) {
            if (!empty($u['unit_code'])) {
                $usedUnitCodes[strtolower(trim((string)$u['unit_code']))] = true;
            }
            if ((int)$u['is_deleted'] === 0) {
                $unitMap[strtolower(trim((string)$u['unit_name']))] = (int)$u['id'];
                $unitMap[strtolower(trim((string)$u['unit_code']))] = (int)$u['id'];
                $unitMap[strtolower(trim((string)$u['symbol']))]    = (int)$u['id'];
            }
        }

        $existingByBarcode = [];
        $existingByName    = [];
        $usedProdCodes     = [];
        foreach ($pdo->query("SELECT id, product_code, barcode, product_name, is_deleted FROM products")->fetchAll(PDO::FETCH_ASSOC) as $p) {
            if (!empty($p['product_code'])) {
                $usedProdCodes[strtolower(trim((string)$p['product_code']))] = true;
            }
            if ((int)$p['is_deleted'] === 0) {
                if (!empty($p['barcode'])) {
                    $existingByBarcode[trim((string)$p['barcode'])] = (int)$p['id'];
                }
                $existingByName[strtolower(trim((string)$p['product_name']))] = (int)$p['id'];
            }
        }

        $catSeq = 1;
        $brandSeq = 1;
        $unitSeq = 1;
        $prodSeq = (int)$pdo->query("SELECT COUNT(*) FROM products")->fetchColumn() + 1;

        $insCat   = $pdo->prepare("INSERT INTO product_categories (category_code, category_name, description, is_active, created_at) VALUES (?, ?, 'Pharma Medicine Category', 1, NOW())");
        $insBrand = $pdo->prepare("INSERT INTO brands (brand_code, brand_name, description, is_active, created_at) VALUES (?, ?, 'Pharmaceutical Manufacturer', 1, NOW())");
        $insUnit  = $pdo->prepare("INSERT INTO units (unit_code, unit_name, symbol, is_active, created_at) VALUES (?, ?, ?, 1, NOW())");

        $insProd = $pdo->prepare("
            INSERT INTO products (
                product_code, barcode, product_name, generic_name, category_id, brand_id, base_unit_id,
                carton_qty, pack_qty, packing_description, rack_location,
                is_narcotic, rx_required, dosage_info, side_effects,
                min_stock_level, description, is_active, created_at
            ) VALUES (
                ?, ?, ?, ?, ?, ?, ?,
                1.00, ?, ?, ?,
                ?, ?, ?, ?,
                ?, ?, 1, NOW()
            )
        ");

        $updProd = $pdo->prepare("
            UPDATE products
            SET generic_name = COALESCE(NULLIF(generic_name, ''), ?),
                brand_id = COALESCE(brand_id, ?),
                rack_location = COALESCE(NULLIF(rack_location, ''), ?),
                is_narcotic = GREATEST(is_narcotic, ?),
                rx_required = GREATEST(rx_required, ?),
                dosage_info = COALESCE(NULLIF(dosage_info, ''), ?),
                side_effects = COALESCE(NULLIF(side_effects, ''), ?)
            WHERE id = ?
        ");

        $inserted = 0;
        $updated  = 0;
        $catsCreated = 0;
        $brandsCreated = 0;
        $unitsCreated = 0;

        foreach ($medicines as $m) {
            $name = trim((string)($m['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $generic      = trim((string)($m['generic'] ?? ''));
            $catName      = trim((string)($m['category'] ?? 'General Medicines'));
            $mfgName      = trim((string)($m['manufacturer'] ?? 'General Pharma'));
            $barcode      = trim((string)($m['barcode'] ?? ''));
            $rack         = trim((string)($m['rack'] ?? ''));
            $unitType     = trim((string)($m['unit_type'] ?? 'Box'));
            $unitsPerBox  = max(1, (int)($m['units_per_box'] ?? 1));
            $unitName     = trim((string)($m['unit_name'] ?? 'Piece'));
            $minStock     = max(0, (float)($m['min_stock'] ?? 10));
            $isNarcotic   = !empty($m['is_narcotic']) ? 1 : 0;
            $rxRequired   = !empty($m['rx_required']) ? 1 : 0;
            $dosage       = mb_substr(trim((string)($m['dosage'] ?? '')), 0, 250);
            $sideEffects  = mb_substr(trim((string)($m['side_effects'] ?? '')), 0, 250);

            $catKey = strtolower($catName);
            if (!isset($catMap[$catKey])) {
                $catCode = pharma_next_unique_code('PCAT-', $usedCatCodes, $catSeq, 4, 20);
                $insCat->execute([$catCode, $catName]);
                $catMap[$catKey] = (int)$pdo->lastInsertId();
                $catsCreated++;
            }
            $catId = $catMap[$catKey];

            $brandKey = strtolower($mfgName);
            if (!isset($brandMap[$brandKey])) {
                $brandCode = pharma_next_unique_code('PBRD-', $usedBrandCodes, $brandSeq, 4, 20);
                $insBrand->execute([$brandCode, $mfgName]);
                $brandMap[$brandKey] = (int)$pdo->lastInsertId();
                $brandsCreated++;
            }
            $brandId = $brandMap[$brandKey];

            $unitKey = strtolower($unitName);
            if (!isset($unitMap[$unitKey])) {
                $uCode = strtoupper(preg_replace('/[^A-Z0-9]/i', '', substr($unitName, 0, 6))) ?: 'UNIT';
                $sym   = substr($unitName, 0, 10);
                $chkCode = $uCode;
                if (isset($usedUnitCodes[strtolower($chkCode)])) {
                    $chkCode = pharma_next_unique_code(substr($uCode, 0, 4) . '-', $usedUnitCodes, $unitSeq, 2, 20);
                } else {
                    $usedUnitCodes[strtolower($chkCode)] = true;
                }
                $insUnit->execute([$chkCode, $unitName, $sym]);
                $newUid = (int)$pdo->lastInsertId();
                $unitMap[$unitKey] = $newUid;
                $unitMap[strtolower($chkCode)] = $newUid;
                $unitsCreated++;
            }
            $baseUnitId = $unitMap[$unitKey];

            $nameKey = strtolower($name);
            $existingId = ($barcode !== '' && isset($existingByBarcode[$barcode]))
                ? $existingByBarcode[$barcode]
                : ($existingByName[$nameKey] ?? 0);

            if ($existingId > 0) {
                $updProd->execute([$generic, $brandId, $rack, $isNarcotic, $rxRequired, $dosage, $sideEffects, $existingId]);
                $updated++;
                continue;
            }

            $prodCode = pharma_next_unique_code('PHM-', $usedProdCodes, $prodSeq, 5, 30);
            $packDesc = "1 {$unitType} x {$unitsPerBox} {$unitName}";
            $descText = trim(($generic !== '' ? "Generic: {$generic}. " : '') . ($mfgName !== '' ? "Mfg: {$mfgName}." : ''));

            $insProd->execute([
                $prodCode,
                $barcode !== '' ? $barcode : $prodCode,
                $name,
                $generic !== '' ? $generic : null,
                $catId,
                $brandId,
                $baseUnitId,
                (float)$unitsPerBox,
                $packDesc,
                $rack !== '' ? $rack : null,
                $isNarcotic,
                $rxRequired,
                $dosage !== '' ? $dosage : null,
                $sideEffects !== '' ? $sideEffects : null,
                $minStock,
                $descText,
            ]);
            $newPid = (int)$pdo->lastInsertId();
            if ($barcode !== '') {
                $existingByBarcode[$barcode] = $newPid;
            }
            $existingByName[$nameKey] = $newPid;
            $inserted++;
        }

        if (function_exists('update_setting')) {
            update_setting('pharma_catalog_seeded', '1', 'pharma');
        }
        if (function_exists('log_audit')) {
            log_audit('pharma_catalog_import', 'products', '0', "Loaded Pakistan medicines catalog: {$inserted} inserted, {$updated} updated");
        }

        if ($startedTx) {
            $pdo->commit();
        }

        return [
            'total_read'         => count($medicines),
            'inserted'           => $inserted,
            'updated'            => $updated,
            'categories_created' => $catsCreated,
            'brands_created'     => $brandsCreated,
            'units_created'      => $unitsCreated,
        ];
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Ensure standard pharmaceutical packaging & dosage units exist in `units` when Pharma Mode is ON.
 * Idempotent & duplicate-safe; does nothing when pharma_mode is off.
 *
 * @return array{created:int, units:array<string,int>}
 */
function pharma_ensure_default_units(): array
{
    if (!is_pharma_feature_enabled()) {
        return ['created' => 0, 'units' => []];
    }

    static $ranThisRequest = false;
    $defs = [
        ['BOX',     'Box',            'Box'],
        ['STRIP',   'Strip',          'Strip'],
        ['BTL',     'Bottle',         'Btl'],
        ['TAB',     'Tablet',         'Tab'],
        ['CAP',     'Capsule',        'Cap'],
        ['VIAL',    'Vial',           'Vial'],
        ['AMP',     'Ampoule',        'Amp'],
        ['TUBE',    'Tube',           'Tube'],
        ['SACHET',  'Sachet',         'Sachet'],
        ['INHALER', 'Inhaler',        'Inh'],
        ['DROPS',   'Drops',          'Drop'],
        ['PATCH',   'Patch',          'Patch'],
        ['SYR',     'Syrup',          'Syr'],
    ];

    $pdo = db();
    $existingByCode = [];
    $existingByName = [];
    foreach ($pdo->query("SELECT id, unit_code, unit_name FROM units WHERE is_deleted = 0")->fetchAll(PDO::FETCH_ASSOC) as $u) {
        $existingByCode[strtoupper(trim((string)$u['unit_code']))] = (int)$u['id'];
        $existingByName[strtolower(trim((string)$u['unit_name']))] = (int)$u['id'];
    }

    $created = 0;
    if (!$ranThisRequest) {
        $ins = $pdo->prepare("INSERT IGNORE INTO units (unit_code, unit_name, symbol, is_active, created_at) VALUES (?, ?, ?, 1, NOW())");
        foreach ($defs as [$code, $name, $sym]) {
            if (!isset($existingByCode[$code]) && !isset($existingByName[strtolower($name)])) {
                $ins->execute([$code, $name, $sym]);
                if ($pdo->lastInsertId()) {
                    $newId = (int)$pdo->lastInsertId();
                    $existingByCode[$code] = $newId;
                    $existingByName[strtolower($name)] = $newId;
                    $created++;
                }
            }
        }
        $ranThisRequest = true;
    }

    return ['created' => $created, 'units' => $existingByName];
}

/**
 * Resolve Pharma-aware packaging tier labels (major / mid / base) for a product.
 * In FMCG mode (pharma_mode = off), strictly returns standard Ctn / Pck / Pcs.
 *
 * @return array{major:string, mid:string, base:string, is_divisible:bool}
 */
function pharma_product_unit_labels(array $product): array
{
    $pcsPerPack = (float)($product['pack_qty'] ?? 1);
    if (!is_pharma_feature_enabled()) {
        return [
            'major'        => 'Ctn',
            'mid'          => 'Pck',
            'base'         => 'Pcs',
            'is_divisible' => ($pcsPerPack > 1.0),
        ];
    }

    $rawUnit  = strtolower(trim((string)($product['unit_symbol'] ?? $product['unit_name'] ?? '')));
    $packDesc = strtolower(trim((string)($product['packing_description'] ?? '')));

    $shortMap = [
        'tablet' => 'Tab', 'tab' => 'Tab', 'tablets' => 'Tab',
        'capsule' => 'Cap', 'cap' => 'Cap', 'capsules' => 'Cap',
        'bottle' => 'Btl', 'btl' => 'Btl', 'syrup' => 'Btl', 'syr' => 'Btl', 'suspension' => 'Btl',
        'vial' => 'Vial', 'injection' => 'Vial', 'inj' => 'Vial',
        'ampoule' => 'Amp', 'amp' => 'Amp',
        'tube' => 'Tube', 'cream' => 'Tube', 'ointment' => 'Tube', 'gel' => 'Tube',
        'sachet' => 'Sachet',
        'inhaler' => 'Inh', 'inh' => 'Inh',
        'drop' => 'Drop', 'drops' => 'Drop',
        'patch' => 'Patch',
        'strip' => 'Strip',
        'box' => 'Box',
    ];

    $baseShort = $shortMap[$rawUnit] ?? ($rawUnit !== '' ? ucfirst(substr($rawUnit, 0, 6)) : 'Unit');
    $singleUnitTypes = ['Btl', 'Vial', 'Amp', 'Tube', 'Sachet', 'Inh', 'Drop', 'Patch'];

    // Single-unit items (Syrup Bottles, Vials, Tubes, Drops) where pack_qty <= 1
    if ($pcsPerPack <= 1.0 && in_array($baseShort, $singleUnitTypes, true)) {
        return [
            'major'        => str_contains($packDesc, 'box') ? 'Box' : 'Ctn',
            'mid'          => $baseShort,
            'base'         => $baseShort,
            'is_divisible' => false,
        ];
    }

    // Divisible tablets/capsules/strips/boxes
    $major = (str_contains($packDesc, 'ctn') || str_contains($packDesc, 'carton')) ? 'Ctn' : 'Box';
    $mid   = (str_contains($packDesc, 'box') && str_contains($packDesc, 'ctn')) ? 'Box' : 'Strip';
    if ($baseShort === 'Unit' || $baseShort === 'Pcs' || $baseShort === 'Box' || $baseShort === 'Strip') {
        $baseShort = str_contains($packDesc, 'cap') ? 'Cap' : 'Tab';
    }

    return [
        'major'        => $major,
        'mid'          => $mid,
        'base'         => $baseShort,
        'is_divisible' => ($pcsPerPack > 1.0),
    ];
}

/**
 * Format product base stock using Pharma-aware unit labels when Pharma Mode is ON.
 */
function pharma_breakdown_product_stock(float $totalBasePieces, array $product): array
{
    $packsPerCtn = (float)($product['carton_qty'] ?? 1) > 0 ? (float)$product['carton_qty'] : 1.0;
    $pcsPerPack  = (float)($product['pack_qty'] ?? 1) > 0 ? (float)$product['pack_qty'] : 1.0;
    $lbl = pharma_product_unit_labels($product);
    return breakdown_base_pieces($totalBasePieces, $packsPerCtn, $pcsPerPack, $lbl['major'], $lbl['mid'], $lbl['base']);
}
