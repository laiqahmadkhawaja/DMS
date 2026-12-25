<?php
/**
 * DMS - Mobile App Module for Field Sales, Delivery & Warehouse
 * Modern Responsive Touch-Optimized Interface (English)
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';

require_login();

if (!can_access_mobile_app()) {
    if (can_access_erp()) {
        set_flash_message('danger', 'Access denied: Your role does not allow Mobile App access.');
        redirect(APP_URL . '/dashboard.php');
    }
    http_response_code(403);
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Access Denied — <?= e(CLIENT_NAME) ?></title>
        <link rel="stylesheet" href="<?= APP_URL ?>/assets/bootstrap/bootstrap.min.css">
    </head>
    <body class="bg-light d-flex align-items-center justify-content-center min-vh-100 p-3">
        <div class="card border-0 shadow-sm p-4 text-center" style="max-width: 420px;">
            <h5 class="text-danger fw-bold mb-2">Mobile App Access Denied</h5>
            <p class="text-muted small mb-3">Your account does not have permission to access the Field Sales &amp; Delivery Mobile App.</p>
            <a href="<?= APP_URL ?>/logout.php" class="btn btn-outline-danger btn-sm">Sign Out</a>
        </div>
    </body>
    </html>
    <?php
    exit;
}

$pageTitle = 'Field Sales & Delivery Mobile App';
$activeUser = current_user();

$mobIsBookerScoped      = is_booker_scoped_user();
$mobScopedBookerId      = get_scoped_booker_id();
$mobCanHomeKpis         = has_permission('mobile_home_kpis');
$mobCanOrderBook        = has_permission('mobile_order_book');
$mobCanPricingMode      = has_permission('mobile_order_pricing_mode');
$mobCanFreeLoose        = has_permission('mobile_order_free_loose');
$mobCanBookerAnalytics  = has_permission('mobile_booker_analytics');
$mobCanCustomerLedger   = has_any_permission(['mobile_customer_ledger', 'customers_statement']);
$mobCanDeliveryView     = has_permission('mobile_delivery_view');
$mobCanDeliveryUpdate   = has_permission('mobile_delivery_update');
$mobCanDeliveryHandover = has_permission('mobile_delivery_handover');
$mobCanRecoveryView     = has_any_permission(['mobile_recovery_view', 'mobile_recovery_collect']);
$mobCanRecoveryCollect  = has_permission('mobile_recovery_collect');
$mobCanReturnsView      = has_any_permission(['mobile_returns_view', 'mobile_returns_create']);
$mobCanReturnsCreate    = has_permission('mobile_returns_create');
$mobCanVerifyWh         = has_permission('mobile_verify_warehouse');
$mobCanVerifyCashier    = has_permission('mobile_verify_cashier');
$mobCanReportsView      = !$mobIsBookerScoped && has_permission('mobile_reports_view');
$mobCanReviewApprovals  = !$mobIsBookerScoped && has_any_permission(['mobile_verify_cashier', 'mobile_reports_view', 'settlements_create', 'payments_manage']);
$mobCanVerify           = $mobCanVerifyWh || $mobCanVerifyCashier || $mobCanReviewApprovals;
$mobCanSwitchStaff      = !$mobIsBookerScoped && (has_permission('mobile_switch_staff') || can_access_erp());

$mobilePermissionsPayload = [
    'home_kpis'         => $mobCanHomeKpis,
    'order_book'        => $mobCanOrderBook,
    'order_pricing'     => $mobCanPricingMode,
    'order_free_loose'  => $mobCanFreeLoose,
    'booker_analytics'  => $mobCanBookerAnalytics,
    'customer_ledger'   => $mobCanCustomerLedger,
    'delivery_view'     => $mobCanDeliveryView,
    'delivery_update'   => $mobCanDeliveryUpdate,
    'delivery_handover' => $mobCanDeliveryHandover,
    'recovery_view'     => $mobCanRecoveryView,
    'recovery_collect'  => $mobCanRecoveryCollect,
    'returns_view'      => $mobCanReturnsView,
    'returns_create'    => $mobCanReturnsCreate,
    'verify_warehouse'  => $mobCanVerifyWh,
    'verify_cashier'    => $mobCanVerifyCashier,
    'reports_view'      => $mobCanReportsView,
    'review_approvals'  => $mobCanReviewApprovals,
    'verify_any'        => $mobCanVerify,
    'switch_staff'      => $mobCanSwitchStaff,
    'is_booker_scoped'  => $mobIsBookerScoped,
    'scoped_booker_id'  => $mobScopedBookerId,
];
?>
<!DOCTYPE html>
<html lang="en" dir="ltr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover">
    <meta name="theme-color" content="#0d233a">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <title><?= e(CLIENT_NAME) ?> — Field Sales & Delivery App</title>

    <!-- Local Offline Assets -->
    <link rel="stylesheet" href="<?= APP_URL ?>/assets/bootstrap/bootstrap.min.css">
    <link rel="stylesheet" href="<?= APP_URL ?>/assets/icons/bootstrap-icons.css">

    <style>
        :root {
            --app-primary: #0d233a;
            --app-primary-dark: #071524;
            --app-secondary: #0d6efd;
            --app-accent: #f59e0b;
            --app-success: #10b981;
            --app-danger: #ef4444;
            --app-bg: #f8fafc;
            --app-card-bg: #ffffff;
            --app-text: #0f172a;
            --app-text-muted: #64748b;
            --app-border: #e2e8f0;
            --app-font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
        }

        * {
            box-sizing: border-box;
            -webkit-tap-highlight-color: transparent;
        }

        html, body {
            overflow-x: hidden;
            max-width: 100%;
        }

        body {
            margin: 0;
            padding: 0;
            background-color: var(--app-bg);
            color: var(--app-text);
            font-family: var(--app-font-family);
            font-size: 14px;
            padding-bottom: 92px; /* Space for bottom nav */
            user-select: none;
            -webkit-user-select: none;
        }

        body.has-cart-bar {
            padding-bottom: 140px;
        }

        .form-select {
            -webkit-appearance: none !important;
            -moz-appearance: none !important;
            appearance: none !important;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            max-width: 100%;
        }

        input, textarea, select, button {
            user-select: auto !important;
            -webkit-user-select: auto !important;
        }

        /* App Top Header */
        .app-topbar {
            position: sticky;
            top: 0;
            z-index: 1030;
            background: linear-gradient(135deg, var(--app-primary) 0%, #173b5c 100%);
            color: #ffffff;
            padding: 10px 14px;
            box-shadow: 0 4px 12px rgba(0,0,0,0.12);
        }

        .app-brand {
            font-size: 15px;
            font-weight: 700;
            letter-spacing: 0.3px;
        }

        .app-status-badge {
            font-size: 11px;
            padding: 3px 8px;
            border-radius: 20px;
            background: rgba(255,255,255,0.15);
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }

        /* Salesman Selector Bar */
        .salesman-bar {
            background: #ffffff;
            border-bottom: 1px solid var(--app-border);
            padding: 8px 14px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
        }

        .salesman-select {
            font-size: 13px;
            font-weight: 600;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            padding: 4px 10px;
            background-color: #f8fafc;
            max-width: 190px;
        }

        /* Tab Content Container */
        .app-content {
            padding: 12px;
            max-width: 600px;
            margin: 0 auto;
        }

        .tab-pane {
            display: none;
            animation: fadeIn 0.2s ease-in-out;
        }

        .tab-pane.active {
            display: block;
        }

        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(4px); }
            to { opacity: 1; transform: translateY(0); }
        }

        /* Cards */
        .app-card {
            background: var(--app-card-bg);
            border-radius: 14px;
            padding: 14px;
            margin-bottom: 12px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.06), 0 1px 2px rgba(0,0,0,0.04);
            border: 1px solid var(--app-border);
        }

        .app-stat-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px;
            margin-bottom: 12px;
        }

        .app-stat-grid.grid-single {
            grid-template-columns: 1fr;
        }

        .app-stat-grid > .app-stat-card.span-full {
            grid-column: 1 / -1;
        }

        .app-stat-card {
            background: #ffffff;
            border-radius: 12px;
            padding: 12px;
            border: 1px solid var(--app-border);
            display: flex;
            align-items: center;
            gap: 10px;
            min-width: 0;
        }

        .app-stat-icon {
            width: 40px;
            height: 40px;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 18px;
            flex-shrink: 0;
        }

        /* Quick Action Buttons */
        .action-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px;
            margin-bottom: 14px;
        }

        .action-grid.grid-single {
            grid-template-columns: 1fr;
        }

        .action-btn {
            background: #ffffff;
            border: 1px solid var(--app-border);
            border-radius: 14px;
            padding: 14px 10px;
            text-align: center;
            font-weight: 600;
            color: var(--app-text);
            cursor: pointer;
            transition: all 0.15s ease;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 6px;
            min-width: 0;
        }

        .action-btn.span-full {
            grid-column: 1 / -1;
            flex-direction: row;
            justify-content: flex-start;
            text-align: left;
            padding: 14px 16px;
            gap: 14px;
        }

        .action-icon {
            width: 48px;
            height: 48px;
            border-radius: 50%;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }

        .action-btn:active {
            transform: scale(0.97);
            background: #f1f5f9;
        }

        .action-btn i {
            font-size: 22px;
            line-height: 1;
        }

        /* Category pills slider */
        .category-scroll {
            display: flex;
            gap: 8px;
            overflow-x: auto;
            padding-bottom: 8px;
            scrollbar-width: none;
            -webkit-overflow-scrolling: touch;
        }

        .category-scroll::-webkit-scrollbar {
            display: none;
        }

        .cat-pill {
            padding: 6px 14px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 600;
            white-space: nowrap;
            background: #ffffff;
            border: 1px solid var(--app-border);
            color: var(--app-text);
            cursor: pointer;
        }

        .cat-pill.active {
            background: var(--app-primary);
            color: #ffffff;
            border-color: var(--app-primary);
        }

        /* Product Card */
        .prod-card {
            background: #ffffff;
            border-radius: 12px;
            padding: 12px;
            margin-bottom: 10px;
            border: 1px solid var(--app-border);
            display: flex;
            flex-direction: column;
            gap: 8px;
            overflow: hidden;
        }

        .prod-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
        }

        .prod-title {
            font-weight: 700;
            font-size: 14px;
            margin-bottom: 2px;
            color: #0f172a;
        }

        .prod-sub {
            font-size: 11px;
            color: var(--app-text-muted);
        }

        .prod-rates {
            display: flex;
            gap: 6px;
            font-size: 12px;
            flex-wrap: wrap;
        }

        .prod-rates-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(88px, 1fr));
            gap: 6px;
            margin: 2px 0 6px 0;
        }

        .prod-rate-box {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            padding: 5px 8px;
            display: flex;
            flex-direction: column;
            justify-content: center;
        }

        .prod-rate-box .rate-lbl {
            font-size: 10px;
            font-weight: 700;
            color: #64748b;
            text-transform: uppercase;
            letter-spacing: 0.3px;
            line-height: 1.1;
            margin-bottom: 2px;
        }

        .prod-rate-box .rate-val {
            font-size: 12px;
            font-weight: 700;
            line-height: 1.2;
        }

        .prod-rate-badge {
            background: #f1f5f9;
            padding: 3px 8px;
            border-radius: 6px;
            font-weight: 600;
        }

        /* Stepper Counter */
        .qty-row {
            display: grid;
            gap: 6px;
            background: #f8fafc;
            padding: 8px;
            border-radius: 8px;
            border: 1px solid #f1f5f9;
            width: 100%;
            max-width: 100%;
        }

        .qty-row > div {
            min-width: 0;
        }

        .stepper-box {
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: #ffffff;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            padding: 2px;
            gap: 2px;
            min-width: 0;
            width: 100%;
            overflow: hidden;
        }

        .stepper-btn {
            width: 26px;
            height: 30px;
            border: none;
            background: #e2e8f0;
            border-radius: 6px;
            font-size: 15px;
            font-weight: bold;
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            color: #1e293b;
            flex-shrink: 0;
            touch-action: manipulation;
        }

        .stepper-btn:active {
            background: #cbd5e1;
        }

        .stepper-val {
            flex: 1 1 0;
            min-width: 0;
            width: 100%;
            height: 30px;
            text-align: center;
            font-weight: 700;
            border: 1px solid transparent;
            border-radius: 6px;
            outline: none;
            font-size: 13px;
            background: #ffffff;
            color: #0f172a;
            padding: 0 2px;
            cursor: text;
            user-select: text !important;
            -webkit-user-select: text !important;
            touch-action: manipulation;
            -moz-appearance: textfield;
        }

        .stepper-val::-webkit-outer-spin-button,
        .stepper-val::-webkit-inner-spin-button {
            -webkit-appearance: none;
            margin: 0;
        }

        .stepper-val:focus {
            border-color: var(--app-secondary);
            background: #eff6ff;
            box-shadow: 0 0 0 2px rgba(13, 110, 253, 0.2);
        }

        /* Floating Bottom Cart Bar */
        .cart-sticky-bar {
            position: fixed;
            bottom: 72px;
            left: 0;
            right: 0;
            max-width: 580px;
            margin: 0 auto;
            padding: 0 12px;
            z-index: 1020;
            display: none;
        }

        .cart-bar-inner {
            background: linear-gradient(135deg, #10b981 0%, #059669 100%);
            color: #ffffff;
            border-radius: 14px;
            padding: 10px 16px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            box-shadow: 0 6px 16px rgba(16, 185, 129, 0.35);
            cursor: pointer;
        }

        /* Bottom Navigation Bar */
        .app-bottom-nav {
            position: fixed;
            bottom: 0;
            left: 0;
            right: 0;
            height: 64px;
            background: #ffffff;
            border-top: 1px solid var(--app-border);
            display: flex;
            align-items: center;
            justify-content: space-around;
            z-index: 1040;
            box-shadow: 0 -2px 10px rgba(0,0,0,0.04);
            max-width: 600px;
            margin: 0 auto;
            overflow-x: auto;
            scrollbar-width: none;
        }
        .app-bottom-nav::-webkit-scrollbar { display: none; }

        .nav-item-btn {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            color: #64748b;
            text-decoration: none;
            font-size: 10px;
            font-weight: 600;
            flex: 1 0 auto;
            min-width: 62px;
            padding: 0 6px;
            white-space: nowrap;
            height: 100%;
            border: none;
            background: transparent;
            cursor: pointer;
            transition: color 0.15s ease;
            position: relative;
        }

        .nav-badge-count {
            position: absolute;
            top: 6px;
            right: 10px;
            background: #ef4444;
            color: #fff;
            font-size: 9px;
            font-weight: 700;
            border-radius: 99px;
            padding: 1px 5px;
            line-height: 1.2;
        }

        .chart-svg-wrap {
            width: 100%;
            overflow-x: auto;
            background: #f8fafc;
            border: 1px solid var(--app-border);
            border-radius: 12px;
            padding: 10px 8px 6px;
        }

        .nav-item-btn i {
            font-size: 20px;
            margin-bottom: 2px;
        }

        .app-bottom-nav.nav-dense {
            justify-content: space-between;
            padding: 0 2px;
        }
        .app-bottom-nav.nav-dense .nav-item-btn {
            flex: 1 1 0;
            min-width: 0;
            padding: 0 2px;
            font-size: 9px;
        }
        .app-bottom-nav.nav-dense .nav-item-btn i {
            font-size: 16px;
        }
        .app-bottom-nav.nav-dense .nav-badge-count {
            top: 4px;
            right: 4px;
        }

        .nav-item-btn.active {
            color: var(--app-secondary);
        }

        .nav-item-btn.active i {
            color: var(--app-secondary);
            transform: translateY(-1px);
        }

        /* Stop Shop List in Deliveries */
        .stop-card {
            background: #ffffff;
            border-radius: 12px;
            border: 1px solid var(--app-border);
            padding: 12px;
            margin-bottom: 10px;
            border-left: 5px solid #94a3b8;
            transition: all 0.2s ease;
        }

        .stop-card.delivered {
            border-left-color: var(--app-success);
        }

        .stop-card.partial {
            border-left-color: #3b82f6;
        }

        .stop-card.refused {
            border-left-color: var(--app-danger);
        }

        /* Modal Sheets */
        .modal-sheet {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: rgba(0,0,0,0.5);
            z-index: 1050;
            align-items: flex-end;
            justify-content: center;
        }

        .modal-sheet.show {
            display: flex;
        }

        .sheet-container {
            background: #ffffff;
            width: 100%;
            max-width: 600px;
            max-height: 88vh;
            border-radius: 20px 20px 0 0;
            padding: 18px 16px 26px 16px;
            overflow-y: auto;
            animation: slideUp 0.25s ease-out;
        }

        @keyframes slideUp {
            from { transform: translateY(100%); }
            to { transform: translateY(0); }
        }

        .sheet-handle {
            width: 40px;
            height: 4px;
            background: #cbd5e1;
            border-radius: 2px;
            margin: 0 auto 14px auto;
        }

        /* Form Inputs */
        .app-input {
            width: 100%;
            padding: 10px 12px;
            border-radius: 8px;
            border: 1px solid #cbd5e1;
            font-size: 14px;
            margin-bottom: 10px;
            background: #f8fafc;
        }

        .app-input:focus {
            outline: none;
            border-color: var(--app-secondary);
            background: #ffffff;
        }

        .btn-app-primary {
            background: var(--app-primary);
            color: #ffffff;
            border: none;
            border-radius: 10px;
            padding: 12px;
            font-weight: 700;
            font-size: 14px;
            width: 100%;
            cursor: pointer;
        }

        .btn-app-success {
            background: var(--app-success);
            color: #ffffff;
            border: none;
            border-radius: 10px;
            padding: 12px;
            font-weight: 700;
            font-size: 14px;
            width: 100%;
            cursor: pointer;
        }

        /* Toast notification */
        .app-toast {
            position: fixed;
            top: 20px;
            left: 50%;
            transform: translateX(-50%);
            background: #1e293b;
            color: #ffffff;
            padding: 10px 18px;
            border-radius: 30px;
            font-size: 13px;
            font-weight: 600;
            z-index: 1090;
            display: none;
            box-shadow: 0 10px 25px rgba(0,0,0,0.25);
            max-width: 90%;
            text-align: center;
        }
    </style>
</head>
<body>

<!-- Toast Notification -->
<div class="app-toast" id="appToast">Notification</div>

<!-- Topbar -->
<header class="app-topbar">
    <div class="d-flex align-items-center justify-content-between">
        <div class="d-flex align-items-center gap-2">
            <i class="bi bi-phone text-warning fs-5"></i>
            <div>
                <div class="app-brand"><?= e(CLIENT_NAME) ?></div>
                <small class="opacity-75" style="font-size: 11px;">Field Sales & Delivery App</small>
            </div>
        </div>
        <div class="d-flex align-items-center gap-2">
            <?php if (function_exists('is_pharma_feature_enabled') && is_pharma_feature_enabled()): ?>
            <button type="button" class="btn btn-sm btn-outline-warning py-0 px-2 position-relative d-none" id="btnMobPharmaAlerts" onclick="openPharmaAlertsModal()" title="Medicine Expiry Alerts">
                <i class="bi bi-bell-fill"></i>
                <span class="badge bg-danger rounded-pill" id="mobPharmaAlertBadge" style="font-size:10px;">0</span>
            </button>
            <?php endif; ?>
            <span class="app-status-badge text-white" id="onlinePill">
                <i class="bi bi-circle-fill text-success" style="font-size: 7px;"></i> Online
            </span>
            <?php if (can_access_erp()): ?>
            <a href="<?= APP_URL ?>/dashboard.php" class="btn btn-sm btn-outline-light py-0 px-2" style="font-size: 11px;" title="Go to Desktop ERP Dashboard">
                <i class="bi bi-laptop"></i> ERP
            </a>
            <?php endif; ?>
        </div>
    </div>
</header>

<!-- Salesman / Staff Identity Bar (No Switching) -->
<div class="salesman-bar">
    <div class="d-flex align-items-center gap-2 overflow-hidden">
        <div class="bg-primary bg-opacity-10 text-primary rounded-circle p-1 d-flex align-items-center justify-content-center" style="width: 32px; height: 32px; flex-shrink: 0;">
            <i class="bi bi-person-fill fs-6"></i>
        </div>
        <div class="text-truncate">
            <strong class="d-block text-truncate text-dark" id="loggedStaffName"><?= e($activeUser['full_name']) ?></strong>
            <small class="text-muted d-block" id="loggedStaffRole" style="font-size: 11px; line-height: 1;">Field Staff</small>
        </div>
    </div>
    <div class="text-end d-flex align-items-center gap-2 flex-shrink-0">
        <span class="badge bg-light text-dark border" id="todayDateBadge"><?= date('d-M-Y') ?></span>
        <a href="<?= APP_URL ?>/logout.php" class="btn btn-sm btn-outline-danger py-1 px-2" style="font-size: 11px;" title="Sign Out">
            <i class="bi bi-box-arrow-right"></i>
        </a>
    </div>
</div>

<!-- Main App Container -->
<main class="app-content">

    <!-- ================================================================= -->
    <!-- TAB 1: HOME / DASHBOARD                                           -->
    <!-- ================================================================= -->
    <div class="tab-pane active" id="tab-home">
        <!-- Salesman Welcome Card -->
        <div class="app-card" style="background: linear-gradient(135deg, #0d233a 0%, #1e3a5f 100%); color: #ffffff;">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <div>
                    <span class="badge bg-warning text-dark mb-1">Field Operations</span>
                    <h5 class="fw-bold mb-0" id="welcomeSalesmanName">Welcome!</h5>
                </div>
                <div class="bg-white bg-opacity-10 p-2 rounded-circle text-center" style="width: 44px; height: 44px;">
                    <i class="bi bi-truck text-warning fs-4"></i>
                </div>
            </div>
            <p class="mb-0 opacity-75 small" id="welcomeSubText">Daily field order booking, delivery run sheets, and recovery management.</p>
        </div>

        <?php if ($mobIsBookerScoped && $mobScopedBookerId < 0): ?>
        <div class="alert alert-warning small py-2 mb-2">
            <i class="bi bi-exclamation-triangle-fill me-1"></i>
            Your SRO / Order Booker account is not linked to an Order Booker profile yet. Ask your administrator to link your Order Booker in <strong>Users &amp; Roles</strong>.
        </div>
        <?php endif; ?>

        <?php if (function_exists('is_pharma_feature_enabled') && is_pharma_feature_enabled()): ?>
        <div class="app-card border-danger bg-danger bg-opacity-10 d-none mb-2" id="mobPharmaHomeBanner" onclick="openPharmaAlertsModal()" style="cursor:pointer;">
            <div class="d-flex justify-content-between align-items-center gap-2">
                <div class="min-w-0">
                    <div class="fw-bold text-danger small"><i class="bi bi-capsule-pill me-1"></i> Medicine Expiry Alerts</div>
                    <small class="text-dark d-block text-truncate" id="mobPharmaBannerText">Checking batch expiry...</small>
                </div>
                <span class="badge bg-danger rounded-pill" id="mobPharmaBannerCount">0</span>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($mobCanHomeKpis): ?>
        <?php
        $statCardCount = ($mobCanOrderBook ? 1 : 0)
            + ($mobCanCustomerLedger ? 1 : 0)
            + ($mobCanBookerAnalytics ? 1 : 0)
            + (($mobCanDeliveryView || $mobCanVerifyCashier) ? 1 : 0)
            + ($mobCanDeliveryView ? 1 : 0)
            + ($mobCanRecoveryView ? 1 : 0)
            + (($mobCanReturnsView || $mobCanVerifyWh) ? 1 : 0)
            + ($mobCanReviewApprovals ? 1 : 0);
        $statIndex = 0;
        ?>
        <!-- Stat Counters (Filtered by Enabled Modules) -->
        <div class="app-stat-grid <?= $statCardCount === 1 ? 'grid-single' : '' ?>">
            <?php if ($mobCanCustomerLedger): $statIndex++; ?>
            <div class="app-stat-card <?= ($statCardCount > 1 && $statCardCount % 2 === 1 && $statIndex === $statCardCount) ? 'span-full' : '' ?>" onclick="switchTab('ledger')" style="cursor:pointer;">
                <div class="app-stat-icon bg-danger bg-opacity-10 text-danger">
                    <i class="bi bi-journal-text"></i>
                </div>
                <div class="min-w-0">
                    <div class="text-muted" style="font-size: 11px;">Linked Udhaar</div>
                    <div class="fw-bold fs-6 text-danger" id="statLedgerMarketCredit">Rs. 0</div>
                    <small class="text-muted fw-bold" id="statAssignedCustCount">0 Customers</small>
                </div>
            </div>
            <?php endif; ?>
            <?php if ($mobCanOrderBook): $statIndex++; ?>
            <div class="app-stat-card <?= ($statCardCount > 1 && $statCardCount % 2 === 1 && $statIndex === $statCardCount) ? 'span-full' : '' ?>">
                <div class="app-stat-icon bg-primary bg-opacity-10 text-primary">
                    <i class="bi bi-bag-check"></i>
                </div>
                <div class="min-w-0">
                    <div class="text-muted" style="font-size: 11px;">Today's Orders</div>
                    <div class="fw-bold fs-6" id="statOrdersCount">0 Orders</div>
                    <small class="text-primary fw-bold" id="statOrdersAmt">Rs. 0</small>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($mobCanBookerAnalytics): $statIndex++; ?>
            <div class="app-stat-card <?= ($statCardCount > 1 && $statCardCount % 2 === 1 && $statIndex === $statCardCount) ? 'span-full' : '' ?>" onclick="switchTab('bookerstats')" style="cursor:pointer;">
                <div class="app-stat-icon bg-danger bg-opacity-10 text-danger">
                    <i class="bi bi-wallet2"></i>
                </div>
                <div class="min-w-0">
                    <div class="text-muted" style="font-size: 11px;">Market Udhaar</div>
                    <div class="fw-bold fs-6 text-danger" id="statMarketCredit">Rs. 0</div>
                    <small class="text-muted fw-bold">Tap for Analytics</small>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($mobCanDeliveryView || $mobCanVerifyCashier): $statIndex++; ?>
            <div class="app-stat-card <?= ($statCardCount > 1 && $statCardCount % 2 === 1 && $statIndex === $statCardCount) ? 'span-full' : '' ?>">
                <div class="app-stat-icon bg-success bg-opacity-10 text-success">
                    <i class="bi bi-cash-stack"></i>
                </div>
                <div class="min-w-0">
                    <div class="text-muted" style="font-size: 11px;">Cash Collected</div>
                    <div class="fw-bold fs-6" id="statCashColl">Rs. 0</div>
                    <small class="text-success fw-bold" id="statExcessSub">Cash in Hand</small>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($mobCanDeliveryView): $statIndex++; ?>
            <div class="app-stat-card <?= ($statCardCount > 1 && $statCardCount % 2 === 1 && $statIndex === $statCardCount) ? 'span-full' : '' ?>">
                <div class="app-stat-icon bg-info bg-opacity-10 text-info">
                    <i class="bi bi-geo-alt"></i>
                </div>
                <div class="min-w-0">
                    <div class="text-muted" style="font-size: 11px;">Delivery Stops</div>
                    <div class="fw-bold fs-6" id="statDeliveredStops">0 / 0</div>
                    <small class="text-info fw-bold" id="statDeliveredPct">0% Completed</small>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($mobCanRecoveryView): $statIndex++; ?>
            <div class="app-stat-card <?= ($statCardCount > 1 && $statCardCount % 2 === 1 && $statIndex === $statCardCount) ? 'span-full' : '' ?>" onclick="switchTab('recovery')" style="cursor:pointer;">
                <div class="app-stat-icon bg-success bg-opacity-10 text-success">
                    <i class="bi bi-cash-coin"></i>
                </div>
                <div class="min-w-0">
                    <div class="text-muted" style="font-size: 11px;">Today Recoveries</div>
                    <div class="fw-bold fs-6" id="statRecoveryAmt">Rs. 0</div>
                    <small class="text-warning fw-bold" id="statRecoveryPending">0 Pending Approval</small>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($mobCanReturnsView || $mobCanVerifyWh): $statIndex++; ?>
            <div class="app-stat-card <?= ($statCardCount > 1 && $statCardCount % 2 === 1 && $statIndex === $statCardCount) ? 'span-full' : '' ?>">
                <div class="app-stat-icon bg-warning bg-opacity-10 text-warning">
                    <i class="bi bi-arrow-return-left"></i>
                </div>
                <div class="min-w-0">
                    <div class="text-muted" style="font-size: 11px;">Field Returns</div>
                    <div class="fw-bold fs-6" id="statPendingReturns">0 Items</div>
                    <small class="text-warning fw-bold">Pending Verification</small>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($mobCanReviewApprovals): $statIndex++; ?>
            <div class="app-stat-card <?= ($statCardCount > 1 && $statCardCount % 2 === 1 && $statIndex === $statCardCount) ? 'span-full' : '' ?>" onclick="switchTab('verify'); switchVerifySubTab('approvals');" style="cursor:pointer;">
                <div class="app-stat-icon bg-warning bg-opacity-10 text-warning">
                    <i class="bi bi-hourglass-split"></i>
                </div>
                <div class="min-w-0">
                    <div class="text-muted" style="font-size: 11px;">Head Office Queue</div>
                    <div class="fw-bold fs-6 text-danger" id="statPendingApprovals">0 Pending</div>
                    <small class="text-primary fw-bold">Tap to Approve</small>
                </div>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <!-- Quick Action Buttons -->
        <?php
        $actionCount = ($mobCanOrderBook ? 1 : 0)
            + ($mobCanCustomerLedger ? 1 : 0)
            + ($mobCanBookerAnalytics ? 1 : 0)
            + ($mobCanDeliveryView ? 1 : 0)
            + ($mobCanRecoveryView ? 1 : 0)
            + ($mobCanReturnsView ? 1 : 0)
            + ($mobCanVerify ? 1 : 0)
            + ($mobCanReportsView ? 1 : 0);
        $actionIdx = 0;
        ?>
        <h6 class="fw-bold mb-2 text-navy"><i class="bi bi-lightning-charge me-1 text-warning"></i> Quick Actions</h6>
        <div class="action-grid <?= $actionCount === 1 ? 'grid-single' : '' ?>">
            <?php if ($mobCanCustomerLedger): $actionIdx++; ?>
            <div class="action-btn <?= ($actionCount === 1 || ($actionCount % 2 === 1 && $actionIdx === $actionCount)) ? 'span-full' : '' ?>" onclick="switchTab('ledger')">
                <div class="action-icon bg-primary bg-opacity-10 text-primary">
                    <i class="bi bi-journal-text"></i>
                </div>
                <div>
                    <span class="d-block">Customer Ledgers</span>
                    <small class="text-muted fw-normal" style="font-size: 10px;">Balances &amp; Full Khata</small>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($mobCanOrderBook): $actionIdx++; ?>
            <div class="action-btn <?= ($actionCount === 1 || ($actionCount % 2 === 1 && $actionIdx === $actionCount)) ? 'span-full' : '' ?>" onclick="switchTab('order')">
                <div class="action-icon bg-primary bg-opacity-10 text-primary">
                    <i class="bi bi-cart-plus"></i>
                </div>
                <div>
                    <span class="d-block">Book Order</span>
                    <small class="text-muted fw-normal" style="font-size: 10px;">Retailer Order Booking</small>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($mobCanBookerAnalytics): $actionIdx++; ?>
            <div class="action-btn <?= ($actionCount === 1 || ($actionCount % 2 === 1 && $actionIdx === $actionCount)) ? 'span-full' : '' ?>" onclick="switchTab('bookerstats')">
                <div class="action-icon bg-info bg-opacity-10 text-info">
                    <i class="bi bi-graph-up-arrow"></i>
                </div>
                <div>
                    <span class="d-block">My Performance</span>
                    <small class="text-muted fw-normal" style="font-size: 10px;">Charts &amp; Market Credit</small>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($mobCanDeliveryView): $actionIdx++; ?>
            <div class="action-btn <?= ($actionCount === 1 || ($actionCount % 2 === 1 && $actionIdx === $actionCount)) ? 'span-full' : '' ?>" onclick="switchTab('delivery')">
                <div class="action-icon bg-success bg-opacity-10 text-success">
                    <i class="bi bi-journal-check"></i>
                </div>
                <div>
                    <span class="d-block">Delivery Sheet</span>
                    <small class="text-muted fw-normal" style="font-size: 10px;">Field Run &amp; Handover</small>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($mobCanRecoveryView): $actionIdx++; ?>
            <div class="action-btn <?= ($actionCount === 1 || ($actionCount % 2 === 1 && $actionIdx === $actionCount)) ? 'span-full' : '' ?>" onclick="switchTab('recovery')">
                <div class="action-icon bg-success bg-opacity-10 text-success">
                    <i class="bi bi-currency-exchange"></i>
                </div>
                <div>
                    <span class="d-block">Field Recovery</span>
                    <small class="text-muted fw-normal" style="font-size: 10px;">Collect Customer Cash</small>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($mobCanReturnsView): $actionIdx++; ?>
            <div class="action-btn <?= ($actionCount === 1 || ($actionCount % 2 === 1 && $actionIdx === $actionCount)) ? 'span-full' : '' ?>" onclick="switchTab('returns')">
                <div class="action-icon bg-warning bg-opacity-10 text-warning">
                    <i class="bi bi-box-seam"></i>
                </div>
                <div>
                    <span class="d-block">Record Returns</span>
                    <small class="text-muted fw-normal" style="font-size: 10px;">Field Stock Return</small>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($mobCanVerify): $actionIdx++; ?>
            <div class="action-btn <?= ($actionCount === 1 || ($actionCount % 2 === 1 && $actionIdx === $actionCount)) ? 'span-full' : '' ?>" onclick="switchTab('verify')">
                <div class="action-icon bg-secondary bg-opacity-10 text-secondary">
                    <i class="bi bi-shield-check"></i>
                </div>
                <div>
                    <span class="d-block">Verify &amp; Approve</span>
                    <small class="text-muted fw-normal" style="font-size: 10px;">Handovers, Recoveries &amp; Stock</small>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($mobCanReportsView): $actionIdx++; ?>
            <div class="action-btn <?= ($actionCount === 1 || ($actionCount % 2 === 1 && $actionIdx === $actionCount)) ? 'span-full' : '' ?>" onclick="switchTab('reports')">
                <div class="action-icon bg-primary bg-opacity-10 text-primary">
                    <i class="bi bi-bar-chart-line"></i>
                </div>
                <div>
                    <span class="d-block">Executive Reports</span>
                    <small class="text-muted fw-normal" style="font-size: 10px;">Closing, Credit, Stock &amp; P&amp;L</small>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <?php if (!$mobCanOrderBook && !$mobCanCustomerLedger && !$mobCanBookerAnalytics && !$mobCanDeliveryView && !$mobCanRecoveryView && !$mobCanReturnsView && !$mobCanVerify && !$mobCanReportsView): ?>
        <div class="app-card text-center text-muted small">
            No mobile operations are enabled for your role yet. Ask your administrator to enable Mobile App tabs in Roles &amp; Permissions.
        </div>
        <?php endif; ?>

        <!-- Today's Run Banner -->
        <?php if ($mobCanDeliveryView): ?>
        <div class="app-card border-primary" id="homeRunCard" style="display: none;">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <span class="badge bg-primary mb-1">Today's Active Route</span>
                    <h6 class="fw-bold mb-0" id="homeRunNumber">RUN-0000</h6>
                    <small class="text-muted" id="homeRunDetails">0 Shops • Total: Rs. 0</small>
                </div>
                <button class="btn btn-sm btn-primary rounded-pill px-3" onclick="switchTab('delivery')">
                    Open Sheet <i class="bi bi-arrow-right"></i>
                </button>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <!-- ================================================================= -->
    <!-- TAB 2: ORDER BOOKING                                              -->
    <!-- ================================================================= -->
    <?php if ($mobCanOrderBook): ?>
    <div class="tab-pane" id="tab-order">
        <!-- Step 1: Customer Selection Card -->
        <div class="app-card" id="selectedCustomerCard">
            <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                <div class="min-w-0">
                    <span class="badge bg-secondary mb-1">Customer / Retailer</span>
                    <h6 class="fw-bold mb-0 text-truncate" id="currentShopName">Select Customer / Shop</h6>
                    <small class="text-muted d-block text-truncate" id="currentShopRoute">No Route Selected</small>
                </div>
                <button class="btn btn-sm btn-outline-primary rounded-pill py-1 px-3 flex-shrink-0 text-nowrap" onclick="openCustomerModal()">
                    <i class="bi bi-search me-1"></i> Change Shop
                </button>
            </div>
            <div class="d-flex gap-3 pt-2 border-top" style="font-size: 12px;">
                <div><strong>Previous Balance:</strong> <span class="text-danger fw-bold" id="currentShopBal">Rs. 0</span></div>
                <div><strong>Credit Limit:</strong> <span class="text-success fw-bold" id="currentShopLimit">Rs. 0</span></div>
            </div>
            <div id="custDiscountNotice" class="mt-2 pt-2 border-top small text-primary fw-bold" style="display: none;">
                <i class="bi bi-tag-fill me-1"></i> <span id="custDiscountNoticeVal">0% Default Discount</span>
            </div>
        </div>

        <!-- Pricing Mode (Wholesale vs MRP) & Trade Scheme Bar -->
        <?php $appDefaultPricingMode = get_default_pricing_mode(); ?>
        <?php if ($mobCanPricingMode || $mobCanFreeLoose): ?>
        <div class="app-card p-2 mb-2 bg-white shadow-sm border">
            <?php if ($mobCanPricingMode): ?>
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 <?= $mobCanFreeLoose ? 'mb-2' : '' ?>">
                <span class="small fw-bold text-dark d-flex align-items-center gap-1">
                    <i class="bi bi-tag-fill text-primary"></i> Rate Tier:
                </span>
                <div class="btn-group btn-group-sm" role="group" aria-label="Pricing Mode Tier">
                    <input type="radio" class="btn-check" name="app_pricing_mode" id="appPricingWholesale" value="wholesale" <?= $appDefaultPricingMode === 'wholesale' ? 'checked' : '' ?> autocomplete="off" onchange="setAppPricingMode('wholesale')">
                    <label class="btn btn-outline-primary btn-sm px-2 py-1 fw-bold cursor-pointer" for="appPricingWholesale" id="lblAppWholesale" title="Apply standard Wholesale rates to cart">
                        <i class="bi bi-shop me-1"></i> Wholesale Price
                    </label>

                    <input type="radio" class="btn-check" name="app_pricing_mode" id="appPricingMrp" value="mrp" <?= $appDefaultPricingMode === 'mrp' ? 'checked' : '' ?> autocomplete="off" onchange="setAppPricingMode('mrp')">
                    <label class="btn btn-outline-success btn-sm px-2 py-1 fw-bold cursor-pointer" for="appPricingMrp" id="lblAppMrp" title="Apply printed MRP / Retail rates to cart">
                        <i class="bi bi-tag-fill me-1"></i> Retail / MRP Price
                    </label>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($mobCanFreeLoose): ?>
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 <?= $mobCanPricingMode ? 'pt-2 border-top' : '' ?>">
                <div class="form-check form-switch m-0 d-inline-flex align-items-center gap-2">
                    <input class="form-check-input cursor-pointer" type="checkbox" role="switch" id="appFreeLooseToggle" onchange="onAppFreeLooseToggle()">
                    <label class="form-check-label small fw-bold text-success cursor-pointer" for="appFreeLooseToggle" title="Trade Scheme: Loose pieces will be free (Rs 0) in bill total, but will be dispatched on load form">
                        <i class="bi bi-gift-fill text-warning me-1"></i> Free Loose Pieces Scheme
                    </label>
                </div>
                <span class="badge bg-warning text-dark small" id="schemeActivePill" style="display:none; font-size: 10px;">
                    <i class="bi bi-check-circle-fill me-1"></i>Scheme Active
                </span>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <!-- Product Search & Filter -->
        <div class="mb-2">
            <input type="text" class="app-input mb-2" id="prodSearchInput" placeholder="Search product name or barcode..." oninput="filterProducts()">
        </div>

        <!-- Category Carousel -->
        <div class="category-scroll mb-3" id="categoryPills">
            <div class="cat-pill active" onclick="filterByCategory(0, this)">All Categories</div>
        </div>

        <!-- Product List Cards -->
        <div id="productListContainer">
            <div class="text-center py-4 text-muted">
                <div class="spinner-border text-primary spinner-border-sm" role="status"></div> Loading catalog...
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- ================================================================= -->
    <!-- TAB 3: DELIVERIES & RUN SHEET                                     -->
    <!-- ================================================================= -->
    <?php if ($mobCanDeliveryView): ?>
    <div class="tab-pane" id="tab-delivery">
        <!-- Run Selector -->
        <div class="app-card mb-2">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <h6 class="fw-bold mb-0"><i class="bi bi-truck text-primary me-1"></i> Delivery Run Sheet</h6>
                <input type="date" class="form-control form-control-sm w-auto" id="deliveryDateFilter" value="<?= date('Y-m-d') ?>" onchange="loadDeliveryRuns()">
            </div>
            <select class="form-select form-select-sm" id="deliveryRunSelect" onchange="renderSelectedRunBills()">
                <option value="">Select Delivery Run...</option>
            </select>
        </div>

        <!-- Progress Overview + Handover Approval Status -->
        <div class="app-card mb-2" id="runProgressCard" style="display: none;">
            <div class="d-flex justify-content-between align-items-center mb-1">
                <span class="small fw-bold">Route Progress:</span>
                <span class="small fw-bold text-primary" id="runProgressText">0 / 0 Completed</span>
            </div>
            <div class="progress mb-2" style="height: 8px;">
                <div class="progress-bar bg-success" id="runProgressBar" style="width: 0%"></div>
            </div>
            <div class="d-flex justify-content-between text-muted mb-2" style="font-size: 11px;">
                <span>Bills: <strong class="text-dark" id="runTotalAmount">Rs. 0</strong></span>
                <span>Cash: <strong class="text-success" id="runTotalCash">Rs. 0</strong></span>
                <span>Excess Ledger: <strong class="text-primary" id="runTotalExcess">Rs. 0</strong></span>
                <span>Ret: <strong class="text-warning" id="runTotalReturn">Rs. 0</strong></span>
            </div>
            <div id="runHandoverBanner"></div>
            <div id="runHandoverSubmitBox" class="mt-2 pt-2 border-top" style="display: none;">
                <div class="row g-2 align-items-center">
                    <div class="col-5">
                        <label class="form-label mb-0 text-muted" style="font-size:10px;">Cash Handed Over</label>
                        <input type="number" step="0.01" class="form-control form-control-sm fw-bold text-success" id="handoverCashDeclaredInput" placeholder="0.00">
                    </div>
                    <div class="col-7">
                        <label class="form-label mb-0 text-muted" style="font-size:10px;">Handover Note</label>
                        <input type="text" class="form-control form-control-sm" id="handoverNotesInput" placeholder="Evening cash handed over">
                    </div>
                </div>
                <button class="btn btn-sm btn-success w-100 fw-bold mt-2" onclick="submitDeliveryHandover()">
                    <i class="bi bi-send-check me-1"></i> Submit Cash Handover for Head Office Approval
                </button>
            </div>
        </div>

        <!-- Stops Shop List -->
        <div id="deliveryBillsContainer">
            <div class="text-center py-4 text-muted">Select a delivery run to view route stops.</div>
        </div>
    </div>
    <?php endif; ?>

    <!-- ================================================================= -->
    <!-- TAB 4: FIELD RETURNS OF GOODS                                     -->
    <!-- ================================================================= -->
    <?php if ($mobCanReturnsView): ?>
    <div class="tab-pane" id="tab-returns">
        <div class="d-flex justify-content-between align-items-center gap-2 mb-3">
            <div class="min-w-0">
                <h6 class="fw-bold mb-0"><i class="bi bi-box-arrow-in-left text-warning me-1"></i> Field Returns</h6>
                <small class="text-muted d-block text-truncate">Stock returned during route</small>
            </div>
            <?php if ($mobCanReturnsCreate): ?>
            <button class="btn btn-sm btn-warning text-dark fw-bold rounded-pill flex-shrink-0 text-nowrap px-3" onclick="openNewReturnModal()">
                <i class="bi bi-plus-circle me-1"></i> New Return
            </button>
            <?php endif; ?>
        </div>

        <div id="fieldReturnsListContainer">
            <div class="text-center py-4 text-muted">No field returns recorded for today.</div>
        </div>
    </div>
    <?php endif; ?>

    <!-- ================================================================= -->
    <!-- TAB 5: WAREHOUSE, CASHIER & HEAD OFFICE APPROVALS                 -->
    <!-- ================================================================= -->
    <?php if ($mobCanVerify): ?>
    <div class="tab-pane" id="tab-verify">
        <div class="app-card mb-3">
            <ul class="nav nav-pills nav-fill mb-3" id="verifyTabs" style="font-size:12px;">
                <?php if ($mobCanReviewApprovals): ?>
                <li class="nav-item">
                    <button class="nav-link active py-2 fw-bold" id="btnTabApprovals" onclick="switchVerifySubTab('approvals')">
                        <i class="bi bi-hourglass-split me-1"></i> Approvals <span class="badge bg-danger ms-1" id="verifyApprovalsBadge" style="display:none;">0</span>
                    </button>
                </li>
                <?php endif; ?>
                <?php if ($mobCanVerifyWh): ?>
                <li class="nav-item">
                    <button class="nav-link <?= !$mobCanReviewApprovals ? 'active' : '' ?> py-2 fw-bold" id="btnTabWh" onclick="switchVerifySubTab('wh')">
                        <i class="bi bi-box-seam me-1"></i> Warehouse
                    </button>
                </li>
                <?php endif; ?>
                <?php if ($mobCanVerifyCashier): ?>
                <li class="nav-item">
                    <button class="nav-link <?= (!$mobCanReviewApprovals && !$mobCanVerifyWh) ? 'active' : '' ?> py-2 fw-bold" id="btnTabCashier" onclick="switchVerifySubTab('cashier')">
                        <i class="bi bi-cash-coin me-1"></i> Cashier
                    </button>
                </li>
                <?php endif; ?>
            </ul>

            <?php if ($mobCanReviewApprovals): ?>
            <!-- SUB-TAB 0: HEAD OFFICE PENDING APPROVALS QUEUE -->
            <div id="subtab-approvals">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="small fw-bold text-navy">Pending Handovers &amp; Field Recoveries</span>
                    <button class="btn btn-xs btn-outline-primary rounded-pill" onclick="loadPendingApprovalsQueue()">
                        <i class="bi bi-arrow-clockwise"></i> Refresh
                    </button>
                </div>
                <div id="pendingHandoversQueue" class="mb-3"></div>
                <div id="pendingRecoveriesQueue"></div>
            </div>
            <?php endif; ?>

            <?php if ($mobCanVerifyWh): ?>
            <!-- SUB-TAB 1: WAREHOUSE VERIFICATION -->
            <div id="subtab-wh" style="display: <?= !$mobCanReviewApprovals ? 'block' : 'none' ?>;">
                <div class="alert alert-info py-2 px-3 small mb-3">
                    <i class="bi bi-info-circle me-1"></i> <strong>Warehouse Incharge:</strong> Inspect the returned stock brought back by the delivery salesman and confirm items into warehouse inventory.
                </div>
                <div id="warehouseVerifyList">
                    <div class="text-center py-3 text-muted">No pending return items awaiting verification.</div>
                </div>
                <div class="mt-3" id="btnBatchVerifyContainer" style="display: none;">
                    <button class="btn-app-success" onclick="verifyWarehouseStockBatch()">
                        <i class="bi bi-check2-all me-1"></i> Confirm & Receive Selected Stock
                    </button>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($mobCanVerifyCashier): ?>
            <!-- SUB-TAB 2: CASHIER HANDOVER & SETTLEMENT -->
            <div id="subtab-cashier" style="display: <?= (!$mobCanReviewApprovals && !$mobCanVerifyWh) ? 'block' : 'none' ?>;">
                <div class="alert alert-warning py-2 px-3 small mb-3">
                    <i class="bi bi-shield-check me-1"></i> <strong>Cashier:</strong> Verify physical cash handed over by salesman against delivery collections to reconcile and close route.
                </div>

                <div class="mb-2">
                    <label class="form-label small fw-bold">Select Delivery Run:</label>
                    <select class="form-select form-select-sm" id="cashierRunSelect" onchange="renderCashierSummary()">
                        <option value="">Select Run...</option>
                    </select>
                </div>

                <div id="cashierSummaryCard" class="p-3 border rounded-3 bg-light mb-3" style="display: none;">
                    <div class="d-flex justify-content-between mb-1">
                        <span>Total Invoiced Bills:</span>
                        <strong id="cTotBills">Rs. 0</strong>
                    </div>
                    <div class="d-flex justify-content-between mb-1 text-success">
                        <span>Salesman Collected Cash (Incl. Excess):</span>
                        <strong id="cTotCash">Rs. 0</strong>
                    </div>
                    <div class="d-flex justify-content-between mb-1 text-primary">
                        <span>Excess Saved to Customer Ledger:</span>
                        <strong id="cTotExcess">Rs. 0</strong>
                    </div>
                    <div class="d-flex justify-content-between mb-1 text-primary">
                        <span>Credit Allowed:</span>
                        <strong id="cTotCredit">Rs. 0</strong>
                    </div>
                    <div class="d-flex justify-content-between mb-2 text-warning">
                        <span>Returns Value:</span>
                        <strong id="cTotReturn">Rs. 0</strong>
                    </div>
                    <div class="d-flex justify-content-between pt-2 border-top fw-bold fs-6">
                        <span>Reconciliation Difference:</span>
                        <span id="cDiff" class="text-dark">Rs. 0</span>
                    </div>
                </div>

                <div id="cashierActionBox" style="display: none;">
                    <label class="form-label small fw-bold">Physical Cash Handover Amount:</label>
                    <input type="number" step="0.01" class="app-input fs-5 fw-bold text-success" id="cashierPhysicalCash" placeholder="0.00">
                    <label class="form-label small fw-bold">Remarks / Settlement Notes:</label>
                    <input type="text" class="app-input" id="cashierRemarks" placeholder="e.g., Full cash verified and received...">
                    <button class="btn-app-primary" onclick="submitCashierHandover()">
                        <i class="bi bi-check-circle me-1"></i> Approve Cash Handover &amp; Close Route
                    </button>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- ================================================================= -->
    <!-- TAB 6: ORDER BOOKER PERFORMANCE & MARKET CREDIT ANALYTICS         -->
    <!-- ================================================================= -->
    <?php if ($mobCanBookerAnalytics): ?>
    <div class="tab-pane" id="tab-bookerstats">
        <div class="app-card mb-2">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <h6 class="fw-bold mb-0"><i class="bi bi-graph-up-arrow text-primary me-1"></i> Booker Performance &amp; Udhaar</h6>
                <div class="d-flex gap-1">
                    <button class="btn btn-xs btn-outline-primary rounded-pill" onclick="setBookerPreset('7d')">7D</button>
                    <button class="btn btn-xs btn-outline-primary rounded-pill" onclick="setBookerPreset('14d')">14D</button>
                    <button class="btn btn-xs btn-outline-primary rounded-pill" onclick="setBookerPreset('month')">Month</button>
                </div>
            </div>
            <div class="row g-2 align-items-end">
                <div class="col-5">
                    <label class="form-label mb-0 text-muted" style="font-size:10px;">From Date</label>
                    <input type="date" class="form-control form-control-sm" id="bkFromDate" value="<?= date('Y-m-d', strtotime('-13 days')) ?>" onchange="loadBookerDashboard()">
                </div>
                <div class="col-5">
                    <label class="form-label mb-0 text-muted" style="font-size:10px;">To Date</label>
                    <input type="date" class="form-control form-control-sm" id="bkToDate" value="<?= date('Y-m-d') ?>" onchange="loadBookerDashboard()">
                </div>
                <div class="col-2">
                    <button class="btn btn-sm btn-primary w-100 px-1" onclick="loadBookerDashboard()" title="Apply Filter"><i class="bi bi-funnel"></i></button>
                </div>
            </div>
            <?php if ($mobCanSwitchStaff): ?>
            <div class="mt-2">
                <select class="form-select form-select-sm" id="bkStaffFilter" onchange="loadBookerDashboard()">
                    <option value="0">-- All Order Bookers --</option>
                </select>
            </div>
            <?php endif; ?>
        </div>

        <div class="app-stat-grid mb-2">
            <div class="app-stat-card">
                <div class="app-stat-icon bg-primary bg-opacity-10 text-primary"><i class="bi bi-receipt"></i></div>
                <div>
                    <div class="text-muted" style="font-size:11px;">Orders Booked</div>
                    <div class="fw-bold fs-6" id="bkKpiCount">0</div>
                    <small class="text-primary fw-bold" id="bkKpiCartons">0 Ctns</small>
                </div>
            </div>
            <div class="app-stat-card">
                <div class="app-stat-icon bg-success bg-opacity-10 text-success"><i class="bi bi-cash"></i></div>
                <div>
                    <div class="text-muted" style="font-size:11px;">Booking Value</div>
                    <div class="fw-bold fs-6 text-success" id="bkKpiValue">Rs. 0</div>
                    <small class="text-muted" id="bkKpiAvg">Avg: Rs. 0</small>
                </div>
            </div>
            <div class="app-stat-card span-full">
                <div class="app-stat-icon bg-danger bg-opacity-10 text-danger"><i class="bi bi-wallet2"></i></div>
                <div class="d-flex justify-content-between align-items-center w-100">
                    <div>
                        <div class="text-muted" style="font-size:11px;">Company Money in Market (Assigned Udhaar)</div>
                        <div class="fw-bold fs-5 text-danger" id="bkKpiMarketCredit">Rs. 0</div>
                    </div>
                    <span class="badge bg-danger-subtle text-danger" id="bkKpiDebtorShops">0 Shops</span>
                </div>
            </div>
        </div>

        <!-- Daily Chart -->
        <div class="app-card mb-2">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <span class="small fw-bold text-navy"><i class="bi bi-bar-chart-fill text-primary me-1"></i> Daily Booking Trend</span>
                <span class="small text-muted" id="bkChartRangeLabel">Last 14 Days</span>
            </div>
            <div class="chart-svg-wrap" id="bkChartContainer">
                <div class="text-center text-muted small py-3">Loading chart...</div>
            </div>
            <div class="d-flex flex-wrap gap-1 mt-2" id="bkStatusChips"></div>
        </div>

        <!-- Orders vs Debtor Shops Sub-Tabs -->
        <div class="app-card">
            <ul class="nav nav-pills nav-fill mb-2" style="font-size:12px;">
                <li class="nav-item">
                    <button class="nav-link active py-1 fw-bold" id="btnBkSubOrders" onclick="switchBookerSubTab('orders')">Booked Orders</button>
                </li>
                <li class="nav-item">
                    <button class="nav-link py-1 fw-bold" id="btnBkSubDebtors" onclick="switchBookerSubTab('debtors')">Market Udhaar Shops</button>
                </li>
            </ul>
            <div id="bkSubOrdersPane">
                <select class="form-select form-select-sm mb-2" id="bkOrderStatusFilter" onchange="loadBookerDashboard()">
                    <option value="">All Statuses</option>
                    <option value="confirmed">Confirmed</option>
                    <option value="loaded">Loaded / Van</option>
                    <option value="delivered">Delivered</option>
                    <option value="draft">Draft</option>
                    <option value="cancelled">Cancelled</option>
                </select>
                <div id="bkOrdersList"><div class="text-center text-muted small py-3">Loading orders...</div></div>
            </div>
            <div id="bkSubDebtorsPane" style="display:none;">
                <div id="bkDebtorsList"><div class="text-center text-muted small py-3">Loading market debtors...</div></div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- ================================================================= -->
    <!-- TAB 7: FIELD RECOVERY & EXTRA CUSTOMER PAYMENTS                   -->
    <!-- ================================================================= -->
    <?php if ($mobCanRecoveryView): ?>
    <div class="tab-pane" id="tab-recovery">
        <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
            <div>
                <h6 class="fw-bold mb-0"><i class="bi bi-currency-exchange text-success me-1"></i> Field Recovery</h6>
                <small class="text-muted">Collect customer udhaar &amp; extra payments</small>
            </div>
            <?php if ($mobCanRecoveryCollect): ?>
            <button class="btn btn-sm btn-success fw-bold rounded-pill px-3" onclick="openRecoveryModal()">
                <i class="bi bi-plus-circle me-1"></i> Collect Cash
            </button>
            <?php endif; ?>
        </div>

        <div class="app-card mb-2">
            <ul class="nav nav-pills nav-fill mb-2" style="font-size:12px;">
                <li class="nav-item">
                    <button class="nav-link active py-1 fw-bold" id="btnRecSubDebtors" onclick="switchRecoverySubTab('debtors')">Market Debtors</button>
                </li>
                <li class="nav-item">
                    <button class="nav-link py-1 fw-bold" id="btnRecSubHistory" onclick="switchRecoverySubTab('history')">Submissions &amp; Status</button>
                </li>
            </ul>

            <div id="recSubDebtorsPane">
                <div class="row g-2 mb-2">
                    <div class="col-7">
                        <input type="text" class="form-control form-control-sm" id="recDebtorSearch" placeholder="Search shop, phone..." oninput="filterDebtorCustomers()">
                    </div>
                    <div class="col-5">
                        <select class="form-select form-select-sm" id="recAreaFilter" onchange="loadDebtorCustomers()">
                            <option value="0">All Routes</option>
                        </select>
                    </div>
                </div>
                <div class="form-check form-switch mb-2" style="font-size:12px;">
                    <input class="form-check-input" type="checkbox" id="recDebtorsOnlyToggle" checked onchange="loadDebtorCustomers()">
                    <label class="form-check-label text-muted" for="recDebtorsOnlyToggle">Show only shops with Udhaar balance &gt; 0</label>
                </div>
                <div id="recDebtorsList"><div class="text-center text-muted small py-3">Loading market debtors...</div></div>
            </div>

            <div id="recSubHistoryPane" style="display:none;">
                <select class="form-select form-select-sm mb-2" id="recStatusFilter" onchange="loadFieldRecoveries()">
                    <option value="">All Statuses</option>
                    <option value="pending_approval">Pending Head Office Approval</option>
                    <option value="approved">Approved &amp; Posted</option>
                    <option value="rejected">Rejected</option>
                </select>
                <div id="recHistoryList"><div class="text-center text-muted small py-3">Loading recovery submissions...</div></div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- ================================================================= -->
    <!-- TAB 8: SUPER ADMIN EXECUTIVE MOBILE REPORTS                       -->
    <!-- ================================================================= -->
    <?php if ($mobCanReportsView): ?>
    <div class="tab-pane" id="tab-reports">
        <div class="app-card mb-2">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <h6 class="fw-bold mb-0"><i class="bi bi-bar-chart-line text-primary me-1"></i> Executive Mobile Reports</h6>
                <div class="d-flex gap-1">
                    <button class="btn btn-xs btn-outline-primary rounded-pill" onclick="setReportPreset('today')">Today</button>
                    <button class="btn btn-xs btn-outline-primary rounded-pill" onclick="setReportPreset('7d')">7D</button>
                    <button class="btn btn-xs btn-outline-primary rounded-pill" onclick="setReportPreset('month')">Month</button>
                </div>
            </div>
            <div class="row g-2 align-items-end mb-2">
                <div class="col-5">
                    <label class="form-label mb-0 text-muted" style="font-size:10px;">From Date</label>
                    <input type="date" class="form-control form-control-sm" id="rptFromDate" value="<?= date('Y-m-01') ?>" onchange="loadAdminReports()">
                </div>
                <div class="col-5">
                    <label class="form-label mb-0 text-muted" style="font-size:10px;">To Date</label>
                    <input type="date" class="form-control form-control-sm" id="rptToDate" value="<?= date('Y-m-d') ?>" onchange="loadAdminReports()">
                </div>
                <div class="col-2">
                    <button class="btn btn-sm btn-primary w-100 px-1" onclick="loadAdminReports()"><i class="bi bi-funnel"></i></button>
                </div>
            </div>
            <ul class="nav nav-pills nav-fill" style="font-size:11px;">
                <li class="nav-item"><button class="nav-link active py-1 fw-bold" id="btnRptClosing" onclick="switchReportSubTab('closing')">Closing</button></li>
                <li class="nav-item"><button class="nav-link py-1 fw-bold" id="btnRptBookers" onclick="switchReportSubTab('bookers')">Bookers</button></li>
                <li class="nav-item"><button class="nav-link py-1 fw-bold" id="btnRptCredit" onclick="switchReportSubTab('credit')">Credit</button></li>
                <li class="nav-item"><button class="nav-link py-1 fw-bold" id="btnRptStock" onclick="switchReportSubTab('stock')">Stock &amp; P&amp;L</button></li>
            </ul>
        </div>

        <div id="rptSubClosing"></div>
        <div id="rptSubBookers" style="display:none;"></div>
        <div id="rptSubCredit" style="display:none;"></div>
        <div id="rptSubStock" style="display:none;"></div>
    </div>
    <?php endif; ?>

    <!-- ================================================================= -->
    <!-- TAB 9: CUSTOMER LEDGERS & BALANCES (LINKED KHATA VIEW)            -->
    <!-- ================================================================= -->
    <?php if ($mobCanCustomerLedger): ?>
    <div class="tab-pane" id="tab-ledger">
        <div class="app-card mb-2">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <div>
                    <h6 class="fw-bold mb-0"><i class="bi bi-journal-text text-primary me-1"></i> Customer Ledgers &amp; Balances</h6>
                    <small class="text-muted" style="font-size:11px;"><?= $mobIsBookerScoped ? 'Strictly showing customers linked to your Order Booker' : 'Search party khata &amp; live balances' ?></small>
                </div>
                <div class="d-flex gap-1 align-items-center flex-shrink-0">
                    <button class="btn btn-xs btn-danger rounded-pill py-1 px-2" onclick="exportMobilePartiesCreditPdf('download', this)" title="Download Parties Credit PDF">
                        <i class="bi bi-file-earmark-pdf me-1"></i>PDF
                    </button>
                    <button class="btn btn-xs btn-outline-danger rounded-pill py-1 px-2" onclick="exportMobilePartiesCreditPdf('share', this)" title="Share PDF">
                        <i class="bi bi-share"></i>
                    </button>
                    <button class="btn btn-sm btn-outline-primary rounded-pill py-1 px-2" onclick="loadLedgerDirectory(true)" title="Refresh">
                        <i class="bi bi-arrow-clockwise"></i>
                    </button>
                </div>
            </div>

            <div class="row g-2 mb-2">
                <div class="col-7">
                    <input type="text" class="form-control form-control-sm" id="ledgerCustSearchInput" placeholder="Search shop, code, phone..." oninput="renderLedgerDirectory()">
                </div>
                <div class="col-5">
                    <select class="form-select form-select-sm" id="ledgerAreaFilter" onchange="renderLedgerDirectory()">
                        <option value="0">All Areas</option>
                    </select>
                </div>
            </div>

            <div class="btn-group btn-group-sm w-100 mb-2" role="group">
                <button type="button" class="btn btn-primary active" id="btnLedgerFiltAll" onclick="setLedgerBalanceFilter('all')">All</button>
                <button type="button" class="btn btn-outline-danger" id="btnLedgerFiltDr" onclick="setLedgerBalanceFilter('debtors')">Udhaar (Dr)</button>
                <button type="button" class="btn btn-outline-info" id="btnLedgerFiltCr" onclick="setLedgerBalanceFilter('advance')">Advance (Cr)</button>
                <button type="button" class="btn btn-outline-secondary" id="btnLedgerFiltZero" onclick="setLedgerBalanceFilter('zero')">Zero</button>
            </div>

            <div class="row g-2 text-center">
                <div class="col-4">
                    <div class="p-2 bg-light rounded-3">
                        <small class="text-muted d-block" style="font-size:10px;">Customers</small>
                        <strong class="fs-6 text-navy" id="ledgerSummaryCount">0</strong>
                    </div>
                </div>
                <div class="col-4">
                    <div class="p-2 bg-danger bg-opacity-10 rounded-3">
                        <small class="text-muted d-block" style="font-size:10px;">Total Udhaar</small>
                        <strong class="text-danger" style="font-size:12px;" id="ledgerSummaryDr">Rs. 0</strong>
                    </div>
                </div>
                <div class="col-4">
                    <div class="p-2 bg-primary bg-opacity-10 rounded-3">
                        <small class="text-muted d-block" style="font-size:10px;">Net Balance</small>
                        <strong class="text-primary" style="font-size:12px;" id="ledgerSummaryNet">Rs. 0</strong>
                    </div>
                </div>
            </div>
        </div>

        <div id="ledgerCustomersList">
            <div class="text-center text-muted small py-4">Loading linked customers...</div>
        </div>
    </div>
    <?php endif; ?>

</main>

<!-- Sticky Floating Cart Bar -->
<?php if ($mobCanOrderBook): ?>
<div class="cart-sticky-bar" id="cartStickyBar">
    <div class="cart-bar-inner" onclick="openCartModal()">
        <div class="d-flex align-items-center gap-2">
            <span class="badge bg-white text-dark rounded-pill px-2 py-1" id="cartItemsBadge">0</span>
            <span class="fw-bold">View Order Cart</span>
        </div>
        <div class="fw-bold fs-6" id="cartTotalAmt">Rs. 0</div>
    </div>
</div>
<?php endif; ?>

<?php
$navCount = 1 + ($mobCanOrderBook ? 1 : 0) + ($mobCanCustomerLedger ? 1 : 0) + ($mobCanBookerAnalytics ? 1 : 0)
    + ($mobCanDeliveryView ? 1 : 0) + ($mobCanRecoveryView ? 1 : 0)
    + ($mobCanReturnsView ? 1 : 0) + ($mobCanVerify ? 1 : 0) + ($mobCanReportsView ? 1 : 0);
?>
<!-- Bottom Navigation Bar -->
<nav class="app-bottom-nav <?= $navCount >= 6 ? 'nav-dense' : '' ?>">
    <button class="nav-item-btn active" id="btnNavHome" onclick="switchTab('home')">
        <i class="bi bi-house-door"></i>
        <span>Home</span>
    </button>
    <?php if ($mobCanCustomerLedger): ?>
    <button class="nav-item-btn" id="btnNavLedger" onclick="switchTab('ledger')">
        <i class="bi bi-journal-text"></i>
        <span>Ledgers</span>
    </button>
    <?php endif; ?>
    <?php if ($mobCanOrderBook): ?>
    <button class="nav-item-btn" id="btnNavOrder" onclick="switchTab('order')">
        <i class="bi bi-cart-plus"></i>
        <span>Book Order</span>
    </button>
    <?php endif; ?>
    <?php if ($mobCanBookerAnalytics): ?>
    <button class="nav-item-btn" id="btnNavBookerstats" onclick="switchTab('bookerstats')">
        <i class="bi bi-graph-up-arrow"></i>
        <span>Progress</span>
    </button>
    <?php endif; ?>
    <?php if ($mobCanDeliveryView): ?>
    <button class="nav-item-btn" id="btnNavDelivery" onclick="switchTab('delivery')">
        <i class="bi bi-truck"></i>
        <span>Delivery</span>
    </button>
    <?php endif; ?>
    <?php if ($mobCanRecoveryView): ?>
    <button class="nav-item-btn" id="btnNavRecovery" onclick="switchTab('recovery')">
        <i class="bi bi-currency-exchange"></i>
        <span>Recovery</span>
    </button>
    <?php endif; ?>
    <?php if ($mobCanReturnsView): ?>
    <button class="nav-item-btn" id="btnNavReturns" onclick="switchTab('returns')">
        <i class="bi bi-box-arrow-in-left"></i>
        <span>Returns</span>
    </button>
    <?php endif; ?>
    <?php if ($mobCanVerify): ?>
    <button class="nav-item-btn" id="btnNavVerify" onclick="switchTab('verify')">
        <i class="bi bi-shield-check"></i>
        <span><?= $mobCanReviewApprovals ? 'Approvals' : 'Verify' ?></span>
        <span class="nav-badge-count" id="navApprovalsBadge" style="display:none;">0</span>
    </button>
    <?php endif; ?>
    <?php if ($mobCanReportsView): ?>
    <button class="nav-item-btn" id="btnNavReports" onclick="switchTab('reports')">
        <i class="bi bi-bar-chart-line"></i>
        <span>Reports</span>
    </button>
    <?php endif; ?>
</nav>

<!-- ================================================================= -->
<!-- MODAL 1: SELECT CUSTOMER (ORDER BOOKING)                          -->
<!-- ================================================================= -->
<div class="modal-sheet" id="modalCustomerSheet">
    <div class="sheet-container">
        <div class="sheet-handle"></div>
        <div class="d-flex justify-content-between align-items-center mb-2">
            <h6 class="fw-bold mb-0">Select Customer / Shop</h6>
            <button type="button" class="btn-close" onclick="closeCustomerModal()"></button>
        </div>
        <input type="text" class="app-input" id="custSearchInput" placeholder="Search customer name, phone, or route..." oninput="filterCustomerList()">
        <div class="overflow-auto" style="max-height: 55vh;" id="customerListContainer">
            <div class="text-center py-4 text-muted">Loading customer directory...</div>
        </div>
    </div>
</div>

<!-- ================================================================= -->
<!-- MODAL: CUSTOMER FULL KHATA / LEDGER STATEMENT VIEWER              -->
<!-- ================================================================= -->
<div class="modal-sheet" id="modalCustomerLedgerSheet">
    <div class="sheet-container" style="max-height: 92vh; display:flex; flex-direction:column;">
        <div class="sheet-handle"></div>
        <div class="d-flex justify-content-between align-items-start mb-2">
            <div class="min-w-0">
                <h6 class="fw-bold mb-0 text-truncate" id="mdlLedgerShopName">Customer Ledger</h6>
                <small class="text-muted d-block text-truncate" id="mdlLedgerMeta">—</small>
            </div>
            <div class="d-flex align-items-center gap-1 flex-shrink-0">
                <button type="button" class="btn btn-xs btn-danger" onclick="exportMobileSingleLedgerPdf('download', this)" title="Download Customer Ledger PDF">
                    <i class="bi bi-file-earmark-pdf me-1"></i>PDF
                </button>
                <button type="button" class="btn btn-xs btn-outline-danger" onclick="exportMobileSingleLedgerPdf('share', this)" title="Share PDF">
                    <i class="bi bi-share"></i>
                </button>
                <a href="#" target="_blank" rel="noopener" class="btn btn-xs btn-outline-secondary d-none" id="mdlLedgerErpLink" title="Open Printable Statement">
                    <i class="bi bi-printer"></i>
                </a>
                <button type="button" class="btn-close" onclick="closeCustomerLedgerModal()"></button>
            </div>
        </div>

        <div class="row g-1 align-items-end mb-2">
            <div class="col-5">
                <label class="form-label mb-0 text-muted" style="font-size:10px;">From</label>
                <input type="date" class="form-control form-control-sm" id="mdlLedgerFromDate">
            </div>
            <div class="col-5">
                <label class="form-label mb-0 text-muted" style="font-size:10px;">To</label>
                <input type="date" class="form-control form-control-sm" id="mdlLedgerToDate">
            </div>
            <div class="col-2">
                <button type="button" class="btn btn-sm btn-primary w-100 px-1" onclick="reloadCustomerLedgerModal()">
                    <i class="bi bi-funnel"></i>
                </button>
            </div>
        </div>

        <div class="row g-1 text-center mb-2" style="font-size:11px;">
            <div class="col-3"><div class="p-1 bg-light rounded-2"><div class="text-muted" style="font-size:9px;">Opening</div><strong id="mdlLedgerOpening">Rs. 0</strong></div></div>
            <div class="col-3"><div class="p-1 bg-danger bg-opacity-10 rounded-2"><div class="text-muted" style="font-size:9px;">Billed (Dr)</div><strong class="text-danger" id="mdlLedgerDebit">Rs. 0</strong></div></div>
            <div class="col-3"><div class="p-1 bg-success bg-opacity-10 rounded-2"><div class="text-muted" style="font-size:9px;">Paid (Cr)</div><strong class="text-success" id="mdlLedgerCredit">Rs. 0</strong></div></div>
            <div class="col-3"><div class="p-1 bg-primary bg-opacity-10 rounded-2"><div class="text-muted" style="font-size:9px;">Live Bal</div><strong class="text-primary" id="mdlLedgerClosing">Rs. 0</strong></div></div>
        </div>

        <div class="overflow-auto flex-grow-1" style="max-height: 55vh;" id="mdlLedgerEntriesBody">
            <div class="text-center py-4 text-muted small">Loading khata entries...</div>
        </div>
    </div>
</div>

<?php if (function_exists('is_pharma_feature_enabled') && is_pharma_feature_enabled()): ?>
<!-- MODAL: PHARMA EXPIRY ALERTS & ANDROID NOTIFIER -->
<div class="modal-sheet" id="modalPharmaAlertsSheet">
    <div class="sheet-container" style="max-height: 90vh; display:flex; flex-direction:column;">
        <div class="sheet-handle"></div>
        <div class="d-flex justify-content-between align-items-center mb-2">
            <div>
                <h6 class="fw-bold mb-0 text-danger"><i class="bi bi-capsule-pill me-1"></i> Medicine Expiry Alerts</h6>
                <small class="text-muted" id="mdlPharmaAlertsSub">Expired &amp; near-expiry stock</small>
            </div>
            <div class="d-flex gap-1 align-items-center">
                <button type="button" class="btn btn-xs btn-warning text-dark fw-semibold" onclick="triggerPharmaPhoneNotification(true)" title="Send Android Notification Now">
                    <i class="bi bi-bell-fill me-1"></i>Notify
                </button>
                <button type="button" class="btn-close" onclick="closePharmaAlertsModal()"></button>
            </div>
        </div>
        <div class="overflow-auto flex-grow-1" style="max-height: 62vh;" id="mdlPharmaAlertsBody">
            <div class="text-center py-4 text-muted small">Loading expiry alerts...</div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- ================================================================= -->
<!-- MODAL 2: ORDER CART & CHECKOUT                                    -->
<!-- ================================================================= -->
<div class="modal-sheet" id="modalCartSheet">
    <div class="sheet-container">
        <div class="sheet-handle"></div>
        <div class="d-flex justify-content-between align-items-center mb-2">
            <h6 class="fw-bold mb-0"><i class="bi bi-cart4 text-success me-1"></i> Order Summary & Review</h6>
            <button type="button" class="btn-close" onclick="closeCartModal()"></button>
        </div>

        <div class="bg-light p-2 rounded-3 mb-2" style="font-size: 12px;">
            <div class="d-flex justify-content-between">
                <div><strong>Retailer:</strong> <span id="cartShopNameDisplay">-</span></div>
                <div><span class="badge <?= $appDefaultPricingMode === 'mrp' ? 'bg-success' : 'bg-primary' ?>" id="cartPricingTierBadge"><?= $appDefaultPricingMode === 'mrp' ? 'Retail / MRP Price' : 'Wholesale Price' ?></span></div>
            </div>
            <div class="d-flex justify-content-between mt-1">
                <div><strong>Current Balance:</strong> <span class="text-danger" id="cartShopBalDisplay">Rs. 0</span></div>
                <div id="cartSchemeNotice" style="display: none;"><span class="badge bg-warning text-dark"><i class="bi bi-gift-fill me-1"></i>Free Pcs Scheme Active</span></div>
            </div>
        </div>

        <!-- Discount Mechanism Bar in Cart Modal -->
        <div class="bg-light p-2 rounded-3 border mb-2" style="font-size: 12px;">
            <div class="d-flex justify-content-between align-items-center mb-1">
                <strong><i class="bi bi-percent text-danger me-1"></i> Discount Mechanism:</strong>
                <div class="btn-group btn-group-sm">
                    <input type="radio" class="btn-check" name="cart_discount_mode" id="cDiscItem" value="item_rate" checked onchange="setCartDiscountMode('item_rate')">
                    <label class="btn btn-outline-secondary btn-sm py-0 px-2" for="cDiscItem" style="font-size: 11px;">Per Item %</label>
                    <input type="radio" class="btn-check" name="cart_discount_mode" id="cDiscSubtotal" value="subtotal" onchange="setCartDiscountMode('subtotal')">
                    <label class="btn btn-outline-secondary btn-sm py-0 px-2" for="cDiscSubtotal" style="font-size: 11px;">Subtotal</label>
                </div>
            </div>
            <div id="cartSubtotalDiscRow" style="display: none;" class="pt-1 border-top mt-1">
                <div class="row g-2 align-items-center">
                    <div class="col-6">
                        <label class="small text-muted mb-0" style="font-size: 11px;">Disc %:</label>
                        <input type="number" step="0.01" min="0" max="100" class="form-control form-control-sm text-end" id="cartSubtotalPct" placeholder="0%" oninput="onCartSubtotalPctChange()">
                    </div>
                    <div class="col-6">
                        <label class="small text-muted mb-0" style="font-size: 11px;">Disc Rs:</label>
                        <input type="number" step="0.01" min="0" class="form-control form-control-sm text-end" id="cartSubtotalAmt" placeholder="0.00" oninput="onCartSubtotalAmtChange()">
                    </div>
                </div>
            </div>
        </div>

        <!-- Cart Items List -->
        <div id="cartItemsListContainer" style="max-height: 40vh; overflow-y: auto;" class="mb-3">
            <!-- Dynamic Cart Items -->
        </div>

        <!-- Totals Summary -->
        <div class="border-top pt-2 mb-3" style="font-size: 13px;">
            <div class="d-flex justify-content-between mb-1">
                <span>Total Cartons:</span>
                <strong id="cartSummaryCartons">0 Ctn</strong>
            </div>
            <div class="d-flex justify-content-between mb-1">
                <span>Total Units / Pieces:</span>
                <strong id="cartSummaryUnits">0 Pcs</strong>
            </div>
            <div class="d-flex justify-content-between mb-1 text-muted d-none" id="cartSummaryGrossRow">
                <span>Gross Amount:</span>
                <span id="cartSummaryGross">Rs. 0</span>
            </div>
            <div class="d-flex justify-content-between mb-1 text-danger d-none" id="cartSummaryDiscountRow">
                <span>Total Discount:</span>
                <strong id="cartSummaryDiscount">- Rs. 0</strong>
            </div>
            <div class="d-flex justify-content-between mb-1 fs-6 fw-bold border-top pt-1 text-success">
                <span>Net Order Total:</span>
                <span id="cartSummaryTotal">Rs. 0</span>
            </div>
        </div>

        <div class="mb-3">
            <label class="form-label small fw-bold">Remarks / Notes:</label>
            <input type="text" class="app-input mb-0" id="cartRemarksInput" placeholder="Optional delivery instructions...">
        </div>

        <button class="btn-app-success" id="btnPlaceOrder" onclick="submitOrderBooking()">
            <i class="bi bi-check-circle me-1"></i> Confirm & Place Order
        </button>
    </div>
</div>

<!-- ================================================================= -->
<!-- MODAL 3: RECORD DELIVERY & CASH (DELIVERY RUN)                    -->
<!-- ================================================================= -->
<div class="modal-sheet" id="modalDeliveryEntrySheet">
    <div class="sheet-container">
        <div class="sheet-handle"></div>
        <div class="d-flex justify-content-between align-items-center mb-2">
            <h6 class="fw-bold mb-0"><i class="bi bi-cash-stack text-success me-1"></i> Record Delivery & Collection</h6>
            <button type="button" class="btn-close" onclick="closeDeliveryEntryModal()"></button>
        </div>

        <input type="hidden" id="entryRunBillId" value="">
        <input type="hidden" id="entryInvoiceId" value="">
        <input type="hidden" id="entryCustomerId" value="">

        <div class="bg-light p-2 rounded-3 mb-3" style="font-size: 12px;">
            <div class="fw-bold fs-6 text-dark" id="entryShopName">-</div>
            <div class="d-flex justify-content-between mt-1">
                <span>Invoice #: <strong id="entryBillNo">-</strong></span>
                <span>Bill Amount: <strong class="text-primary" id="entryBillAmount">Rs. 0</strong></span>
            </div>
            <div class="d-flex justify-content-between mt-1">
                <span>Previous Balance: <strong class="text-danger" id="entryPrevBal">Rs. 0</strong></span>
                <span>Total Due: <strong class="text-dark" id="entryTotalDue">Rs. 0</strong></span>
            </div>
        </div>

        <div class="mb-2">
            <label class="form-label small fw-bold text-success">Cash Received:</label>
            <input type="number" step="0.01" class="app-input fs-5 fw-bold text-success" id="entryCashInput" placeholder="0.00" oninput="calculateRemainingCredit()">
            <div class="alert alert-success py-1 px-2 small mb-0 d-none" id="entryExcessBox" style="font-size:11px;">
                <i class="bi bi-piggy-bank me-1"></i> <span id="entryExcessText"></span>
            </div>
        </div>

        <div class="mb-2">
            <label class="form-label small fw-bold text-warning">Returns Value:</label>
            <div class="input-group">
                <input type="number" step="0.01" class="form-control" id="entryReturnInput" placeholder="0.00" oninput="calculateRemainingCredit()">
                <?php if ($mobCanReturnsCreate): ?>
                <button class="btn btn-outline-warning text-dark" type="button" onclick="openBillReturnPicker()">
                    <i class="bi bi-plus-circle"></i> Add Return Items
                </button>
                <?php endif; ?>
            </div>
            <small class="text-muted" id="entryReturnSummary">No return items recorded</small>
        </div>

        <div class="mb-2">
            <label class="form-label small fw-bold text-primary">Remaining Credit / Balance:</label>
            <input type="number" step="0.01" class="app-input fs-6 fw-bold text-primary" id="entryCreditInput" placeholder="0.00">
        </div>

        <div class="mb-2">
            <label class="form-label small fw-bold">Delivery Status:</label>
            <select class="form-select form-select-sm" id="entryStatusSelect">
                <option value="delivered">Delivered (Full Delivery)</option>
                <option value="partial">Partial Delivery</option>
                <option value="refused">Refused / Not Delivered</option>
            </select>
        </div>

        <div class="mb-3">
            <label class="form-label small fw-bold">Remarks / Reason:</label>
            <input type="text" class="app-input mb-0" id="entryRemarksInput" placeholder="Notes or remarks...">
        </div>

        <button class="btn-app-primary" onclick="saveDeliveryBillEntry()">
            <i class="bi bi-save me-1"></i> Save Delivery & Collection
        </button>
    </div>
</div>

<!-- ================================================================= -->
<!-- MODAL 4: ON-THE-SPOT RETURN PICKER                                -->
<!-- ================================================================= -->
<div class="modal-sheet" id="modalReturnPickerSheet">
    <div class="sheet-container">
        <div class="sheet-handle"></div>
        <div class="d-flex justify-content-between align-items-center mb-2">
            <h6 class="fw-bold mb-0"><i class="bi bi-box-seam text-warning me-1"></i> Field Stock Return Entry</h6>
            <button type="button" class="btn-close" onclick="closeReturnPickerModal()"></button>
        </div>

        <div class="mb-2 d-none" id="retBillSelectWrap">
            <label class="form-label small fw-bold">Select Delivery Bill / Shop:</label>
            <select class="form-select form-select-sm" id="retBillSelect">
                <option value="">Select Delivery Bill...</option>
            </select>
        </div>

        <div class="mb-2">
            <label class="form-label small fw-bold">Select Product:</label>
            <select class="form-select form-select-sm" id="retProductSelect" onchange="onReturnProductChanged()">
                <option value="">Select Product...</option>
            </select>
        </div>

        <div class="row g-2 mb-2">
            <div class="col-4">
                <label class="form-label small">Carton (Ctn):</label>
                <input type="number" step="1" min="0" class="form-control form-control-sm" id="retCartonQty" value="0" oninput="calculateReturnItemTotal()">
            </div>
            <div class="col-4">
                <label class="form-label small">Pack:</label>
                <input type="number" step="1" min="0" class="form-control form-control-sm" id="retPackQty" value="0" oninput="calculateReturnItemTotal()">
            </div>
            <div class="col-4">
                <label class="form-label small">Pieces (Pcs):</label>
                <input type="number" step="1" min="0" class="form-control form-control-sm" id="retPcsQty" value="0" oninput="calculateReturnItemTotal()">
            </div>
        </div>

        <div class="row g-2 mb-2">
            <div class="col-7">
                <label class="form-label small">Condition:</label>
                <select class="form-select form-select-sm" id="retCondition">
                    <option value="saleable">Saleable Stock</option>
                    <option value="damaged">Damaged / Broken</option>
                    <option value="expired">Expired Stock</option>
                </select>
            </div>
            <div class="col-5">
                <label class="form-label small">Return Amount:</label>
                <input type="number" step="0.01" class="form-control form-control-sm fw-bold text-warning" id="retItemAmount" value="0.00" readonly>
            </div>
        </div>

        <div class="mb-3">
            <label class="form-label small">Return Reason:</label>
            <input type="text" class="app-input mb-0" id="retReason" placeholder="e.g., Retailer returned excess stock...">
        </div>

        <button class="btn-app-success" onclick="commitReturnItem()">
            <i class="bi bi-plus-circle me-1"></i> Add to Return List
        </button>
    </div>
</div>

<!-- ================================================================= -->
<!-- MODAL 5: RECORD FIELD RECOVERY / EXTRA PAYMENT                    -->
<!-- ================================================================= -->
<div class="modal-sheet" id="modalRecoverySheet">
    <div class="sheet-container">
        <div class="sheet-handle"></div>
        <div class="d-flex justify-content-between align-items-center mb-2">
            <h6 class="fw-bold mb-0"><i class="bi bi-currency-exchange text-success me-1"></i> Collect Customer Payment</h6>
            <button type="button" class="btn-close" onclick="closeRecoveryModal()"></button>
        </div>

        <div class="mb-2">
            <label class="form-label small fw-bold">Select Customer / Shop:</label>
            <select class="form-select form-select-sm" id="recModalCustomerId" onchange="onRecoveryCustomerChanged()">
                <option value="">Select Customer...</option>
            </select>
        </div>

        <div class="bg-light p-2 rounded-3 mb-2 d-flex justify-content-between align-items-center" style="font-size:12px;">
            <span>Current Udhaar Balance:</span>
            <strong class="text-danger fs-6" id="recModalCurrentBal">Rs. 0</strong>
        </div>

        <div class="row g-2 mb-2">
            <div class="col-7">
                <label class="form-label small fw-bold text-success">Amount Collected (Rs.):</label>
                <input type="number" step="0.01" min="0" class="form-control form-control-sm fs-5 fw-bold text-success" id="recModalAmount" placeholder="0.00" oninput="updateRecoveryPreview()">
            </div>
            <div class="col-5">
                <label class="form-label small fw-bold text-muted">Discount (Rs.):</label>
                <input type="number" step="0.01" min="0" class="form-control form-control-sm" id="recModalDiscount" value="0" oninput="updateRecoveryPreview()">
            </div>
        </div>

        <div class="row g-2 mb-2">
            <div class="col-6">
                <label class="form-label small fw-bold">Payment Mode:</label>
                <select class="form-select form-select-sm" id="recModalMode">
                    <option value="cash">Cash</option>
                    <option value="bank_transfer">Bank Transfer</option>
                    <option value="online">Online / Wallet</option>
                    <option value="cheque">Cheque</option>
                </select>
            </div>
            <div class="col-6">
                <label class="form-label small fw-bold">Collection Date:</label>
                <input type="date" class="form-control form-control-sm" id="recModalDate" value="<?= date('Y-m-d') ?>">
            </div>
        </div>

        <div class="row g-2 mb-2">
            <div class="col-6">
                <label class="form-label small">Reference / Slip #:</label>
                <input type="text" class="form-control form-control-sm" id="recModalRefNo" placeholder="Optional slip #">
            </div>
            <div class="col-6" id="recModalAccWrap" style="display:none;">
                <label class="form-label small">Deposit Account:</label>
                <select class="form-select form-select-sm" id="recModalAccountId">
                    <option value="0">Default Cash/Bank</option>
                </select>
            </div>
        </div>

        <div class="mb-2">
            <label class="form-label small">Remarks / Notes:</label>
            <input type="text" class="app-input mb-1" id="recModalNotes" placeholder="e.g., Old market recovery received...">
        </div>

        <div class="alert alert-info py-1 px-2 small mb-2" id="recModalPreviewText" style="font-size:11px;">
            Expected Balance After Head Office Approval: <strong>Rs. 0</strong>
        </div>

        <button class="btn-app-success" onclick="submitFieldRecovery()">
            <i class="bi bi-send-check me-1"></i> Submit Recovery for Approval
        </button>
    </div>
</div>

<script>
/**
 * DMS Mobile App JavaScript Controller (English)
 */
window.APP_CONFIG = {
    appUrl: "<?= APP_URL ?>",
    apiUrl: "<?= APP_URL ?>/modules/app/api.php",
    currency: "Rs.",
    userId: <?= (int)$activeUser['id'] ?>,
    permissions: <?= json_encode($mobilePermissionsPayload) ?>
};
<?php $appDefaultPricingMode = $appDefaultPricingMode ?? get_default_pricing_mode(); ?>

// Global App State
let APP_STATE = {
    salesmen: [],
    bookers: [],
    areas: [],
    accounts: [],
    categories: [],
    products: [],
    customers: [],
    debtorCustomers: [],
    fieldRecoveries: [],
    pendingApprovals: { handovers: [], recoveries: [] },
    activeSalesmanId: 0,
    activeBookerId: 0,
    selectedCustomerId: 0,
    selectedCustomer: null,
    pricingMode: <?= json_encode($appDefaultPricingMode) ?>, // 'wholesale' or 'mrp'
    freeLoosePieces: 0,        // 0 or 1 (Trade Scheme)
    discountMode: 'item_rate', // 'item_rate' or 'subtotal'
    subtotalDiscountPercent: 0,
    subtotalDiscountAmount: 0,
    cart: {}, // productId => { carton_qty, pack_qty, pcs_qty, discount_percent }
    deliveryRuns: [],
    activeRunId: 0,
    fieldReturns: [],
    tempReturnItems: []
};

function escHtml(val) {
    return String(val ?? '').replace(/[&<>"']/g, s => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[s]));
}

function fmtRs(val) {
    return 'Rs. ' + Number(val || 0).toLocaleString(undefined, { maximumFractionDigits: 2 });
}

// Initialize App on DOM Load
document.addEventListener('DOMContentLoaded', async () => {
    const P = APP_CONFIG.permissions || {};
    await fetchInitialData();
    if (P.home_kpis) await loadDailySummary();
    if (P.delivery_view || P.verify_cashier) await loadDeliveryRuns();
    if (P.returns_view) await loadFieldReturns();
    if (P.booker_analytics) await loadBookerDashboard();
    if (P.recovery_view) await loadDebtorCustomers();
    if (P.review_approvals) await loadPendingApprovalsQueue();
    if (P.reports_view) await loadAdminReports();
    <?php if (function_exists('is_pharma_feature_enabled') && is_pharma_feature_enabled()): ?>
    await loadMobilePharmaAlerts();
    <?php endif; ?>
});

// Toast Helper
function showToast(msg) {
    const toast = document.getElementById('appToast');
    toast.innerText = msg;
    toast.style.display = 'block';
    setTimeout(() => { toast.style.display = 'none'; }, 3200);
}

// Tab Switching
function switchTab(tabId) {
    const targetTab = document.getElementById('tab-' + tabId);
    if (!targetTab) {
        if (tabId !== 'home') {
            showToast('You do not have access to this section.');
            return switchTab('home');
        }
        return;
    }

    document.querySelectorAll('.tab-pane').forEach(el => el.classList.remove('active'));
    document.querySelectorAll('.nav-item-btn').forEach(el => el.classList.remove('active'));

    targetTab.classList.add('active');

    const btnNav = document.getElementById('btnNav' + capitalizeFirst(tabId));
    if (btnNav) btnNav.classList.add('active');

    window.scrollTo({ top: 0, behavior: 'smooth' });

    if (tabId === 'delivery') {
        loadDeliveryRuns();
    } else if (tabId === 'ledger') {
        loadLedgerDirectory();
    } else if (tabId === 'returns') {
        loadFieldReturns();
    } else if (tabId === 'verify') {
        loadVerifyData();
    } else if (tabId === 'bookerstats') {
        loadBookerDashboard();
    } else if (tabId === 'recovery') {
        loadDebtorCustomers();
        loadFieldRecoveries();
    } else if (tabId === 'reports') {
        loadAdminReports();
    }
}

function capitalizeFirst(str) {
    return str.charAt(0).toUpperCase() + str.slice(1);
}

// -----------------------------------------------------------------
// 1. INITIAL DATA FETCH
// -----------------------------------------------------------------
async function fetchInitialData() {
    try {
        const res = await fetch(APP_CONFIG.apiUrl + '?action=init');
        const json = await res.json();
        if (json.success) {
            APP_STATE.salesmen   = json.data.salesmen || [];
            APP_STATE.bookers    = json.data.bookers || [];
            APP_STATE.areas      = json.data.areas || [];
            APP_STATE.accounts   = json.data.accounts || [];
            APP_STATE.categories = json.data.categories || [];
            APP_STATE.products   = json.data.products || [];

            APP_STATE.activeSalesmanId = parseInt(json.data.assigned_salesman_id) || parseInt(json.data.default_salesman_id) || 0;
            APP_STATE.activeBookerId   = parseInt(json.data.assigned_booker_id) || parseInt(json.data.default_booker_id) || 0;

            if (document.getElementById('loggedStaffName')) {
                document.getElementById('loggedStaffName').textContent = json.data.staff_name || json.data.user.full_name;
            }
            if (document.getElementById('loggedStaffRole')) {
                document.getElementById('loggedStaffRole').textContent = json.data.staff_role || 'Field Staff';
            }

            // Populate route area dropdown & booker dropdown & liquid accounts dropdown
            const areaSel = document.getElementById('recAreaFilter');
            if (areaSel && APP_STATE.areas.length) {
                areaSel.innerHTML = '<option value="0">All Routes</option>' + APP_STATE.areas.map(a => `<option value="${a.id}">${escHtml(a.area_name)}</option>`).join('');
            }
            const ledgerAreaSel = document.getElementById('ledgerAreaFilter');
            if (ledgerAreaSel && APP_STATE.areas.length) {
                ledgerAreaSel.innerHTML = '<option value="0">All Areas</option>' + APP_STATE.areas.map(a => `<option value="${a.id}">${escHtml(a.area_name)}</option>`).join('');
            }
            const bkSel = document.getElementById('bkStaffFilter');
            if (bkSel && APP_STATE.bookers.length) {
                bkSel.innerHTML = '<option value="0">-- All Order Bookers --</option>' + APP_STATE.bookers.map(b => `<option value="${b.id}">${escHtml(b.booker_name)}</option>`).join('');
            }
            const recAccSel = document.getElementById('recModalAccountId');
            if (recAccSel && APP_STATE.accounts.length) {
                recAccSel.innerHTML = '<option value="0">Auto (Cash/Bank)</option>' + APP_STATE.accounts.map(ac => `<option value="${ac.id}">${escHtml(ac.account_code + ' - ' + ac.account_name)}</option>`).join('');
            }

            updateSalesmanDisplay(json.data.staff_name, json.data.staff_vehicle, json.data.is_booker_scoped);
            if (APP_CONFIG.permissions && APP_CONFIG.permissions.order_book) {
                renderCategories();
                renderProducts();
                await fetchCustomers();
            }
            if (APP_CONFIG.permissions && APP_CONFIG.permissions.customer_ledger) {
                loadLedgerDirectory();
            }
        }
    } catch (err) {
        console.error("Error loading initial data", err);
        showToast("Error loading initial application data.");
    }
}

function updateSalesmanDisplay(name, vehicle, isBookerScoped = false) {
    if (name) {
        document.getElementById('welcomeSalesmanName').textContent = name;
        if (isBookerScoped) {
            document.getElementById('welcomeSubText').textContent = 'Linked customer balances & khata statement.';
        } else {
            document.getElementById('welcomeSubText').textContent = vehicle
                ? 'Vehicle: ' + vehicle + ' • Field sales & delivery active.'
                : 'Field sales & delivery active.';
        }
    }
}

// -----------------------------------------------------------------
// 2. DAILY SUMMARY KPIS
// -----------------------------------------------------------------
async function loadDailySummary() {
    try {
        const res = await fetch(`${APP_CONFIG.apiUrl}?action=daily_summary&salesman_id=${APP_STATE.activeSalesmanId}`);
        const json = await res.json();
        if (json.success) {
            const d = json.data;
            const ordCnt = parseInt(d.orders_count) || 0;
            const retCnt = parseInt(d.pending_returns) || 0;
            if (document.getElementById('statOrdersCount')) document.getElementById('statOrdersCount').textContent = `${ordCnt} ${ordCnt === 1 ? 'Order' : 'Orders'}`;
            if (document.getElementById('statOrdersAmt')) document.getElementById('statOrdersAmt').textContent = 'Rs. ' + Number(d.orders_amount).toLocaleString();
            if (document.getElementById('statCashColl')) document.getElementById('statCashColl').textContent = 'Rs. ' + Number(d.cash_collected).toLocaleString();
            if (document.getElementById('statDeliveredStops')) document.getElementById('statDeliveredStops').textContent = `${d.delivered_bills} / ${d.total_bills}`;

            const pct = d.total_bills > 0 ? Math.round((d.delivered_bills / d.total_bills) * 100) : 0;
            if (document.getElementById('statDeliveredPct')) document.getElementById('statDeliveredPct').textContent = pct + '% Completed';
            if (document.getElementById('statPendingReturns')) document.getElementById('statPendingReturns').textContent = `${retCnt} ${retCnt === 1 ? 'Item' : 'Items'}`;
            if (document.getElementById('statMarketCredit')) document.getElementById('statMarketCredit').textContent = fmtRs(d.market_credit);
            if (document.getElementById('statLedgerMarketCredit')) document.getElementById('statLedgerMarketCredit').textContent = fmtRs(d.market_credit);
            if (document.getElementById('statAssignedCustCount')) {
                const ac = parseInt(d.assigned_customers_count) || 0;
                const dc = parseInt(d.debtor_customers_count) || 0;
                document.getElementById('statAssignedCustCount').textContent = `${ac} Shops (${dc} Dr)`;
            }
            if (document.getElementById('statExcessSub') && Number(d.excess_collected) > 0) {
                document.getElementById('statExcessSub').textContent = `Incl. ${fmtRs(d.excess_collected)} Ledger Recovery`;
            }
            if (document.getElementById('statRecoveryAmt')) document.getElementById('statRecoveryAmt').textContent = fmtRs(d.recovery_amount);
            if (document.getElementById('statRecoveryPending')) {
                const pc = parseInt(d.recovery_pending_count) || 0;
                document.getElementById('statRecoveryPending').textContent = `${pc} Pending Approval`;
            }
            const paCnt = parseInt(d.pending_approvals_count) || 0;
            if (document.getElementById('statPendingApprovals')) document.getElementById('statPendingApprovals').textContent = `${paCnt} Pending`;
            ['navApprovalsBadge', 'verifyApprovalsBadge'].forEach(bid => {
                const el = document.getElementById(bid);
                if (el) {
                    el.textContent = paCnt;
                    el.style.display = paCnt > 0 ? 'inline-block' : 'none';
                }
            });
        }
    } catch (err) {
        console.error(err);
    }
}

// -----------------------------------------------------------------
// 3. CUSTOMER SELECTION & MODAL
// -----------------------------------------------------------------
async function fetchCustomers() {
    try {
        const res = await fetch(APP_CONFIG.apiUrl + '?action=customers');
        const json = await res.json();
        if (json.success) {
            APP_STATE.customers = json.data;
            renderCustomerList(APP_STATE.customers);
            if (APP_STATE.customers.length > 0 && !APP_STATE.selectedCustomerId) {
                selectCustomer(APP_STATE.customers[0]);
            }
        }
    } catch (err) {
        console.error(err);
    }
}

function openCustomerModal() {
    const searchInput = document.getElementById('custSearchInput');
    if (searchInput) searchInput.value = '';
    renderCustomerList(APP_STATE.customers || []);
    document.getElementById('modalCustomerSheet').classList.add('show');
    if (searchInput) searchInput.focus();
}

function closeCustomerModal() {
    document.getElementById('modalCustomerSheet').classList.remove('show');
}

function filterCustomerList() {
    const q = (document.getElementById('custSearchInput').value || '').trim().toLowerCase();
    const filtered = (APP_STATE.customers || []).filter(c => 
        (c.shop_name && c.shop_name.toLowerCase().includes(q)) ||
        (c.owner_name && c.owner_name.toLowerCase().includes(q)) ||
        (c.area_name && c.area_name.toLowerCase().includes(q)) ||
        (c.customer_code && c.customer_code.toLowerCase().includes(q)) ||
        (c.phone && c.phone.includes(q))
    );
    renderCustomerList(filtered);
}

function renderCustomerList(list) {
    const container = document.getElementById('customerListContainer');
    if (!list || list.length === 0) {
        container.innerHTML = '<div class="text-center py-4 text-muted">No customers found.</div>';
        return;
    }

    container.innerHTML = list.map(c => `
        <div class="p-3 border-bottom d-flex justify-content-between align-items-center" style="cursor: pointer;" onclick="selectCustomerById(${c.id})">
            <div>
                <div class="fw-bold">${c.shop_name}</div>
                <small class="text-muted">${c.owner_name ? c.owner_name + ' • ' : ''}${c.area_name || ''}</small>
            </div>
            <div class="text-end">
                <span class="badge ${parseFloat(c.current_balance) > 0 ? 'bg-danger' : 'bg-success'}">
                    Rs. ${Number(c.current_balance).toLocaleString()}
                </span>
            </div>
        </div>
    `).join('');
}

function selectCustomerById(id) {
    const c = APP_STATE.customers.find(item => item.id == id);
    if (c) selectCustomer(c);
    closeCustomerModal();
}

function selectCustomer(c) {
    APP_STATE.selectedCustomerId = c.id;
    APP_STATE.selectedCustomer = c;
    document.getElementById('currentShopName').textContent = c.shop_name;
    document.getElementById('currentShopRoute').textContent = (c.area_name || '-') + (c.phone ? ' • ' + c.phone : '');
    document.getElementById('currentShopBal').textContent = 'Rs. ' + Number(c.current_balance).toLocaleString();
    document.getElementById('currentShopLimit').textContent = 'Rs. ' + Number(c.credit_limit || 0).toLocaleString();

    document.getElementById('cartShopNameDisplay').textContent = c.shop_name;
    document.getElementById('cartShopBalDisplay').textContent = 'Rs. ' + Number(c.current_balance).toLocaleString();

    const discNotice = document.getElementById('custDiscountNotice');
    const discNoticeVal = document.getElementById('custDiscountNoticeVal');
    const defaultDisc = parseFloat(c.default_discount_percent) || 0;
    if (defaultDisc > 0) {
        if (discNotice) discNotice.style.display = 'block';
        if (discNoticeVal) discNoticeVal.textContent = defaultDisc + '% Default Retailer Discount Active';
        // Prefill default discount on existing cart items if item has no discount
        Object.keys(APP_STATE.cart).forEach(pid => {
            if (!APP_STATE.cart[pid].discount_percent) {
                APP_STATE.cart[pid].discount_percent = defaultDisc;
            }
        });
    } else {
        if (discNotice) discNotice.style.display = 'none';
    }
}

// -----------------------------------------------------------------
// 4. ORDER BOOKING & PRODUCT CARDS
// -----------------------------------------------------------------
function getProductRates(p, mode) {
    mode = mode || APP_STATE.pricingMode || 'wholesale';
    const packsPerCtn = parseFloat(p.packs_per_ctn) > 0 ? parseFloat(p.packs_per_ctn) : (parseFloat(p.carton_qty) > 0 ? parseFloat(p.carton_qty) : 1);
    const pcsPerPack  = parseFloat(p.pcs_per_pack) > 0 ? parseFloat(p.pcs_per_pack) : (parseFloat(p.pack_qty) > 0 ? parseFloat(p.pack_qty) : 1);
    const pcsPerCtn   = parseFloat(p.pcs_per_ctn) > 0 ? parseFloat(p.pcs_per_ctn) : (packsPerCtn * pcsPerPack);

    if (mode === 'mrp') {
        const mrpCarton = parseFloat(p.mrp_carton_rate) > 0 
            ? parseFloat(p.mrp_carton_rate) 
            : (parseFloat(p.retail_carton_rate) > 0 ? parseFloat(p.retail_carton_rate) : (parseFloat(p.retail_rate) > 0 ? parseFloat(p.retail_rate) : (parseFloat(p.carton_rate) || parseFloat(p.wholesale_rate) || 0)));
        const mrpPack   = packsPerCtn > 0 ? (mrpCarton / packsPerCtn) : mrpCarton;
        const mrpPiece  = parseFloat(p.mrp_piece_rate) > 0 
            ? parseFloat(p.mrp_piece_rate) 
            : (parseFloat(p.retail_piece_rate) > 0 ? parseFloat(p.retail_piece_rate) : (pcsPerCtn > 0 ? mrpCarton / pcsPerCtn : mrpCarton));
        return {
            carton_rate: mrpCarton,
            pack_rate: mrpPack,
            piece_rate: mrpPiece,
            packs_per_ctn: packsPerCtn,
            pcs_per_pack: pcsPerPack,
            pcs_per_ctn: pcsPerCtn
        };
    } else {
        const wsCarton  = parseFloat(p.wholesale_carton_rate) > 0 
            ? parseFloat(p.wholesale_carton_rate) 
            : (parseFloat(p.carton_rate) > 0 ? parseFloat(p.carton_rate) : (parseFloat(p.wholesale_rate) || 0));
        const wsPack    = packsPerCtn > 0 ? (wsCarton / packsPerCtn) : wsCarton;
        const wsPiece   = parseFloat(p.wholesale_piece_rate) > 0 
            ? parseFloat(p.wholesale_piece_rate) 
            : (parseFloat(p.piece_rate) > 0 ? parseFloat(p.piece_rate) : (pcsPerCtn > 0 ? wsCarton / pcsPerCtn : wsCarton));
        return {
            carton_rate: wsCarton,
            pack_rate: wsPack,
            piece_rate: wsPiece,
            packs_per_ctn: packsPerCtn,
            pcs_per_pack: pcsPerPack,
            pcs_per_ctn: pcsPerCtn
        };
    }
}

function setAppPricingMode(mode) {
    APP_STATE.pricingMode = mode === 'mrp' ? 'mrp' : 'wholesale';
    const tierBadge = document.getElementById('cartPricingTierBadge');
    if (tierBadge) {
        tierBadge.textContent = APP_STATE.pricingMode === 'mrp' ? 'Retail / MRP Price' : 'Wholesale Price';
        tierBadge.className = APP_STATE.pricingMode === 'mrp' ? 'badge bg-success' : 'badge bg-primary';
    }
    renderProducts();
    updateCartBar();
    renderCartModalItems();
}

function onAppFreeLooseToggle() {
    const chk = document.getElementById('appFreeLooseToggle');
    APP_STATE.freeLoosePieces = chk && chk.checked ? 1 : 0;
    const pill = document.getElementById('schemeActivePill');
    if (pill) pill.style.display = APP_STATE.freeLoosePieces ? 'inline-block' : 'none';
    const notice = document.getElementById('cartSchemeNotice');
    if (notice) notice.style.display = APP_STATE.freeLoosePieces ? 'block' : 'none';
    renderProducts();
    updateCartBar();
    renderCartModalItems();
}

function setCartDiscountMode(mode) {
    APP_STATE.discountMode = mode === 'subtotal' ? 'subtotal' : 'item_rate';
    const subRow = document.getElementById('cartSubtotalDiscRow');
    if (subRow) subRow.style.display = APP_STATE.discountMode === 'subtotal' ? 'block' : 'none';
    updateCartBar();
    renderCartModalItems();
}

function onCartSubtotalPctChange() {
    if (APP_STATE.discountMode !== 'subtotal') return;
    const pct = parseFloat(document.getElementById('cartSubtotalPct').value) || 0;
    APP_STATE.subtotalDiscountPercent = pct;
    const totals = calculateCartTotals();
    const amt = Math.round(((totals.gross * pct) / 100) * 100) / 100;
    APP_STATE.subtotalDiscountAmount = amt;
    const amtInput = document.getElementById('cartSubtotalAmt');
    if (amtInput && document.activeElement !== amtInput) {
        amtInput.value = amt > 0 ? amt.toFixed(2) : '';
    }
    renderCartTotalsOnly();
}

function onCartSubtotalAmtChange() {
    if (APP_STATE.discountMode !== 'subtotal') return;
    const amt = parseFloat(document.getElementById('cartSubtotalAmt').value) || 0;
    APP_STATE.subtotalDiscountAmount = amt;
    const totals = calculateCartTotals();
    const pct = totals.gross > 0 ? Math.round(((amt / totals.gross) * 100) * 100) / 100 : 0;
    APP_STATE.subtotalDiscountPercent = pct;
    const pctInput = document.getElementById('cartSubtotalPct');
    if (pctInput && document.activeElement !== pctInput) {
        pctInput.value = pct > 0 ? pct.toFixed(2) : '';
    }
    renderCartTotalsOnly();
}

function updateItemDiscount(productId, discPct) {
    if (APP_STATE.cart[productId]) {
        APP_STATE.cart[productId].discount_percent = Math.max(0, Math.min(100, parseFloat(discPct) || 0));
        updateCartBar();
        renderCartModalItems();
    }
}

function calculateItemLine(p, item) {
    const rates = getProductRates(p, APP_STATE.pricingMode);
    const ctn = parseFloat(item.carton_qty) || 0;
    const pck = parseFloat(item.pack_qty) || 0;
    const pcs = parseFloat(item.pcs_qty) || 0;

    const totalPieces = (ctn * rates.pcs_per_ctn) + (pck * rates.pcs_per_pack) + pcs;
    const effectivePcs = APP_STATE.freeLoosePieces === 1 ? 0 : pcs;
    const billablePieces = (ctn * rates.pcs_per_ctn) + (pck * rates.pcs_per_pack) + effectivePcs;
    const cartonEquiv = ctn + (pck / rates.packs_per_ctn) + (effectivePcs / rates.pcs_per_ctn);
    const lineGross = Math.round(cartonEquiv * rates.carton_rate * 100) / 100;

    let lineDiscount = 0;
    if (APP_STATE.discountMode === 'item_rate') {
        const dPct = parseFloat(item.discount_percent) || 0;
        lineDiscount = Math.round((lineGross * (dPct / 100)) * 100) / 100;
    }
    const lineNet = Math.max(0, lineGross - lineDiscount);

    return {
        rates,
        ctn,
        pck,
        pcs,
        totalPieces,
        effectivePcs,
        billablePieces,
        cartonEquiv: ctn + (pck / rates.packs_per_ctn) + (pcs / rates.pcs_per_ctn),
        lineGross,
        lineDiscount,
        lineNet
    };
}

function calculateCartTotals() {
    let gross = 0;
    let itemDiscounts = 0;
    let totalCartons = 0;
    let totalPieces = 0;
    const keys = Object.keys(APP_STATE.cart);

    keys.forEach(pid => {
        const p = APP_STATE.products.find(item => item.id == pid);
        if (p) {
            const line = calculateItemLine(p, APP_STATE.cart[pid]);
            gross += line.lineGross;
            itemDiscounts += line.lineDiscount;
            totalCartons += line.cartonEquiv;
            totalPieces += line.totalPieces;
        }
    });

    let totalDiscount = 0;
    if (APP_STATE.discountMode === 'subtotal') {
        if (APP_STATE.subtotalDiscountAmount > 0) {
            totalDiscount = Math.min(gross, APP_STATE.subtotalDiscountAmount);
        } else if (APP_STATE.subtotalDiscountPercent > 0) {
            totalDiscount = Math.round((gross * (APP_STATE.subtotalDiscountPercent / 100)) * 100) / 100;
        }
    } else {
        totalDiscount = itemDiscounts;
    }

    const net = Math.max(0, Math.round((gross - totalDiscount) * 100) / 100);

    return {
        gross,
        totalDiscount,
        net,
        totalCartons,
        totalPieces,
        itemCount: keys.length
    };
}

function renderCategories() {
    const container = document.getElementById('categoryPills');
    container.innerHTML = '<div class="cat-pill active" onclick="filterByCategory(0, this)">All Categories</div>';
    APP_STATE.categories.forEach(cat => {
        const pill = document.createElement('div');
        pill.className = 'cat-pill';
        pill.textContent = cat.category_name;
        pill.onclick = () => filterByCategory(cat.id, pill);
        container.appendChild(pill);
    });
}

let activeCatId = 0;
function filterByCategory(catId, el) {
    activeCatId = catId;
    document.querySelectorAll('.cat-pill').forEach(p => p.classList.remove('active'));
    el.classList.add('active');
    renderProducts();
}

function filterProducts() {
    renderProducts();
}

function renderProducts() {
    const container = document.getElementById('productListContainer');
    const q = document.getElementById('prodSearchInput').value.toLowerCase();

    const filtered = APP_STATE.products.filter(p => {
        const matchCat = (activeCatId === 0 || p.category_id == activeCatId);
        const matchSearch = (!q || p.product_name.toLowerCase().includes(q) || (p.barcode && p.barcode.includes(q)) || (p.product_code && p.product_code.toLowerCase().includes(q)));
        return matchCat && matchSearch;
    });

    if (filtered.length === 0) {
        container.innerHTML = '<div class="text-center py-4 text-muted">No products found matching criteria.</div>';
        return;
    }

    container.innerHTML = filtered.map(p => {
        const defaultDisc = APP_STATE.selectedCustomer ? (parseFloat(APP_STATE.selectedCustomer.default_discount_percent) || 0) : 0;
        const cartItem = APP_STATE.cart[p.id] || { carton_qty: 0, pack_qty: 0, pcs_qty: 0, discount_percent: defaultDisc };
        const hasStock = p.saleable_qty > 0;
        const rates = getProductRates(p, APP_STATE.pricingMode);
        const hasPacks = rates.packs_per_ctn > 1;
        const isSchemeActive = APP_STATE.freeLoosePieces === 1;

        // Ratio & packing label
        let packingLabel = `${rates.pcs_per_ctn} Pcs/Ctn`;
        if (hasPacks) {
            packingLabel = `1 Ctn = ${rates.packs_per_ctn} Pks • 1 Pk = ${rates.pcs_per_pack} Pcs (${rates.pcs_per_ctn} Pcs/Ctn)`;
        } else {
            packingLabel = `1 Ctn = ${rates.pcs_per_ctn} Pcs`;
        }

        const line = calculateItemLine(p, cartItem);
        const itemHasQty = (cartItem.carton_qty > 0 || cartItem.pack_qty > 0 || cartItem.pcs_qty > 0);

        return `
            <div class="prod-card">
                <div class="prod-header">
                    <div>
                        <div class="prod-title">${p.product_name}</div>
                        <div class="prod-sub">${p.category_name ? p.category_name + ' • ' : ''}${packingLabel}</div>
                    </div>
                    <div>
                        <span class="badge ${hasStock ? 'bg-success' : 'bg-danger'}">
                            Stock: ${Math.round(p.saleable_qty).toLocaleString()}
                        </span>
                    </div>
                </div>

                <!-- Product-wise Rate Breakdown (Carton, Pack, Piece) -->
                <div class="prod-rates-grid">
                    <div class="prod-rate-box">
                        <span class="rate-lbl">Ctn Rate</span>
                        <strong class="rate-val text-primary">Rs. ${Math.round(rates.carton_rate).toLocaleString()}</strong>
                    </div>
                    ${hasPacks ? `
                    <div class="prod-rate-box">
                        <span class="rate-lbl">Pack Rate</span>
                        <strong class="rate-val text-info">Rs. ${rates.pack_rate.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2})}</strong>
                    </div>
                    ` : ''}
                    <div class="prod-rate-box">
                        <span class="rate-lbl">Piece Rate</span>
                        <strong class="rate-val text-success">Rs. ${rates.piece_rate.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2})}</strong>
                    </div>
                </div>

                <!-- Steppers: Cartons, Packs (if available), Loose Pieces -->
                <div class="qty-row" style="grid-template-columns: ${hasPacks ? '1fr 1fr 1fr' : '1fr 1fr'};">
                    <!-- Carton Counter -->
                    <div>
                        <small class="text-muted d-block mb-1" style="font-size: 11px;">Cartons (Ctn):</small>
                        <div class="stepper-box">
                            <button class="stepper-btn" onclick="updateQty(${p.id}, 'carton_qty', -1)" type="button">-</button>
                            <input type="number" inputmode="numeric" pattern="[0-9]*" class="stepper-val" value="${cartItem.carton_qty}" min="0" oninput="setDirectQty(${p.id}, 'carton_qty', this.value)" onfocus="if(this.value=='0')this.value='';this.select();" onblur="onQtyBlur(${p.id}, 'carton_qty', this)">
                            <button class="stepper-btn" onclick="updateQty(${p.id}, 'carton_qty', 1)" type="button">+</button>
                        </div>
                    </div>

                    ${hasPacks ? `
                    <!-- Pack Counter -->
                    <div>
                        <small class="text-muted d-block mb-1" style="font-size: 11px;">Packs (Pks):</small>
                        <div class="stepper-box">
                            <button class="stepper-btn" onclick="updateQty(${p.id}, 'pack_qty', -1)" type="button">-</button>
                            <input type="number" inputmode="numeric" pattern="[0-9]*" class="stepper-val" value="${cartItem.pack_qty || 0}" min="0" oninput="setDirectQty(${p.id}, 'pack_qty', this.value)" onfocus="if(this.value=='0')this.value='';this.select();" onblur="onQtyBlur(${p.id}, 'pack_qty', this)">
                            <button class="stepper-btn" onclick="updateQty(${p.id}, 'pack_qty', 1)" type="button">+</button>
                        </div>
                    </div>
                    ` : ''}

                    <!-- Pieces Counter -->
                    <div>
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <small class="text-muted" style="font-size: 11px;">Pieces (Pcs):</small>
                            ${isSchemeActive && cartItem.pcs_qty > 0 ? `<span class="badge bg-warning text-dark py-0 px-1" style="font-size: 9px;">Free</span>` : ''}
                        </div>
                        <div class="stepper-box">
                            <button class="stepper-btn" onclick="updateQty(${p.id}, 'pcs_qty', -1)" type="button">-</button>
                            <input type="number" inputmode="numeric" pattern="[0-9]*" class="stepper-val" value="${cartItem.pcs_qty}" min="0" oninput="setDirectQty(${p.id}, 'pcs_qty', this.value)" onfocus="if(this.value=='0')this.value='';this.select();" onblur="onQtyBlur(${p.id}, 'pcs_qty', this)">
                            <button class="stepper-btn" onclick="updateQty(${p.id}, 'pcs_qty', 1)" type="button">+</button>
                        </div>
                    </div>
                </div>

                <!-- Product Card Subtotal & Scheme Note -->
                <div class="card-subtotal-footer d-flex justify-content-between align-items-center pt-2 border-top mt-1" id="cardFooter_${p.id}" style="font-size: 12px; display: ${itemHasQty ? 'flex' : 'none'};">
                    <span class="text-muted">
                        Qty: <strong>${Math.round(line.totalPieces)} Pcs</strong> (${line.cartonEquiv.toFixed(2)} Ctn)
                        ${isSchemeActive && cartItem.pcs_qty > 0 ? `<span class="text-success fw-bold ms-1">(+${cartItem.pcs_qty} Pcs Free Scheme)</span>` : ''}
                    </span>
                    <span class="fw-bold text-primary">Rs. ${line.lineNet.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2})}</span>
                </div>
            </div>
        `;
    }).join('');
}

function ensureCartItem(productId) {
    if (!APP_STATE.cart[productId]) {
        const defaultDisc = APP_STATE.selectedCustomer ? (parseFloat(APP_STATE.selectedCustomer.default_discount_percent) || 0) : 0;
        APP_STATE.cart[productId] = { carton_qty: 0, pack_qty: 0, pcs_qty: 0, discount_percent: defaultDisc };
    }
}

function cleanCartItemIfEmpty(productId) {
    const it = APP_STATE.cart[productId];
    if (it && (it.carton_qty || 0) === 0 && (it.pack_qty || 0) === 0 && (it.pcs_qty || 0) === 0) {
        delete APP_STATE.cart[productId];
    }
}

function updateQty(productId, field, delta) {
    ensureCartItem(productId);
    const cur = parseFloat(APP_STATE.cart[productId][field]) || 0;
    const next = Math.max(0, cur + delta);
    APP_STATE.cart[productId][field] = next;

    cleanCartItemIfEmpty(productId);
    renderProducts();
    updateCartBar();
    renderCartModalItems();
}

function setDirectQty(productId, field, val) {
    ensureCartItem(productId);
    const num = Math.max(0, parseFloat(val) || 0);
    APP_STATE.cart[productId][field] = num;

    updateCartBar();
    renderCartTotalsOnly();
    updateCardSubtotalDisplay(productId);
}

function onQtyBlur(productId, field, el) {
    if (el.value === '' || isNaN(parseFloat(el.value))) {
        el.value = '0';
    }
    setDirectQty(productId, field, el.value);
    cleanCartItemIfEmpty(productId);
    updateCardSubtotalDisplay(productId);
}

function updateCardSubtotalDisplay(productId) {
    const cardFooter = document.getElementById('cardFooter_' + productId);
    if (!cardFooter) return;

    const p = APP_STATE.products.find(item => item.id == productId);
    const item = APP_STATE.cart[productId] || { carton_qty: 0, pack_qty: 0, pcs_qty: 0 };
    const hasQty = (item.carton_qty > 0 || item.pack_qty > 0 || item.pcs_qty > 0);

    if (!hasQty || !p) {
        cardFooter.style.display = 'none';
        return;
    }

    const line = calculateItemLine(p, item);
    const isSchemeActive = APP_STATE.freeLoosePieces === 1;

    cardFooter.innerHTML = `
        <span class="text-muted">
            Qty: <strong>${Math.round(line.totalPieces)} Pcs</strong> (${line.cartonEquiv.toFixed(2)} Ctn)
            ${isSchemeActive && item.pcs_qty > 0 ? `<span class="text-success fw-bold ms-1">(+${item.pcs_qty} Pcs Free Scheme)</span>` : ''}
        </span>
        <span class="fw-bold text-primary">Rs. ${line.lineNet.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2})}</span>
    `;
    cardFooter.style.display = 'flex';
}

function updateCartBar() {
    const cartBar = document.getElementById('cartStickyBar');
    if (!cartBar) return;
    const totals = calculateCartTotals();

    if (totals.itemCount === 0) {
        cartBar.style.display = 'none';
        document.body.classList.remove('has-cart-bar');
        return;
    }

    document.getElementById('cartItemsBadge').textContent = totals.itemCount;
    document.getElementById('cartTotalAmt').textContent = 'Rs. ' + Math.round(totals.net).toLocaleString();
    cartBar.style.display = 'block';
    document.body.classList.add('has-cart-bar');
}

function openCartModal() {
    renderCartModalItems();
    document.getElementById('modalCartSheet').classList.add('show');
}

function closeCartModal() {
    document.getElementById('modalCartSheet').classList.remove('show');
}

function renderCartTotalsOnly() {
    const totals = calculateCartTotals();

    const ctnEl = document.getElementById('cartSummaryCartons');
    if (ctnEl) ctnEl.textContent = totals.totalCartons.toFixed(2) + ' Ctn';

    const unitEl = document.getElementById('cartSummaryUnits');
    if (unitEl) unitEl.textContent = Math.round(totals.totalPieces).toLocaleString() + ' Pcs';

    const grossRow = document.getElementById('cartSummaryGrossRow');
    const grossEl  = document.getElementById('cartSummaryGross');
    const discRow  = document.getElementById('cartSummaryDiscountRow');
    const discEl   = document.getElementById('cartSummaryDiscount');
    const totalEl  = document.getElementById('cartSummaryTotal');

    if (grossEl) grossEl.textContent = 'Rs. ' + Math.round(totals.gross).toLocaleString();
    if (discEl) discEl.textContent = '- Rs. ' + Math.round(totals.totalDiscount).toLocaleString();

    if (totals.totalDiscount > 0) {
        if (grossRow) grossRow.classList.remove('d-none');
        if (discRow) discRow.classList.remove('d-none');
    } else {
        if (grossRow) grossRow.classList.add('d-none');
        if (discRow) discRow.classList.add('d-none');
    }

    if (totalEl) totalEl.textContent = 'Rs. ' + Math.round(totals.net).toLocaleString();

    // Update sticky bar as well
    const cartTotalAmt = document.getElementById('cartTotalAmt');
    if (cartTotalAmt) cartTotalAmt.textContent = 'Rs. ' + Math.round(totals.net).toLocaleString();
}

function renderCartModalItems() {
    const container = document.getElementById('cartItemsListContainer');
    const keys = Object.keys(APP_STATE.cart);

    if (keys.length === 0) {
        container.innerHTML = '<div class="text-center py-4 text-muted">Your cart is empty.</div>';
        renderCartTotalsOnly();
        return;
    }

    const isScheme = APP_STATE.freeLoosePieces === 1;

    container.innerHTML = keys.map(pid => {
        const p = APP_STATE.products.find(item => item.id == pid);
        if (!p) return '';
        const item = APP_STATE.cart[pid];
        const line = calculateItemLine(p, item);

        return `
            <div class="p-2 border-bottom">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <div class="fw-bold">${p.product_name}</div>
                        <small class="text-muted">
                            ${item.carton_qty > 0 ? item.carton_qty + ' Ctn ' : ''}
                            ${item.pack_qty > 0 ? item.pack_qty + ' Pk ' : ''}
                            ${item.pcs_qty > 0 ? item.pcs_qty + ' Pcs ' : ''}
                            (@ Rs. ${line.rates.carton_rate.toLocaleString()}/ctn)
                        </small>
                        ${isScheme && item.pcs_qty > 0 ? `
                            <div class="small text-success fw-bold">
                                <i class="bi bi-gift-fill me-1"></i> ${item.pcs_qty} Loose Pcs Free Scheme (Rs. 0)
                            </div>
                        ` : ''}
                    </div>
                    <div class="text-end">
                        <div class="fw-bold text-primary">Rs. ${line.lineNet.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2})}</div>
                        <button class="btn btn-sm btn-link text-danger p-0" onclick="removeCartItem(${pid})">
                            <i class="bi bi-trash"></i> Remove
                        </button>
                    </div>
                </div>

                ${APP_STATE.discountMode === 'item_rate' ? `
                <div class="d-flex align-items-center justify-content-end gap-2 mt-1 pt-1 border-top" style="font-size: 11px;">
                    <span class="text-muted">Item Disc %:</span>
                    <input type="number" step="0.5" min="0" max="100" class="form-control form-control-sm text-end py-0 px-1" style="width: 70px; height: 24px; font-size: 11px;" value="${item.discount_percent || 0}" onchange="updateItemDiscount(${pid}, this.value)">
                    ${line.lineDiscount > 0 ? `<span class="text-danger">(-Rs. ${line.lineDiscount.toFixed(2)})</span>` : ''}
                </div>
                ` : ''}
            </div>
        `;
    }).join('');

    renderCartTotalsOnly();
}

function removeCartItem(pid) {
    delete APP_STATE.cart[pid];
    renderProducts();
    updateCartBar();
    renderCartModalItems();
    if (Object.keys(APP_STATE.cart).length === 0) {
        closeCartModal();
    }
}

async function submitOrderBooking() {
    if (!APP_STATE.selectedCustomerId) {
        showToast("Please select a customer / shop.");
        return;
    }

    const keys = Object.keys(APP_STATE.cart);
    if (keys.length === 0) {
        showToast("Please add at least one product to cart.");
        return;
    }

    const btn = document.getElementById('btnPlaceOrder');
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Placing Order...';

    const orderItems = keys.map(pid => {
        const p = APP_STATE.products.find(item => item.id == pid);
        const item = APP_STATE.cart[pid];
        const rates = getProductRates(p, APP_STATE.pricingMode);
        return {
            product_id: parseInt(pid),
            unit: 'ctn',
            carton_qty: parseFloat(item.carton_qty) || 0,
            pack_qty: parseFloat(item.pack_qty) || 0,
            pcs_qty: parseFloat(item.pcs_qty) || 0,
            rate: rates.carton_rate,
            discount_percent: APP_STATE.discountMode === 'item_rate' ? (parseFloat(item.discount_percent) || 0) : 0
        };
    });

    const payload = {
        customer_id: APP_STATE.selectedCustomerId,
        salesman_id: APP_STATE.activeSalesmanId,
        booker_id: APP_STATE.activeBookerId,
        pricing_mode: APP_STATE.pricingMode,
        discount_mode: APP_STATE.discountMode,
        free_loose_pieces: APP_STATE.freeLoosePieces,
        subtotal_discount_percent: APP_STATE.subtotalDiscountPercent,
        subtotal_discount_amount: APP_STATE.subtotalDiscountAmount,
        order_date: '<?= date('Y-m-d') ?>',
        remarks: document.getElementById('cartRemarksInput').value || 'Booked via Mobile App',
        items: orderItems
    };

    try {
        const res = await fetch(APP_CONFIG.apiUrl + '?action=book_order', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });
        const json = await res.json();

        if (json.success) {
            showToast("Order placed successfully! Order #: " + json.data.order_number + " (" + (json.data.pricing_mode === 'mrp' ? 'MRP Price' : 'Wholesale') + ")");
            APP_STATE.cart = {};
            renderProducts();
            updateCartBar();
            closeCartModal();
            loadDailySummary();
        } else {
            showToast("Error: " + (json.message || "Failed to place order."));
        }
    } catch (err) {
        console.error(err);
        showToast("Unable to reach server.");
    } finally {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-check-circle me-1"></i> Confirm & Place Order';
    }
}

