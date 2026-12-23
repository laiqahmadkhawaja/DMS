<?php
/**
 * DMS - Distribution Management System
 * Granular Roles & Page/Feature Permission Matrix
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';

require_login();
require_any_permission(['roles_manage', 'users_manage']);

ensure_granular_rbac_schema();

$pageTitle = 'Roles & Granular Permissions';
$activeMenu = 'users';
$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => APP_URL . '/dashboard.php'],
    ['label' => 'Users & Roles', 'url' => APP_URL . '/modules/users/index.php'],
    ['label' => 'Roles & Permission Matrix', 'url' => '']
];

$errors = [];
$selectedRoleId = (int)($_GET['role_id'] ?? $_POST['role_id'] ?? 0);

// Handle POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = clean_input($_POST['action'] ?? '');

    if ($action === 'create_role') {
        $roleName    = trim(clean_input($_POST['role_name'] ?? ''));
        $rawCode     = strtolower(trim(clean_input($_POST['role_code'] ?? '')));
        $roleCode    = preg_replace('/[^a-z0-9_]+/', '_', $rawCode ?: strtolower($roleName));
        $roleCode    = trim($roleCode, '_');
        $description = trim(clean_input($_POST['description'] ?? ''));
        $accessScope = in_array($_POST['access_scope'] ?? 'both', ['erp', 'mobile', 'both'], true) ? $_POST['access_scope'] : 'both';
        $cloneFromId = (int)($_POST['clone_role_id'] ?? 0);

        if ($roleName === '' || $roleCode === '') {
            $errors[] = 'Role name and code are required.';
        } else {
            $dup = db_fetch_val("SELECT id FROM roles WHERE role_code = ? OR role_name = ?", [$roleCode, $roleName]);
            if ($dup) {
                $errors[] = "A role with code '{$roleCode}' or name '{$roleName}' already exists.";
            }
        }

        if (empty($errors)) {
            try {
                db()->beginTransaction();
                $stmt = db()->prepare("
                    INSERT INTO roles (role_name, role_code, description, access_scope, is_system, created_at, updated_at)
                    VALUES (?, ?, ?, ?, 0, NOW(), NOW())
                ");
                $stmt->execute([$roleName, $roleCode, $description, $accessScope]);
                $newRoleId = (int)db()->lastInsertId();

                if ($cloneFromId > 0) {
                    db()->prepare("
                        INSERT IGNORE INTO role_permissions (role_id, permission_id, created_at)
                        SELECT ?, permission_id, NOW()
                        FROM role_permissions
                        WHERE role_id = ?
                    ")->execute([$newRoleId, $cloneFromId]);
                }

                if (function_exists('log_audit')) {
                    log_audit('create_role', 'roles', (string)$newRoleId, "Created custom role '{$roleName}' ({$roleCode}, scope={$accessScope})");
                }
                db()->commit();
                set_flash('success', "Custom role <strong>" . e($roleName) . "</strong> created. Configure its page & feature permissions below.");
                redirect(APP_URL . '/modules/users/roles.php?role_id=' . $newRoleId);
            } catch (Exception $e) {
                if (db()->inTransaction()) db()->rollBack();
                $errors[] = 'Failed to create role: ' . $e->getMessage();
            }
        }
    } elseif ($action === 'update_role_meta') {
        $rid         = (int)($_POST['role_id'] ?? 0);
        $roleName    = trim(clean_input($_POST['role_name'] ?? ''));
        $description = trim(clean_input($_POST['description'] ?? ''));
        $accessScope = in_array($_POST['access_scope'] ?? 'both', ['erp', 'mobile', 'both'], true) ? $_POST['access_scope'] : 'both';

        $roleRow = db_fetch_one("SELECT * FROM roles WHERE id = ?", [$rid]);
        if (!$roleRow) {
            $errors[] = 'Role not found.';
        } elseif ($roleName === '') {
            $errors[] = 'Role name cannot be empty.';
        } else {
            if ($roleRow['role_code'] === 'admin') {
                $accessScope = 'both';
            }
            $dup = db_fetch_val("SELECT id FROM roles WHERE role_name = ? AND id != ?", [$roleName, $rid]);
            if ($dup) {
                $errors[] = "Another role named '{$roleName}' already exists.";
            }
        }

        if (empty($errors)) {
            db()->prepare("
                UPDATE roles
                SET role_name = ?, description = ?, access_scope = ?, updated_at = NOW()
                WHERE id = ?
            ")->execute([$roleName, $description, $accessScope, $rid]);

            if (function_exists('log_audit')) {
                log_audit('update_role', 'roles', (string)$rid, "Updated role '{$roleName}' (scope={$accessScope})");
            }
            sync_current_user_rbac(true);
            set_flash('success', "Role settings updated for <strong>" . e($roleName) . "</strong>.");
            redirect(APP_URL . '/modules/users/roles.php?role_id=' . $rid);
        }
    } elseif ($action === 'save_permissions') {
        $rid = (int)($_POST['role_id'] ?? 0);
        $permIds = array_values(array_unique(array_filter(array_map('intval', $_POST['permission_ids'] ?? []), fn($v) => $v > 0)));
        $roleRow = db_fetch_one("SELECT * FROM roles WHERE id = ?", [$rid]);

        if (!$roleRow) {
            $errors[] = 'Role not found.';
        } elseif ($roleRow['role_code'] === 'admin') {
            $errors[] = 'Administrator retains unrestricted full system access.';
        } else {
            try {
                db()->beginTransaction();
                db()->prepare("DELETE FROM role_permissions WHERE role_id = ?")->execute([$rid]);

                if (!empty($permIds)) {
                    $validIds = db_fetch_all("SELECT id FROM permissions");
                    $validSet = array_flip(array_column($validIds, 'id'));
                    $ins = db()->prepare("INSERT IGNORE INTO role_permissions (role_id, permission_id, created_at) VALUES (?, ?, NOW())");
                    foreach ($permIds as $pid) {
                        if (isset($validSet[$pid])) {
                            $ins->execute([$rid, $pid]);
                        }
                    }
                }

                if (function_exists('log_audit')) {
                    log_audit('update_role_permissions', 'roles', (string)$rid, "Updated permissions for role '{$roleRow['role_name']}' (" . count($permIds) . " enabled)");
                }
                db()->commit();
                sync_current_user_rbac(true);
                set_flash('success', "Saved <strong>" . count($permIds) . "</strong> granular permissions for <strong>" . e($roleRow['role_name']) . "</strong>. Active sessions take effect immediately.");
                redirect(APP_URL . '/modules/users/roles.php?role_id=' . $rid);
            } catch (Exception $e) {
                if (db()->inTransaction()) db()->rollBack();
                $errors[] = 'Failed to save permissions: ' . $e->getMessage();
            }
        }
    } elseif ($action === 'delete_role') {
        $rid = (int)($_POST['role_id'] ?? 0);
        $roleRow = db_fetch_one("SELECT * FROM roles WHERE id = ?", [$rid]);
        if (!$roleRow) {
            $errors[] = 'Role not found.';
        } elseif ((int)$roleRow['is_system'] === 1) {
            $errors[] = 'Built-in system roles cannot be deleted.';
        } else {
            $assignedUsers = (int)db_fetch_val("
                SELECT COUNT(*)
                FROM user_roles ur
                JOIN users u ON u.id = ur.user_id
                WHERE ur.role_id = ? AND u.is_deleted = 0
            ", [$rid]);
            if ($assignedUsers > 0) {
                $errors[] = "Cannot delete '{$roleRow['role_name']}': {$assignedUsers} active user(s) still have this role. Reassign them first.";
            } else {
                db()->beginTransaction();
                db()->prepare("DELETE FROM role_permissions WHERE role_id = ?")->execute([$rid]);
                db()->prepare("DELETE FROM user_roles WHERE role_id = ?")->execute([$rid]);
                db()->prepare("DELETE FROM roles WHERE id = ? AND is_system = 0")->execute([$rid]);
                if (function_exists('log_audit')) {
                    log_audit('delete_role', 'roles', (string)$rid, "Deleted custom role '{$roleRow['role_name']}'");
                }
                db()->commit();
                set_flash('success', "Custom role <strong>" . e($roleRow['role_name']) . "</strong> deleted.");
                redirect(APP_URL . '/modules/users/roles.php');
            }
        }
    }
}

// Fetch all roles with stats
$roles = db_fetch_all("
    SELECT
        r.*,
        COALESCE(r.access_scope, 'both') AS access_scope,
        (SELECT COUNT(*) FROM role_permissions rp WHERE rp.role_id = r.id) AS perm_count,
        (SELECT COUNT(DISTINCT ur.user_id) FROM user_roles ur JOIN users u ON u.id = ur.user_id WHERE ur.role_id = r.id AND u.is_deleted = 0) AS user_count
    FROM roles r
    ORDER BY r.is_system DESC, r.id ASC
");

if ($selectedRoleId <= 0 && !empty($roles)) {
    // Default to Operations Manager or first non-admin role for immediate configurability
    $selectedRoleId = (int)($roles[1]['id'] ?? $roles[0]['id']);
}

$selectedRole = null;
foreach ($roles as $r) {
    if ((int)$r['id'] === $selectedRoleId) {
        $selectedRole = $r;
        break;
    }
}
if (!$selectedRole && !empty($roles)) {
    $selectedRole = $roles[0];
    $selectedRoleId = (int)$selectedRole['id'];
}

$allPermissions = db_fetch_all("
    SELECT id, module, permission_code, permission_name, description
    FROM permissions
    ORDER BY module ASC, id ASC
");
$totalPermissionsCount = count($allPermissions);

$heldPermissionIds = [];
if ($selectedRole) {
    if ($selectedRole['role_code'] === 'admin') {
        $heldPermissionIds = array_flip(array_column($allPermissions, 'id'));
    } else {
        $heldRows = db_fetch_all("SELECT permission_id FROM role_permissions WHERE role_id = ?", [$selectedRoleId]);
        $heldPermissionIds = array_flip(array_column($heldRows, 'permission_id'));
    }
}

// Group permissions by UI order
$uiGroups = get_permission_ui_groups();
$groupedPermissions = [];
foreach ($uiGroups as $modKey => $meta) {
    $groupedPermissions[$modKey] = [];
}
foreach ($allPermissions as $perm) {
    $mod = $perm['module'] ?: 'general';
    if (!isset($groupedPermissions[$mod])) {
        $groupedPermissions[$mod] = [];
        $uiGroups[$mod] = ['label' => ucwords(str_replace('_', ' ', $mod)), 'icon' => 'bi-grid', 'color' => 'secondary'];
    }
    $groupedPermissions[$mod][] = $perm;
}

$scopeBadge = static function (string $scope): string {
    return match ($scope) {
        'mobile' => '<span class="badge bg-info-subtle text-info border border-info-subtle"><i class="bi bi-phone me-1"></i>Mobile Only</span>',
        'erp'    => '<span class="badge bg-primary-subtle text-primary border border-primary-subtle"><i class="bi bi-laptop me-1"></i>ERP Only</span>',
        default  => '<span class="badge bg-success-subtle text-success border border-success-subtle"><i class="bi bi-layers me-1"></i>ERP + Mobile</span>',
    };
};

require_once INCLUDES_PATH . '/header.php';
require_once INCLUDES_PATH . '/sidebar.php';
require_once INCLUDES_PATH . '/topbar.php';
?>

<div class="content-wrapper">
    <div class="container-fluid py-3">

        <!-- Header & Nav Switch -->
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <div>
                <h4 class="mb-1 text-navy fw-bold">
                    <i class="bi bi-diagram-3-fill me-2"></i>Roles &amp; Granular Permission Matrix
                </h4>
                <p class="text-muted small mb-0">Control page-by-page &amp; feature-by-feature access for ERP Desktop and the Mobile App.</p>
            </div>
            <div class="d-flex align-items-center gap-2">
                <div class="btn-group btn-group-sm" role="group">
                    <a href="index.php" class="btn btn-outline-navy"><i class="bi bi-people me-1"></i> Users Directory</a>
                    <a href="roles.php" class="btn btn-navy active"><i class="bi bi-shield-check me-1"></i> Roles &amp; Permissions</a>
                </div>
                <button type="button" class="btn btn-primary btn-sm" onclick="openDrawer('drawer-create-role')">
                    <i class="bi bi-plus-circle me-1"></i> New Custom Role
                </button>
            </div>
        </div>

        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger shadow-sm border-0 mb-3">
                <i class="bi bi-exclamation-triangle-fill me-2"></i><?= htmlspecialchars(implode(' | ', $errors)) ?>
            </div>
        <?php endif; ?>

        <div class="row g-3">
            <!-- Left: Roles List -->
            <div class="col-lg-3">
                <div class="card border-0 shadow-sm">
                    <div class="card-header bg-white py-2 border-bottom fw-bold text-navy d-flex justify-content-between align-items-center">
                        <span><i class="bi bi-person-badge me-1"></i> Access Roles (<?= count($roles) ?>)</span>
                    </div>
                    <div class="list-group list-group-flush">
                        <?php foreach ($roles as $r): ?>
                            <?php $isActive = ((int)$r['id'] === $selectedRoleId); ?>
                            <a href="roles.php?role_id=<?= $r['id'] ?>"
                               class="list-group-item list-group-item-action py-2 px-3 <?= $isActive ? 'active' : '' ?>">
                                <div class="d-flex justify-content-between align-items-start gap-1">
                                    <div class="fw-bold text-truncate"><?= htmlspecialchars($r['role_name']) ?></div>
                                    <?php if ((int)$r['is_system'] === 1): ?>
                                        <span class="badge <?= $isActive ? 'bg-light text-dark' : 'bg-secondary-subtle text-secondary' ?>" style="font-size: 10px;">SYSTEM</span>
                                    <?php else: ?>
                                        <span class="badge <?= $isActive ? 'bg-warning text-dark' : 'bg-warning-subtle text-dark' ?>" style="font-size: 10px;">CUSTOM</span>
                                    <?php endif; ?>
                                </div>
                                <div class="d-flex justify-content-between align-items-center mt-1" style="font-size: 11px;">
                                    <span class="<?= $isActive ? 'text-white-50' : 'text-muted' ?>">
                                        <?php if ($r['role_code'] === 'admin'): ?>
                                            All <?= $totalPermissionsCount ?> perms
                                        <?php else: ?>
                                            <?= (int)$r['perm_count'] ?> / <?= $totalPermissionsCount ?> perms
                                        <?php endif; ?>
                                        &middot; <?= (int)$r['user_count'] ?> user(s)
                                    </span>
                                    <?php if (!$isActive): ?>
                                        <?= $scopeBadge($r['access_scope']) ?>
                                    <?php else: ?>
                                        <span class="badge bg-white bg-opacity-25 text-white"><?= strtoupper($r['access_scope']) ?></span>
                                    <?php endif; ?>
                                </div>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <!-- Right: Selected Role Meta + Permission Matrix -->
            <div class="col-lg-9">
                <?php if ($selectedRole): ?>
                    <?php $isAdminRole = ($selectedRole['role_code'] === 'admin'); ?>

                    <!-- Role Profile & Channel Scope Card -->
                    <div class="card border-0 shadow-sm mb-3">
                        <div class="card-body p-3">
                            <form method="POST" action="roles.php?role_id=<?= $selectedRoleId ?>" class="row g-2 align-items-end">
                                <input type="hidden" name="action" value="update_role_meta">
                                <input type="hidden" name="role_id" value="<?= $selectedRoleId ?>">

                                <div class="col-md-3">
                                    <label class="form-label small fw-semibold mb-1">Role Name</label>
                                    <input type="text" name="role_name" class="form-control form-control-sm" value="<?= htmlspecialchars($selectedRole['role_name']) ?>" required>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label small fw-semibold mb-1">Channel Access</label>
                                    <select name="access_scope" class="form-select form-select-sm" <?= $isAdminRole ? 'disabled' : '' ?>>
                                        <option value="both" <?= $selectedRole['access_scope'] === 'both' ? 'selected' : '' ?>>ERP + Mobile App</option>
                                        <option value="erp" <?= $selectedRole['access_scope'] === 'erp' ? 'selected' : '' ?>>ERP Desktop Only</option>
                                        <option value="mobile" <?= $selectedRole['access_scope'] === 'mobile' ? 'selected' : '' ?>>Mobile App Only</option>
                                    </select>
                                    <?php if ($isAdminRole): ?>
                                        <input type="hidden" name="access_scope" value="both">
                                    <?php endif; ?>
                                </div>
                                <div class="col-md-5">
                                    <label class="form-label small fw-semibold mb-1">Description</label>
                                    <input type="text" name="description" class="form-control form-control-sm" value="<?= htmlspecialchars($selectedRole['description'] ?? '') ?>" placeholder="Brief description of role duties">
                                </div>
                                <div class="col-md-2 d-flex gap-1">
                                    <button type="submit" class="btn btn-sm btn-outline-navy flex-fill">
                                        <i class="bi bi-save me-1"></i> Save Info
                                    </button>
                                </div>
                            </form>

                            <?php if ((int)$selectedRole['is_system'] === 0): ?>
                                <div class="mt-2 pt-2 border-top d-flex justify-content-between align-items-center small">
                                    <span class="text-muted">Role Code: <code><?= htmlspecialchars($selectedRole['role_code']) ?></code></span>
                                    <form method="POST" action="roles.php" class="d-inline" onsubmit="return confirm('Delete custom role <?= htmlspecialchars($selectedRole['role_name'], ENT_QUOTES) ?>?');">
                                        <input type="hidden" name="action" value="delete_role">
                                        <input type="hidden" name="role_id" value="<?= $selectedRoleId ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-2" <?= ((int)$selectedRole['user_count'] > 0) ? 'disabled title="Reassign users first"' : '' ?>>
                                            <i class="bi bi-trash me-1"></i> Delete Custom Role
                                        </button>
                                    </form>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php if ($isAdminRole): ?>
                        <div class="alert alert-info border-0 shadow-sm py-2 mb-3 small">
                            <i class="bi bi-shield-fill-check me-2"></i>
                            <strong>Administrator</strong> always retains full unrestricted access to every ERP page, feature, and Mobile App tab to prevent accidental lockout.
                        </div>
                    <?php elseif ($selectedRole['role_code'] === 'sro'): ?>
                        <div class="alert alert-primary border-0 shadow-sm py-2 mb-3 small">
                            <i class="bi bi-sliders me-2"></i>
                            <strong>SRO Channel &amp; Isolation Control:</strong> Use <strong>Channel Access</strong> above to decide whether SRO users can open Desktop ERP (<em>Mobile App Only</em> blocks ERP completely; <em>ERP + Mobile App</em> allows both while landing on Mobile App by default). SRO accounts always remain strictly limited to their linked Order Booker's customers.
                        </div>
                    <?php endif; ?>

                    <!-- Permission Matrix Form -->
                    <form method="POST" action="roles.php?role_id=<?= $selectedRoleId ?>" id="matrixForm">
                        <input type="hidden" name="action" value="save_permissions">
                        <input type="hidden" name="role_id" value="<?= $selectedRoleId ?>">

                        <!-- Toolbar -->
                        <div class="card border-0 shadow-sm mb-3">
                            <div class="card-body p-2 d-flex flex-wrap justify-content-between align-items-center gap-2">
                                <div class="d-flex align-items-center gap-2 flex-grow-1" style="max-width: 440px;">
                                    <div class="input-group input-group-sm">
                                        <span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
                                        <input type="text" id="permSearchInput" class="form-control" placeholder="Filter pages, buttons, mobile tabs, or codes...">
                                    </div>
                                    <div class="btn-group btn-group-sm flex-shrink-0" role="group">
                                        <button type="button" class="btn btn-outline-secondary active filter-channel-btn" data-channel="all">All</button>
                                        <button type="button" class="btn btn-outline-primary filter-channel-btn" data-channel="mobile">Mobile</button>
                                        <button type="button" class="btn btn-outline-dark filter-channel-btn" data-channel="erp">ERP</button>
                                    </div>
                                </div>

                                <div class="d-flex flex-wrap align-items-center gap-2">
                                    <span class="badge bg-navy px-2 py-1" id="totalSelectedBadge">0 / <?= $totalPermissionsCount ?> Selected</span>
                                    <?php if (!$isAdminRole): ?>
                                        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="applyMatrixPreset('view')">View-Only</button>
                                        <button type="button" class="btn btn-sm btn-outline-primary" onclick="applyMatrixPreset('all')">Select All</button>
                                        <button type="button" class="btn btn-sm btn-outline-danger" onclick="applyMatrixPreset('none')">Clear</button>
                                        <button type="submit" class="btn btn-sm btn-success fw-bold px-3">
                                            <i class="bi bi-check2-circle me-1"></i> Save Permissions
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <!-- Grouped Modules -->
                        <div class="row g-3" id="permGroupsContainer">
                            <?php foreach ($groupedPermissions as $modKey => $perms): ?>
                                <?php if (empty($perms)) continue; ?>
                                <?php
                                $meta = $uiGroups[$modKey];
                                $isMobileGroup = ($modKey === 'mobile_app');
                                $colClass = $isMobileGroup ? 'col-12' : 'col-md-6';
                                ?>
                                <div class="<?= $colClass ?> perm-group-col" data-channel="<?= $isMobileGroup ? 'mobile' : 'erp' ?>">
                                    <div class="card border-0 shadow-sm h-100 <?= $isMobileGroup ? 'border-start border-4 border-primary' : '' ?>">
                                        <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
                                            <div class="fw-bold text-navy d-flex align-items-center gap-2">
                                                <i class="bi <?= htmlspecialchars($meta['icon']) ?> text-<?= htmlspecialchars($meta['color']) ?>"></i>
                                                <span><?= htmlspecialchars($meta['label']) ?></span>
                                                <span class="badge bg-light text-dark border group-count-badge" style="font-size: 11px;">0/<?= count($perms) ?></span>
                                            </div>
                                            <?php if (!$isAdminRole): ?>
                                                <div class="form-check form-switch m-0">
                                                    <input class="form-check-input group-toggle" type="checkbox" id="grpToggle_<?= htmlspecialchars($modKey) ?>" data-group="<?= htmlspecialchars($modKey) ?>">
                                                    <label class="form-check-label small text-muted" for="grpToggle_<?= htmlspecialchars($modKey) ?>">All</label>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                        <div class="card-body p-2">
                                            <div class="row g-2">
                                                <?php foreach ($perms as $p): ?>
                                                    <?php
                                                    $pid = (int)$p['id'];
                                                    $isChecked = isset($heldPermissionIds[$pid]);
                                                    $itemCol = $isMobileGroup ? 'col-md-4 col-sm-6' : 'col-12';
                                                    $searchText = strtolower($p['permission_name'] . ' ' . $p['permission_code'] . ' ' . $p['description'] . ' ' . $meta['label']);
                                                    ?>
                                                    <div class="<?= $itemCol ?> perm-item-wrap" data-search="<?= htmlspecialchars($searchText) ?>">
                                                        <label class="d-flex align-items-start gap-2 p-2 rounded border perm-tile <?= $isChecked ? 'bg-primary-subtle border-primary-subtle' : 'bg-light' ?>" style="cursor: <?= $isAdminRole ? 'default' : 'pointer' ?>;">
                                                            <input type="checkbox"
                                                                   class="form-check-input mt-1 flex-shrink-0 perm-checkbox"
                                                                   name="permission_ids[]"
                                                                   value="<?= $pid ?>"
                                                                   data-group="<?= htmlspecialchars($modKey) ?>"
                                                                   data-code="<?= htmlspecialchars($p['permission_code']) ?>"
                                                                   <?= $isChecked ? 'checked' : '' ?>
                                                                   <?= $isAdminRole ? 'disabled' : '' ?>>
                                                            <div class="flex-grow-1 overflow-hidden">
                                                                <div class="fw-semibold small text-dark text-truncate"><?= htmlspecialchars($p['permission_name']) ?></div>
                                                                <div class="text-muted" style="font-size: 11px; line-height: 1.25;"><?= htmlspecialchars($p['description']) ?></div>
                                                                <code style="font-size: 10px;"><?= htmlspecialchars($p['permission_code']) ?></code>
                                                            </div>
                                                        </label>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>

                        <?php if (!$isAdminRole): ?>
                            <div class="mt-3 text-end">
                                <button type="submit" class="btn btn-success px-4 fw-bold">
                                    <i class="bi bi-check2-circle me-1"></i> Save Role Permissions
                                </button>
                            </div>
                        <?php endif; ?>
                    </form>
                <?php endif; ?>
            </div>
        </div>

    </div>
</div>

<!-- Drawer: Create New Custom Role -->
<div id="drawer-create-role" class="dms-drawer">
    <div class="dms-drawer-header">
        <span><i class="bi bi-shield-plus me-2"></i> Create Custom Access Role</span>
        <button type="button" class="btn-close" onclick="closeDrawer()"></button>
    </div>
    <form method="POST" action="roles.php">
        <input type="hidden" name="action" value="create_role">
        <div class="dms-drawer-body">
            <div class="mb-3">
                <label class="form-label fw-semibold">Role Name <span class="text-danger">*</span></label>
                <input type="text" name="role_name" id="newRoleName" class="form-control" placeholder="e.g. Cashier Mobile, Field Supervisor, Billing Clerk" required>
            </div>
            <div class="mb-3">
                <label class="form-label fw-semibold">Role Code</label>
                <input type="text" name="role_code" id="newRoleCode" class="form-control" placeholder="auto_generated_code">
                <small class="text-muted">Lowercase letters, digits, underscores only.</small>
            </div>
            <div class="mb-3">
                <label class="form-label fw-semibold">Allowed Interface / Channel <span class="text-danger">*</span></label>
                <select name="access_scope" class="form-select">
                    <option value="both">ERP Desktop + Mobile App</option>
                    <option value="erp">ERP Desktop Only (Block Mobile App)</option>
                    <option value="mobile">Mobile App Only (Strictly Field Staff)</option>
                </select>
            </div>
            <div class="mb-3">
                <label class="form-label fw-semibold">Copy Starter Permissions From (Optional)</label>
                <select name="clone_role_id" class="form-select">
                    <option value="0">-- Start Empty (Blank Role) --</option>
                    <?php foreach ($roles as $r): ?>
                        <?php if ($r['role_code'] === 'admin') continue; ?>
                        <option value="<?= $r['id'] ?>"><?= htmlspecialchars($r['role_name']) ?> (<?= (int)$r['perm_count'] ?> perms)</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="mb-3">
                <label class="form-label fw-semibold">Description</label>
                <textarea name="description" class="form-control" rows="2" placeholder="Responsibilities for this role..."></textarea>
            </div>
        </div>
        <div class="dms-drawer-footer">
            <button type="button" class="btn btn-secondary me-2" onclick="closeDrawer()">Cancel</button>
            <button type="submit" class="btn btn-navy"><i class="bi bi-check-circle me-1"></i> Create Role</button>
        </div>
    </form>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const newRoleName = document.getElementById('newRoleName');
    const newRoleCode = document.getElementById('newRoleCode');
    let codeManuallyEdited = false;

    if (newRoleCode) {
        newRoleCode.addEventListener('input', () => { codeManuallyEdited = newRoleCode.value.trim().length > 0; });
    }
    if (newRoleName && newRoleCode) {
        newRoleName.addEventListener('input', () => {
            if (!codeManuallyEdited) {
                newRoleCode.value = newRoleName.value.toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '');
            }
        });
    }

    function refreshGroupCounts() {
        const allBoxes = document.querySelectorAll('.perm-checkbox');
        let totalChecked = 0;
        const groupTotals = {};
        const groupChecked = {};

        allBoxes.forEach(cb => {
            const grp = cb.dataset.group;
            groupTotals[grp] = (groupTotals[grp] || 0) + 1;
            if (cb.checked) {
                totalChecked++;
                groupChecked[grp] = (groupChecked[grp] || 0) + 1;
            }
            const tile = cb.closest('.perm-tile');
            if (tile) {
                tile.classList.toggle('bg-primary-subtle', cb.checked);
                tile.classList.toggle('border-primary-subtle', cb.checked);
                tile.classList.toggle('bg-light', !cb.checked);
            }
        });

        const totalBadge = document.getElementById('totalSelectedBadge');
        if (totalBadge) {
            totalBadge.textContent = `${totalChecked} / ${allBoxes.length} Selected`;
        }

        document.querySelectorAll('.group-toggle').forEach(gt => {
            const grp = gt.dataset.group;
            const tot = groupTotals[grp] || 0;
            const chk = groupChecked[grp] || 0;
            gt.checked = (tot > 0 && chk === tot);
            gt.indeterminate = (chk > 0 && chk < tot);
            const card = gt.closest('.card');
            const badge = card ? card.querySelector('.group-count-badge') : null;
            if (badge) badge.textContent = `${chk}/${tot}`;
        });
    }

    document.querySelectorAll('.perm-checkbox').forEach(cb => {
        cb.addEventListener('change', refreshGroupCounts);
    });

    document.querySelectorAll('.group-toggle').forEach(gt => {
        gt.addEventListener('change', function() {
            const grp = this.dataset.group;
            document.querySelectorAll(`.perm-checkbox[data-group="${grp}"]`).forEach(cb => {
                if (!cb.disabled) cb.checked = this.checked;
            });
            refreshGroupCounts();
        });
    });

    window.applyMatrixPreset = function(mode) {
        document.querySelectorAll('.perm-checkbox').forEach(cb => {
            if (cb.disabled) return;
            if (mode === 'all') {
                cb.checked = true;
            } else if (mode === 'none') {
                cb.checked = false;
            } else if (mode === 'view') {
                const code = cb.dataset.code || '';
                cb.checked = /(_view|_print|_statement|_ledger|_aging|reports_|mobile_app_access|mobile_home_kpis)$/.test(code);
            }
        });
        refreshGroupCounts();
    };

    const searchInput = document.getElementById('permSearchInput');
    let activeChannel = 'all';

    function applyFilter() {
        const q = (searchInput ? searchInput.value : '').trim().toLowerCase();
        document.querySelectorAll('.perm-group-col').forEach(col => {
            const ch = col.dataset.channel;
            const channelOk = (activeChannel === 'all' || ch === activeChannel);
            if (!channelOk) {
                col.style.display = 'none';
                return;
            }
            let anyItemVisible = false;
            col.querySelectorAll('.perm-item-wrap').forEach(item => {
                const match = !q || (item.dataset.search || '').includes(q);
                item.style.display = match ? '' : 'none';
                if (match) anyItemVisible = true;
            });
            col.style.display = anyItemVisible ? '' : 'none';
        });
    }

    if (searchInput) searchInput.addEventListener('input', applyFilter);
    document.querySelectorAll('.filter-channel-btn').forEach(btn => {
        btn.addEventListener('click', function() {
            document.querySelectorAll('.filter-channel-btn').forEach(b => b.classList.remove('active'));
            this.classList.add('active');
            activeChannel = this.dataset.channel;
            applyFilter();
        });
    });

    refreshGroupCounts();
});
</script>

<?php require_once INCLUDES_PATH . '/footer.php'; ?>
