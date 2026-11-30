<?php
/**
 * DMS - Distribution Management System
 * Unattended Automated Google Drive Backup Cron / Webhook Endpoint
 *
 * Usage (Free Hosting / External Cron e.g. cron-job.org):
 *   https://yourdomain.com/cron/gdrive_backup.php?token=YOUR_SECRET_TOKEN
 *
 * Usage (cPanel / VPS CLI Cron):
 *   php /path/to/dms/cron/gdrive_backup.php
 *   php /path/to/dms/cron/gdrive_backup.php --force
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../config/config.php';
require_once INCLUDES_PATH . '/gdrive_backup_service.php';

$isCli = (php_sapi_name() === 'cli');

$respond = static function (array $payload, int $httpCode = 200) use ($isCli): void {
    if ($isCli) {
        echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
        exit($payload['success'] ? 0 : 1);
    }
    if (!headers_sent()) {
        http_response_code($httpCode);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
};

if (!$isCli) {
    $providedToken = (string)($_GET['token'] ?? $_POST['token'] ?? $_SERVER['HTTP_X_CRON_TOKEN'] ?? '');
    $expectedToken = backup_get_cron_token();

    if ($providedToken === '' || $expectedToken === '' || !hash_equals($expectedToken, $providedToken)) {
        $respond([
            'success' => false,
            'message' => 'Unauthorized: invalid or missing cron token.'
        ], 403);
    }
}

$force = $isCli
    ? in_array('--force', $argv ?? [], true)
    : (($_GET['force'] ?? $_POST['force'] ?? '0') === '1');

try {
    if (!$force) {
        $due = backup_is_due_now();
        if (empty($due['due'])) {
            $respond([
                'success'  => true,
                'executed' => false,
                'message'  => $due['reason'] ?? 'Backup not due yet.'
            ], 200);
        }
    }

    $result = backup_run_full('cron', null);
    $result['executed'] = empty($result['skipped']);
    $respond($result, !empty($result['success']) ? 200 : 500);
} catch (Throwable $e) {
    $respond([
        'success'  => false,
        'executed' => false,
        'message'  => $e->getMessage()
    ], 500);
}
