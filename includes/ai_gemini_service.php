<?php
/**
 * DMS - Distribution Management System
 * Google Gemini AI Assistant Service (Read-Only Live Q&A + Confirmed Draft Orders)
 */

if (!defined('DMS_RUNNING')) {
    exit('Direct access not permitted.');
}

require_once INCLUDES_PATH . '/inventory_functions.php';
require_once INCLUDES_PATH . '/ai_action_service.php';

/**
 * Return AI Assistant runtime configuration from settings.
 */
function ai_get_config(): array {
    $model = trim(get_setting('ai_gemini_model', 'gemini-3.5-flash-lite'));
    if ($model === '' || in_array($model, ['gemini-2.5-flash', 'gemini-2.0-flash', 'gemini-2.5-flash-lite'], true)) {
        $model = 'gemini-3.5-flash-lite';
    }
    return [
        'enabled'              => get_setting('ai_enabled', '1') === '1',
        'provider'             => get_setting('ai_provider', 'gemini'),
        'api_key'              => trim(get_setting('ai_gemini_api_key', '', true)),
        'model'                => $model,
        'voice_reply'          => get_setting('ai_voice_reply', '0') === '1',
        'draft_orders_enabled' => get_setting('ai_draft_orders_enabled', '1') === '1',
    ];
}

/**
 * Quick check whether the AI widget should be rendered for the current user.
 */
function ai_user_can_see_widget(): bool {
    if (!is_logged_in()) {
        return false;
    }
    if (!function_exists('is_ai_assistant_feature_enabled') || !is_ai_assistant_feature_enabled()) {
        return false;
    }
    $cfg = ai_get_config();
    if (!$cfg['enabled']) {
        return false;
    }
    if (has_role('admin')) {
        return true;
    }
    $readOn  = function_exists('is_ai_read_feature_enabled') && is_ai_read_feature_enabled();
    $writeOn = function_exists('is_ai_write_feature_enabled') && is_ai_write_feature_enabled();
    if ($readOn && has_permission('ai_assistant_use')) {
        return true;
    }
    if ($writeOn && has_any_permission(['ai_assistant_use', 'ai_assistant_draft_order', 'ai_assistant_write_sales', 'ai_assistant_write_finance'])) {
        return true;
    }
    return false;
}

/**
 * Resolve authenticated user's RBAC capabilities and field-staff isolation scope.
 */
function ai_get_user_context(): array {
    $user = current_user() ?: [];
    $userId = (int)($user['id'] ?? current_user_id());
    $roles = $_SESSION['roles'] ?? [];
    if (function_exists('sync_current_user_rbac')) {
        sync_current_user_rbac();
        $roles = $_SESSION['roles'] ?? $roles;
    }

    $isAdmin = has_role('admin');
    $canErp = function_exists('can_access_erp') ? can_access_erp() : $isAdmin;
    $isBookerScoped = function_exists('is_booker_scoped_user') && is_booker_scoped_user();

    $booker = null;
    $salesman = null;
    if ($isBookerScoped) {
        $booker = function_exists('get_scoped_booker_record') ? get_scoped_booker_record() : get_current_booker();
    } elseif (in_array('booker', $roles, true) || !$canErp) {
        $booker = get_current_booker();
    }
    if (!$isBookerScoped && (in_array('salesman', $roles, true) || !$canErp)) {
        $salesman = get_current_salesman();
    }

    // Field staff / SRO without ERP-wide reporting access are isolated strictly to their linked booker
    $scopedBookerId = 0;
    if ($isBookerScoped) {
        $scopedBookerId = function_exists('get_scoped_booker_id') ? get_scoped_booker_id() : ($booker ? (int)$booker['id'] : -1);
    } elseif (!$isAdmin && $booker && !has_any_permission(['reports_booker_sales', 'reports_sales', 'orders_view', 'customers_ledger'])) {
        $scopedBookerId = (int)$booker['id'];
    }

    $scopedSalesmanId = 0;
    if (!$isAdmin && $salesman && !has_any_permission(['delivery_runs_view', 'settlements_view', 'reports_sales'])) {
        $scopedSalesmanId = (int)$salesman['id'];
    }

    $readOn   = function_exists('is_ai_read_feature_enabled') && is_ai_read_feature_enabled();
    $writeOn  = function_exists('is_ai_write_feature_enabled') && is_ai_write_feature_enabled();
    $canDraft = $writeOn && ($isAdmin || (has_permission('ai_assistant_draft_order') && has_any_permission(['orders_create', 'mobile_order_book'])));
    $canReadQa = $readOn && ($isAdmin || has_permission('ai_assistant_use'));
    $canUse = $canReadQa || ($writeOn && ($isAdmin || has_any_permission(['ai_assistant_use', 'ai_assistant_draft_order', 'ai_assistant_write_sales', 'ai_assistant_write_finance'])));

    return [
        'user_id'            => $userId,
        'full_name'          => (string)($user['full_name'] ?? $user['username'] ?? 'User'),
        'username'           => (string)($user['username'] ?? ''),
        'roles'              => array_values($roles),
        'is_admin'           => $isAdmin,
        'can_erp'            => $canErp,
        'read_feature_on'    => $readOn,
        'write_feature_on'   => $writeOn,
        'can_read_qa'        => $canReadQa,
        'can_use'            => $canUse,
        'can_draft_order'    => $canDraft,
        'booker_id'          => $booker ? (int)$booker['id'] : 0,
        'booker_name'        => $booker ? (string)$booker['booker_name'] : '',
        'salesman_id'        => $salesman ? (int)$salesman['id'] : 0,
        'salesman_name'      => $salesman ? (string)$salesman['salesman_name'] : '',
        'scoped_booker_id'   => $scopedBookerId,
        'scoped_salesman_id' => $scopedSalesmanId,
    ];
}

/**
 * Normalize YYYY-MM-DD dates cleanly; fall back to default when invalid.
 */
function ai_normalize_date(?string $date, string $default): string {
    $d = trim((string)$date);
    if ($d !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
        [$y, $m, $day] = array_map('intval', explode('-', $d));
        if (checkdate($m, $day, $y)) {
            return $d;
        }
    }
    return $default;
}

/**
 * Return list of tool names and Gemini functionDeclarations authorized for $ctx.
 */
function ai_get_allowed_tools(array $ctx): array {
    $cfg     = ai_get_config();
    $isAdmin = !empty($ctx['is_admin']);
    $readOn  = function_exists('is_ai_read_feature_enabled') && is_ai_read_feature_enabled();
    $writeOn = function_exists('is_ai_write_feature_enabled') && is_ai_write_feature_enabled();
    $tools   = [];

    if ($readOn && !empty($ctx['can_read_qa'])) {
        // 1. Sales & Daily Closing Summary
    if ($isAdmin || has_any_permission(['reports_daily_closing', 'reports_sales', 'sales_invoices_view', 'dashboard_view']) || $ctx['booker_id'] > 0 || $ctx['salesman_id'] > 0) {
        $tools['get_sales_and_closing_summary'] = [
            'name'        => 'get_sales_and_closing_summary',
            'description' => 'Get summarized sales invoices count, gross/net sales, discounts, cash collected, credit given, returns, and expenses for a date range (defaults to today). Respects user role scope.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'from_date' => ['type' => 'STRING', 'description' => 'Start date in YYYY-MM-DD format (defaults to today).'],
                    'to_date'   => ['type' => 'STRING', 'description' => 'End date in YYYY-MM-DD format (defaults to from_date or today).'],
                ],
            ],
        ];
    }

    // 2. Customer Ledger / Udhaar Lookup
    if ($isAdmin || has_any_permission(['customers_view', 'customers_statement', 'customers_ledger', 'mobile_customer_ledger', 'recovery_view', 'orders_create', 'mobile_order_book', 'mobile_recovery', 'sales_invoices_view'])) {
        $tools['lookup_customer_ledger'] = [
            'name'        => 'lookup_customer_ledger',
            'description' => 'Search customers/shops by name, code, owner, or phone to inspect current ledger balance (udhaar), OR leave query empty to get the authoritative Total Market Credit summary (matching the Parties Credit & Aging Report) plus top receivable shops.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'query' => ['type' => 'STRING', 'description' => 'Shop name, owner name, customer code, or phone number (partial match allowed). Leave empty to get Total Market Credit + top receivable balances.'],
                    'limit' => ['type' => 'INTEGER', 'description' => 'Maximum matching shops to return (1-25, default 5 when searching or 10 for top list).'],
                ],
            ],
        ];
    }

    // 3. Booker Orders & Performance Summary
    if ($isAdmin || has_any_permission(['reports_booker_sales', 'reports_sales', 'orders_view']) || $ctx['booker_id'] > 0) {
        $tools['get_booker_performance'] = [
            'name'        => 'get_booker_performance',
            'description' => 'Get order booker orders and sales performance for a date range: total orders booked, order counts by status (draft/confirmed/loaded/delivered), billed invoices, gross/net sales, cash collected, returns, and current market credit (udhaar). Always use this for any booker orders or performance query.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'from_date'    => ['type' => 'STRING', 'description' => 'Start date YYYY-MM-DD (defaults to first day of current month).'],
                    'to_date'      => ['type' => 'STRING', 'description' => 'End date YYYY-MM-DD (defaults to today).'],
                    'booker_query' => ['type' => 'STRING', 'description' => 'Optional booker name or code filter.'],
                ],
            ],
        ];
    }

    // 4. Delivery Runs, Settlements & Field Recoveries
    if ($isAdmin || has_any_permission(['delivery_runs_view', 'settlements_view', 'load_sheets_view', 'mobile_delivery', 'mobile_handover', 'mobile_recovery']) || $ctx['salesman_id'] > 0) {
        $tools['get_delivery_and_recovery_status'] = [
            'name'        => 'get_delivery_and_recovery_status',
            'description' => 'Check route delivery runs, cash handover status, route settlements, and field recoveries for a given date or range.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'date'           => ['type' => 'STRING', 'description' => 'Target date YYYY-MM-DD (defaults to today).'],
                    'salesman_query' => ['type' => 'STRING', 'description' => 'Optional salesman name filter.'],
                ],
            ],
        ];
    }

    // 5. Products & Stock Lookup
    if ($isAdmin || has_any_permission(['products_view', 'inventory_view', 'reports_stock', 'orders_create', 'mobile_order_book', 'sales_invoices_create'])) {
        $tools['search_products_and_stock'] = [
            'name'        => 'search_products_and_stock',
            'description' => 'Search active products by name, code, or barcode to check saleable/damaged stock, packaging (packs per carton, pcs per pack), wholesale and MRP/retail rates, or low stock items.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'query'     => ['type' => 'STRING', 'description' => 'Product name, code, or barcode. Leave empty for low-stock / top stock overview.'],
                    'low_stock' => ['type' => 'BOOLEAN', 'description' => 'Set true to prioritize products at or below min_stock_level.'],
                    'limit'     => ['type' => 'INTEGER', 'description' => 'Max results (1-15, default 8).'],
                ],
            ],
        ];
    }

    // 6. Profit & Loss Summary (Restricted)
    if ($isAdmin || has_any_permission(['reports_profit_loss', 'accounting_view'])) {
        $tools['get_profit_loss_summary'] = [
            'name'        => 'get_profit_loss_summary',
            'description' => 'Get company revenue, returns, COGS (cost of goods sold), gross profit, expenses, and net profit for a date range (defaults to current month).',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'from_date' => ['type' => 'STRING', 'description' => 'Start date YYYY-MM-DD (defaults to first day of current month).'],
                    'to_date'   => ['type' => 'STRING', 'description' => 'End date YYYY-MM-DD (defaults to today).'],
                ],
            ],
        ];
    }

    // 6b. Sales Returns & Salesman Delivery/Returns Analytics
    if ($isAdmin || has_any_permission(['returns_view', 'reports_sales', 'reports_management', 'delivery_runs_view', 'settlements_view']) || $ctx['booker_id'] > 0 || $ctx['salesman_id'] > 0) {
        $tools['get_returns_and_salesman_summary'] = [
            'name'        => 'get_returns_and_salesman_summary',
            'description' => 'Get sales returns breakdown ranked by Salesman, Order Booker, and Customer/Shop, plus salesman delivery/return totals and return condition breakdown (saleable/damaged/expired) for a date range (defaults to current month). Use this for any returns or salesman ranking/comparison question.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'from_date' => ['type' => 'STRING', 'description' => 'Start date YYYY-MM-DD (defaults to first day of current month).'],
                    'to_date'   => ['type' => 'STRING', 'description' => 'End date YYYY-MM-DD (defaults to today).'],
                    'query'     => ['type' => 'STRING', 'description' => 'Optional salesman, booker, or shop name filter.'],
                ],
            ],
        ];
    }

    // 7. Partners, Cash/Bank Accounts & Expenses (Restricted)
    if ($isAdmin || has_any_permission(['accounts_view', 'partners_view', 'reports_financial', 'expenses_manage', 'payments_manage'])) {
        $tools['lookup_partners_and_accounts'] = [
            'name'        => 'lookup_partners_and_accounts',
            'description' => 'Look up business partners (khata/hissedar/malik), partner balances & recent partner transactions, company cash/bank accounts (galla/bank), and operating expenses (kharcha) by category.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'query'     => ['type' => 'STRING', 'description' => 'Optional partner name/code, account name, or expense category. Leave empty for all partners & accounts overview.'],
                    'from_date' => ['type' => 'STRING', 'description' => 'Optional start date YYYY-MM-DD (defaults to first day of current month).'],
                    'to_date'   => ['type' => 'STRING', 'description' => 'Optional end date YYYY-MM-DD (defaults to today).'],
                ],
            ],
        ];
    }

    // 8. Suppliers / Vendors Khata & Purchases
    if ($isAdmin || has_any_permission(['suppliers_view', 'purchases_view', 'payments_manage', 'accounts_view'])) {
        $tools['lookup_supplier_ledger'] = [
            'name'        => 'lookup_supplier_ledger',
            'description' => 'Look up suppliers/vendors/companies, current payable balance (khata), recent purchase orders, and supplier payments.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'query'     => ['type' => 'STRING', 'description' => 'Supplier/company name, code, or phone. Leave empty for top supplier balances.'],
                    'from_date' => ['type' => 'STRING', 'description' => 'Optional start date YYYY-MM-DD for links/filter (defaults to first day of month).'],
                    'to_date'   => ['type' => 'STRING', 'description' => 'Optional end date YYYY-MM-DD (defaults to today).'],
                    'limit'     => ['type' => 'INTEGER', 'description' => 'Max suppliers (1-15, default 5).'],
                ],
            ],
        ];
    }

    // 9. Specific Order, Invoice, or Return Lookup
    if ($isAdmin || has_any_permission(['orders_view', 'sales_invoices_view', 'returns_view']) || $ctx['booker_id'] > 0 || $ctx['salesman_id'] > 0) {
        $tools['lookup_orders_and_invoices'] = [
            'name'        => 'lookup_orders_and_invoices',
            'description' => 'Search specific orders (ORD-...), sales invoices/bills (INV-...), or sales returns (RET-...) by document number, shop name, booker name, status (draft/confirmed/loaded/unpaid/credit), or date range.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'query'     => ['type' => 'STRING', 'description' => 'Order/Invoice/Return number, shop name, or booker name.'],
                    'doc_type'  => ['type' => 'STRING', 'description' => 'Optional: all, order, invoice, or return.'],
                    'status'    => ['type' => 'STRING', 'description' => 'Optional status filter: draft, confirmed, loaded, delivered, unpaid, credit, finalized, cancelled.'],
                    'from_date' => ['type' => 'STRING', 'description' => 'Optional start date YYYY-MM-DD (defaults to first day of month).'],
                    'to_date'   => ['type' => 'STRING', 'description' => 'Optional end date YYYY-MM-DD (defaults to today).'],
                ],
            ],
        ];
    }

    // 9b. Data Entry Error & Discrepancy Diagnostics (with DMS Resolution Steps)
    if ($isAdmin || has_any_permission(['returns_view', 'returns_create', 'accounts_view', 'journal_entries', 'inventory_adjust', 'settlements_view', 'audit_view', 'reports_financial'])) {
        $tools['audit_data_discrepancies'] = [
            'name'        => 'audit_data_discrepancies',
            'description' => 'Audit the DMS database for data-entry mistakes, pending stock returns (invoices/settlements with return_amount where physical stock has not been returned or stock_settled=0), customer balance vs GL mismatches, unbalanced journal entries, negative stock, pending field recoveries/handovers, stuck draft orders, and recent edit/delete/cancel audit logs. Always returns affected records AND exact DMS fix steps.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'focus' => [
                        'type'        => 'STRING',
                        'description' => 'Optional focus: all, pending_stock_returns, balance_mismatch, unbalanced_journals, negative_stock, pending_handovers, stuck_orders, or audit_logs.',
                    ],
                ],
            ],
        ];
    }

    // 10. Prepare Draft Order Preview (NO DB WRITE - requires explicit user button confirmation)
    } // end Read-Only feature gate (`ai_assistant`)

    if ($writeOn && $cfg['draft_orders_enabled'] && !empty($ctx['can_draft_order'])) {
        $tools['prepare_draft_order'] = [
            'name'        => 'prepare_draft_order',
            'description' => 'Prepare a validated DRAFT order preview for user confirmation. Does NOT save to the database. Call only when the user explicitly asks to book/create/draft an order with customer and product quantities.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'customer_query' => ['type' => 'STRING', 'description' => 'Shop/customer name, code, or phone to book the order for.'],
                    'pricing_mode'   => ['type' => 'STRING', 'description' => 'Optional: wholesale or mrp (defaults to system setting).'],
                    'remarks'        => ['type' => 'STRING', 'description' => 'Optional order remarks/notes.'],
                    'items'          => [
                        'type'        => 'ARRAY',
                        'description' => 'List of products and quantities to order.',
                        'items'       => [
                            'type'       => 'OBJECT',
                            'properties' => [
                                'product_query' => ['type' => 'STRING', 'description' => 'Product name or code.'],
                                'carton_qty'    => ['type' => 'NUMBER', 'description' => 'Carton quantity (default 0).'],
                                'pack_qty'      => ['type' => 'NUMBER', 'description' => 'Pack/packet quantity (default 0).'],
                                'pcs_qty'       => ['type' => 'NUMBER', 'description' => 'Loose pieces quantity (default 0).'],
                                'unit_mode'     => ['type' => 'STRING', 'description' => 'Optional pricing unit: ctn, pack, or pcs.'],
                            ],
                            'required' => ['product_query'],
                        ],
                    ],
                ],
                'required' => ['customer_query', 'items'],
            ],
        ];
    }

    // Confirmed Write Actions (Phases 1-4: strictly 2-step preview + user confirmation)
    if ($writeOn && function_exists('ai_get_write_tool_declarations')) {
        $tools = array_merge($tools, ai_get_write_tool_declarations($ctx));
    }

    return $tools;
}

/**
 * Role-scoped quick prompt suggestions shown as clickable chips in the AI widget.
 */
function ai_get_quick_prompts(array $ctx): array {
    $prompts = [];
    $readOn  = function_exists('is_ai_read_feature_enabled') && is_ai_read_feature_enabled();
    $writeOn = function_exists('is_ai_write_feature_enabled') && is_ai_write_feature_enabled();

    if ($readOn && !empty($ctx['can_read_qa'])) {
        if ($ctx['is_admin'] || has_any_permission(['reports_daily_closing', 'reports_sales', 'dashboard_view'])) {
            $prompts[] = 'Aaj ki total sale, cash aur credit summary batao';
        }
        if ($ctx['booker_id'] > 0 || $ctx['is_admin'] || has_any_permission(['reports_booker_sales'])) {
            $prompts[] = 'Is mahinay ki booker performance aur market udhaar dikhao';
        }
        if ($ctx['is_admin'] || has_any_permission(['customers_ledger', 'customers_view', 'recovery_view'])) {
            $prompts[] = 'Top 5 customers jinka sab se zyada udhaar baqi hai';
        }
        if ($ctx['salesman_id'] > 0 || $ctx['is_admin'] || has_any_permission(['delivery_runs_view', 'mobile_delivery', 'mobile_handover'])) {
            $prompts[] = 'Aaj ke delivery runs aur cash handover ka status kya hai?';
        }
        if ($ctx['is_admin'] || has_any_permission(['reports_stock', 'inventory_view'])) {
            $prompts[] = 'Low stock products kaunse hain?';
        }
        if ($ctx['is_admin'] || has_any_permission(['reports_profit_loss', 'accounting_view'])) {
            $prompts[] = 'Is mahinay ka Profit & Loss summary batao';
        }
        if ($ctx['is_admin'] || has_any_permission(['accounts_view', 'partners_view'])) {
            $prompts[] = 'Partners ka khata aur cash/bank balances dikhao';
        }
    }

    if ($writeOn) {
        if (ai_get_config()['draft_orders_enabled'] && !empty($ctx['can_draft_order'])) {
            $prompts[] = 'Draft order tayyar karo (customer aur items bata kar)';
        }
        if (function_exists('ai_can_perform_action')) {
            if (ai_can_perform_action('expense_entry', $ctx)) {
                $prompts[] = 'Aaj ka expense record karne ka preview banao';
            }
            if (ai_can_perform_action('customer_receipt', $ctx)) {
                $prompts[] = 'Customer ki cash recovery receipt entry banao';
            }
            if (ai_can_perform_action('invoice_settle', $ctx)) {
                $prompts[] = 'Kisi credit bill par direct settlement preview banao';
            }
            if (ai_can_perform_action('customer_create', $ctx)) {
                $prompts[] = 'Naya customer register karne ka preview banao';
            }
        }
    }
    return array_slice($prompts, 0, 5);
}

/**
 * Normalize English / Roman-Urdu strings phonetically so typos and spelling variations still match.
 */
function ai_phonetic_normalize(string $str): string {
    $s = mb_strtolower(trim($str));
    $s = preg_replace('/[^a-z0-9\s]/', ' ', $s);
    $replacements = [
        'aa' => 'a', 'ee' => 'i', 'ii' => 'i', 'oo' => 'u', 'uu' => 'u', 'ou' => 'o', 'ai' => 'e',
        'kh' => 'k', 'gh' => 'g', 'ph' => 'f', 'bh' => 'b', 'dh' => 'd', 'th' => 't', 'sh' => 's',
        'ch' => 'c', 'zh' => 'z', 'q' => 'k', 'w' => 'v', 'y' => 'i',
    ];
    $s = strtr($s, $replacements);
    // Collapse repeated consecutive letters (e.g. butt -> but, muzzam -> muzam, sweet -> swit)
    $s = preg_replace('/([a-z0-9])\1+/', '$1', $s);
    $s = preg_replace('/\s+/', ' ', trim($s));
    return $s;
}

/**
 * Score how well $query matches $candidate (0-100), handling typos, word swaps, and Roman-Urdu phonetics.
 */
function ai_score_match(string $query, string $candidate): float {
    $qRaw = mb_strtolower(trim($query));
    $cRaw = mb_strtolower(trim($candidate));
    if ($qRaw === '' || $cRaw === '') {
        return 0.0;
    }
    if ($qRaw === $cRaw) {
        return 100.0;
    }
    if (str_contains($cRaw, $qRaw)) {
        return 92.0;
    }

    $qNorm = ai_phonetic_normalize($qRaw);
    $cNorm = ai_phonetic_normalize($cRaw);
    if ($qNorm === '' || $cNorm === '') {
        return 0.0;
    }
    if ($qNorm === $cNorm) {
        return 95.0;
    }
    if (str_contains($cNorm, $qNorm)) {
        return 88.0;
    }

    // Token-wise matching so partial or misspelled words (e.g., "imraan bat" -> "Imran Butt") score high
    $qTokens = array_values(array_filter(explode(' ', $qNorm), fn($t) => strlen($t) >= 2));
    $cTokens = array_values(array_filter(explode(' ', $cNorm), fn($t) => strlen($t) >= 2));
    if (empty($qTokens) || empty($cTokens)) {
        similar_text($qNorm, $cNorm, $pct);
        return (float)$pct;
    }

    $tokenScoreSum = 0.0;
    foreach ($qTokens as $qt) {
        $bestTok = 0.0;
        foreach ($cTokens as $ct) {
            if ($qt === $ct) {
                $bestTok = 100.0;
                break;
            }
            if (str_contains($ct, $qt) || str_contains($qt, $ct)) {
                $bestTok = max($bestTok, 86.0);
                continue;
            }
            similar_text($qt, $ct, $sim);
            $maxLen = max(strlen($qt), strlen($ct));
            $levScore = $maxLen > 0 ? max(0.0, (1.0 - (levenshtein($qt, $ct) / $maxLen)) * 100.0) : 0.0;
            $bestTok = max($bestTok, ($sim * 0.55) + ($levScore * 0.45));
        }
        $tokenScoreSum += $bestTok;
    }

    $avgToken = $tokenScoreSum / count($qTokens);
    similar_text($qNorm, $cNorm, $fullPct);
    return round(max($avgToken, ($avgToken * 0.75) + ($fullPct * 0.25)), 2);
}

/**
 * Rank candidate DB rows against a query using phonetic + edit-distance fuzzy scoring.
 */
