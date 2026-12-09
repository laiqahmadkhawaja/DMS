<?php
/**
 * Migration: Clean up fabricated sales_return_items and unverified stock_movements
 * generated for unsettled route settlement return stubs (including unverified
 * movements left behind on already-settled returns), and recalculate affected
 * product stock_balances.
 */

if (!defined('DMS_RUNNING')) {
    define('DMS_RUNNING', true);
}
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/inventory_functions.php';

try {
    echo "Running migration: Clean unsettled settlement return stubs & unverified movements...\n";
    db()->beginTransaction();

    $pendingReturnIds = db_fetch_all("
        SELECT id
        FROM sales_returns
        WHERE stock_settled = 0
    ");
    $pendingIds = array_map(fn($r) => (int)$r['id'], $pendingReturnIds);

    $affectedPairsMap = [];
    $deletedItems = 0;
    $deletedPendingMovements = 0;

    if (!empty($pendingIds)) {
        $placeholders = implode(',', array_fill(0, count($pendingIds), '?'));

        $pendingPairs = db_fetch_all("
            SELECT DISTINCT product_id, warehouse_id
            FROM stock_movements
            WHERE reference_type = 'sales_return'
              AND reference_id IN ($placeholders)
        ", $pendingIds);
        foreach ($pendingPairs as $p) {
            $k = (int)$p['product_id'] . ':' . (int)($p['warehouse_id'] ?: 1);
            $affectedPairsMap[$k] = [(int)$p['product_id'], (int)($p['warehouse_id'] ?: 1)];
        }

        $stmtDelItems = db()->prepare("DELETE FROM sales_return_items WHERE sales_return_id IN ($placeholders)");
        $stmtDelItems->execute($pendingIds);
        $deletedItems = $stmtDelItems->rowCount();

        $stmtDelMovements = db()->prepare("
            DELETE FROM stock_movements
            WHERE reference_type = 'sales_return'
              AND reference_id IN ($placeholders)
        ");
        $stmtDelMovements->execute($pendingIds);
        $deletedPendingMovements = $stmtDelMovements->rowCount();
    }

    // Also remove any leftover "(Unverified item check-in)" movements left on already-settled returns
    $unverifiedPairs = db_fetch_all("
        SELECT DISTINCT product_id, warehouse_id
        FROM stock_movements
        WHERE reference_type = 'sales_return'
          AND remarks LIKE '%(Unverified item check-in)%'
    ");
    foreach ($unverifiedPairs as $p) {
        $k = (int)$p['product_id'] . ':' . (int)($p['warehouse_id'] ?: 1);
        $affectedPairsMap[$k] = [(int)$p['product_id'], (int)($p['warehouse_id'] ?: 1)];
    }

    $stmtDelUnverified = db()->prepare("
        DELETE FROM stock_movements
        WHERE reference_type = 'sales_return'
          AND remarks LIKE '%(Unverified item check-in)%'
    ");
    $stmtDelUnverified->execute();
    $deletedUnverifiedMovements = $stmtDelUnverified->rowCount();

    foreach ($affectedPairsMap as [$pid, $wid]) {
        recalculate_stock_balance($pid, $wid);
    }

    db()->commit();

    echo "  [+] Pending unsettled stubs checked: " . count($pendingIds) . "\n";
    echo "  [+] Stub sales_return_items removed: {$deletedItems}\n";
    echo "  [+] Pending-stub stock_movements removed: {$deletedPendingMovements}\n";
    echo "  [+] Residual unverified stock_movements removed: {$deletedUnverifiedMovements}\n";
    echo "  [+] Product warehouse balances recalculated: " . count($affectedPairsMap) . "\n";
    echo "Migration completed successfully!\n";
} catch (Exception $e) {
    if (db()->inTransaction()) {
        db()->rollBack();
    }
    echo "Migration Error: " . $e->getMessage() . "\n";
    exit(1);
}
