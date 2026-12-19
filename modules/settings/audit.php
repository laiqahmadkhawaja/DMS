<?php
/**
 * DMS - Distribution Management System
 * System Audit Trail & Full Activity Explorer (Transactions, Page Views, Prints & UI Clicks)
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';

require_login();
require_permission('audit_view');

// Filters
$today = date('Y-m-d');
$firstOfMonth = date('Y-m-01');

$fromDate = clean_input($_GET['from_date'] ?? $firstOfMonth);
$toDate   = clean_input($_GET['to_date'] ?? $today);
$category = clean_input($_GET['category'] ?? 'all');
$module   = clean_input($_GET['module'] ?? '');
$action   = clean_input($_GET['action'] ?? '');
$userId   = !empty($_GET['user_id']) ? (int)$_GET['user_id'] : 0;
$keyword  = clean_input($_GET['search'] ?? '');

$where = ["al.created_at >= ?", "al.created_at <= ?"];
$params = [$fromDate . ' 00:00:00', $toDate . ' 23:59:59'];

if ($category === 'clicks') {
    $where[] = "al.action IN ('ui_click', 'ui_change')";
} elseif ($category === 'views') {
    $where[] = "(al.action = 'page_view' OR al.action LIKE 'print_%' OR al.action LIKE 'export_%' OR al.action LIKE 'api_%' OR al.action LIKE 'ajax_%')";
} elseif ($category === 'auth') {
    $where[] = "(al.module = 'auth' OR al.action LIKE 'login%' OR al.action = 'logout')";
} elseif ($category === 'ai') {
    $where[] = "(al.module = 'ai_assistant' OR al.action LIKE 'ai_%')";
} elseif ($category === 'mutations') {
    $where[] = "al.action NOT IN ('ui_click', 'ui_change', 'page_view', 'ai_query', 'ai_query_error', 'ai_test_connection') AND al.action NOT LIKE 'api_%' AND al.action NOT LIKE 'ajax_%' AND al.module != 'auth'";
}

if (!empty($module)) {
    $where[] = "al.module = ?";
    $params[] = $module;
}

if (!empty($action)) {
    $where[] = "al.action = ?";
    $params[] = $action;
}

if ($userId > 0) {
    $where[] = "al.user_id = ?";
    $params[] = $userId;
}

if (!empty($keyword)) {
    $where[] = "(al.details LIKE ? OR al.record_id LIKE ? OR u.full_name LIKE ? OR u.username LIKE ? OR al.module LIKE ? OR al.action LIKE ?)";
    $term = "%{$keyword}%";
    array_push($params, $term, $term, $term, $term, $term, $term);
}

$whereClause = implode(" AND ", $where);

// CSV Export
if (($_GET['export'] ?? '') === 'csv') {
    $csvRows = db_fetch_all("
        SELECT
            al.id, al.created_at, u.full_name, u.username,
            al.action, al.module, al.record_id, al.details, al.ip_address
        FROM audit_logs al
        LEFT JOIN users u ON al.user_id = u.id
        WHERE {$whereClause}
        ORDER BY al.id DESC
        LIMIT 10000
    ", $params);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="audit_trail_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['ID', 'Date & Time', 'User', 'Username', 'Action', 'Module', 'Record Ref', 'Details', 'IP Address']);
    foreach ($csvRows as $r) {
        fputcsv($out, [
            $r['id'],
            $r['created_at'],
            $r['full_name'] ?: 'System',
            $r['username'] ?: 'system',
            $r['action'],
            $r['module'],
            $r['record_id'],
            $r['details'],
            $r['ip_address']
        ]);
    }
    fclose($out);
    exit;
}

$pageTitle = 'System Audit Trail';
$activeMenu = 'audit';
$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => APP_URL . '/dashboard.php'],
    ['label' => 'Settings & Control', 'url' => 'index.php'],
    ['label' => 'Audit Trail', 'url' => '']
];

// Pagination
$perPage = 50;
$page = max(1, (int)($_GET['page'] ?? 1));
$offset = ($page - 1) * $perPage;

$totalCount = (int)db_fetch_val("
    SELECT COUNT(al.id)
    FROM audit_logs al
    LEFT JOIN users u ON al.user_id = u.id
    WHERE {$whereClause}
", $params);

$totalPages = max(1, (int)ceil($totalCount / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
    $offset = ($page - 1) * $perPage;
}

$logs = db_fetch_all("
    SELECT 
        al.id,
        al.user_id,
        al.action,
        al.module,
        al.record_id,
        al.details,
        al.ip_address,
        al.created_at,
        u.username,
        u.full_name
    FROM audit_logs al
    LEFT JOIN users u ON al.user_id = u.id
    WHERE {$whereClause}
    ORDER BY al.id DESC
    LIMIT {$perPage} OFFSET {$offset}
", $params);

// Filter dropdown lists
$availableModules = db_fetch_all("SELECT DISTINCT module FROM audit_logs WHERE module IS NOT NULL AND module != '' ORDER BY module ASC");
$availableActions = db_fetch_all("SELECT DISTINCT action FROM audit_logs WHERE action IS NOT NULL AND action != '' ORDER BY action ASC");
$allUsers = db_fetch_all("SELECT id, username, full_name FROM users WHERE is_deleted = 0 ORDER BY full_name ASC");

require_once INCLUDES_PATH . '/header.php';
require_once INCLUDES_PATH . '/sidebar.php';
require_once INCLUDES_PATH . '/topbar.php';
?>

<div class="content-wrapper">
    <div class="container-fluid">
        <!-- Page Header -->
        <div class="d-flex justify-content-between align-items-center mb-3">
            <div>
                <h4 class="mb-1 text-navy fw-bold">
                    <i class="bi bi-clock-history me-2"></i>System Audit Trail
                </h4>
                <p class="text-muted small mb-0">Full chronological record of every UI click, page/print access, login, inventory movement, and financial transaction</p>
            </div>
            <div class="d-flex gap-2">
                <a href="?<?= http_build_query(array_merge($_GET, ['export' => 'csv'])) ?>" class="btn btn-sm btn-outline-success">
                    <i class="bi bi-file-earmark-spreadsheet me-1"></i> Export CSV
                </a>
                <a href="<?= APP_URL ?>/modules/settings/index.php" class="btn btn-sm btn-outline-secondary">
                    <i class="bi bi-gear me-1"></i> System Settings
                </a>
            </div>
        </div>

        <!-- Filter Card -->
        <div class="card border-0 shadow-sm mb-3">
            <div class="card-body py-2 px-3">
                <form method="GET" action="audit.php" class="row g-2 align-items-end">
                    <div class="col-md-2">
                        <label class="form-label small fw-semibold mb-1">From Date</label>
                        <input type="date" name="from_date" class="form-control form-control-sm" value="<?= htmlspecialchars($fromDate) ?>">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-semibold mb-1">To Date</label>
                        <input type="date" name="to_date" class="form-control form-control-sm" value="<?= htmlspecialchars($toDate) ?>">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-semibold mb-1">Activity Category</label>
                        <select name="category" class="form-select form-select-sm" onchange="this.form.submit()">
                            <option value="all" <?= $category === 'all' ? 'selected' : '' ?>>All Activity (Everything)</option>
                            <option value="mutations" <?= $category === 'mutations' ? 'selected' : '' ?>>Transactions &amp; Edits Only</option>
                            <option value="ai" <?= $category === 'ai' ? 'selected' : '' ?>>DMS Personalized AI Activity</option>
                            <option value="clicks" <?= $category === 'clicks' ? 'selected' : '' ?>>UI Clicks &amp; Filter Changes</option>
                            <option value="views" <?= $category === 'views' ? 'selected' : '' ?>>Page Views, Prints &amp; API</option>
                            <option value="auth" <?= $category === 'auth' ? 'selected' : '' ?>>Logins &amp; Security</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-semibold mb-1">User</label>
                        <select name="user_id" class="form-select form-select-sm" onchange="this.form.submit()">
                            <option value="0">-- All Users --</option>
                            <?php foreach ($allUsers as $uRow): ?>
                                <option value="<?= (int)$uRow['id'] ?>" <?= $userId === (int)$uRow['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars(($uRow['full_name'] ?: $uRow['username']) . ' (@' . $uRow['username'] . ')') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-semibold mb-1">Module</label>
                        <select name="module" class="form-select form-select-sm">
                            <option value="">-- All Modules --</option>
                            <?php foreach ($availableModules as $m): ?>
                                <option value="<?= htmlspecialchars($m['module']) ?>" <?= $module === $m['module'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars(ucwords(str_replace('_', ' ', $m['module']))) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-semibold mb-1">Specific Action</label>
                        <select name="action" class="form-select form-select-sm">
                            <option value="">-- All Actions --</option>
                            <?php foreach ($availableActions as $a): ?>
                                <option value="<?= htmlspecialchars($a['action']) ?>" <?= $action === $a['action'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars(strtoupper($a['action'])) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-5">
                        <input type="text" name="search" class="form-control form-control-sm" placeholder="Search button clicked, URL, Record #, User, or Details..." value="<?= htmlspecialchars($keyword) ?>">
                    </div>
                    <div class="col-md-5 d-flex gap-1 align-items-center flex-wrap">
                        <?php
                        $yesterday = date('Y-m-d', strtotime('-1 day'));
                        $last7 = date('Y-m-d', strtotime('-6 days'));
                        ?>
                        <a href="?<?= http_build_query(array_merge($_GET, ['from_date' => $today, 'to_date' => $today, 'page' => 1])) ?>" class="btn btn-xs btn-outline-primary py-1 px-2 <?= ($fromDate === $today && $toDate === $today) ? 'active' : '' ?>">Today</a>
                        <a href="?<?= http_build_query(array_merge($_GET, ['from_date' => $yesterday, 'to_date' => $yesterday, 'page' => 1])) ?>" class="btn btn-xs btn-outline-secondary py-1 px-2">Yesterday</a>
                        <a href="?<?= http_build_query(array_merge($_GET, ['from_date' => $last7, 'to_date' => $today, 'page' => 1])) ?>" class="btn btn-xs btn-outline-secondary py-1 px-2">Last 7 Days</a>
                        <a href="?<?= http_build_query(array_merge($_GET, ['from_date' => $firstOfMonth, 'to_date' => $today, 'page' => 1])) ?>" class="btn btn-xs btn-outline-secondary py-1 px-2">This Month</a>
                    </div>
                    <div class="col-md-2 d-flex gap-1 justify-content-end">
                        <button type="submit" class="btn btn-sm btn-navy flex-grow-1" title="Apply Filters">
                            <i class="bi bi-funnel me-1"></i> Filter
                        </button>
                        <a href="audit.php" class="btn btn-sm btn-outline-secondary" title="Reset Filters">
                            <i class="bi bi-arrow-counterclockwise"></i>
                        </a>
                    </div>
                </form>
            </div>
        </div>

        <!-- Audit Records Table -->
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white py-2 px-3 border-bottom d-flex justify-content-between align-items-center">
                <span class="fw-bold text-navy">
                    <i class="bi bi-list-check me-1"></i> Audit Activity Logs (Total: <?= number_format($totalCount) ?> records)
                </span>
                <span class="badge bg-light text-dark border">Page <?= $page ?> of <?= $totalPages ?></span>
            </div>
            <div class="table-responsive">
                <table class="table table-hover table-striped align-middle mb-0" style="font-size: 12.5px;">
                    <thead class="table-light">
                        <tr>
                            <th style="width: 13%;">Date & Time</th>
                            <th style="width: 13%;">User</th>
                            <th style="width: 11%;">Action</th>
                            <th style="width: 11%;">Module</th>
                            <th style="width: 9%;">Record Ref</th>
                            <th style="width: 33%;">Activity Details</th>
                            <th style="width: 10%;">IP Address</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($logs)): ?>
                            <tr>
                                <td colspan="7" class="text-center py-4 text-muted">
                                    <i class="bi bi-info-circle me-1"></i> No audit log records found for the selected criteria.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($logs as $log): 
                                $actLower = strtolower((string)$log['action']);
                                $actionBadge = 'bg-secondary';
                                if ($actLower === 'ui_click' || $actLower === 'ui_change') {
                                    $actionBadge = 'bg-light text-dark border border-secondary-subtle';
                                } elseif ($actLower === 'page_view' || str_starts_with($actLower, 'api_') || str_starts_with($actLower, 'ajax_')) {
                                    $actionBadge = 'bg-light text-secondary border';
                                } elseif (str_starts_with($actLower, 'ai_')) {
                                    if (str_contains($actLower, 'error') || str_contains($actLower, 'delete')) {
                                        $actionBadge = 'bg-danger';
                                    } elseif (str_contains($actLower, 'confirm')) {
                                        $actionBadge = 'bg-success';
                                    } elseif (str_contains($actLower, 'discard')) {
                                        $actionBadge = 'bg-warning text-dark';
                                    } else {
                                        $actionBadge = 'bg-primary-subtle text-primary border border-primary-subtle';
                                    }
                                } elseif (str_starts_with($actLower, 'print_') || str_starts_with($actLower, 'export_')) {
                                    $actionBadge = 'bg-primary-subtle text-primary border border-primary-subtle';
                                } elseif (str_contains($actLower, 'create') || str_contains($actLower, 'insert') || str_contains($actLower, 'confirm') || str_contains($actLower, 'finalize')) {
                                    $actionBadge = 'bg-success';
                                } elseif (str_contains($actLower, 'update') || str_contains($actLower, 'edit') || str_contains($actLower, 'submit_') || str_contains($actLower, 'post_')) {
                                    $actionBadge = 'bg-info text-dark';
                                } elseif (str_contains($actLower, 'delete') || str_contains($actLower, 'cancel') || str_contains($actLower, 'failed')) {
                                    $actionBadge = 'bg-danger';
                                } elseif (str_contains($actLower, 'login') || $actLower === 'logout') {
                                    $actionBadge = 'bg-primary';
                                } elseif (str_contains($actLower, 'issue') || str_contains($actLower, 'dispatch') || str_contains($actLower, 'reconcile') || str_contains($actLower, 'recovery')) {
                                    $actionBadge = 'bg-warning text-dark';
                                }
                            ?>
                                <tr>
                                    <td class="text-nowrap fw-semibold text-secondary">
                                        <?= date('d-m-Y H:i:s', strtotime($log['created_at'])) ?>
                                    </td>
                                    <td>
                                        <div class="fw-bold text-navy"><?= htmlspecialchars($log['full_name'] ?: ($log['username'] ?: 'System')) ?></div>
                                        <small class="text-muted">@<?= htmlspecialchars($log['username'] ?: 'system') ?></small>
                                    </td>
                                    <td>
                                        <span class="badge <?= $actionBadge ?> text-uppercase px-2 py-1" style="font-size: 10px;">
                                            <?= htmlspecialchars($log['action']) ?>
                                        </span>
                                    </td>
                                    <td class="fw-semibold text-dark text-capitalize">
                                        <?= htmlspecialchars(str_replace('_', ' ', $log['module'] ?: 'System')) ?>
                                    </td>
                                    <td class="fw-mono">
                                        <?= htmlspecialchars($log['record_id'] ?: '-') ?>
                                    </td>
                                    <td class="text-wrap" style="word-break: break-word;">
                                        <?= htmlspecialchars($log['details']) ?>
                                    </td>
                                    <td class="text-muted small">
                                        <?= htmlspecialchars($log['ip_address'] ?: '127.0.0.1') ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- Pagination -->
            <?php if ($totalPages > 1): ?>
                <div class="card-footer bg-white border-top py-3 d-flex justify-content-between align-items-center">
                    <span class="small text-muted">Showing <?= min($offset + 1, $totalCount) ?> to <?= min($offset + $perPage, $totalCount) ?> of <?= $totalCount ?></span>
                    <nav>
                        <ul class="pagination pagination-sm mb-0">
                            <?php if ($page > 1): ?>
                                <li class="page-item">
                                    <a class="page-link" href="?<?= http_build_query(array_merge($_GET, ['page' => $page - 1])) ?>">Previous</a>
                                </li>
                            <?php endif; ?>

                            <?php 
                            $startP = max(1, $page - 2);
                            $endP   = min($totalPages, $page + 2);
                            for ($i = $startP; $i <= $endP; $i++): 
                            ?>
                                <li class="page-item <?= $i === $page ? 'active' : '' ?>">
                                    <a class="page-link" href="?<?= http_build_query(array_merge($_GET, ['page' => $i])) ?>"><?= $i ?></a>
                                </li>
                            <?php endfor; ?>

                            <?php if ($page < $totalPages): ?>
                                <li class="page-item">
                                    <a class="page-link" href="?<?= http_build_query(array_merge($_GET, ['page' => $page + 1])) ?>">Next</a>
                                </li>
                            <?php endif; ?>
                        </ul>
                    </nav>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php
require_once INCLUDES_PATH . '/footer.php';
?>
