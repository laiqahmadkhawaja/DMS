<?php
/**
 * DMS - Distribution Management System
 * Users, Roles & Field Staff Access Management
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';

require_login();
require_permission('users_manage');

ensure_granular_rbac_schema();

$pageTitle = 'Users & Roles';
$activeMenu = 'users';
$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => APP_URL . '/dashboard.php'],
    ['label' => 'Settings & Control', 'url' => ''],
    ['label' => 'Users & Roles', 'url' => '']
];

$errors = [];

/**
 * Helper to link or unlink a user with bookers/salesmen tables cleanly.
 */
function sync_user_field_staff_links(int $userId, int $bookerId, int $salesmanId): void {
    db()->prepare("UPDATE bookers SET user_id = NULL WHERE user_id = ?")->execute([$userId]);
    if ($bookerId > 0) {
        db()->prepare("UPDATE bookers SET user_id = ? WHERE id = ? AND is_deleted = 0")->execute([$userId, $bookerId]);
    }
    db()->prepare("UPDATE salesmen SET user_id = NULL WHERE user_id = ?")->execute([$userId]);
    if ($salesmanId > 0) {
        db()->prepare("UPDATE salesmen SET user_id = ? WHERE id = ? AND is_deleted = 0")->execute([$userId, $salesmanId]);
    }
}

