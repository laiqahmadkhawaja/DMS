<?php
/**
 * DMS - Distribution Management System
 * Automated Database Backup & Google Drive Sync Service
 *
 * Designed for 100% compatibility with Free/Shared Hosting & XAMPP:
 * - Pure PHP PDO MySQL dumper (no exec() or mysqldump binary required)
 * - Pure PHP cURL Google OAuth 2.0 & Drive API v3 Resumable Upload (no Composer SDK required)
 * - Streaming file writes and 2MB chunked uploads for low memory footprint
 */

if (!defined('DMS_RUNNING')) {
    exit('Direct access not permitted.');
}

define('GDRIVE_OAUTH_AUTH_URL', 'https://accounts.google.com/o/oauth2/v2/auth');
define('GDRIVE_OAUTH_TOKEN_URL', 'https://oauth2.googleapis.com/token');
define('GDRIVE_OAUTH_REVOKE_URL', 'https://oauth2.googleapis.com/revoke');
define('GDRIVE_API_BASE', 'https://www.googleapis.com/drive/v3');
define('GDRIVE_UPLOAD_BASE', 'https://www.googleapis.com/upload/drive/v3');
define('GDRIVE_SCOPE', 'https://www.googleapis.com/auth/drive');

/**
 * Ensure storage/backups directory exists and is protected from direct HTTP access.
 */
function backup_ensure_storage_dir(): string {
    $dir = STORAGE_PATH . DIRECTORY_SEPARATOR . 'backups';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }

    $htaccess = $dir . DIRECTORY_SEPARATOR . '.htaccess';
    if (!file_exists($htaccess)) {
        @file_put_contents($htaccess, "# Deny direct HTTP access to backup files\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
    }

    $indexPhp = $dir . DIRECTORY_SEPARATOR . 'index.php';
    if (!file_exists($indexPhp)) {
        @file_put_contents($indexPhp, "<?php\nhttp_response_code(403);\nexit('Direct access not permitted.');\n");
    }

    return $dir;
}

/**
 * Get or generate the secret token used by unattended cron / webhook calls.
 */
function backup_get_cron_token(bool $regenerate = false): string {
    $token = $regenerate ? '' : get_setting('backup_cron_token', '', true);
    if ($token === '') {
        $token = bin2hex(random_bytes(24));
        update_setting('backup_cron_token', $token, 'backup');
    }
    return $token;
}

/**
 * Get the exact OAuth 2.0 Redirect URI for Google Cloud Console configuration.
 */
function backup_get_redirect_uri(): string {
    return rtrim(APP_URL, '/') . '/modules/settings/google_drive_backup.php?action=oauth_callback';
}

/**
 * Resolve configured DateTimeZone safely.
 */
function backup_get_timezone(): DateTimeZone {
    $tzName = trim(get_setting('backup_timezone', DEFAULT_TIMEZONE, true));
    if ($tzName === '') {
        $tzName = DEFAULT_TIMEZONE;
    }
    try {
        return new DateTimeZone($tzName);
    } catch (Throwable $e) {
        return new DateTimeZone(DEFAULT_TIMEZONE);
    }
}

/**
 * Extract a Google Drive Folder ID from a raw ID or full Google Drive URL.
 */
function backup_extract_folder_id(string $input): string {
    $input = trim($input);
    if ($input === '' || strtolower($input) === 'root') {
        return 'root';
    }
    if (preg_match('#/folders/([a-zA-Z0-9_-]+)#', $input, $m)) {
        return $m[1];
    }
    if (preg_match('#[?&]id=([a-zA-Z0-9_-]+)#', $input, $m)) {
        return $m[1];
    }
    if (preg_match('/^[a-zA-Z0-9_-]{10,}$/', $input)) {
        return $input;
    }
    return '';
}

/**
 * Format byte count into human-readable size.
 */
function backup_format_bytes(int $bytes): string {
    if ($bytes <= 0) {
        return '0 B';
    }
    $units = ['B', 'KB', 'MB', 'GB'];
    $i = (int)floor(log($bytes, 1024));
    $i = min($i, count($units) - 1);
    return round($bytes / (1024 ** $i), 2) . ' ' . $units[$i];
}

/**
 * Get active Google Drive connection mode ('apps_script' or 'oauth').
 */
function gdrive_get_mode(): string {
    $mode = trim(get_setting('backup_gdrive_mode', 'apps_script', true));
    return $mode === 'oauth' ? 'oauth' : 'apps_script';
}

/**
 * Get or generate the shared secret key for the Google Apps Script Web App.
 */
function backup_get_apps_script_secret(bool $regenerate = false): string {
    $secret = $regenerate ? '' : trim(get_setting('backup_apps_script_secret', '', true));
    if ($secret === '') {
        $secret = bin2hex(random_bytes(16));
        update_setting('backup_apps_script_secret', $secret, 'backup');
    }
    return $secret;
}

/**
 * Generate ready-to-paste Google Apps Script (Code.gs) source for the user.
 */
function gdrive_get_apps_script_template(): string {
    $secret = backup_get_apps_script_secret();
    return <<<JS
const SECRET_KEY = "{$secret}";

function doPost(e) {
  try {
    const data = JSON.parse(e.postData.contents);
    if (!data || data.secret !== SECRET_KEY) {
      return jsonOut({ success: false, message: "Unauthorized: invalid secret key." });
    }

    const action = data.action || "ping";

    if (action === "ping") {
      let email = "";
      try { email = Session.getEffectiveUser().getEmail() || ""; } catch (err) {}
      return jsonOut({
        success: true,
        version: 2,
        email: email || "Google Drive Connected",
        message: "Google Apps Script Bridge is connected!"
      });
    }

    if (action === "list_folders") {
      const folders = [];
      const it = DriveApp.getFolders();
      while (it.hasNext() && folders.length < 200) {
        const f = it.next();
        if (!f.isTrashed()) {
          folders.push({ id: f.getId(), name: f.getName(), webViewLink: f.getUrl() });
        }
      }
      folders.sort((a, b) => a.name.localeCompare(b.name));
      return jsonOut({ success: true, folders: folders });
    }

    if (action === "verify_folder") {
      const fid = data.folder_id || "root";
      if (fid === "root") {
        return jsonOut({
          success: true,
          folder: { id: "root", name: "My Drive (Root)", webViewLink: "https://drive.google.com/drive/my-drive" }
        });
      }
      const folder = DriveApp.getFolderById(fid);
      if (folder.isTrashed()) {
        return jsonOut({ success: false, message: "Folder is in Trash." });
      }
      return jsonOut({
        success: true,
        folder: { id: folder.getId(), name: folder.getName(), webViewLink: folder.getUrl() }
      });
    }

    if (action === "create_folder") {
      const name = (data.folder_name || "").trim();
      if (!name) return jsonOut({ success: false, message: "Folder name is required." });
      const parent = (data.parent_id && data.parent_id !== "root")
        ? DriveApp.getFolderById(data.parent_id)
        : DriveApp.getRootFolder();
      const created = parent.createFolder(name);
      return jsonOut({
        success: true,
        folder: { id: created.getId(), name: created.getName(), webViewLink: created.getUrl() }
      });
    }

    if (action === "upload") {
      let folder = (data.folder_id && data.folder_id !== "root")
        ? DriveApp.getFolderById(data.folder_id)
        : DriveApp.getRootFolder();

      let subfolderCreated = false;
      const subName = (data.business_subfolder || "").trim();
      if (subName) {
        let foundSub = null;
        const sit = folder.getFoldersByName(subName);
        while (sit.hasNext()) {
          const cand = sit.next();
          if (!cand.isTrashed()) {
            foundSub = cand;
            break;
          }
        }
        if (foundSub) {
          folder = foundSub;
        } else {
          folder = folder.createFolder(subName);
          subfolderCreated = true;
        }
      }

      const bytes = Utilities.base64Decode(data.content_base64);
      const blob = Utilities.newBlob(bytes, data.mime_type || "application/zip", data.filename);
      const file = folder.createFile(blob);
      file.setDescription("DMS Automated Backup (" + new Date().toISOString() + ")");

      const keep = parseInt(data.keep_count || "0", 10);
      let pruned = 0;
      if (keep > 0) {
        const existing = [];
        const fit = folder.getFiles();
        while (fit.hasNext()) {
          const item = fit.next();
          if (!item.isTrashed() && item.getName().indexOf("dms_backup_") === 0) {
            existing.push({ file: item, time: item.getDateCreated().getTime() });
          }
        }
        existing.sort((a, b) => b.time - a.time);
        for (let i = keep; i < existing.length; i++) {
          existing[i].file.setTrashed(true);
          pruned++;
        }
      }

      return jsonOut({
        success: true,
        file: { id: file.getId(), name: file.getName(), size: file.getSize(), webViewLink: file.getUrl() },
        subfolder: { id: folder.getId(), name: folder.getName(), webViewLink: folder.getUrl(), created: subfolderCreated },
        pruned: pruned
      });
    }

    return jsonOut({ success: false, message: "Unknown action: " + action });
  } catch (err) {
    return jsonOut({ success: false, message: String(err && err.message ? err.message : err) });
  }
}

function doGet() {
  return jsonOut({ success: true, status: "DMS Google Drive Bridge is active." });
}

function jsonOut(obj) {
  return ContentService.createTextOutput(JSON.stringify(obj))
    .setMimeType(ContentService.MimeType.JSON);
}
JS;
}

