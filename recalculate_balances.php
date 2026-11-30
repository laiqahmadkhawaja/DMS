<?php
/**
 * DMS - Recalculate All Customer Balances
 * Safe admin tool: reads journal entries, recalculates each customer balance from scratch
 * Run via browser or CLI: php recalculate_balances.php
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/config/config.php';
require_once INCLUDES_PATH . '/accounting_functions.php';

// If run via browser, require login
if (php_sapi_name() !== 'cli') {
    require_once INCLUDES_PATH . '/auth.php';
    require_login();
    $user = current_user();
    if (($user['role'] ?? '') !== 'admin') {
        die('<h3 style="color:red">Admin access required</h3>');
    }
    echo '<html><head><title>Recalculate Balances</title><style>body{font-family:monospace;padding:20px;background:#1a1a2e;color:#eee} .ok{color:#4ade80} .fix{color:#f59e0b} .err{color:#ef4444} h2{color:#60a5fa} table{border-collapse:collapse;margin:10px 0} td,th{border:1px solid #444;padding:4px 10px;text-align:right} th{background:#333}</style></head><body>';
    echo '<h2>🔄 Customer Balance Recalculation</h2><pre>';
}

$customers = db_fetch_all("SELECT id, shop_name, customer_code, current_balance, opening_balance FROM customers WHERE is_deleted = 0 ORDER BY id");

$fixed = 0;
$total = count($customers);
$backup = [];

echo "Starting balance audit for {$total} customers...\n\n";

foreach ($customers as $c) {
    $cid = (int)$c['id'];
    $storedBefore = (float)$c['current_balance'];
    
    // Recalculate using the authoritative function
    $calculated = recalculate_customer_balance($cid);
    
    if (abs($calculated - $storedBefore) > 0.01) {
        $fixed++;
        $diff = round($calculated - $storedBefore, 2);
        echo "✏️  FIXED: {$c['customer_code']} - {$c['shop_name']}\n";
        echo "    Was: Rs. " . number_format($storedBefore, 2) . " → Now: Rs. " . number_format($calculated, 2) . " (Diff: {$diff})\n\n";
        $backup[] = [
            'id' => $cid,
            'code' => $c['customer_code'],
            'name' => $c['shop_name'],
            'old_balance' => $storedBefore,
            'new_balance' => $calculated,
            'difference' => $diff
        ];
    }
}

echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━\n";
echo "Total Customers Checked: {$total}\n";
echo "Balances Corrected: {$fixed}\n";

if ($fixed === 0) {
    echo "\n✅ All customer balances are correct!\n";
} else {
    echo "\n⚠️  {$fixed} customer balances were recalculated and updated.\n";
    echo "\nBackup of changes:\n";
    echo str_pad('Code', 14) . str_pad('Customer', 30) . str_pad('Old Balance', 15) . str_pad('New Balance', 15) . "Diff\n";
    echo str_repeat('─', 85) . "\n";
    foreach ($backup as $b) {
        echo str_pad($b['code'], 14) . str_pad($b['name'], 30) . str_pad(number_format($b['old_balance'], 2), 15) . str_pad(number_format($b['new_balance'], 2), 15) . $b['difference'] . "\n";
    }
}

echo "\n\nStarting GL account balance audit...\n\n";
$accounts = db_fetch_all("SELECT id, account_code, account_name, current_balance FROM accounts ORDER BY account_code ASC");
$accFixed = 0;
foreach ($accounts as $acc) {
    $oldAcc = (float)$acc['current_balance'];
    $newAcc = recalculate_account_balance((int)$acc['id']);
    if (abs($newAcc - $oldAcc) > 0.01) {
        $accFixed++;
        echo "✏️  FIXED ACCOUNT: {$acc['account_code']} - {$acc['account_name']}\n";
        echo "    Was: Rs. " . number_format($oldAcc, 2) . " → Now: Rs. " . number_format($newAcc, 2) . "\n\n";
    }
}
echo "GL Accounts Checked: " . count($accounts) . " | Corrected: {$accFixed}\n";

if (php_sapi_name() !== 'cli') {
    echo '</pre>';
    echo '<p style="margin-top:20px"><a href="' . APP_URL . '/modules/customers/statement.php?view=parties_credit" style="color:#60a5fa">← Back to Parties Credit</a></p>';
    echo '</body></html>';
}