// -----------------------------------------------------------------
// 5. DELIVERIES & RUN SHEET
// -----------------------------------------------------------------
async function loadDeliveryRuns() {
    try {
        const dateEl = document.getElementById('deliveryDateFilter');
        const date = dateEl ? dateEl.value : '<?= date('Y-m-d') ?>';
        const select = document.getElementById('deliveryRunSelect');
        const cashierSelect = document.getElementById('cashierRunSelect');
        const homeCard = document.getElementById('homeRunCard');

        if (!date) {
            APP_STATE.deliveryRuns = [];
            if (select) select.innerHTML = '<option value="">Select Delivery Run...</option>';
            if (cashierSelect) cashierSelect.innerHTML = '<option value="">Select Run...</option>';
            if (homeCard) homeCard.style.display = 'none';
            renderSelectedRunBills();
            return;
        }

        const res = await fetch(`${APP_CONFIG.apiUrl}?action=delivery_runs&salesman_id=${APP_STATE.activeSalesmanId}&run_date=${date}`);
        const json = await res.json();

        if (json.success) {
            APP_STATE.deliveryRuns = json.data || [];
            if (select) select.innerHTML = '<option value="">Select Delivery Run...</option>';
            if (cashierSelect) cashierSelect.innerHTML = '<option value="">Select Run...</option>';

            APP_STATE.deliveryRuns.forEach(r => {
                const opt = document.createElement('option');
                opt.value = r.id;
                opt.textContent = `${r.run_number} (${r.total_bills} Shops • Rs. ${Number(r.total_amount).toLocaleString()})`;
                if (select) select.appendChild(opt);

                if (cashierSelect) {
                    const cOpt = opt.cloneNode(true);
                    cashierSelect.appendChild(cOpt);
                }
            });

            if (APP_STATE.deliveryRuns.length > 0) {
                if (select) {
                    select.value = APP_STATE.deliveryRuns[0].id;
                    renderSelectedRunBills();
                }

                // Home run card update
                if (homeCard) {
                    const topRun = APP_STATE.deliveryRuns[0];
                    document.getElementById('homeRunNumber').textContent = topRun.run_number;
                    document.getElementById('homeRunDetails').textContent = `${topRun.total_bills} Shops • Total: Rs. ${Number(topRun.total_amount).toLocaleString()}`;
                    homeCard.style.display = 'block';
                }
            } else {
                if (homeCard) homeCard.style.display = 'none';
                renderSelectedRunBills();
            }
        }
    } catch (err) {
        console.error(err);
    }
}

