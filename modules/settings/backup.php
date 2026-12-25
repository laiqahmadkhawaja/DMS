<?php
/**
 * DMS - Distribution Management System
 * Database Backup & Restore Center
 * 
 * Allows authorized administrators to:
 * 1. Download instant complete SQL database dumps.
 * 2. Manage, view, and delete server-side backup snapshots.
 * 3. Securely restore database backups requiring mandatory administrator password verification.
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';

require_login();
require_permission('settings_backup');

$pageTitle = 'Database Backup & Restore';
$activeMenu = 'backup';
$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => APP_URL . '/dashboard.php'],
    ['label' => 'System Settings', 'url' => APP_URL . '/modules/settings/index.php'],
    ['label' => 'Database Backup', 'url' => '']
];

$errors = [];
$successMessage = '';

$backupDir = dms_get_backup_dir();

// -------------------------------------------------------------
// Helper: Verify Administrator Password
// -------------------------------------------------------------
function verify_admin_password_authorization(string $password): bool {
    if (empty($password)) {
        return false;
    }

    // 1. Check currently logged in user
    $currentUserId = (int)($_SESSION['user_id'] ?? 0);
    if ($currentUserId > 0) {
        $stmt = db()->prepare("SELECT password_hash FROM users WHERE id = ? LIMIT 1");
        $stmt->execute([$currentUserId]);
        $userRow = $stmt->fetch();
        if ($userRow && !empty($userRow['password_hash']) && password_verify($password, $userRow['password_hash'])) {
            return true;
        }
    }

    // 2. Fallback: check if matches any active user with 'admin' role
    try {
        $adminStmt = db()->query("
            SELECT u.password_hash 
            FROM users u 
            JOIN user_roles ur ON u.id = ur.user_id 
            JOIN roles r ON ur.role_id = r.id 
            WHERE r.role_code = 'admin' AND u.status = 'active'
        ");
        while ($adminRow = $adminStmt->fetch()) {
            if (!empty($adminRow['password_hash']) && password_verify($password, $adminRow['password_hash'])) {
                return true;
            }
        }
    } catch (Exception $e) {
        // Table or query issue
    }

    return false;
}

// -------------------------------------------------------------
// Handle GET Actions (Direct Downloads)
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['action'])) {
    $action = $_GET['action'];

    // 1. Direct Instant Stream Download
    if ($action === 'download_instant') {
        log_audit('backup_download_instant', 'database', null, 'Downloaded instant SQL database backup stream');
        dms_export_database(null, true);
        exit;
    }

    // 2. Download Existing Backup File from Server
    if ($action === 'download_file') {
        $file = basename($_GET['file'] ?? '');
        $filePath = $backupDir . DIRECTORY_SEPARATOR . $file;

        if ($file && file_exists($filePath) && str_ends_with(strtolower($file), '.sql')) {
            log_audit('backup_download_file', 'database', null, "Downloaded backup file: {$file}");

            if (!headers_sent()) {
                header('Content-Description: File Transfer');
                header('Content-Type: application/sql; charset=utf-8');
                header('Content-Disposition: attachment; filename="' . $file . '"');
                header('Content-Length: ' . filesize($filePath));
                header('Expires: 0');
                header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
                header('Pragma: public');
            }
            readfile($filePath);
            exit;
        } else {
            set_flash('danger', 'Requested backup file could not be found.');
            redirect('backup.php');
        }
    }
}

// -------------------------------------------------------------
// Handle POST Actions (Create Snapshot, Restore, Delete)
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // 1. Create Server Snapshot
    if ($action === 'create_snapshot') {
        $exportRes = dms_export_database();
        if ($exportRes['success']) {
            log_audit('backup_create', 'database', null, "Created server snapshot: " . $exportRes['filename'] . " (" . $exportRes['size_formatted'] . ")");
            set_flash('success', "Database snapshot successfully created: <strong>" . htmlspecialchars($exportRes['filename']) . "</strong> (" . $exportRes['size_formatted'] . ")");
        } else {
            set_flash('danger', "Failed to create snapshot: " . ($exportRes['error'] ?? 'Unknown error'));
        }
        redirect('backup.php');
    }

    // 2. Delete Existing Backup
    if ($action === 'delete_backup') {
        $file = basename($_POST['file'] ?? '');
        $filePath = $backupDir . DIRECTORY_SEPARATOR . $file;

        if ($file && file_exists($filePath) && str_ends_with(strtolower($file), '.sql')) {
            @unlink($filePath);
            log_audit('backup_delete', 'database', null, "Deleted backup file: {$file}");
            set_flash('success', "Backup file <strong>" . htmlspecialchars($file) . "</strong> successfully deleted.");
        } else {
            set_flash('danger', 'Unable to delete backup file: File does not exist.');
        }
        redirect('backup.php');
    }

    // 3. Restore Existing Backup from Server (Requires Admin Password)
    if ($action === 'restore_existing') {
        $file = basename($_POST['file'] ?? '');
        $filePath = $backupDir . DIRECTORY_SEPARATOR . $file;
        $adminPassword = $_POST['admin_password'] ?? '';

        if (!verify_admin_password_authorization($adminPassword)) {
            log_audit('restore_rejected', 'database', null, "Failed database restore for '{$file}': Invalid administrator password provided.");
            $errors[] = "Incorrect administrator password! Database restore aborted for security.";
        } elseif (!$file || !file_exists($filePath) || !str_ends_with(strtolower($file), '.sql')) {
            $errors[] = "Selected backup file does not exist on the server.";
        } else {
            // Execute Restore
            $restoreRes = dms_restore_database($filePath);
            if ($restoreRes['success']) {
                log_audit('restore_success', 'database', null, "Database successfully restored from server backup: {$file}");
                set_flash('success', "<strong>Database Restored Successfully!</strong> {$restoreRes['message']} All system tables and data have been updated from <code>" . htmlspecialchars($file) . "</code>.");
                redirect('backup.php');
            } else {
                $errors[] = "Database restore failed: " . ($restoreRes['error'] ?? 'Unknown error');
            }
        }
    }

    // 4. Upload & Restore External .SQL File (Requires Admin Password)
    if ($action === 'restore_upload') {
        $adminPassword = $_POST['admin_password'] ?? '';

        if (!verify_admin_password_authorization($adminPassword)) {
            log_audit('restore_rejected', 'database', null, "Failed uploaded database restore: Invalid administrator password provided.");
            $errors[] = "Incorrect administrator password! Database restore aborted for security.";
        } elseif (!isset($_FILES['backup_file']) || $_FILES['backup_file']['error'] !== UPLOAD_ERR_OK) {
            $errors[] = "Please select a valid SQL file to upload.";
        } else {
            $uploadedName = basename($_FILES['backup_file']['name']);
            $tempPath = $_FILES['backup_file']['tmp_name'];

            if (!str_ends_with(strtolower($uploadedName), '.sql')) {
                $errors[] = "Invalid file type. Only standard MySQL .sql backup files are accepted.";
            } else {
                // Save uploaded file into backup directory for traceability
                $targetFile = $backupDir . DIRECTORY_SEPARATOR . 'uploaded_' . date('Y-m-d_H-i-s') . '_' . $uploadedName;
                if (move_uploaded_file($tempPath, $targetFile)) {
                    $restoreRes = dms_restore_database($targetFile);
                    if ($restoreRes['success']) {
                        log_audit('restore_success', 'database', null, "Database successfully restored from uploaded file: {$uploadedName}");
                        set_flash('success', "<strong>Database Restored Successfully!</strong> {$restoreRes['message']} System reloaded from uploaded file <code>" . htmlspecialchars($uploadedName) . "</code>.");
                        redirect('backup.php');
                    } else {
                        $errors[] = "Database restore failed: " . ($restoreRes['error'] ?? 'Unknown error');
                    }
                } else {
                    $errors[] = "Failed to process uploaded file on the server.";
                }
            }
        }
    }
}

// -------------------------------------------------------------
// Read Current State for UI
// -------------------------------------------------------------
$backupList = dms_get_backup_list();
$totalBackupsCount = count($backupList);
$totalBackupsBytes = array_sum(array_column($backupList, 'size_bytes'));
$totalBackupsFormatted = dms_format_file_size($totalBackupsBytes);
$latestBackupDate = !empty($backupList) ? $backupList[0]['modified_date'] : 'None yet';

// Fetch Database Meta
try {
    $dbName = DB_NAME;
    $dbHost = DB_HOST;
    $dbTablesCount = (int)db()->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()")->fetchColumn();
} catch (Exception $e) {
    $dbTablesCount = 0;
}

require_once INCLUDES_PATH . '/header.php';
require_once INCLUDES_PATH . '/sidebar.php';
require_once INCLUDES_PATH . '/topbar.php';
?>

<div class="content-wrapper">
    <div class="container-fluid">

        <!-- Page Header -->
        <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
            <div>
                <h4 class="mb-1 text-navy fw-bold">
                    <i class="bi bi-database-down text-primary me-2"></i>Database Backup & Restore
                </h4>
                <p class="text-muted small mb-0">
                    Generate and download database dumps, create server snapshots, or restore system data with administrator verification
                </p>
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <a href="backup.php?action=download_instant" class="btn btn-primary fw-bold shadow-sm">
                    <i class="bi bi-cloud-arrow-down-fill me-1"></i> Download Fresh Backup (.sql)
                </a>
                <form method="POST" action="backup.php" class="d-inline" onsubmit="return confirm('Generate a new database snapshot on the server now?');">
                    <input type="hidden" name="action" value="create_snapshot">
                    <button type="submit" class="btn btn-outline-primary fw-semibold shadow-sm">
                        <i class="bi bi-hdd-fill me-1"></i> Create Server Snapshot
                    </button>
                </form>
                <a href="<?= APP_URL ?>/modules/settings/index.php" class="btn btn-outline-secondary shadow-sm">
                    <i class="bi bi-sliders me-1"></i> System Settings
                </a>
            </div>
        </div>

        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger shadow-sm border-0 mb-4">
                <div class="fw-bold mb-1"><i class="bi bi-shield-x me-1"></i> Authorization or Operation Error:</div>
                <ul class="mb-0 ps-3">
                    <?php foreach ($errors as $err): ?>
                        <li><?= $err ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <!-- Database Overview Metric Cards -->
        <div class="row g-3 mb-4">
            <div class="col-sm-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100 border-start border-primary border-4">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase fw-bold">Connected Database</div>
                        <div class="fs-5 fw-bold text-dark mt-1 text-truncate" title="<?= e($dbName) ?>">
                            <i class="bi bi-database me-1 text-primary"></i><?= e($dbName) ?>
                        </div>
                        <div class="small text-muted mt-1">Host: <?= e($dbHost) ?> | <?= $dbTablesCount ?> Tables</div>
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100 border-start border-success border-4">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase fw-bold">Backups on Server</div>
                        <div class="fs-4 fw-bold text-success mt-1"><?= $totalBackupsCount ?> Files</div>
                        <div class="small text-muted mt-1">Total Disk Space: <?= $totalBackupsFormatted ?></div>
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100 border-start border-info border-4">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase fw-bold">Most Recent Backup</div>
                        <div class="fs-6 fw-bold text-dark mt-1"><?= htmlspecialchars($latestBackupDate) ?></div>
                        <div class="small text-muted mt-1"><?= !empty($backupList) ? htmlspecialchars($backupList[0]['filename']) : 'No backups saved yet' ?></div>
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-xl-3">
                <div class="card border-0 shadow-sm h-100 border-start border-warning border-4">
                    <div class="card-body">
                        <div class="text-muted small text-uppercase fw-bold">Restore Protection</div>
                        <div class="fs-6 fw-bold text-navy mt-1"><i class="bi bi-shield-lock-fill text-warning me-1"></i>Admin Protected</div>
                        <div class="small text-muted mt-1">Admin password required for any restore</div>
                    </div>
                </div>
            </div>
        </div>

        <div class="row g-4">
            <!-- Left Column: Available Backups on Server -->
            <div class="col-lg-7">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center">
                        <div class="d-flex align-items-center">
                            <i class="bi bi-folder2-open text-primary me-2 fs-5"></i>
                            <h6 class="mb-0 fw-bold text-navy">Stored Database Backups (Server)</h6>
                        </div>
                        <span class="badge bg-light text-navy border fw-bold"><?= $totalBackupsCount ?> File(s)</span>
                    </div>
                    <div class="card-body p-0">
                        <?php if (empty($backupList)): ?>
                            <div class="text-center py-5 px-3">
                                <i class="bi bi-database-slash text-muted" style="font-size: 3rem;"></i>
                                <h6 class="fw-bold mt-3 text-secondary">No Stored Backups Found</h6>
                                <p class="text-muted small mb-3">
                                    Click <strong>"Download Fresh Backup"</strong> to save to your PC, or <strong>"Create Server Snapshot"</strong> to keep a copy on the server.
                                </p>
                                <a href="backup.php?action=download_instant" class="btn btn-sm btn-primary">
                                    <i class="bi bi-cloud-arrow-down-fill me-1"></i> Download Fresh Backup
                                </a>
                            </div>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0 dms-datatable">
                                    <thead class="table-light small text-uppercase">
                                        <tr>
                                            <th>Backup File</th>
                                            <th>Date Created</th>
                                            <th>Size</th>
                                            <th class="text-end">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($backupList as $idx => $bk): ?>
                                            <tr>
                                                <td>
                                                    <div class="d-flex align-items-center">
                                                        <i class="bi bi-file-earmark-code text-primary me-2 fs-5"></i>
                                                        <div>
                                                            <div class="fw-bold text-navy text-break" style="font-size: 0.88rem;">
                                                                <?= htmlspecialchars($bk['filename']) ?>
                                                            </div>
                                                            <?php if ($idx === 0): ?>
                                                                <span class="badge bg-success-subtle text-success border border-success-subtle" style="font-size: 0.7rem;">Latest</span>
                                                            <?php endif; ?>
                                                        </div>
                                                    </div>
                                                </td>
                                                <td>
                                                    <div class="small fw-semibold"><?= date('d M Y, h:i A', $bk['modified_time']) ?></div>
                                                </td>
                                                <td>
                                                    <span class="badge bg-light text-dark border"><?= $bk['size_formatted'] ?></span>
                                                </td>
                                                <td class="text-end text-nowrap">
                                                    <!-- Download Button -->
                                                    <a href="backup.php?action=download_file&file=<?= urlencode($bk['filename']) ?>" 
                                                       class="btn btn-sm btn-outline-primary me-1" title="Download to PC">
                                                        <i class="bi bi-download"></i>
                                                    </a>

                                                    <!-- Restore Button (Opens Modal with Admin Password Prompt) -->
                                                    <button type="button" class="btn btn-sm btn-outline-warning text-dark me-1" 
                                                            onclick="openRestoreModal('<?= htmlspecialchars($bk['filename'], ENT_QUOTES) ?>', '<?= $bk['size_formatted'] ?>', '<?= date('d M Y, h:i A', $bk['modified_time']) ?>')"
                                                            title="Restore this backup (Requires Admin Password)">
                                                        <i class="bi bi-arrow-counterclockwise text-danger"></i> Restore
                                                    </button>

                                                    <!-- Delete Button -->
                                                    <form method="POST" action="backup.php" class="d-inline" 
                                                          onsubmit="return confirm('Are you sure you want to delete backup file:\n<?= htmlspecialchars($bk['filename'], ENT_QUOTES) ?>?');">
                                                        <input type="hidden" name="action" value="delete_backup">
                                                        <input type="hidden" name="file" value="<?= htmlspecialchars($bk['filename']) ?>">
                                                        <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete backup file">
                                                            <i class="bi bi-trash"></i>
                                                        </button>
                                                    </form>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Right Column: Upload & Restore External .SQL Backup -->
            <div class="col-lg-5">
                <!-- Upload & Restore Card -->
                <div class="card border-0 shadow-sm border-top border-danger border-4">
                    <div class="card-header bg-white py-3 border-bottom d-flex align-items-center">
                        <i class="bi bi-cloud-arrow-up-fill text-danger me-2 fs-5"></i>
                        <h6 class="mb-0 fw-bold text-navy">Upload & Restore Database (.sql)</h6>
                    </div>
                    <div class="card-body">
                        <div class="alert alert-warning border-0 small py-2 mb-3">
                            <i class="bi bi-exclamation-triangle-fill me-1 text-danger"></i>
                            <strong>Warning:</strong> Restoring a backup overwrites the active database. Current sales, customer balances, and inventory will be replaced with the contents of the backup file.
                        </div>

                        <form method="POST" action="backup.php" enctype="multipart/form-data" id="uploadRestoreForm">
                            <input type="hidden" name="action" value="restore_upload">

                            <!-- File Selection -->
                            <div class="mb-3">
                                <label class="form-label fw-bold small text-navy">
                                    <i class="bi bi-file-earmark-arrow-up me-1 text-primary"></i>Select Backup SQL File (.sql)
                                </label>
                                <input type="file" name="backup_file" id="backupFileInput" class="form-control" accept=".sql" required>
                                <div class="form-text small">Accepted format: standard MySQL export <code>.sql</code></div>
                            </div>

                            <!-- Administrator Password Required -->
                            <div class="mb-4">
                                <label class="form-label fw-bold small text-danger">
                                    <i class="bi bi-shield-lock-fill me-1"></i>Administrator Password (Required)
                                </label>
                                <div class="input-group">
                                    <span class="input-group-text bg-light border-end-0"><i class="bi bi-key-fill text-muted"></i></span>
                                    <input type="password" name="admin_password" id="uploadAdminPassword" class="form-control border-start-0" 
                                           placeholder="Enter your Administrator password" required autocomplete="current-password">
                                    <button class="btn btn-outline-secondary" type="button" onclick="togglePasswordVisibility('uploadAdminPassword', this)">
                                        <i class="bi bi-eye"></i>
                                    </button>
                                </div>
                                <div class="form-text small text-muted">
                                    Restore cannot proceed without verifying administrator credentials.
                                </div>
                            </div>

                            <button type="submit" class="btn btn-danger w-100 fw-bold py-2 shadow-sm" id="btnUploadRestore">
                                <i class="bi bi-arrow-repeat me-1"></i> Authorize & Restore Database
                            </button>
                        </form>
                    </div>
                </div>

                <!-- Guidance & Best Practices Card -->
                <div class="card border-0 shadow-sm mt-4">
                    <div class="card-header bg-white py-3 border-bottom d-flex align-items-center">
                        <i class="bi bi-info-circle text-info me-2 fs-5"></i>
                        <h6 class="mb-0 fw-bold text-navy">Backup Best Practices</h6>
                    </div>
                    <div class="card-body small text-muted">
                        <ul class="mb-0 ps-3">
                            <li class="mb-2"><strong>Daily Routine:</strong> Download a fresh backup at the close of every business day before shutting down the server.</li>
                            <li class="mb-2"><strong>External Storage:</strong> Keep secondary backup copies on an external USB flash drive or secure cloud storage.</li>
                            <li class="mb-2"><strong>Non-Destructive Export:</strong> Generating a backup does not interrupt system operations or sales booking.</li>
                            <li class="mb-0"><strong>Secure Authorization:</strong> Only users with Administrator credentials can initiate a database restore.</li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>

    </div>
</div>

<!-- Modal: Restore Existing Backup Confirmation -->
<div class="modal fade" id="restoreServerModal" tabindex="-1" aria-labelledby="restoreServerModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-danger text-white">
                <h5 class="modal-title fw-bold" id="restoreServerModalLabel">
                    <i class="bi bi-exclamation-octagon-fill me-2"></i>Confirm Database Restore
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" action="backup.php" id="restoreExistingForm">
                <input type="hidden" name="action" value="restore_existing">
                <input type="hidden" name="file" id="modalRestoreFilename">

                <div class="modal-body">
                    <div class="alert alert-danger border-0 small mb-3">
                        <div class="fw-bold mb-1"><i class="bi bi-shield-exclamation me-1"></i> CRITICAL WARNING:</div>
                        This action will <strong>completely overwrite</strong> the active database tables and records with data from the selected backup file. Any changes made since this backup was taken will be permanently lost.
                    </div>

                    <div class="bg-light p-3 rounded mb-3 border">
                        <div class="small text-muted">Target Backup File:</div>
                        <div class="fw-bold text-navy text-break" id="modalDisplayFilename">-</div>
                        <div class="small text-muted mt-1">
                            Size: <span id="modalDisplaySize" class="fw-semibold">-</span> | 
                            Created: <span id="modalDisplayDate" class="fw-semibold">-</span>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold text-danger small">
                            <i class="bi bi-key-fill me-1"></i>Enter Administrator Password to Authorize
                        </label>
                        <div class="input-group">
                            <span class="input-group-text bg-white border-end-0"><i class="bi bi-lock-fill text-muted"></i></span>
                            <input type="password" name="admin_password" id="modalAdminPassword" class="form-control border-start-0" 
                                   placeholder="Enter Administrator Password" required autocomplete="current-password">
                            <button class="btn btn-outline-secondary" type="button" onclick="togglePasswordVisibility('modalAdminPassword', this)">
                                <i class="bi bi-eye"></i>
                            </button>
                        </div>
                        <div class="form-text small">Your password will be verified before executing the restore.</div>
                    </div>
                </div>

                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-danger btn-sm fw-bold px-3">
                        <i class="bi bi-check2-circle me-1"></i> Confirm & Restore Database
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
function togglePasswordVisibility(inputId, btn) {
    const input = document.getElementById(inputId);
    if (!input) return;
    const icon = btn.querySelector('i');
    if (input.type === 'password') {
        input.type = 'text';
        if (icon) {
            icon.classList.remove('bi-eye');
            icon.classList.add('bi-eye-slash');
        }
    } else {
        input.type = 'password';
        if (icon) {
            icon.classList.remove('bi-eye-slash');
            icon.classList.add('bi-eye');
        }
    }
}

function openRestoreModal(filename, size, date) {
    document.getElementById('modalRestoreFilename').value = filename;
    document.getElementById('modalDisplayFilename').innerText = filename;
    document.getElementById('modalDisplaySize').innerText = size;
    document.getElementById('modalDisplayDate').innerText = date;
    document.getElementById('modalAdminPassword').value = '';

    const modalEl = document.getElementById('restoreServerModal');
    const modal = new bootstrap.Modal(modalEl);
    modal.show();
    setTimeout(() => {
        document.getElementById('modalAdminPassword').focus();
    }, 400);
}

document.addEventListener('DOMContentLoaded', function() {
    const uploadForm = document.getElementById('uploadRestoreForm');
    if (uploadForm) {
        uploadForm.addEventListener('submit', function(e) {
            const fileInp = document.getElementById('backupFileInput');
            const passInp = document.getElementById('uploadAdminPassword');

            if (!fileInp.files || fileInp.files.length === 0) {
                e.preventDefault();
                alert('Please choose a .sql backup file to upload.');
                return false;
            }

            if (!passInp.value.trim()) {
                e.preventDefault();
                alert('Administrator password is required.');
                passInp.focus();
                return false;
            }

            const fileName = fileInp.files[0].name;
            if (!confirm(`Are you SURE you want to restore the database from file:\n"${fileName}"?\n\nThis will OVERWRITE the current database data and cannot be undone.`)) {
                e.preventDefault();
                return false;
            }
        });
    }

    const existingForm = document.getElementById('restoreExistingForm');
    if (existingForm) {
        existingForm.addEventListener('submit', function(e) {
            const passInp = document.getElementById('modalAdminPassword');
            if (!passInp.value.trim()) {
                e.preventDefault();
                alert('Administrator password is required.');
                passInp.focus();
                return false;
            }
        });
    }
});
</script>

<?php require_once INCLUDES_PATH . '/footer.php'; ?>
