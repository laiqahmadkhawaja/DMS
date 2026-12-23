# Universal Google Drive Automated Database Backup — Master Implementation Prompt

Use this Master Prompt to install the complete **Google Drive Automated Backup System** (zero external SDK/Composer dependencies, dual **Google Apps Script Bridge** + **Google OAuth 2.0 Resumable API** support, **Browser Relay fallback** for firewalled shared hosting, **multi-software/client subfolder isolation**, **triple auto-scheduler**, and **local + cloud retention pruning**) into **any** of your software projects in minutes.

> [!TIP]
> Because each software installation creates its own dedicated subfolder (`{{BACKUP_FILE_PREFIX}} - {{CLIENT_NAME}}`) inside your chosen Google Drive parent folder, **you can use ONE Google Drive account + ONE Apps Script Web App URL across ALL of your client softwares** cleanly without mixing backups!

---

## Step 1: Fill In Your Target Software Details

```yaml
SOFTWARE_NAME: "{{e.g. Clinic HMS / SmartPOS / BuildERP}}"
SOFTWARE_SHORT_CODE: "{{e.g. CLINIC / POS / ERP}}"
BACKUP_FILE_PREFIX: "{{e.g. clinic_backup_ / pos_backup_}}"       # Must end with _ (used for safe pruning & file validation)
CLIENT_BUSINESS_NAME_SOURCE: "{{e.g. CLIENT_NAME constant or settings.company_name}}"
TECH_STACK: "{{e.g. Core PHP 8 + MySQL PDO / Laravel / Node.js}}"
UI_FRAMEWORK: "{{e.g. Bootstrap 5 + Bootstrap Icons / Tailwind CSS}}"
DEFAULT_TIMEZONE: "{{e.g. Asia/Karachi / UTC}}"
DB_NAME_AND_TIMEZONE: "{{e.g. DB_NAME constant, DB_TIMEZONE='+05:00'}}"
STORAGE_BACKUPS_DIR: "{{e.g. storage/backups}}"
AUTH_AND_RBAC_HELPERS: "{{e.g. require_login(), require_permission('settings_gdrive_backup'), has_permission('settings_manage')}}"
SETTINGS_HELPERS: "{{e.g. get_setting($key, $default), update_setting($key, $val, $group)}}"
AUDIT_LOG_HELPER: "{{e.g. log_audit($action, $module, $refId, $details)}}"
FEATURE_FLAG_SYSTEM: "{{Optional: system_features table ENUM('on','off') key google_drive_backup}}"
```

---

## Step 2: Copy & Paste Master Prompt (Including Your YAML Above)