function renderSelectedRunBills() {
    const runId = parseInt(document.getElementById('deliveryRunSelect').value) || 0;
    const run = APP_STATE.deliveryRuns.find(r => r.id == runId);
    const container = document.getElementById('deliveryBillsContainer');
    const progCard = document.getElementById('runProgressCard');

    if (!run) {
        container.innerHTML = '<div class="text-center py-4 text-muted">Select a delivery run to view route stops.</div>';
        if (progCard) progCard.style.display = 'none';
        return;
    }

    if (progCard) {
        progCard.style.display = 'block';
        const total = run.bills.length;
        const delivered = run.delivered_count;
        const pct = total > 0 ? Math.round((delivered / total) * 100) : 0;
        document.getElementById('runProgressText').textContent = `${delivered} / ${total} Completed (${pct}%)`;
        document.getElementById('runProgressBar').style.width = pct + '%';
        document.getElementById('runTotalAmount').textContent = fmtRs(run.total_amount);
        document.getElementById('runTotalCash').textContent = fmtRs(run.total_cash_collected);
        if (document.getElementById('runTotalExcess')) {
            document.getElementById('runTotalExcess').textContent = fmtRs(run.total_excess_collected || 0);
        }
        document.getElementById('runTotalReturn').textContent = fmtRs(run.total_returns_value);

        const bannerEl = document.getElementById('runHandoverBanner');
        const submitBox = document.getElementById('runHandoverSubmitBox');
        const hoStatus = (run.status === 'completed' || run.handover_status === 'approved') ? 'approved' : (run.handover_status || 'not_submitted');
        const canHo = APP_CONFIG.permissions && (APP_CONFIG.permissions.delivery_handover || APP_CONFIG.permissions.delivery_update);

        if (bannerEl) {
            if (hoStatus === 'pending_approval') {
                bannerEl.innerHTML = `<div class="alert alert-warning py-2 px-2 small mb-0"><i class="bi bi-hourglass-split me-1"></i><strong>Waiting for Head Office Approval:</strong> Handover declared ${fmtRs(run.handover_cash_declared)}. Route stops are locked until Cashier/ERP approves.</div>`;
                if (submitBox) submitBox.style.display = 'none';
            } else if (hoStatus === 'approved') {
                bannerEl.innerHTML = `<div class="alert alert-success py-2 px-2 small mb-0"><i class="bi bi-check2-all me-1"></i><strong>Approved &amp; Settled by Head Office</strong>${run.handover_reviewer_name ? ' (' + escHtml(run.handover_reviewer_name) + ')' : ''}.</div>`;
                if (submitBox) submitBox.style.display = 'none';
            } else if (hoStatus === 'rejected') {
                bannerEl.innerHTML = `<div class="alert alert-danger py-2 px-2 small mb-2"><i class="bi bi-x-octagon me-1"></i><strong>Returned for Correction:</strong> ${escHtml(run.handover_notes || 'Please verify amounts and re-submit handover.')}</div>`;
                if (submitBox) {
                    submitBox.style.display = canHo ? 'block' : 'none';
                    const cashIn = document.getElementById('handoverCashDeclaredInput');
                    if (cashIn) cashIn.value = Number(run.total_cash_collected || 0).toFixed(2);
                }
            } else {
                bannerEl.innerHTML = '';
                if (submitBox) {
                    submitBox.style.display = canHo ? 'block' : 'none';
                    const cashIn = document.getElementById('handoverCashDeclaredInput');
                    if (cashIn) cashIn.value = Number(run.total_cash_collected || 0).toFixed(2);
                }
            }
        }
    }

    if (run.bills.length === 0) {
        container.innerHTML = '<div class="text-center py-4 text-muted">No invoices or bills found in this delivery run.</div>';
        return;
    }

    const isRunLocked = (run.status === 'completed' || run.handover_status === 'approved' || run.handover_status === 'pending_approval');

    container.innerHTML = run.bills.map((b, idx) => {
        let statusBadge = '<span class="badge bg-secondary">Pending</span>';
        let cardClass = 'stop-card';
        if (b.delivery_status === 'delivered') {
            statusBadge = '<span class="badge bg-success">Delivered</span>';
            cardClass += ' delivered';
        } else if (b.delivery_status === 'partial') {
            statusBadge = '<span class="badge bg-primary">Partial</span>';
            cardClass += ' partial';
        } else if (b.delivery_status === 'refused') {
            statusBadge = '<span class="badge bg-danger">Refused</span>';
            cardClass += ' refused';
        }

        return `
            <div class="${cardClass}">
                <div class="d-flex justify-content-between align-items-start mb-1">
                    <div>
                        <span class="badge bg-light text-dark border me-1">#${idx + 1}</span>
                        <strong class="fs-6">${escHtml(b.shop_name)}</strong>
                        <div class="text-muted small">${escHtml(b.area_name || '')} • ${escHtml(b.invoice_number || '')}</div>
                    </div>
                    <div>${statusBadge}</div>
                </div>

                <div class="row g-1 my-2 py-1 border-top border-bottom text-center" style="font-size: 11px;">
                    <div class="col-4">
                        <div class="text-muted">Bill Amount</div>
                        <strong class="text-primary">${fmtRs(b.bill_amount)}</strong>
                    </div>
                    <div class="col-4">
                        <div class="text-muted">Prev Balance</div>
                        <strong class="text-danger">${fmtRs(b.customer_current_balance)}</strong>
                    </div>
                    <div class="col-4">
                        <div class="text-muted">Total Due</div>
                        <strong class="text-dark">${fmtRs(b.total_due)}</strong>
                    </div>
                </div>

                <div class="d-flex justify-content-between align-items-center mt-2 flex-wrap gap-1">
                    <div style="font-size: 11px;">
                        ${b.cash_collected > 0 ? `<span class="badge bg-success me-1">Cash: ${fmtRs(b.cash_collected)}</span>` : ''}
                        ${b.excess_collected > 0 ? `<span class="badge bg-primary me-1">Excess -> Bal: ${fmtRs(b.excess_collected)}</span>` : ''}
                        ${b.return_value > 0 ? `<span class="badge bg-warning text-dark me-1">Ret: ${fmtRs(b.return_value)}</span>` : ''}
                    </div>
                    <div class="d-flex gap-1">
                        ${b.customer_phone ? `<a href="tel:${escHtml(b.customer_phone)}" class="btn btn-sm btn-outline-secondary py-1 px-2"><i class="bi bi-telephone"></i></a>` : ''}
                        ${(APP_CONFIG.permissions && APP_CONFIG.permissions.recovery_collect && b.customer_id) ? `
                        <button class="btn btn-sm btn-outline-success py-1 px-2" title="Collect Extra Payment" onclick="openRecoveryModal(${b.customer_id})">
                            <i class="bi bi-cash-coin"></i>
                        </button>` : ''}
                        ${(!isRunLocked && APP_CONFIG.permissions && APP_CONFIG.permissions.delivery_update) ? `
                        <button class="btn btn-sm btn-primary py-1 px-3 fw-bold" onclick="openDeliveryEntryModal(${b.run_bill_id})">
                            <i class="bi bi-pencil-square me-1"></i> Record
                        </button>` : ''}
                    </div>
                </div>
            </div>
        `;
    }).join('');
}

