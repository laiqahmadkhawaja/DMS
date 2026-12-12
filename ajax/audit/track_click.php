<?php
/**
 * DMS - Real-Time UI Click & Interaction Audit Endpoint
 * Receives non-blocking sendBeacon / keepalive click events from ERP & Mobile App.
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/auth.php';

if (!is_logged_in()) {
    http_response_code(204);
    exit;
}

$raw = @file_get_contents('php://input');
$data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
if (!is_array($data)) {
    $data = $_POST;
}

$label    = trim((string)($data['label'] ?? ''));
$tag      = trim((string)($data['tag'] ?? ''));
$target   = trim((string)($data['target'] ?? ''));
$page     = trim((string)($data['page'] ?? ($_SERVER['HTTP_REFERER'] ?? '')));
$recordId = trim((string)($data['record_id'] ?? ''));
$evType   = strtolower(trim((string)($data['event_type'] ?? 'click')));

if ($label === '' && $target === '' && $tag === '') {
    http_response_code(204);
    exit;
}

$module = dms_audit_extract_module_from_path($page !== '' ? $page : '/dashboard.php');
$cleanLabel  = mb_substr(preg_replace('/\s+/', ' ', $label), 0, 120);
$cleanTarget = mb_substr($target, 0, 180);
$cleanPage   = mb_substr($page, 0, 220);

if ($recordId === '' && $target !== '' && preg_match('/[?&](?:id|invoice_id|order_id|settlement_id|load_sheet_id|customer_id|return_id)=([A-Za-z0-9_-]+)/', $target, $m)) {
    $recordId = $m[1];
} elseif ($recordId === '' && $page !== '' && preg_match('/[?&](?:id|invoice_id|order_id|settlement_id|load_sheet_id|customer_id|return_id)=([A-Za-z0-9_-]+)/', $page, $m)) {
    $recordId = $m[1];
}

$verb = $evType === 'change' ? 'Changed' : 'Clicked';
$parts = [$verb . ' [' . ($cleanLabel !== '' ? $cleanLabel : ($tag ?: 'element')) . ']'];
if ($cleanTarget !== '' && $cleanTarget !== '#' && stripos($cleanTarget, 'javascript:') !== 0) {
    $parts[] = 'target: ' . $cleanTarget;
}
if ($cleanPage !== '') {
    $parts[] = 'on ' . $cleanPage;
}

$actionName = $evType === 'change' ? 'ui_change' : 'ui_click';
log_audit($actionName, $module, $recordId, implode(' | ', $parts));

http_response_code(204);
exit;
