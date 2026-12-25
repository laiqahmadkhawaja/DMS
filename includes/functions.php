<?php
/**
 * DMS - Distribution Management System
 * General Utility & Helper Functions
 */

if (!defined('DMS_RUNNING')) {
    exit('Direct access not permitted.');
}

/**
 * HTML Escape string for safe output rendering
 *
 * @param mixed $value
 * @return string
 */
function e($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/**
 * Format monetary values
 *
 * @param float|int|string|null $amount
 * @param bool $showSymbol
 * @return string
 */
function format_currency($amount, bool $showSymbol = true): string {
    $num = (float)($amount ?? 0);
    $formatted = number_format($num, 2, '.', ',');
    return $showSymbol ? DEFAULT_CURRENCY . ' ' . $formatted : $formatted;
}

/**
 * Format stock quantity nicely (no trailing decimal zeros if whole number)
 *
 * @param float|int|string|null $qty
 * @return string
 */
function format_qty($qty): string {
    $num = (float)($qty ?? 0);
    if (floor($num) == $num) {
        return number_format($num, 0, '.', ',');
    }
    return rtrim(rtrim(number_format($num, 4, '.', ','), '0'), '.');
}

/**
 * Format date for display
 *
 * @param string|null $date
 * @param string $format
 * @return string
 */
function format_date(?string $date, string $format = 'd-m-Y'): string {
    if (empty($date) || $date === '0000-00-00' || $date === '0000-00-00 00:00:00') {
        return '-';
    }
    try {
        $dt = new DateTime($date);
        return $dt->format($format);
    } catch (Exception $e) {
        return (string)$date;
    }
}

/**
 * Format datetime for display
 *
 * @param string|null $datetime
 * @param string $format
 * @return string
 */
function format_datetime(?string $datetime, string $format = 'd-m-Y h:i A'): string {
    return format_date($datetime, $format);
}

/**
 * Clean & sanitize user input string
 *
 * @param mixed $data
 * @return string
 */
function clean_input($data): string {
    if (is_array($data)) {
        return '';
    }
    return trim((string)($data ?? ''));
}

/**
 * Alias for clean_input
 */
function sanitize_input($data): string {
    return clean_input($data);
}

/**
 * Get setting value from database
 *
 * @param string $key
 * @param string $default
 * @return string
 */
/**
 * Settings memory cache reference
 *
 * @return array
 */
function &get_settings_cache(): array {
    static $cache = [];
    return $cache;
}

/**
 * Get a system setting value by key
 *
 * @param string $key
 * @param string $default
 * @param bool $fresh
 * @return string
 */
function get_setting(string $key, string $default = '', bool $fresh = false): string {
    $cache = &get_settings_cache();
    if (!$fresh && isset($cache[$key])) {
        return $cache[$key];
    }
    try {
        $stmt = db()->prepare("SELECT setting_value FROM settings WHERE setting_key = ? LIMIT 1");
        $stmt->execute([$key]);
        $val = $stmt->fetchColumn();
        $cache[$key] = ($val !== false) ? (string)$val : $default;
        return $cache[$key];
    } catch (Exception $e) {
        return $default;
    }
}

/**
 * Update or insert a setting
 *
 * @param string $key
 * @param string $value
 * @param string $group
 * @return bool
 */
function update_setting(string $key, string $value, string $group = 'general'): bool {
    try {
        $stmt = db()->prepare("
            INSERT INTO settings (setting_group, setting_key, setting_value, updated_at)
            VALUES (?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()
        ");
        $res = $stmt->execute([$group, $key, $value]);
        if ($res) {
            $cache = &get_settings_cache();
            $cache[$key] = (string)$value;
        }
        return $res;
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Record an audit log entry
 *
 * @param string $action
 * @param string $module
 * @param string|int|null $recordId
 * @param mixed $details Array or string
 * @return void
 */
function log_audit(string $action, string $module, $recordId = null, $details = null): void {
    if (empty($GLOBALS['dms_audit_auto_in_progress'])) {
        $GLOBALS['dms_audit_explicit_logged'] = true;
    }
    try {
        $userId = $_SESSION['user_id'] ?? null;
        $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'), 0, 45);
        $agent = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
        $detailsText = is_array($details)
            ? json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : (string)$details;

        $safeAction = substr(trim($action) !== '' ? trim($action) : 'activity', 0, 50);
        $safeModule = substr(trim($module) !== '' ? trim($module) : 'system', 0, 50);
        $safeRecord = ($recordId !== null && $recordId !== '') ? substr((string)$recordId, 0, 50) : '';

        $stmt = db()->prepare("
            INSERT INTO audit_logs (user_id, action, module, record_id, details, ip_address, user_agent, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        $stmt->execute([$userId, $safeAction, $safeModule, $safeRecord, $detailsText, $ip, $agent]);
    } catch (Exception $e) {
        // Silently log to private log file
        @file_put_contents(LOGS_PATH . DIRECTORY_SEPARATOR . 'audit_errors.log', date('Y-m-d H:i:s') . ': ' . $e->getMessage() . PHP_EOL, FILE_APPEND);
    }
}

if (!function_exists('audit_log')) {
    /**
     * Backward-compatible alias for log_audit().
     */
    function audit_log(string $action, string $module, $recordId = null, $details = null): void {
        log_audit($action, $module, $recordId, $details);
    }
}

/**
 * Generate a sequential, thread-safe document number
 * Format: {PREFIX}-{YEAR}-{5-digit sequential number}
 * Example: ORD-2026-00001, INV-2026-00001
 *
 * @param string $prefix
 * @param string $tableName
 * @param string $columnName
 * @return string
 */
function generate_document_number(string $prefix, string $tableName, string $columnName): string {
    $year = date('Y');
    $pattern = "{$prefix}-{$year}-%";

    // Lock and query the highest existing sequence number for the current year
    $stmt = db()->prepare("
        SELECT {$columnName} 
        FROM {$tableName} 
        WHERE {$columnName} LIKE ? 
        ORDER BY id DESC 
        LIMIT 1
    ");
    $stmt->execute([$pattern]);
    $lastNumber = $stmt->fetchColumn();

    if ($lastNumber) {
        // Extract sequence part
        $parts = explode('-', $lastNumber);
        $seq = isset($parts[2]) ? (int)$parts[2] : 0;
        $nextSeq = $seq + 1;
    } else {
        $nextSeq = 1;
    }

    return sprintf("%s-%s-%05d", $prefix, $year, $nextSeq);
}

/**
 * Safe flash message helper using session
 */
if (!function_exists('set_flash_message')) {
    function set_flash_message(string $type, string $message): void {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['flash_messages'][] = [
                'type'    => $type,
                'message' => $message
            ];
        }
    }
}

/**
 * Short alias for set_flash_message
 */
if (!function_exists('set_flash')) {
    function set_flash(string $type, string $message): void {
        set_flash_message($type, $message);
    }
}

/**
 * Retrieve and clear flash messages
 */
if (!function_exists('get_flash_messages')) {
    function get_flash_messages(): array {
        if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['flash_messages'])) {
            $messages = $_SESSION['flash_messages'];
            unset($_SESSION['flash_messages']);
            return $messages;
        }
        return [];
    }
}

/**
 * Safe HTTP Redirect with fallback
 */
if (!function_exists('redirect')) {
    function redirect(string $url, int $statusCode = 302): void {
        if (headers_sent()) {
            echo "<script>window.location.href = " . json_encode($url) . ";</script>";
            echo "<noscript><meta http-equiv='refresh' content='0;url=" . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . "'></noscript>";
        } else {
            header("Location: " . $url, true, $statusCode);
        }
        exit;
    }
}

/**
 * Calculate or retrieve customer's Previous Balance prior to a given invoice
 *
 * @param array $invoice
 * @return float
 */
function calculate_invoice_previous_balance(array $invoice): float {
    // 1. If stored explicitly in invoice record
    if (isset($invoice['previous_balance']) && $invoice['previous_balance'] !== null && $invoice['previous_balance'] !== '') {
        return (float)$invoice['previous_balance'];
    }

    $customerId = (int)($invoice['customer_id'] ?? 0);
    $invoiceId = (int)($invoice['id'] ?? 0);
    if ($customerId <= 0) {
        return 0.0;
    }

    $cust = db_fetch_one("SELECT opening_balance, current_balance FROM customers WHERE id = ?", [$customerId]);
    if (!$cust) {
        return 0.0;
    }

    // 2. Check if journal entries exist for this customer
    try {
        $hasJE = (int)db_fetch_val("
            SELECT COUNT(je.id) FROM journal_entries je 
            JOIN journal_entry_lines jel ON je.id = jel.journal_entry_id 
            WHERE jel.party_type = 'customer' AND jel.party_id = ? AND je.is_posted = 1
        ", [$customerId]);

        if ($hasJE > 0) {
            $hasOpeningJE = (bool)db_fetch_val("
                SELECT jel.id FROM journal_entry_lines jel
                JOIN journal_entries je ON je.id = jel.journal_entry_id
                WHERE jel.party_type = 'customer' AND jel.party_id = ? AND je.reference_type = 'opening' AND je.is_posted = 1
            ", [$customerId]);
            $baseOpening = (!$hasOpeningJE) ? (float)($cust['opening_balance'] ?? 0) : 0.0;

            // Find journal entry associated with this invoice (if any)
            $invNumPattern = !empty($invoice['invoice_number']) ? "%#{$invoice['invoice_number']}%" : '';
            $invJe = db_fetch_one("
                SELECT je.id, je.entry_date FROM journal_entries je
                WHERE je.is_posted = 1
                  AND (
                      (je.reference_type IN ('invoice', 'sales_invoice') AND je.reference_id = ?)
                      OR ((je.reference_type = '' OR je.reference_type IS NULL) AND je.reference_id = ? AND ? != '' AND (
                          je.narration LIKE ? OR EXISTS (SELECT 1 FROM journal_entry_lines jel WHERE jel.journal_entry_id = je.id AND jel.description LIKE ?)
                      ))
                      OR (je.reference_type = 'settlement' AND je.reference_id IN (SELECT settlement_id FROM settlement_items WHERE invoice_id = ?))
                  )
                ORDER BY je.id ASC LIMIT 1
            ", [$invoiceId, $invoiceId, $invNumPattern, $invNumPattern, $invNumPattern, $invoiceId]);

            if ($invJe) {
                $invJeId = (int)$invJe['id'];
                $invJeDate = $invJe['entry_date'];
                $preDebits = (float)db_fetch_val("
                    SELECT COALESCE(SUM(jel.debit), 0)
                    FROM journal_entry_lines jel
                    JOIN journal_entries je ON je.id = jel.journal_entry_id
                    WHERE jel.party_type = 'customer' AND jel.party_id = ? AND je.is_posted = 1
                      AND (je.entry_date < ? OR (je.entry_date = ? AND je.id < ?))
                ", [$customerId, $invJeDate, $invJeDate, $invJeId]);

                $preCredits = (float)db_fetch_val("
                    SELECT COALESCE(SUM(jel.credit), 0)
                    FROM journal_entry_lines jel
                    JOIN journal_entries je ON je.id = jel.journal_entry_id
                    WHERE jel.party_type = 'customer' AND jel.party_id = ? AND je.is_posted = 1
                      AND (je.entry_date < ? OR (je.entry_date = ? AND je.id < ?))
                ", [$customerId, $invJeDate, $invJeDate, $invJeId]);

                return round($baseOpening + $preDebits - $preCredits, 2);
            }
        }
    } catch (Exception $e) {
        // Fallback to customer current_balance calculation
    }

    // 3. Fallback:
    // If invoice is still draft or active in-route (not yet posted to customer balance):
    if (($invoice['status'] ?? '') === 'draft' || (!empty($invoice['load_sheet_id']) && ($invoice['status'] ?? '') !== 'settled')) {
        return (float)($cust['current_balance'] ?? 0);
    }

    // If invoice was posted to customer balance (e.g. direct invoice):
    // Prior balance = current_balance - (net_amount - paid_amount)
    $invCreditPortion = (float)($invoice['credit_amount'] ?? ((float)$invoice['net_amount'] - (float)($invoice['paid_amount'] ?? 0)));
    return round((float)($cust['current_balance'] ?? 0) - $invCreditPortion, 2);
}

/**
 * Automatically determine the current active sidebar menu item
 * Checks explicit $activeMenu first, then auto-detects from request script path.
 */
function get_active_menu(): string {
    global $activeMenu;

    // If explicitly set and not the ambiguous default 'dashboard'
    if (!empty($activeMenu) && $activeMenu !== 'dashboard') {
        return $activeMenu;
    }

    // Auto-detect from script path / URI
    $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? $_SERVER['PHP_SELF'] ?? '');

    if (strpos($script, 'dashboard.php') !== false) {
        return 'dashboard';
    }

    // Specialized script paths
    if (strpos($script, 'modules/invoices/recovery.php') !== false) return 'direct_recovery';
    if (strpos($script, 'modules/inventory/ledger.php') !== false) return 'stock_ledger';
    if (strpos($script, 'modules/customers/statement.php') !== false) return 'cust_ledger';
    if (strpos($script, 'modules/suppliers/ledger.php') !== false) return 'supplier_ledger';
    if (strpos($script, 'modules/salesmen/ledger.php') !== false) return 'sm_ledger';
    if (strpos($script, 'customer_payment') !== false) return 'customer_payments';
    if (strpos($script, 'supplier_payment') !== false) return 'supplier_payments';
    if (strpos($script, 'modules/accounts/ledger.php') !== false) return 'general_ledger';
    if (strpos($script, 'modules/accounts/journal_') !== false) return 'journal_entries';
    if (strpos($script, 'modules/goods_receiving/') !== false) return 'goods_receiving';
    if (strpos($script, 'modules/reports/daily_closing.php') !== false) return 'rpt_closing';
    if (strpos($script, 'modules/reports/customer_aging.php') !== false) return 'rpt_aging';
    if (strpos($script, 'modules/reports/stock_valuation.php') !== false) return 'rpt_stock_valuation';
    if (strpos($script, 'modules/reports/trial_balance.php') !== false) return 'rpt_tb';
    if (strpos($script, 'modules/reports/profit_loss.php') !== false) return 'rpt_pl';
    if (strpos($script, 'modules/reports/balance_sheet.php') !== false) return 'rpt_bs';
    if (strpos($script, 'modules/reports/daily_sales.php') !== false ||
        strpos($script, 'modules/reports/booker_sales.php') !== false ||
        strpos($script, 'modules/reports/product_sales.php') !== false ||
        strpos($script, 'modules/reports/salesman_delivery.php') !== false) {
        return 'rpt_daily';
    }
    if (strpos($script, 'modules/settings/audit.php') !== false) return 'audit';
    if (strpos($script, 'modules/settings/backup.php') !== false) return 'backup';
    if (strpos($script, 'modules/settings/google_drive_backup.php') !== false) return 'gdrive_backup';

    // General module paths
    $pathMap = [
        'modules/orders/'      => 'orders',
        'modules/loading/'     => 'loading',
        'modules/invoices/'    => 'invoices',
        'modules/delivery/'    => 'delivery',
        'modules/settlements/' => 'settlements',
        'modules/returns/'     => 'returns',
        'modules/inventory/'   => 'inventory',
        'modules/purchases/'        => 'purchases',
        'modules/purchase_returns/' => 'purchase_returns',
        'modules/customers/'   => 'customers',
        'modules/salesmen/'    => 'salesmen',
        'modules/expenses/'    => 'expenses',
        'modules/accounts/'    => 'accounts',
        'modules/reports/'     => 'reports',
        'modules/excel/'       => 'excel',
        'modules/products/'    => 'products',
        'modules/units/'       => 'products',
        'modules/price_lists/' => 'products',
        'modules/categories/'  => 'categories',
        'modules/brands/'      => 'brands',
        'modules/areas/'       => 'areas',
        'modules/bookers/'     => 'bookers',
        'modules/suppliers/'   => 'suppliers',
        'modules/warehouses/'  => 'warehouses',
        'modules/settings/'    => 'settings',
        'modules/users/'       => 'users',
    ];

    foreach ($pathMap as $prefix => $menu) {
        if (strpos($script, $prefix) !== false) {
            return $menu;
        }
    }

    return $activeMenu ?? 'dashboard';
}

/**
 * Extract or normalize product family / parent item name for multi-flavor grouping
 * Used on Load Forms, Picking Sheets, and Inventory summaries to group flavor variants
 * (e.g. "ZORO Ring puff Butter Cheese 35GM", "ZORO Ring puff CHILLI STORM" -> "ZORO Ring Puff")
 *
 * @param string $name
 * @param string $category
 * @return string
 */
function dms_get_product_family(string $name, string $category = ''): string {
    $clean = trim($name);
    if ($clean === '') {
        return '';
    }

    // 1. Parenthetical flavors or descriptors e.g. "Donut Lollipop (Chocolate)" -> "Donut Lollipop"
    if (preg_match('/^(.*?)\s*\((Mango|Orange|Strawberry|Chocolate|Choclate|Milk|Vanilla|Candy|Toffee|Bubblegum|Kulfi|Lollipop|Avocada|Cucumber|Barbecue|BBQ|Cheese|Black Currant|Blue Berry|Green Apple)[^\)]*\)(.*)$/i', $clean, $m)) {
        $fam = trim($m[1] . ' ' . $m[3]);
        if (!empty($fam)) {
            return $fam;
        }
    }

    // 2. Specific FMCG Brand Series & Flavor Patterns
    // ZORO Ring Puff
    if (preg_match('/^ZORO\s+Ring\s+puff/i', $clean)) {
        return 'ZORO Ring Puff';
    }
    // 4ME Air Freshener 300ml
    if (preg_match('/^4ME\s+Air\s+Freshener\s+300ml/i', $clean)) {
        return '4ME Air Freshener 300ml';
    }
    // 4ME Soap 125gm
    if (preg_match('/^4ME\s+Soap\s+125gm/i', $clean)) {
        return '4ME Soap 125gm';
    }
    // UJAB Nacho Chips
    if (preg_match('/^UJAB\s+NACHO[S]?\s+CHIPS/i', $clean)) {
        return 'UJAB Nacho Chips';
    }
    // UJAB Surprise Kids Egg
    if (preg_match('/^UJAB[- ]Surprise\s+(Kids\s+)?Egg/i', $clean)) {
        return 'UJAB Surprise Kids Egg';
    }
    // Brunik Biscuit Rs 10
    if (preg_match('/^Brunik\s+Biscuit\s+.*?Rs\s*10/i', $clean)) {
        return 'Brunik Biscuit Rs 10 (1x16)';
    }
    // Brunik Biscuit Rs 20
    if (preg_match('/^Brunik\s+Biscuit\s+.*?Rs\s*20/i', $clean)) {
        return 'Brunik Biscuit Rs 20 (1x8)';
    }
    // Just Cream Wafer (1*24)
    if (preg_match('/^Just\s+Cream\s+Wafer\s+.*?(1\*24)/i', $clean)) {
        return 'Just Cream Wafer (1*24)';
    }
    // Just Cream Wafer Mega (1*12)
    if (preg_match('/^Just\s+Cream\s+Wafer\s+.*?Mega/i', $clean)) {
        return 'Just Cream Wafer Mega (1*12)';
    }
    // Horror Fun
    if (preg_match('/^Horror\s+Fun/i', $clean)) {
        return 'Horror Fun';
    }
    // Twin Paste
    if (preg_match('/^Twin\s+\(.*?Paste/i', $clean)) {
        return 'Twin Paste';
    }
    // Cocotea Party Pack
    if (preg_match('/^Cocotea\s+.*?Party\s+Pack/i', $clean)) {
        return 'Cocotea Party Pack';
    }
    // Conery
    if (preg_match('/^Conery\s+(Chocolate|Mango|Orange)/i', $clean)) {
        return 'Conery';
    }
    // Ujab Nimko twist
    if (preg_match('/^UJAB\s+Nimko\s+twist\s+Crispy\s+crunchy/i', $clean)) {
        return 'UJAB Nimko Twist';
    }

    // 3. Generic 3-word prefix if name has 4 or more words (e.g. Brand + Line + Item)
    $words = preg_split('/\s+/', $clean);
    if (count($words) >= 4) {
        return implode(' ', array_slice($words, 0, 3));
    }

    return $clean;
}

/**
 * Shared cached lookup for `system_features` switches (`status` = ENUM('on', 'off')).
 */
function is_system_feature_enabled(string $featureKey, bool $forceFresh = false): bool {
    static $featureCache = [];
    if (array_key_exists($featureKey, $featureCache) && !$forceFresh) {
        return $featureCache[$featureKey];
    }

    try {
        $stmt = db()->prepare("SELECT status FROM system_features WHERE feature_key = ? LIMIT 1");
        $stmt->execute([$featureKey]);
        $row = $stmt->fetch();
        if ($row && isset($row['status'])) {
            $featureCache[$featureKey] = (strtolower((string)$row['status']) === 'on');
            return $featureCache[$featureKey];
        }
    } catch (Throwable $e) {
        // Table may not exist yet; keep hidden by default
    }

    $featureCache[$featureKey] = false;
    return false;
}

/**
 * Master Switch for Google Drive Auto-Backup UI Page (`feature_key` = 'google_drive_backup').
 */
function is_gdrive_backup_feature_enabled(bool $forceFresh = false): bool {
    return is_system_feature_enabled('google_drive_backup', $forceFresh);
}

/**
 * Client switch for DMS Personalized AI Read-Only Q&A & Diagnostics (`feature_key` = 'ai_assistant').
 */
function is_ai_read_feature_enabled(bool $forceFresh = false): bool {
    return is_system_feature_enabled('ai_assistant', $forceFresh);
}

/**
 * Client switch for DMS Personalized AI Confirmed Safe Write Actions (`feature_key` = 'ai_write_actions').
 */
function is_ai_write_feature_enabled(bool $forceFresh = false): bool {
    return is_system_feature_enabled('ai_write_actions', $forceFresh);
}

/**
 * Master Switch for DMS Personalized AI UI & API availability.
 * Enabled if EITHER Read-Only Q&A ('ai_assistant') OR Safe Write Actions ('ai_write_actions') is 'on'.
 */
function is_ai_assistant_feature_enabled(bool $forceFresh = false): bool {
    return is_ai_read_feature_enabled($forceFresh) || is_ai_write_feature_enabled($forceFresh);
}

/**
 * Master Switch for Pharmaceutical Mode (Batches, Expiry, FEFO, Alerts, Medicine Catalog).
 * Strictly 'off' by default so existing FMCG/Distribution databases are untouched.
 */
function is_pharma_feature_enabled(bool $forceFresh = false): bool {
    return is_system_feature_enabled('pharma_mode', $forceFresh);
}

function pharma_expiry_alert_days(): int {
    $d = (int)get_setting('pharma_expiry_alert_days', '90');
    return max(1, min(730, $d));
}

function pharma_critical_alert_days(): int {
    $d = (int)get_setting('pharma_critical_alert_days', '30');
    return max(1, min(365, $d));
}

/**
 * Client-configurable policy when billing an expired batch: 'block' (strict) or 'warn' (allow with warning).
 */
function pharma_expired_sale_policy(): string {
    return get_setting('pharma_expired_sale_policy', 'block') === 'warn' ? 'warn' : 'block';
}

function pharma_fefo_auto_pick(): bool {
    return get_setting('pharma_fefo_auto_pick', '1') === '1';
}

function pharma_show_batch_on_print(): bool {
    return get_setting('pharma_show_batch_on_print', '1') === '1';
}

/**
 * Get the configured default selling rate mode ('wholesale' or 'mrp').
 */
function get_default_pricing_mode(): string {
    return get_setting('default_pricing_mode', 'wholesale') === 'mrp' ? 'mrp' : 'wholesale';
}

/**
 * Render a customer name as a subtle link that opens their ledger in a new tab
 * without altering the surrounding text formatting (underline + pointer on hover).
 *
 * @param int|string|null $customerId
 * @param string $label
 * @param string $extraClass
 * @return string
 */
function customer_ledger_link($customerId, string $label, string $extraClass = ''): string {
    $cid = (int)$customerId;
    $safeLabel = htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
    if ($cid <= 0) {
        return $safeLabel;
    }
    $classAttr = trim('customer-ledger-link ' . $extraClass);
    $url = APP_URL . '/modules/customers/statement.php?view=single&id=' . $cid;
    return '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener noreferrer" class="' . htmlspecialchars($classAttr, ENT_QUOTES, 'UTF-8') . '" title="Open Customer Ledger">' . $safeLabel . '</a>';
}

/**
 * Resolve default customer ledger date range so opening a ledger shows full
 * transaction history rather than collapsing to a single day on the 1st of a month.
 *
 * @param int $customerId
 * @param string|null $rawFrom
 * @param string|null $rawTo
 * @return array{0: string, 1: string}
 */
function resolve_customer_ledger_date_range(int $customerId, ?string $rawFrom, ?string $rawTo): array {
    $rawFrom = trim((string)$rawFrom);
    $rawTo   = trim((string)$rawTo);
    $today   = date('Y-m-d');
    $fallbackFrom = date('Y-m-01', strtotime('-1 month'));

    $bounds = null;
    if ($customerId > 0 && ($rawFrom === '' || $rawTo === '')) {
        $bounds = db_fetch_one("
            SELECT MIN(dt) AS min_date, MAX(dt) AS max_date
            FROM (
                SELECT je.entry_date AS dt
                FROM journal_entry_lines jel
                JOIN journal_entries je ON je.id = jel.journal_entry_id
                WHERE jel.party_type = 'customer' AND jel.party_id = ? AND je.is_posted = 1
                UNION ALL
                SELECT s.settlement_date AS dt
                FROM settlement_items si
                JOIN settlements s ON s.id = si.settlement_id
                WHERE si.customer_id = ? AND s.status IN ('finalized', 'reconciled')
                UNION ALL
                SELECT inv.invoice_date AS dt
                FROM sales_invoices inv
                WHERE inv.customer_id = ? AND inv.status != 'cancelled' AND inv.load_sheet_id IS NULL AND inv.paid_amount > 0
            ) AS activity_dates
        ", [$customerId, $customerId, $customerId]);
    }

    if ($rawFrom !== '') {
        $fromDate = sanitize_input($rawFrom);
    } elseif (!empty($bounds['min_date'])) {
        $fromDate = $bounds['min_date'];
    } else {
        $fromDate = $fallbackFrom;
    }

    if ($rawTo !== '') {
        $toDate = sanitize_input($rawTo);
    } else {
        $toDate = $today;
        if (!empty($bounds['max_date']) && $bounds['max_date'] > $toDate) {
            $toDate = $bounds['max_date'];
        }
    }

    return [$fromDate, $toDate];
}

/**
 * Build a map of uppercased invoice_number => invoice_id for all invoice numbers
 * referenced in a list of ledger entries.
 *
 * @param array $ledgerEntries
 * @return array<string, int>
 */
function build_ledger_invoice_map(array $ledgerEntries): array {
    $numbers = [];
    foreach ($ledgerEntries as $entry) {
        $desc = (string)($entry['description'] ?? '');
        if (preg_match_all('/\b(INV-[A-Z0-9-]+)\b/i', $desc, $matches)) {
            foreach ($matches[1] as $invNum) {
                $numbers[strtoupper($invNum)] = true;
            }
        }
    }
    if (empty($numbers)) {
        return [];
    }

    $keys = array_keys($numbers);
    $placeholders = implode(',', array_fill(0, count($keys), '?'));
    $rows = db_fetch_all("
        SELECT id, invoice_number
        FROM sales_invoices
        WHERE invoice_number IN ({$placeholders})
    ", $keys);

    $map = [];
    foreach ($rows as $r) {
        $map[strtoupper((string)$r['invoice_number'])] = (int)$r['id'];
    }
    return $map;
}

/**
 * Format a customer ledger description with clickable real-time links to referenced invoices.
 *
 * @param array $entry
 * @param array<string, int> $invoiceIdMap
 * @return string
 */
function format_ledger_description(array $entry, array $invoiceIdMap = []): string {
    $rawDesc = (string)($entry['description'] ?? '');
    $safeDesc = htmlspecialchars($rawDesc, ENT_QUOTES, 'UTF-8');
    $refType = (string)($entry['reference_type'] ?? '');
    $refId = (int)($entry['reference_id'] ?? 0);
    $linkedAny = false;

    $result = preg_replace_callback(
        '/(#?\b(INV-[A-Z0-9-]+)\b)/i',
        function ($m) use ($invoiceIdMap, $refType, $refId, &$linkedAny) {
            $fullToken = $m[1];
            $invNumber = strtoupper($m[2]);
            $invId = $invoiceIdMap[$invNumber] ?? 0;
            if ($invId <= 0 && in_array($refType, ['sales_invoice', 'invoice'], true) && $refId > 0) {
                $invId = $refId;
            }
            if ($invId <= 0) {
                return $fullToken;
            }
            $linkedAny = true;
            $url = htmlspecialchars(APP_URL . '/modules/invoices/view.php?id=' . $invId, ENT_QUOTES, 'UTF-8');
            return '<a href="' . $url . '" target="_blank" rel="noopener noreferrer" class="fw-semibold text-primary ledger-doc-link" title="View Invoice in Real Time">' . $fullToken . '</a>';
        },
        $safeDesc
    );

    if (!$linkedAny && in_array($refType, ['sales_invoice', 'invoice'], true) && $refId > 0) {
        $url = htmlspecialchars(APP_URL . '/modules/invoices/view.php?id=' . $refId, ENT_QUOTES, 'UTF-8');
        return '<a href="' . $url . '" target="_blank" rel="noopener noreferrer" class="fw-semibold text-primary ledger-doc-link" title="View Invoice in Real Time">' . $safeDesc . '</a>';
    }

    return $result;
}

/**
 * Render a ledger voucher badge, linked in a new tab when tied to a document.
 *
 * @param array $entry
 * @return string
 */
function format_ledger_voucher_badge(array $entry): string {
    $label = htmlspecialchars((string)($entry['entry_number'] ?: 'JV'), ENT_QUOTES, 'UTF-8');
    $refType = (string)($entry['reference_type'] ?? '');
    $refId = (int)($entry['reference_id'] ?? 0);

    $path = null;
    if ($refId > 0) {
        if (in_array($refType, ['sales_invoice', 'invoice'], true)) {
            $path = '/modules/invoices/view.php?id=' . $refId;
        } elseif ($refType === 'settlement') {
            $path = '/modules/settlements/view.php?id=' . $refId;
        } elseif ($refType === 'cash_receipt') {
            $path = '/modules/accounts/view_customer_payment.php?id=' . $refId;
        } elseif ($refType === 'sales_return') {
            $path = '/modules/returns/view.php?id=' . $refId;
        }
    }

    $badge = '<span class="badge bg-light text-dark border font-monospace">' . $label . '</span>';
    if ($path === null) {
        return $badge;
    }

    $url = htmlspecialchars(APP_URL . $path, ENT_QUOTES, 'UTF-8');
    return '<a href="' . $url . '" target="_blank" rel="noopener noreferrer" class="text-decoration-none" title="Open Voucher">' . $badge . '</a>';
}

/**
 * SQL boolean expression indicating whether a delivery_runs row (alias $alias) is settled.
 */
function delivery_run_settled_sql_expr(string $alias = 'dr'): string {
    return "(
        {$alias}.status = 'completed'
        OR EXISTS (
            SELECT 1 FROM settlements s_chk
            WHERE s_chk.delivery_run_id = {$alias}.id
              AND COALESCE(s_chk.remarks, '') NOT LIKE 'Direct Settlement%'
        )
        OR (
            EXISTS (
                SELECT 1
                FROM delivery_run_bills drb_chk1
                JOIN sales_invoices si_chk1 ON drb_chk1.invoice_id = si_chk1.id
                WHERE drb_chk1.delivery_run_id = {$alias}.id AND si_chk1.status != 'cancelled'
            )
            AND NOT EXISTS (
                SELECT 1
                FROM delivery_run_bills drb_chk2
                JOIN sales_invoices si_chk2 ON drb_chk2.invoice_id = si_chk2.id
                WHERE drb_chk2.delivery_run_id = {$alias}.id AND si_chk2.status != 'cancelled' AND si_chk2.status != 'settled'
            )
        )
    )";
}

/**
 * Resolve linked settlement record for a delivery run (direct FK or via settled run bill invoices).
 */
function resolve_delivery_run_settlement(int $runId): ?array {
    $settlement = db_fetch_one("
        SELECT * FROM settlements
        WHERE delivery_run_id = ?
        ORDER BY id DESC LIMIT 1
    ", [$runId]);
    if ($settlement) {
        return $settlement;
    }

    $viaInvoice = db_fetch_one("
        SELECT s.*
        FROM settlements s
        JOIN settlement_items si ON si.settlement_id = s.id
        JOIN delivery_run_bills drb ON drb.invoice_id = si.invoice_id
        WHERE drb.delivery_run_id = ?
        ORDER BY s.id DESC LIMIT 1
    ", [$runId]);

    return $viaInvoice ?: null;
}

/**
 * Determine whether a delivery run / credit sheet has been settled.
 */
function is_delivery_run_settled(array $run, ?array $settlement = null): bool {
    if (($run['status'] ?? '') === 'completed') {
        return true;
    }
    if (!empty($settlement) && strpos((string)($settlement['remarks'] ?? ''), 'Direct Settlement') !== 0) {
        return true;
    }
    $runId = (int)($run['id'] ?? 0);
    if ($runId <= 0) {
        return false;
    }
    $counts = db_fetch_one("
        SELECT
            SUM(CASE WHEN si.status != 'cancelled' THEN 1 ELSE 0 END) as active_cnt,
            SUM(CASE WHEN si.status != 'cancelled' AND si.status != 'settled' THEN 1 ELSE 0 END) as pending_cnt
        FROM delivery_run_bills drb
        JOIN sales_invoices si ON drb.invoice_id = si.id
        WHERE drb.delivery_run_id = ?
    ", [$runId]);

    return ((int)($counts['active_cnt'] ?? 0) > 0 && (int)($counts['pending_cnt'] ?? 0) === 0);
}

/**
 * Fetch delivery run bills with authoritative bill amounts, settled amounts,
 * and audited customer previous balances for both view and print sheets.
 *
 * @param int $runId
 * @param array $run
 * @param array|null $settlement
 * @return array
 */
function fetch_delivery_run_bills(int $runId, array $run, ?array $settlement = null): array {
    $settlementId = $settlement ? (int)$settlement['id'] : 0;
    $isSettled = !empty($settlement) || (($run['status'] ?? '') === 'completed');
    $isManual = (($run['run_type'] ?? '') === 'manual');

    $bills = db_fetch_all("
        SELECT 
            drb.*,
            COALESCE(inv.invoice_number, drb.bill_number, CONCAT('REC-', COALESCE(c_direct.id, c_inv.id))) as invoice_number,
            inv.invoice_date,
            CASE 
                WHEN drb.invoice_id IS NOT NULL THEN COALESCE(inv.net_amount, drb.bill_amount, 0)
                ELSE COALESCE(drb.bill_amount, 0)
            END as net_amount,
            COALESCE(inv.paid_amount, 0) as paid_amount,
            COALESCE(inv.credit_amount, 0) as credit_amount,
            COALESCE(inv.return_amount, 0) as return_amount,
            COALESCE(inv.settlement_discount, 0) as inv_settlement_discount,
            inv.previous_balance as inv_previous_balance,
            inv.status as inv_status,
            COALESCE(inv.customer_id, drb.customer_id) as resolved_customer_id,
            si.cash_amount as settled_cash,
            si.credit_amount as settled_credit,
            si.return_amount as settled_return,
            si.discount_amount as settled_discount,
            COALESCE(c_inv.shop_name, c_direct.shop_name) as shop_name,
            COALESCE(c_inv.current_balance, c_direct.current_balance, 0) as customer_current_balance,
            COALESCE(c_inv.phone, c_direct.phone) as customer_phone,
            COALESCE(c_inv.address, c_direct.address) as customer_address,
            COALESCE(a_inv.area_name, a_direct.area_name, a_run.area_name, '-') as area_name,
            COALESCE(b_inv.booker_name, b_ord.booker_name, b_cust_inv.booker_name, b_direct.booker_name, '-') as booker_name
        FROM delivery_run_bills drb
        LEFT JOIN sales_invoices inv ON drb.invoice_id = inv.id
        LEFT JOIN orders ord_inv ON inv.order_id = ord_inv.id
        LEFT JOIN settlement_items si ON (si.invoice_id = inv.id AND si.settlement_id = ?)
        LEFT JOIN customers c_inv ON inv.customer_id = c_inv.id
        LEFT JOIN customers c_direct ON drb.customer_id = c_direct.id
        LEFT JOIN areas a_inv ON inv.area_id = a_inv.id
        LEFT JOIN areas a_direct ON c_direct.area_id = a_direct.id
        LEFT JOIN delivery_runs dr ON drb.delivery_run_id = dr.id
        LEFT JOIN areas a_run ON dr.area_id = a_run.id
        LEFT JOIN bookers b_inv ON inv.booker_id = b_inv.id
        LEFT JOIN bookers b_ord ON ord_inv.booker_id = b_ord.id
        LEFT JOIN bookers b_cust_inv ON c_inv.booker_id = b_cust_inv.id
        LEFT JOIN bookers b_direct ON c_direct.booker_id = b_direct.id
        WHERE drb.delivery_run_id = ?
        ORDER BY COALESCE(inv.invoice_number, drb.bill_number) ASC, drb.stop_sequence ASC, drb.id ASC
    ", [$settlementId, $runId]);

    // Ensure customer balances are audited against the ledger before computing previous balances
    $auditedBalances = [];
    if (function_exists('recalculate_customer_balance')) {
        foreach ($bills as $row) {
            $cid = (int)($row['resolved_customer_id'] ?? 0);
            if ($cid > 0 && !array_key_exists($cid, $auditedBalances)) {
                $auditedBalances[$cid] = recalculate_customer_balance($cid);
            }
        }
    }

    foreach ($bills as &$b) {
        $cid = (int)($b['resolved_customer_id'] ?? 0);
        $custBal = $cid > 0 && array_key_exists($cid, $auditedBalances)
            ? $auditedBalances[$cid]
            : (float)($b['customer_current_balance'] ?? 0);

        $billAmount = (float)$b['net_amount'];
        $invSettledLive = (($b['inv_status'] ?? '') === 'settled') && (
            $b['settled_cash'] === null
            || abs((float)$b['paid_amount'] - (float)$b['settled_cash']) > 0.01
            || abs((float)$b['return_amount'] - (float)$b['settled_return']) > 0.01
        );
        if ($invSettledLive) {
            $cashVal   = (float)$b['paid_amount'];
            $creditVal = (float)$b['credit_amount'];
            $returnVal = (float)$b['return_amount'];
            $discVal   = (float)($b['inv_settlement_discount'] ?? 0);
        } else {
            $cashVal    = $b['settled_cash'] !== null
                ? (float)$b['settled_cash']
                : ((float)$b['paid_amount'] > 0 ? (float)$b['paid_amount'] : (float)($b['cash_collected'] ?? 0));
            $creditVal  = $b['settled_credit'] !== null
                ? (float)$b['settled_credit']
                : ((float)$b['credit_amount'] > 0 ? (float)$b['credit_amount'] : (float)($b['credit_given'] ?? 0));
            $returnVal  = $b['settled_return'] !== null
                ? (float)$b['settled_return']
                : ((float)$b['return_amount'] > 0 ? (float)$b['return_amount'] : (float)($b['return_value'] ?? 0));
            $discVal    = $b['settled_discount'] !== null
                ? (float)$b['settled_discount']
                : (float)($b['inv_settlement_discount'] ?? 0);
        }

        if ($isManual) {
            $prevBal = ((float)$b['prev_balance'] != 0 || (float)$b['bill_amount'] > 0)
                ? (float)$b['prev_balance']
                : $custBal;
        } elseif ($isSettled || ($b['inv_status'] ?? '') === 'settled') {
            if ($b['inv_previous_balance'] !== null && $b['inv_previous_balance'] !== '') {
                $prevBal = (float)$b['inv_previous_balance'];
            } elseif ((float)$b['prev_balance'] != 0) {
                $prevBal = (float)$b['prev_balance'];
            } else {
                $prevBal = round($custBal - $creditVal, 2);
            }
        } else {
            $prevBal = $custBal;
            if ($prevBal == 0.0 && $b['inv_previous_balance'] !== null && (float)$b['inv_previous_balance'] != 0.0) {
                $prevBal = (float)$b['inv_previous_balance'];
            } elseif ($prevBal == 0.0 && (float)$b['prev_balance'] != 0.0) {
                $prevBal = (float)$b['prev_balance'];
            }
        }

        $totalDue = $prevBal + $billAmount;
        $remainingBal = ($isSettled || $isManual || ($b['inv_status'] ?? '') === 'settled')
            ? max(0, $totalDue - ($cashVal + $returnVal + $discVal))
            : $totalDue;

        $b['customer_current_balance']    = $custBal;
        $b['cash_amount']                 = $cashVal;
        $b['credit_amount']               = $creditVal;
        $b['return_amount']               = $returnVal;
        $b['computed_prev_balance']       = $prevBal;
        $b['computed_bill_amount']        = $billAmount;
        $b['computed_total_due']          = $totalDue;
        $b['computed_remaining_balance']  = $remainingBal;
    }
    unset($b);

    return $bills;
}

/**
 * Extract unique, non-empty booker names from resolved delivery run bills.
 *
 * @param array $bills
 * @return string[]
 */
function extract_delivery_run_booker_names(array $bills): array {
    $names = [];
    foreach ($bills as $b) {
        $name = trim((string)($b['booker_name'] ?? ''));
        if ($name !== '' && $name !== '-') {
            $names[$name] = true;
        }
    }
    return array_keys($names);
}

/**
 * Derive logical ERP/Mobile module name from a URL/script path.
 */
function dms_audit_extract_module_from_path(string $rawPath): string {
    $path = strtolower(str_replace('\\', '/', $rawPath));
    if (strpos($path, '/modules/app/') !== false || preg_match('#/app\.php$#', $path)) {
        return 'mobile_app';
    }
    if (preg_match('#/modules/([a-z0-9_]+)/#', $path, $m)) {
        return substr($m[1], 0, 50);
    }
    if (preg_match('#/ajax/([a-z0-9_]+)/#', $path, $m)) {
        return substr($m[1], 0, 50);
    }
    $base = pathinfo($path, PATHINFO_FILENAME);
    return $base !== '' ? substr($base, 0, 50) : 'system';
}

/**
 * Redact sensitive fields and trim oversized request payloads before audit storage.
 */
function dms_sanitize_audit_payload(array $data, int $depth = 0): array {
    if ($depth > 2) {
        return ['...'];
    }
    $sensitivePattern = '/(password|passwd|secret|token|pin|otp|client_secret|auth_code)/i';
    $out = [];
    $count = 0;
    foreach ($data as $k => $v) {
        if ($count >= 25) {
            $out['_more_keys'] = count($data) - 25;
            break;
        }
        $count++;
        $keyStr = (string)$k;
        if (preg_match($sensitivePattern, $keyStr)) {
            $out[$keyStr] = '[REDACTED]';
            continue;
        }
        if (is_array($v)) {
            if (count($v) > 10) {
                $out[$keyStr] = '[array(' . count($v) . ')]';
            } else {
                $out[$keyStr] = dms_sanitize_audit_payload($v, $depth + 1);
            }
        } else {
            $valStr = (string)$v;
            $out[$keyStr] = strlen($valStr) > 120 ? substr($valStr, 0, 120) . '...' : $valStr;
        }
    }
    return $out;
}

/**
 * Automatically capture authenticated HTTP requests (page opens, prints, exports, API/AJAX calls,
 * and POST submissions that did not already record an explicit log_audit entry).
 */
function dms_register_request_audit_hook(): void {
    if (PHP_SAPI === 'cli' || !empty($GLOBALS['dms_audit_hook_registered'])) {
        return;
    }
    $GLOBALS['dms_audit_hook_registered'] = true;

    register_shutdown_function(static function (): void {
        if (empty($_SESSION['user_id'])) {
            return;
        }

        $script = (string)($_SERVER['SCRIPT_NAME'] ?? $_SERVER['PHP_SELF'] ?? '');
        $uri    = (string)($_SERVER['REQUEST_URI'] ?? $script);
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $norm   = strtolower(str_replace('\\', '/', $script));

        // Skip click-tracker endpoint itself & passive background backup timer pings
        if (strpos($norm, '/ajax/audit/track_click.php') !== false) {
            return;
        }
        if (strpos($norm, 'backup_ajax.php') !== false) {
            $bAct = (string)($_POST['action'] ?? $_GET['action'] ?? '');
            if (in_array($bAct, ['run_scheduled', 'confirm_upload_relay'], true)) {
                return;
            }
        }

        // If business logic already logged an explicit rich audit for this request (GET action or POST mutation), avoid duplicate row
        if (!empty($GLOBALS['dms_audit_explicit_logged'])) {
            return;
        }

        $module = dms_audit_extract_module_from_path($script);
        $fileBase = strtolower(pathinfo($norm, PATHINFO_FILENAME));
        $reqActionParam = preg_replace('/[^a-z0-9_]/i', '_', (string)($_GET['action'] ?? $_POST['action'] ?? ''));
        $isAjaxOrApi = (strpos($norm, '/ajax/') !== false || strpos($norm, '/modules/app/api.php') !== false);

        if ($method !== 'GET') {
            $action = $reqActionParam !== '' ? ('post_' . $reqActionParam) : ('submit_' . $fileBase);
        } elseif ($isAjaxOrApi) {
            $action = $reqActionParam !== '' ? ('api_' . $reqActionParam) : ('ajax_' . $fileBase);
        } elseif (!empty($_GET['export'])) {
            $action = 'export_' . $fileBase;
        } elseif (strpos($fileBase, 'print') !== false || !empty($_GET['print'])) {
            $action = 'print_' . $fileBase;
        } else {
            $action = 'page_view';
        }

        $recordId = '';
        foreach (['id', 'invoice_id', 'order_id', 'settlement_id', 'load_sheet_id', 'customer_id', 'supplier_id', 'product_id', 'return_id', 'payment_id', 'invoice_number', 'order_number', 'return_number'] as $idKey) {
            if (!empty($_POST[$idKey])) {
                $recordId = (string)$_POST[$idKey];
                break;
            }
            if (!empty($_GET[$idKey])) {
                $recordId = (string)$_GET[$idKey];
                break;
            }
        }

        $details = "[{$method}] {$uri}";
        if ($method === 'POST') {
            $payload = $_POST;
            if (empty($payload)) {
                $rawJson = @file_get_contents('php://input');
                $decoded = is_string($rawJson) && $rawJson !== '' ? json_decode($rawJson, true) : null;
                if (is_array($decoded)) {
                    $payload = $decoded;
                }
            }
            if (!empty($payload)) {
                $details .= ' | data: ' . json_encode(dms_sanitize_audit_payload($payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }

        $GLOBALS['dms_audit_auto_in_progress'] = true;
        try {
            log_audit($action, $module, $recordId, $details);
        } finally {
            $GLOBALS['dms_audit_auto_in_progress'] = false;
        }
    });
}