// -----------------------------------------------------------------
// 6. RECORD DELIVERY & CASH COLLECTION MODAL
// -----------------------------------------------------------------
let ACTIVE_BILL = null;

function openDeliveryEntryModal(runBillId) {
    let foundBill = null;
    for (const r of APP_STATE.deliveryRuns) {
        const b = r.bills.find(item => item.run_bill_id == runBillId);
        if (b) { foundBill = b; break; }
    }

    if (!foundBill) return;
    ACTIVE_BILL = foundBill;

    document.getElementById('entryRunBillId').value = foundBill.run_bill_id;
    document.getElementById('entryInvoiceId').value = foundBill.invoice_id || '';
    document.getElementById('entryCustomerId').value = foundBill.customer_id || '';

    document.getElementById('entryShopName').textContent = foundBill.shop_name;
    document.getElementById('entryBillNo').textContent = foundBill.invoice_number || 'N/A';
    document.getElementById('entryBillAmount').textContent = 'Rs. ' + Number(foundBill.bill_amount).toLocaleString();
    document.getElementById('entryPrevBal').textContent = 'Rs. ' + Number(foundBill.customer_current_balance).toLocaleString();
    document.getElementById('entryTotalDue').textContent = 'Rs. ' + Number(foundBill.total_due).toLocaleString();

    document.getElementById('entryCashInput').value = foundBill.cash_collected || foundBill.bill_amount;
    document.getElementById('entryReturnInput').value = foundBill.return_value || 0;
    document.getElementById('entryStatusSelect').value = foundBill.delivery_status !== 'pending' ? foundBill.delivery_status : 'delivered';
    document.getElementById('entryRemarksInput').value = foundBill.remarks || '';

    calculateRemainingCredit();
    document.getElementById('modalDeliveryEntrySheet').classList.add('show');
}