```markdown
You are tasked with implementing the complete **Universal Google Drive Automated Backup System** inside **{{SOFTWARE_NAME}}** ({{TECH_STACK}}, {{UI_FRAMEWORK}}).

Inspect the existing codebase first so you reuse native DB helpers, settings key/value helpers, authentication/RBAC helpers, layout templates, and audit logging. Follow every requirement below strictly so the solution works on **local XAMPP/WAMP, VPS, cPanel, AND restricted free shared hosting**.

---

### 1. Core Portability & Zero-Dependency Principles
1. **No Composer / No External SDK Required**: Implement Google OAuth 2.0, Google Drive API v3 (folders + 2MB resumable chunked uploads), and Google Apps Script Bridge calls using native HTTP/cURL only.
2. **No `exec()` / No `mysqldump` Binary Required**: Implement a streaming pure-DB exporter (`backup_create_database_dump($preferredFormat = 'zip')`):
   - Separates `BASE TABLE`s and `VIEW`s cleanly.
   - Disables `FOREIGN_KEY_CHECKS = 0` during dump header and wraps with transaction + configured `{{DB_NAME_AND_TIMEZONE}}`.
   - Fetches table rows using unbuffered / chunked queries so large tables do not exhaust RAM (`memory_limit` 256M, `set_time_limit` 300).
   - Formats filenames strictly as `{{BACKUP_FILE_PREFIX}}YYYY-MM-DD_HHMMSS.sql` (and compresses to `.zip` via native `ZipArchive` when `backup_format = 'zip'` and `ZipArchive` exists, removing intermediate `.sql`).
3. **Secure Local Backup Directory (`{{STORAGE_BACKUPS_DIR}}`)**:
   - Auto-create the directory with `0755` permissions.
   - Auto-write `.htaccess` (`Require all denied` / `Deny from all`) AND `index.php` (`403 Forbidden`) so backup dumps can NEVER be downloaded directly via public URL.

---

### 2. Database Schema & Configuration Settings
Create migrations (idempotent `CREATE TABLE IF NOT EXISTS` + `INSERT ... ON DUPLICATE KEY UPDATE`):

1. **`backup_logs` table**:
   - `id` BIGINT PK AUTO_INCREMENT
   - `trigger_type` ENUM('manual', 'cron', 'pseudo_cron') DEFAULT 'manual'
   - `filename` VARCHAR(255)
   - `file_size` BIGINT UNSIGNED DEFAULT 0
   - `local_path` VARCHAR(500) NULL
   - `drive_file_id` VARCHAR(255) NULL
   - `drive_folder_id` VARCHAR(255) NULL
   - `drive_web_link` VARCHAR(500) NULL
   - `status` ENUM('running', 'success', 'partial', 'failed') DEFAULT 'running'
   - `local_status` ENUM('saved', 'deleted', 'failed') DEFAULT 'saved'
   - `drive_status` ENUM('pending', 'uploaded', 'skipped', 'failed') DEFAULT 'pending'
   - `duration_ms` INT UNSIGNED DEFAULT 0
   - `message` TEXT NULL
   - `created_by` BIGINT UNSIGNED NULL
   - `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP

2. **`settings` keys (`setting_group = 'backup'`)**:
   - `backup_auto_enabled` (`'0'`), `backup_schedule_time` (`'02:00'`), `backup_timezone` (`'{{DEFAULT_TIMEZONE}}'`), `backup_format` (`'zip'`)
   - `backup_gdrive_mode` (`'apps_script'`, supports `'apps_script'` | `'oauth'`)
   - **Apps Script Mode**: `backup_apps_script_url` (`''`), `backup_apps_script_secret` (random 32-char hex auto-generated), `backup_apps_script_verified` (`'0'`)
   - **OAuth 2.0 Mode**: `backup_gdrive_client_id`, `backup_gdrive_client_secret`, `backup_gdrive_refresh_token`, `backup_gdrive_access_token`, `backup_gdrive_token_expires_at`, `backup_gdrive_email`
   - **Target Folder & Multi-Client Isolation**:
     - `backup_gdrive_folder_id` (`'root'`), `backup_gdrive_folder_name` (`'My Drive (Root)'`)
     - `backup_gdrive_use_business_subfolder` (`'1'`): When enabled, auto-creates/reuses a client-specific subfolder named `"{{SOFTWARE_SHORT_CODE}} - {{CLIENT_BUSINESS_NAME_SOURCE}}"` (sanitized of invalid Drive chars) inside the target folder and caches `backup_gdrive_resolved_subfolder_id`, `backup_gdrive_resolved_parent_id`, `backup_gdrive_resolved_subfolder_name`, `backup_gdrive_resolved_subfolder_url`.
   - **Retention & Locking**:
     - `backup_drive_keep_count` (`'30'`, `0` = keep all), `backup_local_keep_count` (`'3'`, `0` = delete local copy after confirmed Drive upload)
     - `backup_pseudo_cron` (`'1'`), `backup_cron_token` (random 48-char hex), `backup_last_run_at`, `backup_last_run_date`, `backup_last_status`, `backup_last_message`, `backup_lock_until` (`'0'`)

