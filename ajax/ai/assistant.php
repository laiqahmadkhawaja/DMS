<?php
/**
 * DMS - Distribution Management System
 * AI Voice & Chat Assistant AJAX Endpoint (Google Gemini)
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/response.php';
require_once INCLUDES_PATH . '/ai_gemini_service.php';

if (!is_logged_in()) {
    json_error('Session expired. Please log in again.', [], 401);
}

if (!function_exists('is_ai_assistant_feature_enabled') || !is_ai_assistant_feature_enabled()) {
    json_error('DMS Personalized AI feature is not enabled in system_features.', [], 403);
}

$raw = @file_get_contents('php://input');
$body = (is_string($raw) && $raw !== '') ? json_decode($raw, true) : null;
if (!is_array($body)) {
    $body = $_POST;
}

$action = trim((string)($_GET['action'] ?? ($body['action'] ?? 'chat')));
$ctx = ai_get_user_context();

try {
    switch ($action) {
        case 'test_connection':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                json_error('Method not allowed.', [], 405);
            }
            if (!$ctx['is_admin'] && !has_permission('settings_manage')) {
                json_unauthorized('Permission denied: settings_manage required.');
            }
            $overrideKey   = isset($body['api_key']) ? (string)$body['api_key'] : null;
            $overrideModel = isset($body['model']) ? (string)$body['model'] : null;
            $res = ai_test_gemini_connection($overrideKey, $overrideModel);
            if (function_exists('log_audit')) {
                log_audit('ai_test_connection', 'ai_assistant', null, "Tested AI connection ({$res['model']}, {$res['latency_ms']} ms)");
            }
            json_success("Connected to DMS Personalized AI ({$res['latency_ms']} ms)", $res);
            break;

        case 'meta':
            if (!$ctx['can_use']) {
                json_unauthorized('Permission denied: ai_assistant_use required.');
            }
            $cfg = ai_get_config();
            $readOn  = function_exists('is_ai_read_feature_enabled') && is_ai_read_feature_enabled();
            $writeOn = function_exists('is_ai_write_feature_enabled') && is_ai_write_feature_enabled();
            json_success('OK', [
                'enabled'         => $cfg['enabled'],
                'configured'      => $cfg['api_key'] !== '',
                'model'           => $cfg['model'],
                'voice_reply'     => $cfg['voice_reply'],
                'read_feature'    => $readOn,
                'write_feature'   => $writeOn,
                'can_draft_order' => $writeOn && $cfg['draft_orders_enabled'] && $ctx['can_draft_order'],
                'quick_prompts'   => ai_get_quick_prompts($ctx),
            ]);
            break;

        case 'chat':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                json_error('Method not allowed.', [], 405);
            }
            if (!$ctx['can_use']) {
                json_unauthorized('You do not have permission to use the AI Assistant.');
            }
            $message   = (string)($body['message'] ?? '');
            $history   = is_array($body['history'] ?? null) ? $body['history'] : [];
            $sessionId = (int)($body['session_id'] ?? 0);
            $res = ai_handle_chat_turn($message, $history, $ctx, $sessionId);
            json_success('OK', $res);
            break;

        case 'transcribe_audio':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                json_error('Method not allowed.', [], 405);
            }
            if (!$ctx['can_use']) {
                json_unauthorized('You do not have permission to use the AI Assistant.');
            }
            $audioBase64 = (string)($body['audio_base64'] ?? '');
            $mimeType    = (string)($body['mime_type'] ?? 'audio/webm');
            $lang        = (string)($body['lang'] ?? 'en-PK');
            $transcript  = ai_transcribe_audio($audioBase64, $mimeType, $lang, $ctx);
            json_success('OK', ['transcript' => $transcript]);
            break;

        case 'history_list':
            if (!$ctx['can_use']) {
                json_unauthorized('You do not have permission to use the AI Assistant.');
            }
            $sessions = ai_list_chat_sessions((int)$ctx['user_id'], 25);
            json_success('OK', ['sessions' => $sessions]);
            break;

        case 'history_load':
            if (!$ctx['can_use']) {
                json_unauthorized('You do not have permission to use the AI Assistant.');
            }
            $sessionId = (int)($_GET['session_id'] ?? ($body['session_id'] ?? 0));
            if ($sessionId <= 0) {
                json_error('Invalid session_id.', [], 422);
            }
            $session = ai_load_chat_session($sessionId, (int)$ctx['user_id'], $ctx);
            if (!$session) {
                json_error('Chat session not found.', [], 404);
            }
            json_success('OK', ['session' => $session]);
            break;

        case 'history_delete':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                json_error('Method not allowed.', [], 405);
            }
            if (!$ctx['can_use']) {
                json_unauthorized('You do not have permission to use the AI Assistant.');
            }
            $sessionId = (int)($body['session_id'] ?? 0);
            if ($sessionId <= 0) {
                json_error('Invalid session_id.', [], 422);
            }
            $deleted = ai_delete_chat_session($sessionId, (int)$ctx['user_id']);
            if ($deleted && function_exists('log_audit')) {
                log_audit('ai_history_delete', 'ai_assistant', (string)$sessionId, "Removed AI chat session #{$sessionId} from UI (soft-deleted; retained in DB for audit)");
            }
            json_success($deleted ? 'Chat history deleted.' : 'Session already removed.', ['deleted' => $deleted]);
            break;

        case 'confirm_draft_order':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                json_error('Method not allowed.', [], 405);
            }
            if (!function_exists('is_ai_write_feature_enabled') || !is_ai_write_feature_enabled()) {
                json_error('AI Safe Write Actions feature is not enabled in system_features.', [], 403);
            }
            if (!$ctx['can_draft_order']) {
                json_unauthorized('You do not have permission to create AI draft orders.');
            }
            $draftToken = trim((string)($body['draft_token'] ?? ''));
            if ($draftToken === '') {
                json_error('Missing draft token.', [], 422);
            }
            $res = ai_create_confirmed_draft_order($draftToken, $ctx);
            json_success("Draft Order #{$res['order_number']} created for {$res['shop_name']}!", $res);
            break;

        case 'discard_draft_order':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                json_error('Method not allowed.', [], 405);
            }
            $draftToken = trim((string)($body['draft_token'] ?? ''));
            if ($draftToken !== '' && session_status() === PHP_SESSION_ACTIVE) {
                $discarded = $_SESSION['ai_pending_drafts'][$draftToken] ?? null;
                unset($_SESSION['ai_pending_drafts'][$draftToken]);
                if (function_exists('log_audit')) {
                    $shop = is_array($discarded) ? ($discarded['shop_name'] ?? 'Unknown') : 'Expired/Unknown';
                    log_audit('ai_discard_draft', 'ai_assistant', null, "Discarded AI draft order preview for {$shop}");
                }
            }
            json_success('Draft discarded.');
            break;

        case 'confirm_action':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                json_error('Method not allowed.', [], 405);
            }
            if (!function_exists('is_ai_write_feature_enabled') || !is_ai_write_feature_enabled()) {
                json_error('AI Safe Write Actions feature is not enabled in system_features.', [], 403);
            }
            $actionToken = trim((string)($body['action_token'] ?? ''));
            if ($actionToken === '') {
                json_error('Missing action token.', [], 422);
            }
            $res = ai_execute_confirmed_action($actionToken, $ctx);
            json_success($res['summary'] ?? 'Action executed successfully.', $res);
            break;

        case 'discard_action':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                json_error('Method not allowed.', [], 405);
            }
            $actionToken = trim((string)($body['action_token'] ?? ''));
            if ($actionToken !== '' && session_status() === PHP_SESSION_ACTIVE) {
                $discarded = $_SESSION['ai_pending_actions'][$actionToken] ?? null;
                unset($_SESSION['ai_pending_actions'][$actionToken]);
                if (function_exists('log_audit')) {
                    $t = is_array($discarded) ? ($discarded['action_type'] ?? 'action') : 'action';
                    log_audit('ai_discard_action', 'ai_assistant', null, "Discarded AI {$t} preview");
                }
            }
            json_success('Action cancelled.');
            break;

        case 'open_doc':
            if (!$ctx['can_use']) {
                http_response_code(403);
                exit('Access denied: You do not have permission to view this document.');
            }
            $docCode = trim((string)($_GET['doc'] ?? ''));
            $docInfo = $docCode !== '' ? ai_resolve_document_url($docCode, $ctx) : null;
            if ($docInfo && !empty($docInfo['url'])) {
                header('Location: ' . $docInfo['url']);
                exit;
            }
            http_response_code(404);
            header('Content-Type: text/html; charset=UTF-8');
            echo '<!doctype html><html><body style="font-family:system-ui,sans-serif;padding:40px;text-align:center;color:#334155;">'
                . '<h3>Document Not Found or Restricted</h3>'
                . '<p>Could not open <strong>' . htmlspecialchars($docCode, ENT_QUOTES, 'UTF-8') . '</strong> directly. It may not exist or your role does not have view access.</p>'
                . '</body></html>';
            exit;

        default:
            json_error('Invalid AI assistant action.', [], 400);
    }
} catch (Throwable $e) {
    if ($action === 'chat' && function_exists('log_audit')) {
        log_audit('ai_query_error', 'ai_assistant', null, 'AI query error: ' . mb_substr($e->getMessage(), 0, 180));
    }
    $status = 400;
    if (stripos($e->getMessage(), 'Permission') !== false || stripos($e->getMessage(), 'denied') !== false) {
        $status = 403;
    }
    json_error($e->getMessage(), [], $status);
}
