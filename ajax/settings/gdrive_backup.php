<?php
/**
 * DMS - Distribution Management System
 * AJAX Handler: Automated Google Drive Backup Operations
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/gdrive_backup_service.php';

if (!is_logged_in()) {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized access. Please login.']);
    exit;
}

$action = $_POST['action'] ?? $_GET['action'] ?? '';

if ($action === 'download_local') {
    require_permission('settings_gdrive_backup');
    if (!function_exists('is_gdrive_backup_feature_enabled') || !is_gdrive_backup_feature_enabled()) {
        http_response_code(403);
        exit('Access denied.');
    }
    $file = basename((string)($_GET['file'] ?? ''));
    if ($file === '' || strpos($file, 'dms_backup_') !== 0) {
        http_response_code(400);
        exit('Invalid backup filename.');
    }
    $fullPath = backup_ensure_storage_dir() . DIRECTORY_SEPARATOR . $file;
    if (!is_file($fullPath)) {
        http_response_code(404);
        exit('Local backup file no longer exists on server.');
    }

    if (ob_get_level()) {
        ob_end_clean();
    }
    header('Content-Description: File Transfer');
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $file . '"');
    header('Content-Length: ' . filesize($fullPath));
    header('Cache-Control: must-revalidate');
    readfile($fullPath);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

if ($action === 'run_scheduled') {
    try {
        if (get_setting('backup_pseudo_cron', '1', true) !== '1') {
            echo json_encode(['success' => true, 'executed' => false, 'message' => 'Fallback trigger disabled.']);
            exit;
        }
        $due = backup_is_due_now();
        if (empty($due['due'])) {
            echo json_encode(['success' => true, 'executed' => false, 'message' => $due['reason'] ?? 'Not due.']);
            exit;
        }
        $res = backup_run_full('pseudo_cron', current_user_id(), true);
        $res['executed'] = empty($res['skipped']);
        echo json_encode($res);
    } catch (Throwable $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

if ($action === 'confirm_upload_relay') {
    try {
        $logId = (int)($_POST['log_id'] ?? 0);
        if ($logId <= 0) {
            throw new RuntimeException('Missing backup log ID.');
        }
        $ok       = ($_POST['ok'] ?? '0') === '1';
        $errMsg   = trim((string)($_POST['error_message'] ?? ''));
        $rawDrive = trim((string)($_POST['drive_response_json'] ?? ''));
        $driveData = $rawDrive !== '' ? json_decode($rawDrive, true) : [];
        if (!is_array($driveData)) {
            $driveData = [];
        }
        $res = backup_finalize_relay_upload($logId, $ok, $driveData, $errMsg);
        echo json_encode($res);
    } catch (Throwable $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

if (!has_permission('settings_manage')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Access denied. You lack permission to manage backups.']);
    exit;
}

if (!function_exists('is_gdrive_backup_feature_enabled') || !is_gdrive_backup_feature_enabled()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'This feature is hidden/disabled for this installation.']);
    exit;
}

$appsScriptRelayResp = static function (string $relayAction, array $payload = [], ?string $overrideUrl = null): array {
    return [
        'success'             => false,
        'needs_browser_relay' => true,
        'relay_action'        => $relayAction,
        'apps_script_url'     => trim($overrideUrl ?? get_setting('backup_apps_script_url', '', true)),
        'secret'              => backup_get_apps_script_secret(),
        'payload'             => $payload
    ];
};

try {
    switch ($action) {
        case 'save_apps_script':
            $webAppUrl = trim((string)($_POST['web_app_url'] ?? ''));
            if ($webAppUrl === '' || !preg_match('#^https://script\.google\.com/#i', $webAppUrl)) {
                throw new RuntimeException('Please enter a valid Google Apps Script Web App URL (starts with https://script.google.com/).');
            }
            try {
                $res = gdrive_connect_apps_script($webAppUrl);
                if (function_exists('log_audit')) {
                    log_audit('update', 'backup', 'apps_script_connect', 'Connected Google Drive via Apps Script Bridge (' . ($res['email'] ?? '') . ')');
                }
                echo json_encode([
                    'success' => true,
                    'email'   => $res['email'],
                    'message' => 'Google Drive connected via Apps Script Bridge (' . $res['email'] . ')! You can now pick a folder and backup.'
                ]);
            } catch (Throwable $e) {
                if (gdrive_is_network_blocked_error($e)) {
                    echo json_encode($appsScriptRelayResp('ping', [], $webAppUrl));
                    break;
                }
                throw $e;
            }
            break;

        case 'confirm_apps_script_relay':
            $webAppUrl = trim((string)($_POST['web_app_url'] ?? ''));
            $email     = trim((string)($_POST['email'] ?? ''));
            $res = gdrive_confirm_apps_script_relay($webAppUrl, $email);
            if (function_exists('log_audit')) {
                log_audit('update', 'backup', 'apps_script_connect', 'Connected Google Drive via Browser Relay (' . $res['email'] . ')');
            }
            echo json_encode([
                'success' => true,
                'email'   => $res['email'],
                'message' => 'Google Drive connected via Browser Relay (' . $res['email'] . ')! Your hosting blocks outbound PHP cURL, so Browser Relay is active.'
            ]);
            break;

        case 'confirm_folder_relay':
            $folderId   = backup_extract_folder_id((string)($_POST['folder_id'] ?? ''));
            $folderName = trim((string)($_POST['folder_name'] ?? ''));
            if ($folderId === '') {
                throw new RuntimeException('Invalid folder ID.');
            }
            update_setting('backup_gdrive_folder_id', $folderId, 'backup');
            update_setting('backup_gdrive_folder_name', $folderName !== '' ? $folderName : $folderId, 'backup');
            echo json_encode(['success' => true, 'message' => "Folder \"{$folderName}\" selected!"]);
            break;

        case 'switch_mode':
            $mode = ($_POST['mode'] ?? '') === 'oauth' ? 'oauth' : 'apps_script';
            update_setting('backup_gdrive_mode', $mode, 'backup');
            echo json_encode(['success' => true, 'mode' => $mode]);
            break;

        case 'save_credentials':
            $clientId     = trim((string)($_POST['client_id'] ?? ''));
            $clientSecret = trim((string)($_POST['client_secret'] ?? ''));

            if ($clientId === '') {
                throw new RuntimeException('Google Client ID is required.');
            }

            update_setting('backup_gdrive_client_id', $clientId, 'backup');
            if ($clientSecret !== '') {
                update_setting('backup_gdrive_client_secret', $clientSecret, 'backup');
            } elseif (trim(get_setting('backup_gdrive_client_secret', '', true)) === '') {
                throw new RuntimeException('Google Client Secret is required.');
            }

            if (function_exists('log_audit')) {
                log_audit('update', 'backup', 'gdrive_credentials', 'Updated Google Drive OAuth credentials');
            }

            echo json_encode(['success' => true, 'message' => 'Google OAuth credentials saved. You can now click "Connect Google Drive".']);
            break;

        case 'save_settings':
            $autoEnabled    = !empty($_POST['backup_auto_enabled']) ? '1' : '0';
            $scheduleTime   = trim((string)($_POST['backup_schedule_time'] ?? '02:00'));
            $timezone       = trim((string)($_POST['backup_timezone'] ?? DEFAULT_TIMEZONE));
            $format         = ($_POST['backup_format'] ?? 'zip') === 'sql' ? 'sql' : 'zip';
            $folderRaw      = trim((string)($_POST['backup_gdrive_folder_id'] ?? 'root'));
            $folderName     = trim((string)($_POST['backup_gdrive_folder_name'] ?? ''));
            $driveKeep      = max(0, (int)($_POST['backup_drive_keep_count'] ?? 30));
            $localKeep      = max(0, (int)($_POST['backup_local_keep_count'] ?? 3));
            $pseudoCron     = !empty($_POST['backup_pseudo_cron']) ? '1' : '0';
            $useBizSub      = !empty($_POST['backup_gdrive_use_business_subfolder']) ? '1' : '0';

            if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $scheduleTime)) {
                throw new RuntimeException('Invalid schedule time. Use 24-hour HH:MM format.');
            }

            try {
                new DateTimeZone($timezone);
            } catch (Throwable $e) {
                $timezone = DEFAULT_TIMEZONE;
            }

            $folderId = backup_extract_folder_id($folderRaw);
            if ($folderId === '') {
                throw new RuntimeException('Invalid Google Drive Folder ID or URL.');
            }

            if ($folderId === 'root') {
                $folderName = 'My Drive (Root)';
            } elseif ($folderName === '' && gdrive_is_connected()) {
                try {
                    $info = gdrive_get_folder_info($folderId);
                    $folderName = $info['name'];
                } catch (Throwable $e) {
                    $folderName = $folderId;
                }
            } elseif ($folderName === '') {
                $folderName = $folderId;
            }

            $prevTime = trim(get_setting('backup_schedule_time', '02:00', true));
            $prevAuto = get_setting('backup_auto_enabled', '0', true);

            update_setting('backup_auto_enabled', $autoEnabled, 'backup');
            update_setting('backup_schedule_time', $scheduleTime, 'backup');
            update_setting('backup_timezone', $timezone, 'backup');
            update_setting('backup_format', $format, 'backup');
            update_setting('backup_gdrive_folder_id', $folderId, 'backup');
            update_setting('backup_gdrive_folder_name', $folderName, 'backup');
            update_setting('backup_drive_keep_count', (string)$driveKeep, 'backup');
            update_setting('backup_local_keep_count', (string)$localKeep, 'backup');
            update_setting('backup_pseudo_cron', $pseudoCron, 'backup');
            update_setting('backup_gdrive_use_business_subfolder', $useBizSub, 'backup');

            if ($scheduleTime !== $prevTime || ($autoEnabled === '1' && $prevAuto !== '1')) {
                update_setting('backup_last_run_date', '', 'backup');
                if (get_setting('backup_last_status', '', true) === 'failed') {
                    update_setting('backup_last_status', '', 'backup');
                }
            }

            if (function_exists('log_audit')) {
                log_audit('update', 'backup', 'schedule_config', "Auto={$autoEnabled}, Time={$scheduleTime}, ParentFolder={$folderName} ({$folderId}), BizSubfolder={$useBizSub}");
            }

            $bizPreview = $useBizSub === '1' ? ($folderName . ' / ' . backup_get_business_folder_name()) : $folderName;
            echo json_encode([
                'success'     => true,
                'message'     => "Backup settings saved! Scheduled daily at {$scheduleTime} into \"{$bizPreview}\".",
                'folder_id'   => $folderId,
                'folder_name' => $folderName
            ]);
            break;

        case 'list_folders':
            $search = trim((string)($_GET['search'] ?? $_POST['search'] ?? ''));
            if (gdrive_get_mode() === 'apps_script' && gdrive_is_relay_mode()) {
                echo json_encode($appsScriptRelayResp('list_folders', ['search' => $search]));
                break;
            }
            try {
                $folders = gdrive_list_folders($search);
                echo json_encode([
                    'success' => true,
                    'folders' => $folders
                ]);
            } catch (Throwable $e) {
                if (gdrive_get_mode() === 'apps_script' && gdrive_is_network_blocked_error($e)) {
                    update_setting('backup_gdrive_relay_mode', '1', 'backup');
                    echo json_encode($appsScriptRelayResp('list_folders', ['search' => $search]));
                    break;
                }
                throw $e;
            }
            break;

        case 'create_folder':
            $name     = trim((string)($_POST['folder_name'] ?? ''));
            $parentId = backup_extract_folder_id((string)($_POST['parent_id'] ?? 'root')) ?: 'root';
            if ($name === '') {
                throw new RuntimeException('Folder name cannot be empty.');
            }
            if (gdrive_get_mode() === 'apps_script' && gdrive_is_relay_mode()) {
                echo json_encode($appsScriptRelayResp('create_folder', ['folder_name' => $name, 'parent_id' => $parentId]));
                break;
            }
            try {
                $folder = gdrive_create_folder($name, $parentId);
                update_setting('backup_gdrive_folder_id', $folder['id'], 'backup');
                update_setting('backup_gdrive_folder_name', $folder['name'], 'backup');

                echo json_encode([
                    'success' => true,
                    'folder'  => $folder,
                    'message' => "Folder \"{$folder['name']}\" created in Google Drive and selected!"
                ]);
            } catch (Throwable $e) {
                if (gdrive_get_mode() === 'apps_script' && gdrive_is_network_blocked_error($e)) {
                    update_setting('backup_gdrive_relay_mode', '1', 'backup');
                    echo json_encode($appsScriptRelayResp('create_folder', ['folder_name' => $name, 'parent_id' => $parentId]));
                    break;
                }
                throw $e;
            }
            break;

        case 'verify_folder':
            $raw = trim((string)($_POST['folder_input'] ?? ''));
            $folderId = backup_extract_folder_id($raw);
            if ($folderId === '') {
                throw new RuntimeException('Could not extract a valid Google Drive Folder ID from the input.');
            }
            if (gdrive_get_mode() === 'apps_script' && gdrive_is_relay_mode()) {
                echo json_encode($appsScriptRelayResp('verify_folder', ['folder_id' => $folderId]));
                break;
            }
            try {
                $info = gdrive_get_folder_info($folderId);
                echo json_encode([
                    'success' => true,
                    'folder'  => $info,
                    'message' => "Verified folder: \"{$info['name']}\""
                ]);
            } catch (Throwable $e) {
                if (gdrive_get_mode() === 'apps_script' && gdrive_is_network_blocked_error($e)) {
                    update_setting('backup_gdrive_relay_mode', '1', 'backup');
                    echo json_encode($appsScriptRelayResp('verify_folder', ['folder_id' => $folderId]));
                    break;
                }
                throw $e;
            }
            break;

        case 'disconnect_drive':
            gdrive_disconnect();
            update_setting('backup_gdrive_relay_mode', '0', 'backup');
            if (function_exists('log_audit')) {
                log_audit('update', 'backup', 'gdrive_disconnect', 'Disconnected Google Drive account');
            }
            echo json_encode(['success' => true, 'message' => 'Google Drive disconnected.']);
            break;

        case 'run_manual':
            $result = backup_run_full('manual', current_user_id(), true);
            echo json_encode($result);
            break;

        case 'regenerate_token':
            $newToken = backup_get_cron_token(true);
            $cronUrl  = rtrim(APP_URL, '/') . '/cron/gdrive_backup.php?token=' . $newToken;
            echo json_encode([
                'success'  => true,
                'token'    => $newToken,
                'cron_url' => $cronUrl,
                'message'  => 'New secret cron token generated. Remember to update your cron job URL.'
            ]);
            break;

        case 'delete_local':
            $file = basename((string)($_POST['filename'] ?? ''));
            if ($file === '' || strpos($file, 'dms_backup_') !== 0) {
                throw new RuntimeException('Invalid filename.');
            }
            $fullPath = backup_ensure_storage_dir() . DIRECTORY_SEPARATOR . $file;
            if (is_file($fullPath) && !@unlink($fullPath)) {
                throw new RuntimeException('Unable to delete local file.');
            }
            db_execute("UPDATE backup_logs SET local_status = 'deleted', local_path = NULL WHERE filename = ?", [$file]);
            echo json_encode(['success' => true, 'message' => 'Local backup copy deleted from server.']);
            break;

        default:
            throw new RuntimeException('Unknown backup action requested.');
    }
} catch (Throwable $e) {
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
