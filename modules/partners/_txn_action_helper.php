<?php
/**
 * DMS - Distribution Management System
 * Shared UI helper for Partner Khata transaction action buttons (Delete / Linked Expense)
 */

if (!defined('DMS_RUNNING')) {
    exit('Direct access not permitted.');
}

/**
 * Render the Action cell content for a partner_transactions row.
 *
 * @param array  $txn      Row from partner_transactions
 * @param string $returnTo Relative partner page + query string (e.g. 'index.php')
 * @return string HTML
 */
function render_partner_txn_action_cell(array $txn, string $returnTo = 'index.php'): string {
    if (!function_exists('has_permission') || !has_permission('partners_manage')) {
        return '<span class="text-muted small">—</span>';
    }

    $txnId = (int)($txn['id'] ?? 0);
    if ($txnId <= 0) {
        return '<span class="text-muted small">—</span>';
    }

    if (($txn['reference_type'] ?? '') === 'expense' && !empty($txn['reference_id'])) {
        $expId = (int)$txn['reference_id'];
        return '<a href="' . APP_URL . '/modules/expenses/view.php?id=' . $expId . '" '
            . 'class="btn btn-xs btn-outline-secondary py-0 px-2" '
            . 'title="Linked to Daily Expense — edit or delete from Daily Expenses">'
            . '<i class="bi bi-receipt"></i></a>';
    }

    $txnNo = (string)($txn['transaction_number'] ?? '');
    $amt   = max((float)($txn['debit'] ?? 0), (float)($txn['credit'] ?? 0));
    $amtText = function_exists('format_currency') ? format_currency($amt) : number_format($amt, 2);
    $dateText = function_exists('format_date') && !empty($txn['transaction_date'])
        ? format_date($txn['transaction_date'])
        : (string)($txn['transaction_date'] ?? '');

    $extraNote = (($txn['transaction_type'] ?? '') === 'inter_settlement')
        ? ' Both partners\' paired settlement entries will be removed and balances recalculated.'
        : ' Partner balance, all subsequent running balances, and any linked Cash/GL voucher will roll back automatically.';

    $confirmMsg = "Delete {$txnNo} ({$amtText} on {$dateText})?{$extraNote}";
    $confirmAttr = htmlspecialchars(json_encode($confirmMsg, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
    $returnAttr  = htmlspecialchars($returnTo, ENT_QUOTES, 'UTF-8');

    return '<form method="POST" action="action.php" class="d-inline" '
        . 'onsubmit="return confirm(' . $confirmAttr . ')">'
        . '<input type="hidden" name="action" value="delete_transaction">'
        . '<input type="hidden" name="txn_id" value="' . $txnId . '">'
        . '<input type="hidden" name="return_to" value="' . $returnAttr . '">'
        . '<button type="submit" class="btn btn-xs btn-outline-danger py-0 px-2" '
        . 'title="Delete entry &amp; roll back balance">'
        . '<i class="bi bi-trash"></i>'
        . '</button>'
        . '</form>';
}