function closeDeliveryEntryModal() {
    document.getElementById('modalDeliveryEntrySheet').classList.remove('show');
}

function calculateRemainingCredit() {
    if (!ACTIVE_BILL) return;
    const billAmt = ACTIVE_BILL.invoice_id ? (parseFloat(ACTIVE_BILL.bill_amount) || 0) : 0;
    const cash = parseFloat(document.getElementById('entryCashInput').value) || 0;
    const ret  = parseFloat(document.getElementById('entryReturnInput').value) || 0;

    const billClearCap = Math.max(0, billAmt - ret);
    const excess = Math.max(0, cash - billClearCap);
    const remaining = Math.max(0, billClearCap - Math.min(cash, billClearCap));
    document.getElementById('entryCreditInput').value = remaining.toFixed(2);

    const exBox = document.getElementById('entryExcessBox');
    const exTxt = document.getElementById('entryExcessText');
    if (exBox && exTxt) {
        if (excess > 0.01) {
            exBox.classList.remove('d-none');
            exTxt.innerHTML = ACTIVE_BILL.invoice_id
                ? `<strong>${fmtRs(billClearCap)}</strong> clears bill &amp; extra <strong>${fmtRs(excess)}</strong> will reduce / save to customer balance on approval!`
                : `<strong>${fmtRs(excess)}</strong> recovery will be credited to customer balance on approval!`;
        } else {
            exBox.classList.add('d-none');
        }
    }
}

