<?php
/**
 * DMS - Distribution Management System
 * Application Entry Point & Route Dispatcher
 */

require_once __DIR__ . '/config/config.php';

if (is_logged_in()) {
    redirect(get_default_landing_url());
} else {
    redirect(APP_URL . '/login.php');
}