// Handle POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = clean_input($_POST['action'] ?? '');

    if ($action === 'create_user') {
        $username   = strtolower(trim(clean_input($_POST['username'] ?? '')));
        $fullName   = trim(clean_input($_POST['full_name'] ?? ''));
        $rawEmail   = trim(clean_input($_POST['email'] ?? ''));
        $email      = $rawEmail !== '' ? $rawEmail : null;
        $phone      = trim(clean_input($_POST['phone'] ?? ''));
        $roleIds    = array_values(array_unique(array_filter(array_map('intval', $_POST['role_ids'] ?? []), fn($v) => $v > 0)));
        if (empty($roleIds) && !empty($_POST['role_id'])) {
            $roleIds = [(int)$_POST['role_id']];
        }
        $password   = $_POST['password'] ?? '';
        $status     = in_array($_POST['status'] ?? 'active', ['active', 'inactive'], true) ? $_POST['status'] : 'active';
        $bookerId   = (int)($_POST['linked_booker_id'] ?? 0);
        $salesmanId = (int)($_POST['linked_salesman_id'] ?? 0);

        if (empty($username) || strlen($username) < 3) {
            $errors[] = "Username must be at least 3 characters.";
        }
        if (empty($fullName)) {
            $errors[] = "Full Name is required.";
        }
        if ($email !== null) {
            $dupEmail = db_fetch_one("SELECT id FROM users WHERE email = ? AND id != ? AND is_deleted = 0", [$email, $userId]);
            if ($dupEmail) {
                $errors[] = "Email address '{$email}' is already registered to another user.";
            }
        }
        if (empty($roleIds)) {
            $errors[] = "Please select at least one role.";
        }
        if (empty($password) || strlen($password) < 6) {
            $errors[] = "Password must be at least 6 characters.";
        }

        if (empty($errors)) {
            $existing = db_fetch_one("SELECT id FROM users WHERE username = ? AND is_deleted = 0", [$username]);
            if ($existing) {
                $errors[] = "Username '{$username}' is already in use.";
            }
            if ($email !== null) {
                $dupEmail = db_fetch_one("SELECT id FROM users WHERE email = ? AND is_deleted = 0", [$email]);
                if ($dupEmail) {
                    $errors[] = "Email address '{$email}' is already registered to another user.";
                }
            }
        }

        if (empty($errors)) {
            try {
                db()->beginTransaction();

                $hash = password_hash($password, PASSWORD_DEFAULT);
                $stmt = db()->prepare("
                    INSERT INTO users (username, full_name, email, phone, password_hash, status, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())
                ");
                $stmt->execute([$username, $fullName, $email, $phone, $hash, $status]);
                $newUserId = (int)db()->lastInsertId();

                $stmtRole = db()->prepare("INSERT IGNORE INTO user_roles (user_id, role_id, created_at) VALUES (?, ?, NOW())");
                foreach ($roleIds as $rid) {
                    $stmtRole->execute([$newUserId, $rid]);
                }

                sync_user_field_staff_links($newUserId, $bookerId, $salesmanId);

                if (function_exists('log_audit')) {
                    log_audit('create_user', 'users', (string)$newUserId, "Created user '{$username}' with role ID(s): " . implode(',', $roleIds));
                }

                db()->commit();
                set_flash('success', "User '{$username}' created successfully.");
                redirect(APP_URL . '/modules/users/index.php');
            } catch (Exception $e) {
                if (db()->inTransaction()) db()->rollBack();
                error_log("Error creating user: " . $e->getMessage());
                $errors[] = "Database error: " . $e->getMessage();
            }
        }
    } elseif ($action === 'edit_user') {
        $userId     = (int)($_POST['user_id'] ?? 0);
        $fullName   = trim(clean_input($_POST['full_name'] ?? ''));
        $rawEmail   = trim(clean_input($_POST['email'] ?? ''));
        $email      = $rawEmail !== '' ? $rawEmail : null;
        $phone      = trim(clean_input($_POST['phone'] ?? ''));
        $roleIds    = array_values(array_unique(array_filter(array_map('intval', $_POST['role_ids'] ?? []), fn($v) => $v > 0)));
        $status     = in_array($_POST['status'] ?? 'active', ['active', 'inactive'], true) ? $_POST['status'] : 'active';
        $bookerId   = (int)($_POST['linked_booker_id'] ?? 0);
        $salesmanId = (int)($_POST['linked_salesman_id'] ?? 0);

        $existingUser = db_fetch_one("SELECT id, username FROM users WHERE id = ? AND is_deleted = 0", [$userId]);
        if (!$existingUser) {
            $errors[] = "Selected user does not exist.";
        }
        if (empty($fullName)) {
            $errors[] = "Full Name is required.";
        }
        if ($email !== null) {
            $dupEmail = db_fetch_one("SELECT id FROM users WHERE email = ? AND id != ? AND is_deleted = 0", [$email, $userId]);
            if ($dupEmail) {
                $errors[] = "Email address '{$email}' is already registered to another user.";
            }
        }
        if (empty($roleIds)) {
            $errors[] = "Please assign at least one role.";
        }
        if ($userId === (int)current_user_id()) {
            $adminRoleId = (int)db_fetch_val("SELECT id FROM roles WHERE role_code = 'admin'");
            if ($adminRoleId > 0 && !in_array($adminRoleId, $roleIds, true) && has_role('admin')) {
                $errors[] = "You cannot remove your own Administrator role.";
            }
            if ($status === 'inactive') {
                $errors[] = "You cannot deactivate your own account.";
            }
        }

        if (empty($errors)) {
            try {
                db()->beginTransaction();
                db()->prepare("
                    UPDATE users
                    SET full_name = ?, email = ?, phone = ?, status = ?, updated_at = NOW()
                    WHERE id = ?
                ")->execute([$fullName, $email, $phone, $status, $userId]);

                db()->prepare("DELETE FROM user_roles WHERE user_id = ?")->execute([$userId]);
                $stmtRole = db()->prepare("INSERT IGNORE INTO user_roles (user_id, role_id, created_at) VALUES (?, ?, NOW())");
                foreach ($roleIds as $rid) {
                    $stmtRole->execute([$userId, $rid]);
                }

                sync_user_field_staff_links($userId, $bookerId, $salesmanId);

                if (function_exists('log_audit')) {
                    log_audit('update_user', 'users', (string)$userId, "Updated profile & roles for '{$existingUser['username']}' (roles: " . implode(',', $roleIds) . ")");
                }

                db()->commit();
                sync_current_user_rbac(true);
                set_flash('success', "Updated account & roles for {$fullName}. Effective immediately.");
                redirect(APP_URL . '/modules/users/index.php');
            } catch (Exception $e) {
                if (db()->inTransaction()) db()->rollBack();
                $errors[] = "Failed to update user: " . $e->getMessage();
            }
        }
    } elseif ($action === 'toggle_status') {
        $userId = (int)($_POST['user_id'] ?? 0);
        $newStatus = in_array($_POST['new_status'] ?? '', ['active', 'inactive'], true) ? $_POST['new_status'] : 'active';

        if ($userId === (int)current_user_id() && $newStatus === 'inactive') {
            $errors[] = "You cannot deactivate your own administrative account.";
        } else {
            try {
                $stmt = db()->prepare("UPDATE users SET status = ?, updated_at = NOW() WHERE id = ?");
                $stmt->execute([$newStatus, $userId]);

                if (function_exists('log_audit')) {
                    log_audit('toggle_user_status', 'users', (string)$userId, "Changed status to {$newStatus}");
                }

                set_flash('success', "User account status updated.");
                redirect(APP_URL . '/modules/users/index.php');
            } catch (Exception $e) {
                $errors[] = "Error updating status: " . $e->getMessage();
            }
        }
    } elseif ($action === 'reset_password') {
        $userId = (int)($_POST['user_id'] ?? 0);
        $newPass = $_POST['new_password'] ?? '';

        if (empty($newPass) || strlen($newPass) < 6) {
            $errors[] = "New password must be at least 6 characters.";
        } else {
            try {
                $hash = password_hash($newPass, PASSWORD_DEFAULT);
                $stmt = db()->prepare("UPDATE users SET password_hash = ?, login_attempts = 0, locked_until = NULL, updated_at = NOW() WHERE id = ?");
                $stmt->execute([$hash, $userId]);

                if (function_exists('log_audit')) {
                    log_audit('reset_password', 'users', (string)$userId, "Reset user password");
                }

                set_flash('success', "Password successfully reset for selected user.");
                redirect(APP_URL . '/modules/users/index.php');
            } catch (Exception $e) {
                $errors[] = "Error resetting password: " . $e->getMessage();
            }
        }
    }
}

// Fetch all users with aggregated roles, overrides count, and linked staff records
$users = db_fetch_all("
    SELECT
        u.id,
        u.username,
        u.full_name,
        u.email,
        u.phone,
        u.status,
        u.last_login_at,
        GROUP_CONCAT(r.id ORDER BY r.id ASC) AS role_ids_csv,
        GROUP_CONCAT(r.role_name ORDER BY r.id ASC SEPARATOR ', ') AS role_names,
        GROUP_CONCAT(r.role_code ORDER BY r.id ASC SEPARATOR ',') AS role_codes_csv,
        GROUP_CONCAT(COALESCE(r.access_scope, 'both') ORDER BY r.id ASC SEPARATOR ',') AS role_scopes_csv,
        (SELECT COUNT(*) FROM user_permissions up WHERE up.user_id = u.id AND up.effect = 'allow') AS allow_overrides,
        (SELECT COUNT(*) FROM user_permissions up WHERE up.user_id = u.id AND up.effect = 'deny') AS deny_overrides,
        (SELECT id FROM bookers b WHERE b.user_id = u.id AND b.is_deleted = 0 LIMIT 1) AS linked_booker_id,
        (SELECT booker_name FROM bookers b WHERE b.user_id = u.id AND b.is_deleted = 0 LIMIT 1) AS linked_booker_name,
        (SELECT id FROM salesmen s WHERE s.user_id = u.id AND s.is_deleted = 0 LIMIT 1) AS linked_salesman_id,
        (SELECT salesman_name FROM salesmen s WHERE s.user_id = u.id AND s.is_deleted = 0 LIMIT 1) AS linked_salesman_name
    FROM users u
    LEFT JOIN user_roles ur ON u.id = ur.user_id
    LEFT JOIN roles r ON ur.role_id = r.id
    WHERE u.is_deleted = 0
    GROUP BY u.id
    ORDER BY u.id ASC
");

$roles = db_fetch_all("
    SELECT
        r.id, r.role_name, r.role_code, r.description, COALESCE(r.access_scope, 'both') AS access_scope, r.is_system,
        (SELECT COUNT(*) FROM role_permissions rp WHERE rp.role_id = r.id) AS perm_count
    FROM roles r
    ORDER BY r.is_system DESC, r.id ASC
");
$totalPerms = (int)db_fetch_val("SELECT COUNT(*) FROM permissions");

$allBookers  = db_fetch_all("SELECT id, booker_code, booker_name, user_id FROM bookers WHERE is_deleted = 0 AND is_active = 1 ORDER BY booker_name ASC");
$allSalesmen = db_fetch_all("SELECT id, employee_code, salesman_name, user_id FROM salesmen WHERE is_deleted = 0 AND is_active = 1 ORDER BY salesman_name ASC");

require_once INCLUDES_PATH . '/header.php';
require_once INCLUDES_PATH . '/sidebar.php';
require_once INCLUDES_PATH . '/topbar.php';
?>

<div class="content-wrapper">
    <div class="container-fluid py-3">
        <!-- Page Header -->
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <div>
                <h4 class="mb-1 text-navy fw-bold">
                    <i class="bi bi-shield-lock-fill me-2"></i>Users, Roles &amp; Access Control
                </h4>
                <p class="text-muted small mb-0">Assign single/multi roles, link field staff profiles, and fine-tune per-user ERP &amp; Mobile permissions.</p>
            </div>
            <div class="d-flex align-items-center gap-2">
                <div class="btn-group btn-group-sm" role="group">
                    <a href="index.php" class="btn btn-navy active"><i class="bi bi-people me-1"></i> Users Directory</a>
                    <?php if (has_any_permission(['roles_manage', 'users_manage'])): ?>
                        <a href="roles.php" class="btn btn-outline-navy"><i class="bi bi-diagram-3 me-1"></i> Roles &amp; Permissions Matrix</a>
                    <?php endif; ?>
                </div>
                <button type="button" class="btn btn-primary btn-sm" onclick="openDrawer('drawer-new-user')">
                    <i class="bi bi-person-plus-fill me-1"></i> Add New User (F4)
                </button>
            </div>
        </div>

        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger shadow-sm border-0 mb-3">
                <i class="bi bi-exclamation-triangle-fill me-2"></i>
                <?= htmlspecialchars(implode(', ', $errors)) ?>
            </div>
        <?php endif; ?>

        <!-- Users Table -->
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center">
                <span class="fw-bold text-navy">
                    <i class="bi bi-people-fill me-1"></i> System Operator &amp; Field App Accounts (<?= count($users) ?>)
                </span>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0" style="font-size: 13px;">
                    <thead class="table-light">
                        <tr>
                            <th>#</th>
                            <th>User Information</th>
                            <th>Assigned Role(s) &amp; Channel</th>
                            <th>Field Staff Link &amp; Overrides</th>
                            <th>Contact</th>
                            <th>Status</th>
                            <th>Last Sign-In</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($users as $idx => $u): ?>
                            <?php
                            $scopes = array_filter(explode(',', (string)$u['role_scopes_csv']));
                            $codes  = array_filter(explode(',', (string)$u['role_codes_csv']));
                            $canErp = in_array('admin', $codes, true) || in_array('erp', $scopes, true) || in_array('both', $scopes, true);
                            $canMob = in_array('admin', $codes, true) || in_array('mobile', $scopes, true) || in_array('both', $scopes, true);
                            $roleIdsArr = array_values(array_filter(array_map('intval', explode(',', (string)$u['role_ids_csv']))));
                            ?>
                            <tr>
                                <td class="text-muted"><?= $idx + 1 ?></td>
                                <td>
                                    <div class="fw-bold text-navy"><?= htmlspecialchars($u['full_name']) ?></div>
                                    <small class="text-muted"><code><?= htmlspecialchars($u['username']) ?></code></small>
                                </td>
                                <td>
                                    <div class="d-flex flex-wrap gap-1 mb-1">
                                        <?php if (!empty($u['role_names'])): ?>
                                            <?php foreach (explode(', ', $u['role_names']) as $rName): ?>
                                                <span class="badge bg-navy text-white"><?= htmlspecialchars($rName) ?></span>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <span class="badge bg-secondary">No Role</span>
                                        <?php endif; ?>
                                    </div>
                                    <div>
                                        <?php if ($canErp && $canMob): ?>
                                            <span class="badge bg-success-subtle text-success border border-success-subtle" style="font-size: 10px;"><i class="bi bi-layers me-1"></i>ERP + Mobile</span>
                                        <?php elseif ($canMob): ?>
                                            <span class="badge bg-info-subtle text-info border border-info-subtle" style="font-size: 10px;"><i class="bi bi-phone me-1"></i>Mobile App Only</span>
                                        <?php else: ?>
                                            <span class="badge bg-primary-subtle text-primary border border-primary-subtle" style="font-size: 10px;"><i class="bi bi-laptop me-1"></i>ERP Only</span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td>
                                    <?php if (!empty($u['linked_booker_name'])): ?>
                                        <div class="small"><span class="badge bg-warning-subtle text-dark border">Booker: <?= htmlspecialchars($u['linked_booker_name']) ?></span></div>
                                    <?php endif; ?>
                                    <?php if (!empty($u['linked_salesman_name'])): ?>
                                        <div class="small mt-1"><span class="badge bg-info-subtle text-dark border">Salesman: <?= htmlspecialchars($u['linked_salesman_name']) ?></span></div>
                                    <?php endif; ?>
                                    <?php if ((int)$u['allow_overrides'] > 0 || (int)$u['deny_overrides'] > 0): ?>
                                        <div class="mt-1" style="font-size: 11px;">
                                            <?php if ((int)$u['allow_overrides'] > 0): ?>
                                                <span class="badge bg-success">+<?= (int)$u['allow_overrides'] ?> Allow</span>
                                            <?php endif; ?>
                                            <?php if ((int)$u['deny_overrides'] > 0): ?>
                                                <span class="badge bg-danger">-<?= (int)$u['deny_overrides'] ?> Deny</span>
                                            <?php endif; ?>
                                        </div>
                                    <?php elseif (empty($u['linked_booker_name']) && empty($u['linked_salesman_name'])): ?>
                                        <span class="text-muted small">Inherits role</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div><?= htmlspecialchars($u['phone'] ?: 'No Phone') ?></div>
                                    <small class="text-muted"><?= htmlspecialchars($u['email'] ?: '-') ?></small>
                                </td>
                                <td>
                                    <?php if ($u['status'] === 'active'): ?>
                                        <span class="badge bg-success-subtle text-success border border-success">
                                            <i class="bi bi-check-circle me-1"></i>Active
                                        </span>
                                    <?php else: ?>
                                        <span class="badge bg-danger-subtle text-danger border border-danger">
                                            <i class="bi bi-slash-circle me-1"></i>Inactive
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="small text-muted text-nowrap">
                                    <?= !empty($u['last_login_at']) ? date('d-m-Y H:i', strtotime($u['last_login_at'])) : 'Never' ?>
                                </td>
                                <td class="text-end text-nowrap">
                                    <div class="btn-group btn-group-sm">
                                        <!-- Edit User & Roles -->
                                        <button type="button" class="btn btn-outline-primary" title="Edit User & Assigned Roles"
                                                onclick='openEditUserDrawer(<?= json_encode([
                                                    "id" => (int)$u["id"],
                                                    "username" => $u["username"],
                                                    "full_name" => $u["full_name"],
                                                    "phone" => $u["phone"] ?? "",
                                                    "email" => $u["email"] ?? "",
                                                    "status" => $u["status"],
                                                    "role_ids" => $roleIdsArr,
                                                    "linked_booker_id" => (int)($u["linked_booker_id"] ?? 0),
                                                    "linked_salesman_id" => (int)($u["linked_salesman_id"] ?? 0),
                                                ], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                                            <i class="bi bi-pencil-square"></i>
                                        </button>

                                        <!-- Per-User Granular Overrides -->
                                        <a href="user_permissions.php?id=<?= $u['id'] ?>" class="btn btn-outline-warning text-dark" title="Custom User Permission Overrides">
                                            <i class="bi bi-sliders"></i>
                                        </a>

                                        <!-- Toggle Status -->
                                        <form method="POST" action="index.php" class="d-inline" onsubmit="return confirm('Change user status?');">
                                            <input type="hidden" name="action" value="toggle_status">
                                            <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
                                            <input type="hidden" name="new_status" value="<?= $u['status'] === 'active' ? 'inactive' : 'active' ?>">
                                            <button type="submit" class="btn btn-outline-secondary" title="Toggle Active/Inactive">
                                                <i class="bi <?= $u['status'] === 'active' ? 'bi-toggle-on text-success fs-6' : 'bi-toggle-off text-muted fs-6' ?>"></i>
                                            </button>
                                        </form>

                                        <!-- Reset Password -->
                                        <button type="button" class="btn btn-outline-navy" title="Reset Password"
                                                onclick="promptResetPassword(<?= $u['id'] ?>, '<?= htmlspecialchars($u['username'], ENT_QUOTES) ?>')">
                                            <i class="bi bi-key-fill"></i>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Configured Roles Directory (Click any role to edit its granular permissions) -->
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center">
                <h6 class="mb-0 fw-bold text-navy">
                    <i class="bi bi-person-badge-fill me-1"></i> Access Roles &amp; Granular Permissions (Click any role to configure)
                </h6>
                <a href="roles.php" class="btn btn-sm btn-outline-primary"><i class="bi bi-sliders me-1"></i> Open Permission Matrix</a>
            </div>
            <div class="card-body">
                <div class="row g-3">
                    <?php foreach ($roles as $r): ?>
                        <div class="col-md-3">
                            <a href="roles.php?role_id=<?= $r['id'] ?>" class="text-decoration-none">
                                <div class="p-3 border rounded bg-light h-100 hover-shadow">
                                    <div class="d-flex justify-content-between align-items-start gap-1 mb-1">
                                        <div class="fw-bold text-navy"><?= htmlspecialchars($r['role_name']) ?></div>
                                        <span class="badge bg-primary-subtle text-primary"><?= $r['role_code'] === 'admin' ? $totalPerms : (int)$r['perm_count'] ?>/<?= $totalPerms ?></span>
                                    </div>
                                    <div class="mb-2 d-flex align-items-center gap-2">
                                        <code class="small text-primary"><?= htmlspecialchars($r['role_code']) ?></code>
                                        <span class="badge bg-secondary-subtle text-dark" style="font-size: 10px;"><?= strtoupper($r['access_scope']) ?></span>
                                    </div>
                                    <p class="text-muted small mb-0"><?= htmlspecialchars($r['description'] ?: 'Standard access profile') ?></p>
                                </div>
                            </a>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Drawer: Add New User -->
<div id="drawer-new-user" class="dms-drawer">
    <div class="dms-drawer-header">
        <span><i class="bi bi-person-plus-fill me-2"></i> Create System Operator / App Account</span>
        <button type="button" class="btn-close" onclick="closeDrawer()"></button>
    </div>
    <form method="POST" action="index.php">
        <input type="hidden" name="action" value="create_user">
        <div class="dms-drawer-body">
            <div class="mb-3">
                <label class="form-label fw-semibold">Login Username <span class="text-danger">*</span></label>
                <input type="text" name="username" class="form-control" placeholder="e.g. imran_booker" required autocomplete="off">
            </div>
            <div class="mb-3">
                <label class="form-label fw-semibold">Full Name <span class="text-danger">*</span></label>
                <input type="text" name="full_name" class="form-control" placeholder="e.g. Imran Butt" required>
            </div>
            <div class="mb-3">
                <label class="form-label fw-semibold">Assigned Role(s) <span class="text-danger">*</span></label>
                <div class="border rounded p-2 bg-light" style="max-height: 170px; overflow-y: auto;">
                    <?php foreach ($roles as $r): ?>
                        <div class="form-check mb-1">
                            <input class="form-check-input" type="checkbox" name="role_ids[]" value="<?= $r['id'] ?>" id="newRole_<?= $r['id'] ?>">
                            <label class="form-check-label small" for="newRole_<?= $r['id'] ?>">
                                <strong><?= htmlspecialchars($r['role_name']) ?></strong>
                                <span class="text-muted">(<?= strtoupper($r['access_scope']) ?>)</span>
                            </label>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="row g-2 mb-3">
                <div class="col-md-6">
                    <label class="form-label small fw-semibold">Link Order Booker (Optional)</label>
                    <select name="linked_booker_id" class="form-select form-select-sm">
                        <option value="0">-- None --</option>
                        <?php foreach ($allBookers as $bk): ?>
                            <option value="<?= $bk['id'] ?>"><?= htmlspecialchars($bk['booker_name']) ?> (<?= htmlspecialchars($bk['booker_code']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="form-label small fw-semibold">Link Salesman (Optional)</label>
                    <select name="linked_salesman_id" class="form-select form-select-sm">
                        <option value="0">-- None --</option>
                        <?php foreach ($allSalesmen as $sm): ?>
                            <option value="<?= $sm['id'] ?>"><?= htmlspecialchars($sm['salesman_name']) ?> (<?= htmlspecialchars($sm['employee_code']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="row g-2 mb-3">
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Contact Phone</label>
                    <input type="text" name="phone" class="form-control" placeholder="0300-1234567">
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Email Address</label>
                    <input type="email" name="email" class="form-control" placeholder="staff@distributor.com">
                </div>
            </div>
            <div class="row g-2 mb-3">
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Password <span class="text-danger">*</span></label>
                    <input type="password" name="password" class="form-control" minlength="6" placeholder="Min. 6 chars" required autocomplete="new-password">
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Initial Status</label>
                    <select name="status" class="form-select">
                        <option value="active">Active</option>
                        <option value="inactive">Inactive</option>
                    </select>
                </div>
            </div>
        </div>
        <div class="dms-drawer-footer">
            <button type="button" class="btn btn-secondary me-2" onclick="closeDrawer()">Cancel</button>
            <button type="submit" class="btn btn-navy"><i class="bi bi-check-circle me-1"></i> Create Account</button>
        </div>
    </form>
</div>

<!-- Drawer: Edit User & Roles -->
<div id="drawer-edit-user" class="dms-drawer">
    <div class="dms-drawer-header">
        <span><i class="bi bi-pencil-square me-2"></i> Edit User: <span id="editUserTitleCode"></span></span>
        <button type="button" class="btn-close" onclick="closeDrawer()"></button>
    </div>
    <form method="POST" action="index.php">
        <input type="hidden" name="action" value="edit_user">
        <input type="hidden" name="user_id" id="editUserId" value="0">
        <div class="dms-drawer-body">
            <div class="mb-3">
                <label class="form-label fw-semibold">Full Name <span class="text-danger">*</span></label>
                <input type="text" name="full_name" id="editFullName" class="form-control" required>
            </div>
            <div class="mb-3">
                <label class="form-label fw-semibold">Assigned Role(s) <span class="text-danger">*</span></label>
                <div class="border rounded p-2 bg-light" style="max-height: 170px; overflow-y: auto;">
                    <?php foreach ($roles as $r): ?>
                        <div class="form-check mb-1">
                            <input class="form-check-input edit-role-cb" type="checkbox" name="role_ids[]" value="<?= $r['id'] ?>" id="editRole_<?= $r['id'] ?>">
                            <label class="form-check-label small" for="editRole_<?= $r['id'] ?>">
                                <strong><?= htmlspecialchars($r['role_name']) ?></strong>
                                <span class="text-muted">(<?= strtoupper($r['access_scope']) ?>)</span>
                            </label>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="row g-2 mb-3">
                <div class="col-md-6">
                    <label class="form-label small fw-semibold">Link Order Booker</label>
                    <select name="linked_booker_id" id="editLinkedBooker" class="form-select form-select-sm">
                        <option value="0">-- None --</option>
                        <?php foreach ($allBookers as $bk): ?>
                            <option value="<?= $bk['id'] ?>"><?= htmlspecialchars($bk['booker_name']) ?> (<?= htmlspecialchars($bk['booker_code']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="form-label small fw-semibold">Link Salesman</label>
                    <select name="linked_salesman_id" id="editLinkedSalesman" class="form-select form-select-sm">
                        <option value="0">-- None --</option>
                        <?php foreach ($allSalesmen as $sm): ?>
                            <option value="<?= $sm['id'] ?>"><?= htmlspecialchars($sm['salesman_name']) ?> (<?= htmlspecialchars($sm['employee_code']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="row g-2 mb-3">
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Contact Phone</label>
                    <input type="text" name="phone" id="editPhone" class="form-control">
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Email Address</label>
                    <input type="email" name="email" id="editEmail" class="form-control">
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label fw-semibold">Status</label>
                <select name="status" id="editStatus" class="form-select">
                    <option value="active">Active</option>
                    <option value="inactive">Inactive</option>
                </select>
            </div>
        </div>
        <div class="dms-drawer-footer">
            <button type="button" class="btn btn-secondary me-2" onclick="closeDrawer()">Cancel</button>
            <button type="submit" class="btn btn-primary"><i class="bi bi-check2-circle me-1"></i> Save Changes</button>
        </div>
    </form>
</div>

<!-- Hidden Form for Password Reset Prompt -->
<form id="resetPassForm" method="POST" action="index.php" style="display: none;">
    <input type="hidden" name="action" value="reset_password">
    <input type="hidden" name="user_id" id="resetUserId" value="">
    <input type="hidden" name="new_password" id="resetNewPass" value="">
</form>

<script>
function openEditUserDrawer(u) {
    document.getElementById('editUserId').value = u.id;
    document.getElementById('editUserTitleCode').textContent = u.username;
    document.getElementById('editFullName').value = u.full_name || '';
    document.getElementById('editPhone').value = u.phone || '';
    document.getElementById('editEmail').value = u.email || '';
    document.getElementById('editStatus').value = u.status || 'active';
    document.getElementById('editLinkedBooker').value = String(u.linked_booker_id || 0);
    document.getElementById('editLinkedSalesman').value = String(u.linked_salesman_id || 0);

    const roleSet = new Set((u.role_ids || []).map(Number));
    document.querySelectorAll('.edit-role-cb').forEach(cb => {
        cb.checked = roleSet.has(Number(cb.value));
    });

    openDrawer('drawer-edit-user');
}

function promptResetPassword(userId, username) {
    const newPass = prompt('Enter new password for user "' + username + '" (minimum 6 characters):');
    if (newPass && newPass.trim().length >= 6) {
        document.getElementById('resetUserId').value = userId;
        document.getElementById('resetNewPass').value = newPass.trim();
        document.getElementById('resetPassForm').submit();
    } else if (newPass !== null) {
        alert('Password must be at least 6 characters long.');
    }
}

document.addEventListener('keydown', function(e) {
    if (e.key === 'F4') {
        e.preventDefault();
        openDrawer('drawer-new-user');
    }
});
</script>

<?php
require_once INCLUDES_PATH . '/footer.php';
?>