function ai_fuzzy_match_rows(string $query, array $rows, array $fields, int $limit = 5, float $minScore = 54.0): array {
    $scored = [];
    foreach ($rows as $row) {
        $best = 0.0;
        foreach ($fields as $f) {
            $val = trim((string)($row[$f] ?? ''));
            if ($val !== '') {
                $best = max($best, ai_score_match($query, $val));
            }
        }
        if ($best >= $minScore) {
            $row['_fuzzy_score'] = $best;
            $scored[] = $row;
        }
    }
    usort($scored, fn($a, $b) => $b['_fuzzy_score'] <=> $a['_fuzzy_score']);
    return array_slice($scored, 0, $limit);
}

/**
 * Append a deduplicated navigation link for the chat UI.
 */
function ai_push_link(array &$links, string $label, string $url, string $icon = 'bi-box-arrow-up-right', string $appTab = ''): void {
    foreach ($links as $existing) {
        if (($existing['url'] ?? '') === $url && ($existing['app_tab'] ?? '') === $appTab) {
            return;
        }
    }
    $links[] = [
        'label'   => $label,
        'url'     => $url,
        'icon'    => $icon,
        'app_tab' => $appTab,
    ];
}

/**
 * Append a deduplicated inline entity/document/report link for clickable chat text.
 */
function ai_push_inline_link(array &$inlineLinks, string $match, string $url, string $title = ''): void {
    $clean = trim(preg_replace('/\s+/', ' ', $match));
    if ($clean === '' || mb_strlen($clean) < 2 || preg_match('/^\d+(?:\.\d+)?$/', $clean)) {
        return;
    }
    $key = mb_strtolower($clean);
    if (isset($inlineLinks[$key])) {
        return;
    }
    $inlineLinks[$key] = [
        'match' => $clean,
        'url'   => $url,
        'title' => $title !== '' ? $title : ('Open ' . $clean . ' in new tab'),
    ];
}

/**
 * Batch-resolve DMS document numbers (INV-*, ORD-*, LOAD-*, RUN-*, SET-*, PUR-*, GRN-*, PRTN-*, RET-*, PAY-*, EXP-*, JV-*, ADJ-*)
 * to exact permission-gated view URLs with field-staff scope checks.
 */
function ai_resolve_document_urls_batch(array $docNumbers, array $ctx): array {
    $resolved = [];
    if (empty($docNumbers)) {
        return $resolved;
    }

    $isAdmin = !empty($ctx['is_admin']);
    $canErp  = !empty($ctx['can_erp']);
    if (!$canErp) {
        return $resolved;
    }

    $scopedBookerId   = (int)($ctx['scoped_booker_id'] ?? 0);
    $scopedSalesmanId = (int)($ctx['scoped_salesman_id'] ?? 0);

    $byPrefix = [];
    foreach ($docNumbers as $rawDoc) {
        $tok = strtoupper(trim((string)$rawDoc));
        if (preg_match('/^(INV|ORD|LOAD|RUN|SET|PUR|GRN|PRTN|RET|PAY|EXP|JV|ADJ)-[A-Z0-9-]{2,}$/', $tok, $m)) {
            $byPrefix[$m[1]][$tok] = $tok;
        }
    }

    $fetchMap = static function (string $sql, array $tokens, array $extraParams = []): array {
        if (empty($tokens)) return [];
        $ph = implode(',', array_fill(0, count($tokens), '?'));
        return db_fetch_all(str_replace('__IN__', $ph, $sql), array_merge(array_values($tokens), $extraParams));
    };

    try {
        if (!empty($byPrefix['INV']) && ($isAdmin || has_any_permission(['invoices_view', 'sales_invoices_view', 'reports_sales']))) {
            $extraSql = '';
            $extraP   = [];
            if ($scopedBookerId > 0) {
                $extraSql = ' AND booker_id = ?';
                $extraP[] = $scopedBookerId;
            } elseif ($scopedSalesmanId > 0) {
                $extraSql = ' AND salesman_id = ?';
                $extraP[] = $scopedSalesmanId;
            }
            $rows = $fetchMap("SELECT id, invoice_number AS num FROM sales_invoices WHERE invoice_number IN (__IN__){$extraSql}", $byPrefix['INV'], $extraP);
            foreach ($rows as $r) {
                $resolved[strtoupper($r['num'])] = [
                    'doc_number' => $r['num'],
                    'url'        => APP_URL . '/modules/invoices/view.php?id=' . (int)$r['id'],
                    'title'      => 'Open Invoice ' . $r['num'] . ' in new tab',
                ];
            }
        }

        if (!empty($byPrefix['ORD']) && ($isAdmin || has_any_permission(['orders_view', 'orders_create']))) {
            $extraSql = '';
            $extraP   = [];
            if ($scopedBookerId > 0) {
                $extraSql = ' AND booker_id = ?';
                $extraP[] = $scopedBookerId;
            }
            $rows = $fetchMap("SELECT id, order_number AS num FROM orders WHERE order_number IN (__IN__){$extraSql}", $byPrefix['ORD'], $extraP);
            foreach ($rows as $r) {
                $resolved[strtoupper($r['num'])] = [
                    'doc_number' => $r['num'],
                    'url'        => APP_URL . '/modules/orders/view.php?id=' . (int)$r['id'],
                    'title'      => 'Open Order ' . $r['num'] . ' in new tab',
                ];
            }
        }

        if (!empty($byPrefix['RET']) && $scopedBookerId === 0 && ($isAdmin || has_permission('returns_view'))) {
            $rows = $fetchMap("SELECT id, return_number AS num FROM sales_returns WHERE return_number IN (__IN__)", $byPrefix['RET']);
            foreach ($rows as $r) {
                $resolved[strtoupper($r['num'])] = [
                    'doc_number' => $r['num'],
                    'url'        => APP_URL . '/modules/returns/view.php?id=' . (int)$r['id'],
                    'title'      => 'Open Sales Return ' . $r['num'] . ' in new tab',
                ];
            }
        }

        if (!empty($byPrefix['LOAD']) && $scopedBookerId === 0 && ($isAdmin || has_permission('loading_view'))) {
            $extraSql = '';
            $extraP   = [];
            if ($scopedSalesmanId > 0) {
                $extraSql = ' AND salesman_id = ?';
                $extraP[] = $scopedSalesmanId;
            }
            $rows = $fetchMap("SELECT id, load_number AS num FROM load_sheets WHERE load_number IN (__IN__){$extraSql}", $byPrefix['LOAD'], $extraP);
            foreach ($rows as $r) {
                $resolved[strtoupper($r['num'])] = [
                    'doc_number' => $r['num'],
                    'url'        => APP_URL . '/modules/loading/view.php?id=' . (int)$r['id'],
                    'title'      => 'Open Load Sheet ' . $r['num'] . ' in new tab',
                ];
            }
        }

        if (!empty($byPrefix['RUN']) && $scopedBookerId === 0 && ($isAdmin || has_any_permission(['delivery_view', 'delivery_runs_view']))) {
            $extraSql = '';
            $extraP   = [];
            if ($scopedSalesmanId > 0) {
                $extraSql = ' AND salesman_id = ?';
                $extraP[] = $scopedSalesmanId;
            }
            $rows = $fetchMap("SELECT id, run_number AS num FROM delivery_runs WHERE run_number IN (__IN__){$extraSql}", $byPrefix['RUN'], $extraP);
            foreach ($rows as $r) {
                $resolved[strtoupper($r['num'])] = [
                    'doc_number' => $r['num'],
                    'url'        => APP_URL . '/modules/delivery/view.php?id=' . (int)$r['id'],
                    'title'      => 'Open Delivery Run ' . $r['num'] . ' in new tab',
                ];
            }
        }

        if (!empty($byPrefix['SET']) && $scopedBookerId === 0 && ($isAdmin || has_permission('settlements_view'))) {
            $extraSql = '';
            $extraP   = [];
            if ($scopedSalesmanId > 0) {
                $extraSql = ' AND salesman_id = ?';
                $extraP[] = $scopedSalesmanId;
            }
            $rows = $fetchMap("SELECT id, settlement_number AS num FROM settlements WHERE settlement_number IN (__IN__){$extraSql}", $byPrefix['SET'], $extraP);
            foreach ($rows as $r) {
                $resolved[strtoupper($r['num'])] = [
                    'doc_number' => $r['num'],
                    'url'        => APP_URL . '/modules/settlements/view.php?id=' . (int)$r['id'],
                    'title'      => 'Open Route Settlement ' . $r['num'] . ' in new tab',
                ];
            }
        }

        if (!empty($byPrefix['PUR']) && $scopedBookerId === 0 && $scopedSalesmanId === 0 && ($isAdmin || has_permission('purchases_view'))) {
            $rows = $fetchMap("SELECT id, purchase_number AS num FROM purchase_orders WHERE purchase_number IN (__IN__)", $byPrefix['PUR']);
            foreach ($rows as $r) {
                $resolved[strtoupper($r['num'])] = [
                    'doc_number' => $r['num'],
                    'url'        => APP_URL . '/modules/purchases/view.php?id=' . (int)$r['id'],
                    'title'      => 'Open Purchase Order ' . $r['num'] . ' in new tab',
                ];
            }
        }

        if (!empty($byPrefix['GRN']) && $scopedBookerId === 0 && $scopedSalesmanId === 0 && ($isAdmin || has_permission('purchases_receive'))) {
            $rows = $fetchMap("SELECT id, grn_number AS num FROM goods_receipts WHERE grn_number IN (__IN__)", $byPrefix['GRN']);
            foreach ($rows as $r) {
                $resolved[strtoupper($r['num'])] = [
                    'doc_number' => $r['num'],
                    'url'        => APP_URL . '/modules/goods_receiving/view.php?id=' . (int)$r['id'],
                    'title'      => 'Open GRN ' . $r['num'] . ' in new tab',
                ];
            }
        }

        if (!empty($byPrefix['PRTN']) && $scopedBookerId === 0 && $scopedSalesmanId === 0 && ($isAdmin || has_permission('purchase_returns_view'))) {
            $rows = $fetchMap("SELECT id, return_number AS num FROM purchase_returns WHERE return_number IN (__IN__)", $byPrefix['PRTN']);
            foreach ($rows as $r) {
                $resolved[strtoupper($r['num'])] = [
                    'doc_number' => $r['num'],
                    'url'        => APP_URL . '/modules/purchase_returns/view.php?id=' . (int)$r['id'],
                    'title'      => 'Open Vendor Return ' . $r['num'] . ' in new tab',
                ];
            }
        }

        if (!empty($byPrefix['JV']) && $scopedBookerId === 0 && $scopedSalesmanId === 0 && ($isAdmin || has_permission('journal_entries'))) {
            $rows = $fetchMap("SELECT id, entry_number AS num FROM journal_entries WHERE entry_number IN (__IN__)", $byPrefix['JV']);
            foreach ($rows as $r) {
                $resolved[strtoupper($r['num'])] = [
                    'doc_number' => $r['num'],
                    'url'        => APP_URL . '/modules/accounts/journal_view.php?id=' . (int)$r['id'],
                    'title'      => 'Open Journal Voucher ' . $r['num'] . ' in new tab',
                ];
            }
        }

        if (!empty($byPrefix['EXP']) && $scopedBookerId === 0 && $scopedSalesmanId === 0 && ($isAdmin || has_permission('expenses_manage'))) {
            $rows = $fetchMap("SELECT id, expense_number AS num FROM expenses WHERE expense_number IN (__IN__)", $byPrefix['EXP']);
            foreach ($rows as $r) {
                $resolved[strtoupper($r['num'])] = [
                    'doc_number' => $r['num'],
                    'url'        => APP_URL . '/modules/expenses/view.php?id=' . (int)$r['id'],
                    'title'      => 'Open Expense Voucher ' . $r['num'] . ' in new tab',
                ];
            }
        }

        if (!empty($byPrefix['PAY']) && $scopedBookerId === 0 && $scopedSalesmanId === 0 && ($isAdmin || has_permission('payments_manage'))) {
            $custPay = $fetchMap("SELECT id, payment_number AS num FROM customer_payments WHERE payment_number IN (__IN__)", $byPrefix['PAY']);
            foreach ($custPay as $r) {
                $resolved[strtoupper($r['num'])] = [
                    'doc_number' => $r['num'],
                    'url'        => APP_URL . '/modules/accounts/view_customer_payment.php?id=' . (int)$r['id'],
                    'title'      => 'Open Customer Receipt ' . $r['num'] . ' in new tab',
                ];
            }
            $supPay = $fetchMap("SELECT id, payment_number AS num FROM supplier_payments WHERE payment_number IN (__IN__)", $byPrefix['PAY']);
            foreach ($supPay as $r) {
                $k = strtoupper($r['num']);
                if (!isset($resolved[$k])) {
                    $resolved[$k] = [
                        'doc_number' => $r['num'],
                        'url'        => APP_URL . '/modules/accounts/view_supplier_payment.php?id=' . (int)$r['id'],
                        'title'      => 'Open Supplier Payment ' . $r['num'] . ' in new tab',
                    ];
                }
            }
        }

        if (!empty($byPrefix['ADJ']) && $scopedBookerId === 0 && $scopedSalesmanId === 0 && ($isAdmin || has_permission('inventory_ledger'))) {
            $rows = $fetchMap("SELECT adjustment_number AS num, adjustment_date FROM stock_adjustments WHERE adjustment_number IN (__IN__)", $byPrefix['ADJ']);
            foreach ($rows as $r) {
                $d = !empty($r['adjustment_date']) ? substr((string)$r['adjustment_date'], 0, 10) : date('Y-m-d');
                $resolved[strtoupper($r['num'])] = [
                    'doc_number' => $r['num'],
                    'url'        => APP_URL . '/modules/inventory/ledger.php?' . http_build_query(['start_date' => $d, 'end_date' => $d, 'movement_type' => 'adjustment']),
                    'title'      => 'Open Stock Adjustment ' . $r['num'] . ' in new tab',
                ];
            }
        }
    } catch (Throwable $e) {
        // Non-fatal: return whatever could be resolved safely
    }

    return $resolved;
}

/**
 * Resolve a single document code to its exact authorized view URL.
 */
function ai_resolve_document_url(string $docNumber, array $ctx): ?array {
    $tok = strtoupper(trim($docNumber));
    if ($tok === '') {
        return null;
    }
    $map = ai_resolve_document_urls_batch([$tok], $ctx);
    return $map[$tok] ?? null;
}

/**
 * Registry of named DMS reports, registers, and operational screens for inline chat linking.
 */
function ai_get_report_link_map(array $ctx, array $collectedLinks = []): array {
    if (empty($ctx['can_erp'])) {
        return [];
    }
    $isAdmin = !empty($ctx['is_admin']);
    $scopedBooker   = !empty($ctx['scoped_booker_id']);
    $scopedSalesman = !empty($ctx['scoped_salesman_id']);

    // Prefer already-filtered URLs from this turn's collected pill links when available
    $findPillUrl = static function (string $pathFragment) use ($collectedLinks): ?string {
        foreach ($collectedLinks as $lnk) {
            $u = (string)($lnk['url'] ?? '');
            if ($u !== '' && stripos($u, $pathFragment) !== false) {
                return $u;
            }
        }
        return null;
    };

    $entries = [
        ['Booker Performance Register', 'modules/reports/booker_sales.php', $isAdmin || has_any_permission(['reports_booker_sales', 'reports_sales'])],
        ['Booker Sales Performance',    'modules/reports/booker_sales.php', $isAdmin || has_any_permission(['reports_booker_sales', 'reports_sales'])],
        ['Booker Performance',          'modules/reports/booker_sales.php', $isAdmin || has_any_permission(['reports_booker_sales', 'reports_sales'])],
        ['Daily Closing (Roznamcha)',   'modules/reports/daily_closing.php', $isAdmin || has_permission('reports_daily_closing')],
        ['Daily Closing',               'modules/reports/daily_closing.php', $isAdmin || has_permission('reports_daily_closing')],
        ['Roznamcha',                   'modules/reports/daily_closing.php', $isAdmin || has_permission('reports_daily_closing')],
        ['Daily Sales Register',        'modules/reports/daily_sales.php', $isAdmin || has_permission('reports_daily')],
        ['Company Sales & Udhaar',      'modules/reports/company_sales.php', !$scopedBooker && !$scopedSalesman && ($isAdmin || has_permission('reports_company_sales'))],
        ['Company Sales',               'modules/reports/company_sales.php', !$scopedBooker && !$scopedSalesman && ($isAdmin || has_permission('reports_company_sales'))],
        ['Customer Aging Report',       'modules/reports/customer_aging.php', !$scopedBooker && ($isAdmin || has_permission('customers_aging'))],
        ['Parties Credit & Aging',      'modules/reports/customer_aging.php', !$scopedBooker && ($isAdmin || has_permission('customers_aging'))],
        ['Customer Aging',              'modules/reports/customer_aging.php', !$scopedBooker && ($isAdmin || has_permission('customers_aging'))],
        ['Parties Credit Summary',      'modules/customers/statement.php?view=parties_credit', $isAdmin || has_permission('customers_statement')],
        ['Profit & Loss Statement',     'modules/reports/profit_loss.php', !$scopedBooker && !$scopedSalesman && ($isAdmin || has_permission('reports_financial'))],
        ['Profit & Loss',               'modules/reports/profit_loss.php', !$scopedBooker && !$scopedSalesman && ($isAdmin || has_permission('reports_financial'))],
        ['Profit and Loss',             'modules/reports/profit_loss.php', !$scopedBooker && !$scopedSalesman && ($isAdmin || has_permission('reports_financial'))],
        ['Balance Sheet',               'modules/reports/balance_sheet.php', !$scopedBooker && !$scopedSalesman && ($isAdmin || has_permission('reports_financial'))],
        ['Trial Balance',               'modules/reports/trial_balance.php', !$scopedBooker && !$scopedSalesman && ($isAdmin || has_permission('reports_financial'))],
        ['Product Profitability',       'modules/reports/product_profitability.php', !$scopedBooker && !$scopedSalesman && ($isAdmin || has_permission('reports_product_profitability'))],
        ['Product Sales Report',        'modules/reports/product_sales.php', !$scopedBooker && ($isAdmin || has_permission('reports_product_sales'))],
        ['Product Sales',               'modules/reports/product_sales.php', !$scopedBooker && ($isAdmin || has_permission('reports_product_sales'))],
        ['Salesman Delivery Report',    'modules/reports/salesman_delivery.php', !$scopedBooker && ($isAdmin || has_permission('reports_salesman_delivery'))],
        ['Salesman Delivery',           'modules/reports/salesman_delivery.php', !$scopedBooker && ($isAdmin || has_permission('reports_salesman_delivery'))],
        ['Stock & Valuation Report',    'modules/reports/stock_valuation.php', !$scopedBooker && !$scopedSalesman && ($isAdmin || has_permission('reports_stock_valuation'))],
        ['Stock Valuation Report',      'modules/reports/stock_valuation.php', !$scopedBooker && !$scopedSalesman && ($isAdmin || has_permission('reports_stock_valuation'))],
        ['Stock Valuation',             'modules/reports/stock_valuation.php', !$scopedBooker && !$scopedSalesman && ($isAdmin || has_permission('reports_stock_valuation'))],
        ['Stock Movement Ledger',       'modules/inventory/ledger.php', $isAdmin || has_permission('inventory_ledger')],
        ['Stock Overview',              'modules/inventory/index.php', $isAdmin || has_any_permission(['inventory_view', 'reports_stock'])],
        ['Sales Invoices',              'modules/invoices/index.php', $isAdmin || has_any_permission(['invoices_view', 'sales_invoices_view'])],
        ['Sales Bills',                 'modules/invoices/index.php', $isAdmin || has_any_permission(['invoices_view', 'sales_invoices_view'])],
        ['Order Booking',               'modules/orders/index.php', $isAdmin || has_any_permission(['orders_view', 'orders_create'])],
        ['Load Sheets',                 'modules/loading/index.php', !$scopedBooker && ($isAdmin || has_permission('loading_view'))],
        ['Delivery Runs',               'modules/delivery/index.php', !$scopedBooker && ($isAdmin || has_any_permission(['delivery_view', 'delivery_runs_view']))],
        ['Route Settlements',           'modules/settlements/index.php', !$scopedBooker && ($isAdmin || has_permission('settlements_view'))],
        ['Sales Returns',               'modules/returns/index.php', !$scopedBooker && ($isAdmin || has_permission('returns_view'))],
        ['Purchase Orders',             'modules/purchases/index.php', !$scopedBooker && !$scopedSalesman && ($isAdmin || has_permission('purchases_view'))],
        ['Goods Receiving',             'modules/goods_receiving/index.php', !$scopedBooker && !$scopedSalesman && ($isAdmin || has_permission('purchases_receive'))],
        ['Vendor Returns',              'modules/purchase_returns/index.php', !$scopedBooker && !$scopedSalesman && ($isAdmin || has_permission('purchase_returns_view'))],
        ['Journal Vouchers',            'modules/accounts/journal_list.php', !$scopedBooker && !$scopedSalesman && ($isAdmin || has_permission('journal_entries'))],
        ['Expenses List',               'modules/expenses/index.php', !$scopedBooker && !$scopedSalesman && ($isAdmin || has_permission('expenses_manage'))],
        ['Suppliers Directory',         'modules/suppliers/index.php', !$scopedBooker && !$scopedSalesman && ($isAdmin || has_permission('suppliers_view'))],
        ['Partners Khata',              'modules/partners/index.php', !$scopedBooker && !$scopedSalesman && ($isAdmin || has_permission('partners_view'))],
    ];

    $out = [];
    foreach ($entries as [$label, $relPath, $allowed]) {
        if (!$allowed) continue;
        $basePathOnly = strtok($relPath, '?');
        $url = $findPillUrl($basePathOnly) ?: (APP_URL . '/' . $relPath);
        $out[] = ['label' => $label, 'url' => $url];
    }
    return $out;
}

/**
 * Collect inline document & named-entity links directly from a tool's structured result.
 */