/**
 * Call the deployed Google Apps Script Web App (follows Google's 302 redirect cleanly).
 */
function gdrive_apps_script_call(string $action, array $payload = [], int $timeout = 120, ?string $overrideUrl = null): array {
    if (!function_exists('curl_init')) {
        throw new RuntimeException('PHP cURL extension is not enabled on this server.');
    }

    $url = trim($overrideUrl ?? get_setting('backup_apps_script_url', '', true));
    if ($url === '' || !preg_match('#^https://script\.google\.com/#i', $url)) {
        throw new RuntimeException('Please enter a valid Google Apps Script Web App URL (starts with https://script.google.com/).');
    }

    $body = json_encode(array_merge($payload, [
        'action' => $action,
        'secret' => backup_get_apps_script_secret()
    ]), JSON_UNESCAPED_UNICODE);

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json; charset=UTF-8', 'Accept: application/json']);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_MAXREDIRS, 5);
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

    $raw = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($raw === false) {
        throw new RuntimeException('Network error contacting Google Apps Script: ' . ($curlErr ?: 'Unknown error'));
    }

    $json = json_decode($raw, true);
    if (!is_array($json)) {
        if (stripos($raw, '<html') !== false || stripos($raw, 'accounts.google.com') !== false) {
            throw new RuntimeException('Google Apps Script returned a login page instead of JSON. In Apps Script Deploy settings, set "Who has access" to "Anyone" and deploy a New Version.');
        }
        throw new RuntimeException("Unexpected response from Google Apps Script (HTTP {$httpCode}).");
    }

    if (empty($json['success'])) {
        throw new RuntimeException((string)($json['message'] ?? 'Google Apps Script returned an error.'));
    }

    return $json;
}

/**
 * Detect whether an exception came from hosting blocking outbound cURL / DNS resolution.
 */
function gdrive_is_network_blocked_error(Throwable $e): bool {
    $msg = strtolower($e->getMessage());
    $needles = [
        'could not resolve host',
        'network error contacting google',
        'failed to connect',
        'connection timed out',
        'couldn\'t resolve host',
        'name lookup timed out',
        'operation timed out'
    ];
    foreach ($needles as $n) {
        if (str_contains($msg, $n)) {
            return true;
        }
    }
    return false;
}

/**
 * Check if Browser Relay mode is enabled (for restricted free hostings like InfinityFree).
 */
function gdrive_is_relay_mode(): bool {
    return get_setting('backup_gdrive_relay_mode', '0', true) === '1';
}

/**
 * Save & verify a Google Apps Script Web App URL.
 */
function gdrive_connect_apps_script(string $webAppUrl): array {
    $webAppUrl = trim($webAppUrl);
    $res = gdrive_apps_script_call('ping', [], 30, $webAppUrl);

    $email = trim((string)($res['email'] ?? 'Google Drive Connected'));
    update_setting('backup_gdrive_mode', 'apps_script', 'backup');
    update_setting('backup_apps_script_url', $webAppUrl, 'backup');
    update_setting('backup_apps_script_verified', '1', 'backup');
    update_setting('backup_gdrive_email', $email, 'backup');
    update_setting('backup_gdrive_relay_mode', '0', 'backup');

    return ['email' => $email, 'message' => (string)($res['message'] ?? 'Connected!')];
}

/**
 * Persist Apps Script connection verified via Browser Relay.
 */
function gdrive_confirm_apps_script_relay(string $webAppUrl, string $email = ''): array {
    $webAppUrl = trim($webAppUrl);
    if ($webAppUrl === '' || !preg_match('#^https://script\.google\.com/#i', $webAppUrl)) {
        throw new RuntimeException('Invalid Google Apps Script Web App URL.');
    }
    $cleanEmail = trim($email) !== '' ? trim($email) : 'Google Drive Connected';

    update_setting('backup_gdrive_mode', 'apps_script', 'backup');
    update_setting('backup_apps_script_url', $webAppUrl, 'backup');
    update_setting('backup_apps_script_verified', '1', 'backup');
    update_setting('backup_gdrive_email', $cleanEmail, 'backup');
    update_setting('backup_gdrive_relay_mode', '1', 'backup');

    return ['email' => $cleanEmail];
}

/**
 * Check if Google Drive is connected (supports both Apps Script Bridge and OAuth 2.0).
 */
function gdrive_is_connected(): bool {
    if (gdrive_get_mode() === 'apps_script') {
        $url      = trim(get_setting('backup_apps_script_url', '', true));
        $verified = get_setting('backup_apps_script_verified', '0', true) === '1';
        return $url !== '' && $verified;
    }

    $clientId     = trim(get_setting('backup_gdrive_client_id', '', true));
    $clientSecret = trim(get_setting('backup_gdrive_client_secret', '', true));
    $refreshToken = trim(get_setting('backup_gdrive_refresh_token', '', true));
    return $clientId !== '' && $clientSecret !== '' && $refreshToken !== '';
}

/**
 * Perform an HTTP request using cURL and return status, headers, and parsed body.
 */
function gdrive_http_request(string $url, string $method = 'GET', array $headers = [], $body = null, int $timeout = 60): array {
    if (!function_exists('curl_init')) {
        throw new RuntimeException('PHP cURL extension is not enabled on this server.');
    }

    $ch = curl_init();
    $respHeaders = [];

    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

    curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($curl, $headerLine) use (&$respHeaders) {
        $len = strlen($headerLine);
        $parts = explode(':', $headerLine, 2);
        if (count($parts) === 2) {
            $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
        }
        return $len;
    });

    $upperMethod = strtoupper($method);
    if ($upperMethod === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
    } elseif ($upperMethod !== 'GET') {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $upperMethod);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
    }

    if (!empty($headers)) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    }

    $raw = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($raw === false) {
        throw new RuntimeException('Network error contacting Google: ' . ($curlErr ?: 'Unknown cURL error'));
    }

    $json = json_decode($raw, true);
    return [
        'status'  => $httpCode,
        'headers' => $respHeaders,
        'raw'     => $raw,
        'json'    => is_array($json) ? $json : null
    ];
}

/**
 * Extract human-readable error message from a Google API / OAuth JSON response.
 */
function gdrive_extract_error(array $resp, string $fallback = 'Google API request failed'): string {
    $json = $resp['json'] ?? null;
    if (is_array($json)) {
        if (!empty($json['error_description'])) {
            return (string)$json['error_description'];
        }
        if (isset($json['error']['message'])) {
            return (string)$json['error']['message'];
        }
        if (isset($json['error']) && is_string($json['error'])) {
            return $json['error'];
        }
    }
    return $fallback . ' (HTTP ' . ($resp['status'] ?? 0) . ')';
}

/**
 * Build Google OAuth 2.0 Authorization URL.
 */
function gdrive_get_auth_url(string $state): string {
    $clientId = trim(get_setting('backup_gdrive_client_id', '', true));
    if ($clientId === '') {
        throw new RuntimeException('Please save your Google Client ID and Client Secret first.');
    }

    $params = [
        'client_id'              => $clientId,
        'redirect_uri'           => backup_get_redirect_uri(),
        'response_type'          => 'code',
        'scope'                  => GDRIVE_SCOPE,
        'access_type'            => 'offline',
        'prompt'                 => 'consent',
        'include_granted_scopes' => 'true',
        'state'                  => $state
    ];

    return GDRIVE_OAUTH_AUTH_URL . '?' . http_build_query($params);
}

/**
 * Exchange OAuth authorization code for access + refresh tokens and persist them.
 */
