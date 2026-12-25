<?php
/**
 * DMS - Distribution Management System
 * Top Navigation Bar Layout
 */

if (!defined('DMS_RUNNING')) {
    exit('Direct access not permitted.');
}

// Ensure sidebar is rendered in Column 1 before opening Column 2 (.dms-main)
if (!defined('DMS_SIDEBAR_RENDERED')) {
    require_once __DIR__ . '/sidebar.php';
}

if (defined('DMS_TOPBAR_RENDERED')) {
    return;
}
define('DMS_TOPBAR_RENDERED', true);

$user = current_user();
?>
<div class="dms-main">
    <header class="dms-topbar">
        <div class="dms-topbar-left d-flex align-items-center">
            <button type="button" class="btn btn-sm btn-light border py-1 px-2 me-1 me-sm-2 dms-sidebar-toggle-btn shadow-none" id="dmsSidebarToggle" aria-label="Toggle Navigation Sidebar" title="Toggle Sidebar (Ctrl+B)">
                <i class="bi bi-list fs-5 lh-1"></i>
            </button>
            <span class="fw-semibold text-secondary d-none d-sm-inline">
                <i class="bi bi-calendar3 me-1"></i> <?= date('D, d M Y') ?>
            </span>
            <span class="badge bg-light text-dark border ms-1 ms-sm-2 d-none d-sm-inline-flex align-items-center">
                <i class="bi bi-geo-alt-fill text-danger me-1"></i> <?= e(get_setting('city', 'Gujranwala')) ?>
            </span>
        </div>
        
        <div class="dms-topbar-right d-flex align-items-center">
            <!-- Quick Actions (Gated by Granular Permissions) -->
            <?php if (has_permission('orders_create')): ?>
            <a href="<?= APP_URL ?>/modules/orders/create.php" class="btn btn-sm btn-outline-primary py-1 px-2" title="New Booking Order (F6)">
                <i class="bi bi-plus-circle me-md-1"></i><span class="d-none d-md-inline"> Order (F6)</span>
            </a>
            <?php endif; ?>
            <?php if (has_permission('invoices_create')): ?>
            <a href="<?= APP_URL ?>/modules/invoices/create.php" class="btn btn-sm btn-outline-success py-1 px-2" title="New Sales Invoice (F7)">
                <i class="bi bi-receipt me-md-1"></i><span class="d-none d-md-inline"> Bill (F7)</span>
            </a>
            <?php endif; ?>
            <?php if (has_permission('settlements_create')): ?>
            <a href="<?= APP_URL ?>/modules/settlements/create.php" class="btn btn-sm btn-outline-warning text-dark py-1 px-2" title="Daily Route Settlement (F8)">
                <i class="bi bi-cash-stack me-md-1"></i><span class="d-none d-md-inline"> Settlement (F8)</span>
            </a>
            <?php endif; ?>
            <?php if (can_access_mobile_app()): ?>
            <a href="<?= APP_URL ?>/modules/app/index.php" class="btn btn-sm btn-outline-info text-dark py-1 px-2" title="Open Mobile App">
                <i class="bi bi-phone me-md-1"></i><span class="d-none d-lg-inline"> App</span>
            </a>
            <?php endif; ?>

            <?php if (function_exists('is_pharma_feature_enabled') && is_pharma_feature_enabled() && has_permission('inventory_view')):
                $tbPharmaAlerts = pharma_get_expiry_alerts();
                $tbExpCnt = (int)($tbPharmaAlerts['counts']['expired_batches'] ?? 0);
                $tbTotCnt = (int)($tbPharmaAlerts['counts']['total_alert_batches'] ?? 0);
                if ($tbTotCnt > 0):
            ?>
            <a href="<?= APP_URL ?>/modules/inventory/batches.php?status=alerts" class="btn btn-sm <?= $tbExpCnt > 0 ? 'btn-danger' : 'btn-warning text-dark' ?> py-1 px-2" title="Medicine Expiry &amp; Batch Alerts">
                <i class="bi bi-capsule-pill me-1"></i>
                <span class="d-none d-lg-inline"><?= $tbExpCnt > 0 ? "Expired: {$tbExpCnt} | Alerts: {$tbTotCnt}" : "Expiry Alerts: {$tbTotCnt}" ?></span>
                <span class="d-lg-none"><?= $tbTotCnt ?></span>
            </a>
            <?php endif; endif; ?>

            <!-- Keyboard Help Button -->
            <button type="button" class="btn btn-sm btn-light border py-1 px-2 text-secondary d-none d-md-inline-block" onclick="openDrawer('drawer-shortcuts-help')" title="Keyboard Shortcuts (F1)">
                <i class="bi bi-keyboard"></i> F1
            </button>

            <!-- User Menu -->
            <div class="d-flex align-items-center ms-2 ps-2 border-start">
                <div class="text-end me-2 d-none d-md-block">
                    <div class="fw-semibold small leading-none"><?= e($user['full_name'] ?? 'User') ?></div>
                    <small class="text-muted" style="font-size:0.7rem;"><?= e(strtoupper(implode(', ', $user['roles'] ?? ['USER']))) ?></small>
                </div>
                <a href="<?= APP_URL ?>/logout.php" class="btn btn-sm btn-outline-danger py-1 px-2" title="Sign Out">
                    <i class="bi bi-box-arrow-right"></i>
                </a>
            </div>
        </div>
    </header>

    <!-- Main Dynamic Content Wrapper -->
    <main class="dms-content">
        <!-- Flash Notifications -->
        <?php foreach (get_flash_messages() as $msg): ?>
            <div class="alert alert-<?= e($msg['type']) ?> alert-dismissible fade show py-2 px-3 small mb-3" role="alert">
                <?= e($msg['message']) ?>
                <button type="button" class="btn-close py-2" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endforeach; ?>