async function submitDeliveryHandover() {
    const runId = parseInt(document.getElementById('deliveryRunSelect')?.value || 0);
    if (!runId) return showToast('Select a delivery run first.');
    const cashDeclared = parseFloat(document.getElementById('handoverCashDeclaredInput')?.value || 0);
    const notes = document.getElementById('handoverNotesInput')?.value || '';

    if (!confirm('Submit this route cash handover to Head Office for approval? Route stops will be locked pending approval.')) {
        return;
    }

    try {
        const res = await fetch(APP_CONFIG.apiUrl + '?action=submit_delivery_handover', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ delivery_run_id: runId, cash_declared: cashDeclared, notes: notes })
        });
        const json = await res.json();
        if (json.success) {
            showToast(json.message);
            await loadDeliveryRuns();
            await loadDailySummary();
        } else {
            showToast('Error: ' + json.message);
        }
    } catch (err) {
        console.error(err);
        showToast('Network error submitting handover.');
    }
}

async function saveDeliveryBillEntry() {
    const runBillId = parseInt(document.getElementById('entryRunBillId').value);
    const cash = parseFloat(document.getElementById('entryCashInput').value) || 0;
    const ret  = parseFloat(document.getElementById('entryReturnInput').value) || 0;
    const cred = parseFloat(document.getElementById('entryCreditInput').value) || 0;
    const status = document.getElementById('entryStatusSelect').value;
    const remarks = document.getElementById('entryRemarksInput').value;

    const payload = {
        run_bill_id: runBillId,
        cash_collected: cash,
        credit_given: cred,
        return_value: ret,
        delivery_status: status,
        remarks: remarks
    };

    try {
        const res = await fetch(APP_CONFIG.apiUrl + '?action=save_delivery_entry', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });
        const json = await res.json();

        if (json.success) {
            showToast("Delivery & collection saved successfully!");
            closeDeliveryEntryModal();
            await loadDeliveryRuns();
            await loadDailySummary();
        } else {
            showToast("Error: " + json.message);
        }
    } catch (err) {
        console.error(err);
        showToast("Server connection error.");
    }
}

// -----------------------------------------------------------------
// 7. FIELD RETURN ENTRY
// -----------------------------------------------------------------
function openBillReturnPicker() {
    openNewReturnModal(ACTIVE_BILL);
}

function openNewReturnModal(preBill = null) {
    const billWrap = document.getElementById('retBillSelectWrap');
    const billSel  = document.getElementById('retBillSelect');
    if (billSel) {
        billSel.innerHTML = '<option value="">Select Delivery Bill...</option>';
        if (!preBill) {
            (APP_STATE.deliveryRuns || []).forEach(run => {
                (run.bills || []).forEach(b => {
                    const opt = document.createElement('option');
                    opt.value = b.run_bill_id;
                    opt.textContent = `${b.shop_name || 'Shop'} — #${b.invoice_number || ''} (${run.run_number})`;
                    billSel.appendChild(opt);
                });
            });
            if (billWrap) billWrap.classList.remove('d-none');
        } else {
            if (billWrap) billWrap.classList.add('d-none');
        }
    }

    const select = document.getElementById('retProductSelect');
    select.innerHTML = '<option value="">Select Product...</option>';
    APP_STATE.products.forEach(p => {
        const opt = document.createElement('option');
        opt.value = p.id;
        opt.textContent = `${p.product_name} (Rs. ${p.piece_rate}/pc • Rs. ${p.carton_rate}/ctn)`;
        select.appendChild(opt);
    });

    document.getElementById('retCartonQty').value = 0;
    document.getElementById('retPackQty').value = 0;
    document.getElementById('retPcsQty').value = 0;
    document.getElementById('retItemAmount').value = '0.00';
    const condEl = document.getElementById('retCondition');
    if (condEl) condEl.value = 'saleable';
    const reasonEl = document.getElementById('retReason');
    if (reasonEl) reasonEl.value = '';
    document.getElementById('modalReturnPickerSheet').classList.add('show');
}

function closeReturnPickerModal() {
    document.getElementById('modalReturnPickerSheet').classList.remove('show');
}

function onReturnProductChanged() {
    calculateReturnItemTotal();
}

function calculateReturnItemTotal() {
    const pid = parseInt(document.getElementById('retProductSelect').value) || 0;
    const p = APP_STATE.products.find(item => item.id == pid);
    if (!p) {
        document.getElementById('retItemAmount').value = '0.00';
        return;
    }

    const ctn = parseFloat(document.getElementById('retCartonQty').value) || 0;
    const pck = parseFloat(document.getElementById('retPackQty').value) || 0;
    const pcs = parseFloat(document.getElementById('retPcsQty').value) || 0;

    const ctnRate = parseFloat(p.carton_rate) || 0;
    const pckRate = parseFloat(p.pack_rate) || (p.packs_per_ctn > 0 ? ctnRate / p.packs_per_ctn : ctnRate);
    const pcsRate = parseFloat(p.piece_rate) || (p.pcs_per_ctn > 0 ? ctnRate / p.pcs_per_ctn : 0);

    const amount = Math.round(((ctn * ctnRate) + (pck * pckRate) + (pcs * pcsRate)) * 100) / 100;

    document.getElementById('retItemAmount').value = amount.toFixed(2);
}

async function commitReturnItem() {
    const pid = parseInt(document.getElementById('retProductSelect').value) || 0;
    if (!pid) {
        showToast("Please select a product.");
        return;
    }

    const ctn = parseFloat(document.getElementById('retCartonQty').value) || 0;
    const pck = parseFloat(document.getElementById('retPackQty').value) || 0;
    const pcs = parseFloat(document.getElementById('retPcsQty').value) || 0;

    if (ctn === 0 && pck === 0 && pcs === 0) {
        showToast("Please enter quantity (Cartons or Pieces).");
        return;
    }

    const p = APP_STATE.products.find(item => item.id == pid);
    const rate = p.piece_rate > 0 ? p.piece_rate : (p.carton_rate / p.pcs_per_ctn);
    const condition = document.getElementById('retCondition').value;
    const reason = document.getElementById('retReason').value || 'Customer Return';

    const targetRunBillId = ACTIVE_BILL
        ? parseInt(ACTIVE_BILL.run_bill_id, 10)
        : (parseInt(document.getElementById('retBillSelect')?.value || 0, 10));

    // If active or selected bill exists, save directly to server
    if (targetRunBillId > 0) {
        const payload = {
            run_bill_id: targetRunBillId,
            items: [{
                product_id: pid,
                carton_qty: ctn,
                pack_qty: pck,
                pcs_qty: pcs,
                rate: rate,
                condition_type: condition,
                reason: reason
            }]
        };

        try {
            const res = await fetch(APP_CONFIG.apiUrl + '?action=save_field_return', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });
            const json = await res.json();
            if (json.success) {
                showToast("Field return saved successfully!");
                if (ACTIVE_BILL) {
                    document.getElementById('entryReturnInput').value = json.data.new_return_value;
                    calculateRemainingCredit();
                }
                closeReturnPickerModal();
                await loadDeliveryRuns();
                await loadFieldReturns();
            } else {
                showToast("Error: " + json.message);
            }
        } catch (err) {
            console.error(err);
        }
    } else {
        showToast("Please select a delivery bill first.");
    }
}

async function loadFieldReturns() {
    try {
        const res = await fetch(`${APP_CONFIG.apiUrl}?action=get_field_returns&salesman_id=${APP_STATE.activeSalesmanId}`);
        const json = await res.json();
        if (json.success) {
            APP_STATE.fieldReturns = json.data;
            renderFieldReturnsList();
        }
    } catch (err) {
        console.error(err);
    }
}

function renderFieldReturnsList() {
    const container = document.getElementById('fieldReturnsListContainer');
    if (!APP_STATE.fieldReturns || APP_STATE.fieldReturns.length === 0) {
        container.innerHTML = '<div class="text-center py-4 text-muted">No field returns recorded for today.</div>';
        return;
    }

    container.innerHTML = APP_STATE.fieldReturns.map(fr => {
        const isVerified = parseInt(fr.warehouse_verified) === 1;
        const statusBadge = isVerified 
            ? '<span class="badge bg-success"><i class="bi bi-check-circle me-1"></i>Warehouse Verified</span>'
            : '<span class="badge bg-warning text-dark"><i class="bi bi-clock me-1">Pending Verification</span>';

        return `
            <div class="app-card mb-2">
                <div class="d-flex justify-content-between align-items-start mb-1">
                    <div>
                        <strong class="fs-6">${fr.product_name}</strong>
                        <div class="small text-muted">${fr.shop_name} • Bill: ${fr.invoice_number || 'N/A'}</div>
                    </div>
                    <div>${statusBadge}</div>
                </div>
                <div class="d-flex justify-content-between align-items-center mt-2 pt-2 border-top" style="font-size: 12px;">
                    <div>Qty: <strong>${fr.carton_qty} Ctn, ${fr.pcs_qty} Pcs</strong> (${fr.condition_type})</div>
                    <div class="fw-bold text-warning fs-6">Rs. ${Number(fr.amount).toLocaleString()}</div>
                </div>
            </div>
        `;
    }).join('');
}

// -----------------------------------------------------------------
// 8. WAREHOUSE & CASHIER VERIFICATION
// -----------------------------------------------------------------
function switchVerifySubTab(subTab) {
    const panels = { approvals: 'subtab-approvals', wh: 'subtab-wh', cashier: 'subtab-cashier' };
    const btns   = { approvals: 'btnTabApprovals', wh: 'btnTabWh', cashier: 'btnTabCashier' };
    Object.keys(panels).forEach(k => {
        const p = document.getElementById(panels[k]);
        const b = document.getElementById(btns[k]);
        if (p) p.style.display = (k === subTab) ? 'block' : 'none';
        if (b) b.classList.toggle('active', k === subTab);
    });
}

async function loadVerifyData() {
    const P = APP_CONFIG.permissions || {};
    if (P.review_approvals) {
        await loadPendingApprovalsQueue();
    }
    if (P.verify_warehouse) {
        await loadWarehousePendingReturns();
    }
    if (P.verify_cashier && APP_STATE.deliveryRuns.length === 0) {
        await loadDeliveryRuns();
    }
}

async function loadWarehousePendingReturns() {
    try {
        const res = await fetch(`${APP_CONFIG.apiUrl}?action=get_field_returns&verified=0`);
        const json = await res.json();
        const container = document.getElementById('warehouseVerifyList');
        const batchBtn = document.getElementById('btnBatchVerifyContainer');

        if (json.success && json.data.length > 0) {
            batchBtn.style.display = 'block';
            container.innerHTML = json.data.map(item => `
                <div class="p-2 border rounded-3 mb-2 d-flex justify-content-between align-items-center bg-white">
                    <div class="d-flex align-items-center gap-2">
                        <input type="checkbox" class="form-check-input wh-verify-chk" value="${item.id}" checked>
                        <div>
                            <strong>${item.product_name}</strong>
                            <div class="small text-muted">${item.salesman_name} • Shop: ${item.shop_name}</div>
                            <div class="small text-primary">Qty: ${item.carton_qty} Ctn, ${item.pcs_qty} Pcs (${item.condition_type})</div>
                        </div>
                    </div>
                    <div class="fw-bold text-warning">
                        Rs. ${Number(item.amount).toLocaleString()}
                    </div>
                </div>
            `).join('');
        } else {
            batchBtn.style.display = 'none';
            container.innerHTML = '<div class="text-center py-4 text-muted">All returned goods have been verified. None pending.</div>';
        }
    } catch (err) {
        console.error(err);
    }
}

async function verifyWarehouseStockBatch() {
    const checked = Array.from(document.querySelectorAll('.wh-verify-chk:checked')).map(el => parseInt(el.value));
    if (checked.length === 0) {
        showToast("Please select at least one item.");
        return;
    }

    if (!confirm("Are you sure you want to confirm receipt of these goods into warehouse inventory? Stock balances will be updated immediately.")) {
        return;
    }

    try {
        const res = await fetch(APP_CONFIG.apiUrl + '?action=verify_warehouse_return', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ item_ids: checked })
        });
        const json = await res.json();
        if (json.success) {
            showToast("Warehouse stock verification completed!");
            await loadWarehousePendingReturns();
            await loadDailySummary();
        } else {
            showToast("Error: " + json.message);
        }
    } catch (err) {
        console.error(err);
    }
}

function renderCashierSummary() {
    const runId = parseInt(document.getElementById('cashierRunSelect').value) || 0;
    const run = APP_STATE.deliveryRuns.find(r => r.id == runId);
    const summaryCard = document.getElementById('cashierSummaryCard');
    const actionBox = document.getElementById('cashierActionBox');

    if (!run) {
        summaryCard.style.display = 'none';
        actionBox.style.display = 'none';
        return;
    }

    const totBills  = parseFloat(run.total_amount) || 0;
    const totCash   = parseFloat(run.total_cash_collected) || 0;
    const totExcess = parseFloat(run.total_excess_collected) || 0;
    const totCred   = parseFloat(run.total_credit_given) || 0;
    const totRet    = parseFloat(run.total_returns_value) || 0;
    const billCash  = Math.max(0, totCash - totExcess);
    const diff      = (totBills - (billCash + totCred + totRet)).toFixed(2);

    document.getElementById('cTotBills').textContent = fmtRs(totBills);
    document.getElementById('cTotCash').textContent = fmtRs(totCash);
    if (document.getElementById('cTotExcess')) document.getElementById('cTotExcess').textContent = fmtRs(totExcess);
    document.getElementById('cTotCredit').textContent = fmtRs(totCred);
    document.getElementById('cTotReturn').textContent = fmtRs(totRet);

    const diffEl = document.getElementById('cDiff');
    diffEl.textContent = fmtRs(diff);
    diffEl.className = Math.abs(parseFloat(diff)) < 1 ? 'text-success fw-bold' : 'text-danger fw-bold';

    document.getElementById('cashierPhysicalCash').value = totCash;
    summaryCard.style.display = 'block';
    actionBox.style.display = (run.status === 'completed') ? 'none' : 'block';
}

async function submitCashierHandover() {
    const runId = parseInt(document.getElementById('cashierRunSelect').value) || 0;
    if (!runId) return;

    const cashReceived = parseFloat(document.getElementById('cashierPhysicalCash').value) || 0;
    const remarks = document.getElementById('cashierRemarks').value || 'Cashier Handover Approved';

    if (!confirm("Approve cash handover, settle route bills, post excess collections to customer balances, and close this route?")) {
        return;
    }

    try {
        const res = await fetch(APP_CONFIG.apiUrl + '?action=verify_cashier_handover', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                delivery_run_id: runId,
                cash_received: cashReceived,
                remarks: remarks
            })
        });
        const json = await res.json();
        if (json.success) {
            showToast(json.message || "Cashier verification completed and route closed!");
            await loadDeliveryRuns();
            await loadDailySummary();
            await loadPendingApprovalsQueue();
            renderCashierSummary();
        } else {
            showToast("Error: " + json.message);
        }
    } catch (err) {
        console.error(err);
    }
}

// -----------------------------------------------------------------
// 9. LIGHTWEIGHT INLINE SVG CHARTS (ZERO EXTERNAL CDN)
// -----------------------------------------------------------------
function renderSvgBarChart(containerId, items, valueKey, labelKey, countKey = null, color = '#0d6efd') {
    const el = document.getElementById(containerId);
    if (!el) return;
    if (!items || items.length === 0) {
        el.innerHTML = '<div class="text-center text-muted small py-3">No chart data available for selected period.</div>';
        return;
    }
    const vals = items.map(it => Number(it[valueKey] || 0));
    const maxVal = Math.max(1, ...vals);
    const barW = items.length > 14 ? 20 : 28;
    const gap = items.length > 14 ? 8 : 12;
    const padL = 12, padR = 12, padT = 20, padB = 26;
    const chartH = 110;
    const svgW = Math.max(300, padL + padR + items.length * (barW + gap));
    const svgH = chartH + padT + padB;

    let barsSvg = '';
    items.forEach((it, idx) => {
        const v = Number(it[valueKey] || 0);
        const h = Math.max(v > 0 ? 4 : 1, Math.round((v / maxVal) * chartH));
        const x = padL + idx * (barW + gap);
        const y = padT + (chartH - h);
        const shortVal = v >= 1000 ? (v / 1000).toFixed(v >= 10000 ? 0 : 1) + 'k' : (v > 0 ? Math.round(v) : '');
        const cntTxt = countKey && it[countKey] ? ` (${it[countKey]})` : '';
        barsSvg += `
            <g>
                <title>${escHtml(it[labelKey])}: ${fmtRs(v)}${escHtml(cntTxt)}</title>
                <rect x="${x}" y="${y}" width="${barW}" height="${h}" rx="4" fill="${v > 0 ? color : '#e2e8f0'}"></rect>
                ${shortVal ? `<text x="${x + barW / 2}" y="${y - 4}" font-size="9" font-weight="700" text-anchor="middle" fill="#334155">${shortVal}</text>` : ''}
                <text x="${x + barW / 2}" y="${padT + chartH + 15}" font-size="9" text-anchor="middle" fill="#64748b">${escHtml(it[labelKey])}</text>
            </g>
        `;
    });

    el.innerHTML = `<svg viewBox="0 0 ${svgW} ${svgH}" width="${svgW}" height="${svgH}" style="min-width:100%; height:auto; display:block;">
        <line x1="${padL}" y1="${padT + chartH}" x2="${svgW - padR}" y2="${padT + chartH}" stroke="#cbd5e1" stroke-width="1"/>
        ${barsSvg}
    </svg>`;
}

// -----------------------------------------------------------------
// 10. ORDER BOOKER ANALYTICS & MARKET CREDIT
// -----------------------------------------------------------------
function setBookerPreset(preset) {
    const today = new Date();
    const toStr = today.toISOString().slice(0, 10);
    let from = new Date(today);
    if (preset === '7d') from.setDate(today.getDate() - 6);
    else if (preset === '14d') from.setDate(today.getDate() - 13);
    else if (preset === 'month') from = new Date(today.getFullYear(), today.getMonth(), 1);
    document.getElementById('bkFromDate').value = from.toISOString().slice(0, 10);
    document.getElementById('bkToDate').value = toStr;
    loadBookerDashboard();
}