function gdrive_exchange_code(string $code): array {
    $clientId     = trim(get_setting('backup_gdrive_client_id', '', true));
    $clientSecret = trim(get_setting('backup_gdrive_client_secret', '', true));

    if ($clientId === '' || $clientSecret === '') {
        throw new RuntimeException('Google Client ID or Client Secret is missing.');
    }

    $postBody = http_build_query([
        'code'          => $code,
        'client_id'     => $clientId,
        'client_secret' => $clientSecret,
        'redirect_uri'  => backup_get_redirect_uri(),
        'grant_type'    => 'authorization_code'
    ]);

    $resp = gdrive_http_request(
        GDRIVE_OAUTH_TOKEN_URL,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded'],
        $postBody,
        30
    );

    if ($resp['status'] < 200 || $resp['status'] >= 300 || empty($resp['json']['access_token'])) {
        throw new RuntimeException(gdrive_extract_error($resp, 'Failed to exchange authorization code'));
    }

    $data = $resp['json'];
    $accessToken = (string)$data['access_token'];
    $expiresIn   = (int)($data['expires_in'] ?? 3500);
    $expiresAt   = time() + max(60, $expiresIn - 60);

    update_setting('backup_gdrive_mode', 'oauth', 'backup');
    update_setting('backup_gdrive_access_token', $accessToken, 'backup');
    update_setting('backup_gdrive_token_expires_at', (string)$expiresAt, 'backup');

    if (!empty($data['refresh_token'])) {
        update_setting('backup_gdrive_refresh_token', (string)$data['refresh_token'], 'backup');
    }

    // Fetch connected Google account email
    $email = '';
    try {
        $about = gdrive_http_request(
            GDRIVE_API_BASE . '/about?fields=user(emailAddress,displayName)',
            'GET',
            ['Authorization: Bearer ' . $accessToken],
            null,
            20
        );
        if ($about['status'] >= 200 && $about['status'] < 300 && !empty($about['json']['user']['emailAddress'])) {
            $email = (string)$about['json']['user']['emailAddress'];
            update_setting('backup_gdrive_email', $email, 'backup');
        }
    } catch (Throwable $e) {
        // Non-fatal: token is already saved
    }

    return [
        'email'             => $email,
        'has_refresh_token' => !empty($data['refresh_token']) || trim(get_setting('backup_gdrive_refresh_token', '', true)) !== ''
    ];
}

/**
 * Get a valid Google Drive Access Token, refreshing automatically via refresh_token if expired.
 */
function gdrive_get_valid_access_token(): string {
    $accessToken = trim(get_setting('backup_gdrive_access_token', '', true));
    $expiresAt   = (int)get_setting('backup_gdrive_token_expires_at', '0', true);

    if ($accessToken !== '' && $expiresAt > (time() + 60)) {
        return $accessToken;
    }

    $clientId     = trim(get_setting('backup_gdrive_client_id', '', true));
    $clientSecret = trim(get_setting('backup_gdrive_client_secret', '', true));
    $refreshToken = trim(get_setting('backup_gdrive_refresh_token', '', true));

    if ($clientId === '' || $clientSecret === '' || $refreshToken === '') {
        throw new RuntimeException('Google Drive is not connected. Please connect your Google account in Google Drive Backup Settings.');
    }

    $postBody = http_build_query([
        'client_id'     => $clientId,
        'client_secret' => $clientSecret,
        'refresh_token' => $refreshToken,
        'grant_type'    => 'refresh_token'
    ]);

    $resp = gdrive_http_request(
        GDRIVE_OAUTH_TOKEN_URL,
        'POST',
        ['Content-Type: application/x-www-form-urlencoded'],
        $postBody,
        30
    );

    if ($resp['status'] < 200 || $resp['status'] >= 300 || empty($resp['json']['access_token'])) {
        $err = gdrive_extract_error($resp, 'Failed to refresh Google Drive access token');
        if (stripos($err, 'invalid_grant') !== false || stripos($err, 'expired') !== false || stripos($err, 'revoked') !== false) {
            $err .= ' — Please reconnect Google Drive (and ensure your Google Cloud OAuth Consent Screen is set to Production, not Testing).';
        }
        throw new RuntimeException($err);
    }

    $newToken  = (string)$resp['json']['access_token'];
    $expiresIn = (int)($resp['json']['expires_in'] ?? 3500);
    $newExpiry = time() + max(60, $expiresIn - 60);

    update_setting('backup_gdrive_access_token', $newToken, 'backup');
    update_setting('backup_gdrive_token_expires_at', (string)$newExpiry, 'backup');

    return $newToken;
}

/**
 * Disconnect Google Drive and clear stored connection credentials.
 */
function gdrive_disconnect(): void {
    if (gdrive_get_mode() === 'apps_script') {
        update_setting('backup_apps_script_verified', '0', 'backup');
        update_setting('backup_apps_script_url', '', 'backup');
        update_setting('backup_gdrive_email', '', 'backup');
        return;
    }

    $token = trim(get_setting('backup_gdrive_refresh_token', '', true));
    if ($token !== '') {
        try {
            gdrive_http_request(
                GDRIVE_OAUTH_REVOKE_URL,
                'POST',
                ['Content-Type: application/x-www-form-urlencoded'],
                http_build_query(['token' => $token]),
                10
            );
        } catch (Throwable $e) {
            // Ignore revoke network errors when disconnecting locally
        }
    }

    update_setting('backup_gdrive_refresh_token', '', 'backup');
    update_setting('backup_gdrive_access_token', '', 'backup');
    update_setting('backup_gdrive_token_expires_at', '0', 'backup');
    update_setting('backup_gdrive_email', '', 'backup');
}

/**
 * List Google Drive folders accessible to the connected account.
 */
function gdrive_list_folders(string $search = ''): array {
    if (gdrive_get_mode() === 'apps_script') {
        $res = gdrive_apps_script_call('list_folders', [], 45);
        $folders = $res['folders'] ?? [];
        $search = trim($search);
        if ($search !== '') {
            $folders = array_values(array_filter($folders, static fn($f) => stripos((string)($f['name'] ?? ''), $search) !== false));
        }
        return $folders;
    }

    $token = gdrive_get_valid_access_token();
    $q = "mimeType = 'application/vnd.google-apps.folder' and trashed = false";
    $search = trim($search);
    if ($search !== '') {
        $escaped = str_replace(["\\", "'"], ["\\\\", "\\'"], $search);
        $q .= " and name contains '{$escaped}'";
    }

    $url = GDRIVE_API_BASE . '/files?' . http_build_query([
        'q'                         => $q,
        'fields'                    => 'files(id,name,parents,webViewLink)',
        'orderBy'                   => 'name',
        'pageSize'                  => 200,
        'supportsAllDrives'         => 'true',
        'includeItemsFromAllDrives' => 'true'
    ]);

    $resp = gdrive_http_request($url, 'GET', ['Authorization: Bearer ' . $token], null, 30);
    if ($resp['status'] < 200 || $resp['status'] >= 300) {
        throw new RuntimeException(gdrive_extract_error($resp, 'Unable to list Google Drive folders'));
    }

    return $resp['json']['files'] ?? [];
}

/**
 * Fetch and verify metadata for a specific Google Drive folder ID.
 */
function gdrive_get_folder_info(string $folderId): array {
    if ($folderId === '' || $folderId === 'root') {
        return [
            'id'          => 'root',
            'name'        => 'My Drive (Root)',
            'webViewLink' => 'https://drive.google.com/drive/my-drive'
        ];
    }

    if (gdrive_get_mode() === 'apps_script') {
        $res = gdrive_apps_script_call('verify_folder', ['folder_id' => $folderId], 30);
        if (empty($res['folder']['id'])) {
            throw new RuntimeException('Folder not found or inaccessible in Google Drive.');
        }
        return $res['folder'];
    }

    $token = gdrive_get_valid_access_token();
    $url = GDRIVE_API_BASE . '/files/' . rawurlencode($folderId) . '?' . http_build_query([
        'fields'            => 'id,name,mimeType,trashed,webViewLink',
        'supportsAllDrives' => 'true'
    ]);

    $resp = gdrive_http_request($url, 'GET', ['Authorization: Bearer ' . $token], null, 20);
    if ($resp['status'] < 200 || $resp['status'] >= 300 || empty($resp['json']['id'])) {
        throw new RuntimeException(gdrive_extract_error($resp, 'Folder not found or inaccessible in Google Drive'));
    }

    $file = $resp['json'];
    if (($file['mimeType'] ?? '') !== 'application/vnd.google-apps.folder') {
        throw new RuntimeException('The specified Google Drive ID is not a folder.');
    }
    if (!empty($file['trashed'])) {
        throw new RuntimeException('The specified Google Drive folder is in Trash.');
    }

    return [
        'id'          => (string)$file['id'],
        'name'        => (string)$file['name'],
        'webViewLink' => (string)($file['webViewLink'] ?? ('https://drive.google.com/drive/folders/' . $file['id']))
    ];
}