function ai_collect_tool_inline_links(string $toolName, array $args, array $result, array $ctx, array &$inlineLinks): void {
    if (!empty($result['error']) || empty($ctx['can_erp'])) {
        return;
    }

    $isAdmin  = !empty($ctx['is_admin']);
    $from     = $result['period']['from'] ?? date('Y-m-01');
    $to       = $result['period']['to'] ?? date('Y-m-d');
    $canCust  = ($isAdmin || has_any_permission(['customers_statement', 'customers_ledger', 'customers_view']));
    $canInv   = ($isAdmin || has_any_permission(['invoices_view', 'sales_invoices_view']));
    $canOrd   = ($isAdmin || has_any_permission(['orders_view', 'orders_create']));
    $canRet   = ($isAdmin || has_permission('returns_view'));
    $canBkr   = ($isAdmin || has_any_permission(['reports_booker_sales', 'reports_sales']));
    $canSm    = ($isAdmin || has_permission('reports_salesman_delivery'));
    $canSup   = ($isAdmin || has_any_permission(['suppliers_ledger', 'suppliers_view']));
    $canPart  = ($isAdmin || has_permission('partners_view'));
    $canAcc   = ($isAdmin || has_permission('accounts_view'));
    $canProd  = ($isAdmin || has_permission('inventory_ledger'));

    foreach ((array)($result['invoices'] ?? []) as $inv) {
        if ($canInv && !empty($inv['id']) && !empty($inv['invoice_number'])) {
            ai_push_inline_link($inlineLinks, (string)$inv['invoice_number'], APP_URL . '/modules/invoices/view.php?id=' . (int)$inv['id'], 'Open Invoice ' . $inv['invoice_number']);
        }
        if ($canCust && !empty($inv['customer_id']) && !empty($inv['shop_name'])) {
            ai_push_inline_link($inlineLinks, (string)$inv['shop_name'], APP_URL . '/modules/customers/statement.php?view=single&id=' . (int)$inv['customer_id'], 'Open ' . $inv['shop_name'] . ' Ledger');
        }
    }
    foreach ((array)($result['orders'] ?? []) as $ord) {
        if ($canOrd && !empty($ord['id']) && !empty($ord['order_number'])) {
            ai_push_inline_link($inlineLinks, (string)$ord['order_number'], APP_URL . '/modules/orders/view.php?id=' . (int)$ord['id'], 'Open Order ' . $ord['order_number']);
        }
        if ($canCust && !empty($ord['customer_id']) && !empty($ord['shop_name'])) {
            ai_push_inline_link($inlineLinks, (string)$ord['shop_name'], APP_URL . '/modules/customers/statement.php?view=single&id=' . (int)$ord['customer_id'], 'Open ' . $ord['shop_name'] . ' Ledger');
        }
    }
    foreach ((array)($result['returns'] ?? []) as $ret) {
        if ($canRet && !empty($ret['id']) && !empty($ret['return_number'])) {
            ai_push_inline_link($inlineLinks, (string)$ret['return_number'], APP_URL . '/modules/returns/view.php?id=' . (int)$ret['id'], 'Open Sales Return ' . $ret['return_number']);
        }
        if ($canCust && !empty($ret['customer_id']) && !empty($ret['shop_name'])) {
            ai_push_inline_link($inlineLinks, (string)$ret['shop_name'], APP_URL . '/modules/customers/statement.php?view=single&id=' . (int)$ret['customer_id'], 'Open ' . $ret['shop_name'] . ' Ledger');
        }
    }
    foreach ((array)($result['customers'] ?? []) as $c) {
        if ($canCust && !empty($c['id'])) {
            $url = APP_URL . '/modules/customers/statement.php?view=single&id=' . (int)$c['id'];
            if (!empty($c['shop_name'])) ai_push_inline_link($inlineLinks, (string)$c['shop_name'], $url, 'Open ' . $c['shop_name'] . ' Ledger');
            if (!empty($c['customer_code'])) ai_push_inline_link($inlineLinks, (string)$c['customer_code'], $url, 'Open ' . $c['customer_code'] . ' Ledger');
        }
    }
    foreach ((array)($result['bookers'] ?? []) as $b) {
        if ($canBkr && !empty($b['booker_id']) && !empty($b['booker_name'])) {
            $url = APP_URL . '/modules/reports/booker_sales.php?' . http_build_query(['booker_id' => (int)$b['booker_id'], 'from_date' => $from, 'to_date' => $to]);
            ai_push_inline_link($inlineLinks, (string)$b['booker_name'], $url, 'Open ' . $b['booker_name'] . ' Booker Performance');
        }
    }
    foreach ((array)($result['delivery_runs'] ?? []) as $dr) {
        if (($isAdmin || has_any_permission(['delivery_view', 'delivery_runs_view'])) && !empty($dr['id']) && !empty($dr['run_number'])) {
            ai_push_inline_link($inlineLinks, (string)$dr['run_number'], APP_URL . '/modules/delivery/view.php?id=' . (int)$dr['id'], 'Open Delivery Run ' . $dr['run_number']);
        }
        if ($canSm && !empty($dr['salesman_id']) && !empty($dr['salesman_name'])) {
            $d = $result['date'] ?? date('Y-m-d');
            ai_push_inline_link($inlineLinks, (string)$dr['salesman_name'], APP_URL . '/modules/reports/salesman_delivery.php?' . http_build_query(['salesman_id' => (int)$dr['salesman_id'], 'from_date' => $d, 'to_date' => $d]), 'Open ' . $dr['salesman_name'] . ' Delivery Report');
        }
    }
    foreach ((array)($result['by_salesman'] ?? []) as $sm) {
        if ($canSm && !empty($sm['salesman_id']) && !empty($sm['salesman_name'])) {
            ai_push_inline_link($inlineLinks, (string)$sm['salesman_name'], APP_URL . '/modules/reports/salesman_delivery.php?' . http_build_query(['salesman_id' => (int)$sm['salesman_id'], 'from_date' => $from, 'to_date' => $to]), 'Open ' . $sm['salesman_name'] . ' Delivery Report');
        }
    }
    foreach ((array)($result['suppliers'] ?? []) as $s) {
        if ($canSup && !empty($s['id'])) {
            $url = APP_URL . '/modules/suppliers/ledger.php?' . http_build_query(['id' => (int)$s['id'], 'from_date' => $from, 'to_date' => $to]);
            if (!empty($s['supplier_name'])) ai_push_inline_link($inlineLinks, (string)$s['supplier_name'], $url, 'Open ' . $s['supplier_name'] . ' Ledger');
            if (!empty($s['supplier_code'])) ai_push_inline_link($inlineLinks, (string)$s['supplier_code'], $url, 'Open ' . $s['supplier_code'] . ' Ledger');
        }
    }
    foreach ((array)($result['partners'] ?? []) as $p) {
        if ($canPart && !empty($p['id']) && !empty($p['partner_name'])) {
            $url = APP_URL . '/modules/partners/ledger.php?' . http_build_query(['partner_id' => (int)$p['id'], 'from_date' => $from, 'to_date' => $to]);
            ai_push_inline_link($inlineLinks, (string)$p['partner_name'], $url, 'Open ' . $p['partner_name'] . ' Khata');
        }
    }
    foreach ((array)($result['accounts'] ?? []) as $a) {
        if ($canAcc && !empty($a['id']) && !empty($a['account_name'])) {
            $url = APP_URL . '/modules/accounts/ledger.php?' . http_build_query(['account_id' => (int)$a['id'], 'from_date' => $from, 'to_date' => $to]);
            ai_push_inline_link($inlineLinks, (string)$a['account_name'], $url, 'Open ' . $a['account_name'] . ' Ledger');
        }
    }
    foreach ((array)($result['products'] ?? []) as $pr) {
        if ($canProd && !empty($pr['id'])) {
            $url = APP_URL . '/modules/inventory/ledger.php?' . http_build_query(['product_id' => (int)$pr['id']]);
            if (!empty($pr['product_name'])) ai_push_inline_link($inlineLinks, (string)$pr['product_name'], $url, 'Open ' . $pr['product_name'] . ' Stock Ledger');
            if (!empty($pr['product_code'])) ai_push_inline_link($inlineLinks, (string)$pr['product_code'], $url, 'Open ' . $pr['product_code'] . ' Stock Ledger');
        }
    }
    // Discrepancy audit lists
    if ($toolName === 'audit_data_discrepancies') {
        foreach ((array)($result['pending_stock_returns']['unsettled_invoices'] ?? []) as $ui) {
            if ($canInv && !empty($ui['invoice_id']) && !empty($ui['invoice_number'])) {
                ai_push_inline_link($inlineLinks, (string)$ui['invoice_number'], APP_URL . '/modules/invoices/view.php?id=' . (int)$ui['invoice_id']);
            }
            if ($canCust && !empty($ui['customer_id']) && !empty($ui['shop_name'])) {
                ai_push_inline_link($inlineLinks, (string)$ui['shop_name'], APP_URL . '/modules/customers/statement.php?view=single&id=' . (int)$ui['customer_id']);
            }
        }
        foreach ((array)($result['pending_stock_returns']['unsettled_vouchers'] ?? []) as $uv) {
            if ($canRet && !empty($uv['id']) && !empty($uv['return_number'])) {
                ai_push_inline_link($inlineLinks, (string)$uv['return_number'], APP_URL . '/modules/returns/view.php?id=' . (int)$uv['id']);
            }
        }
        foreach ((array)($result['balance_mismatches']['customers'] ?? []) as $mc) {
            if ($canCust && !empty($mc['id']) && !empty($mc['shop_name'])) {
                ai_push_inline_link($inlineLinks, (string)$mc['shop_name'], APP_URL . '/modules/customers/statement.php?view=single&id=' . (int)$mc['id']);
            }
        }
        foreach ((array)($result['stuck_orders']['draft_orders'] ?? []) as $do) {
            if ($canOrd && !empty($do['id']) && !empty($do['order_number'])) {
                ai_push_inline_link($inlineLinks, (string)$do['order_number'], APP_URL . '/modules/orders/view.php?id=' . (int)$do['id']);
            }
        }
        foreach ((array)($result['pending_handovers']['open_settlements'] ?? []) as $os) {
            if (($isAdmin || has_permission('settlements_view')) && !empty($os['id']) && !empty($os['settlement_number'])) {
                ai_push_inline_link($inlineLinks, (string)$os['settlement_number'], APP_URL . '/modules/settlements/view.php?id=' . (int)$os['id']);
            }
        }
        foreach ((array)($result['unbalanced_journals'] ?? []) as $jv) {
            if (($isAdmin || has_permission('journal_entries')) && !empty($jv['id']) && !empty($jv['entry_number'])) {
                ai_push_inline_link($inlineLinks, (string)$jv['entry_number'], APP_URL . '/modules/accounts/journal_view.php?id=' . (int)$jv['id']);
            }
        }
    }
}

/**
 * Scan the final AI reply text to resolve any document codes & report names mentioned in prose
 * into deduplicated, longest-first inline links for the UI.
 */
function ai_resolve_reply_inline_links(string $replyText, array $collectedLinks, array $inlineLinks, array $ctx): array {
    if (empty($ctx['can_erp'])) {
        return array_values($inlineLinks);
    }

    // 1. Scan for any document codes mentioned anywhere in the reply
    if (preg_match_all('/\b((?:INV|ORD|LOAD|RUN|SET|PUR|GRN|PRTN|RET|PAY|EXP|JV|ADJ)-[A-Z0-9-]{2,})\b/i', $replyText, $matches)) {
        $missing = [];
        foreach (array_unique($matches[1]) as $tok) {
            $k = mb_strtolower(trim($tok));
            if (!isset($inlineLinks[$k])) {
                $missing[] = $tok;
            }
        }
        if (!empty($missing)) {
            foreach (ai_resolve_document_urls_batch($missing, $ctx) as $docKey => $info) {
                ai_push_inline_link($inlineLinks, $info['doc_number'], $info['url'], $info['title']);
            }
        }
    }

    // 2. Match named reports / registers / operational screens mentioned in the reply
    foreach (ai_get_report_link_map($ctx, $collectedLinks) as $rep) {
        if (stripos($replyText, $rep['label']) !== false) {
            ai_push_inline_link($inlineLinks, $rep['label'], $rep['url'], 'Open ' . $rep['label'] . ' in new tab');
        }
    }

    // 3. Sort longest match first so compound names ("Booker Performance Register") win over short ones
    $list = array_values($inlineLinks);
    usort($list, static function (array $a, array $b): int {
        return mb_strlen($b['match']) <=> mb_strlen($a['match']);
    });

    return array_slice($list, 0, 80);
}

/**
 * Decode stored links_json supporting both legacy pill-only arrays and {pills, inline} objects.
 */
function ai_decode_stored_links(?string $rawJson): array {
    if (empty($rawJson)) {
        return ['pills' => [], 'inline' => []];
    }
    $decoded = json_decode($rawJson, true);
    if (!is_array($decoded)) {
        return ['pills' => [], 'inline' => []];
    }
    if (array_key_exists('pills', $decoded) || array_key_exists('inline', $decoded)) {
        return [
            'pills'  => is_array($decoded['pills'] ?? null) ? $decoded['pills'] : [],
            'inline' => is_array($decoded['inline'] ?? null) ? $decoded['inline'] : [],
        ];
    }
    return ['pills' => $decoded, 'inline' => []];
}

/**
 * Build exact DMS deep-links (with query filter variables) from a tool's arguments & result.
 */
function ai_build_tool_links(string $toolName, array $args, array $result, array $ctx, array &$links): void {
    if (!empty($result['error'])) {
        return;
    }

    $isAdmin = !empty($ctx['is_admin']);
    $canErp  = !empty($ctx['can_erp']);

    // Mobile-only field staff cannot open ERP pages directly; route to Mobile App tabs
    if (!$canErp) {
        if ($toolName === 'get_booker_performance' || $toolName === 'get_sales_and_closing_summary') {
            if (!empty($ctx['booker_id'])) {
                ai_push_link($links, 'My Booker Stats', '#tab-bookerstats', 'bi-graph-up', 'bookerstats');
                ai_push_link($links, 'Book New Order', '#tab-order', 'bi-cart-plus', 'order');
            } elseif (!empty($ctx['salesman_id'])) {
                ai_push_link($links, 'My Delivery Sheet', '#tab-delivery', 'bi-truck', 'delivery');
            }
        } elseif ($toolName === 'get_delivery_and_recovery_status') {
            ai_push_link($links, 'Delivery Sheet', '#tab-delivery', 'bi-truck', 'delivery');
            ai_push_link($links, 'Field Recovery', '#tab-recovery', 'bi-cash-coin', 'recovery');
        } elseif ($toolName === 'lookup_customer_ledger') {
            if (has_permission('mobile_recovery') || has_permission('recovery_view')) {
                ai_push_link($links, 'Field Recovery', '#tab-recovery', 'bi-cash-coin', 'recovery');
            }
            if (has_permission('mobile_order_book')) {
                ai_push_link($links, 'Book Order', '#tab-order', 'bi-cart-plus', 'order');
            }
        }
        return;
    }

    switch ($toolName) {
        case 'get_sales_and_closing_summary':
            $from = $result['period']['from'] ?? date('Y-m-d');
            $to   = $result['period']['to'] ?? $from;
            if ($isAdmin || has_any_permission(['reports_daily_closing', 'reports_daily'])) {
                $qs = ['period' => 'custom', 'from_date' => $from, 'to_date' => $to];
                if (!empty($ctx['scoped_booker_id'])) $qs['booker_id'] = (int)$ctx['scoped_booker_id'];
                if (!empty($ctx['scoped_salesman_id'])) $qs['salesman_id'] = (int)$ctx['scoped_salesman_id'];
                ai_push_link($links, "Daily Closing ({$from})", APP_URL . '/modules/reports/daily_closing.php?' . http_build_query($qs), 'bi-cash-stack');
            }
            if ($isAdmin || has_any_permission(['sales_invoices_view', 'reports_sales', 'reports_daily'])) {
                ai_push_link($links, 'Sales Bills', APP_URL . '/modules/invoices/index.php?' . http_build_query(['start_date' => $from, 'end_date' => $to]), 'bi-receipt');
            }
            if ($isAdmin || has_any_permission(['orders_view', 'orders_create'])) {
                ai_push_link($links, 'Orders List', APP_URL . '/modules/orders/index.php?' . http_build_query(['from_date' => $from, 'to_date' => $to]), 'bi-bag-check');
            }
            break;

        case 'lookup_customer_ledger':
            $matches = $result['customers'] ?? [];
            $queryStr = trim((string)($args['query'] ?? ''));
            if ($isAdmin || has_any_permission(['customers_ledger', 'customers_view'])) {
                if (!empty($matches) && ($queryStr !== '' || count($matches) === 1)) {
                    $top = $matches[0];
                    ai_push_link(
                        $links,
                        mb_substr($top['shop_name'], 0, 26) . ' Ledger',
                        APP_URL . '/modules/customers/statement.php?' . http_build_query(['view' => 'single', 'id' => (int)$top['id']]),
                        'bi-journal-text'
                    );
                    if ($isAdmin || has_permission('sales_invoices_view')) {
                        ai_push_link(
                            $links,
                            mb_substr($top['shop_name'], 0, 24) . ' Bills',
                            APP_URL . '/modules/invoices/index.php?' . http_build_query(['customer_id' => (int)$top['id']]),
                            'bi-receipt'
                        );
                    }
                }
                ai_push_link(
                    $links,
                    'Parties Credit Summary',
                    APP_URL . '/modules/customers/statement.php?' . http_build_query(['view' => 'summary', 'balance_type' => 'credit']),
                    'bi-people'
                );
            }
            if ($isAdmin || has_permission('customers_aging')) {
                ai_push_link(
                    $links,
                    'Parties Credit & Aging',
                    APP_URL . '/modules/reports/customer_aging.php',
                    'bi-hourglass-split'
                );
            }
            break;

        case 'get_booker_performance':
            $from = $result['period']['from'] ?? date('Y-m-01');
            $to   = $result['period']['to'] ?? date('Y-m-d');
            $bookers = $result['bookers'] ?? [];
            $bQuery = trim((string)($args['booker_query'] ?? ''));
            if (count($bookers) === 1 || ($bQuery !== '' && !empty($bookers))) {
                $b = $bookers[0];
                $bid = (int)($b['booker_id'] ?? 0);
                $bName = mb_substr((string)$b['booker_name'], 0, 22);
                if ($bid > 0) {
                    if ($isAdmin || has_permission('customers_aging')) {
                    ai_push_link(
                        $links,
                        'Parties Credit & Aging',
                        APP_URL . '/modules/reports/customer_aging.php',
                        'bi-hourglass-split'
                    );
                }
                if ($isAdmin || has_any_permission(['orders_view', 'orders_create'])) {
                        ai_push_link(
                            $links,
                            "{$bName} Orders ({$from} to {$to})",
                            APP_URL . '/modules/orders/index.php?' . http_build_query(['booker_id' => $bid, 'from_date' => $from, 'to_date' => $to]),
                            'bi-bag-check'
                        );
                    }
                    if ($isAdmin || has_any_permission(['reports_booker_sales', 'reports_sales', 'reports_management'])) {
                        ai_push_link(
                            $links,
                            "{$bName} Performance",
                            APP_URL . '/modules/reports/booker_sales.php?' . http_build_query(['booker_id' => $bid, 'from_date' => $from, 'to_date' => $to]),
                            'bi-bar-chart-line'
                        );
                    }
                    if ($isAdmin || has_permission('sales_invoices_view')) {
                        ai_push_link(
                            $links,
                            "{$bName} Bills",
                            APP_URL . '/modules/invoices/index.php?' . http_build_query(['booker_id' => $bid, 'start_date' => $from, 'end_date' => $to]),
                            'bi-receipt'
                        );
                    }
                    if ($isAdmin || has_any_permission(['customers_ledger', 'customers_view'])) {
                        ai_push_link(
                            $links,
                            "{$bName} Market Udhaar",
                            APP_URL . '/modules/customers/statement.php?' . http_build_query(['view' => 'summary', 'booker_id' => $bid]),
                            'bi-journal-text'
                        );
                    }
                }
            } else {
                if ($isAdmin || has_any_permission(['reports_booker_sales', 'reports_sales', 'reports_management'])) {
                    ai_push_link(
                        $links,
                        'Booker Performance Register',
                        APP_URL . '/modules/reports/booker_sales.php?' . http_build_query(['from_date' => $from, 'to_date' => $to]),
                        'bi-bar-chart-line'
                    );
                }
                if ($isAdmin || has_permission('customers_aging')) {
                    ai_push_link(
                        $links,
                        'Parties Credit & Aging',
                        APP_URL . '/modules/reports/customer_aging.php',
                        'bi-hourglass-split'
                    );
                }
                if ($isAdmin || has_any_permission(['orders_view', 'orders_create'])) {
                    ai_push_link(
                        $links,
                        'All Orders',
                        APP_URL . '/modules/orders/index.php?' . http_build_query(['from_date' => $from, 'to_date' => $to]),
                        'bi-bag-check'
                    );
                }
            }
            break;

        case 'get_delivery_and_recovery_status':
            $date = $result['date'] ?? date('Y-m-d');
            $qs = ['start_date' => $date, 'end_date' => $date];
            $runs = $result['delivery_runs'] ?? [];
            if (!empty($ctx['scoped_salesman_id'])) {
                $qs['salesman_id'] = (int)$ctx['scoped_salesman_id'];
            } elseif (trim((string)($args['salesman_query'] ?? '')) !== '' && !empty($runs[0]['salesman_id'])) {
                $qs['salesman_id'] = (int)$runs[0]['salesman_id'];
            }
            if ($isAdmin || has_permission('delivery_runs_view')) {
                ai_push_link($links, "Delivery Runs ({$date})", APP_URL . '/modules/delivery/index.php?' . http_build_query($qs), 'bi-truck');
            }
            if ($isAdmin || has_permission('settlements_view')) {
                ai_push_link($links, "Settlements ({$date})", APP_URL . '/modules/settlements/index.php?' . http_build_query($qs), 'bi-cash-coin');
            }
            break;

        case 'search_products_and_stock':
            $qStr  = trim((string)($args['query'] ?? ''));
            $low   = !empty($args['low_stock']);
            $prods = $result['products'] ?? [];
            $linkQuery = $qStr;
            if (($result['matched_via'] ?? '') === 'fuzzy_correction' && !empty($prods[0])) {
                $linkQuery = (string)($prods[0]['product_code'] ?: $prods[0]['product_name']);
            }
            $invQs = [];
            if ($linkQuery !== '') $invQs['q'] = $linkQuery;
            if ($low) $invQs['stock_filter'] = 'low';
            if ($isAdmin || has_any_permission(['inventory_view', 'reports_stock'])) {
                ai_push_link($links, $low ? 'Low Stock Report' : 'Stock Balances', APP_URL . '/modules/inventory/index.php' . (!empty($invQs) ? '?' . http_build_query($invQs) : ''), 'bi-boxes');
            }
            if ($qStr !== '' && !empty($prods[0]['id']) && ($isAdmin || has_permission('inventory_ledger'))) {
                ai_push_link($links, mb_substr($prods[0]['product_name'], 0, 22) . ' Stock Ledger', APP_URL . '/modules/inventory/ledger.php?' . http_build_query(['product_id' => (int)$prods[0]['id']]), 'bi-arrow-left-right');
            }
            if ($linkQuery !== '' && ($isAdmin || has_permission('products_view'))) {
                ai_push_link($links, 'Product Catalog', APP_URL . '/modules/products/index.php?' . http_build_query(['search' => $linkQuery]), 'bi-upc-scan');
            }
            break;

        case 'get_profit_loss_summary':
            $from = $result['period']['from'] ?? date('Y-m-01');
            $to   = $result['period']['to'] ?? date('Y-m-d');
            if ($isAdmin || has_any_permission(['reports_profit_loss', 'reports_financial', 'accounting_view'])) {
                ai_push_link($links, "Profit & Loss ({$from} to {$to})", APP_URL . '/modules/reports/profit_loss.php?' . http_build_query(['from_date' => $from, 'to_date' => $to]), 'bi-pie-chart');
            }
            break;

        case 'get_returns_and_salesman_summary':
            $from = $result['period']['from'] ?? date('Y-m-01');
            $to   = $result['period']['to'] ?? date('Y-m-d');
            if ($isAdmin || has_permission('returns_view')) {
                ai_push_link($links, "Sales Returns ({$from} to {$to})", APP_URL . '/modules/returns/index.php?' . http_build_query(['start_date' => $from, 'end_date' => $to]), 'bi-arrow-return-left');
            }
            $smList = $result['by_salesman'] ?? [];
            $smQs = ['from_date' => $from, 'to_date' => $to];
            if (!empty($ctx['scoped_salesman_id'])) {
                $smQs['salesman_id'] = (int)$ctx['scoped_salesman_id'];
            } elseif (count($smList) === 1 && !empty($smList[0]['salesman_id'])) {
                $smQs['salesman_id'] = (int)$smList[0]['salesman_id'];
            } elseif (trim((string)($args['query'] ?? '')) !== '' && !empty($smList[0]['salesman_id'])) {
                $smQs['salesman_id'] = (int)$smList[0]['salesman_id'];
            }
            if ($isAdmin || has_any_permission(['reports_management', 'reports_sales', 'delivery_runs_view', 'settlements_view'])) {
                ai_push_link($links, 'Salesman Delivery & Returns', APP_URL . '/modules/reports/salesman_delivery.php?' . http_build_query($smQs), 'bi-truck');
            }
            if ($isAdmin || has_any_permission(['reports_booker_sales', 'reports_sales'])) {
                ai_push_link($links, 'Booker Performance & Returns', APP_URL . '/modules/reports/booker_sales.php?' . http_build_query(['from_date' => $from, 'to_date' => $to]), 'bi-bar-chart-line');
            }
            break;

        case 'lookup_partners_and_accounts':
            $from = $result['period']['from'] ?? date('Y-m-01');
            $to   = $result['period']['to'] ?? date('Y-m-d');
            $partners = $result['partners'] ?? [];
            $accounts = $result['accounts'] ?? [];
            if ($isAdmin || has_any_permission(['partners_view', 'accounts_view', 'reports_financial'])) {
                if (count($partners) === 1 && !empty($partners[0]['id'])) {
                    ai_push_link($links, mb_substr($partners[0]['partner_name'], 0, 22) . ' Khata', APP_URL . '/modules/partners/ledger.php?' . http_build_query(['partner_id' => (int)$partners[0]['id'], 'from_date' => $from, 'to_date' => $to]), 'bi-person-badge');
                }
                ai_push_link($links, 'Partners Khata', APP_URL . '/modules/partners/index.php', 'bi-people-fill');
            }
            if ($isAdmin || has_permission('accounts_view')) {
                if (count($accounts) === 1 && !empty($accounts[0]['id'])) {
                    ai_push_link($links, mb_substr($accounts[0]['account_name'], 0, 22) . ' Ledger', APP_URL . '/modules/accounts/ledger.php?' . http_build_query(['account_id' => (int)$accounts[0]['id'], 'from_date' => $from, 'to_date' => $to]), 'bi-bank');
                }
                ai_push_link($links, 'Cash & Bank Accounts', APP_URL . '/modules/accounts/index.php', 'bi-wallet2');
            }
            if ($isAdmin || has_any_permission(['expenses_manage', 'expenses_view', 'accounts_view'])) {
                ai_push_link($links, 'Expenses List', APP_URL . '/modules/expenses/index.php?' . http_build_query(['from_date' => $from, 'to_date' => $to]), 'bi-receipt-cutoff');
            }
            break;

        case 'lookup_supplier_ledger':
            $from = $result['period']['from'] ?? date('Y-m-01');
            $to   = $result['period']['to'] ?? date('Y-m-d');
            $sups = $result['suppliers'] ?? [];
            if (!empty($sups) && ($isAdmin || has_any_permission(['suppliers_view', 'purchases_view', 'accounts_view']))) {
                $top = $sups[0];
                if (trim((string)($args['query'] ?? '')) !== '' || count($sups) === 1) {
                    ai_push_link($links, mb_substr($top['supplier_name'], 0, 22) . ' Ledger', APP_URL . '/modules/suppliers/ledger.php?' . http_build_query(['id' => (int)$top['id'], 'from_date' => $from, 'to_date' => $to]), 'bi-journal-text');
                    ai_push_link($links, mb_substr($top['supplier_name'], 0, 22) . ' Profile', APP_URL . '/modules/suppliers/view.php?' . http_build_query(['id' => (int)$top['id']]), 'bi-building');
                }
                ai_push_link($links, 'Suppliers Directory', APP_URL . '/modules/suppliers/index.php', 'bi-truck');
            }
            break;

        case 'lookup_orders_and_invoices':
            $from = $result['period']['from'] ?? date('Y-m-01');
            $to   = $result['period']['to'] ?? date('Y-m-d');
            $orders = $result['orders'] ?? [];
            $invs   = $result['invoices'] ?? [];
            $rets   = $result['returns'] ?? [];
            if (count($orders) === 1 && !empty($orders[0]['id']) && ($isAdmin || has_any_permission(['orders_view', 'orders_create']))) {
                ai_push_link($links, 'View ' . $orders[0]['order_number'], APP_URL . '/modules/orders/view.php?' . http_build_query(['id' => (int)$orders[0]['id']]), 'bi-bag-check');
            } elseif (!empty($orders) && ($isAdmin || has_any_permission(['orders_view', 'orders_create']))) {
                ai_push_link($links, 'Orders List', APP_URL . '/modules/orders/index.php?' . http_build_query(['from_date' => $from, 'to_date' => $to]), 'bi-bag-check');
            }
            if (count($invs) === 1 && !empty($invs[0]['id']) && ($isAdmin || has_permission('sales_invoices_view'))) {
                ai_push_link($links, 'View ' . $invs[0]['invoice_number'], APP_URL . '/modules/invoices/view.php?' . http_build_query(['id' => (int)$invs[0]['id']]), 'bi-receipt');
            } elseif (!empty($invs) && ($isAdmin || has_permission('sales_invoices_view'))) {
                ai_push_link($links, 'Sales Bills', APP_URL . '/modules/invoices/index.php?' . http_build_query(['start_date' => $from, 'end_date' => $to]), 'bi-receipt');
            }
            if (count($rets) === 1 && !empty($rets[0]['id']) && ($isAdmin || has_permission('returns_view'))) {
                ai_push_link($links, 'View ' . $rets[0]['return_number'], APP_URL . '/modules/returns/view.php?' . http_build_query(['id' => (int)$rets[0]['id']]), 'bi-arrow-return-left');
            }
            break;

        case 'audit_data_discrepancies':
            $pendInvoices = $result['pending_stock_returns']['unsettled_invoices'] ?? [];
            $pendVouchers = $result['pending_stock_returns']['unsettled_vouchers'] ?? [];
            if (!empty($pendInvoices) && ($isAdmin || has_any_permission(['returns_create', 'returns_process']))) {
                $first = $pendInvoices[0];
                $qs = ['invoice_id' => (int)$first['invoice_id'], 'customer_id' => (int)$first['customer_id'], 'amount' => (float)$first['pending_amount']];
                if (!empty($first['settlement_id'])) $qs['settlement_id'] = (int)$first['settlement_id'];
                ai_push_link($links, 'Settle Stock: ' . $first['invoice_number'], APP_URL . '/modules/returns/create.php?' . http_build_query($qs), 'bi-box-seam');
            } elseif (!empty($pendVouchers) && ($isAdmin || has_any_permission(['returns_create', 'returns_process']))) {
                $firstV = $pendVouchers[0];
                ai_push_link($links, 'Settle Return: ' . $firstV['return_number'], APP_URL . '/modules/returns/view.php?' . http_build_query(['id' => (int)$firstV['id']]), 'bi-box-seam');
            }
            if ((!empty($pendInvoices) || !empty($pendVouchers)) && ($isAdmin || has_permission('sales_invoices_view'))) {
                ai_push_link($links, 'Sales Bills (Stock Settlement)', APP_URL . '/modules/invoices/index.php', 'bi-receipt');
            }
            if (!empty($result['balance_mismatches']['customers']) && ($isAdmin || has_permission('customers_ledger'))) {
                $c0 = $result['balance_mismatches']['customers'][0];
                ai_push_link($links, mb_substr($c0['shop_name'], 0, 20) . ' Ledger', APP_URL . '/modules/customers/statement.php?' . http_build_query(['view' => 'single', 'id' => (int)$c0['id']]), 'bi-journal-text');
            }
            if (!empty($result['unbalanced_journals']) && ($isAdmin || has_permission('journal_entries'))) {
                ai_push_link($links, 'Journal Vouchers', APP_URL . '/modules/accounts/journal_list.php', 'bi-journal-check');
            }
            if (!empty($result['negative_stock']) && ($isAdmin || has_permission('inventory_adjust'))) {
                ai_push_link($links, 'Stock Adjustment', APP_URL . '/modules/inventory/adjust.php', 'bi-sliders');
            }
            if (!empty($result['pending_handovers']['recoveries']) && ($isAdmin || has_any_permission(['recovery_view', 'payments_manage']))) {
                ai_push_link($links, 'Field Recoveries', APP_URL . '/modules/invoices/recovery.php', 'bi-cash-coin');
            }
            if (!empty($result['pending_handovers']['open_settlements']) && ($isAdmin || has_permission('settlements_view'))) {
                ai_push_link($links, 'Route Settlements', APP_URL . '/modules/settlements/index.php', 'bi-clipboard-check');
            }
            if (!empty($result['stuck_orders']['draft_orders']) && ($isAdmin || has_permission('orders_view'))) {
                ai_push_link($links, 'Draft Orders', APP_URL . '/modules/orders/index.php?status=draft', 'bi-bag');
            }
            break;
    }
}