3. **Optional Client Feature Switch & RBAC**:
   - Seed `system_features` key `google_drive_backup` (`ENUM('on','off')`, default `'off'`) if `{{FEATURE_FLAG_SYSTEM}}` is used — **ONLY hides the UI page, sidebar menu, and admin configuration/management endpoints** from non-enabled clients. It must **NOT** disable already-configured automated backups: CLI cron, HTTP webhook cron, and global browser pseudo-cron (`run_scheduled` + `confirm_upload_relay`) MUST keep running silently whenever `backup_auto_enabled === '1'`.
   - Register granular permission `settings_gdrive_backup` (fallback: `settings_manage`).

---

### 3. Dual Google Drive Connection Modes (Both Required)

#### Mode A: Google Apps Script Bridge (Recommended — 1-Minute Setup, No Cloud OAuth Review)
Provide a copyable `Code.gs` template in the UI containing the server's auto-generated `SECRET_KEY`. The Apps Script Web App (`doPost(e)`) must verify `data.secret === SECRET_KEY` and support actions:
- `ping`: returns `{ success: true, version: 2, email: Session.getEffectiveUser().getEmail() }`
- `list_folders`: iterates `DriveApp.getFolders()` (non-trashed, max 200), returns `{ id, name, webViewLink }` sorted alphabetically
- `verify_folder`: verifies `folder_id` (`'root'` or `DriveApp.getFolderById(fid)`)
- `create_folder`: creates child folder under `parent_id`
- `upload`: resolves `folder_id`, auto-finds/creates `business_subfolder` if provided, decodes `content_base64` via `Utilities.base64Decode()` + `Utilities.newBlob()`, calls `folder.createFile(blob)`, sets description, and prunes old files starting with `{{BACKUP_FILE_PREFIX}}` keeping newest `keep_count` via `.setTrashed(true)`.
- `doGet()`: returns `{ success: true, status: "Bridge active" }`.

*(Important PHP Note: When calling Apps Script via cURL, enable `CURLOPT_FOLLOWLOCATION => true` and `CURLOPT_MAXREDIRS => 5` because Google Web Apps return a `302` redirect on POST responses!)*

#### Browser Relay Fallback (For Firewalled / Free Hosting Where Outbound cURL Is Blocked)
If server-side cURL fails due to outbound firewall / DNS / proxy block (`gdrive_is_network_blocked_error($e)`):
1. Do **NOT** fail the backup!
2. In interactive/logged-in requests (`$allowBrowserRelay = true`):
   - PHP creates the local dump, logs `drive_status = 'pending'`, and returns `{ needs_browser_relay: true, relay_action: 'upload', log_id, apps_script_url, secret, upload_payload }` (enforce <= 25MB limit for base64 relay).
   - Client-side JS `fetch()` posts directly from the admin/staff browser to `apps_script_url` using `Content-Type: text/plain;charset=utf-8` (avoids CORS preflight issues with Apps Script!).
   - On success or error, JS posts back to `ajax/.../gdrive_backup.php?action=confirm_upload_relay` (`log_id`, `ok`, `drive_response_json`, `error_message`), which finalizes `backup_logs` idempotently, caches any created subfolder ID, sets `backup_last_run_date`, and prunes excess local dumps!
   - Also support Browser Relay for `ping` (`save_apps_script` / `test_connection`), `list_folders`, `create_folder`, and `select_folder`.

#### Mode B: Google Cloud OAuth 2.0 + Drive API v3
For enterprise servers with Google Cloud OAuth credentials (`Client ID` + `Client Secret`):
- Generate consent URL (`access_type=offline`, `prompt=consent`, `scope=https://www.googleapis.com/auth/drive`) with CSRF `state` saved in session.
- Handle `?action=oauth_callback`, exchange code for `access_token` + `refresh_token`, fetch connected user email, and auto-refresh expired access tokens using `refresh_token`.
- Implement folder listing (`q="mimeType='application/vnd.google-apps.folder' and trashed=false"`), folder creation, business subfolder resolution, and **2MB Resumable Upload** (`uploadType=resumable`, `Content-Range` loop) for large databases (> 5MB / > 50MB).
- Prune old cloud files in target folder matching `name contains '{{BACKUP_FILE_PREFIX}}'` ordered by `createdTime desc` beyond `backup_drive_keep_count`.