/**
 * Create a new folder in Google Drive and return its metadata.
 */
function gdrive_create_folder(string $folderName, string $parentId = 'root'): array {
    $folderName = trim($folderName);
    if ($folderName === '') {
        throw new RuntimeException('Folder name cannot be empty.');
    }

    if (gdrive_get_mode() === 'apps_script') {
        $res = gdrive_apps_script_call('create_folder', [
            'folder_name' => $folderName,
            'parent_id'   => $parentId !== '' ? $parentId : 'root'
        ], 30);
        if (empty($res['folder']['id'])) {
            throw new RuntimeException('Failed to create Google Drive folder via Apps Script.');
        }
        return $res['folder'];
    }

    $token = gdrive_get_valid_access_token();
    $payload = [
        'name'     => $folderName,
        'mimeType' => 'application/vnd.google-apps.folder',
        'parents'  => [$parentId !== '' ? $parentId : 'root']
    ];

    $resp = gdrive_http_request(
        GDRIVE_API_BASE . '/files?fields=id,name,webViewLink&supportsAllDrives=true',
        'POST',
        [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json; charset=UTF-8'
        ],
        json_encode($payload, JSON_UNESCAPED_UNICODE),
        30
    );

    if ($resp['status'] < 200 || $resp['status'] >= 300 || empty($resp['json']['id'])) {
        throw new RuntimeException(gdrive_extract_error($resp, 'Failed to create Google Drive folder'));
    }

    return [
        'id'          => (string)$resp['json']['id'],
        'name'        => (string)$resp['json']['name'],
        'webViewLink' => (string)($resp['json']['webViewLink'] ?? ('https://drive.google.com/drive/folders/' . $resp['json']['id']))
    ];
}

/**
 * Sanitize current Business Name into a clean Google Drive subfolder name.
 */
function backup_get_business_folder_name(): string {
    $raw = trim((string)get_setting('distributor_name', defined('CLIENT_NAME') ? CLIENT_NAME : 'DMS_Client', true));
    $clean = preg_replace('/[\\\\\\/:\*\?"<>\|]+/', '-', $raw);
    $clean = trim((string)preg_replace('/\s+/', ' ', (string)$clean));
    return $clean !== '' ? $clean : 'DMS_Client';
}

/**
 * Find or create (one-time) a business-named subfolder inside $parentId in OAuth mode.
 */
function gdrive_ensure_business_subfolder(string $parentId, string $subfolderName): array {
    $parentId = $parentId !== '' ? $parentId : 'root';
    $subfolderName = trim($subfolderName);
    if ($subfolderName === '') {
        return gdrive_get_folder_info($parentId);
    }

    $token = gdrive_get_valid_access_token();
    $escapedParent = str_replace(["\\", "'"], ["\\\\", "\\'"], $parentId);
    $escapedName   = str_replace(["\\", "'"], ["\\\\", "\\'"], $subfolderName);

    $q = "'{$escapedParent}' in parents and mimeType = 'application/vnd.google-apps.folder' and name = '{$escapedName}' and trashed = false";
    $url = GDRIVE_API_BASE . '/files?' . http_build_query([
        'q'                         => $q,
        'fields'                    => 'files(id,name,webViewLink)',
        'pageSize'                  => 5,
        'supportsAllDrives'         => 'true',
        'includeItemsFromAllDrives' => 'true'
    ]);

    $resp = gdrive_http_request($url, 'GET', ['Authorization: Bearer ' . $token], null, 30);
    if ($resp['status'] >= 200 && $resp['status'] < 300 && !empty($resp['json']['files'][0]['id'])) {
        $f = $resp['json']['files'][0];
        return [
            'id'          => (string)$f['id'],
            'name'        => (string)$f['name'],
            'webViewLink' => (string)($f['webViewLink'] ?? ('https://drive.google.com/drive/folders/' . $f['id'])),
            'created'     => false
        ];
    }

    $created = gdrive_create_folder($subfolderName, $parentId);
    $created['created'] = true;
    return $created;
}

/**
 * Resolve (and create one-time if missing) the Business Name subfolder inside $parentId.
 * Works uniformly across OAuth 2.0, Apps Script v2, and already-deployed Apps Script v1.
 */
function gdrive_resolve_target_folder(string $parentId, string $bizFolderName): array {
    $parentId = $parentId !== '' ? $parentId : 'root';
    $bizFolderName = trim($bizFolderName);
    if ($bizFolderName === '') {
        return [
            'id'                   => $parentId,
            'name'                 => '',
            'webViewLink'          => '',
            'created'              => false,
            'use_script_subfolder' => false
        ];
    }

    $cachedSubId    = trim(get_setting('backup_gdrive_resolved_subfolder_id', '', true));
    $cachedParentId = trim(get_setting('backup_gdrive_resolved_parent_id', '', true));
    $cachedSubName  = trim(get_setting('backup_gdrive_resolved_subfolder_name', '', true));

    if ($cachedSubId !== '' && $cachedParentId === $parentId && strcasecmp($cachedSubName, $bizFolderName) === 0) {
        try {
            $info = gdrive_get_folder_info($cachedSubId);
            return [
                'id'                   => $info['id'],
                'name'                 => $info['name'],
                'webViewLink'          => $info['webViewLink'],
                'created'              => false,
                'use_script_subfolder' => false
            ];
        } catch (Throwable $e) {
            // Cached subfolder no longer valid; re-resolve below
        }
    }

    if (gdrive_get_mode() === 'oauth') {
        $sub = gdrive_ensure_business_subfolder($parentId, $bizFolderName);
        update_setting('backup_gdrive_resolved_subfolder_id', $sub['id'], 'backup');
        update_setting('backup_gdrive_resolved_subfolder_url', $sub['webViewLink'], 'backup');
        update_setting('backup_gdrive_resolved_parent_id', $parentId, 'backup');
        update_setting('backup_gdrive_resolved_subfolder_name', $sub['name'], 'backup');
        $sub['use_script_subfolder'] = false;
        return $sub;
    }

    // Apps Script v2 handles exact-parent subfolder lookup inside upload()
    $ping = gdrive_apps_script_call('ping', [], 20);
    if ((int)($ping['version'] ?? 1) >= 2) {
        return [
            'id'                   => $parentId,
            'name'                 => $bizFolderName,
            'webViewLink'          => '',
            'created'              => false,
            'use_script_subfolder' => true
        ];
    }

    // Apps Script v1 fallback: check via list_folders and create once inside $parentId if missing
    $folders = gdrive_list_folders($bizFolderName);
    $exactMatch = null;
    foreach ($folders as $f) {
        if (isset($f['name']) && strcasecmp(trim((string)$f['name']), $bizFolderName) === 0) {
            $exactMatch = $f;
            break;
        }
    }

    $created = false;
    if ($exactMatch && !empty($exactMatch['id'])) {
        $sub = [
            'id'          => (string)$exactMatch['id'],
            'name'        => (string)$exactMatch['name'],
            'webViewLink' => (string)($exactMatch['webViewLink'] ?? ('https://drive.google.com/drive/folders/' . $exactMatch['id']))
        ];
    } else {
        $sub = gdrive_create_folder($bizFolderName, $parentId);
        $created = true;
    }

    update_setting('backup_gdrive_resolved_subfolder_id', $sub['id'], 'backup');
    update_setting('backup_gdrive_resolved_subfolder_url', $sub['webViewLink'], 'backup');
    update_setting('backup_gdrive_resolved_parent_id', $parentId, 'backup');
    update_setting('backup_gdrive_resolved_subfolder_name', $sub['name'], 'backup');

    $sub['created'] = $created;
    $sub['use_script_subfolder'] = false;
    return $sub;
}

/**
 * Upload a local backup file to Google Drive (Apps Script Bridge or OAuth 2MB Resumable Upload).
 */