function switchBookerSubTab(sub) {
    document.getElementById('bkSubOrdersPane').style.display = sub === 'orders' ? 'block' : 'none';
    document.getElementById('bkSubDebtorsPane').style.display = sub === 'debtors' ? 'block' : 'none';
    document.getElementById('btnBkSubOrders').classList.toggle('active', sub === 'orders');
    document.getElementById('btnBkSubDebtors').classList.toggle('active', sub === 'debtors');
}

async function loadBookerDashboard() {
    const fromEl = document.getElementById('bkFromDate');
    if (!fromEl) return;
    const fromDate = fromEl.value;
    const toDate   = document.getElementById('bkToDate').value;
    const status   = document.getElementById('bkOrderStatusFilter')?.value || '';
    const bkSel    = document.getElementById('bkStaffFilter');
    const bookerId = bkSel ? (parseInt(bkSel.value) || 0) : APP_STATE.activeBookerId;

    try {
        const qs = new URLSearchParams({ action: 'booker_dashboard', from_date: fromDate, to_date: toDate, status, booker_id: bookerId });
        const res = await fetch(`${APP_CONFIG.apiUrl}?${qs.toString()}`);
        const json = await res.json();
        if (!json.success) return;

        const d = json.data;
        const k = d.kpis || {};
        document.getElementById('bkKpiCount').textContent = `${k.total_orders || 0} Orders`;
        document.getElementById('bkKpiCartons').textContent = `${Number(k.total_cartons || 0).toLocaleString()} Ctns`;
        document.getElementById('bkKpiValue').textContent = fmtRs(k.net_amount);
        document.getElementById('bkKpiAvg').textContent = `Avg: ${fmtRs(k.avg_order_value)}`;
        document.getElementById('bkKpiMarketCredit').textContent = fmtRs(k.market_credit);
        document.getElementById('bkKpiDebtorShops').textContent = `${k.debtor_shops_count || 0} Debtor Shops`;
        document.getElementById('bkChartRangeLabel').textContent = `${d.from_date} to ${d.to_date}`;

        renderSvgBarChart('bkChartContainer', d.chart_series || [], 'net_amount', 'label', 'orders_count', '#0d6efd');

        const sc = k.status_counts || {};
        document.getElementById('bkStatusChips').innerHTML = [
            `<span class="badge bg-primary-subtle text-primary border">Confirmed: ${sc.confirmed || 0}</span>`,
            `<span class="badge bg-info-subtle text-info border">Loaded/Van: ${sc.loaded || 0}</span>`,
            `<span class="badge bg-success-subtle text-success border">Delivered: ${sc.delivered || 0}</span>`,
            `<span class="badge bg-secondary-subtle text-secondary border">Draft: ${sc.draft || 0}</span>`,
            `<span class="badge bg-danger-subtle text-danger border">Cancelled: ${sc.cancelled || 0}</span>`
        ].join('');

        const ordEl = document.getElementById('bkOrdersList');
        const orders = d.orders || [];
        ordEl.innerHTML = orders.length ? orders.map(o => {
            const stColors = { delivered:'success', confirmed:'primary', loaded:'info', partially_loaded:'info', dispatched:'info', draft:'secondary', cancelled:'danger' };
            const col = stColors[o.status] || 'secondary';
            return `
                <div class="p-2 border rounded-3 mb-2 bg-light">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <strong class="text-dark">${escHtml(o.shop_name)}</strong>
                            <div class="text-muted" style="font-size:11px;">${escHtml(o.order_number)} • ${escHtml(o.order_date)} • ${escHtml(o.area_name || '-')}</div>
                        </div>
                        <span class="badge bg-${col} text-uppercase">${escHtml(o.status)}</span>
                    </div>
                    <div class="d-flex justify-content-between align-items-center mt-1 pt-1 border-top" style="font-size:12px;">
                        <span class="text-muted">${o.items_count} items • ${Number(o.total_cartons || 0)} Ctn</span>
                        <strong class="text-success">${fmtRs(o.net_amount)}</strong>
                    </div>
                </div>
            `;
        }).join('') : '<div class="text-center text-muted small py-3">No orders booked in this period.</div>';

        const debEl = document.getElementById('bkDebtorsList');
        const debtors = d.debtor_shops || [];
        debEl.innerHTML = debtors.length ? debtors.map(c => `
            <div class="p-2 border rounded-3 mb-2 d-flex justify-content-between align-items-center">
                <div class="min-w-0">
                    <strong class="d-block text-truncate">${escHtml(c.shop_name)}</strong>
                    <small class="text-muted">${escHtml(c.area_name || '-')} • ${escHtml(c.customer_code || '')}</small>
                </div>
                <div class="text-end flex-shrink-0 ms-2">
                    <strong class="text-danger d-block">${fmtRs(c.current_balance)}</strong>
                    ${c.phone ? `<a href="tel:${escHtml(c.phone)}" class="badge bg-light text-dark border text-decoration-none"><i class="bi bi-telephone"></i> Call</a>` : ''}
                </div>
            </div>
        `).join('') : '<div class="text-center text-muted small py-3">Zero outstanding udhaar under your shops!</div>';
    } catch (err) {
        console.error(err);
    }
}

// -----------------------------------------------------------------
// 11. RECOVERY OFFICER & EXTRA CUSTOMER PAYMENTS
// -----------------------------------------------------------------
function switchRecoverySubTab(sub) {
    document.getElementById('recSubDebtorsPane').style.display = sub === 'debtors' ? 'block' : 'none';
    document.getElementById('recSubHistoryPane').style.display = sub === 'history' ? 'block' : 'none';
    document.getElementById('btnRecSubDebtors').classList.toggle('active', sub === 'debtors');
    document.getElementById('btnRecSubHistory').classList.toggle('active', sub === 'history');
    if (sub === 'history') loadFieldRecoveries();
}

async function loadDebtorCustomers() {
    if (!document.getElementById('recDebtorsList')) return;
    const areaId = document.getElementById('recAreaFilter')?.value || 0;
    const debtorsOnly = document.getElementById('recDebtorsOnlyToggle')?.checked ? 1 : 0;
    try {
        const res = await fetch(`${APP_CONFIG.apiUrl}?action=debtor_customers&area_id=${areaId}&debtors_only=${debtorsOnly}`);
        const json = await res.json();
        if (json.success) {
            APP_STATE.debtorCustomers = json.data || [];
            filterDebtorCustomers();
        }
    } catch (err) {
        console.error(err);
    }
}

function filterDebtorCustomers() {
    const q = (document.getElementById('recDebtorSearch')?.value || '').toLowerCase().trim();
    const list = (APP_STATE.debtorCustomers || []).filter(c => {
        if (!q) return true;
        return (c.shop_name || '').toLowerCase().includes(q)
            || (c.phone || '').toLowerCase().includes(q)
            || (c.area_name || '').toLowerCase().includes(q);
    });
    const el = document.getElementById('recDebtorsList');
    if (!el) return;
    const canCollect = APP_CONFIG.permissions && APP_CONFIG.permissions.recovery_collect;
    el.innerHTML = list.length ? list.map(c => `
        <div class="p-2 border rounded-3 mb-2 d-flex justify-content-between align-items-center bg-white">
            <div class="min-w-0">
                <strong class="d-block text-truncate">${escHtml(c.shop_name)}</strong>
                <small class="text-muted">${escHtml(c.area_name || '-')} • ${escHtml(c.booker_name || 'Unassigned')}</small>
                <div class="fw-bold ${Number(c.current_balance) > 0 ? 'text-danger' : 'text-success'}" style="font-size:12px;">
                    Bal: ${fmtRs(c.current_balance)}
                </div>
            </div>
            <div class="d-flex gap-1 flex-shrink-0 ms-2">
                ${c.phone ? `<a href="tel:${escHtml(c.phone)}" class="btn btn-sm btn-outline-secondary py-1 px-2"><i class="bi bi-telephone"></i></a>` : ''}
                ${canCollect ? `<button class="btn btn-sm btn-success fw-bold py-1 px-2" onclick="openRecoveryModal(${c.id})"><i class="bi bi-cash-coin me-1"></i>Collect</button>` : ''}
            </div>
        </div>
    `).join('') : '<div class="text-center text-muted small py-3">No customers match this filter.</div>';
}

async function openRecoveryModal(preCustomerId = 0) {
    const sel = document.getElementById('recModalCustomerId');
    if (!sel) return;
    if (APP_STATE.debtorCustomers.length === 0 && APP_STATE.customers.length === 0) {
        try {
            const res = await fetch(`${APP_CONFIG.apiUrl}?action=debtor_customers&debtors_only=0`);
            const json = await res.json();
            if (json.success) APP_STATE.debtorCustomers = json.data || [];
        } catch (e) {}
    }
    const pool = APP_STATE.debtorCustomers.length ? APP_STATE.debtorCustomers : APP_STATE.customers;
    sel.innerHTML = '<option value="">Select Customer / Shop...</option>' + pool.map(c =>
        `<option value="${c.id}" data-bal="${c.current_balance}">${escHtml(c.shop_name)} (${fmtRs(c.current_balance)})</option>`
    ).join('');
    if (preCustomerId > 0) sel.value = String(preCustomerId);
    document.getElementById('recModalAmount').value = '';
    document.getElementById('recModalDiscount').value = '0';
    document.getElementById('recModalRefNo').value = '';
    document.getElementById('recModalNotes').value = '';
    const accWrap = document.getElementById('recModalAccWrap');
    if (accWrap) accWrap.style.display = (APP_STATE.accounts && APP_STATE.accounts.length) ? 'block' : 'none';
    onRecoveryCustomerChanged();
    document.getElementById('modalRecoverySheet').classList.add('show');
}

function closeRecoveryModal() {
    document.getElementById('modalRecoverySheet')?.classList.remove('show');
}

function onRecoveryCustomerChanged() {
    const sel = document.getElementById('recModalCustomerId');
    const opt = sel?.options[sel.selectedIndex];
    const bal = opt && opt.dataset.bal ? parseFloat(opt.dataset.bal) : 0;
    document.getElementById('recModalCurrentBal').textContent = fmtRs(bal);
    updateRecoveryPreview();
}

function updateRecoveryPreview() {
    const sel = document.getElementById('recModalCustomerId');
    const opt = sel?.options[sel.selectedIndex];
    const bal = opt && opt.dataset.bal ? parseFloat(opt.dataset.bal) : 0;
    const amt = parseFloat(document.getElementById('recModalAmount')?.value || 0);
    const disc = parseFloat(document.getElementById('recModalDiscount')?.value || 0);
    const exp = bal - (amt + disc);
    document.getElementById('recModalPreviewText').innerHTML = `Expected Balance After Head Office Approval: <strong class="${exp < 0 ? 'text-success' : 'text-dark'}">${fmtRs(exp)}${exp < 0 ? ' (Advance Credit)' : ''}</strong>`;
}

async function submitFieldRecovery() {
    const cid = parseInt(document.getElementById('recModalCustomerId')?.value || 0);
    const amt = parseFloat(document.getElementById('recModalAmount')?.value || 0);
    const disc = parseFloat(document.getElementById('recModalDiscount')?.value || 0);
    const mode = document.getElementById('recModalMode')?.value || 'cash';
    const dt   = document.getElementById('recModalDate')?.value || '';
    const ref  = document.getElementById('recModalRefNo')?.value || '';
    const acc  = parseInt(document.getElementById('recModalAccountId')?.value || 0);
    const notes = document.getElementById('recModalNotes')?.value || '';

    if (!cid) return showToast('Please select a customer.');
    if (amt <= 0) return showToast('Enter a positive collected amount.');

    try {
        const res = await fetch(`${APP_CONFIG.apiUrl}?action=submit_field_recovery`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                customer_id: cid, amount: amt, discount_amount: disc,
                payment_mode: mode, recovery_date: dt, reference_no: ref,
                account_id: acc || null, notes: notes
            })
        });
        const json = await res.json();
        if (json.success) {
            showToast(json.message);
            closeRecoveryModal();
            switchRecoverySubTab('history');
            await loadDailySummary();
            await loadPendingApprovalsQueue();
        } else {
            showToast('Error: ' + json.message);
        }
    } catch (err) {
        console.error(err);
        showToast('Network error submitting recovery.');
    }
}

async function loadFieldRecoveries() {
    const el = document.getElementById('recHistoryList');
    if (!el) return;
    const st = document.getElementById('recStatusFilter')?.value || '';
    try {
        const res = await fetch(`${APP_CONFIG.apiUrl}?action=get_field_recoveries&status=${encodeURIComponent(st)}`);
        const json = await res.json();
        if (!json.success) return;
        const rows = json.data || [];
        el.innerHTML = rows.length ? rows.map(r => {
            const badges = {
                pending_approval: '<span class="badge bg-warning text-dark">Pending Approval</span>',
                approved: '<span class="badge bg-success">Approved & Posted</span>',
                rejected: '<span class="badge bg-danger">Rejected</span>'
            };
            return `
                <div class="p-2 border rounded-3 mb-2 bg-white">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <strong>${escHtml(r.shop_name)}</strong>
                            <div class="text-muted" style="font-size:11px;">${escHtml(r.receipt_ref)} • ${escHtml(r.recovery_date)} • ${escHtml(r.payment_mode.toUpperCase())}</div>
                        </div>
                        ${badges[r.status] || ''}
                    </div>
                    <div class="d-flex justify-content-between align-items-center mt-1 pt-1 border-top" style="font-size:12px;">
                        <span class="text-muted">${r.payment_number ? 'Receipt: #' + escHtml(r.payment_number) : (r.review_notes ? escHtml(r.review_notes) : escHtml(r.notes || 'Awaiting Head Office review'))}</span>
                        <strong class="text-success fs-6">${fmtRs(r.amount)}</strong>
                    </div>
                </div>
            `;
        }).join('') : '<div class="text-center text-muted small py-3">No field recoveries recorded yet.</div>';
    } catch (err) {
        console.error(err);
    }
}

// -----------------------------------------------------------------
// 12. HEAD OFFICE APPROVALS QUEUE (HANDOVERS & RECOVERIES)
// -----------------------------------------------------------------
async function loadPendingApprovalsQueue() {
    const hoEl = document.getElementById('pendingHandoversQueue');
    const frEl = document.getElementById('pendingRecoveriesQueue');
    if (!hoEl && !frEl) return;
    try {
        const [resRuns, resRecs] = await Promise.all([
            fetch(`${APP_CONFIG.apiUrl}?action=delivery_runs&pending_approvals=1`),
            fetch(`${APP_CONFIG.apiUrl}?action=get_field_recoveries&status=pending_approval`)
        ]);
        const runsJson = await resRuns.json();
        const recsJson = await resRecs.json();
        const runs = runsJson.success ? (runsJson.data || []) : [];
        const recs = recsJson.success ? (recsJson.data || []) : [];

        const totalPending = runs.length + recs.length;
        ['navApprovalsBadge', 'verifyApprovalsBadge'].forEach(bid => {
            const b = document.getElementById(bid);
            if (b) {
                b.textContent = totalPending;
                b.style.display = totalPending > 0 ? 'inline-block' : 'none';
            }
        });

        if (hoEl) {
            hoEl.innerHTML = `<h6 class="small fw-bold text-primary mb-2"><i class="bi bi-truck me-1"></i> Salesman Cash Handovers (${runs.length})</h6>` +
                (runs.length ? runs.map(r => `
                    <div class="p-2 border rounded-3 mb-2 bg-light">
                        <div class="d-flex justify-content-between align-items-start mb-1">
                            <div>
                                <strong>${escHtml(r.run_number)} — ${escHtml(r.salesman_name)}</strong>
                                <div class="text-muted" style="font-size:11px;">${escHtml(r.run_date)} • ${r.total_bills} Bills</div>
                            </div>
                            <span class="badge bg-warning text-dark">Pending</span>
                        </div>
                        <div class="small mb-2">
                            Declared: <strong class="text-success">${fmtRs(r.handover_cash_declared || r.total_cash_collected)}</strong>
                            • Collect Total: <strong>${fmtRs(r.total_cash_collected)}</strong>
                            ${Number(r.total_excess_collected) > 0 ? `<div class="text-primary fw-bold">Excess -> Customer Balance: ${fmtRs(r.total_excess_collected)}</div>` : ''}
                        </div>
                        <div class="d-flex gap-2">
                            <button class="btn btn-sm btn-success flex-grow-1 fw-bold" onclick="approveHandoverRun(${r.id}, ${Number(r.handover_cash_declared || r.total_cash_collected)})"><i class="bi bi-check-circle me-1"></i>Approve &amp; Settle</button>
                            <button class="btn btn-sm btn-outline-danger" onclick="rejectHandoverRun(${r.id})">Reject</button>
                        </div>
                    </div>
                `).join('') : '<div class="text-muted small py-2 mb-2">No pending cash handovers.</div>');
        }

        if (frEl) {
            frEl.innerHTML = `<h6 class="small fw-bold text-success mb-2"><i class="bi bi-currency-exchange me-1"></i> Field Customer Recoveries (${recs.length})</h6>` +
                (recs.length ? recs.map(r => `
                    <div class="p-2 border rounded-3 mb-2 bg-light">
                        <div class="d-flex justify-content-between align-items-start mb-1">
                            <div>
                                <strong>${escHtml(r.shop_name)}</strong>
                                <div class="text-muted" style="font-size:11px;">${escHtml(r.receipt_ref)} • By ${escHtml(r.collector_name || '-')} • ${escHtml(r.payment_mode)}</div>
                            </div>
                            <strong class="text-success">${fmtRs(r.amount)}</strong>
                        </div>
                        <div class="d-flex gap-2 mt-2">
                            <button class="btn btn-sm btn-success flex-grow-1 fw-bold" onclick="approveFieldRecoveryItem(${r.id})"><i class="bi bi-check-circle me-1"></i>Approve &amp; Post Ledger</button>
                            <button class="btn btn-sm btn-outline-danger" onclick="rejectFieldRecoveryItem(${r.id})">Reject</button>
                        </div>
                    </div>
                `).join('') : '<div class="text-muted small py-2">No pending field recoveries.</div>');
        }
    } catch (err) {
        console.error(err);
    }
}

async function approveHandoverRun(runId, cashReceived) {
    if (!confirm('Approve salesman cash handover, finalize route invoices, and update customer balances?')) return;
    try {
        const res = await fetch(`${APP_CONFIG.apiUrl}?action=approve_handover`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ delivery_run_id: runId, cash_received: cashReceived, remarks: 'Approved by Head Office Reviewer' })
        });
        const json = await res.json();
        showToast(json.success ? json.message : ('Error: ' + json.message));
        if (json.success) {
            await Promise.all([loadPendingApprovalsQueue(), loadDeliveryRuns(), loadDailySummary()]);
        }
    } catch (e) { console.error(e); }
}

async function rejectHandoverRun(runId) {
    const reason = prompt('Reason for returning handover to salesman:', 'Cash count mismatch / verify stop entries');
    if (reason === null) return;
    try {
        const res = await fetch(`${APP_CONFIG.apiUrl}?action=reject_handover`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ delivery_run_id: runId, reason })
        });
        const json = await res.json();
        showToast(json.success ? json.message : ('Error: ' + json.message));
        if (json.success) {
            await Promise.all([loadPendingApprovalsQueue(), loadDeliveryRuns(), loadDailySummary()]);
        }
    } catch (e) { console.error(e); }
}

async function approveFieldRecoveryItem(recoveryId) {
    if (!confirm('Approve recovery receipt and post to customer ledger + cash/bank account?')) return;
    try {
        const res = await fetch(`${APP_CONFIG.apiUrl}?action=approve_field_recovery`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ recovery_id: recoveryId, review_notes: 'Approved via Mobile Approvals' })
        });
        const json = await res.json();
        showToast(json.success ? json.message : ('Error: ' + json.message));
        if (json.success) {
            await Promise.all([loadPendingApprovalsQueue(), loadFieldRecoveries(), loadDailySummary(), loadDebtorCustomers()]);
        }
    } catch (e) { console.error(e); }
}

async function rejectFieldRecoveryItem(recoveryId) {
    const reason = prompt('Reason for rejecting recovery:', 'Payment not verified');
    if (reason === null) return;
    try {
        const res = await fetch(`${APP_CONFIG.apiUrl}?action=reject_field_recovery`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ recovery_id: recoveryId, review_notes: reason })
        });
        const json = await res.json();
        showToast(json.success ? json.message : ('Error: ' + json.message));
        if (json.success) {
            await Promise.all([loadPendingApprovalsQueue(), loadFieldRecoveries(), loadDailySummary()]);
        }
    } catch (e) { console.error(e); }
}

// -----------------------------------------------------------------
// 13. SUPER ADMIN EXECUTIVE MOBILE REPORTS
// -----------------------------------------------------------------
function setReportPreset(preset) {
    const today = new Date();
    const toStr = today.toISOString().slice(0, 10);
    let from = new Date(today);
    if (preset === '7d') from.setDate(today.getDate() - 6);
    else if (preset === 'month') from = new Date(today.getFullYear(), today.getMonth(), 1);
    document.getElementById('rptFromDate').value = from.toISOString().slice(0, 10);
    document.getElementById('rptToDate').value = toStr;
    loadAdminReports();
}

function switchReportSubTab(sub) {
    const map = { closing: 'rptSubClosing', bookers: 'rptSubBookers', credit: 'rptSubCredit', stock: 'rptSubStock' };
    const btns = { closing: 'btnRptClosing', bookers: 'btnRptBookers', credit: 'btnRptCredit', stock: 'btnRptStock' };
    Object.keys(map).forEach(k => {
        const p = document.getElementById(map[k]);
        const b = document.getElementById(btns[k]);
        if (p) p.style.display = (k === sub) ? 'block' : 'none';
        if (b) b.classList.toggle('active', k === sub);
    });
}