/**
 * Execute an authorized tool safely with strict RBAC and parameterized queries.
 */
function ai_execute_tool(
    string $name,
    array $args,
    array $ctx,
    ?array &$pendingDraft,
    array &$collectedLinks = [],
    ?array &$pendingAction = null,
    array &$pendingActions = [],
    array &$pendingDrafts = [],
    array &$inlineLinks = []
): array {
    $allowed = ai_get_allowed_tools($ctx);
    if (!isset($allowed[$name])) {
        return ['error' => "Access denied: Your role does not have permission for '{$name}'."];
    }

    $turnDraft  = null;
    $turnAction = null;

    switch ($name) {
        case 'get_sales_and_closing_summary':
            $res = ai_tool_sales_summary($args, $ctx);
            break;
        case 'lookup_customer_ledger':
            $res = ai_tool_customer_ledger($args, $ctx);
            break;
        case 'get_booker_performance':
            $res = ai_tool_booker_performance($args, $ctx);
            break;
        case 'get_delivery_and_recovery_status':
            $res = ai_tool_delivery_status($args, $ctx);
            break;
        case 'search_products_and_stock':
            $res = ai_tool_search_products($args, $ctx);
            break;
        case 'get_profit_loss_summary':
            $res = ai_tool_profit_loss($args, $ctx);
            break;
        case 'get_returns_and_salesman_summary':
            $res = ai_tool_returns_and_salesman_summary($args, $ctx);
            break;
        case 'lookup_partners_and_accounts':
            $res = ai_tool_partners_and_accounts($args, $ctx);
            break;
        case 'lookup_supplier_ledger':
            $res = ai_tool_supplier_ledger($args, $ctx);
            break;
        case 'lookup_orders_and_invoices':
            $res = ai_tool_orders_and_invoices($args, $ctx);
            break;
        case 'audit_data_discrepancies':
            $res = ai_tool_audit_discrepancies($args, $ctx);
            break;
        case 'prepare_draft_order':
            $res = ai_tool_prepare_draft_order($args, $ctx, $turnDraft);
            break;
        case 'prepare_order_status_change':
            $res = ai_tool_prepare_order_status_change($args, $ctx, $turnAction);
            break;
        case 'prepare_expense_entry':
            $res = ai_tool_prepare_expense_entry($args, $ctx, $turnAction);
            break;
        case 'prepare_customer_receipt':
            $res = ai_tool_prepare_customer_receipt($args, $ctx, $turnAction);
            break;
        case 'prepare_direct_invoice_settle':
            $res = ai_tool_prepare_direct_invoice_settle($args, $ctx, $turnAction);
            break;
        case 'prepare_reopen_invoice':
            $res = ai_tool_prepare_reopen_invoice($args, $ctx, $turnAction);
            break;
        case 'prepare_field_approval':
            $res = ai_tool_prepare_field_approval($args, $ctx, $turnAction);
            break;
        case 'prepare_manual_jv':
            $res = ai_tool_prepare_manual_jv($args, $ctx, $turnAction);
            break;
        case 'prepare_supplier_payment':
            $res = ai_tool_prepare_supplier_payment($args, $ctx, $turnAction);
            break;
        case 'prepare_partner_txn':
            $res = ai_tool_prepare_partner_txn($args, $ctx, $turnAction);
            break;
        case 'prepare_stock_adjustment':
            $res = ai_tool_prepare_stock_adjustment($args, $ctx, $turnAction);
            break;
        case 'prepare_create_customer':
            $res = ai_tool_prepare_create_customer($args, $ctx, $turnAction);
            break;
        case 'prepare_update_product_price':
            $res = ai_tool_prepare_update_product_price($args, $ctx, $turnAction);
            break;
        case 'prepare_audit_fix':
            $res = ai_tool_prepare_audit_fix($args, $ctx, $turnAction);
            break;
        case 'prepare_purchase_order':
            $res = ai_tool_prepare_purchase_order($args, $ctx, $turnAction);
            break;
        case 'prepare_goods_receipt':
            $res = ai_tool_prepare_goods_receipt($args, $ctx, $turnAction);
            break;
        case 'prepare_load_sheet':
            $res = ai_tool_prepare_load_sheet($args, $ctx, $turnAction);
            break;
        case 'prepare_cancel_invoice':
            $res = ai_tool_prepare_cancel_invoice($args, $ctx, $turnAction);
            break;
        case 'prepare_sales_return':
            $res = ai_tool_prepare_sales_return($args, $ctx, $turnAction);
            break;
        case 'prepare_create_supplier':
            $res = ai_tool_prepare_create_supplier($args, $ctx, $turnAction);
            break;
        default:
            return ['error' => "Unknown tool '{$name}'."];
    }

    if ($turnDraft !== null) {
        $pendingDraft = $turnDraft;
        $pendingDrafts[] = $turnDraft;
    }
    if ($turnAction !== null) {
        $pendingAction = $turnAction;
        $pendingActions[] = $turnAction;
    }

    ai_build_tool_links($name, $args, $res, $ctx, $collectedLinks);
    ai_collect_tool_inline_links($name, $args, $res, $ctx, $inlineLinks);
    return $res;
}