function gdrive_upload_file(string $localPath, string $remoteName, string $folderId = 'root', int $keepCount = 0, string $businessSubfolder = ''): array {
    if (!is_file($localPath) || !is_readable($localPath)) {
        throw new RuntimeException("Backup file not readable: {$localPath}");
    }

    $fileSize = (int)filesize($localPath);
    if ($fileSize <= 0) {
        throw new RuntimeException('Backup file is empty.');
    }

    $ext      = strtolower(pathinfo($remoteName, PATHINFO_EXTENSION));
    $mimeType = $ext === 'zip' ? 'application/zip' : ($ext === 'gz' ? 'application/gzip' : 'application/sql');
    $targetId = $folderId !== '' ? $folderId : 'root';

    if (gdrive_get_mode() === 'apps_script') {
        if ($fileSize > 35 * 1024 * 1024) {
            throw new RuntimeException('Backup exceeds 35MB Apps Script upload limit. Switch to OAuth 2.0 mode for very large backups.');
        }
        $rawBytes = file_get_contents($localPath);
        if ($rawBytes === false) {
            throw new RuntimeException('Unable to read backup file.');
        }
        $res = gdrive_apps_script_call('upload', [
            'folder_id'          => $targetId,
            'business_subfolder' => trim($businessSubfolder),
            'filename'           => $remoteName,
            'mime_type'          => $mimeType,
            'content_base64'     => base64_encode($rawBytes),
            'keep_count'         => $keepCount
        ], 180);
        unset($rawBytes);

        if (empty($res['file']['id'])) {
            throw new RuntimeException('Apps Script upload completed without returning a file ID.');
        }
        return [
            'id'          => (string)$res['file']['id'],
            'name'        => (string)($res['file']['name'] ?? $remoteName),
            'size'        => (int)($res['file']['size'] ?? $fileSize),
            'webViewLink' => (string)($res['file']['webViewLink'] ?? ('https://drive.google.com/file/d/' . $res['file']['id'] . '/view')),
            'subfolder'   => $res['subfolder'] ?? null,
            'pruned'      => (int)($res['pruned'] ?? 0)
        ];
    }

    $subfolderInfo = null;
    if (trim($businessSubfolder) !== '') {
        $subfolderInfo = gdrive_ensure_business_subfolder($targetId, $businessSubfolder);
        $targetId = $subfolderInfo['id'];
    }

    $token    = gdrive_get_valid_access_token();

    $metadata = [
        'name'          => $remoteName,
        'parents'       => [$targetId],
        'description'   => 'DMS Automated Database Backup (' . date('Y-m-d H:i:s') . ')',
        'appProperties' => ['dms_backup' => '1']
    ];

    // Step 1: Initiate resumable upload session
    $initUrl = GDRIVE_UPLOAD_BASE . '/files?uploadType=resumable&supportsAllDrives=true&fields=id,name,size,webViewLink';
    $initResp = gdrive_http_request(
        $initUrl,
        'POST',
        [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json; charset=UTF-8',
            'X-Upload-Content-Type: ' . $mimeType,
            'X-Upload-Content-Length: ' . $fileSize
        ],
        json_encode($metadata, JSON_UNESCAPED_UNICODE),
        30
    );

    $uploadUri = $initResp['headers']['location'] ?? '';
    if ($initResp['status'] < 200 || $initResp['status'] >= 300 || $uploadUri === '') {
        throw new RuntimeException(gdrive_extract_error($initResp, 'Failed to start Google Drive upload session'));
    }

    // Step 2: Stream chunks (2MB = multiple of 256KB required by Google Drive Resumable API)
    $chunkSize = 2 * 1024 * 1024;
    $handle = fopen($localPath, 'rb');
    if ($handle === false) {
        throw new RuntimeException('Unable to open backup file for reading.');
    }

    $offset = 0;
    $finalJson = null;

    try {
        while ($offset < $fileSize) {
            $chunk = fread($handle, $chunkSize);
            if ($chunk === false) {
                throw new RuntimeException('Failed reading backup file chunk.');
            }
            $len = strlen($chunk);
            $end = $offset + $len - 1;

            $putResp = gdrive_http_request(
                $uploadUri,
                'PUT',
                [
                    'Content-Type: ' . $mimeType,
                    'Content-Length: ' . $len,
                    "Content-Range: bytes {$offset}-{$end}/{$fileSize}"
                ],
                $chunk,
                120
            );

            $status = $putResp['status'];
            if ($status === 200 || $status === 201) {
                $finalJson = $putResp['json'];
                break;
            }
            if ($status !== 308) {
                throw new RuntimeException(gdrive_extract_error($putResp, 'Google Drive chunk upload failed'));
            }

            $offset += $len;
        }
    } finally {
        fclose($handle);
    }

    if (empty($finalJson['id'])) {
        throw new RuntimeException('Google Drive upload completed without returning a file ID.');
    }

    return [
        'id'          => (string)$finalJson['id'],
        'name'        => (string)($finalJson['name'] ?? $remoteName),
        'size'        => (int)($finalJson['size'] ?? $fileSize),
        'webViewLink' => (string)($finalJson['webViewLink'] ?? ('https://drive.google.com/file/d/' . $finalJson['id'] . '/view')),
        'subfolder'   => $subfolderInfo
    ];
}

/**
 * Delete oldest DMS backup files in the configured Drive folder beyond $keepCount.
 */
function gdrive_cleanup_old_backups(string $folderId, int $keepCount): int {
    if ($keepCount <= 0) {
        return 0;
    }

    $token = gdrive_get_valid_access_token();
    $parent = $folderId !== '' ? $folderId : 'root';
    $escapedParent = str_replace(["\\", "'"], ["\\\\", "\\'"], $parent);

    $q = "'{$escapedParent}' in parents and trashed = false and (appProperties has { key='dms_backup' and value='1' } or name contains 'dms_backup_')";
    $url = GDRIVE_API_BASE . '/files?' . http_build_query([
        'q'                         => $q,
        'fields'                    => 'files(id,name,createdTime)',
        'orderBy'                   => 'createdTime desc',
        'pageSize'                  => 200,
        'supportsAllDrives'         => 'true',
        'includeItemsFromAllDrives' => 'true'
    ]);

    $resp = gdrive_http_request($url, 'GET', ['Authorization: Bearer ' . $token], null, 30);
    if ($resp['status'] < 200 || $resp['status'] >= 300) {
        return 0;
    }

    $files = $resp['json']['files'] ?? [];
    if (count($files) <= $keepCount) {
        return 0;
    }

    $deleted = 0;
    foreach (array_slice($files, $keepCount) as $oldFile) {
        if (empty($oldFile['id'])) {
            continue;
        }
        try {
            $delResp = gdrive_http_request(
                GDRIVE_API_BASE . '/files/' . rawurlencode((string)$oldFile['id']) . '?supportsAllDrives=true',
                'DELETE',
                ['Authorization: Bearer ' . $token],
                null,
                20
            );
            if ($delResp['status'] >= 200 && $delResp['status'] < 300) {
                $deleted++;
            }
        } catch (Throwable $e) {
            // Continue cleaning remaining files
        }
    }

    return $deleted;
}

/**
 * Escape a PDO database value for SQL INSERT output.
 */
function backup_quote_sql_value(PDO $pdo, $value): string {
    if ($value === null) {
        return 'NULL';
    }
    if (is_int($value) || is_float($value)) {
        return (string)$value;
    }
    return $pdo->quote((string)$value);
}

/**
 * Create a full MySQL database backup using pure PHP PDO (no mysqldump/exec needed).
 *
 * @return array ['filename' => string, 'filepath' => string, 'size' => int, 'tables' => int]
 */
