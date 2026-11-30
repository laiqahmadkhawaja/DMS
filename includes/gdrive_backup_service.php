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
 * Check if Google Drive OAuth credentials and refresh token are configured.
 */
function gdrive_is_connected(): bool {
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
 * Disconnect Google Drive and clear stored OAuth tokens.
 */
function gdrive_disconnect(): void {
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
 * Upload a local backup file to Google Drive using 2MB Resumable Upload chunks.
 */
function gdrive_upload_file(string $localPath, string $remoteName, string $folderId = 'root'): array {
    if (!is_file($localPath) || !is_readable($localPath)) {
        throw new RuntimeException("Backup file not readable: {$localPath}");
    }

    $fileSize = (int)filesize($localPath);
    if ($fileSize <= 0) {
        throw new RuntimeException('Backup file is empty.');
    }

    $token    = gdrive_get_valid_access_token();
    $ext      = strtolower(pathinfo($remoteName, PATHINFO_EXTENSION));
    $mimeType = $ext === 'zip' ? 'application/zip' : ($ext === 'gz' ? 'application/gzip' : 'application/sql');
    $targetId = $folderId !== '' ? $folderId : 'root';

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
        'webViewLink' => (string)($finalJson['webViewLink'] ?? ('https://drive.google.com/file/d/' . $finalJson['id'] . '/view'))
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
 * Execute a full database backup, upload to Google Drive (if connected), and record logs.
 */
function backup_run_full(string $triggerType = 'manual', ?int $userId = null): array {
    $lockUntil = (int)get_setting('backup_lock_until', '0', true);
    if ($lockUntil > time()) {
        return [
            'success' => false,
            'skipped' => true,
            'message' => 'A backup is already running. Please wait a moment and try again.'
        ];
    }

    update_setting('backup_lock_until', (string)(time() + 600), 'backup');

    $startMs = microtime(true);
    $tz = backup_get_timezone();
    $now = new DateTimeImmutable('now', $tz);
    $today = $now->format('Y-m-d');
    $nowFormatted = $now->format('Y-m-d H:i:s');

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
            try {
                $uploaded = gdrive_upload_file($filepath, $filename, $folderId);
                $driveFileId  = $uploaded['id'];
                $driveWebLink = $uploaded['webViewLink'];
                $driveStatus  = 'uploaded';
                $overallStatus = 'success';
                $messages[] = 'Uploaded to Google Drive';

                if ($driveKeepCount > 0) {
                    $removedDrive = gdrive_cleanup_old_backups($folderId, $driveKeepCount);
                    if ($removedDrive > 0) {
                        $messages[] = "Pruned {$removedDrive} old Drive backup(s)";
                    }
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

        if ($overallStatus === 'success') {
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
        update_setting('backup_lock_until', '0', 'backup');
    }
}
