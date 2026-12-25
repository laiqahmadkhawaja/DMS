<?php
/**
 * DMS - Distribution Management System
 * Automated Database Backup & Google Drive Sync Configuration
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/gdrive_backup_service.php';

require_login();
require_permission('settings_gdrive_backup');

if (!function_exists('is_gdrive_backup_feature_enabled') || !is_gdrive_backup_feature_enabled()) {
    redirect(APP_URL . '/dashboard.php');
}

$action = $_GET['action'] ?? '';

// 1. Start Google OAuth 2.0 Consent Flow
if ($action === 'connect_google') {
    try {
        $state = bin2hex(random_bytes(16));
        $_SESSION['gdrive_oauth_state'] = $state;
        $authUrl = gdrive_get_auth_url($state);
        redirect($authUrl);
    } catch (Throwable $e) {
        set_flash('danger', $e->getMessage());
        redirect(APP_URL . '/modules/settings/google_drive_backup.php');
    }
}

// 2. Handle Google OAuth 2.0 Callback
if ($action === 'oauth_callback') {
    $oauthError = trim((string)($_GET['error'] ?? ''));
    if ($oauthError !== '') {
        set_flash('warning', 'Google Drive authorization cancelled or denied: ' . $oauthError);
        redirect(APP_URL . '/modules/settings/google_drive_backup.php');
    }

    $state         = (string)($_GET['state'] ?? '');
    $expectedState = (string)($_SESSION['gdrive_oauth_state'] ?? '');
    unset($_SESSION['gdrive_oauth_state']);

    if ($state === '' || $expectedState === '' || !hash_equals($expectedState, $state)) {
        set_flash('danger', 'Security check failed (invalid OAuth state). Please try connecting again.');
        redirect(APP_URL . '/modules/settings/google_drive_backup.php');
    }

    $code = trim((string)($_GET['code'] ?? ''));
    if ($code === '') {
        set_flash('danger', 'No authorization code returned from Google.');
        redirect(APP_URL . '/modules/settings/google_drive_backup.php');
    }

    try {
        $res = gdrive_exchange_code($code);
        $emailLabel = !empty($res['email']) ? " ({$res['email']})" : '';
        if (empty($res['has_refresh_token'])) {
            set_flash('warning', "Google Drive connected{$emailLabel}, but no Refresh Token was issued. Please disconnect and reconnect if automatic backups fail.");
        } else {
            set_flash('success', "Google Drive connected successfully{$emailLabel}! Now choose your target folder and backup time below.");
        }
    } catch (Throwable $e) {
        set_flash('danger', 'Google Drive connection failed: ' . $e->getMessage());
    }
    redirect(APP_URL . '/modules/settings/google_drive_backup.php');
}

// Page Metadata
$pageTitle = 'Google Drive Auto-Backup';
$activeMenu = 'gdrive_backup';
$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => APP_URL . '/dashboard.php'],
    ['label' => 'Settings & Control', 'url' => APP_URL . '/modules/settings/index.php'],
    ['label' => 'Google Drive Auto-Backup', 'url' => '']
];

$gdriveMode     = gdrive_get_mode();
$isConnected    = gdrive_is_connected();
$driveEmail     = get_setting('backup_gdrive_email', '', true);
$appsScriptUrl  = get_setting('backup_apps_script_url', '', true);
$appsScriptCode = gdrive_get_apps_script_template();
$clientId       = get_setting('backup_gdrive_client_id', '', true);
$hasSecret     = trim(get_setting('backup_gdrive_client_secret', '', true)) !== '';
$autoEnabled   = get_setting('backup_auto_enabled', '0', true) === '1';
$scheduleTime  = get_setting('backup_schedule_time', '02:00', true);
$backupTz      = get_setting('backup_timezone', DEFAULT_TIMEZONE, true);
$backupFormat  = get_setting('backup_format', 'zip', true);
$folderId      = get_setting('backup_gdrive_folder_id', 'root', true) ?: 'root';
$folderName    = get_setting('backup_gdrive_folder_name', 'My Drive (Root)', true) ?: 'My Drive (Root)';
$useBizSub     = get_setting('backup_gdrive_use_business_subfolder', '1', true) === '1';
$bizFolderName = backup_get_business_folder_name();
$resolvedSubId = get_setting('backup_gdrive_resolved_subfolder_id', '', true);
$resolvedSubUrl = get_setting('backup_gdrive_resolved_subfolder_url', '', true);
$driveKeep     = (int)get_setting('backup_drive_keep_count', '30', true);
$localKeep     = (int)get_setting('backup_local_keep_count', '3', true);
$pseudoCron    = get_setting('backup_pseudo_cron', '1', true) === '1';
$lastRunAt     = get_setting('backup_last_run_at', '', true);
$lastStatus    = get_setting('backup_last_status', '', true);
$lastMessage   = get_setting('backup_last_message', '', true);

$redirectUri   = backup_get_redirect_uri();
$cronToken     = backup_get_cron_token();
$cronUrl       = rtrim(APP_URL, '/') . '/cron/gdrive_backup.php?token=' . $cronToken;
$cronCliPath   = BASE_PATH . DIRECTORY_SEPARATOR . 'cron' . DIRECTORY_SEPARATOR . 'gdrive_backup.php';

$folderWebUrl  = ($useBizSub && $resolvedSubUrl !== '')
    ? $resolvedSubUrl
    : (($folderId === 'root')
        ? 'https://drive.google.com/drive/my-drive'
        : 'https://drive.google.com/drive/folders/' . rawurlencode($folderId));

$scheduleTimeDisplay = $scheduleTime;
try {
    $dtDisplay = DateTimeImmutable::createFromFormat('H:i', $scheduleTime);
    if ($dtDisplay) {
        $scheduleTimeDisplay = $dtDisplay->format('h:i A');
    }
} catch (Throwable $e) {
    // keep HH:MM
}

$logs = [];
try {
    $logs = db_fetch_all("
        SELECT bl.*, u.full_name, u.username
        FROM backup_logs bl
        LEFT JOIN users u ON bl.created_by = u.id
        ORDER BY bl.id DESC
        LIMIT 30
    ");
} catch (Throwable $e) {
    $logs = [];
}

$backupStorageDir = backup_ensure_storage_dir();

$timezones = [
    'Asia/Karachi'    => 'Asia/Karachi (PKT, UTC+05:00)',
    'Asia/Dubai'      => 'Asia/Dubai (GST, UTC+04:00)',
    'Asia/Riyadh'     => 'Asia/Riyadh (AST, UTC+03:00)',
    'Asia/Kolkata'    => 'Asia/Kolkata (IST, UTC+05:30)',
    'Europe/London'   => 'Europe/London (GMT/BST)',
    'UTC'             => 'UTC (Coordinated Universal Time)'
];

require_once INCLUDES_PATH . '/header.php';
require_once INCLUDES_PATH . '/sidebar.php';
require_once INCLUDES_PATH . '/topbar.php';
?>

<div class="content-wrapper">
    <div class="container-fluid">
        <!-- Page Header -->
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
            <div>
                <h4 class="mb-1 text-navy fw-bold">
                    <i class="bi bi-cloud-arrow-up-fill text-primary me-2"></i>Automated Backup &amp; Google Drive Sync
                </h4>
                <p class="text-muted small mb-0">
                    Schedule daily automatic database backups directly into your chosen Google Drive folder — runs even when your PC/browser is turned off.
                </p>
            </div>
            <div class="d-flex gap-2">
                <button type="button" class="btn btn-success fw-semibold shadow-sm" id="btnRunManualBackup">
                    <i class="bi bi-cloud-upload me-1"></i> Backup Now
                </button>
                <a href="<?= APP_URL ?>/modules/settings/backup.php" class="btn btn-outline-secondary">
                    <i class="bi bi-database-down me-1"></i> Local Restore Center
                </a>
                <a href="<?= APP_URL ?>/modules/settings/index.php" class="btn btn-outline-navy">
                    <i class="bi bi-arrow-left me-1"></i> System Settings
                </a>
            </div>
        </div>

        <!-- Status Overview Cards -->
        <div class="row g-3 mb-4">
            <div class="col-md-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-start">
                            <div>
                                <div class="text-muted small fw-semibold">Daily Schedule</div>
                                <div class="fs-5 fw-bold text-navy mt-1" id="summaryScheduleText">
                                    <?= $autoEnabled ? 'Daily at ' . e($scheduleTimeDisplay) : 'Disabled' ?>
                                </div>
                                <div class="small text-muted"><?= e($backupTz) ?></div>
                            </div>
                            <span class="badge <?= $autoEnabled ? 'bg-success bg-opacity-10 text-success border border-success' : 'bg-secondary bg-opacity-10 text-secondary border' ?>" id="summaryScheduleBadge">
                                <?= $autoEnabled ? 'Active' : 'Paused' ?>
                            </span>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-md-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-start">
                            <div class="overflow-hidden">
                                <div class="text-muted small fw-semibold">Google Drive Account</div>
                                <div class="fs-6 fw-bold text-navy mt-1 text-truncate" title="<?= e($driveEmail ?: 'Not Connected') ?>">
                                    <?= $isConnected ? e($driveEmail ?: 'Connected') : 'Not Connected' ?>
                                </div>
                                <div class="small text-muted"><?= $isConnected ? ($gdriveMode === 'apps_script' ? (gdrive_is_relay_mode() ? 'Apps Script (Browser Relay)' : 'Apps Script Bridge Active') : 'OAuth Refresh Active') : 'Setup required below' ?></div>
                            </div>
                            <span class="badge <?= $isConnected ? 'bg-success bg-opacity-10 text-success border border-success' : 'bg-warning bg-opacity-10 text-warning border border-warning' ?>">
                                <?= $isConnected ? 'Connected' : 'Offline' ?>
                            </span>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-md-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-start">
                            <div class="overflow-hidden">
                                <div class="text-muted small fw-semibold">Target Drive Folder</div>
                                <div class="fs-6 fw-bold text-navy mt-1 text-truncate" id="summaryFolderName" title="<?= e($useBizSub ? "{$folderName} / {$bizFolderName}" : $folderName) ?>">
                                    <?= e($useBizSub ? "{$folderName} / {$bizFolderName}" : $folderName) ?>
                                </div>
                                <a href="<?= e($folderWebUrl) ?>" target="_blank" rel="noopener" class="small text-decoration-none" id="summaryFolderLink">
                                    <i class="bi bi-box-arrow-up-right me-1"></i>Open in Drive
                                </a>
                            </div>
                            <i class="bi bi-folder-fill text-warning fs-4"></i>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-md-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-start">
                            <div class="overflow-hidden">
                                <div class="text-muted small fw-semibold">Last Backup</div>
                                <div class="fs-6 fw-bold text-navy mt-1 text-truncate" id="summaryLastRun">
                                    <?= $lastRunAt !== '' ? e($lastRunAt) : 'Never Run' ?>
                                </div>
                                <div class="small text-muted text-truncate" id="summaryLastMsg" title="<?= e($lastMessage) ?>">
                                    <?= $lastMessage !== '' ? e($lastMessage) : 'Click Backup Now to test' ?>
                                </div>
                            </div>
                            <?php
                                $statusBadgeCls = match ($lastStatus) {
                                    'success' => 'bg-success bg-opacity-10 text-success border border-success',
                                    'partial' => 'bg-warning bg-opacity-10 text-warning border border-warning',
                                    'failed'  => 'bg-danger bg-opacity-10 text-danger border border-danger',
                                    default   => 'bg-secondary bg-opacity-10 text-secondary border'
                                };
                            ?>
                            <span class="badge <?= $statusBadgeCls ?>" id="summaryLastBadge">
                                <?= $lastStatus !== '' ? e(ucfirst($lastStatus)) : 'None' ?>
                            </span>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="row g-4">
            <!-- LEFT COLUMN: Google Drive OAuth + Unattended Cron Setup -->
            <div class="col-lg-6">
                <!-- Card 1: Google Drive Connection -->
                <div class="card border-0 shadow-sm mb-4">
                    <div class="card-header bg-white py-3 border-bottom d-flex align-items-center justify-content-between">
                        <div class="d-flex align-items-center">
                            <i class="bi bi-google text-danger me-2 fs-5"></i>
                            <h6 class="mb-0 fw-bold text-navy">1. Connect Your Google Drive Account</h6>
                        </div>
                        <span class="badge bg-success bg-opacity-10 text-success border border-success">Zero Verification Mode</span>
                    </div>
                    <div class="card-body">
                        <?php if ($isConnected): ?>
                            <div class="alert alert-success border-0 d-flex align-items-center justify-content-between mb-3">
                                <div>
                                    <i class="bi bi-check-circle-fill me-2"></i>
                                    <strong>Connected:</strong> <?= e($driveEmail ?: 'Google Drive Authorized') ?>
                                    <span class="badge bg-white text-success border ms-1"><?= $gdriveMode === 'apps_script' ? 'Apps Script' : 'OAuth 2.0' ?></span>
                                </div>
                                <button type="button" class="btn btn-sm btn-outline-danger" id="btnDisconnectDrive">
                                    <i class="bi bi-plug me-1"></i> Disconnect
                                </button>
                            </div>
                        <?php else: ?>
                            <div class="alert alert-warning border-0 small mb-3">
                                <i class="bi bi-exclamation-triangle-fill me-1"></i>
                                Google Drive is not connected yet. Use <strong>Easy Mode (1-Minute Setup)</strong> below — no Google Cloud Verification needed!
                            </div>
                        <?php endif; ?>

                        <!-- Mode Tabs -->
                        <ul class="nav nav-pills nav-fill bg-light p-1 rounded border mb-3 small" role="tablist">
                            <li class="nav-item" role="presentation">
                                <button class="nav-link py-1 fw-semibold <?= $gdriveMode === 'apps_script' ? 'active' : '' ?>" id="tabAppsScriptBtn" data-bs-toggle="pill" data-bs-target="#paneAppsScript" type="button" role="tab">
                                    <i class="bi bi-lightning-charge-fill me-1"></i> Easy Mode (Apps Script)
                                </button>
                            </li>
                            <li class="nav-item" role="presentation">
                                <button class="nav-link py-1 fw-semibold <?= $gdriveMode === 'oauth' ? 'active' : '' ?>" id="tabOAuthBtn" data-bs-toggle="pill" data-bs-target="#paneOAuth" type="button" role="tab">
                                    <i class="bi bi-key-fill me-1"></i> Advanced (OAuth 2.0)
                                </button>
                            </li>
                        </ul>

                        <div class="tab-content">
                            <!-- TAB 1: EASY APPS SCRIPT BRIDGE -->
                            <div class="tab-pane fade <?= $gdriveMode === 'apps_script' ? 'show active' : '' ?>" id="paneAppsScript" role="tabpanel">
                                <div class="alert alert-info border-0 small mb-3">
                                    <strong>Why Easy Mode?</strong> No Google Cloud Console, no Privacy Policy, no Branding Verification errors, and the connection <strong>never expires</strong>!
                                </div>

                                <div class="p-3 bg-light rounded border small mb-3">
                                    <div class="fw-bold text-navy mb-2">3-Step 60-Second Setup:</div>
                                    <ol class="ps-3 mb-2" style="line-height: 1.65;">
                                        <li>Click <strong>Copy Script Code</strong> below.</li>
                                        <li>Open <a href="https://script.google.com" target="_blank" rel="noopener" class="fw-semibold">script.google.com</a> (with your Google Drive Gmail), click <strong>New project</strong>, delete existing code, paste this code, and press <strong>Save</strong>.</li>
                                        <li>Click <strong>Deploy &rarr; New deployment</strong> &rarr; Select type (gear icon): <strong>Web app</strong> &rarr; Execute as: <strong>Me</strong> &rarr; Who has access: <strong>Anyone</strong> &rarr; Click <strong>Deploy</strong>.<br>
                                            <span class="text-muted">(If Google says "Google hasn't verified this app", click <strong>Advanced &rarr; Go to Untitled project (unsafe) &rarr; Allow</strong> — it's your own script!)</span>
                                        </li>
                                        <li>Copy the <strong>Web app URL</strong> (<code>https://script.google.com/macros/s/.../exec</code>), paste it below, and click <strong>Save &amp; Connect</strong>.</li>
                                    </ol>

                                    <div class="d-flex justify-content-between align-items-center mb-1">
                                        <span class="fw-semibold text-navy">Google Apps Script Code (<code>Code.gs</code>)</span>
                                        <button type="button" class="btn btn-xs btn-outline-primary py-0 px-2 btn-copy" data-copy-target="#appsScriptCodeBox">
                                            <i class="bi bi-clipboard me-1"></i> Copy Script Code
                                        </button>
                                    </div>
                                    <textarea id="appsScriptCodeBox" class="form-control form-control-sm font-monospace bg-white" rows="4" readonly style="font-size: 0.72rem;"><?= e($appsScriptCode) ?></textarea>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label small fw-semibold">Deployed Google Apps Script Web App URL</label>
                                    <input type="url" class="form-control form-control-sm font-monospace" id="appsScriptUrlInput"
                                           value="<?= e($appsScriptUrl) ?>" placeholder="https://script.google.com/macros/s/AKfycb.../exec">
                                </div>

                                <button type="button" class="btn btn-success btn-sm fw-semibold" id="btnSaveAppsScript">
                                    <i class="bi bi-check-circle-fill me-1"></i> Save &amp; Connect Google Drive
                                </button>
                            </div>

                            <!-- TAB 2: ADVANCED OAUTH 2.0 -->
                            <div class="tab-pane fade <?= $gdriveMode === 'oauth' ? 'show active' : '' ?>" id="paneOAuth" role="tabpanel">
                                <div class="alert alert-light border small mb-3">
                                    <div class="fw-bold text-navy mb-1"><i class="bi bi-exclamation-circle text-warning me-1"></i> Important Note on Google Verification:</div>
                                    Do <strong>NOT</strong> submit your app to Google Branding Verification or Verification Center (Google rejects private/login-protected URLs). Instead, keep your app in <strong>Testing</strong> mode and add your Gmail under <strong>Audience &rarr; Test Users</strong>, or simply use the <strong>Easy Mode (Apps Script)</strong> tab!
                                </div>

                                <div class="mb-3">
                                    <label class="form-label small fw-semibold">Authorized Redirect URI <span class="text-muted fw-normal">(Paste this into Google Cloud Console)</span></label>
                                    <div class="input-group input-group-sm">
                                        <input type="text" class="form-control bg-light font-monospace" id="gdriveRedirectUri" value="<?= e($redirectUri) ?>" readonly>
                                        <button type="button" class="btn btn-outline-secondary btn-copy" data-copy-target="#gdriveRedirectUri">
                                            <i class="bi bi-clipboard me-1"></i> Copy
                                        </button>
                                    </div>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label small fw-semibold">Google Client ID</label>
                                    <input type="text" class="form-control form-control-sm font-monospace" id="gdriveClientId"
                                           value="<?= e($clientId) ?>" placeholder="1234567890-xxxxxxxx.apps.googleusercontent.com">
                                </div>

                                <div class="mb-3">
                                    <label class="form-label small fw-semibold">Google Client Secret</label>
                                    <input type="password" class="form-control form-control-sm font-monospace" id="gdriveClientSecret"
                                           value="" placeholder="<?= $hasSecret ? '•••••••••••• (Already saved — leave blank to keep)' : 'GOCSPX-xxxxxxxxxxxxxxxx' ?>">
                                </div>

                                <div class="d-flex flex-wrap gap-2">
                                    <button type="button" class="btn btn-navy btn-sm fw-semibold" id="btnSaveCredentials">
                                        <i class="bi bi-floppy me-1"></i> Save Credentials
                                    </button>
                                    <button type="button" class="btn btn-danger btn-sm fw-semibold" id="btnConnectGoogle">
                                        <i class="bi bi-google me-1"></i> <?= $isConnected && $gdriveMode === 'oauth' ? 'Reconnect Google Drive' : 'Connect Google Drive' ?>
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Card 2: 24/7 Unattended Automation (When PC is Off) -->
                <div class="card border-0 shadow-sm">
                    <div class="card-header bg-white py-3 border-bottom d-flex align-items-center justify-content-between">
                        <div class="d-flex align-items-center">
                            <i class="bi bi-alarm-fill text-primary me-2 fs-5"></i>
                            <h6 class="mb-0 fw-bold text-navy">3. Run Automatically When Your PC Is Off (24/7 Cron)</h6>
                        </div>
                        <span class="badge bg-info bg-opacity-10 text-info border border-info">Free Hosting Ready</span>
                    </div>
                    <div class="card-body">
                        <p class="text-muted small mb-3">
                            Web servers only run PHP when triggered. To guarantee your backup runs at your saved time every day <strong>even when your computer &amp; browser are completely closed</strong>, trigger the secret URL below every <strong>5–15 minutes</strong> (DMS will only run the backup once per day when your chosen time arrives).
                        </p>

                        <div class="mb-3">
                            <label class="form-label small fw-semibold">Secret Cron / Webhook URL</label>
                            <div class="input-group input-group-sm">
                                <input type="text" class="form-control bg-light font-monospace" id="backupCronUrl" value="<?= e($cronUrl) ?>" readonly>
                                <button type="button" class="btn btn-outline-secondary btn-copy" data-copy-target="#backupCronUrl">
                                    <i class="bi bi-clipboard me-1"></i> Copy
                                </button>
                                <button type="button" class="btn btn-outline-warning" id="btnRegenerateToken" title="Regenerate Secret Token">
                                    <i class="bi bi-arrow-repeat"></i>
                                </button>
                            </div>
                        </div>

                        <div class="p-3 bg-light rounded border small mb-3">
                            <div class="fw-bold text-navy mb-1"><i class="bi bi-globe me-1 text-success"></i> Option A: Free External Cron (Recommended for Free Hosting without Cron Jobs)</div>
                            <ol class="ps-3 mb-2" style="line-height: 1.6;">
                                <li>Create a free account on <a href="https://cron-job.org" target="_blank" rel="noopener">cron-job.org</a>.</li>
                                <li>Click <strong>Create Cronjob</strong> and paste the <strong>Secret Cron URL</strong> above.</li>
                                <li>Set Execution Schedule to <strong>Every 5 minutes</strong> (or 15 minutes) and Save.</li>
                            </ol>
                            <div class="text-muted" style="font-size: 0.78rem;">
                                <i class="bi bi-info-circle me-1"></i> You do NOT need to edit cron-job.org again when you change your backup time or Drive folder in DMS!
                            </div>
                        </div>

                        <div class="p-3 bg-light rounded border small mb-2">
                            <div class="fw-bold text-navy mb-1"><i class="bi bi-terminal me-1 text-primary"></i> Option B: Hosting cPanel / VPS Cron Job (Every 5 Minutes)</div>
                            <div class="mb-1 text-muted">PHP CLI command (works even if host blocks external HTTP bots):</div>
                            <code class="d-block bg-white p-2 rounded border mb-2 text-break">*/5 * * * * php -q <?= e($cronCliPath) ?> &gt;/dev/null 2&gt;&amp;1</code>
                            <div class="mb-1 text-muted">Or via cURL:</div>
                            <code class="d-block bg-white p-2 rounded border text-break">*/5 * * * * curl -fsS "<?= e($cronUrl) ?>" &gt;/dev/null 2&gt;&amp;1</code>
                        </div>
                    </div>
                </div>
            </div>

            <!-- RIGHT COLUMN: Schedule, Folder Selection, Retention & Run Now -->
            <div class="col-lg-6">
                <div class="card border-0 shadow-sm mb-4">
                    <div class="card-header bg-white py-3 border-bottom d-flex align-items-center">
                        <i class="bi bi-clock-fill text-success me-2 fs-5"></i>
                        <h6 class="mb-0 fw-bold text-navy">2. Daily Backup Time &amp; Google Drive Folder</h6>
                    </div>
                    <div class="card-body">
                        <form id="backupSettingsForm">
                            <div class="form-check form-switch p-3 border rounded bg-light mb-3">
                                <input class="form-check-input ms-0 me-2" type="checkbox" id="backupAutoEnabled" name="backup_auto_enabled" value="1" <?= $autoEnabled ? 'checked' : '' ?>>
                                <label class="form-check-label fw-bold text-navy" for="backupAutoEnabled">
                                    Enable Daily Automatic Google Drive Backup
                                </label>
                                <div class="text-muted small mt-1">
                                    When enabled, DMS automatically backs up the entire MySQL database once per day at your chosen time.
                                </div>
                            </div>

                            <div class="row g-3 mb-3">
                                <div class="col-md-5">
                                    <label class="form-label small fw-semibold">Daily Backup Time</label>
                                    <input type="time" class="form-control" id="backupScheduleTime" name="backup_schedule_time" value="<?= e($scheduleTime) ?>" required>
                                    <small class="text-muted">e.g. 02:00 AM or 11:30 PM</small>
                                </div>
                                <div class="col-md-7">
                                    <label class="form-label small fw-semibold">Schedule Timezone</label>
                                    <select class="form-select" id="backupTimezone" name="backup_timezone">
                                        <?php foreach ($timezones as $tzKey => $tzLabel): ?>
                                            <option value="<?= e($tzKey) ?>" <?= $backupTz === $tzKey ? 'selected' : '' ?>><?= e($tzLabel) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <small class="text-muted">Server time: <?= e((new DateTimeImmutable('now', backup_get_timezone()))->format('d-m-Y h:i A')) ?></small>
                                </div>
                            </div>

                            <!-- Target Google Drive Folder -->
                            <div class="p-3 border rounded bg-light mb-3">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <label class="form-label small fw-bold text-navy mb-0">
                                        <i class="bi bi-folder2-open text-warning me-1"></i> Target Google Drive Folder
                                    </label>
                                    <button type="button" class="btn btn-xs btn-outline-primary py-0 px-2" id="btnLoadDriveFolders" <?= !$isConnected ? 'disabled' : '' ?>>
                                        <i class="bi bi-arrow-clockwise me-1"></i> Load Drive Folders
                                    </button>
                                </div>

                                <input type="hidden" id="backupFolderId" name="backup_gdrive_folder_id" value="<?= e($folderId) ?>">
                                <input type="hidden" id="backupFolderName" name="backup_gdrive_folder_name" value="<?= e($folderName) ?>">

                                <div class="mb-2">
                                    <select class="form-select form-select-sm" id="driveFolderSelect" <?= !$isConnected ? 'disabled' : '' ?>>
                                        <option value="root" <?= $folderId === 'root' ? 'selected' : '' ?>>My Drive (Root)</option>
                                        <?php if ($folderId !== 'root'): ?>
                                            <option value="<?= e($folderId) ?>" selected><?= e($folderName) ?> (Current)</option>
                                        <?php endif; ?>
                                    </select>
                                    <small class="text-muted">Click "Load Drive Folders" to browse your existing Google Drive folders.</small>
                                </div>

                                <div class="input-group input-group-sm mb-2">
                                    <input type="text" class="form-control" id="newDriveFolderName" placeholder="Create new folder in Drive (e.g. DMS Backups)" <?= !$isConnected ? 'disabled' : '' ?>>
                                    <button type="button" class="btn btn-outline-success" id="btnCreateDriveFolder" <?= !$isConnected ? 'disabled' : '' ?>>
                                        <i class="bi bi-folder-plus me-1"></i> Create &amp; Select
                                    </button>
                                </div>

                                <div class="input-group input-group-sm mb-2">
                                    <input type="text" class="form-control" id="pasteDriveFolderInput" placeholder="Or paste Google Drive Folder URL / ID (e.g. KhSoft-Clients-Backup)" <?= !$isConnected ? 'disabled' : '' ?>>
                                    <button type="button" class="btn btn-outline-secondary" id="btnVerifyDriveFolder" <?= !$isConnected ? 'disabled' : '' ?>>
                                        <i class="bi bi-check2-circle me-1"></i> Use Folder
                                    </button>
                                </div>

                                <div class="form-check form-switch pt-2 border-top mb-1">
                                    <input class="form-check-input" type="checkbox" id="backupUseBizSubfolder" name="backup_gdrive_use_business_subfolder" value="1" <?= $useBizSub ? 'checked' : '' ?>>
                                    <label class="form-check-label small fw-semibold text-navy" for="backupUseBizSubfolder">
                                        Auto-create &amp; save inside Business Name subfolder
                                    </label>
                                </div>
                                <div class="small bg-white border rounded px-2 py-1 text-muted">
                                    <i class="bi bi-diagram-3 text-primary me-1"></i>
                                    Path: <strong id="folderPathPreview"><?= e($folderName) ?><?= $useBizSub ? ' / ' . e($bizFolderName) : '' ?></strong>
                                    <span class="text-secondary">(auto-creates <code><?= e($bizFolderName) ?></code> once if not present)</span>
                                </div>
                            </div>

                            <!-- Format & Retention -->
                            <div class="row g-2 mb-3">
                                <div class="col-md-4">
                                    <label class="form-label small fw-semibold">Backup Format</label>
                                    <select class="form-select form-select-sm" name="backup_format" id="backupFormat">
                                        <option value="zip" <?= $backupFormat === 'zip' ? 'selected' : '' ?>>ZIP (Compressed .sql)</option>
                                        <option value="sql" <?= $backupFormat === 'sql' ? 'selected' : '' ?>>Plain .sql</option>
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label small fw-semibold">Keep in Google Drive</label>
                                    <select class="form-select form-select-sm" name="backup_drive_keep_count" id="backupDriveKeep">
                                        <option value="0" <?= $driveKeep === 0 ? 'selected' : '' ?>>Keep All</option>
                                        <option value="7" <?= $driveKeep === 7 ? 'selected' : '' ?>>Last 7 Backups</option>
                                        <option value="15" <?= $driveKeep === 15 ? 'selected' : '' ?>>Last 15 Backups</option>
                                        <option value="30" <?= $driveKeep === 30 ? 'selected' : '' ?>>Last 30 Backups</option>
                                        <option value="60" <?= $driveKeep === 60 ? 'selected' : '' ?>>Last 60 Backups</option>
                                        <option value="90" <?= $driveKeep === 90 ? 'selected' : '' ?>>Last 90 Backups</option>
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label small fw-semibold">Keep Locally on Host</label>
                                    <select class="form-select form-select-sm" name="backup_local_keep_count" id="backupLocalKeep">
                                        <option value="0" <?= $localKeep === 0 ? 'selected' : '' ?>>0 (Delete after Drive upload)</option>
                                        <option value="3" <?= $localKeep === 3 ? 'selected' : '' ?>>Last 3 Backups</option>
                                        <option value="5" <?= $localKeep === 5 ? 'selected' : '' ?>>Last 5 Backups</option>
                                        <option value="10" <?= $localKeep === 10 ? 'selected' : '' ?>>Last 10 Backups</option>
                                    </select>
                                </div>
                            </div>

                            <div class="form-check form-switch mb-3">
                                <input class="form-check-input" type="checkbox" id="backupPseudoCron" name="backup_pseudo_cron" value="1" <?= $pseudoCron ? 'checked' : '' ?>>
                                <label class="form-check-label small" for="backupPseudoCron">
                                    <strong>Traffic Fallback:</strong> If cron didn't run after the scheduled time, automatically trigger backup in background when any staff member opens DMS.
                                </label>
                            </div>

                            <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center pt-2 border-top">
                                <button type="submit" class="btn btn-navy fw-semibold px-4" id="btnSaveBackupSettings">
                                    <i class="bi bi-check-circle me-1"></i> Save Backup Settings
                                </button>
                                <button type="button" class="btn btn-outline-success fw-semibold" id="btnRunManualBackup2">
                                    <i class="bi bi-play-circle-fill me-1"></i> Test &amp; Backup Now
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>

        <!-- Backup History Table -->
        <div class="card border-0 shadow-sm mt-4">
            <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center">
                <div class="d-flex align-items-center">
                    <i class="bi bi-clock-history text-primary me-2 fs-5"></i>
                    <h6 class="mb-0 fw-bold text-navy">Recent Backup History</h6>
                </div>
                <span class="text-muted small">Showing last <?= count($logs) ?> runs</span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 small dms-datatable">
                        <thead class="table-light">
                            <tr>
                                <th class="ps-3">Date &amp; Time</th>
                                <th>Trigger</th>
                                <th>Filename</th>
                                <th>Size</th>
                                <th>Google Drive</th>
                                <th>Status</th>
                                <th>Details</th>
                                <th class="text-end pe-3">Local File</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($logs)): ?>
                                <tr>
                                    <td colspan="8" class="text-center text-muted py-4">
                                        <i class="bi bi-inbox fs-4 d-block mb-1"></i>
                                        No backups recorded yet. Click <strong>Backup Now</strong> to run your first backup.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($logs as $log): ?>
                                    <?php
                                        $localExists = !empty($log['local_path']) && is_file($backupStorageDir . DIRECTORY_SEPARATOR . basename((string)$log['local_path']));
                                        $rowBadge = match ($log['status']) {
                                            'success' => 'bg-success',
                                            'partial' => 'bg-warning text-dark',
                                            'running' => 'bg-info text-dark',
                                            default   => 'bg-danger'
                                        };
                                        $trigLabel = match ($log['trigger_type']) {
                                            'cron'        => 'Cron (Auto)',
                                            'pseudo_cron' => 'Fallback (Auto)',
                                            default       => 'Manual'
                                        };
                                    ?>
                                    <tr>
                                        <td class="ps-3 text-nowrap"><?= e(format_datetime($log['created_at'])) ?></td>
                                        <td><span class="badge bg-light text-dark border"><?= e($trigLabel) ?></span></td>
                                        <td class="font-monospace"><?= e($log['filename']) ?></td>
                                        <td class="text-nowrap"><?= e(backup_format_bytes((int)$log['file_size'])) ?></td>
                                        <td>
                                            <?php if ($log['drive_status'] === 'uploaded' && !empty($log['drive_web_link'])): ?>
                                                <a href="<?= e($log['drive_web_link']) ?>" target="_blank" rel="noopener" class="badge bg-success bg-opacity-10 text-success border border-success text-decoration-none">
                                                    <i class="bi bi-box-arrow-up-right me-1"></i>Uploaded
                                                </a>
                                            <?php elseif ($log['drive_status'] === 'failed'): ?>
                                                <span class="badge bg-danger bg-opacity-10 text-danger border border-danger">Failed</span>
                                            <?php else: ?>
                                                <span class="badge bg-secondary bg-opacity-10 text-secondary border"><?= e(ucfirst($log['drive_status'])) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td><span class="badge <?= $rowBadge ?>"><?= e(ucfirst($log['status'])) ?></span></td>
                                        <td class="text-muted" style="max-width: 280px;">
                                            <div class="text-truncate" title="<?= e((string)$log['message']) ?>"><?= e((string)$log['message']) ?></div>
                                        </td>
                                        <td class="text-end pe-3 text-nowrap">
                                            <?php if ($localExists): ?>
                                                <a href="<?= APP_URL ?>/ajax/settings/gdrive_backup.php?action=download_local&file=<?= urlencode(basename((string)$log['local_path'])) ?>"
                                                   class="btn btn-xs btn-outline-primary py-0 px-2" title="Download">
                                                    <i class="bi bi-download"></i>
                                                </a>
                                                <button type="button" class="btn btn-xs btn-outline-danger py-0 px-2 btn-delete-local"
                                                        data-filename="<?= e(basename((string)$log['local_path'])) ?>" title="Delete Local Copy">
                                                    <i class="bi bi-trash"></i>
                                                </button>
                                            <?php else: ?>
                                                <span class="text-muted">—</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const ajaxUrl = '<?= APP_URL ?>/ajax/settings/gdrive_backup.php';

    async function postBackupAction(action, payload = {}) {
        const fd = new FormData();
        fd.append('action', action);
        Object.entries(payload).forEach(([k, v]) => fd.append(k, v));

        const res = await fetch(ajaxUrl, {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: fd
        });
        return res.json();
    }

    document.querySelectorAll('.btn-copy').forEach(btn => {
        btn.addEventListener('click', async function() {
            const target = document.querySelector(btn.dataset.copyTarget);
            if (!target) return;
            try {
                await navigator.clipboard.writeText(target.value);
                showToast('Copied to clipboard!', 'success');
            } catch (e) {
                target.select();
                document.execCommand('copy');
                showToast('Copied to clipboard!', 'success');
            }
        });
    });

    async function callAppsScriptRelay(url, secret, action, payload = {}) {
        const resp = await fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'text/plain;charset=utf-8' },
            body: JSON.stringify(Object.assign({}, payload, { action: action, secret: secret }))
        });
        const text = await resp.text();
        let json;
        try {
            json = JSON.parse(text);
        } catch (e) {
            if (text.toLowerCase().includes('accounts.google.com') || text.toLowerCase().includes('<html')) {
                throw new Error('Google Apps Script returned a login page. Set "Who has access" to "Anyone" and deploy a New Version.');
            }
            throw new Error('Unexpected response from Google Apps Script.');
        }
        if (!json.success) {
            throw new Error(json.message || 'Google Apps Script error.');
        }
        return json;
    }

    async function performRelayUpload(res) {
        let uploadPayload = Object.assign({}, res.upload_payload || {});
        let driveSubfolderMeta = null;

        try {
            if (uploadPayload.business_subfolder) {
                const pingRes = await callAppsScriptRelay(res.apps_script_url, res.secret, 'ping', {});
                if ((pingRes.version || 1) < 2) {
                    const listRes = await callAppsScriptRelay(res.apps_script_url, res.secret, 'list_folders', {});
                    const targetName = uploadPayload.business_subfolder.trim().toLowerCase();
                    const match = (listRes.folders || []).find(f => (f.name || '').trim().toLowerCase() === targetName);
                    if (match) {
                        uploadPayload.folder_id = match.id;
                        driveSubfolderMeta = { id: match.id, name: match.name, webViewLink: match.webViewLink, created: false };
                    } else {
                        const created = await callAppsScriptRelay(res.apps_script_url, res.secret, 'create_folder', {
                            folder_name: uploadPayload.business_subfolder,
                            parent_id: res.fallback_create_parent_id || 'root'
                        });
                        uploadPayload.folder_id = created.folder.id;
                        driveSubfolderMeta = Object.assign({}, created.folder, { created: true });
                    }
                    uploadPayload.business_subfolder = '';
                }
            }

            const driveRes = await callAppsScriptRelay(res.apps_script_url, res.secret, 'upload', uploadPayload);
            if (!driveRes.subfolder && driveSubfolderMeta) {
                driveRes.subfolder = driveSubfolderMeta;
            }
            return await postBackupAction('confirm_upload_relay', {
                log_id: res.log_id,
                ok: '1',
                drive_response_json: JSON.stringify(driveRes)
            });
        } catch (err) {
            return await postBackupAction('confirm_upload_relay', {
                log_id: res.log_id,
                ok: '0',
                error_message: err.message || 'Relay upload failed'
            });
        }
    }

    document.getElementById('btnSaveAppsScript')?.addEventListener('click', async function() {
        const url = document.getElementById('appsScriptUrlInput').value.trim();
        if (!url) {
            showToast('Please paste your Google Apps Script Web App URL first.', 'warning');
            document.getElementById('appsScriptUrlInput').focus();
            return;
        }
        const btn = this;
        const orig = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Connecting...';
        try {
            let res = await postBackupAction('save_apps_script', { web_app_url: url });
            if (res.needs_browser_relay) {
                const pingRes = await callAppsScriptRelay(res.apps_script_url, res.secret, 'ping', {});
                res = await postBackupAction('confirm_apps_script_relay', {
                    web_app_url: res.apps_script_url,
                    email: pingRes.email || ''
                });
            }
            showToast(res.message || 'Done', res.success ? 'success' : 'danger');
            if (res.success) setTimeout(() => window.location.reload(), 700);
        } catch (err) {
            showToast('Error: ' + err.message, 'danger');
        } finally {
            btn.disabled = false;
            btn.innerHTML = orig;
        }
    });

    async function saveCredentials() {
        const clientId = document.getElementById('gdriveClientId').value.trim();
        const clientSecret = document.getElementById('gdriveClientSecret').value.trim();
        return postBackupAction('save_credentials', { client_id: clientId, client_secret: clientSecret });
    }

    document.getElementById('btnSaveCredentials')?.addEventListener('click', async function() {
        const btn = this;
        btn.disabled = true;
        try {
            const res = await saveCredentials();
            showToast(res.message || 'Done', res.success ? 'success' : 'danger');
        } catch (err) {
            showToast('Error: ' + err.message, 'danger');
        } finally {
            btn.disabled = false;
        }
    });

    document.getElementById('btnConnectGoogle')?.addEventListener('click', async function() {
        const clientId = document.getElementById('gdriveClientId').value.trim();
        if (!clientId) {
            showToast('Please enter your Google Client ID first.', 'warning');
            document.getElementById('gdriveClientId').focus();
            return;
        }
        const btn = this;
        btn.disabled = true;
        try {
            const res = await saveCredentials();
            if (!res.success) {
                showToast(res.message || 'Failed to save credentials', 'danger');
                btn.disabled = false;
                return;
            }
            window.location.href = '<?= APP_URL ?>/modules/settings/google_drive_backup.php?action=connect_google';
        } catch (err) {
            showToast('Error: ' + err.message, 'danger');
            btn.disabled = false;
        }
    });

    document.getElementById('btnDisconnectDrive')?.addEventListener('click', async function() {
        if (!confirm('Disconnect Google Drive? Scheduled uploads will pause until reconnected.')) return;
        const res = await postBackupAction('disconnect_drive');
        showToast(res.message, res.success ? 'success' : 'danger');
        if (res.success) setTimeout(() => window.location.reload(), 600);
    });

    const folderSelect = document.getElementById('driveFolderSelect');
    const hiddenFolderId = document.getElementById('backupFolderId');
    const hiddenFolderName = document.getElementById('backupFolderName');
    const useBizSubSwitch = document.getElementById('backupUseBizSubfolder');
    const folderPathPreview = document.getElementById('folderPathPreview');
    const bizFolderLabel = <?= json_encode($bizFolderName) ?>;

    function refreshPathPreview() {
        if (!folderPathPreview) return;
        const base = hiddenFolderName.value || 'My Drive (Root)';
        folderPathPreview.textContent = (useBizSubSwitch && useBizSubSwitch.checked) ? `${base} / ${bizFolderLabel}` : base;
    }

    folderSelect?.addEventListener('change', function() {
        const opt = this.options[this.selectedIndex];
        hiddenFolderId.value = this.value;
        hiddenFolderName.value = opt ? opt.textContent.replace(' (Current)', '').trim() : this.value;
        refreshPathPreview();
    });

    useBizSubSwitch?.addEventListener('change', refreshPathPreview);

    document.getElementById('btnLoadDriveFolders')?.addEventListener('click', async function() {
        const btn = this;
        const orig = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Loading...';
        try {
            let res = await postBackupAction('list_folders');
            if (res.needs_browser_relay) {
                res = await callAppsScriptRelay(res.apps_script_url, res.secret, 'list_folders', res.payload || {});
            }
            if (!res.success) {
                showToast(res.message || 'Could not load folders', 'danger');
                return;
            }
            const currentId = hiddenFolderId.value || 'root';
            folderSelect.innerHTML = '<option value="root">My Drive (Root)</option>';
            (res.folders || []).forEach(f => {
                const opt = document.createElement('option');
                opt.value = f.id;
                opt.textContent = f.name;
                if (f.id === currentId) opt.selected = true;
                folderSelect.appendChild(opt);
            });
            showToast(`Loaded ${(res.folders || []).length} folders from your Google Drive.`, 'success');
        } catch (err) {
            showToast('Error loading folders: ' + err.message, 'danger');
        } finally {
            btn.disabled = false;
            btn.innerHTML = orig;
        }
    });

    document.getElementById('btnCreateDriveFolder')?.addEventListener('click', async function() {
        const input = document.getElementById('newDriveFolderName');
        const name = input.value.trim();
        if (!name) {
            showToast('Enter a folder name to create (e.g. DMS Backups).', 'warning');
            input.focus();
            return;
        }
        const btn = this;
        btn.disabled = true;
        try {
            let res = await postBackupAction('create_folder', { folder_name: name, parent_id: 'root' });
            if (res.needs_browser_relay) {
                const created = await callAppsScriptRelay(res.apps_script_url, res.secret, 'create_folder', res.payload || {});
                await postBackupAction('confirm_folder_relay', { folder_id: created.folder.id, folder_name: created.folder.name });
                res = { success: true, folder: created.folder, message: `Folder "${created.folder.name}" created in Google Drive and selected!` };
            }
            if (res.success && res.folder) {
                const opt = document.createElement('option');
                opt.value = res.folder.id;
                opt.textContent = res.folder.name;
                opt.selected = true;
                folderSelect.appendChild(opt);
                hiddenFolderId.value = res.folder.id;
                hiddenFolderName.value = res.folder.name;
                input.value = '';
                document.getElementById('summaryFolderName').textContent = res.folder.name;
                document.getElementById('summaryFolderLink').href = res.folder.webViewLink;
                showToast(res.message, 'success');
            } else {
                showToast(res.message || 'Failed to create folder', 'danger');
            }
        } catch (err) {
            showToast('Error: ' + err.message, 'danger');
        } finally {
            btn.disabled = false;
        }
    });

    document.getElementById('btnVerifyDriveFolder')?.addEventListener('click', async function() {
        const input = document.getElementById('pasteDriveFolderInput');
        const val = input.value.trim();
        if (!val) {
            showToast('Paste a Google Drive folder link or ID.', 'warning');
            input.focus();
            return;
        }
        const btn = this;
        btn.disabled = true;
        try {
            let res = await postBackupAction('verify_folder', { folder_input: val });
            if (res.needs_browser_relay) {
                const verified = await callAppsScriptRelay(res.apps_script_url, res.secret, 'verify_folder', res.payload || {});
                res = { success: true, folder: verified.folder, message: `Verified folder: "${verified.folder.name}"` };
            }
            if (res.success && res.folder) {
                let existing = Array.from(folderSelect.options).find(o => o.value === res.folder.id);
                if (!existing) {
                    existing = document.createElement('option');
                    existing.value = res.folder.id;
                    existing.textContent = res.folder.name;
                    folderSelect.appendChild(existing);
                }
                folderSelect.value = res.folder.id;
                hiddenFolderId.value = res.folder.id;
                hiddenFolderName.value = res.folder.name;
                input.value = '';
                showToast(res.message + ' — Remember to click Save Backup Settings!', 'success');
            } else {
                showToast(res.message || 'Invalid folder', 'danger');
            }
        } catch (err) {
            showToast('Error: ' + err.message, 'danger');
        } finally {
            btn.disabled = false;
        }
    });

    document.getElementById('backupSettingsForm')?.addEventListener('submit', async function(e) {
        e.preventDefault();
        const btn = document.getElementById('btnSaveBackupSettings');
        const orig = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Saving...';
        try {
            const fd = new FormData(this);
            fd.append('action', 'save_settings');
            const res = await fetch(ajaxUrl, {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: fd
            }).then(r => r.json());

            showToast(res.message || 'Settings saved', res.success ? 'success' : 'danger');
            if (res.success) {
                setTimeout(() => window.location.reload(), 700);
            }
        } catch (err) {
            showToast('Error saving settings: ' + err.message, 'danger');
        } finally {
            btn.disabled = false;
            btn.innerHTML = orig;
        }
    });

    async function triggerManualBackup(btn) {
        const orig = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Backing up...';
        try {
            let res = await postBackupAction('run_manual');
            if (res.needs_browser_relay && res.relay_action === 'upload') {
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Uploading via Browser...';
                res = await performRelayUpload(res);
            }
            showToast(res.message || 'Backup finished', res.success ? 'success' : 'danger');
            if (res.success || res.status === 'failed' || res.status === 'partial') {
                setTimeout(() => window.location.reload(), 900);
            }
        } catch (err) {
            showToast('Backup error: ' + err.message, 'danger');
        } finally {
            btn.disabled = false;
            btn.innerHTML = orig;
        }
    }

    document.getElementById('btnRunManualBackup')?.addEventListener('click', function() { triggerManualBackup(this); });
    document.getElementById('btnRunManualBackup2')?.addEventListener('click', function() { triggerManualBackup(this); });

    document.getElementById('btnRegenerateToken')?.addEventListener('click', async function() {
        if (!confirm('Regenerate secret cron token? Any existing cron-job.org / cPanel URL will stop working until updated.')) return;
        const res = await postBackupAction('regenerate_token');
        if (res.success && res.cron_url) {
            document.getElementById('backupCronUrl').value = res.cron_url;
        }
        showToast(res.message || 'Done', res.success ? 'success' : 'danger');
    });

    document.querySelectorAll('.btn-delete-local').forEach(btn => {
        btn.addEventListener('click', async function() {
            const fname = this.dataset.filename;
            if (!confirm(`Delete local backup file "${fname}" from server?`)) return;
            const res = await postBackupAction('delete_local', { filename: fname });
            showToast(res.message || 'Done', res.success ? 'success' : 'danger');
            if (res.success) setTimeout(() => window.location.reload(), 500);
        });
    });
});
</script>

<?php require_once INCLUDES_PATH . '/footer.php'; ?>