function backup_create_database_dump(string $preferredFormat = 'zip'): array {
    @set_time_limit(300);
    @ini_set('memory_limit', '256M');

    $backupDir = backup_ensure_storage_dir();
    $pdo = db();

    $tz = backup_get_timezone();
    $now = new DateTimeImmutable('now', $tz);
    $stamp = $now->format('Y-m-d_His');
    $sqlFilename = "dms_backup_{$stamp}.sql";
    $sqlFilepath = $backupDir . DIRECTORY_SEPARATOR . $sqlFilename;

    $fp = fopen($sqlFilepath, 'wb');
    if ($fp === false) {
        throw new RuntimeException("Unable to create backup file in {$backupDir}. Check folder permissions.");
    }

    $tableCount = 0;

    try {
        $header = "-- ============================================================\n"
            . "-- DMS - Distribution Management System Database Backup\n"
            . "-- Generated At: " . $now->format('Y-m-d H:i:s T') . "\n"
            . "-- Database: " . DB_NAME . "\n"
            . "-- ============================================================\n\n"
            . "SET FOREIGN_KEY_CHECKS = 0;\n"
            . "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n"
            . "SET AUTOCOMMIT = 0;\n"
            . "START TRANSACTION;\n"
            . "SET time_zone = '" . (defined('DB_TIMEZONE') ? DB_TIMEZONE : '+05:00') . "';\n\n";
        fwrite($fp, $header);

        $fullTables = $pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM);
        $baseTables = [];
        $views = [];

        foreach ($fullTables as $row) {
            $name = (string)$row[0];
            $type = strtoupper((string)($row[1] ?? 'BASE TABLE'));
            if ($type === 'VIEW') {
                $views[] = $name;
            } else {
                $baseTables[] = $name;
            }
        }

        // Dump base tables
        foreach ($baseTables as $table) {
            $tableCount++;
            $qTable = '`' . str_replace('`', '``', $table) . '`';

            fwrite($fp, "-- ------------------------------------------------------------\n");
            fwrite($fp, "-- Table structure for {$qTable}\n");
            fwrite($fp, "-- ------------------------------------------------------------\n\n");
            fwrite($fp, "DROP TABLE IF EXISTS {$qTable};\n");

            $createRow = $pdo->query("SHOW CREATE TABLE {$qTable}")->fetch(PDO::FETCH_NUM);
            if (!empty($createRow[1])) {
                fwrite($fp, $createRow[1] . ";\n\n");
            }

            // Stream rows in chunks to keep memory usage low on free hosting
            $batchSize = 200;
            $offset = 0;
            $wroteDataHeader = false;

            while (true) {
                $stmt = $pdo->query("SELECT * FROM {$qTable} LIMIT {$batchSize} OFFSET {$offset}");
                $rows = $stmt->fetchAll(PDO::FETCH_NUM);
                if (empty($rows)) {
                    break;
                }

                if (!$wroteDataHeader) {
                    fwrite($fp, "-- Dumping data for {$qTable}\n");
                    $wroteDataHeader = true;
                }

                foreach (array_chunk($rows, 50) as $chunk) {
                    $valuesSql = [];
                    foreach ($chunk as $r) {
                        $escapedCols = [];
                        foreach ($r as $colVal) {
                            $escapedCols[] = backup_quote_sql_value($pdo, $colVal);
                        }
                        $valuesSql[] = '(' . implode(',', $escapedCols) . ')';
                    }
                    fwrite($fp, "INSERT INTO {$qTable} VALUES " . implode(",\n", $valuesSql) . ";\n");
                }

                if (count($rows) < $batchSize) {
                    break;
                }
                $offset += $batchSize;
            }

            if ($wroteDataHeader) {
                fwrite($fp, "\n");
            }
        }

        // Dump views
        foreach ($views as $view) {
            $qView = '`' . str_replace('`', '``', $view) . '`';
            $createRow = $pdo->query("SHOW CREATE VIEW {$qView}")->fetch(PDO::FETCH_NUM);
            if (!empty($createRow[1])) {
                $viewSql = preg_replace('/DEFINER=`[^`]+`@`[^`]+`\s*/i', '', $createRow[1]);
                fwrite($fp, "DROP VIEW IF EXISTS {$qView};\n");
                fwrite($fp, $viewSql . ";\n\n");
            }
        }

        fwrite($fp, "COMMIT;\nSET FOREIGN_KEY_CHECKS = 1;\n");
    } finally {
        fclose($fp);
    }

    $finalFilename = $sqlFilename;
    $finalFilepath = $sqlFilepath;

    if ($preferredFormat === 'zip') {
        if (class_exists('ZipArchive')) {
            $zipFilename = "dms_backup_{$stamp}.zip";
            $zipFilepath = $backupDir . DIRECTORY_SEPARATOR . $zipFilename;
            $zip = new ZipArchive();
            if ($zip->open($zipFilepath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
                $zip->addFile($sqlFilepath, $sqlFilename);
                $zip->close();
                @unlink($sqlFilepath);
                $finalFilename = $zipFilename;
                $finalFilepath = $zipFilepath;
            }
        } elseif (function_exists('gzopen')) {
            $gzFilename = "dms_backup_{$stamp}.sql.gz";
            $gzFilepath = $backupDir . DIRECTORY_SEPARATOR . $gzFilename;
            $in = fopen($sqlFilepath, 'rb');
            $gz = gzopen($gzFilepath, 'wb6');
            if ($in && $gz) {
                while (!feof($in)) {
                    gzwrite($gz, fread($in, 524288));
                }
                fclose($in);
                gzclose($gz);
                @unlink($sqlFilepath);
                $finalFilename = $gzFilename;
                $finalFilepath = $gzFilepath;
            }
        }
    }

    return [
        'filename' => $finalFilename,
        'filepath' => $finalFilepath,
        'size'     => (int)filesize($finalFilepath),
        'tables'   => $tableCount
    ];
}

/**
 * Clean up old local backup files in storage/backups/ beyond $keepCount.
 */
function backup_cleanup_local_files(int $keepCount, ?string $excludeFilename = null): int {
    $dir = backup_ensure_storage_dir();
    $files = glob($dir . DIRECTORY_SEPARATOR . 'dms_backup_*');
    if (!$files) {
        return 0;
    }

    usort($files, static fn($a, $b) => filemtime($b) <=> filemtime($a));

    $deleted = 0;
    if ($keepCount <= 0) {
        foreach ($files as $f) {
            if (@unlink($f)) {
                $deleted++;
            }
        }
        return $deleted;
    }

    foreach (array_slice($files, $keepCount) as $old) {
        if ($excludeFilename !== null && basename($old) === $excludeFilename) {
            continue;
        }
        if (@unlink($old)) {
            $deleted++;
        }
    }

    return $deleted;
}

/**
 * Check whether an automated daily backup is currently due based on saved schedule time.
 */
function backup_is_due_now(): array {
    $enabled = get_setting('backup_auto_enabled', '0', true) === '1';
    $tz = backup_get_timezone();
    $now = new DateTimeImmutable('now', $tz);
    $today = $now->format('Y-m-d');
    $scheduleTime = trim(get_setting('backup_schedule_time', '02:00', true));

    if (!$enabled) {
        return ['due' => false, 'reason' => 'Auto-backup is disabled.', 'today' => $today];
    }

    if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $scheduleTime)) {
        return ['due' => false, 'reason' => 'Invalid schedule time configured.', 'today' => $today];
    }

    $lastRunDate = trim(get_setting('backup_last_run_date', '', true));
    if ($lastRunDate === $today) {
        return ['due' => false, 'reason' => "Today's backup ({$today}) has already completed.", 'today' => $today];
    }

    $lockUntil = (int)get_setting('backup_lock_until', '0', true);
    if ($lockUntil > time()) {
        return ['due' => false, 'reason' => 'Another backup process is currently running.', 'today' => $today];
    }

    $scheduledDt = new DateTimeImmutable("{$today} {$scheduleTime}:00", $tz);
    if ($now < $scheduledDt) {
        return [
            'due'    => false,
            'reason' => "Scheduled time ({$scheduleTime}) has not arrived yet (current time: " . $now->format('H:i') . ').',
            'today'  => $today
        ];
    }

    // Cooldown: if the last automated attempt failed within the past 30 minutes, wait before retrying
    $lastStatus = trim(get_setting('backup_last_status', '', true));
    $lastRunAt  = trim(get_setting('backup_last_run_at', '', true));
    if ($lastStatus === 'failed' && $lastRunAt !== '') {
        try {
            $lastDt = new DateTimeImmutable($lastRunAt, $tz);
            if ($lastDt->format('Y-m-d') === $today && ($now->getTimestamp() - $lastDt->getTimestamp()) < 1800) {
                return [
                    'due'    => false,
                    'reason' => 'Previous attempt failed recently; waiting 30 minutes before retry.',
                    'today'  => $today
                ];
            }
        } catch (Throwable $e) {
            // Ignore malformed timestamp
        }
    }

    return [
        'due'           => true,
        'reason'        => "Scheduled backup for {$today} at {$scheduleTime} is due.",
        'today'         => $today,
        'schedule_time' => $scheduleTime
    ];
}

/**
 * Build relay upload payload from an already-created dump file.
 */