---

### 4. Triple Automated Scheduler (Zero-Miss Execution)
Implement `backup_is_due_now()`:
- Checks `backup_auto_enabled === '1'`, valid `HH:MM` format, `backup_last_run_date !== today` (in `backup_timezone`), `backup_lock_until <= time()`, current time >= today's `schedule_time`, and a **30-minute cooldown** if today's previous attempt failed.
- Uses concurrency lock (`backup_lock_until = time() + 300`, cleared in `finally`).

Expose all 3 triggers:
1. **CLI Cron**: `php cron/gdrive_backup.php` (supports `--force` flag).
2. **HTTP Webhook Cron (for cPanel / cron-job.org)**: `GET/POST cron/gdrive_backup.php?token={{cron_token}}` verified via `hash_equals()`.
3. **Global Browser Pseudo-Cron (`footer.php`)**:
   - When any authenticated user loads the app and `backup_auto_enabled === '1'` and `backup_pseudo_cron === '1'` and `backup_last_run_date !== today`:
   - Calculate `msUntilDue` server-side; schedule a lightweight JS timer/ping (throttled every 5 minutes via `localStorage` and marked done for `today`) calling `ajax/.../gdrive_backup.php?action=run_scheduled` (with `keepalive: true` and full Browser Relay upload fallback support!).

---

### 5. Dedicated Management UI Page (`modules/settings/google_drive_backup.php`)
Include:
- **Status Banner**: Connected Email/Mode badge, Next Scheduled Run, Last Run Status + Drive Link.
- **Connection Card**: Mode selector (`Apps Script Bridge` vs `Google Cloud OAuth`), step-by-step instructions + 1-click Copy `Code.gs` button + Paste Web App URL + Test Connection.
- **Target Folder Picker**: Choose existing Drive folder, Paste Folder ID/URL, Create New Folder inline, + Toggle `"Organize in Business Subfolder ({{SOFTWARE_SHORT_CODE}} - {{CLIENT_NAME}})"`.
- **Schedule & Retention Card**: Enable Auto-Backup toggle, Daily Time (`HH:MM`), Timezone selector, Format (`zip` / `sql`), Drive Keep Count, Local Keep Count, Pseudo-Cron toggle, + Copyable Cron Command & Webhook URL (with Regenerate Token button).
- **Manual Actions & History Table**: `"Backup Now & Upload to Drive"` button with live progress feedback, plus `backup_logs` table showing Trigger (`manual`/`cron`/`pseudo_cron`), Filename & Size, Status badges, **Download Local** button (guarded by permission + filename prefix check), and **Open in Drive** link.

---

### 6. Security & Verification Checklist
After implementing, verify end-to-end:
1. Lint all modified PHP and inline JS files (`php -l` / `node --check`).
2. Test `backup_create_database_dump('zip')` and verify valid `.sql` inside `.zip` contains all tables + views without memory errors.
3. Verify `.htaccess` and `index.php` inside `{{STORAGE_BACKUPS_DIR}}` block direct browser download, while `download_local` rejects path traversal (`../`) or non-prefixed filenames.
4. Test `cron/gdrive_backup.php` rejects missing/wrong token (`403`) and respects `backup_is_due_now()` / `--force`.
5. Test Apps Script `ping`, `list_folders`, `create_folder`, `upload` (including subfolder isolation + pruning), and `confirm_upload_relay` idempotency.
6. Verify `system_features` toggle (`off` hides the menu/page and blocks management AJAX endpoints with `403` while **still allowing** unattended CLI cron, token webhook cron, and browser pseudo-cron `run_scheduled`/`confirm_upload_relay` to run; `on` enables full UI cleanly) and record clean `audit_logs`.
```