async function loadAdminReports() {
    const fromEl = document.getElementById('rptFromDate');
    if (!fromEl) return;
    const fromDate = fromEl.value;
    const toDate   = document.getElementById('rptToDate').value;
    try {
        const res = await fetch(`${APP_CONFIG.apiUrl}?action=admin_reports&from_date=${encodeURIComponent(fromDate)}&to_date=${encodeURIComponent(toDate)}`);
        const json = await res.json();
        if (!json.success) return;
        const d = json.data;
        const dc = d.daily_closing || {};
        const mc = d.market_credit || {};
        const ag = mc.aging || {};
        const st = d.stock_summary || {};
        const pl = d.profit_loss || {};
        const pa = d.pending_approvals || {};

        // 1. Overview & Closing
        document.getElementById('rptSubClosing').innerHTML = `
            ${pa.total_count > 0 ? `
                <div class="alert alert-warning py-2 px-3 small mb-2 d-flex justify-content-between align-items-center" onclick="switchTab('verify'); switchVerifySubTab('approvals');" style="cursor:pointer;">
                    <span><i class="bi bi-hourglass-split me-1"></i><strong>${pa.total_count} Pending Approvals</strong> (${pa.handovers_count} Handovers, ${pa.recoveries_count} Recoveries)</span>
                    <span class="badge bg-dark">Review</span>
                </div>
            ` : ''}
            <div class="app-stat-grid mb-2">
                <div class="app-stat-card"><div><div class="text-muted" style="font-size:11px;">Net Invoiced Sales</div><strong class="text-primary fs-6">${fmtRs(dc.net_sales)}</strong><small class="d-block text-muted">${dc.invoices_count || 0} Bills</small></div></div>
                <div class="app-stat-card"><div><div class="text-muted" style="font-size:11px;">Receipts Collected</div><strong class="text-success fs-6">${fmtRs(dc.receipts_cash)}</strong><small class="d-block text-muted">Bill Cash: ${fmtRs(dc.invoice_cash)}</small></div></div>
                <div class="app-stat-card"><div><div class="text-muted" style="font-size:11px;">Sales Returns</div><strong class="text-warning fs-6">${fmtRs(dc.returns_value)}</strong></div></div>
                <div class="app-stat-card"><div><div class="text-muted" style="font-size:11px;">Expenses</div><strong class="text-danger fs-6">${fmtRs(dc.expenses)}</strong></div></div>
                <div class="app-stat-card span-full">
                    <div class="d-flex justify-content-between align-items-center w-100">
                        <div><div class="text-muted" style="font-size:11px;">Total Cash, Banks &amp; Wallets Balance</div><strong class="text-success fs-5">${fmtRs(dc.cash_bank_total)}</strong></div>
                        <i class="bi bi-bank fs-3 text-success opacity-50"></i>
                    </div>
                </div>
            </div>
            <div class="app-card mb-2">
                <h6 class="small fw-bold text-navy mb-2"><i class="bi bi-graph-up me-1 text-primary"></i> Daily Sales Trend (${escHtml(d.from_date)} - ${escHtml(d.to_date)})</h6>
                <div class="chart-svg-wrap" id="rptSalesChart"></div>
            </div>
            <div class="app-card">
                <h6 class="small fw-bold text-navy mb-2">Liquid Cash &amp; Bank Accounts</h6>
                ${(dc.liquid_accounts || []).map(ac => `
                    <div class="d-flex justify-content-between py-1 border-bottom small">
                        <span>${escHtml(ac.account_code)} - ${escHtml(ac.account_name)}</span>
                        <strong class="text-success">${fmtRs(ac.current_balance)}</strong>
                    </div>
                `).join('')}
            </div>
        `;
        renderSvgBarChart('rptSalesChart', d.sales_trend || [], 'net_sales', 'label', 'bills_count', '#10b981');

        // 2. Booker Performance
        const bp = d.booker_performance || [];
        document.getElementById('rptSubBookers').innerHTML = `
            <div class="app-card mb-2">
                <h6 class="small fw-bold text-navy mb-2"><i class="bi bi-bar-chart me-1 text-primary"></i> Booker Orders Comparison</h6>
                <div class="chart-svg-wrap" id="rptBookersChart"></div>
            </div>
            <div class="app-card">
                <h6 class="small fw-bold text-navy mb-2">Order Bookers Summary</h6>
                ${bp.map(b => `
                    <div class="p-2 border rounded-3 mb-2 bg-light">
                        <div class="d-flex justify-content-between">
                            <strong>${escHtml(b.booker_name)}</strong>
                            <span class="badge bg-primary-subtle text-primary">${b.orders_count} Orders</span>
                        </div>
                        <div class="d-flex justify-content-between small mt-1">
                            <span>Booked: <strong class="text-success">${fmtRs(b.orders_value)}</strong></span>
                            <span>Billed: <strong>${fmtRs(b.net_sales)}</strong></span>
                            <span>Udhaar: <strong class="text-danger">${fmtRs(b.market_credit)}</strong></span>
                        </div>
                    </div>
                `).join('')}
            </div>
        `;
        renderSvgBarChart('rptBookersChart', bp.map(b => ({ name: (b.booker_name || '').split(' ')[0], val: b.orders_value, cnt: b.orders_count })), 'val', 'name', 'cnt', '#0d6efd');

        // 3. Market Credit & Aging
        const totalAg = Math.max(1, (ag['0_15'] || 0) + (ag['16_30'] || 0) + (ag['31_60'] || 0) + (ag['60_plus'] || 0));
        const agRow = (lbl, val, cls) => `
            <div class="mb-2">
                <div class="d-flex justify-content-between small mb-1"><span>${lbl}</span><strong>${fmtRs(val)}</strong></div>
                <div class="progress" style="height:8px;"><div class="progress-bar ${cls}" style="width:${Math.round((val / totalAg) * 100)}%"></div></div>
            </div>
        `;
        document.getElementById('rptSubCredit').innerHTML = `
            <div class="app-card mb-2">
                <div class="text-muted small">Total Market Receivables (Udhaar)</div>
                <div class="fs-4 fw-bold text-danger mb-2">${fmtRs(mc.total_receivables)}</div>
                ${agRow('0 - 15 Days (Current)', ag['0_15'] || 0, 'bg-success')}
                ${agRow('16 - 30 Days', ag['16_30'] || 0, 'bg-info')}
                ${agRow('31 - 60 Days', ag['31_60'] || 0, 'bg-warning')}
                ${agRow('60+ Days Overdue', ag['60_plus'] || 0, 'bg-danger')}
            </div>
            <div class="app-card">
                <h6 class="small fw-bold text-navy mb-2">Top Debtor Shops</h6>
                ${(mc.top_debtors || []).map(c => `
                    <div class="d-flex justify-content-between align-items-center py-2 border-bottom">
                        <div class="min-w-0">
                            <strong class="d-block text-truncate small">${escHtml(c.shop_name)}</strong>
                            <small class="text-muted">${escHtml(c.area_name || '-')} • ${escHtml(c.booker_name || '-')}</small>
                        </div>
                        <div class="text-end flex-shrink-0 ms-2">
                            <strong class="text-danger small d-block">${fmtRs(c.current_balance)}</strong>
                            ${c.phone ? `<a href="tel:${escHtml(c.phone)}" class="badge bg-light text-dark border text-decoration-none">Call</a>` : ''}
                        </div>
                    </div>
                `).join('')}
            </div>
        `;

        // 4. Stock Valuation & P&L
        document.getElementById('rptSubStock').innerHTML = `
            <div class="app-card mb-2">
                <h6 class="small fw-bold text-navy mb-2"><i class="bi bi-boxes me-1 text-info"></i> Inventory &amp; Stock Valuation</h6>
                <div class="row g-2 text-center mb-2">
                    <div class="col-4"><div class="p-2 bg-light rounded-3"><small class="text-muted d-block">Active SKUs</small><strong>${st.active_skus || 0}</strong></div></div>
                    <div class="col-4"><div class="p-2 bg-light rounded-3"><small class="text-muted d-block">Saleable Pcs</small><strong>${Number(st.saleable_pieces || 0).toLocaleString()}</strong></div></div>
                    <div class="col-4"><div class="p-2 bg-light rounded-3"><small class="text-muted d-block">Low Stock</small><strong class="text-danger">${st.low_stock_count || 0}</strong></div></div>
                </div>
                <div class="p-2 bg-success bg-opacity-10 rounded-3 d-flex justify-content-between align-items-center mb-2">
                    <span class="small fw-bold text-success">Total Stock Cost Valuation</span>
                    <strong class="text-success fs-6">${fmtRs(st.total_valuation)}</strong>
                </div>
                ${(st.low_stock_items || []).length ? `<div class="small fw-bold text-danger mt-2 mb-1">Low Stock Alerts:</div>` + st.low_stock_items.map(ls => `
                    <div class="d-flex justify-content-between py-1 border-bottom small">
                        <span class="text-truncate">${escHtml(ls.product_name)}</span>
                        <span class="badge bg-danger-subtle text-danger">${Number(ls.stock_qty)} / Min ${Number(ls.min_stock_level)}</span>
                    </div>
                `).join('') : ''}
            </div>
            <div class="app-card">
                <h6 class="small fw-bold text-navy mb-2"><i class="bi bi-calculator me-1 text-primary"></i> Profit &amp; Loss (${escHtml(d.from_date)} - ${escHtml(d.to_date)})</h6>
                <div class="d-flex justify-content-between py-1 border-bottom small"><span>Gross Sales</span><strong>${fmtRs(pl.gross_sales)}</strong></div>
                <div class="d-flex justify-content-between py-1 border-bottom small text-danger"><span>Less: Discounts</span><span>- ${fmtRs(pl.discounts)}</span></div>
                <div class="d-flex justify-content-between py-1 border-bottom small text-warning"><span>Less: Sales Returns</span><span>- ${fmtRs(pl.returns)}</span></div>
                <div class="d-flex justify-content-between py-1 border-bottom small fw-bold"><span>Net Sales</span><span>${fmtRs(pl.net_sales)}</span></div>
                <div class="d-flex justify-content-between py-1 border-bottom small text-muted"><span>Less: COGS</span><span>- ${fmtRs(pl.cogs)}</span></div>
                <div class="d-flex justify-content-between py-1 border-bottom small fw-bold text-primary"><span>Gross Profit</span><span>${fmtRs(pl.gross_profit)}</span></div>
                <div class="d-flex justify-content-between py-1 border-bottom small text-danger"><span>Less: Operating Expenses</span><span>- ${fmtRs(pl.expenses)}</span></div>
                <div class="d-flex justify-content-between pt-2 fs-6 fw-bold ${Number(pl.net_profit) >= 0 ? 'text-success' : 'text-danger'}">
                    <span>Net Profit / Loss</span>
                    <span>${fmtRs(pl.net_profit)}</span>
                </div>
            </div>
        `;
    } catch (err) {
        console.error(err);
    }
}

// -----------------------------------------------------------------
// 9. LINKED CUSTOMER LEDGERS & FULL KHATA VIEWER
// -----------------------------------------------------------------
let LEDGER_DIR_CACHE = [];
let LEDGER_DIR_LOADED = false;
let LEDGER_BAL_FILTER = 'all';
let ACTIVE_LEDGER_CUSTOMER_ID = 0;

function setLedgerBalanceFilter(mode) {
    LEDGER_BAL_FILTER = mode || 'all';
    const map = {
        all: 'btnLedgerFiltAll',
        debtors: 'btnLedgerFiltDr',
        advance: 'btnLedgerFiltCr',
        zero: 'btnLedgerFiltZero',
    };
    Object.entries(map).forEach(([k, id]) => {
        const el = document.getElementById(id);
        if (!el) return;
        el.classList.toggle('active', k === LEDGER_BAL_FILTER);
    });
    renderLedgerDirectory();
}

async function loadLedgerDirectory(forceReload = false) {
    const container = document.getElementById('ledgerCustomersList');
    if (!container) return;
    if (LEDGER_DIR_LOADED && !forceReload) {
        renderLedgerDirectory();
        return;
    }
    container.innerHTML = '<div class="text-center text-muted small py-4">Loading linked customers...</div>';
    try {
        const res = await fetch(`${APP_CONFIG.apiUrl}?action=customers&include_inactive=1`);
        const json = await res.json();
        if (!json.success) {
            container.innerHTML = `<div class="app-card text-center text-danger small">${escHtml(json.message || 'Unable to load customers.')}</div>`;
            return;
        }
        LEDGER_DIR_CACHE = Array.isArray(json.data) ? json.data : [];
        LEDGER_DIR_LOADED = true;
        renderLedgerDirectory();
    } catch (err) {
        console.error(err);
        container.innerHTML = '<div class="app-card text-center text-danger small">Network error loading customer list.</div>';
    }
}

function renderLedgerDirectory() {
    const container = document.getElementById('ledgerCustomersList');
    if (!container) return;

    const q = (document.getElementById('ledgerCustSearchInput')?.value || '').trim().toLowerCase();
    const areaId = parseInt(document.getElementById('ledgerAreaFilter')?.value || '0') || 0;

    const filtered = LEDGER_DIR_CACHE.filter(c => {
        if (areaId > 0 && parseInt(c.area_id) !== areaId) return false;
        const bal = Number(c.current_balance || 0);
        if (LEDGER_BAL_FILTER === 'debtors' && bal <= 0.01) return false;
        if (LEDGER_BAL_FILTER === 'advance' && bal >= -0.01) return false;
        if (LEDGER_BAL_FILTER === 'zero' && Math.abs(bal) > 0.01) return false;
        if (q) {
            const hay = `${c.shop_name || ''} ${c.owner_name || ''} ${c.customer_code || ''} ${c.phone || ''} ${c.area_name || ''}`.toLowerCase();
            if (!hay.includes(q)) return false;
        }
        return true;
    });

    let totalDr = 0;
    let totalNet = 0;
    filtered.forEach(c => {
        const b = Number(c.current_balance || 0);
        if (b > 0) totalDr += b;
        totalNet += b;
    });
    if (document.getElementById('ledgerSummaryCount')) document.getElementById('ledgerSummaryCount').textContent = filtered.length;
    if (document.getElementById('ledgerSummaryDr')) document.getElementById('ledgerSummaryDr').textContent = fmtRs(totalDr);
    if (document.getElementById('ledgerSummaryNet')) document.getElementById('ledgerSummaryNet').textContent = fmtRs(totalNet);

    if (filtered.length === 0) {
        container.innerHTML = `<div class="app-card text-center text-muted small py-4">${LEDGER_DIR_CACHE.length === 0 ? 'No customers are currently linked to your Order Booker.' : 'No linked customers match your filter.'}</div>`;
        return;
    }

    container.innerHTML = filtered.map(c => {
        const bal = Number(c.current_balance || 0);
        const balCls = bal > 0.01 ? 'text-danger' : (bal < -0.01 ? 'text-primary' : 'text-muted');
        const badgeHtml = bal > 0.01
            ? '<span class="badge bg-danger-subtle text-danger" style="font-size:10px;">Receivable (Dr)</span>'
            : (bal < -0.01
                ? '<span class="badge bg-primary-subtle text-primary" style="font-size:10px;">Advance (Cr)</span>'
                : '<span class="badge bg-light text-muted border" style="font-size:10px;">Settled</span>');
        const inactiveBadge = (c.is_active !== undefined && parseInt(c.is_active) === 0)
            ? '<span class="badge bg-secondary-subtle text-secondary ms-1" style="font-size:9px;">Inactive</span>'
            : '';

        return `
            <div class="app-card mb-2 p-2">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div class="min-w-0">
                        <strong class="d-block text-truncate">${escHtml(c.shop_name)}${inactiveBadge}</strong>
                        <small class="text-muted d-block text-truncate">${escHtml(c.customer_code || '')} • ${escHtml(c.area_name || 'No Area')}${c.owner_name ? ' • ' + escHtml(c.owner_name) : ''}</small>
                        <div class="mt-1 d-flex align-items-center gap-2 flex-wrap">
                            ${badgeHtml}
                            ${c.phone ? `<a href="tel:${escHtml(c.phone)}" class="badge bg-light text-dark border text-decoration-none"><i class="bi bi-telephone me-1"></i>${escHtml(c.phone)}</a>` : ''}
                        </div>
                    </div>
                    <div class="text-end flex-shrink-0">
                        <div class="fw-bold ${balCls}" style="font-size:14px;">${fmtRs(bal)}</div>
                        <button type="button" class="btn btn-xs btn-primary rounded-pill mt-1 px-2 py-1" onclick="openCustomerLedgerModal(${parseInt(c.id)})">
                            <i class="bi bi-journal-text me-1"></i>Ledger
                        </button>
                    </div>
                </div>
            </div>
        `;
    }).join('');
}

async function openCustomerLedgerModal(customerId) {
    ACTIVE_LEDGER_CUSTOMER_ID = parseInt(customerId) || 0;
    if (ACTIVE_LEDGER_CUSTOMER_ID <= 0) return;

    document.getElementById('mdlLedgerFromDate').value = '';
    document.getElementById('mdlLedgerToDate').value = '';
    document.getElementById('mdlLedgerShopName').textContent = 'Loading Ledger...';
    document.getElementById('mdlLedgerMeta').textContent = '—';
    document.getElementById('mdlLedgerEntriesBody').innerHTML = '<div class="text-center py-4 text-muted small">Loading customer khata...</div>';

    const erpLink = document.getElementById('mdlLedgerErpLink');
    if (erpLink) {
        <?php if (can_access_erp() && has_permission('customers_statement')): ?>
        erpLink.href = `${APP_CONFIG.appUrl}/modules/customers/statement.php?view=single&id=${ACTIVE_LEDGER_CUSTOMER_ID}`;
        erpLink.classList.remove('d-none');
        <?php endif; ?>
    }

    document.getElementById('modalCustomerLedgerSheet').classList.add('show');
    await reloadCustomerLedgerModal();
}

function closeCustomerLedgerModal() {
    document.getElementById('modalCustomerLedgerSheet').classList.remove('show');
}

async function reloadCustomerLedgerModal() {
    if (ACTIVE_LEDGER_CUSTOMER_ID <= 0) return;
    const bodyEl = document.getElementById('mdlLedgerEntriesBody');
    bodyEl.innerHTML = '<div class="text-center py-4 text-muted small">Loading khata entries...</div>';

    const fromDate = document.getElementById('mdlLedgerFromDate').value || '';
    const toDate   = document.getElementById('mdlLedgerToDate').value || '';
    const qs = new URLSearchParams({
        action: 'customer_ledger',
        customer_id: String(ACTIVE_LEDGER_CUSTOMER_ID),
    });
    if (fromDate) qs.set('from_date', fromDate);
    if (toDate) qs.set('to_date', toDate);

    try {
        const res = await fetch(`${APP_CONFIG.apiUrl}?${qs.toString()}`);
        const json = await res.json();
        if (!json.success) {
            bodyEl.innerHTML = `<div class="alert alert-danger small">${escHtml(json.message || 'Access denied or ledger unavailable.')}</div>`;
            return;
        }
        const d = json.data;
        const c = d.customer || {};
        document.getElementById('mdlLedgerShopName').textContent = c.shop_name || 'Customer Ledger';
        document.getElementById('mdlLedgerMeta').textContent = `${c.customer_code || ''} • ${c.area_name || '-'} • Booker: ${c.booker_name || '-'}`;
        document.getElementById('mdlLedgerFromDate').value = d.from_date || '';
        document.getElementById('mdlLedgerToDate').value   = d.to_date || '';

        document.getElementById('mdlLedgerOpening').textContent = fmtRs(d.opening_balance);
        document.getElementById('mdlLedgerDebit').textContent   = fmtRs(d.total_debit);
        document.getElementById('mdlLedgerCredit').textContent  = fmtRs(d.total_credit);
        document.getElementById('mdlLedgerClosing').textContent = fmtRs(d.live_balance);

        const entries = Array.isArray(d.entries) ? d.entries : [];
        if (entries.length === 0) {
            bodyEl.innerHTML = '<div class="text-center py-4 text-muted small">No ledger transactions found in the selected period.</div>';
            return;
        }

        bodyEl.innerHTML = `
            <div class="list-group list-group-flush">
                ${entries.map(e => {
                    const dr = Number(e.debit || 0);
                    const cr = Number(e.credit || 0);
                    const rb = Number(e.running_balance || 0);
                    const rbCls = rb > 0.01 ? 'text-danger' : (rb < -0.01 ? 'text-primary' : 'text-muted');
                    return `
                        <div class="list-group-item px-1 py-2">
                            <div class="d-flex justify-content-between align-items-start gap-2">
                                <div class="min-w-0">
                                    <div class="fw-semibold small text-truncate">${escHtml(e.entry_number || e.reference_type || 'Entry')}</div>
                                    <div class="text-muted" style="font-size:11px;">${escHtml(e.entry_date)} • ${escHtml(e.description || '')}</div>
                                </div>
                                <div class="text-end flex-shrink-0" style="font-size:12px;">
                                    ${dr > 0 ? `<div class="text-danger fw-bold">+ ${fmtRs(dr)}</div>` : ''}
                                    ${cr > 0 ? `<div class="text-success fw-bold">- ${fmtRs(cr)}</div>` : ''}
                                    <div class="fw-semibold ${rbCls}" style="font-size:10px;">Bal: ${fmtRs(rb)}</div>
                                </div>
                            </div>
                        </div>
                    `;
                }).join('')}
            </div>
        `;
    } catch (err) {
        console.error(err);
        bodyEl.innerHTML = '<div class="alert alert-danger small">Network error loading ledger entries.</div>';
    }
}

async function mobileExportPdf(url, mode = 'download', fallbackName = 'Statement.pdf', btn = null) {
    let origHtml = '';
    if (btn) {
        origHtml = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';
    }
    const triggerDownload = (blob, name) => {
        const blobUrl = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = blobUrl;
        a.download = name;
        a.style.display = 'none';
        document.body.appendChild(a);
        a.click();
        setTimeout(() => {
            URL.revokeObjectURL(blobUrl);
            a.remove();
        }, 4000);
    };
    try {
        const res = await fetch(url, { credentials: 'same-origin' });
        if (!res.ok) {
            const msg = await res.text();
            throw new Error(msg || ('PDF export error (' + res.status + ')'));
        }
        const filename = (res.headers.get('X-PDF-Filename') || fallbackName).trim();
        const title    = (res.headers.get('X-PDF-Title') || 'Customer Statement').trim();
        const rawBlob  = await res.blob();
        const pdfBlob  = new Blob([rawBlob], { type: 'application/pdf' });

        if (window.AndroidDownloader && typeof window.AndroidDownloader.downloadBase64 === 'function') {
            const base64 = await new Promise((resolve, reject) => {
                const reader = new FileReader();
                reader.onload = () => resolve(String(reader.result || '').split(',')[1] || '');
                reader.onerror = () => reject(new Error('Failed to encode PDF for Android app.'));
                reader.readAsDataURL(pdfBlob);
            });
            if (typeof window.AndroidDownloader.downloadAndShareBase64 === 'function') {
                window.AndroidDownloader.downloadAndShareBase64(filename, base64);
            } else {
                window.AndroidDownloader.downloadBase64(filename, base64);
            }
            return;
        }

        if (mode === 'share' && typeof File !== 'undefined' && navigator.share) {
            const file = new File([pdfBlob], filename, { type: 'application/pdf' });
            if (!navigator.canShare || navigator.canShare({ files: [file] })) {
                try {
                    await navigator.share({ title, text: title, files: [file] });
                    showToast('PDF shared successfully.');
                    return;
                } catch (e) {
                    if (e && e.name === 'AbortError') return;
                }
            }
        }
        triggerDownload(pdfBlob, filename);
        showToast(mode === 'share' ? `Saved PDF (${filename}) — share from Downloads.` : `Downloaded ${filename}`);
    } catch (err) {
        showToast(err && err.message ? err.message : 'Unable to export PDF.');
    } finally {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = origHtml;
        }
    }
}

function exportMobilePartiesCreditPdf(mode, btn) {
    const areaId = parseInt(document.getElementById('ledgerAreaFilter')?.value || '0') || 0;
    const q = (document.getElementById('ledgerCustSearchInput')?.value || '').trim();
    const balMap = {
        all: 'all_customers',
        debtors: 'debit_only',
        advance: 'credit_only',
        zero: 'all_customers',
    };
    const qs = new URLSearchParams({
        mode: 'parties_credit',
        area_id: String(areaId),
        balance_type: balMap[LEDGER_BAL_FILTER] || 'all_balances',
    });
    if (q) qs.set('q', q);
    mobileExportPdf(`${APP_CONFIG.appUrl}/modules/customers/export_pdf.php?${qs.toString()}`, mode, 'Parties_Credit_Report.pdf', btn);
}

function exportMobileSingleLedgerPdf(mode, btn) {
    if (ACTIVE_LEDGER_CUSTOMER_ID <= 0) return;
    const fromDate = document.getElementById('mdlLedgerFromDate')?.value || '';
    const toDate   = document.getElementById('mdlLedgerToDate')?.value || '';
    const qs = new URLSearchParams({
        mode: 'single',
        id: String(ACTIVE_LEDGER_CUSTOMER_ID),
    });
    if (fromDate) qs.set('from_date', fromDate);
    if (toDate) qs.set('to_date', toDate);
    mobileExportPdf(`${APP_CONFIG.appUrl}/modules/customers/export_pdf.php?${qs.toString()}`, mode, `Customer_Ledger_${ACTIVE_LEDGER_CUSTOMER_ID}.pdf`, btn);
}

let PHARMA_ALERTS_CACHE = null;

async function loadMobilePharmaAlerts() {
    try {
        const res = await fetch(`${APP_CONFIG.apiUrl}?action=pharma_alerts`);
        const json = await res.json();
        if (!json.success || !json.data || !json.data.enabled) return;
        PHARMA_ALERTS_CACHE = json.data;
        const c = json.data.counts || {};
        const tot = parseInt(c.total_alert_batches || 0, 10);
        const exp = parseInt(c.expired_batches || 0, 10);
        const crit = parseInt(c.critical_batches || 0, 10);
        const near = parseInt(c.near_expiry_batches || 0, 10);

        const btnTop = document.getElementById('btnMobPharmaAlerts');
        const badgeTop = document.getElementById('mobPharmaAlertBadge');
        const banner = document.getElementById('mobPharmaHomeBanner');
        const bannerTxt = document.getElementById('mobPharmaBannerText');
        const bannerCnt = document.getElementById('mobPharmaBannerCount');

        if (tot > 0) {
            if (btnTop) btnTop.classList.remove('d-none');
            if (badgeTop) badgeTop.textContent = tot;
            if (banner) banner.classList.remove('d-none');
            if (bannerCnt) bannerCnt.textContent = tot;
            if (bannerTxt) bannerTxt.textContent = `${exp} Expired • ${crit} Critical (<= ${json.data.critical_days || 30}d) • ${near} Near Expiry`;
            triggerPharmaPhoneNotification(false);
        }
    } catch (err) {
        console.warn('Pharma alerts check skipped', err);
    }
}

function triggerPharmaPhoneNotification(forceSend = false) {
    if (!PHARMA_ALERTS_CACHE || !PHARMA_ALERTS_CACHE.enabled) return;
    const c = PHARMA_ALERTS_CACHE.counts || {};
    const tot = parseInt(c.total_alert_batches || 0, 10);
    if (tot <= 0) {
        if (forceSend) showToast('No expired or near-expiry medicine batches right now.');
        return;
    }

    const todayKey = 'dms_pharma_notif_' + new Date().toISOString().slice(0, 10) + '_' + tot + '_' + (c.expired_batches || 0);
    if (!forceSend) {
        try {
            if (localStorage.getItem(todayKey) === '1') return;
        } catch (e) {}
    }

    const exp  = parseInt(c.expired_batches || 0, 10);
    const crit = parseInt(c.critical_batches || 0, 10);
    const near = parseInt(c.near_expiry_batches || 0, 10);
    const title = exp > 0
        ? `Medicine Alert: ${exp} Expired, ${crit + near} Expiring Soon`
        : `Near-Expiry Medicine Alert (${tot} Batches)`;
    const summary = `${exp} Expired | ${crit} Critical | ${near} Near Expiry batches in stock.`;
    const topItems = (PHARMA_ALERTS_CACHE.items || []).slice(0, 4).map(it =>
        `${it.product_name} (${it.batch_no}, Exp ${it.expiry_date})`
    );
    const bigText = summary + (topItems.length ? '\n' + topItems.join('\n') : '');

    let dispatched = false;
    if (window.AndroidDownloader && typeof window.AndroidDownloader.showPharmaNotification === 'function') {
        window.AndroidDownloader.showPharmaNotification(202612, title, summary, bigText);
        dispatched = true;
    } else if ('Notification' in window) {
        if (Notification.permission === 'granted') {
            new Notification(title, { body: summary });
            dispatched = true;
        } else if (Notification.permission !== 'denied' && forceSend) {
            Notification.requestPermission().then(p => {
                if (p === 'granted') new Notification(title, { body: summary });
            });
        }
    }

    if (dispatched) {
        try { localStorage.setItem(todayKey, '1'); } catch (e) {}
        if (forceSend) showToast('Notification sent to device!');
    } else if (forceSend) {
        showToast(summary);
    }
}

function openPharmaAlertsModal() {
    const sheet = document.getElementById('modalPharmaAlertsSheet');
    if (!sheet) return;
    sheet.classList.add('show');
    const body = document.getElementById('mdlPharmaAlertsBody');
    if (!PHARMA_ALERTS_CACHE) {
        body.innerHTML = '<div class="text-center py-4 text-muted small">Loading alerts...</div>';
        loadMobilePharmaAlerts().then(renderPharmaAlertsModal);
    } else {
        renderPharmaAlertsModal();
    }
}

function closePharmaAlertsModal() {
    const sheet = document.getElementById('modalPharmaAlertsSheet');
    if (sheet) sheet.classList.remove('show');
}

function renderPharmaAlertsModal() {
    const body = document.getElementById('mdlPharmaAlertsBody');
    const sub  = document.getElementById('mdlPharmaAlertsSub');
    if (!body) return;
    const d = PHARMA_ALERTS_CACHE || { counts: {}, items: [] };
    const c = d.counts || {};
    if (sub) sub.textContent = `${c.expired_batches || 0} Expired • ${c.critical_batches || 0} Critical • ${c.near_expiry_batches || 0} Near Expiry`;

    const items = Array.isArray(d.items) ? d.items : [];
    if (items.length === 0) {
        body.innerHTML = '<div class="text-center py-4 text-success small"><i class="bi bi-check-circle me-1"></i>All tracked medicine batches are safe and valid.</div>';
        return;
    }
    body.innerHTML = items.map(it => {
        const cls = it.expiry_status === 'expired'
            ? 'border-danger bg-danger bg-opacity-10'
            : (it.expiry_status === 'critical' ? 'border-warning bg-warning bg-opacity-10' : 'border-info');
        const badgeCls = it.expiry_status === 'expired'
            ? 'bg-danger text-white'
            : (it.expiry_status === 'critical' ? 'bg-warning text-dark' : 'bg-info-subtle text-dark');
        return `
            <div class="app-card mb-2 p-2 border-start border-4 ${cls}">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div class="min-w-0">
                        <strong class="d-block text-truncate small">${escHtml(it.product_name)}</strong>
                        <small class="text-muted d-block">Batch: <code>${escHtml(it.batch_no)}</code> &bull; Exp: ${escHtml(it.expiry_date)}</small>
                        ${it.rack_location ? `<small class="text-muted">Rack: ${escHtml(it.rack_location)}</small>` : ''}
                    </div>
                    <div class="text-end flex-shrink-0">
                        <span class="badge ${badgeCls}" style="font-size:10px;">${escHtml(it.expiry_label || it.expiry_status)}</span>
                        <div class="fw-bold small mt-1">${Number(it.saleable_qty || 0)} base</div>
                    </div>
                </div>
            </div>
        `;
    }).join('');
}
</script>
<?php
$aiWidgetIsMobileApp = true;
require_once INCLUDES_PATH . '/ai_assistant_widget.php';
require_once INCLUDES_PATH . '/audit_click_tracker.php';
?>
</body>
</html>