function backup_build_relay_upload_payload(int $logId, string $filepath, string $filename, int $fileSize, string $triggerType): array {
    if ($fileSize > 25 * 1024 * 1024) {
        throw new RuntimeException('Backup exceeds 25MB browser relay upload limit.');
    }

    $ext      = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    $mimeType = $ext === 'zip' ? 'application/zip' : ($ext === 'gz' ? 'application/gzip' : 'application/sql');
    $folderId = trim(get_setting('backup_gdrive_folder_id', 'root', true)) ?: 'root';
    $useBiz   = get_setting('backup_gdrive_use_business_subfolder', '1', true) === '1';
    $bizName  = $useBiz ? backup_get_business_folder_name() : '';

    $targetFolderId = $folderId;
    $scriptSubName  = $bizName;
    if ($useBiz && $bizName !== '') {
        $cachedSubId    = trim(get_setting('backup_gdrive_resolved_subfolder_id', '', true));
        $cachedParentId = trim(get_setting('backup_gdrive_resolved_parent_id', '', true));
        $cachedSubName  = trim(get_setting('backup_gdrive_resolved_subfolder_name', '', true));
        if ($cachedSubId !== '' && $cachedParentId === $folderId && strcasecmp($cachedSubName, $bizName) === 0) {
            $targetFolderId = $cachedSubId;
            $scriptSubName  = '';
        }
    }

    $rawBytes = file_get_contents($filepath);
    if ($rawBytes === false) {
        throw new RuntimeException('Unable to read backup file for relay upload.');
    }

    if ($logId > 0) {
        db_execute(
            "UPDATE backup_logs SET filename = ?, file_size = ?, local_path = ?, drive_folder_id = ?, local_status = 'saved', drive_status = 'pending', message = ? WHERE id = ?",
            [$filename, $fileSize, basename($filepath), $targetFolderId, 'Prepared dump for browser relay upload...', $logId]
        );
    }

    return [
        'success'             => false,
        'needs_browser_relay' => true,
        'relay_action'        => 'upload',
        'log_id'              => $logId,
        'trigger_type'        => $triggerType,
        'apps_script_url'     => trim(get_setting('backup_apps_script_url', '', true)),
        'secret'              => backup_get_apps_script_secret(),
        'upload_payload'      => [
            'folder_id'          => $targetFolderId,
            'business_subfolder' => $scriptSubName,
            'filename'           => $filename,
            'mime_type'          => $mimeType,
            'content_base64'     => base64_encode($rawBytes),
            'keep_count'         => (int)get_setting('backup_drive_keep_count', '30', true)
        ],
        'fallback_create_parent_id' => $folderId,
        'fallback_biz_name'         => $bizName,
        'use_business_subfolder'    => $useBiz
    ];
}

/**
 * Finalize a backup_logs entry after the Browser Relay uploaded the dump to Google Apps Script.
 */
function backup_finalize_relay_upload(int $logId, bool $ok, array $driveData = [], string $errorMsg = ''): array {
    $tz = backup_get_timezone();
    $now = new DateTimeImmutable('now', $tz);
    $today = $now->format('Y-m-d');
    $nowFormatted = $now->format('Y-m-d H:i:s');

    $log = db_fetch_one("SELECT * FROM backup_logs WHERE id = ?", [$logId]);
    if (!$log) {
        throw new RuntimeException('Backup log entry not found.');
    }

    // Idempotency guard: if this relay log was already finalized as uploaded, do nothing again
    if (($log['status'] ?? '') === 'success' && ($log['drive_status'] ?? '') === 'uploaded') {
        update_setting('backup_lock_until', '0', 'backup');
        return [
            'success'        => true,
            'status'         => 'success',
            'filename'       => (string)$log['filename'],
            'drive_web_link' => $log['drive_web_link'] ?? null,
            'message'        => (string)($log['message'] ?? 'Backup already finalized.')
        ];
    }

    $triggerType    = (string)$log['trigger_type'];
    $filename       = (string)$log['filename'];
    $fileSize       = (int)$log['file_size'];
    $localKeepCount = (int)get_setting('backup_local_keep_count', '3', true);
    $parentId       = trim(get_setting('backup_gdrive_folder_id', 'root', true)) ?: 'root';

    if ($ok && !empty($driveData['file']['id'])) {
        $driveFile    = $driveData['file'];
        $driveFileId  = (string)$driveFile['id'];
        $driveWebLink = (string)($driveFile['webViewLink'] ?? ('https://drive.google.com/file/d/' . $driveFileId . '/view'));
        $subfolder    = is_array($driveData['subfolder'] ?? null) ? $driveData['subfolder'] : null;
        $pruned       = (int)($driveData['pruned'] ?? 0);

        $effectiveFolderId = (string)($log['drive_folder_id'] ?: $parentId);
        $msgParts = ['Database dump created (' . backup_format_bytes($fileSize) . ')'];

        if (!empty($subfolder['id'])) {
            $effectiveFolderId = (string)$subfolder['id'];
            update_setting('backup_gdrive_resolved_subfolder_id', (string)$subfolder['id'], 'backup');
            update_setting('backup_gdrive_resolved_subfolder_url', (string)($subfolder['webViewLink'] ?? ''), 'backup');
            update_setting('backup_gdrive_resolved_parent_id', $parentId, 'backup');
            update_setting('backup_gdrive_resolved_subfolder_name', (string)($subfolder['name'] ?? ''), 'backup');
            $createdTag = !empty($subfolder['created']) ? ' (new folder created)' : '';
            $msgParts[] = 'Uploaded via Browser Relay [' . ($subfolder['name'] ?? '') . $createdTag . ']';
        } else {
            $msgParts[] = 'Uploaded to Google Drive (Browser Relay)';
        }

        if ($pruned > 0) {
            $msgParts[] = "Pruned {$pruned} old Drive backup(s)";
        }

        $removedLocal = backup_cleanup_local_files($localKeepCount);
        $localPath = $log['local_path'];
        $localStatus = 'saved';
        if ($localPath && !is_file(backup_ensure_storage_dir() . DIRECTORY_SEPARATOR . basename((string)$localPath))) {
            $localStatus = 'deleted';
            $localPath = null;
        }

        $summary = implode(' | ', $msgParts);
        db_execute(
            "UPDATE backup_logs
             SET local_path = ?, drive_file_id = ?, drive_folder_id = ?, drive_web_link = ?,
                 status = 'success', local_status = ?, drive_status = 'uploaded', message = ?
             WHERE id = ?",
            [$localPath, $driveFileId, $effectiveFolderId, $driveWebLink, $localStatus, $summary, $logId]
        );

        update_setting('backup_last_run_at', $nowFormatted, 'backup');
        update_setting('backup_last_status', 'success', 'backup');
        update_setting('backup_last_message', $summary, 'backup');
        if ($triggerType !== 'manual') {
            update_setting('backup_last_run_date', $today, 'backup');
        }
        update_setting('backup_lock_until', '0', 'backup');

        if (function_exists('log_audit')) {
            log_audit('backup', 'settings', $filename, "[{$triggerType}:relay] success: {$summary}");
        }

        return [
            'success'        => true,
            'status'         => 'success',
            'filename'       => $filename,
            'drive_web_link' => $driveWebLink,
            'message'        => $summary
        ];
    }

    $err = $errorMsg !== '' ? $errorMsg : 'Browser relay upload to Google Drive failed.';
    $overallStatus = ($triggerType === 'manual') ? 'partial' : 'failed';
    $summary = 'Database dump saved locally | Google Drive upload failed: ' . $err;
    backup_cleanup_local_files(max(1, $localKeepCount));

    db_execute(
        "UPDATE backup_logs SET status = ?, drive_status = 'failed', message = ? WHERE id = ?",
        [$overallStatus, $summary, $logId]
    );
    update_setting('backup_last_run_at', $nowFormatted, 'backup');
    update_setting('backup_last_status', $overallStatus, 'backup');
    update_setting('backup_last_message', $summary, 'backup');
    update_setting('backup_lock_until', '0', 'backup');

    return [
        'success' => false,
        'status'  => $overallStatus,
        'message' => $summary
    ];
}

/**
 * Execute a full database backup, upload to Google Drive (if connected), and record logs.
 */
