<?php
/**
 * DMS - Customer Statements & Market Debtors PDF Export Endpoint
 * Streams a vector PDF file cleanly for both Download and OS Native Share (Web Share API / Android WebView).
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';
require_once INCLUDES_PATH . '/accounting_functions.php';
require_once INCLUDES_PATH . '/pdf_export_helpers.php';

require_login();

if (!has_any_permission(['customers_statement', 'customers_ledger', 'mobile_customer_ledger', 'customers_view'])) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Permission denied to export customer PDF statements.';
    exit;
}

$mode = clean_input($_GET['mode'] ?? 'parties_credit');
$disposition = (($_GET['disposition'] ?? 'attachment') === 'inline') ? 'inline' : 'attachment';

try {
    if ($mode === 'single') {
        $customerId = (int)($_GET['id'] ?? $_GET['customer_id'] ?? 0);
        $rawFrom    = trim((string)($_GET['from_date'] ?? ''));
        $rawTo      = trim((string)($_GET['to_date'] ?? ''));
        $result = build_customer_ledger_pdf(
            $customerId,
            $rawFrom !== '' ? clean_input($rawFrom) : null,
            $rawTo !== '' ? clean_input($rawTo) : null
        );
    } else {
        $result = build_parties_credit_pdf([
            'area_id'      => (int)($_GET['area_id'] ?? 0),
            'booker_id'    => (int)($_GET['booker_id'] ?? 0),
            'balance_type' => clean_input($_GET['balance_type'] ?? 'all_balances'),
            'q'            => trim((string)($_GET['q'] ?? '')),
        ]);
    }

    $filename = preg_replace('/[^a-zA-Z0-9._-]/', '_', (string)$result['filename']);
    $bytes    = (string)$result['bytes'];

    if (ob_get_level()) {
        ob_end_clean();
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: ' . $disposition . '; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($bytes));
    header('X-PDF-Filename: ' . $filename);
    header('X-PDF-Title: ' . preg_replace('/[\r\n]+/', ' ', (string)$result['title']));
    header('Cache-Control: private, no-store, no-cache, must-revalidate');
    echo $bytes;
    exit;
} catch (Throwable $e) {
    $status = stripos($e->getMessage(), 'Access denied') !== false ? 403 : 400;
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    echo $e->getMessage();
    exit;
}