function ai_tool_sales_summary(array $args, array $ctx): array {
    $today = date('Y-m-d');
    $from = ai_normalize_date($args['from_date'] ?? null, $today);
    $to   = ai_normalize_date($args['to_date'] ?? null, $from);
    if ($to < $from) {
        $to = $from;
    }

    $where = ["si.status IN ('finalized', 'settled')", "si.invoice_date BETWEEN ? AND ?"];
    $params = [$from, $to];
    $scopeLabel = 'Company-wide';

    if ($ctx['scoped_booker_id'] < 0) {
        $where[] = "1=0";
        $scopeLabel = 'Unlinked SRO / Order Booker (Restricted)';
    } elseif ($ctx['scoped_booker_id'] > 0) {
        $where[] = "si.booker_id = ?";
        $params[] = $ctx['scoped_booker_id'];
        $scopeLabel = 'Booker: ' . $ctx['booker_name'];
    } elseif ($ctx['scoped_salesman_id'] > 0) {
        $where[] = "si.salesman_id = ?";
        $params[] = $ctx['scoped_salesman_id'];
        $scopeLabel = 'Salesman: ' . $ctx['salesman_name'];
    }

    $salesRow = db_fetch_one("
        SELECT
            COUNT(*) AS bill_count,
            COALESCE(SUM(si.gross_amount), 0) AS gross_sales,
            COALESCE(SUM(si.item_discount_amount + si.extra_discount_amount + si.settlement_discount), 0) AS total_discounts,
            COALESCE(SUM(si.net_amount), 0) AS net_sales,
            COALESCE(SUM(si.paid_amount), 0) AS cash_received_on_bills,
            COALESCE(SUM(si.credit_amount), 0) AS credit_given,
            COALESCE(SUM(si.return_amount), 0) AS invoice_return_deductions
        FROM sales_invoices si
        WHERE " . implode(' AND ', $where), $params);

    $ordersWhere = ["o.order_date BETWEEN ? AND ?", "o.status != 'cancelled'"];
    $ordersParams = [$from, $to];
    if ($ctx['scoped_booker_id'] < 0) {
        $ordersWhere[] = "1=0";
    } elseif ($ctx['scoped_booker_id'] > 0) {
        $ordersWhere[] = "o.booker_id = ?";
        $ordersParams[] = $ctx['scoped_booker_id'];
    } elseif ($ctx['scoped_salesman_id'] > 0) {
        $ordersWhere[] = "o.salesman_id = ?";
        $ordersParams[] = $ctx['scoped_salesman_id'];
    }
    $ordersRow = db_fetch_one("
        SELECT COUNT(*) AS order_count, COALESCE(SUM(o.net_amount), 0) AS order_value
        FROM orders o
        WHERE " . implode(' AND ', $ordersWhere), $ordersParams);

    $res = [
        'period'                => ['from' => $from, 'to' => $to],
        'scope'                 => $scopeLabel,
        'orders_count'          => (int)($ordersRow['order_count'] ?? 0),
        'orders_value'          => round((float)($ordersRow['order_value'] ?? 0), 2),
        'finalized_bills_count' => (int)($salesRow['bill_count'] ?? 0),
        'gross_sales'           => round((float)($salesRow['gross_sales'] ?? 0), 2),
        'total_discounts'       => round((float)($salesRow['total_discounts'] ?? 0), 2),
        'net_sales'             => round((float)($salesRow['net_sales'] ?? 0), 2),
        'cash_on_invoices'      => round((float)($salesRow['cash_received_on_bills'] ?? 0), 2),
        'credit_given'          => round((float)($salesRow['credit_given'] ?? 0), 2),
        'return_deductions'     => round((float)($salesRow['invoice_return_deductions'] ?? 0), 2),
    ];

    // Company-wide payments, returns & expenses only if not field-staff scoped
    if ($ctx['scoped_booker_id'] === 0 && $ctx['scoped_salesman_id'] === 0) {
        $cp = db_fetch_one("
            SELECT COUNT(*) AS cnt, COALESCE(SUM(amount), 0) AS total
            FROM customer_payments
            WHERE payment_date BETWEEN ? AND ?
        ", [$from, $to]);

        $sr = db_fetch_one("
            SELECT COUNT(*) AS cnt, COALESCE(SUM(total_amount), 0) AS total
            FROM sales_returns
            WHERE status != 'cancelled' AND return_date BETWEEN ? AND ?
        ", [$from, $to]);

        $res['customer_recoveries_count'] = (int)($cp['cnt'] ?? 0);
        $res['customer_recoveries_total'] = round((float)($cp['total'] ?? 0), 2);
        $res['sales_returns_count']       = (int)($sr['cnt'] ?? 0);
        $res['sales_returns_total']       = round((float)($sr['total'] ?? 0), 2);

        if ($ctx['is_admin'] || has_any_permission(['expenses_view', 'reports_daily_closing', 'accounting_view'])) {
            $exp = db_fetch_one("
                SELECT COUNT(*) AS cnt, COALESCE(SUM(amount), 0) AS total
                FROM expenses
                WHERE expense_date BETWEEN ? AND ?
            ", [$from, $to]);
            $res['expenses_count'] = (int)($exp['cnt'] ?? 0);
            $res['expenses_total'] = round((float)($exp['total'] ?? 0), 2);
        }
    }

    return $res;
}

function ai_tool_customer_ledger(array $args, array $ctx): array {
    $q = trim((string)($args['query'] ?? ''));
    $defaultLimit = $q === '' ? 10 : 5;
    $limit = max(1, min(25, (int)($args['limit'] ?? $defaultLimit)));

    $scopeWhere = ["c.is_deleted = 0"];
    $scopeParams = [];
    if ($ctx['scoped_booker_id'] < 0) {
        $scopeWhere[] = "1=0";
    } elseif ($ctx['scoped_booker_id'] > 0) {
        $scopeWhere[] = "c.booker_id = ?";
        $scopeParams[] = (int)$ctx['scoped_booker_id'];
    }

    // Authoritative Market Credit Summary matching modules/reports/customer_aging.php (current_balance >= 1)
    $mktRow = db_fetch_one("
        SELECT
            COALESCE(SUM(CASE WHEN c.current_balance >= 1 THEN c.current_balance ELSE 0 END), 0) AS total_ge_1,
            SUM(CASE WHEN c.current_balance >= 1 THEN 1 ELSE 0 END) AS parties_ge_1,
            COALESCE(SUM(CASE WHEN c.current_balance > 0 THEN c.current_balance ELSE 0 END), 0) AS total_gt_0,
            SUM(CASE WHEN c.current_balance > 0 THEN 1 ELSE 0 END) AS parties_gt_0,
            COALESCE(SUM(CASE WHEN c.current_balance < 0 THEN ABS(c.current_balance) ELSE 0 END), 0) AS advance_total,
            SUM(CASE WHEN c.current_balance < 0 THEN 1 ELSE 0 END) AS advance_count,
            COALESCE(SUM(c.current_balance), 0) AS net_all_balance,
            COALESCE(SUM(CASE WHEN c.current_balance >= 1 AND (c.booker_id IS NULL OR c.booker_id = 0) THEN c.current_balance ELSE 0 END), 0) AS unassigned_booker_ge_1
        FROM customers c
        WHERE " . implode(' AND ', $scopeWhere), $scopeParams);

    $marketSummary = [
        'total_market_credit_aging_match' => round((float)($mktRow['total_ge_1'] ?? 0), 2),
        'parties_count_ge_1'              => (int)($mktRow['parties_ge_1'] ?? 0),
        'total_receivable_gt_0'           => round((float)($mktRow['total_gt_0'] ?? 0), 2),
        'parties_count_gt_0'              => (int)($mktRow['parties_gt_0'] ?? 0),
        'advance_credit_balances'         => round((float)($mktRow['advance_total'] ?? 0), 2),
        'advance_credit_parties'          => (int)($mktRow['advance_count'] ?? 0),
        'net_all_customers_balance'       => round((float)($mktRow['net_all_balance'] ?? 0), 2),
        'unassigned_booker_receivable'    => round((float)($mktRow['unassigned_booker_ge_1'] ?? 0), 2),
    ];

    $where = $scopeWhere;
    $params = $scopeParams;

    if ($q !== '') {
        $like = '%' . $q . '%';
        $where[] = "(c.shop_name LIKE ? OR c.owner_name LIKE ? OR c.customer_code LIKE ? OR c.phone LIKE ?)";
        array_push($params, $like, $like, $like, $like);
        $orderBy = "CASE WHEN c.shop_name = ? THEN 0 WHEN c.shop_name LIKE ? THEN 1 ELSE 2 END, ABS(c.current_balance) DESC";
        $orderParams = [$q, $q . '%'];
    } else {
        $orderBy = "c.current_balance DESC, c.shop_name ASC";
        $orderParams = [];
    }

    $sql = "
        SELECT c.id, c.customer_code, c.shop_name, c.owner_name, c.phone, c.credit_limit,
               c.current_balance, a.area_name, b.booker_name
        FROM customers c
        LEFT JOIN areas a ON a.id = c.area_id
        LEFT JOIN bookers b ON b.id = c.booker_id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY {$orderBy}
        LIMIT {$limit}
    ";
    $rows = db_fetch_all($sql, array_merge($params, $orderParams));

    // Phonetic / typo-tolerant fuzzy fallback if SQL LIKE returned 0 matches
    $fuzzyNote = null;
    if (empty($rows) && $q !== '') {
        $fWhere = ["c.is_deleted = 0"];
        $fParams = [];
        if ($ctx['scoped_booker_id'] < 0) {
            $fWhere[] = "1=0";
        } elseif ($ctx['scoped_booker_id'] > 0) {
            $fWhere[] = "c.booker_id = ?";
            $fParams[] = (int)$ctx['scoped_booker_id'];
        }
        $allCusts = db_fetch_all("
            SELECT c.id, c.customer_code, c.shop_name, c.owner_name, c.phone, c.credit_limit,
                   c.current_balance, a.area_name, b.booker_name
            FROM customers c
            LEFT JOIN areas a ON a.id = c.area_id
            LEFT JOIN bookers b ON b.id = c.booker_id
            WHERE " . implode(' AND ', $fWhere) . "
            LIMIT 800
        ", $fParams);
        $rows = ai_fuzzy_match_rows($q, $allCusts, ['shop_name', 'owner_name', 'customer_code', 'phone'], $limit, 54.0);
        if (!empty($rows)) {
            $fuzzyNote = "No exact match for '{$q}', showing closest system matches via spelling correction.";
        }
    }

    if (empty($rows)) {
        return [
            'market_credit_summary' => $marketSummary,
            'matches'               => [],
            'message'               => 'No matching customers found in your authorized scope.',
        ];
    }

    $matches = [];
    foreach ($rows as $r) {
        $matches[] = [
            'id'              => (int)$r['id'],
            'customer_code'   => $r['customer_code'],
            'shop_name'       => $r['shop_name'],
            'owner_name'      => $r['owner_name'] ?? '',
            'phone'           => $r['phone'] ?? '',
            'area'            => $r['area_name'] ?? '',
            'booker'          => $r['booker_name'] ?? '',
            'credit_limit'    => round((float)$r['credit_limit'], 2),
            'current_balance' => round((float)$r['current_balance'], 2),
        ];
    }

    // Include recent invoices & payments for the #1 match when a search query was given
    $detail = null;
    if ($q !== '' && count($matches) >= 1) {
        $cid = $matches[0]['id'];
        $inv = db_fetch_all("
            SELECT invoice_number, invoice_date, status, net_amount, paid_amount, credit_amount, return_amount, payment_status
            FROM sales_invoices
            WHERE customer_id = ? AND status IN ('finalized', 'settled')
            ORDER BY invoice_date DESC, id DESC
            LIMIT 5
        ", [$cid]);
        $pay = db_fetch_all("
            SELECT payment_number, payment_date, amount, discount_amount, payment_mode
            FROM customer_payments
            WHERE customer_id = ?
            ORDER BY payment_date DESC, id DESC
            LIMIT 5
        ", [$cid]);
        $detail = [
            'customer_shop'   => $matches[0]['shop_name'],
            'recent_invoices' => $inv,
            'recent_payments' => $pay,
        ];
    }

    return [
        'market_credit_summary' => $marketSummary,
        'matches_count'         => count($matches),
        'matched_via'           => $fuzzyNote ? 'fuzzy_correction' : 'direct',
        'note'                  => $fuzzyNote,
        'customers'             => $matches,
        'top_match_detail'      => $detail,
    ];
}

function ai_tool_booker_performance(array $args, array $ctx): array {
    $from = ai_normalize_date($args['from_date'] ?? null, date('Y-m-01'));
    $to   = ai_normalize_date($args['to_date'] ?? null, date('Y-m-d'));
    if ($to < $from) {
        $to = $from;
    }
    $bookerQuery = trim((string)($args['booker_query'] ?? ''));

    $where = ["b.is_deleted = 0", "b.is_active = 1"];
    $params = [];

    if ($ctx['scoped_booker_id'] < 0) {
        $where[] = "1=0";
    } elseif ($ctx['scoped_booker_id'] > 0) {
        $where[] = "b.id = ?";
        $params[] = $ctx['scoped_booker_id'];
    } elseif ($bookerQuery !== '') {
        $like = '%' . $bookerQuery . '%';
        $where[] = "(b.booker_name LIKE ? OR b.booker_code LIKE ?)";
        array_push($params, $like, $like);
    }

    $bookers = db_fetch_all("
        SELECT b.id, b.booker_code, b.booker_name, b.phone, b.commission_rate
        FROM bookers b
        WHERE " . implode(' AND ', $where) . "
        ORDER BY b.booker_name ASC
        LIMIT 25
    ", $params);

    $fuzzyBookerNote = null;
    if (empty($bookers) && $bookerQuery !== '' && $ctx['scoped_booker_id'] === 0) {
        $allBookers = db_fetch_all("
            SELECT b.id, b.booker_code, b.booker_name, b.phone, b.commission_rate
            FROM bookers b
            WHERE b.is_deleted = 0 AND b.is_active = 1
        ");
        $bookers = ai_fuzzy_match_rows($bookerQuery, $allBookers, ['booker_name', 'booker_code', 'phone'], 3, 52.0);
        if (!empty($bookers)) {
            $fuzzyBookerNote = "Auto-corrected booker query '{$bookerQuery}' to closest active booker '{$bookers[0]['booker_name']}'.";
        }
    }

    if (empty($bookers)) {
        return ['period' => ['from' => $from, 'to' => $to], 'bookers' => [], 'message' => 'No matching active bookers found.'];
    }

    $results = [];
    foreach ($bookers as $b) {
        $bid = (int)$b['id'];
        $ord = db_fetch_one("
            SELECT
                COUNT(*) AS orders_booked,
                COALESCE(SUM(net_amount), 0) AS booked_value,
                SUM(CASE WHEN status = 'draft' THEN 1 ELSE 0 END) AS draft_orders,
                SUM(CASE WHEN status = 'confirmed' THEN 1 ELSE 0 END) AS confirmed_orders,
                SUM(CASE WHEN status = 'loaded' THEN 1 ELSE 0 END) AS loaded_orders,
                SUM(CASE WHEN status = 'delivered' THEN 1 ELSE 0 END) AS delivered_orders
            FROM orders
            WHERE booker_id = ? AND status != 'cancelled' AND order_date BETWEEN ? AND ?
        ", [$bid, $from, $to]);

        $inv = db_fetch_one("
            SELECT
                COUNT(*) AS bills_count,
                COALESCE(SUM(gross_amount), 0) AS gross_sales,
                COALESCE(SUM(item_discount_amount + extra_discount_amount + settlement_discount), 0) AS discounts,
                COALESCE(SUM(net_amount), 0) AS net_sales,
                COALESCE(SUM(paid_amount), 0) AS cash_collected,
                COALESCE(SUM(return_amount), 0) AS invoice_returns_amount,
                COALESCE(SUM(credit_amount), 0) AS period_credit_billed
            FROM sales_invoices
            WHERE booker_id = ? AND status IN ('finalized', 'settled') AND invoice_date BETWEEN ? AND ?
        ", [$bid, $from, $to]);

        $retVoucher = db_fetch_one("
            SELECT COUNT(*) AS ret_count, COALESCE(SUM(sr.total_amount), 0) AS ret_total
            FROM sales_returns sr
            INNER JOIN customers c_r ON c_r.id = sr.customer_id
            LEFT JOIN sales_invoices si_r ON si_r.id = sr.invoice_id
            WHERE sr.status != 'cancelled'
              AND sr.return_date BETWEEN ? AND ?
              AND COALESCE(si_r.booker_id, c_r.booker_id) = ?
        ", [$from, $to, $bid]);

        $mktCredit = db_fetch_val("
            SELECT COALESCE(SUM(current_balance), 0)
            FROM customers
            WHERE booker_id = ? AND is_deleted = 0 AND current_balance >= 1
        ", [$bid]);

        $results[] = [
            'booker_id'               => $bid,
            'booker_code'             => $b['booker_code'],
            'booker_name'             => $b['booker_name'],
            'orders_booked'           => (int)($ord['orders_booked'] ?? 0),
            'orders_by_status'        => [
                'draft'     => (int)($ord['draft_orders'] ?? 0),
                'confirmed' => (int)($ord['confirmed_orders'] ?? 0),
                'loaded'    => (int)($ord['loaded_orders'] ?? 0),
                'delivered' => (int)($ord['delivered_orders'] ?? 0),
            ],
            'booked_value'            => round((float)($ord['booked_value'] ?? 0), 2),
            'bills_count'             => (int)($inv['bills_count'] ?? 0),
            'gross_sales'             => round((float)($inv['gross_sales'] ?? 0), 2),
            'discounts'               => round((float)($inv['discounts'] ?? 0), 2),
            'net_sales'               => round((float)($inv['net_sales'] ?? 0), 2),
            'cash_collected'          => round((float)($inv['cash_collected'] ?? 0), 2),
            'returns_vouchers_count'  => (int)($retVoucher['ret_count'] ?? 0),
            'returns_amount'          => round((float)($retVoucher['ret_total'] ?? 0), 2),
            'invoice_return_deductions'=> round((float)($inv['invoice_returns_amount'] ?? 0), 2),
            'period_credit_billed'    => round((float)($inv['period_credit_billed'] ?? 0), 2),
            'total_market_udhaar'     => round((float)$mktCredit, 2),
        ];
    }

    usort($results, fn($a, $b) => $b['net_sales'] <=> $a['net_sales']);

    $marketSummary = null;
    if ($bookerQuery === '' && $ctx['scoped_booker_id'] === 0) {
        $agingRow = db_fetch_one("
            SELECT
                COALESCE(SUM(current_balance), 0) AS total_ge_1,
                COUNT(*) AS parties_ge_1
            FROM customers
            WHERE is_deleted = 0 AND current_balance >= 1
        ");
        $agingTotal = round((float)($agingRow['total_ge_1'] ?? 0), 2);
        $activeBookersSum = round(array_sum(array_column($results, 'total_market_udhaar')), 2);
        $marketSummary = [
            'aging_report_total_market_credit'     => $agingTotal,
            'parties_count_ge_1'                   => (int)($agingRow['parties_ge_1'] ?? 0),
            'active_bookers_udhaar_sum'            => $activeBookersSum,
            'unassigned_or_inactive_booker_udhaar' => round($agingTotal - $activeBookersSum, 2),
            'credit_terminology_note'              => 'period_credit_billed is only new credit invoices billed inside from..to; aging_report_total_market_credit is current net ledger receivable (customers.current_balance >= 1) matching customer_aging.php.',
        ];
    }

    return [
        'period'         => ['from' => $from, 'to' => $to],
        'matched_via'    => $fuzzyBookerNote ? 'fuzzy_correction' : 'direct',
        'note'           => $fuzzyBookerNote,
        'market_summary' => $marketSummary,
        'bookers'        => $results,
    ];
}

function ai_tool_delivery_status(array $args, array $ctx): array {
    $date = ai_normalize_date($args['date'] ?? null, date('Y-m-d'));
    $salesmanQuery = trim((string)($args['salesman_query'] ?? ''));

    $where = ["dr.run_date = ?"];
    $params = [$date];
    if ($ctx['scoped_salesman_id'] > 0) {
        $where[] = "dr.salesman_id = ?";
        $params[] = $ctx['scoped_salesman_id'];
    } elseif ($salesmanQuery !== '') {
        $where[] = "s.salesman_name LIKE ?";
        $params[] = '%' . $salesmanQuery . '%';
    }

    $runs = db_fetch_all("
        SELECT dr.run_number, dr.run_date, dr.salesman_id, dr.status, dr.handover_status, dr.handover_cash_declared,
               dr.total_bills, dr.total_amount, s.salesman_name, a.area_name, ls.load_number,
               COALESCE(SUM(drb.cash_collected), 0) AS cash_collected,
               COALESCE(SUM(drb.credit_given), 0) AS credit_given,
               COALESCE(SUM(drb.return_value), 0) AS return_value,
               SUM(CASE WHEN drb.delivery_status = 'delivered' THEN 1 ELSE 0 END) AS delivered_bills
        FROM delivery_runs dr
        LEFT JOIN salesmen s ON s.id = dr.salesman_id
        LEFT JOIN areas a ON a.id = dr.area_id
        LEFT JOIN load_sheets ls ON ls.id = dr.load_sheet_id
        LEFT JOIN delivery_run_bills drb ON drb.delivery_run_id = dr.id
        WHERE " . implode(' AND ', $where) . "
        GROUP BY dr.id
        ORDER BY dr.id DESC
        LIMIT 20
    ", $params);

    $frWhere = ["fr.recovery_date = ?"];
    $frParams = [$date];
    if ($ctx['scoped_salesman_id'] > 0) {
        $frWhere[] = "(fr.salesman_id = ? OR fr.collected_by_user_id = ?)";
        $frParams[] = $ctx['scoped_salesman_id'];
        $frParams[] = $ctx['user_id'];
    }
    $recoveries = db_fetch_all("
        SELECT fr.receipt_ref, c.shop_name, fr.amount, fr.discount_amount, fr.payment_mode, fr.status, s.salesman_name
        FROM field_recoveries fr
        LEFT JOIN customers c ON c.id = fr.customer_id
        LEFT JOIN salesmen s ON s.id = fr.salesman_id
        WHERE " . implode(' AND ', $frWhere) . "
        ORDER BY fr.id DESC
        LIMIT 20
    ", $frParams);

    return [
        'date'             => $date,
        'delivery_runs'    => $runs,
        'field_recoveries' => $recoveries,
    ];
}

function ai_tool_search_products(array $args, array $ctx): array {
    $q = trim((string)($args['query'] ?? ''));
    $lowStock = !empty($args['low_stock']);
    $limit = max(1, min(15, (int)($args['limit'] ?? 8)));
    $canSeeCost = $ctx['is_admin'] || has_any_permission(['inventory_valuation', 'reports_stock', 'reports_profit_loss']);

    $where = ["p.is_deleted = 0", "p.is_active = 1"];
    $params = [];
    if ($q !== '') {
        $like = '%' . $q . '%';
        $where[] = "(p.product_name LIKE ? OR p.product_code LIKE ? OR p.barcode LIKE ?)";
        array_push($params, $like, $like, $like);
    }

    $having = '';
    if ($lowStock) {
        $having = "HAVING p.min_stock_level > 0 AND COALESCE(SUM(sb.saleable_qty), 0) <= (p.min_stock_level * GREATEST(p.carton_qty * p.pack_qty, 1))";
    }

    $sql = "
        SELECT p.id, p.product_code, p.product_name, p.carton_qty, p.pack_qty, p.min_stock_level,
               p.wholesale_rate, p.carton_rate, p.piece_rate, p.retail_rate, p.retail_carton_rate, p.retail_piece_rate,
               p.purchase_rate, p.purchase_carton_rate, p.purchase_piece_rate,
               c.category_name, br.brand_name, sup.supplier_name,
               COALESCE(SUM(sb.saleable_qty), 0) AS saleable_pieces,
               COALESCE(SUM(sb.damaged_qty), 0) AS damaged_pieces,
               COALESCE(SUM(sb.total_value), 0) AS stock_value
        FROM products p
        LEFT JOIN stock_balances sb ON sb.product_id = p.id
        LEFT JOIN product_categories c ON c.id = p.category_id
        LEFT JOIN brands br ON br.id = p.brand_id
        LEFT JOIN suppliers sup ON sup.id = p.supplier_id
        WHERE " . implode(' AND ', $where) . "
        GROUP BY p.id
        {$having}
        ORDER BY " . ($lowStock ? "saleable_pieces ASC" : ($q !== '' ? "p.product_name ASC" : "saleable_pieces DESC")) . "
        LIMIT {$limit}
    ";
    $rows = db_fetch_all($sql, $params);

    $fuzzyProdNote = null;
    if (empty($rows) && $q !== '' && !$lowStock) {
        $allProds = db_fetch_all("
            SELECT p.id, p.product_code, p.product_name, p.carton_qty, p.pack_qty, p.min_stock_level,
                   p.wholesale_rate, p.carton_rate, p.piece_rate, p.retail_rate, p.retail_carton_rate, p.retail_piece_rate,
                   p.purchase_rate, p.purchase_carton_rate, p.purchase_piece_rate,
                   c.category_name, br.brand_name, sup.supplier_name,
                   COALESCE(SUM(sb.saleable_qty), 0) AS saleable_pieces,
                   COALESCE(SUM(sb.damaged_qty), 0) AS damaged_pieces,
                   COALESCE(SUM(sb.total_value), 0) AS stock_value
            FROM products p
            LEFT JOIN stock_balances sb ON sb.product_id = p.id
            LEFT JOIN product_categories c ON c.id = p.category_id
            LEFT JOIN brands br ON br.id = p.brand_id
            LEFT JOIN suppliers sup ON sup.id = p.supplier_id
            WHERE p.is_deleted = 0 AND p.is_active = 1
            GROUP BY p.id
            LIMIT 800
        ");
        $rows = ai_fuzzy_match_rows($q, $allProds, ['product_name', 'product_code', 'brand_name'], $limit, 52.0);
        if (!empty($rows)) {
            $fuzzyProdNote = "Auto-corrected product query '{$q}' to closest system products.";
        }
    }

    $items = [];
    foreach ($rows as $p) {
        $ratios = get_product_packaging_ratios($p);
        $pcsPerCtn = max(1, (int)$ratios['pcs_per_ctn']);
        $saleablePcs = (float)$p['saleable_pieces'];
        $ctnsAvail = floor($saleablePcs / $pcsPerCtn);
        $remPcs = fmod($saleablePcs, $pcsPerCtn);

        $wsCtn = (float)$p['carton_rate'] > 0 ? (float)$p['carton_rate'] : ((float)$p['wholesale_rate'] * $pcsPerCtn);
        $mrpCtn = (float)$p['retail_carton_rate'] > 0 ? (float)$p['retail_carton_rate'] : ((float)$p['retail_rate'] * $pcsPerCtn);

        $entry = [
            'id'                => (int)$p['id'],
            'product_code'      => $p['product_code'],
            'product_name'      => $p['product_name'],
            'brand'             => $p['brand_name'] ?? '',
            'category'          => $p['category_name'] ?? '',
            'supplier'          => $p['supplier_name'] ?? '',
            'packs_per_ctn'     => $ratios['packs_per_ctn'],
            'pcs_per_pack'      => $ratios['pcs_per_pack'],
            'pcs_per_ctn'       => $pcsPerCtn,
            'saleable_pieces'   => $saleablePcs,
            'saleable_summary'  => "{$ctnsAvail} ctn + {$remPcs} pcs",
            'damaged_pieces'    => (float)$p['damaged_pieces'],
            'wholesale_ctn_rate'=> round($wsCtn, 2),
            'mrp_ctn_rate'      => round($mrpCtn, 2),
        ];
        if ($canSeeCost) {
            $entry['stock_value'] = round((float)$p['stock_value'], 2);
        }
        $items[] = $entry;
    }

    return [
        'products_count' => count($items),
        'matched_via'    => $fuzzyProdNote ? 'fuzzy_correction' : 'direct',
        'note'           => $fuzzyProdNote,
        'products'       => $items,
    ];
}

function ai_tool_partners_and_accounts(array $args, array $ctx): array {
    $q    = trim((string)($args['query'] ?? ''));
    $from = ai_normalize_date($args['from_date'] ?? null, date('Y-m-01'));
    $to   = ai_normalize_date($args['to_date'] ?? null, date('Y-m-d'));
    if ($to < $from) $to = $from;

    // 1. Partners
    $allPartners = db_fetch_all("
        SELECT id, partner_code, partner_name, urdu_name, role, phone,
               opening_balance, current_balance, expense_share_type, expense_share_value,
               profit_share_percentage, notes
        FROM partners
        WHERE is_active = 1
        ORDER BY partner_name ASC
    ");
    $matchedPartners = $allPartners;
    $fuzzyNote = null;
    if ($q !== '') {
        $likeMatches = array_values(array_filter($allPartners, function ($p) use ($q) {
            return stripos((string)$p['partner_name'], $q) !== false
                || stripos((string)$p['partner_code'], $q) !== false
                || stripos((string)($p['urdu_name'] ?? ''), $q) !== false;
        }));
        $matchedPartners = !empty($likeMatches)
            ? $likeMatches
            : ai_fuzzy_match_rows($q, $allPartners, ['partner_name', 'partner_code', 'urdu_name'], 5, 52.0);
        if (empty($likeMatches) && !empty($matchedPartners)) {
            $fuzzyNote = "Auto-corrected partner query '{$q}'.";
        }
    }

    $partnersOut = array_map(fn($p) => [
        'id'                      => (int)$p['id'],
        'partner_code'            => $p['partner_code'],
        'partner_name'            => $p['partner_name'],
        'urdu_name'               => $p['urdu_name'] ?? '',
        'role'                    => $p['role'] ?? '',
        'opening_balance'         => round((float)$p['opening_balance'], 2),
        'current_balance'         => round((float)$p['current_balance'], 2),
        'profit_share_percentage' => round((float)$p['profit_share_percentage'], 2),
        'expense_share_type'      => $p['expense_share_type'] ?? '',
        'expense_share_value'     => round((float)$p['expense_share_value'], 2),
    ], $matchedPartners);

    // Recent partner transactions (for single matched partner or overall recent)
    $ptWhere = ["pt.transaction_date BETWEEN ? AND ?"];
    $ptParams = [$from, $to];
    if (count($partnersOut) === 1 && $q !== '') {
        $ptWhere[] = "pt.partner_id = ?";
        $ptParams[] = $partnersOut[0]['id'];
    }
    $partnerTxns = db_fetch_all("
        SELECT pt.transaction_number, pt.transaction_date, p.partner_name, pt.transaction_type,
               pt.debit, pt.credit, pt.running_balance, pt.description
        FROM partner_transactions pt
        LEFT JOIN partners p ON p.id = pt.partner_id
        WHERE " . implode(' AND ', $ptWhere) . "
        ORDER BY pt.transaction_date DESC, pt.id DESC
        LIMIT 10
    ", $ptParams);

    // 2. Cash & Bank Accounts
    $allAccounts = db_fetch_all("
        SELECT id, account_code, account_name, account_type, sub_type, bank_name, current_balance
        FROM accounts
        WHERE is_active = 1
        ORDER BY account_type ASC, account_name ASC
    ");
    $matchedAccounts = $allAccounts;
    if ($q !== '') {
        $accMatches = ai_fuzzy_match_rows($q, $allAccounts, ['account_name', 'account_code', 'bank_name'], 5, 56.0);
        if (!empty($accMatches)) {
            $matchedAccounts = $accMatches;
        }
    }
    $accountsOut = array_map(fn($a) => [
        'id'              => (int)$a['id'],
        'account_code'    => $a['account_code'],
        'account_name'    => $a['account_name'],
        'account_type'    => $a['account_type'],
        'current_balance' => round((float)$a['current_balance'], 2),
    ], array_slice($matchedAccounts, 0, 15));

    // 3. Period Expense Summary
    $expensesByCat = db_fetch_all("
        SELECT COALESCE(ec.category_name, 'Uncategorized') AS category_name,
               COUNT(*) AS entries, COALESCE(SUM(e.amount), 0) AS total_amount
        FROM expenses e
        LEFT JOIN expense_categories ec ON ec.id = e.expense_category_id
        WHERE e.expense_date BETWEEN ? AND ?
        GROUP BY ec.id
        ORDER BY total_amount DESC
        LIMIT 10
    ", [$from, $to]);

    return [
        'period'               => ['from' => $from, 'to' => $to],
        'matched_via'          => $fuzzyNote ? 'fuzzy_correction' : 'direct',
        'note'                 => $fuzzyNote,
        'partners'             => $partnersOut,
        'partner_transactions' => $partnerTxns,
        'accounts'             => $accountsOut,
        'expenses_by_category' => $expensesByCat,
    ];
}

function ai_tool_supplier_ledger(array $args, array $ctx): array {
    $q     = trim((string)($args['query'] ?? ''));
    $from  = ai_normalize_date($args['from_date'] ?? null, date('Y-m-01'));
    $to    = ai_normalize_date($args['to_date'] ?? null, date('Y-m-d'));
    if ($to < $from) $to = $from;
    $limit = max(1, min(15, (int)($args['limit'] ?? 5)));

    $where = ["s.is_deleted = 0"];
    $params = [];
    if ($q !== '') {
        $like = '%' . $q . '%';
        $where[] = "(s.supplier_name LIKE ? OR s.company_name LIKE ? OR s.supplier_code LIKE ? OR s.phone LIKE ?)";
        array_push($params, $like, $like, $like, $like);
    }

    $rows = db_fetch_all("
        SELECT s.id, s.supplier_code, s.supplier_name, s.company_name, s.contact_person,
               s.phone, s.city, s.opening_balance, s.current_balance
        FROM suppliers s
        WHERE " . implode(' AND ', $where) . "
        ORDER BY ABS(s.current_balance) DESC, s.supplier_name ASC
        LIMIT {$limit}
    ", $params);

    $fuzzyNote = null;
    if (empty($rows) && $q !== '') {
        $allSups = db_fetch_all("
            SELECT s.id, s.supplier_code, s.supplier_name, s.company_name, s.contact_person,
                   s.phone, s.city, s.opening_balance, s.current_balance
            FROM suppliers s
            WHERE s.is_deleted = 0
        ");
        $rows = ai_fuzzy_match_rows($q, $allSups, ['supplier_name', 'company_name', 'supplier_code', 'contact_person'], $limit, 52.0);
        if (!empty($rows)) {
            $fuzzyNote = "Auto-corrected supplier query '{$q}'.";
        }
    }

    if (empty($rows)) {
        return ['period' => ['from' => $from, 'to' => $to], 'suppliers' => [], 'message' => 'No matching suppliers found.'];
    }

    $suppliers = array_map(fn($s) => [
        'id'              => (int)$s['id'],
        'supplier_code'   => $s['supplier_code'],
        'supplier_name'   => $s['supplier_name'],
        'company_name'    => $s['company_name'] ?? '',
        'phone'           => $s['phone'] ?? '',
        'current_balance' => round((float)$s['current_balance'], 2),
    ], $rows);

    $detail = null;
    if ($q !== '' && !empty($suppliers)) {
        $sid = $suppliers[0]['id'];
        $pos = db_fetch_all("
            SELECT purchase_number, order_date, net_amount, status
            FROM purchase_orders
            WHERE supplier_id = ? AND status != 'cancelled'
            ORDER BY order_date DESC, id DESC
            LIMIT 5
        ", [$sid]);
        $pays = db_fetch_all("
            SELECT payment_number, payment_date, amount, payment_mode
            FROM supplier_payments
            WHERE supplier_id = ?
            ORDER BY payment_date DESC, id DESC
            LIMIT 5
        ", [$sid]);
        $detail = [
            'supplier_name'    => $suppliers[0]['supplier_name'],
            'recent_purchases' => $pos,
            'recent_payments'  => $pays,
        ];
    }

    return [
        'period'           => ['from' => $from, 'to' => $to],
        'matched_via'      => $fuzzyNote ? 'fuzzy_correction' : 'direct',
        'note'             => $fuzzyNote,
        'suppliers'        => $suppliers,
        'top_match_detail' => $detail,
    ];
}

function ai_tool_orders_and_invoices(array $args, array $ctx): array {
    $q       = trim((string)($args['query'] ?? ''));
    $docType = strtolower(trim((string)($args['doc_type'] ?? 'all')));
    $status  = strtolower(trim((string)($args['status'] ?? '')));
    $from    = ai_normalize_date($args['from_date'] ?? null, date('Y-m-01'));
    $to      = ai_normalize_date($args['to_date'] ?? null, date('Y-m-d'));
    if ($to < $from) $to = $from;

    // Auto-detect prefix if user pasted ORD-, INV-, RET-
    if ($docType === 'all' && $q !== '') {
        if (stripos($q, 'ORD-') !== false) $docType = 'order';
        elseif (stripos($q, 'INV-') !== false) $docType = 'invoice';
        elseif (stripos($q, 'RET-') !== false) $docType = 'return';
    }

    $orders = [];
    $invoices = [];
    $returns = [];

    // If $q might be a misspelled customer or booker name, resolve candidate IDs fuzzily too
    $fuzzyCustIds = [];
    $fuzzyBookerIds = [];
    if ($q !== '' && !preg_match('/^(ORD|INV|RET)-/i', $q)) {
        $custPool = db_fetch_all("SELECT id, shop_name, customer_code FROM customers WHERE is_deleted = 0 LIMIT 800");
        foreach (ai_fuzzy_match_rows($q, $custPool, ['shop_name', 'customer_code'], 3, 62.0) as $mc) {
            $fuzzyCustIds[] = (int)$mc['id'];
        }
        $bookerPool = db_fetch_all("SELECT id, booker_name, booker_code FROM bookers WHERE is_deleted = 0");
        foreach (ai_fuzzy_match_rows($q, $bookerPool, ['booker_name', 'booker_code'], 2, 62.0) as $mb) {
            $fuzzyBookerIds[] = (int)$mb['id'];
        }
    }

    // 1. Orders
    if (in_array($docType, ['all', 'order'], true) && ($ctx['is_admin'] || has_any_permission(['orders_view', 'orders_create']) || $ctx['booker_id'] > 0)) {
        $ow = ["1=1"];
        $op = [];
        if ($q === '' || !preg_match('/^ORD-/i', $q)) {
            $ow[] = "o.order_date BETWEEN ? AND ?";
            $op[] = $from;
            $op[] = $to;
        }
        if ($ctx['scoped_booker_id'] < 0) {
            $ow[] = "1=0";
        } elseif ($ctx['scoped_booker_id'] > 0) {
            $ow[] = "o.booker_id = ?";
            $op[] = $ctx['scoped_booker_id'];
        }
        if ($status !== '' && in_array($status, ['draft', 'confirmed', 'loaded', 'delivered', 'cancelled'], true)) {
            $ow[] = "o.status = ?";
            $op[] = $status;
        }
        if ($q !== '') {
            $like = '%' . $q . '%';
            $orParts = ["o.order_number LIKE ?", "c.shop_name LIKE ?", "b.booker_name LIKE ?"];
            array_push($op, $like, $like, $like);
            if (!empty($fuzzyCustIds)) {
                $orParts[] = "o.customer_id IN (" . implode(',', array_map('intval', $fuzzyCustIds)) . ")";
            }
            if (!empty($fuzzyBookerIds)) {
                $orParts[] = "o.booker_id IN (" . implode(',', array_map('intval', $fuzzyBookerIds)) . ")";
            }
            $ow[] = '(' . implode(' OR ', $orParts) . ')';
        }
        $orders = db_fetch_all("
            SELECT o.id, o.customer_id, o.order_number, o.order_date, o.status, o.net_amount, o.total_cartons,
                   c.shop_name, b.booker_name
            FROM orders o
            LEFT JOIN customers c ON c.id = o.customer_id
            LEFT JOIN bookers b ON b.id = o.booker_id
            WHERE " . implode(' AND ', $ow) . "
            ORDER BY o.order_date DESC, o.id DESC
            LIMIT 10
        ", $op);
    }

    // 2. Sales Invoices
    if (in_array($docType, ['all', 'invoice'], true) && ($ctx['is_admin'] || has_any_permission(['sales_invoices_view', 'reports_sales']) || $ctx['booker_id'] > 0 || $ctx['salesman_id'] > 0)) {
        $iw = ["1=1"];
        $ip = [];
        if ($q === '' || !preg_match('/^INV-/i', $q)) {
            $iw[] = "si.invoice_date BETWEEN ? AND ?";
            $ip[] = $from;
            $ip[] = $to;
        }
        if ($ctx['scoped_booker_id'] < 0) {
            $iw[] = "1=0";
        } elseif ($ctx['scoped_booker_id'] > 0) {
            $iw[] = "si.booker_id = ?";
            $ip[] = $ctx['scoped_booker_id'];
        } elseif ($ctx['scoped_salesman_id'] > 0) {
            $iw[] = "si.salesman_id = ?";
            $ip[] = $ctx['scoped_salesman_id'];
        }
        if ($status === 'unpaid' || $status === 'credit') {
            $iw[] = "si.status IN ('finalized', 'settled') AND si.credit_amount > 0";
        } elseif ($status !== '' && in_array($status, ['draft', 'finalized', 'settled', 'cancelled'], true)) {
            $iw[] = "si.status = ?";
            $ip[] = $status;
        }
        if ($q !== '') {
            $like = '%' . $q . '%';
            $orParts = ["si.invoice_number LIKE ?", "c.shop_name LIKE ?", "b.booker_name LIKE ?"];
            array_push($ip, $like, $like, $like);
            if (!empty($fuzzyCustIds)) {
                $orParts[] = "si.customer_id IN (" . implode(',', array_map('intval', $fuzzyCustIds)) . ")";
            }
            if (!empty($fuzzyBookerIds)) {
                $orParts[] = "si.booker_id IN (" . implode(',', array_map('intval', $fuzzyBookerIds)) . ")";
            }
            $iw[] = '(' . implode(' OR ', $orParts) . ')';
        }
        $invoices = db_fetch_all("
            SELECT si.id, si.customer_id, si.invoice_number, si.invoice_date, si.status, si.payment_status,
                   si.net_amount, si.paid_amount, si.credit_amount, si.return_amount,
                   c.shop_name, b.booker_name
            FROM sales_invoices si
            LEFT JOIN customers c ON c.id = si.customer_id
            LEFT JOIN bookers b ON b.id = si.booker_id
            WHERE " . implode(' AND ', $iw) . "
            ORDER BY si.invoice_date DESC, si.id DESC
            LIMIT 10
        ", $ip);
    }

    // 3. Sales Returns
    if (in_array($docType, ['all', 'return'], true) && $ctx['scoped_booker_id'] === 0 && ($ctx['is_admin'] || has_permission('returns_view'))) {
        $rw = ["1=1"];
        $rp = [];
        if ($q === '' || !preg_match('/^RET-/i', $q)) {
            $rw[] = "sr.return_date BETWEEN ? AND ?";
            $rp[] = $from;
            $rp[] = $to;
        }
        if ($q !== '') {
            $like = '%' . $q . '%';
            $orParts = ["sr.return_number LIKE ?", "c.shop_name LIKE ?"];
            array_push($rp, $like, $like);
            if (!empty($fuzzyCustIds)) {
                $orParts[] = "sr.customer_id IN (" . implode(',', array_map('intval', $fuzzyCustIds)) . ")";
            }
            $rw[] = '(' . implode(' OR ', $orParts) . ')';
        }
        $returns = db_fetch_all("
            SELECT sr.id, sr.customer_id, sr.return_number, sr.return_date, sr.total_amount, sr.status, sr.condition_type,
                   c.shop_name
            FROM sales_returns sr
            LEFT JOIN customers c ON c.id = sr.customer_id
            WHERE " . implode(' AND ', $rw) . "
            ORDER BY sr.return_date DESC, sr.id DESC
            LIMIT 10
        ", $rp);
    }

    return [
        'period'   => ['from' => $from, 'to' => $to],
        'orders'   => $orders,
        'invoices' => $invoices,
        'returns'  => $returns,
    ];
}

function ai_tool_profit_loss(array $args, array $ctx): array {
    $from = ai_normalize_date($args['from_date'] ?? null, date('Y-m-01'));
    $to   = ai_normalize_date($args['to_date'] ?? null, date('Y-m-d'));
    if ($to < $from) {
        $to = $from;
    }

    $sales = db_fetch_one("
        SELECT COALESCE(SUM(net_amount), 0) AS net_sales, COUNT(*) AS bills
        FROM sales_invoices
        WHERE status IN ('finalized', 'settled') AND invoice_date BETWEEN ? AND ?
    ", [$from, $to]);

    $returns = db_fetch_one("
        SELECT COALESCE(SUM(total_amount), 0) AS total_returns
        FROM sales_returns
        WHERE status != 'cancelled' AND return_date BETWEEN ? AND ?
    ", [$from, $to]);

    // Match DMS schema: COGS from product purchase cost columns
    $cogs = db_fetch_val("
        SELECT COALESCE(SUM(
            sii.quantity * (
                CASE
                    WHEN p.purchase_piece_rate > 0 THEN p.purchase_piece_rate
                    WHEN (p.carton_qty * p.pack_qty) > 0 THEN p.purchase_rate / (p.carton_qty * p.pack_qty)
                    WHEN p.carton_qty > 0 THEN p.purchase_rate / p.carton_qty
                    ELSE p.purchase_rate
                END
            )
        ), 0)
        FROM sales_invoice_items sii
        INNER JOIN sales_invoices si ON si.id = sii.invoice_id
        INNER JOIN products p ON p.id = sii.product_id
        WHERE si.status IN ('finalized', 'settled') AND si.invoice_date BETWEEN ? AND ?
    ", [$from, $to]);

    $expenses = db_fetch_val("
        SELECT COALESCE(SUM(amount), 0)
        FROM expenses
        WHERE expense_date BETWEEN ? AND ?
    ", [$from, $to]);

    $netSales    = round((float)($sales['net_sales'] ?? 0), 2);
    $retVal      = round((float)($returns['total_returns'] ?? 0), 2);
    $netRevenue  = round($netSales - $retVal, 2);
    $cogsVal     = round((float)$cogs, 2);
    $grossProfit = round($netRevenue - $cogsVal, 2);
    $expVal      = round((float)$expenses, 2);
    $netProfit   = round($grossProfit - $expVal, 2);

    return [
        'period'        => ['from' => $from, 'to' => $to],
        'bills_count'   => (int)($sales['bills'] ?? 0),
        'net_sales'     => $netSales,
        'sales_returns' => $retVal,
        'net_revenue'   => $netRevenue,
        'cogs_estimated'=> $cogsVal,
        'gross_profit'  => $grossProfit,
        'expenses'      => $expVal,
        'net_profit'    => $netProfit,
    ];
}

function ai_tool_returns_and_salesman_summary(array $args, array $ctx): array {
    $from  = ai_normalize_date($args['from_date'] ?? null, date('Y-m-01'));
    $to    = ai_normalize_date($args['to_date'] ?? null, date('Y-m-d'));
    if ($to < $from) $to = $from;
    $q = trim((string)($args['query'] ?? ''));

    // 1. Overall sales_returns & invoice return deductions (respecting field-staff scope)
    $srWhere = ["sr.status != 'cancelled'", "sr.return_date BETWEEN ? AND ?"];
    $srParams = [$from, $to];
    $siWhere = ["si.status IN ('finalized', 'settled')", "si.invoice_date BETWEEN ? AND ?"];
    $siParams = [$from, $to];

    if ($ctx['scoped_booker_id'] < 0) {
        $srWhere[] = "1=0";
        $siWhere[] = "1=0";
    } elseif ($ctx['scoped_booker_id'] > 0) {
        $srWhere[] = "COALESCE(si.booker_id, c.booker_id) = ?";
        $srParams[] = $ctx['scoped_booker_id'];
        $siWhere[] = "si.booker_id = ?";
        $siParams[] = $ctx['scoped_booker_id'];
    } elseif ($ctx['scoped_salesman_id'] > 0) {
        $srWhere[] = "COALESCE(si.salesman_id, st.salesman_id) = ?";
        $srParams[] = $ctx['scoped_salesman_id'];
        $siWhere[] = "si.salesman_id = ?";
        $siParams[] = $ctx['scoped_salesman_id'];
    }

    $voucherTotals = db_fetch_one("
        SELECT COUNT(*) AS vouchers_count,
               COALESCE(SUM(sr.total_amount), 0) AS vouchers_total,
               COALESCE(SUM(CASE WHEN sr.condition_type = 'saleable' THEN sr.total_amount ELSE 0 END), 0) AS saleable_total,
               COALESCE(SUM(CASE WHEN sr.condition_type = 'damaged' THEN sr.total_amount ELSE 0 END), 0) AS damaged_total,
               COALESCE(SUM(CASE WHEN sr.condition_type = 'expired' THEN sr.total_amount ELSE 0 END), 0) AS expired_total
        FROM sales_returns sr
        LEFT JOIN customers c ON c.id = sr.customer_id
        LEFT JOIN sales_invoices si ON si.id = sr.invoice_id
        LEFT JOIN settlements st ON st.id = sr.settlement_id
        WHERE " . implode(' AND ', $srWhere), $srParams);

    $invReturnTotal = db_fetch_val("
        SELECT COALESCE(SUM(si.return_amount), 0)
        FROM sales_invoices si
        WHERE " . implode(' AND ', $siWhere), $siParams);

    // 2. Ranked by Salesman (unless user is strictly a booker)
    $bySalesman = [];
    if ($ctx['scoped_booker_id'] === 0) {
        $smWhere = ["si.status IN ('finalized', 'settled')", "si.invoice_date BETWEEN ? AND ?"];
        $smParams = [$from, $to];
        if ($ctx['scoped_salesman_id'] > 0) {
            $smWhere[] = "si.salesman_id = ?";
            $smParams[] = $ctx['scoped_salesman_id'];
        }
        $smRows = db_fetch_all("
            SELECT s.id AS salesman_id, s.salesman_name,
                   COUNT(si.id) AS bills_count,
                   COALESCE(SUM(si.net_amount), 0) AS net_sales,
                   COALESCE(SUM(si.paid_amount), 0) AS cash_collected,
                   COALESCE(SUM(si.credit_amount), 0) AS credit_given,
                   COALESCE(SUM(si.return_amount), 0) AS invoice_return_deductions
            FROM salesmen s
            INNER JOIN sales_invoices si ON si.salesman_id = s.id
            WHERE " . implode(' AND ', $smWhere) . "
            GROUP BY s.id
            ORDER BY invoice_return_deductions DESC, net_sales DESC
        ", $smParams);

        $smVoucherMap = [];
        $vRows = db_fetch_all("
            SELECT COALESCE(si.salesman_id, st.salesman_id) AS sid,
                   COUNT(*) AS ret_vouchers, COALESCE(SUM(sr.total_amount), 0) AS ret_vouchers_amount
            FROM sales_returns sr
            LEFT JOIN sales_invoices si ON si.id = sr.invoice_id
            LEFT JOIN settlements st ON st.id = sr.settlement_id
            WHERE sr.status != 'cancelled' AND sr.return_date BETWEEN ? AND ?
            GROUP BY sid
        ", [$from, $to]);
        foreach ($vRows as $vr) {
            $smVoucherMap[(int)$vr['sid']] = $vr;
        }

        foreach ($smRows as $r) {
            $sid = (int)$r['salesman_id'];
            $v = $smVoucherMap[$sid] ?? ['ret_vouchers' => 0, 'ret_vouchers_amount' => 0];
            $bySalesman[] = [
                'salesman_id'               => $sid,
                'salesman_name'             => $r['salesman_name'],
                'bills_count'               => (int)$r['bills_count'],
                'net_sales'                 => round((float)$r['net_sales'], 2),
                'cash_collected'            => round((float)$r['cash_collected'], 2),
                'credit_given'              => round((float)$r['credit_given'], 2),
                'invoice_return_deductions' => round((float)$r['invoice_return_deductions'], 2),
                'return_vouchers_count'     => (int)$v['ret_vouchers'],
                'return_vouchers_amount'    => round((float)$v['ret_vouchers_amount'], 2),
            ];
        }
        if ($q !== '') {
            $matchedSm = ai_fuzzy_match_rows($q, $bySalesman, ['salesman_name'], 5, 55.0);
            if (!empty($matchedSm)) $bySalesman = $matchedSm;
        }
    }

    // 3. Ranked by Order Booker (unless strictly a salesman)
    $byBooker = [];
    if ($ctx['scoped_salesman_id'] === 0) {
        $bkWhere = ["b.is_deleted = 0"];
        $bkParams = [$from, $to, $from, $to];
        if ($ctx['scoped_booker_id'] < 0) {
            $bkWhere[] = "1=0";
        } elseif ($ctx['scoped_booker_id'] > 0) {
            $bkWhere[] = "b.id = ?";
            $bkParams[] = $ctx['scoped_booker_id'];
        }
        $byBooker = db_fetch_all("
            SELECT b.id AS booker_id, b.booker_name, b.booker_code,
                   COALESCE(ret.ret_vouchers, 0) AS return_vouchers_count,
                   COALESCE(ret.ret_amount, 0) AS return_vouchers_amount,
                   COALESCE(inv.inv_ret, 0) AS invoice_return_deductions
            FROM bookers b
            LEFT JOIN (
                SELECT COALESCE(si_r.booker_id, c_r.booker_id) AS bid,
                       COUNT(*) AS ret_vouchers,
                       SUM(sr.total_amount) AS ret_amount
                FROM sales_returns sr
                INNER JOIN customers c_r ON c_r.id = sr.customer_id
                LEFT JOIN sales_invoices si_r ON si_r.id = sr.invoice_id
                WHERE sr.status != 'cancelled' AND sr.return_date BETWEEN ? AND ?
                GROUP BY bid
            ) ret ON ret.bid = b.id
            LEFT JOIN (
                SELECT si.booker_id AS bid, SUM(si.return_amount) AS inv_ret
                FROM sales_invoices si
                WHERE si.status IN ('finalized', 'settled') AND si.invoice_date BETWEEN ? AND ?
                GROUP BY si.booker_id
            ) inv ON inv.bid = b.id
            WHERE " . implode(' AND ', $bkWhere) . "
            HAVING return_vouchers_amount > 0 OR invoice_return_deductions > 0
            ORDER BY return_vouchers_amount DESC, invoice_return_deductions DESC
        ", $bkParams);
        if ($q !== '') {
            $matchedBk = ai_fuzzy_match_rows($q, $byBooker, ['booker_name', 'booker_code'], 5, 55.0);
            if (!empty($matchedBk)) $byBooker = $matchedBk;
        }
    }

    // 4. Top Shops by Returns
    $topCustomers = db_fetch_all("
        SELECT c.id AS customer_id, c.shop_name, COUNT(*) AS ret_vouchers,
               COALESCE(SUM(sr.total_amount), 0) AS return_vouchers_amount
        FROM sales_returns sr
        INNER JOIN customers c ON c.id = sr.customer_id
        LEFT JOIN sales_invoices si ON si.id = sr.invoice_id
        LEFT JOIN settlements st ON st.id = sr.settlement_id
        WHERE " . implode(' AND ', $srWhere) . "
        GROUP BY c.id
        ORDER BY return_vouchers_amount DESC
        LIMIT 8
    ", $srParams);

    return [
        'period' => ['from' => $from, 'to' => $to],
        'summary' => [
            'return_vouchers_count'     => (int)($voucherTotals['vouchers_count'] ?? 0),
            'return_vouchers_total'     => round((float)($voucherTotals['vouchers_total'] ?? 0), 2),
            'saleable_returns_total'    => round((float)($voucherTotals['saleable_total'] ?? 0), 2),
            'damaged_returns_total'     => round((float)($voucherTotals['damaged_total'] ?? 0), 2),
            'expired_returns_total'     => round((float)($voucherTotals['expired_total'] ?? 0), 2),
            'invoice_return_deductions' => round((float)$invReturnTotal, 2),
        ],
        'by_salesman'   => $bySalesman,
        'by_booker'     => $byBooker,
        'top_customers' => $topCustomers,
    ];
}

/**
 * Audit DMS database for real data-entry mistakes, pending stock returns, and reconciliation issues,
 * returning both affected records and concrete system solutions.
 */
function ai_tool_audit_discrepancies(array $args, array $ctx): array {
    $focus = strtolower(trim((string)($args['focus'] ?? 'all')));
    $runAll = ($focus === '' || $focus === 'all');
    $out = ['focus' => $focus ?: 'all', 'solutions' => []];

    // 1. Pending Stock Returns (return recorded on invoice/settlement without physical stock check-in, OR stock_settled = 0)
    if ($runAll || $focus === 'pending_stock_returns') {
        $unsettledInvoices = db_fetch_all("
            SELECT si.id AS invoice_id, si.invoice_number, si.invoice_date, si.customer_id,
                   c.shop_name, s.salesman_name,
                   ROUND(si.return_amount, 2) AS recorded_return_amount,
                   ROUND(COALESCE((
                       SELECT SUM(sr.total_amount)
                       FROM sales_returns sr
                       WHERE sr.invoice_id = si.id AND sr.status != 'cancelled' AND sr.stock_settled = 1
                   ), 0), 2) AS settled_stock_amount,
                   ROUND(si.return_amount - COALESCE((
                       SELECT SUM(sr.total_amount)
                       FROM sales_returns sr
                       WHERE sr.invoice_id = si.id AND sr.status != 'cancelled' AND sr.stock_settled = 1
                   ), 0), 2) AS pending_amount,
                   (SELECT sti.settlement_id FROM settlement_items sti WHERE sti.invoice_id = si.id AND sti.return_amount > 0 ORDER BY sti.id DESC LIMIT 1) AS settlement_id
            FROM sales_invoices si
            LEFT JOIN customers c ON c.id = si.customer_id
            LEFT JOIN salesmen s ON s.id = si.salesman_id
            WHERE si.status != 'cancelled' AND si.return_amount > 0
            HAVING pending_amount > 0.5
            ORDER BY si.invoice_date DESC, si.id DESC
            LIMIT 25
        ");

        $unsettledVouchers = db_fetch_all("
            SELECT sr.id, sr.return_number, sr.return_date, sr.invoice_id, sr.customer_id,
                   c.shop_name, sr.total_amount, sr.status, sr.condition_type
            FROM sales_returns sr
            LEFT JOIN customers c ON c.id = sr.customer_id
            WHERE sr.status != 'cancelled' AND sr.stock_settled = 0
            ORDER BY sr.return_date DESC, sr.id DESC
            LIMIT 25
        ");

        $unverifiedField = db_fetch_all("
            SELECT fri.id, fri.invoice_id, c.shop_name, p.product_name, fri.amount, fri.condition_type
            FROM field_return_items fri
            LEFT JOIN customers c ON c.id = fri.customer_id
            LEFT JOIN products p ON p.id = fri.product_id
            WHERE fri.warehouse_verified = 0
            ORDER BY fri.id DESC
            LIMIT 15
        ");

        $totInvPend = array_sum(array_map(fn($r) => (float)$r['pending_amount'], $unsettledInvoices));
        $totVouchPend = array_sum(array_map(fn($r) => (float)$r['total_amount'], $unsettledVouchers));

        $out['pending_stock_returns'] = [
            'unsettled_invoices_count' => count($unsettledInvoices),
            'unsettled_invoices_total' => round($totInvPend, 2),
            'unsettled_invoices'       => $unsettledInvoices,
            'unsettled_vouchers_count' => count($unsettledVouchers),
            'unsettled_vouchers_total' => round($totVouchPend, 2),
            'unsettled_vouchers'       => $unsettledVouchers,
            'unverified_field_returns' => $unverifiedField,
        ];
        if (!empty($unsettledInvoices) || !empty($unsettledVouchers)) {
            $out['solutions'][] = 'Pending Stock Returns: Sales Bills page (modules/invoices/index.php) ya direct Stock Return Settlement link par jayein, returned physical items (Carton/Pack/Pcs) & condition (Saleable/Damaged) select kar ke Save Bill Return karein taake stock warehouse mein wapis add ho.';
        }
    }

    // 2. Customer Balance vs GL Mismatch & Invoice Equation Check
    if ($runAll || $focus === 'balance_mismatch') {
        $custMismatches = db_fetch_all("
            SELECT * FROM (
                SELECT c.id, c.customer_code, c.shop_name,
                       ROUND(c.opening_balance, 2) AS opening_balance,
                       ROUND(c.current_balance, 2) AS current_balance,
                       ROUND(c.opening_balance + COALESCE(SUM(jel.debit - jel.credit), 0), 2) AS expected_gl_balance,
                       ROUND(c.current_balance - (c.opening_balance + COALESCE(SUM(jel.debit - jel.credit), 0)), 2) AS difference
                FROM customers c
                LEFT JOIN journal_entry_lines jel ON jel.party_type = 'customer' AND jel.party_id = c.id
                WHERE c.is_deleted = 0
                GROUP BY c.id
            ) t
            WHERE ABS(t.difference) > 1.0
            ORDER BY ABS(t.difference) DESC
            LIMIT 15
        ");

        $invMathMismatch = db_fetch_all("
            SELECT si.id, si.invoice_number, si.invoice_date, c.shop_name,
                   ROUND(si.net_amount, 2) AS net_amount,
                   ROUND(si.paid_amount + si.credit_amount + si.return_amount + si.settlement_discount, 2) AS accounted_total,
                   ROUND(si.net_amount - (si.paid_amount + si.credit_amount + si.return_amount + si.settlement_discount), 2) AS difference
            FROM sales_invoices si
            LEFT JOIN customers c ON c.id = si.customer_id
            WHERE si.status = 'settled'
              AND ABS(si.net_amount - (si.paid_amount + si.credit_amount + si.return_amount + si.settlement_discount)) > 1.0
            ORDER BY si.id DESC
            LIMIT 15
        ");

        $out['balance_mismatches'] = [
            'customers_count' => count($custMismatches),
            'customers'       => $custMismatches,
            'invoices_count'  => count($invMathMismatch),
            'invoices'        => $invMathMismatch,
        ];
        if (!empty($custMismatches) || !empty($invMathMismatch)) {
            $out['solutions'][] = 'Balance/Invoice Mismatch: Customer Ledger (Statement) check karein; agar entry ulta (Debit/Credit ghalt) hui ho to Accounts -> Journal Vouchers mein reversing/adjusting JV dalein, ya settled bill ko Direct Settle / Edit se balance reconcile karein.';
        }
    }

    // 3. Unbalanced Journal Entries
    if ($runAll || $focus === 'unbalanced_journals') {
        $unbalancedJVs = db_fetch_all("
            SELECT * FROM (
                SELECT je.id, je.entry_number, je.entry_date, je.narration,
                       ROUND(COALESCE(SUM(l.debit), 0), 2) AS total_debit,
                       ROUND(COALESCE(SUM(l.credit), 0), 2) AS total_credit,
                       ROUND(COALESCE(SUM(l.debit), 0) - COALESCE(SUM(l.credit), 0), 2) AS diff
                FROM journal_entries je
                LEFT JOIN journal_entry_lines l ON l.journal_entry_id = je.id
                GROUP BY je.id
            ) t
            WHERE ABS(t.diff) > 0.05
            ORDER BY t.id DESC
            LIMIT 15
        ");
        $out['unbalanced_journals'] = $unbalancedJVs;
        if (!empty($unbalancedJVs)) {
            $out['solutions'][] = 'Unbalanced JV: Accounts -> Journal Vouchers mein Edit button se voucher khol kar Debit aur Credit sides barabar karein.';
        }
    }

    // 4. Negative Stock Balances
    if ($runAll || $focus === 'negative_stock') {
        $negStock = db_fetch_all("
            SELECT sb.id, p.id AS product_id, p.product_code, p.product_name, w.warehouse_name,
                   sb.saleable_qty, sb.damaged_qty
            FROM stock_balances sb
            INNER JOIN products p ON p.id = sb.product_id
            LEFT JOIN warehouses w ON w.id = sb.warehouse_id
            WHERE sb.saleable_qty < 0 OR sb.damaged_qty < 0
            ORDER BY sb.saleable_qty ASC
            LIMIT 15
        ");
        $out['negative_stock'] = $negStock;
        if (!empty($negStock)) {
            $out['solutions'][] = 'Negative Stock: Purchase GRN missing ho sakti hai ya wrong product par dispatch hua; Purchases -> Receive Goods (GRN) check karein ya Inventory -> Stock Adjustment se physical count match karein.';
        }
    }

    // 5. Pending Handovers, Open Settlements & Pending Field Recoveries
    if ($runAll || $focus === 'pending_handovers') {
        $pendingHandovers = db_fetch_all("
            SELECT dr.id, dr.run_number, dr.run_date, s.salesman_name, dr.handover_cash_declared, dr.handover_status
            FROM delivery_runs dr
            LEFT JOIN salesmen s ON s.id = dr.salesman_id
            WHERE dr.handover_status = 'pending_approval' AND dr.status != 'completed'
            ORDER BY dr.id DESC LIMIT 15
        ");
        $openSettlements = db_fetch_all("
            SELECT st.id, st.settlement_number, st.settlement_date, s.salesman_name, st.status, st.difference_amount
            FROM settlements st
            LEFT JOIN salesmen s ON s.id = st.salesman_id
            WHERE st.status != 'finalized' OR ABS(st.difference_amount) > 0.5
            ORDER BY st.id DESC LIMIT 15
        ");
        $pendingRecoveries = db_fetch_all("
            SELECT fr.id, fr.receipt_ref, fr.recovery_date, c.shop_name, fr.amount, s.salesman_name
            FROM field_recoveries fr
            LEFT JOIN customers c ON c.id = fr.customer_id
            LEFT JOIN salesmen s ON s.id = fr.salesman_id
            WHERE fr.status IN ('pending', 'pending_approval')
            ORDER BY fr.id DESC LIMIT 15
        ");
        $out['pending_handovers'] = [
            'submitted_handovers' => $pendingHandovers,
            'open_settlements'    => $openSettlements,
            'recoveries'          => $pendingRecoveries,
        ];
        if (!empty($pendingHandovers) || !empty($openSettlements) || !empty($pendingRecoveries)) {
            $out['solutions'][] = 'Pending Approvals/Settlements: Route Settlement ya Field Recoveries page se pending entries review & approve/finalize karein taake Cash/Ledger balance update ho.';
        }
    }

    // 6. Stuck Draft Orders & Unloaded Confirmed Orders
    if ($runAll || $focus === 'stuck_orders') {
        $draftOrders = db_fetch_all("
            SELECT o.id, o.order_number, o.order_date, c.shop_name, b.booker_name, o.net_amount
            FROM orders o
            LEFT JOIN customers c ON c.id = o.customer_id
            LEFT JOIN bookers b ON b.id = o.booker_id
            WHERE o.status = 'draft'
            ORDER BY o.id DESC LIMIT 15
        ");
        $out['stuck_orders'] = ['draft_orders' => $draftOrders];
        if (!empty($draftOrders)) {
            $out['solutions'][] = 'Draft Orders: Order Booking list (status=draft) mein ja kar orders Confirm karein ya unnecessary drafts Cancel karein.';
        }
    }

    // 7. Recent High-Risk Audit Logs (Edits, Cancellations, Deletions)
    if ($focus === 'audit_logs') {
        $logs = db_fetch_all("
            SELECT al.created_at, COALESCE(u.full_name, u.username, 'System') AS user_name,
                   al.action, al.module, al.record_id, al.details
            FROM audit_logs al
            LEFT JOIN users u ON u.id = al.user_id
            WHERE al.action REGEXP 'cancel|delete|edit|adjust|jv|return|reopen|settle'
            ORDER BY al.id DESC
            LIMIT 20
        ");
        $out['recent_critical_audit_logs'] = $logs;
    }

    return $out;
}

/**
 * Resolve product pricing and packaging deterministically on server for a draft order preview.
 */
function ai_tool_prepare_draft_order(array $args, array $ctx, ?array &$pendingDraft): array {
    $customerQuery = trim((string)($args['customer_query'] ?? ''));
    $rawItems = is_array($args['items'] ?? null) ? $args['items'] : [];
    $pricingMode = strtolower(trim((string)($args['pricing_mode'] ?? '')));
    if (!in_array($pricingMode, ['wholesale', 'mrp'], true)) {
        $pricingMode = get_default_pricing_mode();
    }
    $remarks = clean_input((string)($args['remarks'] ?? 'Drafted via AI Assistant'));

    if ($customerQuery === '') {
        return ['error' => 'Customer/shop name is required to prepare a draft order.'];
    }
    if (empty($rawItems)) {
        return ['error' => 'At least one product item with quantity is required.'];
    }

    // 1. Resolve Customer
    $cWhere = ["c.is_deleted = 0", "c.is_active = 1"];
    $cParams = [];
    if ($ctx['scoped_booker_id'] < 0) {
        $cWhere[] = "1=0";
    } elseif ($ctx['scoped_booker_id'] > 0) {
        $cWhere[] = "c.booker_id = ?";
        $cParams[] = (int)$ctx['scoped_booker_id'];
    }
    $like = '%' . $customerQuery . '%';
    $cWhere[] = "(c.shop_name LIKE ? OR c.customer_code LIKE ? OR c.phone LIKE ?)";
    array_push($cParams, $like, $like, $like);

    $custMatches = db_fetch_all("
        SELECT c.id, c.customer_code, c.shop_name, c.area_id, c.booker_id, c.current_balance, a.area_name
        FROM customers c
        LEFT JOIN areas a ON a.id = c.area_id
        WHERE " . implode(' AND ', $cWhere) . "
        ORDER BY CASE WHEN c.shop_name = ? THEN 0 WHEN c.shop_name LIKE ? THEN 1 ELSE 2 END, c.shop_name ASC
        LIMIT 5
    ", array_merge($cParams, [$customerQuery, $customerQuery . '%']));

    if (empty($custMatches)) {
        $fWhere = ["c.is_deleted = 0", "c.is_active = 1"];
        $fParams = [];
        if ($ctx['scoped_booker_id'] < 0) {
            $fWhere[] = "1=0";
        } elseif ($ctx['scoped_booker_id'] > 0) {
            $fWhere[] = "c.booker_id = ?";
            $fParams[] = (int)$ctx['scoped_booker_id'];
        }
        $allC = db_fetch_all("
            SELECT c.id, c.customer_code, c.shop_name, c.area_id, c.booker_id, c.current_balance, a.area_name
            FROM customers c
            LEFT JOIN areas a ON a.id = c.area_id
            WHERE " . implode(' AND ', $fWhere) . "
            LIMIT 800
        ", $fParams);
        $custMatches = ai_fuzzy_match_rows($customerQuery, $allC, ['shop_name', 'customer_code'], 4, 58.0);
    }

    if (empty($custMatches)) {
        return ['status' => 'needs_clarification', 'reason' => "No active shop matched '{$customerQuery}' in your scope."];
    }
    // If multiple distinct shops and none is exact or clear fuzzy winner, ask user to pick
    $exactShop = strcasecmp($custMatches[0]['shop_name'], $customerQuery) === 0
        || strcasecmp($custMatches[0]['customer_code'], $customerQuery) === 0
        || (!empty($custMatches[0]['_fuzzy_score']) && (float)$custMatches[0]['_fuzzy_score'] >= 78.0 && (count($custMatches) === 1 || ((float)$custMatches[0]['_fuzzy_score'] - (float)($custMatches[1]['_fuzzy_score'] ?? 0)) >= 10.0));
    if (count($custMatches) > 1 && !$exactShop) {
        return [
            'status'     => 'needs_clarification',
            'reason'     => "Multiple shops match '{$customerQuery}'. Please ask the user to confirm the exact shop:",
            'candidates' => array_map(fn($c) => ['shop_name' => $c['shop_name'], 'code' => $c['customer_code'], 'area' => $c['area_name']], $custMatches),
        ];
    }
    $cust = $custMatches[0];

    // Determine booker_id cleanly
    $bookerId = $ctx['booker_id'] > 0 ? $ctx['booker_id'] : (int)($cust['booker_id'] ?? 0);
    if ($bookerId <= 0) {
        $fallbackBooker = db_fetch_val("SELECT id FROM bookers WHERE is_deleted = 0 AND is_active = 1 ORDER BY id ASC LIMIT 1");
        $bookerId = (int)$fallbackBooker;
    }

    // 2. Resolve Items
    $resolvedItems = [];
    $warnings = [];
    $grossAmount = 0.0;
    $totalCartons = 0.0;
    $totalUnits = 0.0;

    foreach ($rawItems as $row) {
        $pQuery = trim((string)($row['product_query'] ?? ''));
        $ctnQty = max(0.0, (float)($row['carton_qty'] ?? 0));
        $pckQty = max(0.0, (float)($row['pack_qty'] ?? 0));
        $pcsQty = max(0.0, (float)($row['pcs_qty'] ?? 0));
        if ($pQuery === '' || ($ctnQty <= 0 && $pckQty <= 0 && $pcsQty <= 0)) {
            continue;
        }

        $pLike = '%' . $pQuery . '%';
        $pMatches = db_fetch_all("
            SELECT p.*, COALESCE(SUM(sb.saleable_qty), 0) AS saleable_pieces
            FROM products p
            LEFT JOIN stock_balances sb ON sb.product_id = p.id
            WHERE p.is_deleted = 0 AND p.is_active = 1
              AND (p.product_name LIKE ? OR p.product_code LIKE ? OR p.barcode LIKE ?)
            GROUP BY p.id
            ORDER BY CASE WHEN p.product_name = ? THEN 0 WHEN p.product_name LIKE ? THEN 1 ELSE 2 END, p.product_name ASC
            LIMIT 4
        ", [$pLike, $pLike, $pLike, $pQuery, $pQuery . '%']);

        if (empty($pMatches)) {
            $allP = db_fetch_all("
                SELECT p.*, COALESCE(SUM(sb.saleable_qty), 0) AS saleable_pieces
                FROM products p
                LEFT JOIN stock_balances sb ON sb.product_id = p.id
                WHERE p.is_deleted = 0 AND p.is_active = 1
                GROUP BY p.id
                LIMIT 800
            ");
            $pMatches = ai_fuzzy_match_rows($pQuery, $allP, ['product_name', 'product_code'], 4, 56.0);
        }

        if (empty($pMatches)) {
            return ['status' => 'needs_clarification', 'reason' => "Product '{$pQuery}' not found."];
        }
        $exactProd = strcasecmp($pMatches[0]['product_name'], $pQuery) === 0
            || strcasecmp($pMatches[0]['product_code'], $pQuery) === 0
            || (!empty($pMatches[0]['_fuzzy_score']) && (float)$pMatches[0]['_fuzzy_score'] >= 78.0 && (count($pMatches) === 1 || ((float)$pMatches[0]['_fuzzy_score'] - (float)($pMatches[1]['_fuzzy_score'] ?? 0)) >= 10.0));
        if (count($pMatches) > 1 && !$exactProd) {
            return [
                'status'     => 'needs_clarification',
                'reason'     => "Multiple products match '{$pQuery}'. Ask user which one:",
                'candidates' => array_map(fn($p) => ['product_name' => $p['product_name'], 'code' => $p['product_code']], $pMatches),
            ];
        }

        $prod = $pMatches[0];
        $ratios = get_product_packaging_ratios($prod);
        $packsPerCtn = $ratios['packs_per_ctn'];
        $pcsPerPack  = $ratios['pcs_per_pack'];
        $pcsPerCtn   = max(1, (int)$ratios['pcs_per_ctn']);

        $basePieces  = calculate_base_pieces($ctnQty, $pckQty, $pcsQty, $packsPerCtn, $pcsPerPack);
        $cartonEquiv = calculate_carton_equivalent($ctnQty, $pckQty, $pcsQty, $packsPerCtn, $pcsPerPack);

        // Choose rate matching requested/logical unit
        $unitCode = strtolower(trim((string)($row['unit_mode'] ?? '')));
        if (!in_array($unitCode, ['ctn', 'pack', 'pcs'], true)) {
            if ($ctnQty > 0 || ($pckQty <= 0 && $pcsQty <= 0)) {
                $unitCode = 'ctn';
            } elseif ($pckQty > 0) {
                $unitCode = 'pack';
            } else {
                $unitCode = 'pcs';
            }
        }

        $ctnRate = ($pricingMode === 'mrp')
            ? ((float)$prod['retail_carton_rate'] > 0 ? (float)$prod['retail_carton_rate'] : ((float)$prod['retail_rate'] * $pcsPerCtn))
            : ((float)$prod['carton_rate'] > 0 ? (float)$prod['carton_rate'] : ((float)$prod['wholesale_rate'] * $pcsPerCtn));
        $pcsRate = ($pricingMode === 'mrp')
            ? ((float)$prod['retail_piece_rate'] > 0 ? (float)$prod['retail_piece_rate'] : ($pcsPerCtn > 0 ? $ctnRate / $pcsPerCtn : 0))
            : ((float)$prod['piece_rate'] > 0 ? (float)$prod['piece_rate'] : ($pcsPerCtn > 0 ? $ctnRate / $pcsPerCtn : 0));
        $packRate = $pcsPerPack > 0 ? ($pcsRate * $pcsPerPack) : ($packsPerCtn > 0 ? $ctnRate / $packsPerCtn : $ctnRate);

        if ($unitCode === 'pcs') {
            $unitId = 4;
            $rate = round($pcsRate, 2);
            $lineTotal = round($basePieces * $rate, 2);
        } elseif ($unitCode === 'pack') {
            $unitId = 3;
            $rate = round($packRate, 2);
            $packsTotal = ($ctnQty * $packsPerCtn) + $pckQty + ($pcsPerPack > 0 ? ($pcsQty / $pcsPerPack) : 0);
            $lineTotal = round($packsTotal * $rate, 2);
        } else {
            $unitId = 1;
            $rate = round($ctnRate, 2);
            $lineTotal = round($cartonEquiv * $rate, 2);
        }

        $saleablePcs = (float)$prod['saleable_pieces'];
        if ($basePieces > $saleablePcs) {
            $warnings[] = "{$prod['product_name']}: requested {$basePieces} pcs, available stock is {$saleablePcs} pcs.";
        }

        $grossAmount += $lineTotal;
        $totalCartons += $ctnQty;
        $totalUnits += $basePieces;

        $resolvedItems[] = [
            'product_id'   => (int)$prod['id'],
            'product_code' => $prod['product_code'],
            'product_name' => $prod['product_name'],
            'unit_id'      => $unitId,
            'unit_code'    => $unitCode,
            'carton_qty'   => $ctnQty,
            'pack_qty'     => $pckQty,
            'pcs_qty'      => $pcsQty,
            'quantity'     => $basePieces,
            'rate'         => $rate,
            'line_total'   => $lineTotal,
        ];
    }

    if (empty($resolvedItems)) {
        return ['error' => 'No valid items with positive quantities were found.'];
    }

    $grossAmount = round($grossAmount, 2);
    $draftToken = bin2hex(random_bytes(16));

    $authoritativePayload = [
        'draft_token'   => $draftToken,
        'user_id'       => $ctx['user_id'],
        'customer_id'   => (int)$cust['id'],
        'customer_code' => $cust['customer_code'],
        'shop_name'     => $cust['shop_name'],
        'area_id'       => (int)($cust['area_id'] ?? 0) ?: null,
        'area_name'     => $cust['area_name'] ?? '',
        'booker_id'     => $bookerId > 0 ? $bookerId : null,
        'pricing_mode'  => $pricingMode,
        'order_date'    => date('Y-m-d'),
        'remarks'       => $remarks,
        'total_cartons' => round($totalCartons, 2),
        'total_units'   => round($totalUnits, 2),
        'gross_amount'  => $grossAmount,
        'net_amount'    => $grossAmount,
        'items'         => $resolvedItems,
        'warnings'      => $warnings,
        'created_at'    => time(),
    ];

    // Store server-side in session so client cannot tamper with rates/totals/customer
    if (session_status() === PHP_SESSION_ACTIVE) {
        if (!isset($_SESSION['ai_pending_drafts']) || !is_array($_SESSION['ai_pending_drafts'])) {
            $_SESSION['ai_pending_drafts'] = [];
        }
        // Keep up to 25 pending drafts per session
        if (count($_SESSION['ai_pending_drafts']) >= 25) {
            $_SESSION['ai_pending_drafts'] = array_slice($_SESSION['ai_pending_drafts'], -24, 24, true);
        }
        $_SESSION['ai_pending_drafts'][$draftToken] = $authoritativePayload;
    }

    $pendingDraft = $authoritativePayload;

    if (function_exists('log_audit')) {
        log_audit(
            'ai_prepare_draft_order',
            'ai_assistant',
            (string)$cust['id'],
            "Prepared AI draft order preview for {$cust['shop_name']} (" . count($resolvedItems) . " items, Net: Rs. " . number_format($grossAmount, 2) . ")"
        );
    }

    return [
        'status'        => 'ready_for_confirmation',
        'message'       => 'Draft order prepared (NOT saved yet). Tell the user to review the confirmation card below and click Confirm & Save Draft Order.',
        'shop_name'     => $cust['shop_name'],
        'pricing_mode'  => $pricingMode,
        'net_amount'    => $grossAmount,
        'items_count'   => count($resolvedItems),
        'warnings'      => $warnings,
    ];
}

/**
 * Commit a server-verified draft order AFTER explicit user confirmation click.
 */
function ai_create_confirmed_draft_order(string $draftToken, array $ctx): array {
    if (!function_exists('is_ai_write_feature_enabled') || !is_ai_write_feature_enabled()) {
        throw new Exception('AI Confirmed Safe Actions feature is disabled in system_features.');
    }
    $cfg = ai_get_config();
    if (!$cfg['enabled'] || !$cfg['draft_orders_enabled']) {
        throw new Exception('AI Draft Orders are disabled in System Settings.');
    }
    if (!$ctx['can_draft_order']) {
        throw new Exception('You do not have permission to confirm AI draft orders.');
    }
    if (session_status() !== PHP_SESSION_ACTIVE || empty($_SESSION['ai_pending_drafts'][$draftToken])) {
        throw new Exception('Draft confirmation expired or invalid. Please ask the assistant to prepare the draft again.');
    }

    $draft = $_SESSION['ai_pending_drafts'][$draftToken];
    if ((int)($draft['user_id'] ?? 0) !== (int)$ctx['user_id']) {
        throw new Exception('Draft ownership mismatch.');
    }
    if (time() - (int)($draft['created_at'] ?? 0) > 1800) {
        unset($_SESSION['ai_pending_drafts'][$draftToken]);
        throw new Exception('Draft preview expired (30 min limit). Please prepare it again.');
    }

    $orderNumber = generate_document_number(PREFIX_ORDER, 'orders', 'order_number');

    $createdOrderId = db_transaction(function () use ($draft, $orderNumber, $ctx) {
        $stmt = db()->prepare("
            INSERT INTO orders (
                order_number, order_date, delivery_date, customer_id, booker_id, area_id,
                pricing_mode, discount_mode, free_loose_pieces, subtotal_discount_percent, subtotal_discount_amount,
                total_cartons, total_units,
                gross_amount, discount_amount, net_amount, status, remarks,
                created_by, confirmed_at, created_at, updated_at
            ) VALUES (
                ?, ?, NULL, ?, ?, ?,
                ?, 'item_rate', 0, 0, 0,
                ?, ?,
                ?, 0, ?, 'draft', ?,
                ?, NULL, NOW(), NOW()
            )
        ");

        $stmt->execute([
            $orderNumber,
            $draft['order_date'],
            $draft['customer_id'],
            $draft['booker_id'],
            $draft['area_id'],
            $draft['pricing_mode'],
            $draft['total_cartons'],
            $draft['total_units'],
            $draft['gross_amount'],
            $draft['net_amount'],
            $draft['remarks'],
            $ctx['user_id'],
        ]);

        $orderId = (int)db()->lastInsertId();

        $stmtItem = db()->prepare("
            INSERT INTO order_items (
                order_id, product_id, unit_id, carton_qty, pack_qty, pcs_qty,
                quantity, rate, discount_percent, discount_amount, line_total, created_at
            ) VALUES (
                ?, ?, ?, ?, ?, ?,
                ?, ?, 0, 0, ?, NOW()
            )
        ");

        foreach ($draft['items'] as $item) {
            $stmtItem->execute([
                $orderId,
                $item['product_id'],
                $item['unit_id'],
                $item['carton_qty'],
                $item['pack_qty'],
                $item['pcs_qty'],
                $item['quantity'],
                $item['rate'],
                $item['line_total'],
            ]);
        }

        if (function_exists('log_audit')) {
            log_audit(
                'ai_confirm_draft_order',
                'orders',
                (string)$orderId,
                "Confirmed AI draft order {$orderNumber} for {$draft['shop_name']}, Net: Rs. " . number_format((float)$draft['net_amount'], 2)
            );
        }

        return $orderId;
    });

    // Consume token after successful creation to prevent duplicate submission
    unset($_SESSION['ai_pending_drafts'][$draftToken]);

    return [
        'order_id'     => $createdOrderId,
        'order_number' => $orderNumber,
        'shop_name'    => $draft['shop_name'],
        'net_amount'   => $draft['net_amount'],
        'view_url'     => APP_URL . '/modules/orders/view.php?id=' . $createdOrderId,
    ];
}

/**
 * Locate an existing CA certificate bundle when php.ini lacks curl.cainfo / openssl.cafile.
 */
function ai_find_ca_bundle(): ?string {
    $candidates = [
        (defined('BASE_PATH') ? BASE_PATH . '/config/cacert.pem' : ''),
        'C:/wamp64/apps/phpmyadmin5.2.3/vendor/composer/ca-bundle/res/cacert.pem',
        'C:/xampp/apache/bin/curl-ca-bundle.crt',
        '/etc/ssl/certs/ca-certificates.crt',
        '/etc/pki/tls/certs/ca-bundle.crt',
        '/etc/ssl/cert.pem',
    ];
    foreach ($candidates as $path) {
        if ($path !== '' && @is_file($path) && @is_readable($path)) {
            return $path;
        }
    }
    return null;
}

/**
 * Configure strict TLS verification for cURL, supporting WAMP/Windows setups without php.ini CA paths.
 */
function ai_apply_curl_ssl_options($ch, bool $preferBundleFile = false): void {
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

    $iniCa = trim((string)ini_get('curl.cainfo'));
    if ($iniCa === '') {
        $iniCa = trim((string)ini_get('openssl.cafile'));
    }
    if ($iniCa !== '' && @is_file($iniCa)) {
        return;
    }

    if (!$preferBundleFile && stripos(PHP_OS, 'WIN') === 0 && defined('CURLSSLOPT_NATIVE_CA')) {
        curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
        return;
    }

    $bundle = ai_find_ca_bundle();
    if ($bundle !== null) {
        curl_setopt($ch, CURLOPT_CAINFO, $bundle);
    } elseif (defined('CURLSSLOPT_NATIVE_CA')) {
        curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
    }
}

/**
 * Low-level HTTP call to Google Gemini generateContent REST API.
 */
function ai_call_gemini(string $apiKey, string $model, array $payload): array {
    if (!function_exists('curl_init')) {
        throw new Exception('PHP cURL extension is required for DMS Personalized AI.');
    }

    // Defensive sanitization: ensure every functionCall.args and functionResponse.response serializes as JSON object `{}`
    if (!empty($payload['contents']) && is_array($payload['contents'])) {
        foreach ($payload['contents'] as $ci => $cMsg) {
            if (!empty($cMsg['parts']) && is_array($cMsg['parts'])) {
                foreach ($cMsg['parts'] as $pi => $pPart) {
                    if (isset($pPart['functionCall']) && is_array($pPart['functionCall'])) {
                        $rawArgs = $pPart['functionCall']['args'] ?? [];
                        $payload['contents'][$ci]['parts'][$pi]['functionCall']['args'] = is_object($rawArgs) ? $rawArgs : (object)(is_array($rawArgs) ? $rawArgs : []);
                    }
                    if (isset($pPart['functionResponse']) && is_array($pPart['functionResponse'])) {
                        $rawResp = $pPart['functionResponse']['response'] ?? [];
                        $payload['contents'][$ci]['parts'][$pi]['functionResponse']['response'] = is_object($rawResp) ? $rawResp : (object)(is_array($rawResp) ? $rawResp : ['result' => $rawResp]);
                    }
                }
            }
        }
    }

    $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent?key=' . rawurlencode($apiKey);
    $jsonBody = json_encode($payload, JSON_UNESCAPED_UNICODE);

    $attempts = 0;
    $preferBundleOnRetry = false;
    while ($attempts < 2) {
        $attempts++;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS     => $jsonBody,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT        => 28,
        ]);
        ai_apply_curl_ssl_options($ch, $preferBundleOnRetry);

        $t0 = microtime(true);
        $raw = curl_exec($ch);
        $latencyMs = (int)round((microtime(true) - $t0) * 1000);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErrno = curl_errno($ch);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            $isCaError = ($curlErrno === 60 || stripos($curlErr, 'local issuer certificate') !== false);
            if ($isCaError && !$preferBundleOnRetry && $attempts === 1 && ai_find_ca_bundle() !== null) {
                $preferBundleOnRetry = true;
                continue;
            }
            throw new Exception('Network/SSL error calling AI service: ' . ($curlErr ?: 'Unknown cURL failure'));
        }

        $decoded = json_decode($raw, true);
        if (($httpCode === 429 || $httpCode === 503) && $attempts === 1) {
            usleep(900000);
            continue;
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            $apiMsg = $decoded['error']['message'] ?? "HTTP {$httpCode}";
            if ($httpCode === 429) {
                throw new Exception('AI service free-tier rate limit reached. Please wait a few seconds and try again.');
            }
            if ($httpCode === 400 || $httpCode === 401 || $httpCode === 403) {
                throw new Exception('AI API authentication/request failed: ' . $apiMsg);
            }
            throw new Exception("AI service error ({$httpCode}): {$apiMsg}");
        }

        if (!is_array($decoded)) {
            throw new Exception('Invalid JSON returned by AI service.');
        }

        $decoded['_latency_ms'] = $latencyMs;
        return $decoded;
    }

    throw new Exception('AI service request failed after retry.');
}

/**
 * Lightweight connectivity check used by System Settings -> Test Key.
 */
function ai_test_gemini_connection(?string $overrideKey = null, ?string $overrideModel = null): array {
    if (!function_exists('is_ai_assistant_feature_enabled') || !is_ai_assistant_feature_enabled()) {
        throw new Exception('DMS Personalized AI feature is disabled in system_features.');
    }
    $cfg = ai_get_config();
    $apiKey = $overrideKey !== null && trim($overrideKey) !== '' ? trim($overrideKey) : $cfg['api_key'];
    $model  = $overrideModel !== null && trim($overrideModel) !== '' ? trim($overrideModel) : $cfg['model'];

    if ($apiKey === '') {
        throw new Exception('Please paste your AI API key first.');
    }

    $res = ai_call_gemini($apiKey, $model, [
        'contents' => [
            ['role' => 'user', 'parts' => [['text' => 'Reply with strictly: OK']]],
        ],
        'generationConfig' => [
            'temperature'     => 0.0,
            'maxOutputTokens' => 16,
        ],
    ]);

    $reply = trim((string)($res['candidates'][0]['content']['parts'][0]['text'] ?? 'OK'));
    return [
        'model'      => $model,
        'latency_ms' => $res['_latency_ms'] ?? 0,
        'reply'      => $reply,
    ];
}

/**
 * Ensure persistent AI chat history tables exist (safe idempotent guard).
 */
function ai_ensure_history_tables(): void {
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;
    try {
        $pdo = db();
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `ai_chat_sessions` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `user_id` BIGINT UNSIGNED NOT NULL,
                `title` VARCHAR(160) NOT NULL DEFAULT 'New Chat',
                `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
                `deleted_at` DATETIME NULL DEFAULT NULL,
                `deleted_by` BIGINT UNSIGNED NULL DEFAULT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                INDEX `idx_acs_user_updated` (`user_id`, `updated_at`),
                INDEX `idx_acs_user_active` (`user_id`, `is_deleted`, `updated_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        $hasSoftDel = $pdo->query("SHOW COLUMNS FROM `ai_chat_sessions` LIKE 'is_deleted'")->fetch();
        if (!$hasSoftDel) {
            $pdo->exec("
                ALTER TABLE `ai_chat_sessions`
                ADD COLUMN `is_deleted` TINYINT(1) NOT NULL DEFAULT 0 AFTER `title`,
                ADD COLUMN `deleted_at` DATETIME NULL DEFAULT NULL AFTER `is_deleted`,
                ADD COLUMN `deleted_by` BIGINT UNSIGNED NULL DEFAULT NULL AFTER `deleted_at`,
                ADD INDEX `idx_acs_user_active` (`user_id`, `is_deleted`, `updated_at`)
            ");
        }
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `ai_chat_messages` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `session_id` BIGINT UNSIGNED NOT NULL,
                `role` ENUM('user', 'model') NOT NULL,
                `message_text` MEDIUMTEXT NOT NULL,
                `tools_json` TEXT NULL,
                `links_json` TEXT NULL,
                `pending_draft_json` MEDIUMTEXT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                INDEX `idx_acm_session_id` (`session_id`, `id`),
                CONSTRAINT `fk_acm_session` FOREIGN KEY (`session_id`) REFERENCES `ai_chat_sessions` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    } catch (Throwable $e) {
        // Ignore if table check hits restricted DDL privileges on live host
    }
}

function ai_list_chat_sessions(int $userId, int $limit = 25): array {
    ai_ensure_history_tables();
    $limit = max(1, min(50, $limit));
    return db_fetch_all("
        SELECT s.id, s.title, s.created_at, s.updated_at,
               (SELECT COUNT(*) FROM ai_chat_messages m WHERE m.session_id = s.id) AS message_count
        FROM ai_chat_sessions s
        WHERE s.user_id = ? AND s.is_deleted = 0
        ORDER BY s.updated_at DESC, s.id DESC
        LIMIT {$limit}
    ", [$userId]);
}

function ai_load_chat_session(int $sessionId, int $userId, ?array $ctx = null): ?array {
    ai_ensure_history_tables();
    if ($ctx === null) {
        $ctx = ai_get_user_context();
    }
    $session = db_fetch_one("
        SELECT id, user_id, title, created_at, updated_at
        FROM ai_chat_sessions
        WHERE id = ? AND user_id = ? AND is_deleted = 0
    ", [$sessionId, $userId]);
    if (!$session) {
        return null;
    }

    $rows = db_fetch_all("
        SELECT id, role, message_text, tools_json, links_json, pending_draft_json, created_at
        FROM ai_chat_messages
        WHERE session_id = ?
        ORDER BY id ASC
        LIMIT 100
    ", [$sessionId]);

    $messages = [];
    foreach ($rows as $r) {
        $pending = !empty($r['pending_draft_json']) ? json_decode((string)$r['pending_draft_json'], true) : null;
        $pendingDraftsArr  = [];
        $pendingActionsArr = [];

        $normalizeDraft = static function (array $d): array {
            $tokenActive = (!empty($d['draft_token']) && session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['ai_pending_drafts'][$d['draft_token']]));
            $d['is_expired'] = !$tokenActive;
            return $d;
        };
        $normalizeAction = static function (array $a): array {
            $tokenActive = (!empty($a['action_token']) && session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['ai_pending_actions'][$a['action_token']]));
            $a['is_expired'] = !$tokenActive;
            return $a;
        };

        if (is_array($pending) && !empty($pending['multi'])) {
            foreach ((array)($pending['drafts'] ?? []) as $d) {
                if (is_array($d) && !empty($d['draft_token'])) {
                    $pendingDraftsArr[] = $normalizeDraft($d);
                }
            }
            foreach ((array)($pending['actions'] ?? []) as $a) {
                if (is_array($a) && !empty($a['action_token'])) {
                    $pendingActionsArr[] = $normalizeAction($a);
                }
            }
        } elseif (is_array($pending) && !empty($pending['action_token'])) {
            $pendingActionsArr[] = $normalizeAction($pending);
        } elseif (is_array($pending) && !empty($pending['draft_token'])) {
            $pendingDraftsArr[] = $normalizeDraft($pending);
        }

        $decodedLinks = ai_decode_stored_links($r['links_json'] ?? null);
        $msgPills     = $decodedLinks['pills'];
        $msgInline    = $decodedLinks['inline'];
        if ($r['role'] === 'model' && empty($msgInline) && !empty($ctx['can_erp'])) {
            $msgInline = ai_resolve_reply_inline_links((string)$r['message_text'], $msgPills, [], $ctx);
        }

        $messages[] = [
            'id'              => (int)$r['id'],
            'role'            => $r['role'],
            'text'            => $r['message_text'],
            'tools_used'      => !empty($r['tools_json']) ? (json_decode((string)$r['tools_json'], true) ?: []) : [],
            'links'           => $msgPills,
            'inline_links'    => $msgInline,
            'pending_draft'   => $pendingDraftsArr[0] ?? null,
            'pending_action'  => $pendingActionsArr[0] ?? null,
            'pending_drafts'  => $pendingDraftsArr,
            'pending_actions' => $pendingActionsArr,
            'created_at'      => $r['created_at'],
        ];
    }

    return [
        'id'       => (int)$session['id'],
        'title'    => $session['title'],
        'messages' => $messages,
    ];
}

function ai_delete_chat_session(int $sessionId, int $userId): bool {
    ai_ensure_history_tables();
    // Soft-delete only so UI hides the chat while preserving full conversation history in DB for audit records
    $stmt = db()->prepare("
        UPDATE ai_chat_sessions
        SET is_deleted = 1, deleted_at = NOW(), deleted_by = ?
        WHERE id = ? AND user_id = ? AND is_deleted = 0
    ");
    $stmt->execute([$userId, $sessionId, $userId]);
    return $stmt->rowCount() > 0;
}

/**
 * Orchestrate a full multi-turn Gemini chat + tool-calling roundtrip and persist chat history.
 */
function ai_handle_chat_turn(string $userMessage, array $history, array $ctx, int $sessionId = 0): array {
    if (!function_exists('is_ai_assistant_feature_enabled') || !is_ai_assistant_feature_enabled()) {
        throw new Exception('DMS Personalized AI feature is disabled in system_features.');
    }
    $cfg = ai_get_config();
    if (!$cfg['enabled']) {
        throw new Exception('AI Assistant is currently disabled in System Settings.');
    }
    if (!$ctx['can_use']) {
        throw new Exception('You do not have permission to use the AI Assistant.');
    }
    if ($cfg['api_key'] === '') {
        throw new Exception('DMS Personalized AI API Key is not configured yet. Ask Administrator to set it in System Settings -> DMS Personalized AI.');
    }

    $userMessage = trim($userMessage);
    if ($userMessage === '') {
        throw new Exception('Please enter or speak a question.');
    }

    ai_ensure_history_tables();

    // Load authoritative conversation history from DB if resuming an existing session
    $sessionTitle = '';
    if ($sessionId > 0) {
        $existingSession = db_fetch_one("SELECT id, title FROM ai_chat_sessions WHERE id = ? AND user_id = ? AND is_deleted = 0", [$sessionId, $ctx['user_id']]);
        if ($existingSession) {
            $sessionTitle = (string)$existingSession['title'];
            if (empty($history)) {
                $dbMsgs = db_fetch_all("SELECT role, message_text FROM ai_chat_messages WHERE session_id = ? ORDER BY id DESC LIMIT 8", [$sessionId]);
                foreach (array_reverse($dbMsgs) as $dm) {
                    $history[] = ['role' => $dm['role'], 'text' => $dm['message_text']];
                }
            }
        } else {
            $sessionId = 0;
        }
    }

    $allowedTools = ai_get_allowed_tools($ctx);
    $today = date('Y-m-d');
    $scopeNote = 'Full ERP permission-scoped access';
    if ($ctx['scoped_booker_id'] < 0) {
        $scopeNote = "Order Booker scoped user WITHOUT linked Order Booker (0 customers visible)";
    } elseif ($ctx['scoped_booker_id'] > 0) {
        $scopeNote = "Order Booker scoped strictly to Booker ID {$ctx['scoped_booker_id']} ({$ctx['booker_name']})";
    } elseif ($ctx['scoped_salesman_id'] > 0) {
        $scopeNote = "Salesman scoped strictly to Salesman ID {$ctx['scoped_salesman_id']} ({$ctx['salesman_name']})";
    }

    $readOn  = function_exists('is_ai_read_feature_enabled') && is_ai_read_feature_enabled();
    $writeOn = function_exists('is_ai_write_feature_enabled') && is_ai_write_feature_enabled();
    if ($readOn && $writeOn) {
        $packageNote = "Active Feature Package: FULL AI (Read-Only Q&A + Confirmed Safe Write Actions enabled).";
    } elseif ($readOn) {
        $packageNote = "Active Feature Package: READ-ONLY MODE ONLY (Safe Write Actions & Draft Orders are DISABLED for this client). Only answer read/diagnostic questions; if asked to create, edit, confirm, pay, settle, or post records, politely inform the user that Safe Write Actions are not enabled for this system.";
    } else {
        $packageNote = "Active Feature Package: SAFE WRITE ACTIONS ONLY (Read-Only Reporting & Analytics Q&A are DISABLED for this client). Prepare confirmation preview cards using the available `prepare_*` tools; if asked for general reports, P&L, summaries, or read-only lookups without an action, politely inform the user that Read-Only Q&A Reporting is not enabled for this system.";
    }

    $systemPrompt = implode("\n", [
        "You are DMS Personalized AI, the intelligent assistant for Muzzam Enterprises Distribution Management System.",
        "Today's date is {$today}. Currency is Pakistani Rupees (Rs.).",
        "Current user: {$ctx['full_name']} (Roles: " . implode(', ', $ctx['roles']) . "; Scope: {$scopeNote}).",
        $packageNote,
        "DMS Domain & Roman-Urdu Vocabulary:",
        "- khata / udhaar / hisaab = customer ledger & balance (lookup_customer_ledger), or partners balance (lookup_partners_and_accounts), or supplier/vendor payable (lookup_supplier_ledger).",
        "- partners / hissedar / malik / galla / cash / bank / kharcha = lookup_partners_and_accounts.",
        "- company / vendor / supplier / purchase = lookup_supplier_ledger.",
        "- order / bill / invoice / wapsi / return / ORD- / INV- / RET- = lookup_orders_and_invoices.",
        "- pending stock return / wapsi ka stock wapis nahi aya / ghalti / mismatch / unbalanced JV / negative stock / audit = audit_data_discrepancies (ALWAYS call this for any mistake, pending check-in, discrepancy, or troubleshooting question!).",
        "- booker / order booker performance / market credit = get_booker_performance (and lookup_customer_ledger with empty query for exact aging-matched Total Market Credit).",
        "- CRITICAL Credit Distinction: NEVER report `period_credit_billed` (credit billed within a date window before direct recoveries) as current Total Market Credit / Udhaar. Always quote `aging_report_total_market_credit` or `market_credit_summary.total_market_credit_aging_match` (`customers.current_balance >= 1`) so totals match the Parties Credit & Aging Report.",
        "- delivery / route / recovery / settlement = get_delivery_and_recovery_status.",
        "Rules:",
        "1. NEVER invent numbers, balances, invoices, or product rates. Always call the provided tools to read live database figures.",
        "2. When asked about mistakes, missing stock returns, balance mismatches, or system issues, call `audit_data_discrepancies` and explain BOTH what records have the issue AND the exact step-by-step DMS solution.",
        "3. Users may write informal Roman Urdu, voice-recognition typos, or misspelled names (e.g. 'imraan bat', 'akrm swet', 'retrun'). Still call the relevant tool — our backend automatically fuzzy-corrects spellings! If matched_via is 'fuzzy_correction', gently clarify the corrected system name in your reply.",
        "4. Reply concisely in the user's language (English, Roman Urdu, or Urdu). Format currency cleanly like Rs. 12,450.",
        "5. For write requests (booking draft orders, confirming/cancelling orders, load sheet create/issue/cancel, recording expenses, customer/field recoveries, settling/reopening/cancelling invoices, sales returns, approving field handovers/recoveries, purchase orders (PO), goods receiving (GRN), supplier payments, manual journal vouchers (JV), partner transactions, warehouse stock adjustments, registering new customers/suppliers, updating product prices, or 1-click Audit-to-Fix balance resync), ALWAYS call the matching `prepare_*` tool—this ONLY generates a preview card. NEVER claim an entry is saved or updated until the user clicks Confirm on the card.",
        "6. Do NOT write or guess raw URLs in your text; exact clickable navigation links to the relevant DMS pages are automatically displayed below your reply.",
        "7. Never mention third-party model vendor names (such as Google or Gemini); you are DMS Personalized AI.",
        "8. If the user's question requires a tool you don't have, politely explain it is restricted for their role.",
        "9. NEVER modify or prepare changes for System Settings, User Accounts, Roles & Permissions, Database Backups, or System Features switches — system configuration is strictly restricted to manual Admin pages.",
        "10. Multi-Action Requests in One Message: If the user specifies multiple separate operations in a single message (e.g., settling a bill AND recording an expense AND booking a recovery/draft order), call ALL matching `prepare_*` tools in parallel or sequence in this turn so stacked Preview Cards appear for EVERY requested item (unless clarification is needed for one).",
    ]);

    // Build Gemini contents from sanitized short history (max last 8 turns)
    $contents = [];
    foreach (array_slice($history, -8) as $h) {
        $r = ($h['role'] ?? '') === 'model' ? 'model' : 'user';
        $t = trim((string)($h['text'] ?? ''));
        if ($t !== '') {
            $contents[] = ['role' => $r, 'parts' => [['text' => mb_substr($t, 0, 1500)]]];
        }
    }
    $contents[] = ['role' => 'user', 'parts' => [['text' => mb_substr($userMessage, 0, 2000)]]];

    $basePayload = [
        'systemInstruction' => ['parts' => [['text' => $systemPrompt]]],
        'generationConfig'  => [
            'temperature'     => 0.2,
            'maxOutputTokens' => 1536,
        ],
    ];
    if (!empty($allowedTools)) {
        $basePayload['tools'] = [['functionDeclarations' => array_values($allowedTools)]];
    }

    $toolsUsed = [];
    $pendingDraft = null;
    $pendingAction = null;
    $pendingDrafts = [];
    $pendingActions = [];
    $collectedLinks = [];
    $inlineLinks = [];
    $finalReply = '';

    for ($round = 0; $round < 5; $round++) {
        $payload = $basePayload;
        $payload['contents'] = $contents;

        $response = ai_call_gemini($cfg['api_key'], $cfg['model'], $payload);
        $candidate = $response['candidates'][0] ?? null;
        if (!$candidate || empty($candidate['content']['parts'])) {
            $finishReason = $candidate['finishReason'] ?? 'UNKNOWN';
            throw new Exception("AI service returned no response ({$finishReason}).");
        }

        $modelContent = $candidate['content'];
        // Ensure empty functionCall.args serializes as JSON object `{}` instead of array `[]` for Gemini Protobuf
        $sanitizedModelParts = [];
        foreach ($modelContent['parts'] as $part) {
            if (isset($part['functionCall']) && is_array($part['functionCall'])) {
                $fcCopy = $part['functionCall'];
                $fcCopy['args'] = (object)(is_array($fcCopy['args'] ?? null) ? $fcCopy['args'] : []);
                $part['functionCall'] = $fcCopy;
            }
            $sanitizedModelParts[] = $part;
        }
        $contents[] = [
            'role'  => 'model',
            'parts' => $sanitizedModelParts,
        ];

        $functionCalls = [];
        $textParts = [];
        foreach ($modelContent['parts'] as $part) {
            if (!empty($part['functionCall']['name'])) {
                $functionCalls[] = $part['functionCall'];
            } elseif (isset($part['text'])) {
                $textParts[] = $part['text'];
            }
        }

        if (empty($functionCalls)) {
            $finalReply = trim(implode("\n", $textParts));
            break;
        }

        // Execute requested tools and feed results back to Gemini
        $fnResponseParts = [];
        foreach ($functionCalls as $fc) {
            $fnName = (string)$fc['name'];
            $fnArgs = is_array($fc['args'] ?? null) ? $fc['args'] : [];
            $toolsUsed[] = $fnName;

            $toolResult = ai_execute_tool($fnName, $fnArgs, $ctx, $pendingDraft, $collectedLinks, $pendingAction, $pendingActions, $pendingDrafts, $inlineLinks);
            $fnResponseParts[] = [
                'functionResponse' => [
                    'name'     => $fnName,
                    'response' => (object)['result' => $toolResult],
                ],
            ];
        }

        $contents[] = [
            'role'  => 'user',
            'parts' => $fnResponseParts,
        ];
    }

    if ($finalReply === '') {
        $finalReply = 'Done. Please review the details above.';
    }

    $uniqueTools = array_values(array_unique($toolsUsed));
    $resolvedInlineLinks = ai_resolve_reply_inline_links($finalReply, $collectedLinks, $inlineLinks, $ctx);
    $linksToPersist = (!empty($collectedLinks) || !empty($resolvedInlineLinks))
        ? json_encode(['pills' => $collectedLinks, 'inline' => $resolvedInlineLinks], JSON_UNESCAPED_UNICODE)
        : null;

    // Persist chat session + messages for current user
    try {
        if ($sessionId <= 0) {
            $cleanTitle = preg_replace('/\s+/', ' ', $userMessage);
            $sessionTitle = mb_substr($cleanTitle, 0, 70) . (mb_strlen($cleanTitle) > 70 ? '...' : '');
            $stmtSess = db()->prepare("INSERT INTO ai_chat_sessions (user_id, title, created_at, updated_at) VALUES (?, ?, NOW(), NOW())");
            $stmtSess->execute([$ctx['user_id'], $sessionTitle ?: 'New Chat']);
            $sessionId = (int)db()->lastInsertId();
        } else {
            db()->prepare("UPDATE ai_chat_sessions SET updated_at = NOW() WHERE id = ?")->execute([$sessionId]);
        }

        $stmtMsg = db()->prepare("
            INSERT INTO ai_chat_messages (session_id, role, message_text, tools_json, links_json, pending_draft_json, created_at)
            VALUES (?, ?, ?, ?, ?, ?, NOW())
        ");
        $stmtMsg->execute([$sessionId, 'user', $userMessage, null, null, null]);
        if (count($pendingActions) > 1 || count($pendingDrafts) > 1 || (!empty($pendingActions) && !empty($pendingDrafts))) {
            $pendingPersist = [
                'multi'   => true,
                'actions' => $pendingActions,
                'drafts'  => $pendingDrafts,
            ];
        } else {
            $pendingPersist = $pendingAction ?: $pendingDraft;
        }
        $stmtMsg->execute([
            $sessionId,
            'model',
            $finalReply,
            !empty($uniqueTools) ? json_encode($uniqueTools, JSON_UNESCAPED_UNICODE) : null,
            $linksToPersist,
            $pendingPersist ? json_encode($pendingPersist, JSON_UNESCAPED_UNICODE) : null,
        ]);
    } catch (Throwable $e) {
        // Non-fatal: still return live reply if chat history insert fails
    }

    if (function_exists('log_audit')) {
        log_audit(
            'ai_query',
            'ai_assistant',
            $sessionId > 0 ? (string)$sessionId : null,
            'AI query: "' . mb_substr($userMessage, 0, 120) . '" | Tools: ' . (!empty($uniqueTools) ? implode(',', $uniqueTools) : 'none')
        );
    }

    return [
        'session_id'      => $sessionId,
        'session_title'   => $sessionTitle,
        'reply'           => $finalReply,
        'tools_used'      => $uniqueTools,
        'links'           => $collectedLinks,
        'inline_links'    => $resolvedInlineLinks,
        'pending_draft'   => $pendingDraft,
        'pending_action'  => $pendingAction,
        'pending_drafts'  => $pendingDrafts,
        'pending_actions' => $pendingActions,
        'quick_prompts'   => ai_get_quick_prompts($ctx),
    ];
}

/**
 * Transcribe browser-recorded voice audio into clean text (fallback when Web Speech API is blocked/unavailable).
 */
function ai_transcribe_audio(string $audioBase64, string $mimeType, string $lang, array $ctx): string {
    if (!function_exists('is_ai_assistant_feature_enabled') || !is_ai_assistant_feature_enabled()) {
        throw new Exception('DMS Personalized AI feature is disabled in system_features.');
    }
    $cfg = ai_get_config();
    if (!$cfg['enabled']) {
        throw new Exception('AI Assistant is currently disabled in System Settings.');
    }
    if (!$ctx['can_use']) {
        throw new Exception('You do not have permission to use the AI Assistant.');
    }
    if ($cfg['api_key'] === '') {
        throw new Exception('DMS Personalized AI API Key is not configured yet. Ask Administrator to set it in System Settings -> DMS Personalized AI.');
    }

    $b64 = preg_replace('#^data:[^;]+;base64,#i', '', trim($audioBase64));
    $b64 = preg_replace('/\s+/', '', (string)$b64);
    if ($b64 === '') {
        throw new Exception('Recorded audio was empty. Please try speaking again.');
    }

    $decoded = base64_decode($b64, true);
    if ($decoded === false || strlen($decoded) < 250) {
        throw new Exception('Audio clip was too short or invalid. Please hold and speak clearly.');
    }
    if (strlen($decoded) > 5 * 1024 * 1024) {
        throw new Exception('Audio clip is too long (max 5 MB). Please keep voice questions concise.');
    }

    $cleanMime = strtolower(trim(explode(';', $mimeType)[0] ?? ''));
    $allowedMimes = ['audio/webm', 'audio/ogg', 'audio/mp4', 'audio/mpeg', 'audio/mp3', 'audio/wav', 'audio/aac', 'audio/flac', 'audio/x-m4a'];
    if ($cleanMime === 'audio/x-m4a') {
        $cleanMime = 'audio/mp4';
    }
    if (!in_array($cleanMime, $allowedMimes, true)) {
        $cleanMime = 'audio/webm';
    }

    $langInstruction = ($lang === 'ur-PK')
        ? 'The speaker is speaking Urdu (possibly with English business/distribution terms). Transcribe accurately in Urdu script (keeping product/brand numbers and English words clean).'
        : 'The speaker is speaking English, Roman Urdu, or Urdu in a Pakistani FMCG Distribution Management System context (orders, udhaar, balance, bookers, salesmen, stock, bills, settlements, returns). Transcribe accurately in clean English or Roman Urdu (or Urdu if spoken fully in Urdu).';

    $payload = [
        'contents' => [[
            'role'  => 'user',
            'parts' => [
                [
                    'inlineData' => [
                        'mimeType' => $cleanMime,
                        'data'     => $b64,
                    ],
                ],
                [
                    'text' => $langInstruction . ' Return ONLY the exact spoken transcript text with no quotes, markdown, or extra commentary. If the audio contains only silence or noise with no speech, return an empty string.',
                ],
            ],
        ]],
        'generationConfig' => [
            'temperature'     => 0.0,
            'maxOutputTokens' => 256,
        ],
    ];

    $response = ai_call_gemini($cfg['api_key'], $cfg['model'], $payload);
    $parts = $response['candidates'][0]['content']['parts'] ?? [];
    $textParts = [];
    foreach ($parts as $p) {
        if (isset($p['text'])) {
            $textParts[] = $p['text'];
        }
    }
    $transcript = trim(implode(' ', $textParts));
    $transcript = trim($transcript, " \t\n\r\0\x0B\"'");

    if ($transcript === '') {
        throw new Exception('No speech detected in the recording. Please speak clearly and try again.');
    }

    return $transcript;
}