function backup_run_full(string $triggerType = 'manual', ?int $userId = null, bool $allowBrowserRelay = false): array {
    // Atomically acquire backup lock so concurrent tabs/requests cannot run in the same minute
    $nowTs = time();
    $lockExpiry = $nowTs + 600;
    db_execute(
        "INSERT IGNORE INTO settings (setting_group, setting_key, setting_value, data_type, description, updated_at)
         VALUES ('backup', 'backup_lock_until', '0', 'number', 'Unix timestamp lock to prevent concurrent backup runs', NOW())"
    );
    $lockStmt = db()->prepare("
        UPDATE settings
        SET setting_value = ?, updated_at = NOW()
        WHERE setting_key = 'backup_lock_until'
          AND CAST(COALESCE(NULLIF(setting_value, ''), '0') AS UNSIGNED) <= ?
    ");
    $lockStmt->execute([(string)$lockExpiry, $nowTs]);
    if ($lockStmt->rowCount() !== 1) {
        return [
            'success' => false,
            'skipped' => true,
            'message' => 'A backup is already running. Please wait a moment and try again.'
        ];
    }

    $keepLockForRelay = false;
    $startMs = microtime(true);
    $tz = backup_get_timezone();
    $now = new DateTimeImmutable('now', $tz);
    $today = $now->format('Y-m-d');
    $nowFormatted = $now->format('Y-m-d H:i:s');

    if ($triggerType !== 'manual' && trim(get_setting('backup_last_run_date', '', true)) === $today) {
        update_setting('backup_lock_until', '0', 'backup');
        return [
            'success' => true,
            'skipped' => true,
            'message' => "Today's backup ({$today}) has already completed."
        ];
    }

    $format          = get_setting('backup_format', 'zip', true);
    $folderId        = trim(get_setting('backup_gdrive_folder_id', 'root', true)) ?: 'root';
    $driveKeepCount  = (int)get_setting('backup_drive_keep_count', '30', true);
    $localKeepCount  = (int)get_setting('backup_local_keep_count', '3', true);

    $logId = null;
    try {
        db_execute(
            "INSERT INTO backup_logs (trigger_type, filename, status, local_status, drive_status, drive_folder_id, created_by, created_at)
             VALUES (?, ?, 'running', 'saved', 'pending', ?, ?, NOW())",
            [$triggerType, 'pending...', $folderId, $userId]
        );
        $logId = db_last_insert_id();
    } catch (Throwable $e) {
        // Non-fatal if backup_logs insert fails
    }

    $localStatus = 'failed';
    $driveStatus = 'skipped';
    $overallStatus = 'failed';
    $driveFileId = null;
    $driveWebLink = null;
    $filename = 'dms_backup_failed';
    $filepath = null;
    $fileSize = 0;
    $messages = [];

    try {
        $dump = backup_create_database_dump($format);
        $filename = $dump['filename'];
        $filepath = $dump['filepath'];
        $fileSize = $dump['size'];
        $localStatus = 'saved';
        $messages[] = "Database dump created ({$dump['tables']} tables, " . backup_format_bytes($fileSize) . ')';

        if (gdrive_is_connected()) {
            // If hosting is already known to block outbound cURL, hand off upload directly to Browser Relay
            if ($allowBrowserRelay && gdrive_get_mode() === 'apps_script' && gdrive_is_relay_mode()) {
                // Keep lock active until confirm_upload_relay completes (or expires in 180s)
                $keepLockForRelay = true;
                update_setting('backup_lock_until', (string)(time() + 180), 'backup');
                return backup_build_relay_upload_payload((int)$logId, $filepath, $filename, $fileSize, $triggerType);
            }

            try {
                $useBizSubfolder = get_setting('backup_gdrive_use_business_subfolder', '1', true) === '1';
                $bizFolderName   = $useBizSubfolder ? backup_get_business_folder_name() : '';

                $targetFolderId  = $folderId;
                $scriptSubName   = '';
                $resolvedLocal   = null;

                if ($useBizSubfolder && $bizFolderName !== '') {
                    $resolvedLocal = gdrive_resolve_target_folder($folderId, $bizFolderName);
                    if (!empty($resolvedLocal['use_script_subfolder'])) {
                        $scriptSubName = $bizFolderName;
                    } else {
                        $targetFolderId = $resolvedLocal['id'];
                    }
                }

                $uploaded = gdrive_upload_file($filepath, $filename, $targetFolderId, $driveKeepCount, $scriptSubName);
                $driveFileId  = $uploaded['id'];
                $driveWebLink = $uploaded['webViewLink'];
                $driveStatus  = 'uploaded';
                $overallStatus = 'success';

                $resolvedSub = $uploaded['subfolder'] ?? $resolvedLocal;
                $effectiveFolderId = !empty($resolvedSub['id']) ? (string)$resolvedSub['id'] : $targetFolderId;
                if ($useBizSubfolder && !empty($resolvedSub['id'])) {
                    update_setting('backup_gdrive_resolved_subfolder_id', (string)$resolvedSub['id'], 'backup');
                    update_setting('backup_gdrive_resolved_subfolder_url', (string)($resolvedSub['webViewLink'] ?? ''), 'backup');
                    update_setting('backup_gdrive_resolved_parent_id', $folderId, 'backup');
                    update_setting('backup_gdrive_resolved_subfolder_name', (string)($resolvedSub['name'] ?? $bizFolderName), 'backup');
                    $folderLabel = $bizFolderName !== '' ? $bizFolderName : (string)($resolvedSub['name'] ?? '');
                    $createdTag  = !empty($resolvedSub['created']) ? ' (new folder created)' : '';
                    $messages[]  = "Uploaded to Google Drive [{$folderLabel}{$createdTag}]";
                } else {
                    $messages[] = 'Uploaded to Google Drive';
                }

                if (gdrive_get_mode() === 'apps_script') {
                    $removedDrive = (int)($uploaded['pruned'] ?? 0);
                    if ($removedDrive > 0) {
                        $messages[] = "Pruned {$removedDrive} old Drive backup(s)";
                    }
                } elseif ($driveKeepCount > 0) {
                    $removedDrive = gdrive_cleanup_old_backups($effectiveFolderId, $driveKeepCount);
                    if ($removedDrive > 0) {
                        $messages[] = "Pruned {$removedDrive} old Drive backup(s)";
                    }
                }

                if ($logId && $effectiveFolderId !== $folderId) {
                    db_execute("UPDATE backup_logs SET drive_folder_id = ? WHERE id = ?", [$effectiveFolderId, $logId]);
                }

                $removedLocal = backup_cleanup_local_files($localKeepCount);
                if ($localKeepCount <= 0 && !file_exists($filepath)) {
                    $localStatus = 'deleted';
                    $filepath = null;
                } elseif ($removedLocal > 0 && !file_exists($filepath)) {
                    $localStatus = 'deleted';
                    $filepath = null;
                }
            } catch (Throwable $driveErr) {
                if ($allowBrowserRelay && gdrive_get_mode() === 'apps_script' && gdrive_is_network_blocked_error($driveErr)) {
                    update_setting('backup_gdrive_relay_mode', '1', 'backup');
                    $keepLockForRelay = true;
                    update_setting('backup_lock_until', (string)(time() + 180), 'backup');
                    return backup_build_relay_upload_payload((int)$logId, $filepath, $filename, $fileSize, $triggerType);
                }
                $driveStatus = 'failed';
                $overallStatus = ($triggerType === 'manual') ? 'partial' : 'failed';
                $messages[] = 'Google Drive upload failed: ' . $driveErr->getMessage();
                backup_cleanup_local_files(max(1, $localKeepCount));
            }
        } else {
            $driveStatus = 'skipped';
            $overallStatus = 'partial';
            $messages[] = 'Google Drive not connected (saved locally only)';
            backup_cleanup_local_files(max(1, $localKeepCount));
        }

        $durationMs = (int)round((microtime(true) - $startMs) * 1000);
        $summary = implode(' | ', $messages);

        if ($logId) {
            db_execute(
                "UPDATE backup_logs
                 SET filename = ?, file_size = ?, local_path = ?, drive_file_id = ?, drive_web_link = ?,
                     status = ?, local_status = ?, drive_status = ?, duration_ms = ?, message = ?
                 WHERE id = ?",
                [
                    $filename,
                    $fileSize,
                    $filepath ? basename($filepath) : null,
                    $driveFileId,
                    $driveWebLink,
                    $overallStatus,
                    $localStatus,
                    $driveStatus,
                    $durationMs,
                    $summary,
                    $logId
                ]
            );
        }

        update_setting('backup_last_run_at', $nowFormatted, 'backup');
        update_setting('backup_last_status', $overallStatus, 'backup');
        update_setting('backup_last_message', $summary, 'backup');

        if ($overallStatus === 'success' && $triggerType !== 'manual') {
            update_setting('backup_last_run_date', $today, 'backup');
        }

        if (function_exists('log_audit')) {
            log_audit('backup', 'settings', $filename, "[{$triggerType}] {$overallStatus}: {$summary}");
        }

        return [
            'success'        => in_array($overallStatus, ['success', 'partial'], true),
            'status'         => $overallStatus,
            'drive_status'   => $driveStatus,
            'filename'       => $filename,
            'size'           => $fileSize,
            'size_formatted' => backup_format_bytes($fileSize),
            'drive_web_link' => $driveWebLink,
            'duration_ms'    => $durationMs,
            'message'        => $summary
        ];
    } catch (Throwable $e) {
        $durationMs = (int)round((microtime(true) - $startMs) * 1000);
        $errMsg = $e->getMessage();

        if ($logId) {
            db_execute(
                "UPDATE backup_logs
                 SET filename = ?, status = 'failed', local_status = ?, drive_status = ?, duration_ms = ?, message = ?
                 WHERE id = ?",
                [$filename, $localStatus, $driveStatus, $durationMs, $errMsg, $logId]
            );
        }

        update_setting('backup_last_run_at', $nowFormatted, 'backup');
        update_setting('backup_last_status', 'failed', 'backup');
        update_setting('backup_last_message', $errMsg, 'backup');

        return [
            'success' => false,
            'status'  => 'failed',
            'message' => $errMsg
        ];
    } finally {
        if (!$keepLockForRelay) {
            update_setting('backup_lock_until', '0', 'backup');
        }
    }
}
