<?php
/**
 * DMS - Distribution Management System
 * Per-User Granular Permission Overrides (Allow / Deny on top of Assigned Roles)
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';

require_login();
require_permission('users_manage');

ensure_granular_rbac_schema();

$targetUserId = (int)($_GET['id'] ?? $_POST['user_id'] ?? 0);
$targetUser = db_fetch_one("SELECT id, username, full_name, status FROM users WHERE id = ? AND is_deleted = 0", [$targetUserId]);

if (!$targetUser) {
    set_flash('danger', 'User account not found.');
    redirect(APP_URL . '/modules/users/index.php');
}

$pageTitle = 'User Access Overrides - ' . $targetUser['username'];
$activeMenu = 'users';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = clean_input($_POST['action'] ?? '');

    if ($action === 'clear_overrides') {
        db()->prepare("DELETE FROM user_permissions WHERE user_id = ?")->execute([$targetUserId]);
        if (function_exists('log_audit')) {
            log_audit('clear_user_overrides', 'users', (string)$targetUserId, "Reset all permission overrides to role defaults for '{$targetUser['username']}'");
        }
        sync_current_user_rbac(true);
        set_flash('success', "All custom overrides cleared for <strong>" . e($targetUser['full_name']) . "</strong>. User now strictly inherits role permissions.");
        redirect(APP_URL . '/modules/users/user_permissions.php?id=' . $targetUserId);
    } elseif ($action === 'save_overrides') {
        $posted = $_POST['ov'] ?? [];
        try {
            db()->beginTransaction();
            db()->prepare("DELETE FROM user_permissions WHERE user_id = ?")->execute([$targetUserId]);

            $validIds = array_flip(array_column(db_fetch_all("SELECT id FROM permissions"), 'id'));
            $ins = db()->prepare("INSERT INTO user_permissions (user_id, permission_id, effect, created_at) VALUES (?, ?, ?, NOW())");
            $allowCount = 0;
            $denyCount = 0;

            foreach ($posted as $permIdRaw => $effect) {
                $pid = (int)$permIdRaw;
                if (!isset($validIds[$pid])) continue;
                if ($effect === 'allow') {
                    $ins->execute([$targetUserId, $pid, 'allow']);
                    $allowCount++;
                } elseif ($effect === 'deny') {
                    $ins->execute([$targetUserId, $pid, 'deny']);
                    $denyCount++;
                }
            }

            if (function_exists('log_audit')) {
                log_audit('save_user_overrides', 'users', (string)$targetUserId, "Saved permission overrides for '{$targetUser['username']}' (+{$allowCount} allow, -{$denyCount} deny)");
            }
            db()->commit();
            sync_current_user_rbac(true);
            set_flash('success', "Saved custom overrides for <strong>" . e($targetUser['full_name']) . "</strong> (+{$allowCount} Force Allow, -{$denyCount} Force Deny).");
            redirect(APP_URL . '/modules/users/user_permissions.php?id=' . $targetUserId);
        } catch (Exception $e) {
            if (db()->inTransaction()) db()->rollBack();
            set_flash('danger', 'Failed to save user overrides: ' . $e->getMessage());
        }
    }
}

$userRoles = db_fetch_all("
    SELECT r.id, r.role_name, r.role_code, COALESCE(r.access_scope, 'both') AS access_scope
    FROM roles r
    JOIN user_roles ur ON ur.role_id = r.id
    WHERE ur.user_id = ?
", [$targetUserId]);

$isTargetAdmin = in_array('admin', array_column($userRoles, 'role_code'), true);

$rolePermIds = [];
if (!$isTargetAdmin) {
    $rpRows = db_fetch_all("
        SELECT DISTINCT rp.permission_id
        FROM role_permissions rp
        JOIN user_roles ur ON ur.role_id = rp.role_id
        WHERE ur.user_id = ?
    ", [$targetUserId]);
    $rolePermIds = array_flip(array_column($rpRows, 'permission_id'));
}

$overrideMap = [];
foreach (db_fetch_all("SELECT permission_id, effect FROM user_permissions WHERE user_id = ?", [$targetUserId]) as $ov) {
    $overrideMap[(int)$ov['permission_id']] = $ov['effect'];
}

$allPermissions = db_fetch_all("SELECT id, module, permission_code, permission_name, description FROM permissions ORDER BY module ASC, id ASC");
$uiGroups = get_permission_ui_groups();
$grouped = [];
foreach ($uiGroups as $k => $m) $grouped[$k] = [];
foreach ($allPermissions as $p) {
    $m = $p['module'] ?: 'general';
    if (!isset($grouped[$m])) {
        $grouped[$m] = [];
        $uiGroups[$m] = ['label' => ucwords(str_replace('_', ' ', $m)), 'icon' => 'bi-grid', 'color' => 'secondary'];
    }
    $grouped[$m][] = $p;
}

require_once INCLUDES_PATH . '/header.php';
require_once INCLUDES_PATH . '/sidebar.php';
require_once INCLUDES_PATH . '/topbar.php';
?>

<div class="content-wrapper">
    <div class="container-fluid py-3">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <div>
                <h4 class="mb-1 text-navy fw-bold">
                    <i class="bi bi-sliders me-2"></i>User Permission Overrides: <?= htmlspecialchars($targetUser['full_name']) ?>
                </h4>
                <div class="small text-muted">
                    Username: <code><?= htmlspecialchars($targetUser['username']) ?></code> &middot; Roles:
                    <?php if (empty($userRoles)): ?>
                        <span class="badge bg-secondary">None</span>
                    <?php else: ?>
                        <?php foreach ($userRoles as $ur): ?>
                            <span class="badge bg-navy"><?= htmlspecialchars($ur['role_name']) ?></span>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
            <div class="d-flex gap-2">
                <a href="index.php" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i> Back to Users</a>
                <form method="POST" action="user_permissions.php?id=<?= $targetUserId ?>" class="d-inline" onsubmit="return confirm('Reset all overrides back to role defaults?');">
                    <input type="hidden" name="action" value="clear_overrides">
                    <input type="hidden" name="user_id" value="<?= $targetUserId ?>">
                    <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-arrow-counterclockwise me-1"></i> Reset Overrides</button>
                </form>
            </div>
        </div>

        <?php if ($isTargetAdmin): ?>
            <div class="alert alert-info border-0 shadow-sm small">
                <i class="bi bi-shield-fill-check me-2"></i>
                This user holds the <strong>Administrator</strong> role and always has full system access.
            </div>
        <?php endif; ?>

        <form method="POST" action="user_permissions.php?id=<?= $targetUserId ?>">
            <input type="hidden" name="action" value="save_overrides">
            <input type="hidden" name="user_id" value="<?= $targetUserId ?>">

            <div class="card border-0 shadow-sm mb-3">
                <div class="card-body p-2 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div class="input-group input-group-sm" style="max-width: 340px;">
                        <span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
                        <input type="text" id="ovSearch" class="form-control" placeholder="Search page or feature permission...">
                    </div>
                    <?php if (!$isTargetAdmin): ?>
                        <button type="submit" class="btn btn-sm btn-success fw-bold px-3">
                            <i class="bi bi-check2-circle me-1"></i> Save User Overrides
                        </button>
                    <?php endif; ?>
                </div>
            </div>

            <div class="row g-3">
                <?php foreach ($grouped as $modKey => $perms): ?>
                    <?php if (empty($perms)) continue; ?>
                    <?php $meta = $uiGroups[$modKey]; ?>
                    <div class="col-md-6 ov-group">
                        <div class="card border-0 shadow-sm h-100">
                            <div class="card-header bg-white py-2 px-3 border-bottom fw-bold text-navy">
                                <i class="bi <?= htmlspecialchars($meta['icon']) ?> text-<?= htmlspecialchars($meta['color']) ?> me-1"></i>
                                <?= htmlspecialchars($meta['label']) ?>
                            </div>
                            <div class="card-body p-2">
                                <?php foreach ($perms as $p): ?>
                                    <?php
                                    $pid = (int)$p['id'];
                                    $roleGrants = $isTargetAdmin || isset($rolePermIds[$pid]);
                                    $ov = $overrideMap[$pid] ?? 'inherit';
                                    $searchStr = strtolower($p['permission_name'] . ' ' . $p['permission_code'] . ' ' . $meta['label']);
                                    ?>
                                    <div class="d-flex justify-content-between align-items-center gap-2 p-2 border-bottom ov-row" data-search="<?= htmlspecialchars($searchStr) ?>">
                                        <div class="overflow-hidden">
                                            <div class="fw-semibold small text-truncate"><?= htmlspecialchars($p['permission_name']) ?></div>
                                            <div class="small text-muted" style="font-size: 11px;">
                                                Role Default:
                                                <?php if ($roleGrants): ?>
                                                    <span class="text-success fw-semibold">Granted</span>
                                                <?php else: ?>
                                                    <span class="text-secondary">Denied</span>
                                                <?php endif; ?>
                                                &middot; <code><?= htmlspecialchars($p['permission_code']) ?></code>
                                            </div>
                                        </div>
                                        <div class="btn-group btn-group-sm flex-shrink-0" role="group">
                                            <input type="radio" class="btn-check" name="ov[<?= $pid ?>]" id="ov_inh_<?= $pid ?>" value="inherit" <?= $ov === 'inherit' ? 'checked' : '' ?> <?= $isTargetAdmin ? 'disabled' : '' ?>>
                                            <label class="btn btn-outline-secondary py-0 px-2" for="ov_inh_<?= $pid ?>">Inherit</label>

                                            <input type="radio" class="btn-check" name="ov[<?= $pid ?>]" id="ov_alw_<?= $pid ?>" value="allow" <?= $ov === 'allow' ? 'checked' : '' ?> <?= $isTargetAdmin ? 'disabled' : '' ?>>
                                            <label class="btn btn-outline-success py-0 px-2" for="ov_alw_<?= $pid ?>">Allow</label>

                                            <input type="radio" class="btn-check" name="ov[<?= $pid ?>]" id="ov_dny_<?= $pid ?>" value="deny" <?= $ov === 'deny' ? 'checked' : '' ?> <?= $isTargetAdmin ? 'disabled' : '' ?>>
                                            <label class="btn btn-outline-danger py-0 px-2" for="ov_dny_<?= $pid ?>">Deny</label>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <?php if (!$isTargetAdmin): ?>
                <div class="mt-3 text-end">
                    <button type="submit" class="btn btn-success fw-bold px-4">
                        <i class="bi bi-check2-circle me-1"></i> Save User Overrides
                    </button>
                </div>
            <?php endif; ?>
        </form>
    </div>
</div>

<script>
document.getElementById('ovSearch')?.addEventListener('input', function() {
    const q = this.value.trim().toLowerCase();
    document.querySelectorAll('.ov-group').forEach(grp => {
        let anyVisible = false;
        grp.querySelectorAll('.ov-row').forEach(row => {
            const ok = !q || (row.dataset.search || '').includes(q);
            row.style.display = ok ? 'flex' : 'none';
            if (ok) anyVisible = true;
        });
        grp.style.display = anyVisible ? '' : 'none';
    });
});
</script>

<?php require_once INCLUDES_PATH . '/footer.php'; ?>
