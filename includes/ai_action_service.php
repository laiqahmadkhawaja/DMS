<?php
/**
 * DMS - Distribution Management System
 * AI Confirmed Write-Action Engine (Phase 1: Orders, Expenses, Customer/Field Recoveries)
 *
 * All write tools strictly follow a 2-step pattern:
 *   1. `prepare_*` validates inputs, checks RBAC double-lock, and returns an interactive Preview Card
 *      backed by a single-use server session token (`$_SESSION['ai_pending_actions'][$token]`).
 *   2. `ai_execute_confirmed_action()` runs ONLY after explicit user click on "Confirm & Execute",
 *      inside `db_transaction()`, reusing native DMS accounting/order helpers and recording `audit_logs`.
 */

if (!defined('DMS_RUNNING')) {
    exit('Direct access not permitted.');
}

require_once INCLUDES_PATH . '/accounting_functions.php';
require_once INCLUDES_PATH . '/partner_functions.php';
require_once INCLUDES_PATH . '/inventory_functions.php';
require_once INCLUDES_PATH . '/mobile_app_helpers.php';
require_once BASE_PATH . '/modules/expenses/_expense_helpers.php';

/**
 * Check whether AI write actions are globally enabled via System Features (`ai_write_actions`) & Settings.
 */
function ai_write_actions_enabled(bool $forceFresh = false): bool {
    if (!function_exists('is_ai_write_feature_enabled') || !is_ai_write_feature_enabled($forceFresh)) {
        return false;
    }
    return get_setting('ai_enabled', '1') === '1'
        && get_setting('ai_write_actions_enabled', '1') === '1';
}

/**
 * Double-lock permission check: user must hold BOTH AI write permission AND native DMS permission.
 */
function ai_can_perform_action(string $actionType, array $ctx, string $subAction = ''): bool {
    if (!ai_write_actions_enabled()) {
        return false;
    }
    $isAdmin = !empty($ctx['is_admin']);
    if ($isAdmin) {
        return true;
    }

    switch ($actionType) {
        case 'order_status':
            if (!has_permission('ai_assistant_write_sales')) {
                return false;
            }
            if ($subAction === 'confirmed') {
                return has_permission('orders_confirm');
            }
            if ($subAction === 'cancelled') {
                return has_permission('orders_cancel');
            }
            return has_any_permission(['orders_confirm', 'orders_cancel']);

        case 'expense_entry':
            return has_permission('ai_assistant_write_finance') && has_permission('expenses_manage');

        case 'customer_receipt':
            if (!has_permission('ai_assistant_write_finance')) {
                return false;
            }
            return has_any_permission(['payments_manage', 'mobile_recovery_collect']);

        case 'invoice_settle':
            return (has_permission('ai_assistant_write_finance') || has_permission('ai_assistant_write_sales'))
                && has_any_permission(['invoices_direct_recovery', 'payments_manage']);

        case 'invoice_reopen':
            return has_permission('ai_assistant_write_sales') && has_permission('invoices_reopen');

        case 'field_approval':
            return (has_permission('ai_assistant_write_finance') || has_permission('ai_assistant_write_sales'))
                && can_review_field_approvals();

        case 'manual_jv':
            return has_permission('ai_assistant_write_finance') && has_permission('journal_entries');

        case 'supplier_payment':
            return has_permission('ai_assistant_write_finance') && has_permission('payments_manage');

        case 'partner_txn':
            return has_permission('ai_assistant_write_finance') && has_permission('partners_manage');

        case 'stock_adjustment':
            return (has_permission('ai_assistant_write_sales') || has_permission('ai_assistant_write_finance'))
                && has_permission('inventory_adjust');

        case 'customer_create':
            return has_permission('ai_assistant_write_sales') && has_permission('customers_create');

        case 'product_price_update':
            return (has_permission('ai_assistant_write_sales') || has_permission('ai_assistant_write_finance'))
                && has_any_permission(['products_bulk_prices', 'products_edit']);

        case 'audit_fix':
            return (has_permission('ai_assistant_write_finance') || has_permission('ai_assistant_write_sales'))
                && has_any_permission(['settings_manage', 'accounts_view', 'journal_entries']);

        case 'purchase_order':
            return (has_permission('ai_assistant_write_sales') || has_permission('ai_assistant_write_finance'))
                && has_permission('purchases_create');

        case 'goods_receipt':
            return (has_permission('ai_assistant_write_sales') || has_permission('ai_assistant_write_finance'))
                && has_permission('purchases_receive');

        case 'load_sheet':
            if (!has_permission('ai_assistant_write_sales')) {
                return false;
            }
            if ($subAction === 'cancel') return has_permission('loading_cancel');
            if ($subAction === 'issue_existing') return has_permission('loading_issue');
            if ($subAction === 'create_issue') return has_permission('loading_create') && has_permission('loading_issue');
            if ($subAction === 'create_draft') return has_permission('loading_create');
            return has_any_permission(['loading_create', 'loading_issue', 'loading_cancel']);

        case 'invoice_cancel':
            return has_permission('ai_assistant_write_sales') && has_permission('invoices_cancel');

        case 'sales_return':
            return has_permission('ai_assistant_write_sales') && has_permission('returns_create');

        case 'supplier_create':
            return (has_permission('ai_assistant_write_finance') || has_permission('ai_assistant_write_sales'))
                && has_permission('suppliers_create');

        default:
            return false;
    }
}

/**
 * Return Gemini functionDeclarations for authorized Phase 1 write tools.
 */
function ai_get_write_tool_declarations(array $ctx): array {
    if (!ai_write_actions_enabled()) {
        return [];
    }

    $tools = [];

    if (ai_can_perform_action('order_status', $ctx)) {
        $tools['prepare_order_status_change'] = [
            'name'        => 'prepare_order_status_change',
            'description' => 'Prepare a confirmation preview to Confirm a draft order or Cancel an eligible order (NOT loaded/delivered). Does NOT write to database until the user clicks Confirm.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'order_query'   => ['type' => 'STRING', 'description' => 'Order number (e.g. ORD-2026-00266 or 266) or shop name for the order.'],
                    'target_status' => ['type' => 'STRING', 'description' => 'Must be either confirmed or cancelled.'],
                    'reason'        => ['type' => 'STRING', 'description' => 'Optional cancellation or confirmation note.'],
                ],
                'required' => ['order_query', 'target_status'],
            ],
        ];
    }

    if (ai_can_perform_action('expense_entry', $ctx)) {
        $tools['prepare_expense_entry'] = [
            'name'        => 'prepare_expense_entry',
            'description' => 'Prepare a confirmation preview to record a daily operating expense (petrol, tea, rent, electricity, maintenance, etc.) and post to accounts. Does NOT save until the user clicks Confirm.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'category_query'        => ['type' => 'STRING', 'description' => 'Expense category or description keyword (e.g. petrol, fuel, tea, rent, utility, miscellaneous).'],
                    'amount'                => ['type' => 'NUMBER', 'description' => 'Expense amount in Rs. (must be > 0).'],
                    'description'           => ['type' => 'STRING', 'description' => 'Optional detailed note for the expense voucher.'],
                    'payment_mode'          => ['type' => 'STRING', 'description' => 'Optional: cash, bank, or wallet (defaults to cash).'],
                    'account_query'         => ['type' => 'STRING', 'description' => 'Optional specific cash drawer or bank account name.'],
                    'expense_date'          => ['type' => 'STRING', 'description' => 'Optional date YYYY-MM-DD (defaults to today).'],
                    'payee_name'            => ['type' => 'STRING', 'description' => 'Optional payee / vendor / staff name.'],
                    'paid_by_partner_query' => ['type' => 'STRING', 'description' => 'Optional partner name if paid from a partner personal pocket instead of company cash.'],
                ],
                'required' => ['category_query', 'amount'],
            ],
        ];
    }

    if (ai_can_perform_action('customer_receipt', $ctx)) {
        $tools['prepare_customer_receipt'] = [
            'name'        => 'prepare_customer_receipt',
            'description' => 'Prepare a confirmation preview to record a customer payment / udhaar recovery (cash, bank, or cheque, with optional discount). Records direct receipt for authorized office/accountant roles or pending field recovery for field staff. Does NOT save until Confirm click.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'customer_query'  => ['type' => 'STRING', 'description' => 'Shop/customer name, code, or phone.'],
                    'amount'          => ['type' => 'NUMBER', 'description' => 'Cash/bank amount received in Rs.'],
                    'discount_amount' => ['type' => 'NUMBER', 'description' => 'Optional discount allowed in Rs. (default 0).'],
                    'payment_mode'    => ['type' => 'STRING', 'description' => 'Optional: cash, bank_transfer, cheque, or online (defaults to cash).'],
                    'account_query'   => ['type' => 'STRING', 'description' => 'Optional deposit cash/bank account name.'],
                    'receipt_date'    => ['type' => 'STRING', 'description' => 'Optional date YYYY-MM-DD (defaults to today).'],
                    'salesman_query'  => ['type' => 'STRING', 'description' => 'Optional salesman/collector name.'],
                    'remarks'         => ['type' => 'STRING', 'description' => 'Optional receipt note or reference.'],
                ],
                'required' => ['customer_query', 'amount'],
            ],
        ];
    }

    if (ai_can_perform_action('invoice_settle', $ctx)) {
        $tools['prepare_direct_invoice_settle'] = [
            'name'        => 'prepare_direct_invoice_settle',
            'description' => 'Prepare a confirmation preview to settle an unpaid or partially settled sales invoice (cash received, return amount, and/or discount allowed). Does NOT save until Confirm click.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'invoice_query'   => ['type' => 'STRING', 'description' => 'Invoice number (e.g. INV-2026-00209 or 209) or shop name.'],
                    'cash_received'   => ['type' => 'NUMBER', 'description' => 'Cash/bank amount received on this bill in Rs. (default 0).'],
                    'discount_amount' => ['type' => 'NUMBER', 'description' => 'Optional discount allowed in Rs. (default 0).'],
                    'return_amount'   => ['type' => 'NUMBER', 'description' => 'Optional return deduction in Rs. (default 0).'],
                    'payment_mode'    => ['type' => 'STRING', 'description' => 'Optional: cash, bank_transfer, online, or cheque (defaults to cash).'],
                    'account_query'   => ['type' => 'STRING', 'description' => 'Optional deposit cash/bank account name.'],
                    'settle_date'     => ['type' => 'STRING', 'description' => 'Optional date YYYY-MM-DD (defaults to today).'],
                    'remarks'         => ['type' => 'STRING', 'description' => 'Optional settlement note.'],
                ],
                'required' => ['invoice_query'],
            ],
        ];
    }

    if (ai_can_perform_action('invoice_reopen', $ctx)) {
        $tools['prepare_reopen_invoice'] = [
            'name'        => 'prepare_reopen_invoice',
            'description' => 'Prepare a confirmation preview to safely reopen a direct-settled credit invoice (without cash receipts, route settlement, active credit sheet, or returns) back to finalized status for editing.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'invoice_query' => ['type' => 'STRING', 'description' => 'Invoice number (e.g. INV-2026-00209 or 209) or shop name.'],
                    'reason'        => ['type' => 'STRING', 'description' => 'Reason for reopening the invoice.'],
                ],
                'required' => ['invoice_query'],
            ],
        ];
    }

    if (ai_can_perform_action('field_approval', $ctx)) {
        $tools['prepare_field_approval'] = [
            'name'        => 'prepare_field_approval',
            'description' => 'Prepare a confirmation preview for Head Office to approve or reject a pending Field Recovery (FREC-...) or submitted Salesman Cash Handover (RUN-...). Does NOT apply changes until Confirm click.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'record_type'   => ['type' => 'STRING', 'description' => 'Must be either recovery or handover.'],
                    'query'         => ['type' => 'STRING', 'description' => 'FREC/RUN number, shop name, or salesman name.'],
                    'decision'      => ['type' => 'STRING', 'description' => 'Must be either approve or reject.'],
                    'account_query' => ['type' => 'STRING', 'description' => 'Optional deposit cash/bank account name when approving.'],
                    'cash_received' => ['type' => 'NUMBER', 'description' => 'Optional physical cash received for handover approval (defaults to declared cash).'],
                    'notes'         => ['type' => 'STRING', 'description' => 'Optional review note or rejection reason.'],
                ],
                'required' => ['record_type', 'query', 'decision'],
            ],
        ];
    }

    if (ai_can_perform_action('manual_jv', $ctx)) {
        $tools['prepare_manual_jv'] = [
            'name'        => 'prepare_manual_jv',
            'description' => 'Prepare a balanced double-entry Manual Journal Voucher (JV) confirmation preview (capital injection, bank charges, account transfers, or party/ledger adjustments). Must balance total debit = total credit. Does NOT post until Confirm click.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'narration'  => ['type' => 'STRING', 'description' => 'Voucher memo / narration explaining the journal entry.'],
                    'entry_date' => ['type' => 'STRING', 'description' => 'Optional voucher date YYYY-MM-DD (defaults to today).'],
                    'lines'      => [
                        'type'        => 'ARRAY',
                        'description' => 'At least 2 balanced debit/credit account lines.',
                        'items'       => [
                            'type'       => 'OBJECT',
                            'properties' => [
                                'account_query' => ['type' => 'STRING', 'description' => 'Account code (e.g. 1003, 1010, 3010) or account name (e.g. Cash, HBL, Capital, Bank Charges).'],
                                'debit'         => ['type' => 'NUMBER', 'description' => 'Debit amount in Rs. (0 if credit line).'],
                                'credit'        => ['type' => 'NUMBER', 'description' => 'Credit amount in Rs. (0 if debit line).'],
                                'description'   => ['type' => 'STRING', 'description' => 'Optional line description.'],
                                'party_type'    => ['type' => 'STRING', 'description' => 'Optional sub-ledger party type: customer, supplier, partner, or salesman.'],
                                'party_query'   => ['type' => 'STRING', 'description' => 'Optional party name/shop/code if party_type is set.'],
                            ],
                            'required' => ['account_query'],
                        ],
                    ],
                ],
                'required' => ['narration', 'lines'],
            ],
        ];
    }

    if (ai_can_perform_action('supplier_payment', $ctx)) {
        $tools['prepare_supplier_payment'] = [
            'name'        => 'prepare_supplier_payment',
            'description' => 'Prepare a confirmation preview to record a Supplier / Vendor Payment voucher and post to Accounts Payable + Cash/Bank. Does NOT save until Confirm click.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'supplier_query' => ['type' => 'STRING', 'description' => 'Supplier name, company name, or supplier code.'],
                    'amount'         => ['type' => 'NUMBER', 'description' => 'Payment amount in Rs. (must be > 0).'],
                    'payment_mode'   => ['type' => 'STRING', 'description' => 'Optional: cash, bank_transfer, online, or cheque (defaults to cash or matches account).'],
                    'account_query'  => ['type' => 'STRING', 'description' => 'Optional cash or bank account paid from.'],
                    'reference_no'   => ['type' => 'STRING', 'description' => 'Optional cheque / transfer / slip reference number.'],
                    'payment_date'   => ['type' => 'STRING', 'description' => 'Optional date YYYY-MM-DD (defaults to today).'],
                    'remarks'        => ['type' => 'STRING', 'description' => 'Optional payment note.'],
                ],
                'required' => ['supplier_query', 'amount'],
            ],
        ];
    }

    if (ai_can_perform_action('partner_txn', $ctx) && (!function_exists('is_partner_expense_sharing_enabled') || is_partner_expense_sharing_enabled())) {
        $tools['prepare_partner_txn'] = [
            'name'        => 'prepare_partner_txn',
            'description' => 'Prepare a confirmation preview for a Partner Khata transaction: cash drawing/advance taken by partner (drawing), daily sales cash handover to partner (handover), cash returned by partner (cash_received), or inter-partner settlement (inter_settlement). Does NOT save until Confirm click.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'txn_kind'         => ['type' => 'STRING', 'description' => 'Must be one of: drawing, handover, cash_received, inter_settlement.'],
                    'partner_query'    => ['type' => 'STRING', 'description' => 'Partner name or code (for inter_settlement, this is the Payer partner).'],
                    'to_partner_query' => ['type' => 'STRING', 'description' => 'Receiver partner name (required ONLY when txn_kind is inter_settlement).'],
                    'amount'           => ['type' => 'NUMBER', 'description' => 'Amount in Rs. (must be > 0).'],
                    'payment_mode'     => ['type' => 'STRING', 'description' => 'Optional: cash, bank_transfer, online, or cheque (defaults to cash).'],
                    'account_query'    => ['type' => 'STRING', 'description' => 'Optional cash or bank account name (for drawing/handover/cash_received).'],
                    'settlement_type'  => ['type' => 'STRING', 'description' => 'Optional for inter_settlement: cash, stock_offset, return_offset, or balance_offset.'],
                    'transaction_date' => ['type' => 'STRING', 'description' => 'Optional date YYYY-MM-DD (defaults to today).'],
                    'description'      => ['type' => 'STRING', 'description' => 'Optional memo / note.'],
                ],
                'required' => ['txn_kind', 'partner_query', 'amount'],
            ],
        ];
    }

    if (ai_can_perform_action('stock_adjustment', $ctx)) {
        $tools['prepare_stock_adjustment'] = [
            'name'        => 'prepare_stock_adjustment',
            'description' => 'Prepare a confirmation preview for a Warehouse Stock Adjustment (physical audit surplus/shortage, breakage/damage write-off, expired goods write-off, or opening stock). Updates stock ledger & Inventory GL ONLY after Confirm click.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'reason'          => ['type' => 'STRING', 'description' => 'Reason / explanation for the stock adjustment.'],
                    'audit_preset'    => ['type' => 'STRING', 'description' => 'Optional: physical_audit, breakage_damage, expired_goods, or opening_stock (defaults to physical_audit).'],
                    'warehouse_query' => ['type' => 'STRING', 'description' => 'Optional warehouse name (defaults to primary warehouse).'],
                    'adjustment_date' => ['type' => 'STRING', 'description' => 'Optional date YYYY-MM-DD (defaults to today).'],
                    'items'           => [
                        'type'        => 'ARRAY',
                        'description' => 'Products and quantities to add or subtract.',
                        'items'       => [
                            'type'       => 'OBJECT',
                            'properties' => [
                                'product_query'   => ['type' => 'STRING', 'description' => 'Product name or SKU code.'],
                                'adjustment_type' => ['type' => 'STRING', 'description' => 'Must be either add or subtract.'],
                                'condition_type'  => ['type' => 'STRING', 'description' => 'Optional: saleable, damaged, or expired (defaults based on preset).'],
                                'cartons'         => ['type' => 'NUMBER', 'description' => 'Cartons quantity (default 0).'],
                                'packs'           => ['type' => 'NUMBER', 'description' => 'Packs quantity (default 0).'],
                                'pieces'          => ['type' => 'NUMBER', 'description' => 'Loose pieces quantity (default 0).'],
                                'unit_cost'       => ['type' => 'NUMBER', 'description' => 'Optional per-piece cost override.'],
                                'remarks'         => ['type' => 'STRING', 'description' => 'Optional item note.'],
                            ],
                            'required' => ['product_query', 'adjustment_type'],
                        ],
                    ],
                ],
                'required' => ['reason', 'items'],
            ],
        ];
    }

    if (ai_can_perform_action('customer_create', $ctx)) {
        $tools['prepare_create_customer'] = [
            'name'        => 'prepare_create_customer',
            'description' => 'Prepare a confirmation preview to quickly register a new Customer / Retailer shop with area/route, phone, optional booker, credit limit, and optional opening balance. Does NOT save until Confirm click.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'shop_name'        => ['type' => 'STRING', 'description' => 'Shop / retailer business name.'],
                    'area_query'       => ['type' => 'STRING', 'description' => 'Area / delivery route name.'],
                    'phone'            => ['type' => 'STRING', 'description' => 'Customer mobile / contact phone number.'],
                    'owner_name'       => ['type' => 'STRING', 'description' => 'Optional shop owner / contact person name.'],
                    'address'          => ['type' => 'STRING', 'description' => 'Optional street address (defaults to area name).'],
                    'booker_query'     => ['type' => 'STRING', 'description' => 'Optional assigned Order Booker name.'],
                    'credit_limit'     => ['type' => 'NUMBER', 'description' => 'Optional credit limit in Rs. (default 0).'],
                    'credit_days'      => ['type' => 'INTEGER', 'description' => 'Optional credit terms in days (default 0).'],
                    'opening_balance'  => ['type' => 'NUMBER', 'description' => 'Optional opening receivable balance in Rs. (default 0).'],
                    'whatsapp_enabled' => ['type' => 'BOOLEAN', 'description' => 'Optional: enable WhatsApp bills/alerts (default true).'],
                    'notes'            => ['type' => 'STRING', 'description' => 'Optional registration note.'],
                ],
                'required' => ['shop_name', 'area_query', 'phone'],
            ],
        ];
    }

    if (ai_can_perform_action('product_price_update', $ctx)) {
        $tools['prepare_update_product_price'] = [
            'name'        => 'prepare_update_product_price',
            'description' => 'Prepare a confirmation preview to update Wholesale, Retail/MRP, and/or Purchase Cost carton/piece rates for a product (auto-syncing carton <-> piece rate by packaging ratio). Does NOT save until Confirm click.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'product_query'         => ['type' => 'STRING', 'description' => 'Product name or product code.'],
                    'wholesale_carton_rate' => ['type' => 'NUMBER', 'description' => 'Optional new Wholesale rate per carton in Rs.'],
                    'wholesale_piece_rate'  => ['type' => 'NUMBER', 'description' => 'Optional new Wholesale rate per piece in Rs.'],
                    'retail_carton_rate'    => ['type' => 'NUMBER', 'description' => 'Optional new Retail/MRP rate per carton in Rs.'],
                    'retail_piece_rate'     => ['type' => 'NUMBER', 'description' => 'Optional new Retail/MRP rate per piece in Rs.'],
                    'purchase_carton_rate'  => ['type' => 'NUMBER', 'description' => 'Optional new Purchase cost per carton in Rs.'],
                    'purchase_piece_rate'   => ['type' => 'NUMBER', 'description' => 'Optional new Purchase cost per piece in Rs.'],
                ],
                'required' => ['product_query'],
            ],
        ];
    }

    if (ai_can_perform_action('audit_fix', $ctx)) {
        $tools['prepare_audit_fix'] = [
            'name'        => 'prepare_audit_fix',
            'description' => 'Scan for cached balance drifts across Customers, Suppliers, Partners, and Chart of Accounts GL ledgers and prepare a 1-click Audit-to-Fix preview to recalculate and resync them safely from posted journal entries. Does NOT modify DB until Confirm click.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'scope'        => ['type' => 'STRING', 'description' => 'Optional: all (default), customer_balances, supplier_balances, partner_balances, or account_balances.'],
                    'target_query' => ['type' => 'STRING', 'description' => 'Optional specific customer, supplier, partner, or GL account name/code to check & resync.'],
                ],
            ],
        ];
    }

    if (ai_can_perform_action('purchase_order', $ctx)) {
        $tools['prepare_purchase_order'] = [
            'name'        => 'prepare_purchase_order',
            'description' => 'Prepare a Purchase Order (PO) preview for a supplier/vendor/company with products and quantities. If supplier_query is omitted, auto-resolves the supplier from the product master when all items share one vendor. Does NOT save until Confirm click.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'supplier_query'         => ['type' => 'STRING', 'description' => 'Optional supplier/vendor/company name or code (auto-detected from items if omitted).'],
                    'status'                 => ['type' => 'STRING', 'description' => 'Optional: ordered (default) or draft.'],
                    'expected_delivery_date' => ['type' => 'STRING', 'description' => 'Optional expected delivery date YYYY-MM-DD.'],
                    'remarks'                => ['type' => 'STRING', 'description' => 'Optional PO note/remarks.'],
                    'items'                  => [
                        'type'        => 'ARRAY',
                        'description' => 'Products and quantities to order from the supplier.',
                        'items'       => [
                            'type'       => 'OBJECT',
                            'properties' => [
                                'product_query'    => ['type' => 'STRING', 'description' => 'Product name or code.'],
                                'cartons'          => ['type' => 'NUMBER', 'description' => 'Cartons quantity (default 0).'],
                                'packs'            => ['type' => 'NUMBER', 'description' => 'Packs quantity (default 0).'],
                                'pieces'           => ['type' => 'NUMBER', 'description' => 'Loose pieces quantity (default 0).'],
                                'unit_mode'        => ['type' => 'STRING', 'description' => 'Optional pricing unit: ctn (default), pack, or pcs.'],
                                'rate'             => ['type' => 'NUMBER', 'description' => 'Optional purchase rate override (defaults to product purchase rate).'],
                                'discount_percent' => ['type' => 'NUMBER', 'description' => 'Optional item discount percentage (default 0).'],
                            ],
                            'required' => ['product_query'],
                        ],
                    ],
                ],
                'required' => ['items'],
            ],
        ];
    }

    if (ai_can_perform_action('goods_receipt', $ctx)) {
        $tools['prepare_goods_receipt'] = [
            'name'        => 'prepare_goods_receipt',
            'description' => 'Prepare a Warehouse Goods Receiving Note (GRN) preview from an ordered/partially_received Purchase Order (PO) to add stock into warehouse and record supplier payable + GL. Does NOT save until Confirm click.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'po_query'         => ['type' => 'STRING', 'description' => 'Purchase Order number (e.g. PUR-2026-00012 or 12) or supplier name.'],
                    'warehouse_query'  => ['type' => 'STRING', 'description' => 'Optional receiving warehouse name (defaults to primary warehouse).'],
                    'grn_date'         => ['type' => 'STRING', 'description' => 'Optional receiving date YYYY-MM-DD (defaults to today).'],
                    'supplier_bill_no' => ['type' => 'STRING', 'description' => 'Optional vendor bill/challan number.'],
                    'remarks'          => ['type' => 'STRING', 'description' => 'Optional receiving notes.'],
                ],
                'required' => ['po_query'],
            ],
        ];
    }

    if (ai_can_perform_action('load_sheet', $ctx)) {
        $tools['prepare_load_sheet'] = [
            'name'        => 'prepare_load_sheet',
            'description' => 'Prepare a Warehouse Load Sheet preview: create_issue (create from confirmed orders & dispatch stock + generate invoices), create_draft, issue_existing (issue a draft LOAD-...), or cancel (cancel load sheet & restore orders/stock). Checks stock sufficiency strictly. Does NOT execute until Confirm click.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'mode'            => ['type' => 'STRING', 'description' => 'Must be one of: create_issue, create_draft, issue_existing, cancel.'],
                    'load_query'      => ['type' => 'STRING', 'description' => 'Required for issue_existing or cancel: Load Sheet number (LOAD-...) or salesman name.'],
                    'salesman_query'  => ['type' => 'STRING', 'description' => 'Required for create_draft/create_issue: Delivery salesman name.'],
                    'order_queries'   => [
                        'type'        => 'ARRAY',
                        'description' => 'For create_draft/create_issue: list of confirmed order numbers (e.g. ORD-2026-00105) or shop names. Leave empty to load all currently confirmed orders for today/latest route.',
                        'items'       => ['type' => 'STRING'],
                    ],
                    'warehouse_query' => ['type' => 'STRING', 'description' => 'Optional warehouse name (defaults to primary).'],
                    'delivery_date'   => ['type' => 'STRING', 'description' => 'Optional delivery date YYYY-MM-DD (defaults to today).'],
                    'remarks'         => ['type' => 'STRING', 'description' => 'Optional load sheet note.'],
                ],
                'required' => ['mode'],
            ],
        ];
    }

    if (ai_can_perform_action('invoice_cancel', $ctx)) {
        $tools['prepare_cancel_invoice'] = [
            'name'        => 'prepare_cancel_invoice',
            'description' => 'Prepare a confirmation preview to safely cancel an unsettled, non-cancelled sales invoice (reverses direct-bill stock & ledger entries). Cannot cancel settled bills. Does NOT cancel until Confirm click.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'invoice_query' => ['type' => 'STRING', 'description' => 'Invoice number (e.g. INV-2026-00210 or 210) or shop name.'],
                    'reason'        => ['type' => 'STRING', 'description' => 'Cancellation reason.'],
                ],
                'required' => ['invoice_query'],
            ],
        ];
    }

    if (ai_can_perform_action('sales_return', $ctx)) {
        $tools['prepare_sales_return'] = [
            'name'        => 'prepare_sales_return',
            'description' => 'Prepare a Sales Return / Credit Note preview (bill-wise or loose market return), restocking saleable/damaged/expired inventory and adjusting customer balance & GL. Does NOT save until Confirm click.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'customer_query' => ['type' => 'STRING', 'description' => 'Customer / shop name or code.'],
                    'invoice_query'  => ['type' => 'STRING', 'description' => 'Optional Sales Invoice # (e.g. INV-2026-00180) if returning against a specific bill.'],
                    'condition_type' => ['type' => 'STRING', 'description' => 'Optional: saleable (default), damaged, or expired.'],
                    'return_date'    => ['type' => 'STRING', 'description' => 'Optional return date YYYY-MM-DD (defaults to today).'],
                    'reason'         => ['type' => 'STRING', 'description' => 'Return reason / remarks.'],
                    'items'          => [
                        'type'        => 'ARRAY',
                        'description' => 'Returned products and quantities.',
                        'items'       => [
                            'type'       => 'OBJECT',
                            'properties' => [
                                'product_query'  => ['type' => 'STRING', 'description' => 'Product name or code.'],
                                'cartons'        => ['type' => 'NUMBER', 'description' => 'Returned cartons (default 0).'],
                                'packs'          => ['type' => 'NUMBER', 'description' => 'Returned packs (default 0).'],
                                'pieces'         => ['type' => 'NUMBER', 'description' => 'Returned pieces (default 0).'],
                                'unit_mode'      => ['type' => 'STRING', 'description' => 'Optional pricing unit: ctn (default), pack, or pcs.'],
                                'rate'           => ['type' => 'NUMBER', 'description' => 'Optional return rate override (defaults to customer latest sold rate or product wholesale rate).'],
                                'condition_type' => ['type' => 'STRING', 'description' => 'Optional line condition: saleable, damaged, or expired.'],
                            ],
                            'required' => ['product_query'],
                        ],
                    ],
                ],
                'required' => ['customer_query', 'items'],
            ],
        ];
    }

    if (ai_can_perform_action('supplier_create', $ctx)) {
        $tools['prepare_create_supplier'] = [
            'name'        => 'prepare_create_supplier',
            'description' => 'Prepare a confirmation preview to quickly register a new Supplier / Vendor / Manufacturer with phone, city/address, and optional opening payable balance. Does NOT save until Confirm click.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'supplier_name'   => ['type' => 'STRING', 'description' => 'Supplier / vendor business name.'],
                    'phone'           => ['type' => 'STRING', 'description' => 'Supplier contact phone number.'],
                    'company_name'    => ['type' => 'STRING', 'description' => 'Optional parent company / manufacturer name.'],
                    'contact_person'  => ['type' => 'STRING', 'description' => 'Optional contact person name.'],
                    'city'            => ['type' => 'STRING', 'description' => 'Optional city name.'],
                    'address'         => ['type' => 'STRING', 'description' => 'Optional street address.'],
                    'opening_balance' => ['type' => 'NUMBER', 'description' => 'Optional opening payable balance in Rs. (default 0).'],
                    'notes'           => ['type' => 'STRING', 'description' => 'Optional notes.'],
                ],
                'required' => ['supplier_name', 'phone'],
            ],
        ];
    }

    return $tools;
}

/**
 * Store a server-authoritative pending action in session and return a sanitized preview card.
 */
function ai_store_pending_action(array $uiPreview, array $serverPayload, array $ctx): array {
    $token = bin2hex(random_bytes(16));
    $serverPayload['action_token'] = $token;
    $serverPayload['user_id']      = (int)$ctx['user_id'];
    $serverPayload['created_at']   = time();

    if (session_status() === PHP_SESSION_ACTIVE) {
        if (!isset($_SESSION['ai_pending_actions']) || !is_array($_SESSION['ai_pending_actions'])) {
            $_SESSION['ai_pending_actions'] = [];
        }
        if (count($_SESSION['ai_pending_actions']) >= 25) {
            $_SESSION['ai_pending_actions'] = array_slice($_SESSION['ai_pending_actions'], -24, 24, true);
        }
        $_SESSION['ai_pending_actions'][$token] = $serverPayload;
    }

    $uiPreview['action_token'] = $token;
    $uiPreview['created_at']   = time();
    return $uiPreview;
}

/**
 * Tool 1: Prepare Confirm or Cancel Order Preview
 */
function ai_tool_prepare_order_status_change(array $args, array $ctx, ?array &$pendingAction): array {
    $orderQuery   = trim((string)($args['order_query'] ?? ''));
    $targetStatus = strtolower(trim((string)($args['target_status'] ?? '')));
    $reason       = clean_input((string)($args['reason'] ?? ''));

    if (!in_array($targetStatus, ['confirmed', 'cancelled'], true)) {
        return ['error' => "target_status must be 'confirmed' or 'cancelled'."];
    }
    if (!ai_can_perform_action('order_status', $ctx, $targetStatus)) {
        return ['error' => "Access denied: you need AI sales write permission and native " . ($targetStatus === 'confirmed' ? 'orders_confirm' : 'orders_cancel') . " permission."];
    }
    if ($orderQuery === '') {
        return ['error' => 'Please provide an order number or shop name.'];
    }

    $where = ["1=1"];
    $params = [];
    if ((int)($ctx['scoped_booker_id'] ?? 0) < 0) {
        $where[] = "1=0";
    } elseif (!empty($ctx['scoped_booker_id'])) {
        $where[] = "o.booker_id = ?";
        $params[] = (int)$ctx['scoped_booker_id'];
    }

    if (preg_match('/^(?:ORD-\d{4}-)?(\d+)$/i', $orderQuery, $m) && stripos($orderQuery, 'ORD-') === false && strlen($orderQuery) <= 6) {
        $num = str_pad($m[1], 5, '0', STR_PAD_LEFT);
        $where[] = "(o.id = ? OR o.order_number LIKE ?)";
        $params[] = (int)$m[1];
        $params[] = '%' . $num;
    } else {
        $like = '%' . $orderQuery . '%';
        $where[] = "(o.order_number LIKE ? OR c.shop_name LIKE ?)";
        $params[] = $like;
        $params[] = $like;
    }

    $statusPref = $targetStatus === 'confirmed'
        ? "CASE WHEN o.status = 'draft' THEN 0 ELSE 1 END"
        : "CASE WHEN o.status IN ('draft','confirmed') THEN 0 ELSE 1 END";

    $matches = db_fetch_all("
        SELECT o.*, c.shop_name, c.customer_code, b.booker_name
        FROM orders o
        LEFT JOIN customers c ON c.id = o.customer_id
        LEFT JOIN bookers b ON b.id = o.booker_id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY {$statusPref}, o.id DESC
        LIMIT 5
    ", $params);

    if (empty($matches)) {
        // Fuzzy fallback on recent orders by shop name
        $poolWhere = ["o.order_date >= DATE_SUB(CURDATE(), INTERVAL 60 DAY)"];
        $poolParams = [];
        if ((int)($ctx['scoped_booker_id'] ?? 0) < 0) {
            $poolWhere[] = "1=0";
        } elseif (!empty($ctx['scoped_booker_id'])) {
            $poolWhere[] = "o.booker_id = ?";
            $poolParams[] = (int)$ctx['scoped_booker_id'];
        }
        $pool = db_fetch_all("
            SELECT o.*, c.shop_name, c.customer_code, b.booker_name
            FROM orders o
            LEFT JOIN customers c ON c.id = o.customer_id
            LEFT JOIN bookers b ON b.id = o.booker_id
            WHERE " . implode(' AND ', $poolWhere) . "
            ORDER BY o.id DESC LIMIT 200
        ", $poolParams);
        $matches = ai_fuzzy_match_rows($orderQuery, $pool, ['order_number', 'shop_name'], 4, 58.0);
    }

    if (empty($matches)) {
        return ['status' => 'needs_clarification', 'reason' => "No matching order found for '{$orderQuery}'."];
    }

    // If user didn't give an explicit order_number and multiple eligible orders exist for the shop, ask to pick
    $isExplicitOrd = stripos($orderQuery, 'ORD-') !== false || ctype_digit($orderQuery);
    $eligible = array_values(array_filter($matches, function ($o) use ($targetStatus) {
        return $targetStatus === 'confirmed'
            ? $o['status'] === 'draft'
            : !in_array($o['status'], ['loaded', 'delivered', 'cancelled'], true);
    }));
    if (count($eligible) > 1 && !$isExplicitOrd) {
        return [
            'status'     => 'needs_clarification',
            'reason'     => "Multiple eligible orders found. Ask the user which Order # to {$targetStatus}:",
            'candidates' => array_map(fn($o) => [
                'order_number' => $o['order_number'],
                'shop_name'    => $o['shop_name'],
                'order_date'   => $o['order_date'],
                'status'       => $o['status'],
                'net_amount'   => round((float)$o['net_amount'], 2),
            ], $eligible),
        ];
    }

    $order = !empty($eligible) ? $eligible[0] : $matches[0];
    $oid   = (int)$order['id'];

    if ($targetStatus === 'confirmed' && $order['status'] !== 'draft') {
        return ['error' => "Order #{$order['order_number']} has status '{$order['status']}' — only draft orders can be confirmed."];
    }
    if ($targetStatus === 'cancelled') {
        if (in_array($order['status'], ['loaded', 'delivered', 'cancelled'], true)) {
            return ['error' => "Order #{$order['order_number']} is '{$order['status']}' and cannot be cancelled directly."];
        }
        $hasLinks = (int)db_fetch_val("SELECT COUNT(*) FROM load_sheet_orders WHERE order_id = ?", [$oid])
                  + (int)db_fetch_val("SELECT COUNT(*) FROM sales_invoices WHERE order_id = ?", [$oid]);
        if ($hasLinks > 0) {
            return ['error' => "Order #{$order['order_number']} is already linked to a Load Sheet or Sales Invoice and cannot be cancelled via AI."];
        }
    }

    $isConfirm = ($targetStatus === 'confirmed');
    $uiPreview = ai_store_pending_action([
        'action_type'   => 'order_status',
        'badge'         => $isConfirm ? 'CONFIRM ORDER' : 'CANCEL ORDER',
        'badge_color'   => $isConfirm ? 'success' : 'danger',
        'title'         => "Order #{$order['order_number']} — {$order['shop_name']}",
        'subtitle'      => "Date: {$order['order_date']} • Booker: " . ($order['booker_name'] ?: 'N/A'),
        'rows'          => [
            ['label' => 'Current Status', 'value' => strtoupper($order['status'])],
            ['label' => 'New Status',     'value' => strtoupper($targetStatus)],
            ['label' => 'Net Amount',     'value' => 'Rs. ' . number_format((float)$order['net_amount'], 2)],
            ['label' => 'Cartons',        'value' => (string)$order['total_cartons']],
            ['label' => 'Note / Reason',  'value' => $reason !== '' ? $reason : ($isConfirm ? 'Confirmed via DMS Personalized AI' : 'Cancelled via DMS Personalized AI')],
        ],
        'warnings'      => $isConfirm ? [] : ['Cancelling this order will mark it Cancelled and exclude it from loading.'],
        'confirm_label' => $isConfirm ? 'Confirm Order Now' : 'Confirm Cancel Order',
    ], [
        'action_type'   => 'order_status',
        'order_id'      => $oid,
        'order_number'  => $order['order_number'],
        'target_status' => $targetStatus,
        'reason'        => $reason !== '' ? $reason : ($isConfirm ? 'Confirmed via AI Assistant' : 'Cancelled via AI Assistant'),
    ], $ctx);

    $pendingAction = $uiPreview;

    return [
        'status'       => 'ready_for_confirmation',
        'message'      => "Order #{$order['order_number']} preview is ready. Ask the user to review the card below and click Confirm.",
        'order_number' => $order['order_number'],
        'shop_name'    => $order['shop_name'],
        'new_status'   => $targetStatus,
    ];
}

/**
 * Tool 2: Prepare Operating Expense Preview
 */
function ai_tool_prepare_expense_entry(array $args, array $ctx, ?array &$pendingAction): array {
    if (!ai_can_perform_action('expense_entry', $ctx)) {
        return ['error' => 'Access denied: you need AI finance write permission and expenses_manage permission.'];
    }

    $catQuery    = trim((string)($args['category_query'] ?? ''));
    $amount      = round((float)($args['amount'] ?? 0), 2);
    $description = clean_input((string)($args['description'] ?? ''));
    $payeeName   = clean_input((string)($args['payee_name'] ?? ''));
    $paymentMode = strtolower(trim((string)($args['payment_mode'] ?? 'cash')));
    $accQuery    = trim((string)($args['account_query'] ?? ''));
    $expDate     = ai_normalize_date($args['expense_date'] ?? null, date('Y-m-d'));
    $partnerQ    = trim((string)($args['paid_by_partner_query'] ?? ''));

    if (!in_array($paymentMode, ['cash', 'bank', 'wallet'], true)) {
        $paymentMode = 'cash';
    }
    if ($amount <= 0) {
        return ['error' => 'Expense amount must be greater than zero.'];
    }

    // 1. Resolve Expense Category (exact/LIKE + fuzzy + smart synonym fallback)
    $allCats = get_expense_categories();
    if (empty($allCats)) {
        return ['error' => 'No active expense categories exist in DMS.'];
    }

    // Helpful Roman-Urdu synonyms for common expenses
    $catSearch = $catQuery;
    $synMap = ['petrol' => 'fuel', 'diesel' => 'fuel', 'gadi' => 'fuel', 'bike' => 'fuel', 'chai' => 'tea', 'nashta' => 'tea', 'entertainment' => 'tea', 'bijli' => 'electric', 'wapda' => 'utility', 'kiraya' => 'rent', 'salary' => 'salary', 'tankhwa' => 'salary', 'repair' => 'maint', 'marammat' => 'maint'];
    foreach ($synMap as $k => $mapped) {
        if (stripos($catSearch, $k) !== false) {
            $catSearch .= ' ' . $mapped;
        }
    }

    $matchedCat = null;
    foreach ($allCats as $c) {
        if (strcasecmp($c['category_name'], $catQuery) === 0 || stripos($c['category_name'], $catQuery) !== false) {
            $matchedCat = $c;
            break;
        }
    }
    if (!$matchedCat) {
        $fuzzyCats = ai_fuzzy_match_rows($catSearch, $allCats, ['category_name', 'category_code', 'description'], 3, 45.0);
        if (!empty($fuzzyCats)) {
            $matchedCat = $fuzzyCats[0];
        }
    }
    if (!$matchedCat) {
        // Fallback to General / Miscellaneous if present, else ask user to pick
        foreach ($allCats as $c) {
            if (stripos($c['category_name'], 'misc') !== false || stripos($c['category_name'], 'general') !== false || stripos($c['category_name'], 'other') !== false) {
                $matchedCat = $c;
                break;
            }
        }
    }
    if (!$matchedCat) {
        return [
            'status'     => 'needs_clarification',
            'reason'     => "Could not match expense category '{$catQuery}'. Ask the user which category to use:",
            'candidates' => array_map(fn($c) => ['id' => (int)$c['id'], 'category_name' => $c['category_name']], array_slice($allCats, 0, 10)),
        ];
    }

    // 2. Resolve Payment Account
    $accounts = get_expense_payment_accounts();
    $selectedAcc = null;
    if ($accQuery !== '') {
        $accMatches = ai_fuzzy_match_rows($accQuery, $accounts, ['account_name', 'account_code', 'bank_name'], 3, 55.0);
        if (!empty($accMatches)) {
            $selectedAcc = $accMatches[0];
            $paymentMode = in_array($selectedAcc['sub_type'], ['cash', 'bank', 'wallet'], true) ? $selectedAcc['sub_type'] : $paymentMode;
        }
    }
    if (!$selectedAcc) {
        $defId = ($paymentMode === 'bank') ? resolve_default_bank_account_id() : resolve_default_cash_account_id();
        foreach ($accounts as $a) {
            if ((int)$a['id'] === (int)$defId) {
                $selectedAcc = $a;
                break;
            }
        }
        if (!$selectedAcc && !empty($accounts)) {
            $selectedAcc = $accounts[0];
        }
    }
    if (!$selectedAcc) {
        return ['error' => 'No active Cash/Bank account found to pay this expense from.'];
    }

    // 3. Partner Expense Sharing Context
    $isPartnerEnabled = is_partner_expense_sharing_enabled();
    $activePartners   = $isPartnerEnabled ? get_partners(true) : [];
    $paidBySelect     = 'central_cash';
    $paidByLabel      = 'Company Account (' . $selectedAcc['account_name'] . ')';
    if ($isPartnerEnabled && $partnerQ !== '') {
        $pMatches = ai_fuzzy_match_rows($partnerQ, $activePartners, ['partner_name', 'partner_code'], 2, 55.0);
        if (!empty($pMatches)) {
            $paidBySelect = 'partner_' . (int)$pMatches[0]['id'];
            $paidByLabel  = 'Partner Pocket: ' . $pMatches[0]['partner_name'];
        }
    }

    $postMock = [
        'expense_date'         => $expDate,
        'expense_category_id'  => (int)$matchedCat['id'],
        'paid_from_account_id' => (int)$selectedAcc['id'],
        'payment_mode'         => $paymentMode,
        'amount'               => $amount,
        'payee_name'           => $payeeName,
        'reference_voucher'    => '',
        'description'          => $description !== '' ? $description : ($catQuery . ' (via AI Assistant)'),
        'paid_by_type'         => $paidBySelect,
        'split_type'           => $isPartnerEnabled ? 'equal_50_50' : 'none',
    ];
    $parsed = parse_and_validate_expense_request($postMock, $isPartnerEnabled, $activePartners);
    if (!empty($parsed['errors'])) {
        return ['error' => implode(' ', $parsed['errors'])];
    }

    $accBalBefore = (float)$selectedAcc['current_balance'];
    $accBalAfter  = ($parsed['data']['paid_by_type'] === 'central_cash') ? ($accBalBefore - $amount) : $accBalBefore;

    $rows = [
        ['label' => 'Category',     'value' => $matchedCat['category_name']],
        ['label' => 'Amount',       'value' => 'Rs. ' . number_format($amount, 2)],
        ['label' => 'Expense Date', 'value' => $expDate],
        ['label' => 'Paid From',    'value' => $paidByLabel . ' (' . strtoupper($paymentMode) . ')'],
    ];
    if ($parsed['data']['paid_by_type'] === 'central_cash') {
        $rows[] = ['label' => 'Account Impact', 'value' => 'Rs. ' . number_format($accBalBefore, 2) . ' -> Rs. ' . number_format($accBalAfter, 2)];
    }
    if ($isPartnerEnabled) {
        $rows[] = ['label' => 'Partner Split', 'value' => '50/50 Shared Khata Sync'];
    }
    $rows[] = ['label' => 'Description', 'value' => $parsed['data']['description']];

    $uiPreview = ai_store_pending_action([
        'action_type'   => 'expense_entry',
        'badge'         => 'RECORD EXPENSE',
        'badge_color'   => 'warning',
        'title'         => "{$matchedCat['category_name']} — Rs. " . number_format($amount, 2),
        'subtitle'      => "Date: {$expDate} • Mode: " . strtoupper($paymentMode),
        'rows'          => $rows,
        'warnings'      => ($accBalAfter < 0 && $parsed['data']['paid_by_type'] === 'central_cash') ? ['Selected account balance will go negative after this expense.'] : [],
        'confirm_label' => 'Confirm & Save Expense',
    ], [
        'action_type'        => 'expense_entry',
        'data'               => $parsed['data'],
        'category_name'      => $matchedCat['category_name'],
        'account_name'       => $selectedAcc['account_name'],
        'is_partner_enabled' => $isPartnerEnabled,
    ], $ctx);

    $pendingAction = $uiPreview;

    return [
        'status'        => 'ready_for_confirmation',
        'message'       => 'Expense voucher preview is ready (NOT saved yet). Ask the user to verify Category, Account, and Amount below and click Confirm.',
        'category_name' => $matchedCat['category_name'],
        'amount'        => $amount,
        'account_name'  => $selectedAcc['account_name'],
    ];
}

/**
 * Tool 3: Prepare Customer Payment Receipt (Office GL) OR Pending Field Recovery (Mobile/Field Staff)
 */
function ai_tool_prepare_customer_receipt(array $args, array $ctx, ?array &$pendingAction): array {
    if (!ai_can_perform_action('customer_receipt', $ctx)) {
        return ['error' => 'Access denied: you need AI finance write permission and payments_manage or mobile_recovery_collect permission.'];
    }

    $custQuery      = trim((string)($args['customer_query'] ?? ''));
    $amount         = max(0.0, round((float)($args['amount'] ?? 0), 2));
    $discountAmount = max(0.0, round((float)($args['discount_amount'] ?? 0), 2));
    $paymentMode    = strtolower(trim((string)($args['payment_mode'] ?? 'cash')));
    $accQuery       = trim((string)($args['account_query'] ?? ''));
    $receiptDate    = ai_normalize_date($args['receipt_date'] ?? null, date('Y-m-d'));
    $salesmanQuery  = trim((string)($args['salesman_query'] ?? ''));
    $remarks        = clean_input((string)($args['remarks'] ?? ''));

    $isOfficeDirect = !empty($ctx['is_admin']) || has_permission('payments_manage');
    if ($custQuery === '') {
        return ['error' => 'Customer/shop name is required.'];
    }
    if ($isOfficeDirect ? (($amount + $discountAmount) <= 0) : ($amount <= 0)) {
        return ['error' => 'Recovery/payment amount must be greater than zero.'];
    }

    // Normalize mode per target table
    if ($isOfficeDirect) {
        if (!in_array($paymentMode, ['cash', 'bank', 'bank_transfer', 'cheque', 'wallet', 'online'], true)) {
            $paymentMode = 'cash';
        }
        $officeMode = ($paymentMode === 'bank_transfer' || $paymentMode === 'online') ? 'bank' : ($paymentMode === 'cheque' ? 'cheque' : ($paymentMode === 'wallet' ? 'wallet' : ($paymentMode === 'bank' ? 'bank' : 'cash')));
    } else {
        if (!in_array($paymentMode, ['cash', 'cheque', 'bank_transfer', 'online'], true)) {
            $paymentMode = ($paymentMode === 'bank') ? 'bank_transfer' : 'cash';
        }
        $officeMode = $paymentMode;
    }

    // 1. Resolve Customer (exact/LIKE + fuzzy)
    $cWhere = ["c.is_deleted = 0"];
    $cParams = [];
    if ((int)($ctx['scoped_booker_id'] ?? 0) < 0) {
        $cWhere[] = "1=0";
    } elseif (!empty($ctx['scoped_booker_id'])) {
        $cWhere[] = "c.booker_id = ?";
        $cParams[] = (int)$ctx['scoped_booker_id'];
    }
    $like = '%' . $custQuery . '%';
    $cWhere[] = "(c.shop_name LIKE ? OR c.customer_code LIKE ? OR c.phone LIKE ?)";
    array_push($cParams, $like, $like, $like);

    $custMatches = db_fetch_all("
        SELECT c.id, c.customer_code, c.shop_name, c.owner_name, c.current_balance, a.area_name
        FROM customers c
        LEFT JOIN areas a ON a.id = c.area_id
        WHERE " . implode(' AND ', $cWhere) . "
        ORDER BY CASE WHEN c.shop_name = ? THEN 0 WHEN c.shop_name LIKE ? THEN 1 ELSE 2 END, c.shop_name ASC
        LIMIT 5
    ", array_merge($cParams, [$custQuery, $custQuery . '%']));

    if (empty($custMatches)) {
        $fWhere = ["c.is_deleted = 0"];
        $fParams = [];
        if ((int)($ctx['scoped_booker_id'] ?? 0) < 0) {
            $fWhere[] = "1=0";
        } elseif (!empty($ctx['scoped_booker_id'])) {
            $fWhere[] = "c.booker_id = ?";
            $fParams[] = (int)$ctx['scoped_booker_id'];
        }
        $allC = db_fetch_all("
            SELECT c.id, c.customer_code, c.shop_name, c.owner_name, c.current_balance, a.area_name
            FROM customers c
            LEFT JOIN areas a ON a.id = c.area_id
            WHERE " . implode(' AND ', $fWhere) . "
            LIMIT 800
        ", $fParams);
        $custMatches = ai_fuzzy_match_rows($custQuery, $allC, ['shop_name', 'customer_code', 'owner_name'], 4, 58.0);
    }

    if (empty($custMatches)) {
        return ['status' => 'needs_clarification', 'reason' => "No customer matched '{$custQuery}' in your scope."];
    }
    $exactCust = strcasecmp($custMatches[0]['shop_name'], $custQuery) === 0
        || strcasecmp($custMatches[0]['customer_code'], $custQuery) === 0
        || (!empty($custMatches[0]['_fuzzy_score']) && (float)$custMatches[0]['_fuzzy_score'] >= 78.0 && (count($custMatches) === 1 || ((float)$custMatches[0]['_fuzzy_score'] - (float)($custMatches[1]['_fuzzy_score'] ?? 0)) >= 10.0));
    if (count($custMatches) > 1 && !$exactCust) {
        return [
            'status'     => 'needs_clarification',
            'reason'     => "Multiple customers match '{$custQuery}'. Ask the user to confirm:",
            'candidates' => array_map(fn($c) => ['shop_name' => $c['shop_name'], 'code' => $c['customer_code'], 'balance' => round((float)$c['current_balance'], 2)], $custMatches),
        ];
    }
    $cust = $custMatches[0];

    // 2. Deposit Account
    $accounts = get_expense_payment_accounts();
    $selectedAcc = null;
    if ($accQuery !== '') {
        $accMatches = ai_fuzzy_match_rows($accQuery, $accounts, ['account_name', 'account_code', 'bank_name'], 3, 55.0);
        if (!empty($accMatches)) {
            $selectedAcc = $accMatches[0];
        }
    }
    if (!$selectedAcc) {
        $defId = ($officeMode === 'bank' || $officeMode === 'bank_transfer' || $officeMode === 'online' || $officeMode === 'cheque')
            ? resolve_default_bank_account_id()
            : resolve_default_cash_account_id();
        foreach ($accounts as $a) {
            if ((int)$a['id'] === (int)$defId) {
                $selectedAcc = $a;
                break;
            }
        }
        if (!$selectedAcc && !empty($accounts)) {
            $selectedAcc = $accounts[0];
        }
    }
    if (!$selectedAcc) {
        return ['error' => 'No active deposit Cash/Bank account found.'];
    }

    // 3. Optional Salesman
    $salesmanId = !empty($ctx['salesman_id']) ? (int)$ctx['salesman_id'] : null;
    $salesmanName = $ctx['salesman_name'] ?? '';
    if ($salesmanQuery !== '') {
        $smPool = db_fetch_all("SELECT id, salesman_name, employee_code FROM salesmen WHERE is_deleted = 0 AND is_active = 1");
        $smMatch = ai_fuzzy_match_rows($salesmanQuery, $smPool, ['salesman_name', 'employee_code'], 2, 55.0);
        if (!empty($smMatch)) {
            $salesmanId   = (int)$smMatch[0]['id'];
            $salesmanName = $smMatch[0]['salesman_name'];
        }
    }

    $curBal = round((float)$cust['current_balance'], 2);
    $totalSettled = round($amount + $discountAmount, 2);
    $estAfter = round($curBal - $totalSettled, 2);

    $rows = [
        ['label' => 'Receipt Mode',    'value' => $isOfficeDirect ? 'Direct Office Receipt (Instant GL)' : 'Field Recovery (Pending HO Approval)'],
        ['label' => 'Customer / Shop', 'value' => "{$cust['shop_name']} ({$cust['customer_code']})"],
        ['label' => 'Amount Received', 'value' => 'Rs. ' . number_format($amount, 2)],
    ];
    if ($discountAmount > 0) {
        $rows[] = ['label' => 'Discount Allowed', 'value' => 'Rs. ' . number_format($discountAmount, 2)];
    }
    $rows[] = ['label' => 'Deposit Account', 'value' => $selectedAcc['account_name'] . ' (' . strtoupper($officeMode) . ')'];
    $rows[] = ['label' => 'Ledger Impact',   'value' => 'Rs. ' . number_format($curBal, 2) . ' -> Rs. ' . number_format($estAfter, 2)];
    if ($salesmanName !== '') {
        $rows[] = ['label' => 'Collector', 'value' => $salesmanName];
    }

    $warnings = [];
    if ($curBal <= 0) {
        $warnings[] = 'Customer currently has zero or advance balance; this receipt will create/increase advance credit.';
    } elseif ($totalSettled > $curBal) {
        $warnings[] = 'Settled amount exceeds current udhaar; excess will stay as customer advance.';
    }

    $uiPreview = ai_store_pending_action([
        'action_type'   => 'customer_receipt',
        'badge'         => $isOfficeDirect ? 'CUSTOMER RECEIPT' : 'FIELD RECOVERY',
        'badge_color'   => $isOfficeDirect ? 'primary' : 'info',
        'title'         => "{$cust['shop_name']} — Rs. " . number_format($amount, 2),
        'subtitle'      => "Date: {$receiptDate}" . ($cust['area_name'] ? " • {$cust['area_name']}" : ''),
        'rows'          => $rows,
        'warnings'      => $warnings,
        'confirm_label' => $isOfficeDirect ? 'Confirm & Post Receipt' : 'Submit Field Recovery',
    ], [
        'action_type'     => 'customer_receipt',
        'is_office_direct'=> $isOfficeDirect,
        'customer_id'     => (int)$cust['id'],
        'customer_code'   => $cust['customer_code'],
        'shop_name'       => $cust['shop_name'],
        'owner_name'      => $cust['owner_name'] ?? '',
        'salesman_id'     => $salesmanId,
        'account_id'      => (int)$selectedAcc['id'],
        'account_name'    => $selectedAcc['account_name'],
        'payment_mode'    => $officeMode,
        'receipt_date'    => $receiptDate,
        'amount'          => $amount,
        'discount_amount' => $discountAmount,
        'remarks'         => $remarks !== '' ? $remarks : 'Recorded via DMS Personalized AI',
    ], $ctx);

    $pendingAction = $uiPreview;

    return [
        'status'        => 'ready_for_confirmation',
        'message'       => ($isOfficeDirect ? 'Customer payment receipt' : 'Field recovery') . ' preview is ready (NOT saved yet). Ask the user to verify and click Confirm.',
        'shop_name'     => $cust['shop_name'],
        'amount'        => $amount,
        'discount'      => $discountAmount,
        'mode'          => $isOfficeDirect ? 'office_direct' : 'field_pending_approval',
    ];
}

/**
 * Shared invoice lookup helper for settle / reopen tools.
 */
function ai_resolve_invoice_match(string $invQuery, bool $preferUnsettled = true): array {
    $where = ["si.status NOT IN ('cancelled', 'draft')"];
    $params = [];
    if (preg_match('/^(?:INV-\d{4}-)?(\d+)$/i', $invQuery, $m) && stripos($invQuery, 'INV-') === false && strlen($invQuery) <= 6) {
        $num = str_pad($m[1], 5, '0', STR_PAD_LEFT);
        $where[] = "(si.id = ? OR si.invoice_number LIKE ?)";
        $params[] = (int)$m[1];
        $params[] = '%' . $num;
    } else {
        $like = '%' . $invQuery . '%';
        $where[] = "(si.invoice_number LIKE ? OR c.shop_name LIKE ?)";
        $params[] = $like;
        $params[] = $like;
    }

    $orderPref = $preferUnsettled
        ? "CASE WHEN (si.net_amount - si.paid_amount - si.return_amount - COALESCE(si.settlement_discount,0)) > 0.01 THEN 0 ELSE 1 END"
        : "CASE WHEN si.status = 'settled' THEN 0 ELSE 1 END";

    $rows = db_fetch_all("
        SELECT si.*, c.shop_name, c.customer_code, c.current_balance AS customer_balance, a.area_name
        FROM sales_invoices si
        JOIN customers c ON c.id = si.customer_id
        LEFT JOIN areas a ON a.id = si.area_id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY {$orderPref}, si.id DESC
        LIMIT 5
    ", $params);

    if (empty($rows)) {
        $pool = db_fetch_all("
            SELECT si.*, c.shop_name, c.customer_code, c.current_balance AS customer_balance, a.area_name
            FROM sales_invoices si
            JOIN customers c ON c.id = si.customer_id
            LEFT JOIN areas a ON a.id = si.area_id
            WHERE si.status NOT IN ('cancelled', 'draft')
              AND si.invoice_date >= DATE_SUB(CURDATE(), INTERVAL 60 DAY)
            ORDER BY si.id DESC LIMIT 250
        ");
        $rows = ai_fuzzy_match_rows($invQuery, $pool, ['invoice_number', 'shop_name'], 4, 58.0);
    }

    return $rows;
}

/**
 * Tool 4 (Phase 2): Prepare Direct Invoice Settlement Preview
 */
function ai_tool_prepare_direct_invoice_settle(array $args, array $ctx, ?array &$pendingAction): array {
    if (!ai_can_perform_action('invoice_settle', $ctx)) {
        return ['error' => 'Access denied: you need AI write permission and invoices_direct_recovery or payments_manage permission.'];
    }

    $invQuery       = trim((string)($args['invoice_query'] ?? ''));
    $cashReceived   = max(0.0, round((float)($args['cash_received'] ?? 0), 2));
    $discountAmount = max(0.0, round((float)($args['discount_amount'] ?? 0), 2));
    $returnInput    = max(0.0, round((float)($args['return_amount'] ?? 0), 2));
    $paymentMode    = strtolower(trim((string)($args['payment_mode'] ?? 'cash')));
    $accQuery       = trim((string)($args['account_query'] ?? ''));
    $settleDate     = ai_normalize_date($args['settle_date'] ?? null, date('Y-m-d'));
    $remarks        = clean_input((string)($args['remarks'] ?? 'Settled via DMS Personalized AI'));

    if ($invQuery === '') {
        return ['error' => 'Invoice number or shop name is required.'];
    }
    if (!in_array($paymentMode, ['cash', 'bank_transfer', 'online', 'cheque'], true)) {
        $paymentMode = ($paymentMode === 'bank') ? 'bank_transfer' : 'cash';
    }

    $rows = ai_resolve_invoice_match($invQuery, true);
    if (empty($rows)) {
        return ['status' => 'needs_clarification', 'reason' => "No active invoice matched '{$invQuery}'."];
    }

    $isExplicitInv = stripos($invQuery, 'INV-') !== false || ctype_digit($invQuery);
    $openRows = array_values(array_filter($rows, function ($r) {
        $rem = round((float)$r['net_amount'] - (float)$r['paid_amount'] - (float)$r['return_amount'] - (float)($r['settlement_discount'] ?? 0), 2);
        return $rem > 0.01;
    }));
    if (count($openRows) > 1 && !$isExplicitInv) {
        return [
            'status'     => 'needs_clarification',
            'reason'     => "Multiple unpaid/credit bills matched '{$invQuery}'. Ask the user which Invoice # to settle:",
            'candidates' => array_map(fn($r) => [
                'invoice_number' => $r['invoice_number'],
                'shop_name'      => $r['shop_name'],
                'invoice_date'   => $r['invoice_date'],
                'remaining_bal'  => max(0.0, round((float)$r['net_amount'] - (float)$r['paid_amount'] - (float)$r['return_amount'] - (float)($r['settlement_discount'] ?? 0), 2)),
            ], $openRows),
        ];
    }

    $inv = !empty($openRows) ? $openRows[0] : $rows[0];
    $netAmt  = round((float)$inv['net_amount'], 2);
    $paidAmt = round((float)$inv['paid_amount'], 2);
    $retAmt  = round((float)$inv['return_amount'], 2);
    $discAmt = round((float)($inv['settlement_discount'] ?? 0), 2);
    $remBal  = max(0.0, round($netAmt - $paidAmt - $retAmt - $discAmt, 2));

    if ($remBal <= 0.009) {
        return ['error' => "Invoice #{$inv['invoice_number']} is already fully settled."];
    }
    if ($returnInput > ($remBal + 0.009)) {
        return ['error' => "Return amount (Rs. " . number_format($returnInput, 2) . ") cannot exceed remaining bill balance (Rs. " . number_format($remBal, 2) . ")."];
    }
    $totalInput = round($cashReceived + $discountAmount + $returnInput, 2);
    if ($totalInput <= 0 && ($inv['status'] === 'settled' || $inv['reconciliation_status'] === 'settled' || $paidAmt > 0.009)) {
        return ['error' => 'Please enter Cash Received, Return Amount, or Discount greater than 0 to settle remaining balance.'];
    }

    // Resolve deposit account
    $accounts = get_expense_payment_accounts();
    $selectedAcc = null;
    if ($accQuery !== '') {
        $accMatches = ai_fuzzy_match_rows($accQuery, $accounts, ['account_name', 'account_code', 'bank_name'], 3, 55.0);
        if (!empty($accMatches)) {
            $selectedAcc = $accMatches[0];
        }
    }
    if (!$selectedAcc) {
        $defId = ($paymentMode === 'cash') ? resolve_default_cash_account_id() : resolve_default_bank_account_id();
        foreach ($accounts as $a) {
            if ((int)$a['id'] === (int)$defId) {
                $selectedAcc = $a;
                break;
            }
        }
        if (!$selectedAcc && !empty($accounts)) {
            $selectedAcc = $accounts[0];
        }
    }
    if (!$selectedAcc && ($cashReceived + $discountAmount) > 0) {
        return ['error' => 'No active Cash/Bank deposit account found.'];
    }

    $custBalBefore = round((float)$inv['customer_balance'], 2);
    $appliedCreditOrZero = max(0.0, round($remBal - $totalInput, 2));
    $excessCash = max(0.0, round(($cashReceived + $discountAmount + $returnInput) - $remBal, 2));
    $estCustAfter = ($inv['status'] === 'settled')
        ? round($custBalBefore - ($cashReceived + $discountAmount + $returnInput), 2)
        : round($custBalBefore + $appliedCreditOrZero - $excessCash, 2);

    $rowsUi = [
        ['label' => 'Invoice #',        'value' => $inv['invoice_number']],
        ['label' => 'Shop Name',        'value' => "{$inv['shop_name']} ({$inv['customer_code']})"],
        ['label' => 'Bill Remaining',   'value' => 'Rs. ' . number_format($remBal, 2) . ' (Net: Rs. ' . number_format($netAmt, 2) . ')'],
        ['label' => 'Cash Received',    'value' => 'Rs. ' . number_format($cashReceived, 2)],
    ];
    if ($returnInput > 0) {
        $rowsUi[] = ['label' => 'Return Deduction', 'value' => 'Rs. ' . number_format($returnInput, 2)];
    }
    if ($discountAmount > 0) {
        $rowsUi[] = ['label' => 'Discount Allowed', 'value' => 'Rs. ' . number_format($discountAmount, 2)];
    }
    $rowsUi[] = ['label' => 'Deposit Account', 'value' => ($selectedAcc ? $selectedAcc['account_name'] : 'N/A') . ' (' . strtoupper($paymentMode) . ')'];
    $rowsUi[] = ['label' => 'Est. Ledger Bal', 'value' => 'Rs. ' . number_format($custBalBefore, 2) . ' -> Rs. ' . number_format($estCustAfter, 2)];

    $warnings = [];
    if ($returnInput > 0) {
        $warnings[] = 'After confirming, open Stock Return Settlement in Sales Bills to check physical returned items back into warehouse inventory.';
    }
    if ($excessCash > 0.01) {
        $warnings[] = 'Excess amount Rs. ' . number_format($excessCash, 2) . ' above bill remaining will be credited to customer overall ledger.';
    }

    $uiPreview = ai_store_pending_action([
        'action_type'   => 'invoice_settle',
        'badge'         => 'SETTLE INVOICE',
        'badge_color'   => 'success',
        'title'         => "Settle #{$inv['invoice_number']} — {$inv['shop_name']}",
        'subtitle'      => "Date: {$settleDate} • Total Input: Rs. " . number_format($totalInput, 2),
        'rows'          => $rowsUi,
        'warnings'      => $warnings,
        'confirm_label' => 'Confirm & Settle Bill',
    ], [
        'action_type'     => 'invoice_settle',
        'invoice_id'      => (int)$inv['id'],
        'invoice_number'  => $inv['invoice_number'],
        'shop_name'       => $inv['shop_name'],
        'cash_received'   => $cashReceived,
        'discount_amount' => $discountAmount,
        'return_amount'   => $returnInput,
        'payment_mode'    => $paymentMode,
        'account_id'      => $selectedAcc ? (int)$selectedAcc['id'] : 0,
        'settle_date'     => $settleDate,
        'remarks'         => $remarks,
    ], $ctx);

    $pendingAction = $uiPreview;

    return [
        'status'            => 'ready_for_confirmation',
        'message'           => "Settlement preview for #{$inv['invoice_number']} is ready (NOT saved yet). Ask user to review and click Confirm.",
        'invoice_number'    => $inv['invoice_number'],
        'remaining_balance' => $remBal,
    ];
}

/**
 * Tool 5 (Phase 2): Prepare Reopen Settled Credit Invoice Preview
 */
function ai_tool_prepare_reopen_invoice(array $args, array $ctx, ?array &$pendingAction): array {
    if (!ai_can_perform_action('invoice_reopen', $ctx)) {
        return ['error' => 'Access denied: you need AI sales write permission and invoices_reopen permission.'];
    }

    $invQuery = trim((string)($args['invoice_query'] ?? ''));
    $reason   = clean_input((string)($args['reason'] ?? 'Reopened via DMS Personalized AI for editing'));
    if ($invQuery === '') {
        return ['error' => 'Invoice number or shop name is required.'];
    }

    $rows = ai_resolve_invoice_match($invQuery, false);
    if (empty($rows)) {
        return ['status' => 'needs_clarification', 'reason' => "No invoice matched '{$invQuery}'."];
    }

    $isExplicitInv = stripos($invQuery, 'INV-') !== false || ctype_digit($invQuery);
    $settledRows = array_values(array_filter($rows, fn($r) => ($r['status'] ?? '') === 'settled'));
    if (count($settledRows) > 1 && !$isExplicitInv) {
        return [
            'status'     => 'needs_clarification',
            'reason'     => "Multiple settled bills matched '{$invQuery}'. Ask which Invoice # to reopen:",
            'candidates' => array_map(fn($r) => [
                'invoice_number' => $r['invoice_number'],
                'shop_name'      => $r['shop_name'],
                'net_amount'     => round((float)$r['net_amount'], 2),
            ], $settledRows),
        ];
    }

    $inv = !empty($settledRows) ? $settledRows[0] : $rows[0];
    $reopenSt = get_invoice_reopen_status($inv);
    if (empty($reopenSt['reopenable'])) {
        return ['error' => "Cannot reopen #{$inv['invoice_number']}: " . ($reopenSt['reason'] ?? 'Not eligible for reopen.')];
    }

    $hasLoadSheet = !empty($inv['load_sheet_id']);
    $uiPreview = ai_store_pending_action([
        'action_type'   => 'invoice_reopen',
        'badge'         => 'REOPEN BILL',
        'badge_color'   => 'warning',
        'title'         => "Reopen #{$inv['invoice_number']} — {$inv['shop_name']}",
        'subtitle'      => "Date: {$inv['invoice_date']} • Net: Rs. " . number_format((float)$inv['net_amount'], 2),
        'rows'          => [
            ['label' => 'Current Status', 'value' => strtoupper((string)$inv['status'])],
            ['label' => 'Target Status',  'value' => 'FINALIZED (Editable)'],
            ['label' => 'Bill Type',      'value' => $hasLoadSheet ? 'Load-Sheet Invoice' : 'Direct Invoice'],
            ['label' => 'Reason',         'value' => $reason],
        ],
        'warnings'      => ['Reopening reverses the direct credit settlement entry so the bill can be edited cleanly and re-settled afterward.'],
        'confirm_label' => 'Confirm & Reopen Invoice',
    ], [
        'action_type'    => 'invoice_reopen',
        'invoice_id'     => (int)$inv['id'],
        'invoice_number' => $inv['invoice_number'],
        'shop_name'      => $inv['shop_name'],
        'reason'         => $reason,
    ], $ctx);

    $pendingAction = $uiPreview;

    return [
        'status'         => 'ready_for_confirmation',
        'message'        => "Invoice #{$inv['invoice_number']} is eligible to reopen. Ask the user to confirm below.",
        'invoice_number' => $inv['invoice_number'],
    ];
}

/**
 * Tool 6 (Phase 2): Prepare Field Recovery or Salesman Cash Handover Approval/Rejection Preview
 */
function ai_tool_prepare_field_approval(array $args, array $ctx, ?array &$pendingAction): array {
    if (!ai_can_perform_action('field_approval', $ctx)) {
        return ['error' => 'Access denied: you need AI write permission and Head Office approval permissions.'];
    }

    $recType  = strtolower(trim((string)($args['record_type'] ?? '')));
    $q        = trim((string)($args['query'] ?? ''));
    $decision = strtolower(trim((string)($args['decision'] ?? 'approve')));
    $accQuery = trim((string)($args['account_query'] ?? ''));
    $notes    = clean_input((string)($args['notes'] ?? ''));

    if (!in_array($recType, ['recovery', 'handover'], true)) {
        return ['error' => "record_type must be 'recovery' or 'handover'."];
    }
    if (!in_array($decision, ['approve', 'reject'], true)) {
        return ['error' => "decision must be 'approve' or 'reject'."];
    }

    if ($recType === 'recovery') {
        $pool = db_fetch_all("
            SELECT fr.*, c.shop_name, c.customer_code, c.current_balance, s.salesman_name
            FROM field_recoveries fr
            JOIN customers c ON c.id = fr.customer_id
            LEFT JOIN salesmen s ON s.id = fr.salesman_id
            WHERE fr.status IN ('pending_approval', 'pending')
            ORDER BY fr.id DESC LIMIT 50
        ");
        if (empty($pool)) {
            return ['error' => 'There are currently no pending field recoveries awaiting approval.'];
        }
        $matches = $q !== ''
            ? ai_fuzzy_match_rows($q, $pool, ['receipt_ref', 'shop_name', 'customer_code', 'salesman_name'], 5, 50.0)
            : [$pool[0]];
        if (empty($matches)) {
            return ['status' => 'needs_clarification', 'reason' => "No pending field recovery matched '{$q}'.", 'candidates' => array_map(fn($r) => ['receipt_ref' => $r['receipt_ref'], 'shop_name' => $r['shop_name'], 'amount' => round((float)$r['amount'], 2)], array_slice($pool, 0, 5))];
        }
        if (count($matches) > 1 && $q !== '' && stripos($matches[0]['receipt_ref'], $q) === false && count($pool) > 1) {
            $topExact = strcasecmp($matches[0]['shop_name'], $q) === 0 || strcasecmp($matches[0]['receipt_ref'], $q) === 0;
            if (!$topExact && ((float)$matches[0]['_fuzzy_score'] - (float)$matches[1]['_fuzzy_score']) < 10.0) {
                return [
                    'status'     => 'needs_clarification',
                    'reason'     => "Multiple pending recoveries matched '{$q}'. Ask which Receipt #:",
                    'candidates' => array_map(fn($r) => ['receipt_ref' => $r['receipt_ref'], 'shop_name' => $r['shop_name'], 'amount' => round((float)$r['amount'], 2)], $matches),
                ];
            }
        }
        $rec = $matches[0];
        $mode = (string)($rec['payment_mode'] ?: 'cash');
        $accounts = get_expense_payment_accounts();
        $accId = (int)($rec['account_id'] ?? 0);
        $selectedAcc = null;
        if ($accQuery !== '') {
            $am = ai_fuzzy_match_rows($accQuery, $accounts, ['account_name', 'account_code'], 2, 55.0);
            if (!empty($am)) $selectedAcc = $am[0];
        }
        if (!$selectedAcc && $accId > 0) {
            foreach ($accounts as $a) { if ((int)$a['id'] === $accId) { $selectedAcc = $a; break; } }
        }
        if (!$selectedAcc) {
            $defId = ($mode === 'cash') ? resolve_default_cash_account_id() : resolve_default_bank_account_id();
            foreach ($accounts as $a) { if ((int)$a['id'] === (int)$defId) { $selectedAcc = $a; break; } }
            if (!$selectedAcc && !empty($accounts)) $selectedAcc = $accounts[0];
        }

        $isApprove = ($decision === 'approve');
        $amt = round((float)$rec['amount'], 2);
        $disc = round((float)$rec['discount_amount'], 2);
        $uiPreview = ai_store_pending_action([
            'action_type'   => 'field_approval',
            'badge'         => $isApprove ? 'APPROVE RECOVERY' : 'REJECT RECOVERY',
            'badge_color'   => $isApprove ? 'success' : 'danger',
            'title'         => "{$rec['receipt_ref']} — {$rec['shop_name']}",
            'subtitle'      => "Date: {$rec['recovery_date']} • Salesman: " . ($rec['salesman_name'] ?: 'N/A'),
            'rows'          => [
                ['label' => 'Decision',        'value' => strtoupper($decision)],
                ['label' => 'Recovery Amount', 'value' => 'Rs. ' . number_format($amt, 2) . ($disc > 0 ? ' + Disc Rs. ' . number_format($disc, 2) : '')],
                ['label' => 'Deposit Account', 'value' => $selectedAcc ? $selectedAcc['account_name'] : 'Default Cash'],
                ['label' => 'Review Notes',    'value' => $notes !== '' ? $notes : ($isApprove ? 'Approved via AI Assistant' : 'Rejected via AI Assistant')],
            ],
            'warnings'      => $isApprove ? ['Approving will create a Customer Payment voucher, post GL, and reduce customer udhaar balance.'] : [],
            'confirm_label' => $isApprove ? 'Confirm & Approve Recovery' : 'Confirm Reject Recovery',
        ], [
            'action_type' => 'field_approval',
            'record_type' => 'recovery',
            'record_id'   => (int)$rec['id'],
            'ref_number'  => $rec['receipt_ref'],
            'decision'    => $decision,
            'account_id'  => $selectedAcc ? (int)$selectedAcc['id'] : 0,
            'notes'       => $notes !== '' ? $notes : ($isApprove ? 'Approved via AI Assistant' : 'Rejected via AI Assistant'),
        ], $ctx);

        $pendingAction = $uiPreview;
        return ['status' => 'ready_for_confirmation', 'message' => "Field recovery #{$rec['receipt_ref']} review preview ready.", 'receipt_ref' => $rec['receipt_ref']];
    }

    // Handover review
    $pool = db_fetch_all("
        SELECT dr.*, s.salesman_name
        FROM delivery_runs dr
        LEFT JOIN salesmen s ON s.id = dr.salesman_id
        WHERE dr.handover_status = 'pending_approval' AND dr.status != 'completed'
        ORDER BY dr.id DESC LIMIT 30
    ");
    if (empty($pool)) {
        return ['error' => 'No submitted salesman cash handovers are waiting for approval right now.'];
    }
    $matches = $q !== ''
        ? ai_fuzzy_match_rows($q, $pool, ['run_number', 'salesman_name'], 5, 50.0)
        : [$pool[0]];
    if (empty($matches)) {
        return ['status' => 'needs_clarification', 'reason' => "No submitted handover matched '{$q}'."];
    }
    $run = $matches[0];
    $declared = round((float)$run['handover_cash_declared'], 2);
    $cashReceived = isset($args['cash_received']) ? round((float)$args['cash_received'], 2) : $declared;

    $accounts = get_expense_payment_accounts();
    $selectedAcc = null;
    if ($accQuery !== '') {
        $am = ai_fuzzy_match_rows($accQuery, $accounts, ['account_name', 'account_code'], 2, 55.0);
        if (!empty($am)) $selectedAcc = $am[0];
    }
    if (!$selectedAcc) {
        $defId = resolve_default_cash_account_id();
        foreach ($accounts as $a) { if ((int)$a['id'] === (int)$defId) { $selectedAcc = $a; break; } }
        if (!$selectedAcc && !empty($accounts)) $selectedAcc = $accounts[0];
    }

    $isApprove = ($decision === 'approve');
    $uiPreview = ai_store_pending_action([
        'action_type'   => 'field_approval',
        'badge'         => $isApprove ? 'APPROVE HANDOVER' : 'REJECT HANDOVER',
        'badge_color'   => $isApprove ? 'success' : 'danger',
        'title'         => "Run #{$run['run_number']} — " . ($run['salesman_name'] ?: 'Salesman'),
        'subtitle'      => "Run Date: {$run['run_date']} • Bills: {$run['total_bills']}",
        'rows'          => [
            ['label' => 'Decision',        'value' => strtoupper($decision)],
            ['label' => 'Declared Cash',   'value' => 'Rs. ' . number_format($declared, 2)],
            ['label' => 'Cash Received',   'value' => 'Rs. ' . number_format($cashReceived, 2)],
            ['label' => 'Deposit Account', 'value' => $selectedAcc ? $selectedAcc['account_name'] : 'Default Cash'],
            ['label' => 'Notes',           'value' => $notes !== '' ? $notes : ($isApprove ? 'Approved via AI Assistant' : 'Returned for correction')],
        ],
        'warnings'      => $isApprove ? ['Approving settles all delivery run invoices, posts GL, and marks the route Completed.'] : [],
        'confirm_label' => $isApprove ? 'Confirm & Approve Handover' : 'Confirm Reject Handover',
    ], [
        'action_type'   => 'field_approval',
        'record_type'   => 'handover',
        'record_id'     => (int)$run['id'],
        'ref_number'    => $run['run_number'],
        'decision'      => $decision,
        'cash_received' => $cashReceived,
        'account_id'    => $selectedAcc ? (int)$selectedAcc['id'] : 0,
        'notes'         => $notes !== '' ? $notes : ($isApprove ? 'Approved via AI Assistant' : 'Returned for correction via AI'),
    ], $ctx);

    $pendingAction = $uiPreview;
    return ['status' => 'ready_for_confirmation', 'message' => "Handover preview for Run #{$run['run_number']} ready.", 'run_number' => $run['run_number']];
}

/**
 * Tool 7 (Phase 3): Prepare Balanced Manual Journal Voucher (JV) Preview
 */
function ai_tool_prepare_manual_jv(array $args, array $ctx, ?array &$pendingAction): array {
    if (!ai_can_perform_action('manual_jv', $ctx)) {
        return ['error' => 'Access denied: you need AI finance write permission and journal_entries permission.'];
    }

    $narration = clean_input((string)($args['narration'] ?? ''));
    $entryDate = ai_normalize_date($args['entry_date'] ?? null, date('Y-m-d'));
    $linesIn   = is_array($args['lines'] ?? null) ? $args['lines'] : [];

    if ($narration === '') {
        return ['error' => 'Narration / voucher memo is required for a Journal Voucher.'];
    }
    if (count($linesIn) < 2) {
        return ['error' => 'A double-entry Journal Voucher requires at least 2 balanced lines (Debit and Credit).'];
    }

    $allAccounts = db_fetch_all("
        SELECT id, account_code, account_name, account_type, current_balance
        FROM accounts
        WHERE is_active = 1
        ORDER BY account_code ASC
    ");
    if (empty($allAccounts)) {
        return ['error' => 'No active Chart of Accounts entries found.'];
    }

    $accIds = [];
    $debits = [];
    $credits = [];
    $descs = [];
    $parties = [];
    $previewRows = [];
    $resolvedAccMeta = [];

    foreach ($linesIn as $i => $line) {
        $accQuery   = trim((string)($line['account_query'] ?? ''));
        $debit      = max(0.0, round((float)($line['debit'] ?? 0), 2));
        $credit     = max(0.0, round((float)($line['credit'] ?? 0), 2));
        $lineDesc   = clean_input((string)($line['description'] ?? ''));
        $partyType  = strtolower(trim((string)($line['party_type'] ?? '')));
        $partyQuery = trim((string)($line['party_query'] ?? ''));

        if ($accQuery === '') {
            return ['error' => 'Line ' . ($i + 1) . ' is missing an account code or name.'];
        }

        // Exact code or ID match first, then fuzzy match
        $matchedAcc = null;
        foreach ($allAccounts as $a) {
            if (strcasecmp((string)$a['account_code'], $accQuery) === 0 || (ctype_digit($accQuery) && (int)$a['id'] === (int)$accQuery) || strcasecmp((string)$a['account_name'], $accQuery) === 0) {
                $matchedAcc = $a;
                break;
            }
        }
        if (!$matchedAcc) {
            $matches = ai_fuzzy_match_rows($accQuery, $allAccounts, ['account_name', 'account_code'], 4, 55.0);
            if (empty($matches)) {
                return ['status' => 'needs_clarification', 'reason' => "Could not find an active GL account matching '{$accQuery}' on line " . ($i + 1) . "."];
            }
            if (count($matches) > 1 && ((float)$matches[0]['_fuzzy_score'] - (float)$matches[1]['_fuzzy_score']) < 8.0) {
                return [
                    'status'     => 'needs_clarification',
                    'reason'     => "Multiple GL accounts matched '{$accQuery}'. Which one did you mean?",
                    'candidates' => array_map(fn($m) => ['account_code' => $m['account_code'], 'account_name' => $m['account_name']], $matches),
                ];
            }
            $matchedAcc = $matches[0];
        }

        $partyStr = '';
        $partyLabel = '';
        if ($partyType !== '' || $partyQuery !== '') {
            if (!in_array($partyType, ['customer', 'supplier', 'partner', 'salesman'], true)) {
                return ['error' => "Line " . ($i + 1) . ": party_type must be customer, supplier, partner, or salesman."];
            }
            if ($partyQuery === '') {
                return ['error' => "Line " . ($i + 1) . ": please specify the {$partyType} name."];
            }
            $pool = match ($partyType) {
                'customer' => db_fetch_all("SELECT id, shop_name AS pname, customer_code AS pcode FROM customers WHERE is_deleted = 0"),
                'supplier' => db_fetch_all("SELECT id, supplier_name AS pname, supplier_code AS pcode, company_name FROM suppliers WHERE is_deleted = 0"),
                'partner'  => db_fetch_all("SELECT id, partner_name AS pname, partner_code AS pcode, urdu_name FROM partners WHERE is_active = 1"),
                'salesman' => db_fetch_all("SELECT id, salesman_name AS pname, employee_code AS pcode FROM salesmen WHERE is_deleted = 0"),
            };
            $pFields = $partyType === 'supplier' ? ['pname', 'company_name', 'pcode'] : ($partyType === 'partner' ? ['pname', 'urdu_name', 'pcode'] : ['pname', 'pcode']);
            $pMatches = ai_fuzzy_match_rows($partyQuery, $pool, $pFields, 4, 55.0);
            if (empty($pMatches)) {
                return ['status' => 'needs_clarification', 'reason' => "No {$partyType} matched '{$partyQuery}' for line " . ($i + 1) . "."];
            }
            if (count($pMatches) > 1 && strcasecmp($pMatches[0]['pname'], $partyQuery) !== 0 && ((float)$pMatches[0]['_fuzzy_score'] - (float)$pMatches[1]['_fuzzy_score']) < 8.0) {
                return [
                    'status'     => 'needs_clarification',
                    'reason'     => "Multiple {$partyType}s matched '{$partyQuery}'. Which one?",
                    'candidates' => array_map(fn($p) => ['name' => $p['pname'], 'code' => $p['pcode']], $pMatches),
                ];
            }
            $partyStr = $partyType . ':' . (int)$pMatches[0]['id'];
            $partyLabel = " [{$partyType}: {$pMatches[0]['pname']}]";
        }

        $accIds[]  = (int)$matchedAcc['id'];
        $debits[]  = $debit;
        $credits[] = $credit;
        $descs[]   = $lineDesc !== '' ? $lineDesc : $narration;
        $parties[] = $partyStr;
        $resolvedAccMeta[] = [
            'label'  => $matchedAcc['account_code'] . ' - ' . $matchedAcc['account_name'] . $partyLabel,
            'debit'  => $debit,
            'credit' => $credit,
        ];
    }

    $parsed = parse_manual_journal_post_lines($accIds, $debits, $credits, $descs, $parties, $narration);
    if (!empty($parsed['errors'])) {
        return ['error' => implode(' ', $parsed['errors'])];
    }

    foreach ($resolvedAccMeta as $idx => $meta) {
        $side = $meta['debit'] > 0 ? ('DR Rs. ' . number_format($meta['debit'], 2)) : ('CR Rs. ' . number_format($meta['credit'], 2));
        $previewRows[] = ['label' => 'Line ' . ($idx + 1) . ' • ' . $meta['label'], 'value' => $side];
    }
    $previewRows[] = ['label' => 'Total Balanced', 'value' => 'DR Rs. ' . number_format($parsed['totalDebit'], 2) . ' = CR Rs. ' . number_format($parsed['totalCredit'], 2)];

    $uiPreview = ai_store_pending_action([
        'action_type'   => 'manual_jv',
        'badge'         => 'MANUAL JOURNAL (JV)',
        'badge_color'   => 'primary',
        'title'         => $narration,
        'subtitle'      => "Date: {$entryDate} • " . count($parsed['validLines']) . " Lines",
        'rows'          => $previewRows,
        'warnings'      => ['Posting updates Chart of Accounts GL balances and any attached party ledgers immediately.'],
        'confirm_label' => 'Confirm & Post Journal Voucher',
    ], [
        'action_type' => 'manual_jv',
        'entry_date'  => $entryDate,
        'narration'   => $narration,
        'valid_lines' => $parsed['validLines'],
    ], $ctx);

    $pendingAction = $uiPreview;
    return [
        'status'       => 'ready_for_confirmation',
        'message'      => 'Balanced Journal Voucher preview ready (NOT posted yet). Ask user to review lines and click Confirm.',
        'total_debit'  => $parsed['totalDebit'],
        'total_credit' => $parsed['totalCredit'],
    ];
}

/**
 * Tool 8 (Phase 3): Prepare Supplier Payment Preview
 */
function ai_tool_prepare_supplier_payment(array $args, array $ctx, ?array &$pendingAction): array {
    if (!ai_can_perform_action('supplier_payment', $ctx)) {
        return ['error' => 'Access denied: you need AI finance write permission and payments_manage permission.'];
    }

    $supQuery    = trim((string)($args['supplier_query'] ?? ''));
    $amount      = round((float)($args['amount'] ?? 0), 2);
    $paymentMode = strtolower(trim((string)($args['payment_mode'] ?? '')));
    $accQuery    = trim((string)($args['account_query'] ?? ''));
    $refNo       = clean_input((string)($args['reference_no'] ?? ''));
    $paymentDate = ai_normalize_date($args['payment_date'] ?? null, date('Y-m-d'));
    $remarks     = clean_input((string)($args['remarks'] ?? 'Recorded via DMS Personalized AI'));

    if ($supQuery === '' || $amount <= 0) {
        return ['error' => 'Supplier name/code and a positive amount are required.'];
    }

    $suppliers = db_fetch_all("
        SELECT id, supplier_code, supplier_name, company_name, current_balance
        FROM suppliers
        WHERE is_deleted = 0
        ORDER BY supplier_name ASC
    ");
    $matches = ai_fuzzy_match_rows($supQuery, $suppliers, ['supplier_name', 'company_name', 'supplier_code'], 4, 55.0);
    if (empty($matches)) {
        return ['status' => 'needs_clarification', 'reason' => "No active supplier matched '{$supQuery}'."];
    }
    if (count($matches) > 1 && strcasecmp($matches[0]['supplier_name'], $supQuery) !== 0 && ((float)$matches[0]['_fuzzy_score'] - (float)$matches[1]['_fuzzy_score']) < 8.0) {
        return [
            'status'     => 'needs_clarification',
            'reason'     => "Multiple suppliers matched '{$supQuery}'. Ask which supplier to pay:",
            'candidates' => array_map(fn($s) => ['supplier_name' => $s['supplier_name'], 'company_name' => $s['company_name'], 'payable' => round((float)$s['current_balance'], 2)], $matches),
        ];
    }

    $supplier = $matches[0];
    $accounts = get_expense_payment_accounts();
    $selectedAcc = null;

    if ($accQuery !== '') {
        $am = ai_fuzzy_match_rows($accQuery, $accounts, ['account_name', 'account_code'], 3, 52.0);
        if (!empty($am)) $selectedAcc = $am[0];
    }
    if ($paymentMode === '') {
        if ($selectedAcc) {
            $paymentMode = (($selectedAcc['sub_type'] ?? '') === 'cash') ? 'cash' : 'bank_transfer';
        } elseif (stripos($accQuery, 'cash') !== false) {
            $paymentMode = 'cash';
        } else {
            $paymentMode = 'bank_transfer';
        }
    } elseif (!in_array($paymentMode, ['cash', 'bank_transfer', 'online', 'cheque'], true)) {
        $paymentMode = ($paymentMode === 'bank') ? 'bank_transfer' : 'cash';
    }

    if (!$selectedAcc) {
        $defId = ($paymentMode === 'cash') ? resolve_default_cash_account_id() : resolve_default_bank_account_id();
        foreach ($accounts as $a) {
            if ((int)$a['id'] === (int)$defId) {
                $selectedAcc = $a;
                break;
            }
        }
        if (!$selectedAcc && !empty($accounts)) $selectedAcc = $accounts[0];
    }
    if (!$selectedAcc) {
        return ['error' => 'No active Cash or Bank account found to pay from.'];
    }

    $curPayable = round((float)$supplier['current_balance'], 2);
    $newPayable = round($curPayable - $amount, 2);

    $uiPreview = ai_store_pending_action([
        'action_type'   => 'supplier_payment',
        'badge'         => 'SUPPLIER PAYMENT',
        'badge_color'   => 'warning',
        'title'         => "{$supplier['supplier_name']}" . (!empty($supplier['company_name']) ? " ({$supplier['company_name']})" : ''),
        'subtitle'      => "Date: {$paymentDate} • Code: {$supplier['supplier_code']}",
        'rows'          => [
            ['label' => 'Payment Amount',  'value' => 'Rs. ' . number_format($amount, 2)],
            ['label' => 'Paid From',       'value' => $selectedAcc['account_name'] . ' (' . strtoupper(str_replace('_', ' ', $paymentMode)) . ')'],
            ['label' => 'Current Payable', 'value' => 'Rs. ' . number_format($curPayable, 2)],
            ['label' => 'Est. New Payable','value' => 'Rs. ' . number_format($newPayable, 2)],
            ['label' => 'Reference / Note','value' => ($refNo !== '' ? "Ref #{$refNo} • " : '') . $remarks],
        ],
        'warnings'      => $newPayable < -0.01 ? ["Note: Payable will become negative (Advance paid to supplier: Rs. " . number_format(abs($newPayable), 2) . ")."] : [],
        'confirm_label' => 'Confirm & Pay Supplier',
    ], [
        'action_type'   => 'supplier_payment',
        'supplier_id'   => (int)$supplier['id'],
        'supplier_name' => $supplier['supplier_name'],
        'supplier_code' => $supplier['supplier_code'],
        'payment_date'  => $paymentDate,
        'amount'        => $amount,
        'payment_mode'  => $paymentMode,
        'account_id'    => (int)$selectedAcc['id'],
        'account_name'  => $selectedAcc['account_name'],
        'reference_no'  => $refNo,
        'remarks'       => $remarks,
    ], $ctx);

    $pendingAction = $uiPreview;
    return [
        'status'        => 'ready_for_confirmation',
        'message'       => "Supplier payment preview for {$supplier['supplier_name']} ready (NOT saved yet).",
        'supplier_name' => $supplier['supplier_name'],
        'amount'        => $amount,
    ];
}

/**
 * Tool 9 (Phase 3): Prepare Partner Khata Transaction Preview
 */
function ai_tool_prepare_partner_txn(array $args, array $ctx, ?array &$pendingAction): array {
    if (!ai_can_perform_action('partner_txn', $ctx)) {
        return ['error' => 'Access denied: you need AI finance write permission and partners_manage permission.'];
    }
    if (!function_exists('is_partner_expense_sharing_enabled') || !is_partner_expense_sharing_enabled()) {
        return ['error' => 'Partner transactions are disabled because System Business Mode is currently Standard Mode. Enable Partnership Mode in Settings first.'];
    }

    $txnKind        = strtolower(trim((string)($args['txn_kind'] ?? '')));
    $partnerQuery   = trim((string)($args['partner_query'] ?? ''));
    $toPartnerQuery = trim((string)($args['to_partner_query'] ?? ''));
    $amount         = round((float)($args['amount'] ?? 0), 2);
    $paymentMode    = strtolower(trim((string)($args['payment_mode'] ?? 'cash')));
    $accQuery       = trim((string)($args['account_query'] ?? ''));
    $settleType     = strtolower(trim((string)($args['settlement_type'] ?? 'cash')));
    $txnDate        = ai_normalize_date($args['transaction_date'] ?? null, date('Y-m-d'));
    $description    = clean_input((string)($args['description'] ?? ''));

    if (!in_array($txnKind, ['drawing', 'handover', 'cash_received', 'inter_settlement'], true)) {
        return ['error' => "txn_kind must be one of: drawing, handover, cash_received, inter_settlement."];
    }
    if ($partnerQuery === '' || $amount <= 0) {
        return ['error' => 'Partner name and positive amount are required.'];
    }

    $partners = get_partners(true);
    if (empty($partners)) {
        return ['error' => 'No active partners found.'];
    }
    $pMatches = ai_fuzzy_match_rows($partnerQuery, $partners, ['partner_name', 'urdu_name', 'partner_code'], 4, 55.0);
    if (empty($pMatches)) {
        return ['status' => 'needs_clarification', 'reason' => "No active partner matched '{$partnerQuery}'."];
    }
    if (count($pMatches) > 1 && strcasecmp($pMatches[0]['partner_name'], $partnerQuery) !== 0 && ((float)$pMatches[0]['_fuzzy_score'] - (float)$pMatches[1]['_fuzzy_score']) < 8.0) {
        return [
            'status'     => 'needs_clarification',
            'reason'     => "Multiple partners matched '{$partnerQuery}'. Which partner?",
            'candidates' => array_map(fn($p) => ['partner_name' => $p['partner_name'], 'partner_code' => $p['partner_code'], 'balance' => round((float)$p['current_balance'], 2)], $pMatches),
        ];
    }
    $partner = $pMatches[0];

    $toPartner = null;
    if ($txnKind === 'inter_settlement') {
        if ($toPartnerQuery === '') {
            return ['error' => 'Receiver partner (to_partner_query) is required for inter_settlement.'];
        }
        $tMatches = ai_fuzzy_match_rows($toPartnerQuery, $partners, ['partner_name', 'urdu_name', 'partner_code'], 4, 55.0);
        if (empty($tMatches)) {
            return ['status' => 'needs_clarification', 'reason' => "No active receiver partner matched '{$toPartnerQuery}'."];
        }
        $toPartner = $tMatches[0];
        if ((int)$toPartner['id'] === (int)$partner['id']) {
            return ['error' => 'Payer and receiver partner cannot be the same person.'];
        }
    }

    $selectedAcc = null;
    if ($txnKind !== 'inter_settlement') {
        if (!in_array($paymentMode, ['cash', 'bank_transfer', 'online', 'cheque'], true)) {
            $paymentMode = ($paymentMode === 'bank') ? 'bank_transfer' : 'cash';
        }
        $accounts = get_expense_payment_accounts();
        if ($accQuery !== '') {
            $am = ai_fuzzy_match_rows($accQuery, $accounts, ['account_name', 'account_code'], 3, 52.0);
            if (!empty($am)) $selectedAcc = $am[0];
        }
        if (!$selectedAcc) {
            $defId = ($paymentMode === 'cash') ? resolve_default_cash_account_id() : resolve_default_bank_account_id();
            foreach ($accounts as $a) {
                if ((int)$a['id'] === (int)$defId) {
                    $selectedAcc = $a;
                    break;
                }
            }
            if (!$selectedAcc && !empty($accounts)) $selectedAcc = $accounts[0];
        }
        if (!$selectedAcc) {
            return ['error' => 'No active Cash or Bank account found.'];
        }
    }

    $badgeMap = [
        'drawing'          => ['PARTNER DRAWING', 'warning', 'Confirm Partner Advance / Drawing'],
        'handover'         => ['SALES CASH HANDOVER', 'info', 'Confirm Cash Handover to Partner'],
        'cash_received'    => ['PARTNER CASH RETURNED', 'success', 'Confirm Cash Received from Partner'],
        'inter_settlement' => ['INTER-PARTNER TRANSFER', 'primary', 'Confirm Partner Settlement'],
    ];
    [$badge, $color, $confirmLabel] = $badgeMap[$txnKind];

    $rows = [
        ['label' => 'Transaction Kind', 'value' => $badge],
        ['label' => $txnKind === 'inter_settlement' ? 'From Partner' : 'Partner', 'value' => $partner['partner_name'] . ' (Bal: Rs. ' . number_format((float)$partner['current_balance'], 2) . ')'],
    ];
    if ($toPartner) {
        $rows[] = ['label' => 'To Partner', 'value' => $toPartner['partner_name'] . ' (Bal: Rs. ' . number_format((float)$toPartner['current_balance'], 2) . ')'];
    }
    $rows[] = ['label' => 'Amount', 'value' => 'Rs. ' . number_format($amount, 2)];
    if ($selectedAcc) {
        $rows[] = ['label' => 'Account', 'value' => $selectedAcc['account_name'] . ' (' . strtoupper(str_replace('_', ' ', $paymentMode)) . ')'];
    }
    $rows[] = ['label' => 'Note', 'value' => $description !== '' ? $description : 'Recorded via AI Assistant'];

    $uiPreview = ai_store_pending_action([
        'action_type'   => 'partner_txn',
        'badge'         => $badge,
        'badge_color'   => $color,
        'title'         => $toPartner ? "{$partner['partner_name']} → {$toPartner['partner_name']}" : $partner['partner_name'],
        'subtitle'      => "Date: {$txnDate}",
        'rows'          => $rows,
        'warnings'      => ['Updates Partner Khata running balance and posts the corresponding GL entry.'],
        'confirm_label' => $confirmLabel,
    ], [
        'action_type'      => 'partner_txn',
        'txn_kind'         => $txnKind,
        'partner_id'       => (int)$partner['id'],
        'partner_name'     => $partner['partner_name'],
        'to_partner_id'    => $toPartner ? (int)$toPartner['id'] : 0,
        'to_partner_name'  => $toPartner ? $toPartner['partner_name'] : '',
        'amount'           => $amount,
        'payment_mode'     => $paymentMode,
        'account_id'       => $selectedAcc ? (int)$selectedAcc['id'] : 0,
        'settlement_type'  => $settleType,
        'transaction_date' => $txnDate,
        'description'      => $description,
    ], $ctx);

    $pendingAction = $uiPreview;
    return [
        'status'       => 'ready_for_confirmation',
        'message'      => "Partner transaction preview ({$txnKind}) ready (NOT saved yet).",
        'partner_name' => $partner['partner_name'],
        'amount'       => $amount,
    ];
}

/**
 * Tool 10 (Phase 3): Prepare Warehouse Stock Adjustment Preview
 */
function ai_tool_prepare_stock_adjustment(array $args, array $ctx, ?array &$pendingAction): array {
    if (!ai_can_perform_action('stock_adjustment', $ctx)) {
        return ['error' => 'Access denied: you need AI write permission and inventory_adjust permission.'];
    }

    $reason     = clean_input((string)($args['reason'] ?? ''));
    $preset     = strtolower(trim((string)($args['audit_preset'] ?? 'physical_audit')));
    $whQuery    = trim((string)($args['warehouse_query'] ?? ''));
    $adjDate    = ai_normalize_date($args['adjustment_date'] ?? null, date('Y-m-d'));
    $itemsIn    = is_array($args['items'] ?? null) ? $args['items'] : [];

    if (!in_array($preset, ['physical_audit', 'breakage_damage', 'expired_goods', 'opening_stock'], true)) {
        $preset = 'physical_audit';
    }
    if ($reason === '') {
        $reason = match ($preset) {
            'opening_stock'   => 'Opening Stock Initialization',
            'breakage_damage' => 'Warehouse Breakage & Damage Write-off',
            'expired_goods'   => 'Expired & Spoiled Stock Write-off',
            default           => 'Physical Stock Audit Variance',
        };
    }
    if (empty($itemsIn)) {
        return ['error' => 'At least one product adjustment item is required.'];
    }

    $warehouses = db_fetch_all("SELECT id, warehouse_name FROM warehouses WHERE is_active = 1 ORDER BY id ASC");
    if (empty($warehouses)) {
        return ['error' => 'No active warehouse found.'];
    }
    $selectedWh = $warehouses[0];
    if ($whQuery !== '') {
        $wm = ai_fuzzy_match_rows($whQuery, $warehouses, ['warehouse_name'], 3, 55.0);
        if (!empty($wm)) $selectedWh = $wm[0];
    }
    $warehouseId = (int)$selectedWh['id'];

    $allProducts = db_fetch_all("
        SELECT p.*, COALESCE(u.symbol, 'Ctn') AS major_unit_symbol,
               COALESCE(sb.saleable_qty, 0) AS current_qty,
               COALESCE(sb.total_qty, 0) AS total_stock_qty
        FROM products p
        LEFT JOIN units u ON u.id = p.base_unit_id
        LEFT JOIN stock_balances sb ON sb.product_id = p.id AND sb.warehouse_id = ?
        WHERE p.is_deleted = 0 AND p.is_active = 1
        ORDER BY p.product_name ASC
    ", [$warehouseId]);

    $validItems = [];
    $previewRows = [];
    $warnings = [];
    $totalValuation = 0.0;
    $netAddVal = 0.0;
    $netSubVal = 0.0;

    foreach ($itemsIn as $idx => $row) {
        $pQuery   = trim((string)($row['product_query'] ?? ''));
        $adjType  = strtolower(trim((string)($row['adjustment_type'] ?? '')));
        $defCond  = $preset === 'breakage_damage' ? 'damaged' : ($preset === 'expired_goods' ? 'expired' : 'saleable');
        $cond     = strtolower(trim((string)($row['condition_type'] ?? $defCond)));
        $ctnQty   = max(0.0, (float)($row['cartons'] ?? 0));
        $packQty  = max(0.0, (float)($row['packs'] ?? 0));
        $pcsQty   = max(0.0, (float)($row['pieces'] ?? 0));
        $customCost = isset($row['unit_cost']) && is_numeric($row['unit_cost']) && (float)$row['unit_cost'] > 0 ? round((float)$row['unit_cost'], 6) : null;
        $rowNote  = clean_input((string)($row['remarks'] ?? $reason));

        if (!in_array($adjType, ['add', 'subtract'], true)) {
            return ['error' => "Item " . ($idx + 1) . ": adjustment_type must be 'add' or 'subtract'."];
        }
        if (!in_array($cond, ['saleable', 'damaged', 'expired'], true)) {
            $cond = 'saleable';
        }
        if ($pQuery === '' || ($ctnQty <= 0 && $packQty <= 0 && $pcsQty <= 0)) {
            return ['error' => "Item " . ($idx + 1) . " requires a product name and positive quantity (cartons, packs, or pieces)."];
        }

        $pMatches = ai_fuzzy_match_rows($pQuery, $allProducts, ['product_name', 'product_code', 'barcode'], 4, 52.0);
        if (empty($pMatches)) {
            return ['status' => 'needs_clarification', 'reason' => "No active product matched '{$pQuery}'."];
        }
        if (count($pMatches) > 1 && strcasecmp($pMatches[0]['product_name'], $pQuery) !== 0 && ((float)$pMatches[0]['_fuzzy_score'] - (float)$pMatches[1]['_fuzzy_score']) < 7.0) {
            return [
                'status'     => 'needs_clarification',
                'reason'     => "Multiple products matched '{$pQuery}'. Ask which product to adjust:",
                'candidates' => array_map(fn($p) => ['product_name' => $p['product_name'], 'sku' => $p['sku'], 'stock_pcs' => round((float)$p['current_qty'], 2)], $pMatches),
            ];
        }

        $prod = $pMatches[0];
        $ratios = get_product_packaging_ratios($prod);
        $basePieces = calculate_base_pieces($ctnQty, $packQty, $pcsQty, $ratios['packs_per_ctn'], $ratios['pcs_per_pack']);
        if ($basePieces <= 0) {
            return ['error' => "Calculated base quantity for {$prod['product_name']} must be greater than zero."];
        }
        $breakdown = breakdown_base_pieces($basePieces, $ratios['packs_per_ctn'], $ratios['pcs_per_pack'], $prod['major_unit_symbol']);
        $pcsPerCtn = max(1.0, (float)($ratios['pcs_per_ctn'] ?? 1));

        $pieceCost = $customCost !== null
            ? $customCost
            : ((float)($prod['purchase_piece_rate'] ?? 0) > 0
                ? (float)$prod['purchase_piece_rate']
                : round((float)($prod['purchase_rate'] ?? 0) / $pcsPerCtn, 6));

        $lineValue = round($basePieces * $pieceCost, 2);
        $curStockPcs = round((float)$prod['current_qty'], 2);

        if ($adjType === 'subtract' && $cond === 'saleable' && $basePieces > ($curStockPcs + 0.001)) {
            $warnings[] = "{$prod['product_name']}: subtracting {$basePieces} pcs exceeds current warehouse stock ({$curStockPcs} pcs) — stock will go negative.";
        }

        $validItems[] = [
            'product_id'      => (int)$prod['id'],
            'product_name'    => $prod['product_name'],
            'carton_qty'      => $ctnQty,
            'pack_qty'        => $packQty,
            'pcs_qty'         => $pcsQty,
            'adjustment_type' => $adjType,
            'condition_type'  => $cond,
            'quantity'        => $basePieces,
            'unit_cost'       => $pieceCost,
            'total_amount'    => $lineValue,
            'remarks'         => $rowNote,
            'breakdown_text'  => $breakdown['formatted'],
        ];

        $totalValuation += $lineValue;
        if ($adjType === 'add') {
            $netAddVal += $lineValue;
        } else {
            $netSubVal += $lineValue;
        }

        $sign = ($adjType === 'add') ? '+' : '-';
        $previewRows[] = [
            'label' => $prod['product_name'] . " ({$cond})",
            'value' => "{$sign}{$breakdown['formatted']} ({$sign}{$basePieces} pcs) • Rs. " . number_format($lineValue, 2),
        ];
    }

    $previewRows[] = ['label' => 'Total Adjustment Value', 'value' => 'Rs. ' . number_format($totalValuation, 2)];

    $isOpening = ($preset === 'opening_stock') || (stripos($reason, 'opening') !== false);
    $warnings[] = $isOpening
        ? 'Updates warehouse stock and posts Inventory Asset (1030) vs Owner Equity (3010) GL entry.'
        : 'Updates warehouse stock and posts Inventory Asset (1030) vs COGS Variance (5010) GL entry.';

    $uiPreview = ai_store_pending_action([
        'action_type'   => 'stock_adjustment',
        'badge'         => 'STOCK ADJUSTMENT',
        'badge_color'   => $netSubVal > $netAddVal ? 'danger' : 'info',
        'title'         => "{$selectedWh['warehouse_name']} — {$reason}",
        'subtitle'      => "Date: {$adjDate} • " . count($validItems) . " product(s)",
        'rows'          => $previewRows,
        'warnings'      => $warnings,
        'confirm_label' => 'Confirm & Apply Stock Adjustment',
    ], [
        'action_type'      => 'stock_adjustment',
        'warehouse_id'     => $warehouseId,
        'warehouse_name'   => $selectedWh['warehouse_name'],
        'adjustment_date'  => $adjDate,
        'audit_preset'     => $preset,
        'is_opening_stock' => $isOpening,
        'reason'           => $reason,
        'items'            => $validItems,
        'net_add_value'    => round($netAddVal, 2),
        'net_sub_value'    => round($netSubVal, 2),
        'total_valuation'  => round($totalValuation, 2),
    ], $ctx);

    $pendingAction = $uiPreview;
    return [
        'status'          => 'ready_for_confirmation',
        'message'         => 'Stock adjustment preview ready (NOT applied yet). Ask user to review quantities and click Confirm.',
        'warehouse_name'  => $selectedWh['warehouse_name'],
        'total_valuation' => round($totalValuation, 2),
    ];
}

/**
 * Tool 11 (Phase 4): Prepare Quick Create Customer / Retailer Preview
 */
function ai_tool_prepare_create_customer(array $args, array $ctx, ?array &$pendingAction): array {
    if (!ai_can_perform_action('customer_create', $ctx)) {
        return ['error' => 'Access denied: you need AI sales write permission and customers_create permission.'];
    }

    $shopName    = clean_input((string)($args['shop_name'] ?? ''));
    $areaQuery   = trim((string)($args['area_query'] ?? ''));
    $phone       = clean_input((string)($args['phone'] ?? ''));
    $ownerName   = clean_input((string)($args['owner_name'] ?? ''));
    $address     = clean_input((string)($args['address'] ?? ''));
    $bookerQuery = trim((string)($args['booker_query'] ?? ''));
    $creditLimit = max(0.0, round((float)($args['credit_limit'] ?? 0), 2));
    $creditDays  = max(0, (int)($args['credit_days'] ?? 0));
    $openingBal  = max(0.0, round((float)($args['opening_balance'] ?? 0), 2));
    $waEnabled   = array_key_exists('whatsapp_enabled', $args) ? (bool)$args['whatsapp_enabled'] : true;
    $notes       = clean_input((string)($args['notes'] ?? ''));

    if ($shopName === '' || $areaQuery === '') {
        return ['error' => 'Shop name and area/route name are required to register a customer.'];
    }
    if ($phone === '') {
        return [
            'status' => 'needs_clarification',
            'reason' => "Please ask the user for {$shopName}'s mobile / phone number before creating the customer.",
        ];
    }

    $areas = db_fetch_all("SELECT id, area_name, city FROM areas WHERE is_deleted = 0 AND is_active = 1 ORDER BY area_name ASC");
    if (empty($areas)) {
        return ['error' => 'No active Areas / Routes found in master directory.'];
    }
    $areaMatches = ai_fuzzy_match_rows($areaQuery, $areas, ['area_name', 'city'], 4, 52.0);
    if (empty($areaMatches)) {
        return [
            'status'     => 'needs_clarification',
            'reason'     => "No active area/route matched '{$areaQuery}'. Ask which area to assign:",
            'candidates' => array_map(fn($a) => ['area_name' => $a['area_name'], 'city' => $a['city']], array_slice($areas, 0, 8)),
        ];
    }
    if (count($areaMatches) > 1 && strcasecmp($areaMatches[0]['area_name'], $areaQuery) !== 0 && ((float)$areaMatches[0]['_fuzzy_score'] - (float)$areaMatches[1]['_fuzzy_score']) < 8.0) {
        return [
            'status'     => 'needs_clarification',
            'reason'     => "Multiple areas matched '{$areaQuery}'. Which area?",
            'candidates' => array_map(fn($a) => ['area_name' => $a['area_name'], 'city' => $a['city']], $areaMatches),
        ];
    }
    $area = $areaMatches[0];
    $areaId = (int)$area['id'];
    if ($address === '') {
        $address = (string)$area['area_name'] . (!empty($area['city']) ? ", {$area['city']}" : '');
    }

    // Duplicate guard matching modules/customers/create.php
    $dup = db_fetch_one("
        SELECT id, customer_code, shop_name
        FROM customers
        WHERE LOWER(shop_name) = LOWER(?) AND area_id = ? AND is_deleted = 0
        LIMIT 1
    ", [$shopName, $areaId]);
    if ($dup) {
        return ['error' => "Customer '{$dup['shop_name']}' ({$dup['customer_code']}) already exists in {$area['area_name']}."];
    }

    $booker = null;
    if ($bookerQuery !== '') {
        $bookers = db_fetch_all("SELECT id, booker_name FROM bookers WHERE is_deleted = 0 AND is_active = 1 ORDER BY booker_name ASC");
        $bm = ai_fuzzy_match_rows($bookerQuery, $bookers, ['booker_name'], 3, 55.0);
        if (empty($bm)) {
            return ['status' => 'needs_clarification', 'reason' => "No active order booker matched '{$bookerQuery}'."];
        }
        $booker = $bm[0];
    }

    // Suggest next unique customer code
    $seq = (int)db_fetch_val("SELECT COUNT(*) FROM customers") + 1;
    do {
        $customerCode = 'CUST-' . sprintf('%05d', $seq);
        $exists = (bool)db_fetch_val("SELECT 1 FROM customers WHERE customer_code = ? LIMIT 1", [$customerCode]);
        if ($exists) $seq++;
    } while ($exists);

    $waStatus = $waEnabled ? 'on' : 'off';

    $uiPreview = ai_store_pending_action([
        'action_type'   => 'customer_create',
        'badge'         => 'NEW CUSTOMER',
        'badge_color'   => 'success',
        'title'         => $shopName . ($ownerName !== '' ? " ({$ownerName})" : ''),
        'subtitle'      => "Code: {$customerCode} • Area: {$area['area_name']}",
        'rows'          => [
            ['label' => 'Shop & Owner',   'value' => $shopName . ($ownerName !== '' ? " — {$ownerName}" : '')],
            ['label' => 'Phone',          'value' => $phone],
            ['label' => 'Area / Address', 'value' => "{$area['area_name']} • {$address}"],
            ['label' => 'Order Booker',   'value' => $booker ? $booker['booker_name'] : 'Unassigned'],
            ['label' => 'Credit Limit',   'value' => 'Rs. ' . number_format($creditLimit, 2) . ($creditDays > 0 ? " ({$creditDays} days)" : '')],
            ['label' => 'Opening Bal',    'value' => 'Rs. ' . number_format($openingBal, 2)],
        ],
        'warnings'      => $openingBal > 0 ? ['Opening balance > 0 will also post an Opening Receivable Journal Entry (DR 1020 / CR 3010).'] : [],
        'confirm_label' => 'Confirm & Register Customer',
    ], [
        'action_type'      => 'customer_create',
        'customer_code'    => $customerCode,
        'shop_name'        => $shopName,
        'owner_name'       => $ownerName,
        'phone'            => $phone,
        'address'          => $address,
        'area_id'          => $areaId,
        'area_name'        => $area['area_name'],
        'booker_id'        => $booker ? (int)$booker['id'] : null,
        'credit_limit'     => $creditLimit,
        'credit_days'      => $creditDays,
        'opening_balance'  => $openingBal,
        'whatsapp_status'  => $waStatus,
        'notes'            => $notes,
    ], $ctx);

    $pendingAction = $uiPreview;
    return [
        'status'        => 'ready_for_confirmation',
        'message'       => "New customer preview for '{$shopName}' ({$customerCode}) ready (NOT saved yet).",
        'customer_code' => $customerCode,
    ];
}

/**
 * Tool 12 (Phase 4): Prepare Product Price Update Preview
 */
function ai_tool_prepare_update_product_price(array $args, array $ctx, ?array &$pendingAction): array {
    if (!ai_can_perform_action('product_price_update', $ctx)) {
        return ['error' => 'Access denied: you need AI write permission and products_bulk_prices or products_edit permission.'];
    }

    $pQuery = trim((string)($args['product_query'] ?? ''));
    if ($pQuery === '') {
        return ['error' => 'Product name or code is required.'];
    }

    $products = db_fetch_all("
        SELECT *
        FROM products
        WHERE is_deleted = 0 AND is_active = 1
        ORDER BY product_name ASC
    ");
    $matches = ai_fuzzy_match_rows($pQuery, $products, ['product_name', 'product_code', 'barcode'], 4, 52.0);
    if (empty($matches)) {
        return ['status' => 'needs_clarification', 'reason' => "No active product matched '{$pQuery}'."];
    }
    if (count($matches) > 1 && strcasecmp($matches[0]['product_name'], $pQuery) !== 0 && ((float)$matches[0]['_fuzzy_score'] - (float)$matches[1]['_fuzzy_score']) < 7.0) {
        return [
            'status'     => 'needs_clarification',
            'reason'     => "Multiple products matched '{$pQuery}'. Ask which product to update:",
            'candidates' => array_map(fn($p) => [
                'product_code' => $p['product_code'],
                'product_name' => $p['product_name'],
                'wholesale_ctn' => round((float)($p['carton_rate'] > 0 ? $p['carton_rate'] : $p['wholesale_rate']), 2),
                'retail_ctn'    => round((float)($p['retail_carton_rate'] > 0 ? $p['retail_carton_rate'] : $p['retail_rate']), 2),
            ], $matches),
        ];
    }

    $prod = $matches[0];
    $ratios = get_product_packaging_ratios($prod);
    $pcsPerCtn = max(1.0, (float)$ratios['pcs_per_ctn']);

    $inWCtn = isset($args['wholesale_carton_rate']) && is_numeric($args['wholesale_carton_rate']) ? round((float)$args['wholesale_carton_rate'], 2) : null;
    $inWPcs = isset($args['wholesale_piece_rate'])  && is_numeric($args['wholesale_piece_rate'])  ? round((float)$args['wholesale_piece_rate'], 4)  : null;
    $inRCtn = isset($args['retail_carton_rate'])    && is_numeric($args['retail_carton_rate'])    ? round((float)$args['retail_carton_rate'], 2)    : null;
    $inRPcs = isset($args['retail_piece_rate'])     && is_numeric($args['retail_piece_rate'])     ? round((float)$args['retail_piece_rate'], 4)     : null;
    $inPCtn = isset($args['purchase_carton_rate'])  && is_numeric($args['purchase_carton_rate'])  ? round((float)$args['purchase_carton_rate'], 2)  : null;
    $inPPcs = isset($args['purchase_piece_rate'])   && is_numeric($args['purchase_piece_rate'])   ? round((float)$args['purchase_piece_rate'], 4)   : null;

    if (($inWCtn ?? 0) <= 0 && ($inWPcs ?? 0) <= 0 && ($inRCtn ?? 0) <= 0 && ($inRPcs ?? 0) <= 0 && ($inPCtn ?? 0) <= 0 && ($inPPcs ?? 0) <= 0) {
        return ['error' => 'Specify at least one positive new price (wholesale, retail/MRP, or purchase rate).'];
    }

    $oldWCtn = round((float)($prod['carton_rate'] > 0 ? $prod['carton_rate'] : $prod['wholesale_rate']), 2);
    $oldWPcs = round((float)($prod['piece_rate'] > 0 ? $prod['piece_rate'] : ($oldWCtn / $pcsPerCtn)), 4);
    $oldRCtn = round((float)($prod['retail_carton_rate'] > 0 ? $prod['retail_carton_rate'] : $prod['retail_rate']), 2);
    $oldRPcs = round((float)($prod['retail_piece_rate'] > 0 ? $prod['retail_piece_rate'] : ($oldRCtn / $pcsPerCtn)), 4);
    $oldPCtn = round((float)($prod['purchase_carton_rate'] > 0 ? $prod['purchase_carton_rate'] : $prod['purchase_rate']), 2);
    $oldPPcs = round((float)($prod['purchase_piece_rate'] > 0 ? $prod['purchase_piece_rate'] : ($oldPCtn / $pcsPerCtn)), 4);

    // Sync carton <-> piece per tier when updated
    $newWCtn = $oldWCtn;
    $newWPcs = $oldWPcs;
    if (($inWCtn ?? 0) > 0 || ($inWPcs ?? 0) > 0) {
        $newWCtn = ($inWCtn ?? 0) > 0 ? $inWCtn : round($inWPcs * $pcsPerCtn, 2);
        $newWPcs = ($inWPcs ?? 0) > 0 ? $inWPcs : round($newWCtn / $pcsPerCtn, 4);
    }

    $newRCtn = $oldRCtn;
    $newRPcs = $oldRPcs;
    if (($inRCtn ?? 0) > 0 || ($inRPcs ?? 0) > 0) {
        $newRCtn = ($inRCtn ?? 0) > 0 ? $inRCtn : round($inRPcs * $pcsPerCtn, 2);
        $newRPcs = ($inRPcs ?? 0) > 0 ? $inRPcs : round($newRCtn / $pcsPerCtn, 4);
    }

    $newPCtn = $oldPCtn;
    $newPPcs = $oldPPcs;
    if (($inPCtn ?? 0) > 0 || ($inPPcs ?? 0) > 0) {
        $newPCtn = ($inPCtn ?? 0) > 0 ? $inPCtn : round($inPPcs * $pcsPerCtn, 2);
        $newPPcs = ($inPPcs ?? 0) > 0 ? $inPPcs : round($newPCtn / $pcsPerCtn, 4);
    }

    $rows = [];
    if ($newWCtn != $oldWCtn || $newWPcs != $oldWPcs) {
        $rows[] = ['label' => 'Wholesale Rate', 'value' => "Rs. {$oldWCtn} → Rs. {$newWCtn} / Ctn (Rs. {$newWPcs} / Pcs)"];
    } else {
        $rows[] = ['label' => 'Wholesale Rate', 'value' => "Unchanged (Rs. {$newWCtn} / Ctn)"];
    }
    if ($newRCtn != $oldRCtn || $newRPcs != $oldRPcs) {
        $rows[] = ['label' => 'Retail / MRP Rate', 'value' => "Rs. {$oldRCtn} → Rs. {$newRCtn} / Ctn (Rs. {$newRPcs} / Pcs)"];
    }
    if ($newPCtn != $oldPCtn || $newPPcs != $oldPPcs) {
        $rows[] = ['label' => 'Purchase Cost', 'value' => "Rs. {$oldPCtn} → Rs. {$newPCtn} / Ctn (Rs. {$newPPcs} / Pcs)"];
    }

    $warnings = [];
    if ($newWCtn > 0 && $newPCtn > 0 && $newWCtn < $newPCtn) {
        $warnings[] = "Warning: New Wholesale carton rate (Rs. {$newWCtn}) is below Purchase cost (Rs. {$newPCtn}).";
    }

    $uiPreview = ai_store_pending_action([
        'action_type'   => 'product_price_update',
        'badge'         => 'UPDATE PRICE',
        'badge_color'   => 'primary',
        'title'         => "{$prod['product_name']} ({$prod['product_code']})",
        'subtitle'      => "Packing: 1×{$ratios['packs_per_ctn']}×{$ratios['pcs_per_pack']} ({$pcsPerCtn} pcs/ctn)",
        'rows'          => $rows,
        'warnings'      => $warnings,
        'confirm_label' => 'Confirm & Save New Rates',
    ], [
        'action_type'          => 'product_price_update',
        'product_id'           => (int)$prod['id'],
        'product_name'         => $prod['product_name'],
        'carton_rate'          => $newWCtn,
        'piece_rate'           => $newWPcs,
        'purchase_carton_rate' => $newPCtn,
        'purchase_piece_rate'  => $newPPcs,
        'retail_carton_rate'   => $newRCtn,
        'retail_piece_rate'    => $newRPcs,
    ], $ctx);

    $pendingAction = $uiPreview;
    return [
        'status'       => 'ready_for_confirmation',
        'message'      => "Price update preview for '{$prod['product_name']}' ready (NOT saved yet).",
        'product_name' => $prod['product_name'],
    ];
}

/**
 * Scan live cached balance drifts vs posted ledger entries across Customers, Suppliers, Partners, and Accounts.
 */
function ai_scan_balance_drifts(string $scope = 'all', string $targetQuery = ''): array {
    $drifts = [];
    $all = ($scope === '' || $scope === 'all');

    // 1. Customers
    if ($all || $scope === 'customer_balances') {
        $rows = db_fetch_all("
            SELECT c.id, c.customer_code, c.shop_name, c.opening_balance, c.current_balance,
                   EXISTS(
                       SELECT 1 FROM journal_entry_lines oj
                       JOIN journal_entries oje ON oje.id = oj.journal_entry_id
                       WHERE oj.party_type = 'customer' AND oj.party_id = c.id
                         AND oje.reference_type = 'opening' AND oje.is_posted = 1
                   ) AS has_opening_je,
                   COALESCE((
                       SELECT SUM(jel.debit - jel.credit)
                       FROM journal_entry_lines jel
                       JOIN journal_entries je ON je.id = jel.journal_entry_id
                       WHERE jel.party_type = 'customer' AND jel.party_id = c.id AND je.is_posted = 1
                   ), 0) AS gl_net
            FROM customers c
            WHERE c.is_deleted = 0
        ");
        foreach ($rows as $r) {
            if ($targetQuery !== '' && stripos($r['shop_name'], $targetQuery) === false && stripos($r['customer_code'], $targetQuery) === false) {
                continue;
            }
            $base = empty($r['has_opening_je']) ? (float)$r['opening_balance'] : 0.0;
            $expected = round($base + (float)$r['gl_net'], 2);
            $cur = round((float)$r['current_balance'], 2);
            if (abs($cur - $expected) > 0.01) {
                $drifts[] = [
                    'entity_type' => 'customer',
                    'entity_id'   => (int)$r['id'],
                    'label'       => "Customer: {$r['shop_name']} ({$r['customer_code']})",
                    'current'     => $cur,
                    'expected'    => $expected,
                ];
            }
        }
    }

    // 2. Suppliers
    if ($all || $scope === 'supplier_balances') {
        $rows = db_fetch_all("
            SELECT s.id, s.supplier_code, s.supplier_name, s.opening_balance, s.current_balance,
                   EXISTS(
                       SELECT 1 FROM journal_entry_lines oj
                       JOIN journal_entries oje ON oje.id = oj.journal_entry_id
                       WHERE oj.party_type = 'supplier' AND oj.party_id = s.id
                         AND oje.reference_type = 'opening' AND oje.is_posted = 1
                   ) AS has_opening_je,
                   COALESCE((
                       SELECT SUM(jel.credit - jel.debit)
                       FROM journal_entry_lines jel
                       JOIN journal_entries je ON je.id = jel.journal_entry_id
                       WHERE jel.party_type = 'supplier' AND jel.party_id = s.id AND je.is_posted = 1
                   ), 0) AS gl_net
            FROM suppliers s
            WHERE s.is_deleted = 0
        ");
        foreach ($rows as $r) {
            if ($targetQuery !== '' && stripos($r['supplier_name'], $targetQuery) === false && stripos($r['supplier_code'], $targetQuery) === false) {
                continue;
            }
            $base = empty($r['has_opening_je']) ? (float)$r['opening_balance'] : 0.0;
            $expected = round($base + (float)$r['gl_net'], 2);
            $cur = round((float)$r['current_balance'], 2);
            if (abs($cur - $expected) > 0.01) {
                $drifts[] = [
                    'entity_type' => 'supplier',
                    'entity_id'   => (int)$r['id'],
                    'label'       => "Supplier: {$r['supplier_name']} ({$r['supplier_code']})",
                    'current'     => $cur,
                    'expected'    => $expected,
                ];
            }
        }
    }

    // 3. Partners
    if ($all || $scope === 'partner_balances') {
        $rows = db_fetch_all("
            SELECT p.id, p.partner_code, p.partner_name, p.current_balance,
                   COALESCE((SELECT SUM(pt.credit - pt.debit) FROM partner_transactions pt WHERE pt.partner_id = p.id), 0) AS expected_bal
            FROM partners p
            WHERE p.is_active = 1
        ");
        foreach ($rows as $r) {
            if ($targetQuery !== '' && stripos($r['partner_name'], $targetQuery) === false && stripos($r['partner_code'], $targetQuery) === false) {
                continue;
            }
            $expected = round((float)$r['expected_bal'], 2);
            $cur = round((float)$r['current_balance'], 2);
            if (abs($cur - $expected) > 0.01) {
                $drifts[] = [
                    'entity_type' => 'partner',
                    'entity_id'   => (int)$r['id'],
                    'label'       => "Partner: {$r['partner_name']} ({$r['partner_code']})",
                    'current'     => $cur,
                    'expected'    => $expected,
                ];
            }
        }
    }

    // 4. GL Accounts
    if ($all || $scope === 'account_balances') {
        $rows = db_fetch_all("
            SELECT a.id, a.account_code, a.account_name, a.account_type, a.opening_balance, a.current_balance,
                   EXISTS(
                       SELECT 1 FROM journal_entry_lines oj
                       JOIN journal_entries oje ON oje.id = oj.journal_entry_id
                       WHERE oj.account_id = a.id AND oje.reference_type = 'opening'
                         AND oje.reference_id = a.id AND oje.is_posted = 1
                   ) AS has_opening_je,
                   COALESCE((
                       SELECT SUM(jel.debit)
                       FROM journal_entry_lines jel
                       JOIN journal_entries je ON je.id = jel.journal_entry_id
                       WHERE jel.account_id = a.id AND je.is_posted = 1
                   ), 0) AS sum_dr,
                   COALESCE((
                       SELECT SUM(jel.credit)
                       FROM journal_entry_lines jel
                       JOIN journal_entries je ON je.id = jel.journal_entry_id
                       WHERE jel.account_id = a.id AND je.is_posted = 1
                   ), 0) AS sum_cr
            FROM accounts a
            WHERE a.is_active = 1
        ");
        foreach ($rows as $r) {
            if ($targetQuery !== '' && stripos($r['account_name'], $targetQuery) === false && stripos($r['account_code'], $targetQuery) === false) {
                continue;
            }
            $opening = empty($r['has_opening_je']) ? (float)$r['opening_balance'] : 0.0;
            $dr = (float)$r['sum_dr'];
            $cr = (float)$r['sum_cr'];
            $expected = in_array($r['account_type'], ['asset', 'expense'], true)
                ? round($opening + $dr - $cr, 2)
                : round($opening + $cr - $dr, 2);
            $cur = round((float)$r['current_balance'], 2);
            if (abs($cur - $expected) > 0.01) {
                $drifts[] = [
                    'entity_type' => 'account',
                    'entity_id'   => (int)$r['id'],
                    'label'       => "GL Account: {$r['account_code']} - {$r['account_name']}",
                    'current'     => $cur,
                    'expected'    => $expected,
                ];
            }
        }
    }

    return $drifts;
}

/**
 * Tool 13 (Phase 4): Prepare Audit-to-Fix 1-Click Cache Reconciliation Preview
 */
function ai_tool_prepare_audit_fix(array $args, array $ctx, ?array &$pendingAction): array {
    if (!ai_can_perform_action('audit_fix', $ctx)) {
        return ['error' => 'Access denied: you need AI write permission and accounts_view / settings_manage permission.'];
    }

    $scope       = strtolower(trim((string)($args['scope'] ?? 'all')));
    $targetQuery = trim((string)($args['target_query'] ?? ''));

    if (!in_array($scope, ['all', 'customer_balances', 'supplier_balances', 'partner_balances', 'account_balances'], true)) {
        $scope = 'all';
    }

    $drifts = ai_scan_balance_drifts($scope, $targetQuery);
    if (empty($drifts)) {
        return [
            'status'  => 'no_cache_drift',
            'message' => 'All Customer, Supplier, Partner, and Chart of Accounts cached balances already match posted journal entries accurately! No automated balance cache repair is needed.',
        ];
    }

    $previewRows = [];
    foreach (array_slice($drifts, 0, 8) as $d) {
        $previewRows[] = [
            'label' => $d['label'],
            'value' => 'Rs. ' . number_format($d['current'], 2) . ' → Rs. ' . number_format($d['expected'], 2),
        ];
    }
    if (count($drifts) > 8) {
        $previewRows[] = ['label' => 'More Items', 'value' => '+' . (count($drifts) - 8) . ' additional balance(s) to sync'];
    }

    $uiPreview = ai_store_pending_action([
        'action_type'   => 'audit_fix',
        'badge'         => 'AUDIT & RESYNC',
        'badge_color'   => 'info',
        'title'         => count($drifts) . ' Balance Cache Mismatch(es) Found',
        'subtitle'      => "Scope: {$scope}" . ($targetQuery !== '' ? " • Filter: {$targetQuery}" : ''),
        'rows'          => $previewRows,
        'warnings'      => ['Safely recalculates cached current_balance fields directly from posted General Ledger / Khata history. Does not alter or delete any vouchers.'],
        'confirm_label' => 'Confirm & Sync Balances',
    ], [
        'action_type'  => 'audit_fix',
        'scope'        => $scope,
        'target_query' => $targetQuery,
        'items'        => $drifts,
    ], $ctx);

    $pendingAction = $uiPreview;
    return [
        'status'       => 'ready_for_confirmation',
        'message'      => count($drifts) . " drifted balance(s) found and ready for 1-click resync preview.",
        'drift_count'  => count($drifts),
    ];
}

/**
 * Tool 14: Prepare Purchase Order (PO) Preview
 */
function ai_tool_prepare_purchase_order(array $args, array $ctx, ?array &$pendingAction): array {
    if (!ai_can_perform_action('purchase_order', $ctx)) {
        return ['error' => 'Access denied: you need AI write permission and purchases_create permission.'];
    }

    $supQuery   = trim((string)($args['supplier_query'] ?? ''));
    $status     = strtolower(trim((string)($args['status'] ?? 'ordered')));
    if (!in_array($status, ['draft', 'ordered'], true)) {
        $status = 'ordered';
    }
    $expDelDate = !empty($args['expected_delivery_date']) ? ai_normalize_date((string)$args['expected_delivery_date'], '') : '';
    $remarks    = clean_input((string)($args['remarks'] ?? 'Created via DMS Personalized AI'));
    $itemsIn    = is_array($args['items'] ?? null) ? $args['items'] : [];

    if (empty($itemsIn)) {
        return ['error' => 'Please specify at least one product and quantity for the Purchase Order.'];
    }

    $allProducts = db_fetch_all("
        SELECT p.*, s.supplier_name AS default_supplier_name
        FROM products p
        LEFT JOIN suppliers s ON s.id = p.supplier_id AND s.is_deleted = 0
        WHERE p.is_deleted = 0 AND p.is_active = 1
        ORDER BY p.product_name ASC
    ");
    if (empty($allProducts)) {
        return ['error' => 'No active products found in catalog.'];
    }

    $resolvedItems = [];
    $detectedSupplierIds = [];
    $grossTotal = 0.0;
    $discTotal = 0.0;
    $totalCartons = 0.0;
    $totalUnits = 0.0;
    $previewRows = [];

    foreach ($itemsIn as $idx => $row) {
        $pQuery   = trim((string)($row['product_query'] ?? ''));
        $ctnQty   = max(0.0, (float)($row['cartons'] ?? 0));
        $packQty  = max(0.0, (float)($row['packs'] ?? 0));
        $pcsQty   = max(0.0, (float)($row['pieces'] ?? 0));
        $unitMode = strtolower(trim((string)($row['unit_mode'] ?? 'ctn')));
        $rateIn   = isset($row['rate']) && is_numeric($row['rate']) && (float)$row['rate'] > 0 ? round((float)$row['rate'], 4) : null;
        $discPct  = max(0.0, min(100.0, round((float)($row['discount_percent'] ?? 0), 2)));

        if ($pQuery === '' || ($ctnQty <= 0 && $packQty <= 0 && $pcsQty <= 0)) {
            return ['error' => 'Item ' . ($idx + 1) . ' requires a product name and positive quantity (cartons, packs, or pieces).'];
        }

        $pMatches = ai_fuzzy_match_rows($pQuery, $allProducts, ['product_name', 'product_code', 'barcode'], 4, 52.0);
        if (empty($pMatches)) {
            return ['status' => 'needs_clarification', 'reason' => "No active product matched '{$pQuery}'."];
        }
        if (count($pMatches) > 1 && strcasecmp($pMatches[0]['product_name'], $pQuery) !== 0 && ((float)$pMatches[0]['_fuzzy_score'] - (float)$pMatches[1]['_fuzzy_score']) < 7.0) {
            return [
                'status'     => 'needs_clarification',
                'reason'     => "Multiple products matched '{$pQuery}'. Ask which product to include in PO:",
                'candidates' => array_map(fn($p) => ['product_code' => $p['product_code'], 'product_name' => $p['product_name'], 'supplier' => $p['default_supplier_name'] ?? ''], $pMatches),
            ];
        }

        $prod = $pMatches[0];
        if (!empty($prod['supplier_id'])) {
            $detectedSupplierIds[(int)$prod['supplier_id']] = true;
        }

        $ratios = get_product_packaging_ratios($prod);
        $packsPerCtn = $ratios['packs_per_ctn'];
        $pcsPerPack  = $ratios['pcs_per_pack'];
        $pcsPerCtn   = max(1.0, (float)$ratios['pcs_per_ctn']);

        $basePieces  = calculate_base_pieces($ctnQty, $packQty, $pcsQty, $packsPerCtn, $pcsPerPack);
        $baseCartons = calculate_carton_equivalent($ctnQty, $packQty, $pcsQty, $packsPerCtn, $pcsPerPack);

        $costCtn = (float)($prod['purchase_carton_rate'] > 0 ? $prod['purchase_carton_rate'] : $prod['purchase_rate']);
        $costPcs = (float)($prod['purchase_piece_rate'] > 0 ? $prod['purchase_piece_rate'] : ($pcsPerCtn > 0 ? round($costCtn / $pcsPerCtn, 4) : 0));
        $costPck = round($costPcs * $pcsPerPack, 4);

        if ($unitMode === 'pcs') {
            $unitId = 4;
            $itemQty = $basePieces;
            $rate = $rateIn !== null ? $rateIn : $costPcs;
            $lineGross = round($basePieces * $rate, 2);
        } elseif ($unitMode === 'pack' || $unitMode === 'pck') {
            $unitId = 3;
            $itemQty = ($ctnQty * $packsPerCtn) + $packQty + ($pcsPerPack > 0 ? ($pcsQty / $pcsPerPack) : 0);
            $rate = $rateIn !== null ? $rateIn : $costPck;
            $lineGross = round($itemQty * $rate, 2);
        } else {
            $unitId = 1;
            $itemQty = $baseCartons;
            $rate = $rateIn !== null ? $rateIn : $costCtn;
            $lineGross = round($baseCartons * $rate, 2);
        }

        $lineDisc = round(($lineGross * $discPct) / 100.0, 2);
        $lineNet  = max(0.0, round($lineGross - $lineDisc, 2));

        $grossTotal   += $lineGross;
        $discTotal    += $lineDisc;
        $totalCartons += $baseCartons;
        $totalUnits   += $basePieces;

        $qtyParts = [];
        if ($ctnQty > 0) $qtyParts[] = "{$ctnQty} Ctn";
        if ($packQty > 0) $qtyParts[] = "{$packQty} Pck";
        if ($pcsQty > 0) $qtyParts[] = "{$pcsQty} Pcs";

        $previewRows[] = [
            'label' => $prod['product_name'] . ' (' . implode(' + ', $qtyParts) . ')',
            'value' => "Rs. " . number_format($lineNet, 2) . " (@ Rs. " . number_format($rate, 2) . ")",
        ];

        $resolvedItems[] = [
            'product_id'       => (int)$prod['id'],
            'product_name'     => $prod['product_name'],
            'unit_id'          => $unitId,
            'carton_qty'       => $ctnQty,
            'pack_qty'         => $packQty,
            'pcs_qty'          => $pcsQty,
            'quantity'         => $itemQty,
            'rate'             => $rate,
            'discount_percent' => $discPct,
            'discount_amount'  => $lineDisc,
            'line_total'       => $lineNet,
        ];
    }

    $suppliers = db_fetch_all("SELECT id, supplier_code, supplier_name, company_name, current_balance FROM suppliers WHERE is_deleted = 0 AND is_active = 1 ORDER BY supplier_name ASC");
    if (empty($suppliers)) {
        return ['error' => 'No active suppliers found in directory.'];
    }

    $supplier = null;
    if ($supQuery !== '') {
        $sm = ai_fuzzy_match_rows($supQuery, $suppliers, ['supplier_name', 'company_name', 'supplier_code'], 4, 52.0);
        if (empty($sm)) {
            return ['status' => 'needs_clarification', 'reason' => "No active supplier matched '{$supQuery}'."];
        }
        if (count($sm) > 1 && strcasecmp($sm[0]['supplier_name'], $supQuery) !== 0 && ((float)$sm[0]['_fuzzy_score'] - (float)$sm[1]['_fuzzy_score']) < 8.0) {
            return [
                'status'     => 'needs_clarification',
                'reason'     => "Multiple suppliers matched '{$supQuery}'. Ask which vendor to order from:",
                'candidates' => array_map(fn($s) => ['supplier_name' => $s['supplier_name'], 'company_name' => $s['company_name']], $sm),
            ];
        }
        $supplier = $sm[0];
    } elseif (count($detectedSupplierIds) === 1) {
        $autoSupId = array_key_first($detectedSupplierIds);
        foreach ($suppliers as $s) {
            if ((int)$s['id'] === (int)$autoSupId) {
                $supplier = $s;
                break;
            }
        }
    }

    if (!$supplier) {
        return [
            'status'     => 'needs_clarification',
            'reason'     => 'Please ask the user which Supplier / Company to issue this Purchase Order for:',
            'candidates' => array_map(fn($s) => ['supplier_name' => $s['supplier_name'], 'company_name' => $s['company_name']], array_slice($suppliers, 0, 8)),
        ];
    }

    $netTotal = max(0.0, round($grossTotal - $discTotal, 2));
    $previewRows[] = ['label' => 'PO Total Net', 'value' => 'Rs. ' . number_format($netTotal, 2) . " ({$status})"];

    $uiPreview = ai_store_pending_action([
        'action_type'   => 'purchase_order',
        'badge'         => 'PURCHASE ORDER (PO)',
        'badge_color'   => 'primary',
        'title'         => "PO → {$supplier['supplier_name']}",
        'subtitle'      => "Date: " . date('Y-m-d') . " • Items: " . count($resolvedItems) . " • " . strtoupper($status),
        'rows'          => $previewRows,
        'warnings'      => ['Creates a Purchase Order only; warehouse stock & supplier payable update later when GRN is received.'],
        'confirm_label' => 'Confirm & Create Purchase Order',
    ], [
        'action_type'            => 'purchase_order',
        'supplier_id'            => (int)$supplier['id'],
        'supplier_name'          => $supplier['supplier_name'],
        'order_date'             => date('Y-m-d'),
        'expected_delivery_date' => $expDelDate !== '' ? $expDelDate : null,
        'status'                 => $status,
        'remarks'                => $remarks,
        'gross_amount'           => round($grossTotal, 2),
        'discount_amount'        => round($discTotal, 2),
        'total_cartons'          => round($totalCartons, 2),
        'total_units'            => round($totalUnits, 4),
        'net_amount'             => $netTotal,
        'items'                  => $resolvedItems,
    ], $ctx);

    $pendingAction = $uiPreview;
    return [
        'status'        => 'ready_for_confirmation',
        'message'       => "Purchase Order preview for {$supplier['supplier_name']} (Rs. " . number_format($netTotal, 2) . ") ready (NOT saved yet).",
        'supplier_name' => $supplier['supplier_name'],
        'net_amount'    => $netTotal,
    ];
}

/**
 * Tool 15: Prepare Goods Receipt Note (GRN) Preview for a Pending PO
 */
function ai_tool_prepare_goods_receipt(array $args, array $ctx, ?array &$pendingAction): array {
    if (!ai_can_perform_action('goods_receipt', $ctx)) {
        return ['error' => 'Access denied: you need AI write permission and purchases_receive permission.'];
    }

    $poQuery   = trim((string)($args['po_query'] ?? ''));
    $whQuery   = trim((string)($args['warehouse_query'] ?? ''));
    $grnDate   = ai_normalize_date($args['grn_date'] ?? null, date('Y-m-d'));
    $billNo    = clean_input((string)($args['supplier_bill_no'] ?? ''));
    $remarks   = clean_input((string)($args['remarks'] ?? 'Received via DMS Personalized AI'));

    if ($poQuery === '') {
        return ['error' => 'Purchase Order number (PUR-...) or supplier name is required.'];
    }

    $pos = db_fetch_all("
        SELECT po.*, s.supplier_name, s.supplier_code
        FROM purchase_orders po
        JOIN suppliers s ON s.id = po.supplier_id
        WHERE po.status IN ('ordered', 'partially_received')
        ORDER BY po.id DESC
        LIMIT 60
    ");
    if (empty($pos)) {
        return ['error' => 'There are no open Purchase Orders (status: ordered / partially_received) awaiting Goods Receiving right now.'];
    }

    $matches = ai_fuzzy_match_rows($poQuery, $pos, ['purchase_number', 'supplier_name', 'supplier_code'], 4, 50.0);
    if (empty($matches)) {
        return [
            'status'     => 'needs_clarification',
            'reason'     => "No pending PO matched '{$poQuery}'. Available open POs:",
            'candidates' => array_map(fn($p) => ['purchase_number' => $p['purchase_number'], 'supplier_name' => $p['supplier_name'], 'net_amount' => round((float)$p['net_amount'], 2)], array_slice($pos, 0, 6)),
        ];
    }
    if (count($matches) > 1 && stripos($matches[0]['purchase_number'], $poQuery) === false && ((float)$matches[0]['_fuzzy_score'] - (float)$matches[1]['_fuzzy_score']) < 8.0) {
        return [
            'status'     => 'needs_clarification',
            'reason'     => "Multiple open POs matched '{$poQuery}'. Which PO # is being received?",
            'candidates' => array_map(fn($p) => ['purchase_number' => $p['purchase_number'], 'supplier_name' => $p['supplier_name'], 'net_amount' => round((float)$p['net_amount'], 2)], $matches),
        ];
    }
    $po = $matches[0];

    $poItems = db_fetch_all("
        SELECT poi.*, p.product_code, p.product_name, p.base_unit_id, p.carton_qty, p.pack_qty
        FROM purchase_order_items poi
        JOIN products p ON p.id = poi.product_id
        WHERE poi.purchase_order_id = ? AND poi.quantity > poi.received_quantity
    ", [(int)$po['id']]);
    if (empty($poItems)) {
        return ['error' => "PO #{$po['purchase_number']} has no remaining unreceived item quantities."];
    }

    $warehouses = db_fetch_all("SELECT id, warehouse_name FROM warehouses WHERE is_active = 1 ORDER BY id ASC");
    if (empty($warehouses)) {
        return ['error' => 'No active warehouse found.'];
    }
    $selectedWh = $warehouses[0];
    if ($whQuery !== '') {
        $wm = ai_fuzzy_match_rows($whQuery, $warehouses, ['warehouse_name'], 3, 55.0);
        if (!empty($wm)) $selectedWh = $wm[0];
    }

    $validItems = [];
    $totalAmt = 0.0;
    $previewRows = [];

    foreach ($poItems as $pi) {
        $remQty = round((float)$pi['quantity'] - (float)$pi['received_quantity'], 4);
        if ($remQty <= 0.0001) continue;

        $ratios = get_product_packaging_ratios($pi);
        $unitId = (int)$pi['unit_id'];
        // Convert remaining item qty to cartons + base pieces cleanly
        if ($unitId === 4) { // pcs
            $basePieces = $remQty;
            $equivCartons = $ratios['pcs_per_ctn'] > 0 ? round($basePieces / $ratios['pcs_per_ctn'], 6) : $basePieces;
            $unitRateCtn = round((float)$pi['rate'] * $ratios['pcs_per_ctn'], 4);
        } elseif ($unitId === 3) { // pack
            $basePieces = $remQty * $ratios['pcs_per_pack'];
            $equivCartons = $ratios['packs_per_ctn'] > 0 ? round($remQty / $ratios['packs_per_ctn'], 6) : $remQty;
            $unitRateCtn = round((float)$pi['rate'] * $ratios['packs_per_ctn'], 4);
        } else {
            $equivCartons = $remQty;
            $basePieces = round($remQty * $ratios['pcs_per_ctn'], 4);
            $unitRateCtn = (float)$pi['rate'];
        }

        $bk = breakdown_base_pieces($basePieces, $ratios['packs_per_ctn'], $ratios['pcs_per_pack']);
        $lineTotal = round($remQty * (float)$pi['rate'] * (1 - ((float)$pi['discount_percent'] / 100.0)), 2);
        $totalAmt += $lineTotal;

        $previewRows[] = [
            'label' => $pi['product_name'],
            'value' => "+{$bk['formatted']} • Rs. " . number_format($lineTotal, 2),
        ];

        $validItems[] = [
            'product_id'   => (int)$pi['product_id'],
            'unit_id'      => (int)$pi['base_unit_id'],
            'carton_qty'   => $bk['cartons'],
            'pack_qty'     => $bk['packs'],
            'pcs_qty'      => $bk['pieces'],
            'ordered_qty'  => $remQty,
            'received_qty' => $remQty,
            'equiv_ctns'   => $equivCartons,
            'base_pieces'  => $basePieces,
            'unit_rate'    => $unitRateCtn,
            'line_total'   => $lineTotal,
        ];
    }

    $totalAmt = round($totalAmt, 2);
    $previewRows[] = ['label' => 'Receiving Total', 'value' => 'Rs. ' . number_format($totalAmt, 2) . " → {$selectedWh['warehouse_name']}"];

    $uiPreview = ai_store_pending_action([
        'action_type'   => 'goods_receipt',
        'badge'         => 'RECEIVE GRN',
        'badge_color'   => 'success',
        'title'         => "GRN for {$po['purchase_number']} — {$po['supplier_name']}",
        'subtitle'      => "Date: {$grnDate} • Warehouse: {$selectedWh['warehouse_name']}",
        'rows'          => $previewRows,
        'warnings'      => ['Adds physical stock to warehouse, marks PO Received, increases Supplier Payable, and posts Inventory (1030) / AP (2010) GL.'],
        'confirm_label' => 'Confirm & Post Goods Receipt (GRN)',
    ], [
        'action_type'      => 'goods_receipt',
        'po_id'            => (int)$po['id'],
        'purchase_number'  => $po['purchase_number'],
        'supplier_id'      => (int)$po['supplier_id'],
        'supplier_name'    => $po['supplier_name'],
        'warehouse_id'     => (int)$selectedWh['id'],
        'grn_date'         => $grnDate,
        'supplier_bill_no' => $billNo,
        'remarks'          => $remarks,
        'total_amount'     => $totalAmt,
        'items'            => $validItems,
    ], $ctx);

    $pendingAction = $uiPreview;
    return [
        'status'          => 'ready_for_confirmation',
        'message'         => "GRN preview for PO #{$po['purchase_number']} (Rs. " . number_format($totalAmt, 2) . ") ready (NOT posted yet).",
        'purchase_number' => $po['purchase_number'],
        'total_amount'    => $totalAmt,
    ];
}

/**
 * Tool 16: Prepare Load Sheet Create / Issue / Cancel Preview
 */
function ai_tool_prepare_load_sheet(array $args, array $ctx, ?array &$pendingAction): array {
    $mode         = strtolower(trim((string)($args['mode'] ?? 'create_issue')));
    $loadQuery    = trim((string)($args['load_query'] ?? ''));
    $salesmanQ    = trim((string)($args['salesman_query'] ?? ''));
    $orderQueries = is_array($args['order_queries'] ?? null) ? $args['order_queries'] : [];
    $whQuery      = trim((string)($args['warehouse_query'] ?? ''));
    $delDate      = ai_normalize_date($args['delivery_date'] ?? null, date('Y-m-d'));
    $remarks      = clean_input((string)($args['remarks'] ?? 'Managed via DMS Personalized AI'));

    if (!in_array($mode, ['create_draft', 'create_issue', 'issue_existing', 'cancel'], true)) {
        return ['error' => "mode must be one of: create_issue, create_draft, issue_existing, cancel."];
    }
    if (!ai_can_perform_action('load_sheet', $ctx, $mode)) {
        return ['error' => "Access denied: missing AI write permission or native load sheet permission for '{$mode}'."];
    }

    if ($mode === 'issue_existing' || $mode === 'cancel') {
        if ($loadQuery === '') {
            return ['error' => 'Load Sheet number (LOAD-...) or salesman name is required.'];
        }
        $allowedStatuses = ($mode === 'issue_existing') ? "('draft')" : "('draft','issued')";
        $pool = db_fetch_all("
            SELECT ls.*, s.salesman_name, w.warehouse_name
            FROM load_sheets ls
            LEFT JOIN salesmen s ON s.id = ls.salesman_id
            LEFT JOIN warehouses w ON w.id = ls.warehouse_id
            WHERE ls.status IN {$allowedStatuses}
            ORDER BY ls.id DESC LIMIT 40
        ");
        if (empty($pool)) {
            return ['error' => $mode === 'issue_existing' ? 'No draft load sheets available to issue.' : 'No active draft/issued load sheets eligible for cancellation.'];
        }
        $matches = ai_fuzzy_match_rows($loadQuery, $pool, ['load_number', 'salesman_name'], 4, 50.0);
        if (empty($matches)) {
            return ['status' => 'needs_clarification', 'reason' => "No eligible Load Sheet matched '{$loadQuery}'."];
        }
        $ls = $matches[0];
        if ($mode === 'cancel') {
            $settledCnt = (int)db_fetch_val("SELECT COUNT(*) FROM sales_invoices WHERE load_sheet_id = ? AND status = 'settled'", [(int)$ls['id']]);
            if ($settledCnt > 0) {
                return ['error' => "Load Sheet #{$ls['load_number']} has {$settledCnt} settled invoice(s) and cannot be cancelled."];
            }
        } else {
            // Check warehouse stock for issue_existing
            $lsItems = db_fetch_all("
                SELECT lsi.required_qty, lsi.product_id, p.product_name, COALESCE(sb.saleable_qty, 0) AS avail
                FROM load_sheet_items lsi
                JOIN products p ON p.id = lsi.product_id
                LEFT JOIN stock_balances sb ON sb.product_id = lsi.product_id AND sb.warehouse_id = ?
                WHERE lsi.load_sheet_id = ?
            ", [(int)$ls['warehouse_id'], (int)$ls['id']]);
            foreach ($lsItems as $li) {
                if ((float)$li['avail'] < (float)$li['required_qty']) {
                    return ['error' => "Insufficient stock to issue #{$ls['load_number']}: {$li['product_name']} needs {$li['required_qty']} pcs, available {$li['avail']} pcs."];
                }
            }
        }

        $isCancel = ($mode === 'cancel');
        $uiPreview = ai_store_pending_action([
            'action_type'   => 'load_sheet',
            'badge'         => $isCancel ? 'CANCEL LOAD SHEET' : 'ISSUE LOAD SHEET',
            'badge_color'   => $isCancel ? 'danger' : 'success',
            'title'         => "{$ls['load_number']} — " . ($ls['salesman_name'] ?: 'Salesman'),
            'subtitle'      => "Date: {$ls['delivery_date']} • Orders: {$ls['total_orders']} • Current: " . strtoupper($ls['status']),
            'rows'          => [
                ['label' => 'Action',     'value' => $isCancel ? 'Cancel Load Sheet & Restore Orders' : 'Dispatch Stock & Generate Bills'],
                ['label' => 'Total Value','value' => 'Rs. ' . number_format((float)$ls['total_amount'], 2)],
                ['label' => 'Warehouse',  'value' => $ls['warehouse_name'] ?: 'Main Warehouse'],
            ],
            'warnings'      => $isCancel
                ? ['Restores linked orders back to CONFIRMED, cancels unsettled auto-invoices, and returns dispatched stock to warehouse.']
                : ['Deducts stock from warehouse, marks orders LOADED, and generates Sales Invoices.'],
            'confirm_label' => $isCancel ? 'Confirm Cancel Load Sheet' : 'Confirm & Issue Load Sheet',
        ], [
            'action_type'   => 'load_sheet',
            'mode'          => $mode,
            'load_sheet_id' => (int)$ls['id'],
            'load_number'   => $ls['load_number'],
            'remarks'       => $remarks,
        ], $ctx);

        $pendingAction = $uiPreview;
        return ['status' => 'ready_for_confirmation', 'message' => "Load Sheet #{$ls['load_number']} preview ready.", 'load_number' => $ls['load_number']];
    }

    // Create Draft or Create & Issue
    if ($salesmanQ === '') {
        return ['status' => 'needs_clarification', 'reason' => 'Please ask which Delivery Salesman should be assigned to this Load Sheet.'];
    }
    $salesmen = db_fetch_all("SELECT id, salesman_name, employee_code FROM salesmen WHERE is_active = 1 AND is_deleted = 0 ORDER BY salesman_name ASC");
    $smMatches = ai_fuzzy_match_rows($salesmanQ, $salesmen, ['salesman_name', 'employee_code'], 4, 52.0);
    if (empty($smMatches)) {
        return ['status' => 'needs_clarification', 'reason' => "No active salesman matched '{$salesmanQ}'."];
    }
    $salesman = $smMatches[0];

    $warehouses = db_fetch_all("SELECT id, warehouse_name FROM warehouses WHERE is_active = 1 ORDER BY id ASC");
    $selectedWh = $warehouses[0] ?? ['id' => 1, 'warehouse_name' => 'Main Warehouse'];
    if ($whQuery !== '' && !empty($warehouses)) {
        $wm = ai_fuzzy_match_rows($whQuery, $warehouses, ['warehouse_name'], 3, 55.0);
        if (!empty($wm)) $selectedWh = $wm[0];
    }
    $warehouseId = (int)$selectedWh['id'];

    $confirmedPool = db_fetch_all("
        SELECT o.id, o.order_number, o.order_date, o.net_amount, c.shop_name
        FROM orders o
        JOIN customers c ON c.id = o.customer_id
        WHERE o.status = 'confirmed'
          AND NOT EXISTS (SELECT 1 FROM load_sheet_orders lso JOIN load_sheets ls ON ls.id = lso.load_sheet_id WHERE lso.order_id = o.id AND ls.status != 'cancelled')
        ORDER BY o.order_number ASC
        LIMIT 80
    ");
    if (empty($confirmedPool)) {
        return ['error' => 'There are no unassigned Confirmed orders waiting to be loaded right now.'];
    }

    $selectedOrderIds = [];
    $selectedOrderNums = [];
    if (!empty($orderQueries)) {
        foreach ($orderQueries as $oq) {
            $oq = trim((string)$oq);
            if ($oq === '') continue;
            $om = ai_fuzzy_match_rows($oq, $confirmedPool, ['order_number', 'shop_name'], 3, 52.0);
            if (empty($om)) {
                return ['status' => 'needs_clarification', 'reason' => "No unassigned Confirmed order matched '{$oq}'."];
            }
            $oid = (int)$om[0]['id'];
            if (!in_array($oid, $selectedOrderIds, true)) {
                $selectedOrderIds[] = $oid;
                $selectedOrderNums[] = $om[0]['order_number'];
            }
        }
    } else {
        foreach ($confirmedPool as $co) {
            $selectedOrderIds[] = (int)$co['id'];
            $selectedOrderNums[] = $co['order_number'];
        }
    }
    if (empty($selectedOrderIds)) {
        return ['error' => 'No valid confirmed orders selected for load sheet.'];
    }

    // Aggregate items & validate strict warehouse stock
    $ph = implode(',', array_fill(0, count($selectedOrderIds), '?'));
    $oItems = db_fetch_all("
        SELECT oi.product_id, p.product_name, p.base_unit_id, SUM(oi.quantity) AS req_qty, SUM(oi.line_total) AS tot_amt
        FROM order_items oi
        JOIN products p ON p.id = oi.product_id
        WHERE oi.order_id IN ({$ph})
        GROUP BY oi.product_id
    ", $selectedOrderIds);
    foreach ($oItems as $oi) {
        $avail = (float)(db_fetch_val("SELECT saleable_qty FROM stock_balances WHERE warehouse_id = ? AND product_id = ?", [$warehouseId, (int)$oi['product_id']]) ?: 0);
        if ($avail < (float)$oi['req_qty']) {
            return ['error' => "Insufficient warehouse stock for {$oi['product_name']}: requires {$oi['req_qty']} pcs, available {$avail} pcs."];
        }
    }

    $totAmt = array_sum(array_map(fn($o) => in_array((int)$o['id'], $selectedOrderIds, true) ? (float)$o['net_amount'] : 0.0, $confirmedPool));
    $isIssue = ($mode === 'create_issue');

    $uiPreview = ai_store_pending_action([
        'action_type'   => 'load_sheet',
        'badge'         => $isIssue ? 'DISPATCH LOAD SHEET' : 'DRAFT LOAD SHEET',
        'badge_color'   => $isIssue ? 'primary' : 'info',
        'title'         => "Load for {$salesman['salesman_name']} (" . count($selectedOrderIds) . " Orders)",
        'subtitle'      => "Delivery: {$delDate} • Warehouse: {$selectedWh['warehouse_name']}",
        'rows'          => [
            ['label' => 'Orders',      'value' => implode(', ', array_slice($selectedOrderNums, 0, 5)) . (count($selectedOrderNums) > 5 ? ' +' . (count($selectedOrderNums) - 5) . ' more' : '')],
            ['label' => 'Load Value',  'value' => 'Rs. ' . number_format($totAmt, 2)],
            ['label' => 'Action Mode', 'value' => $isIssue ? 'Create, Dispatch Stock & Issue Invoices' : 'Save Draft Only'],
        ],
        'warnings'      => $isIssue ? ['Deducts stock from warehouse, marks orders LOADED, and generates Sales Invoices automatically.'] : [],
        'confirm_label' => $isIssue ? 'Confirm & Dispatch Load Sheet' : 'Confirm & Save Draft Load Sheet',
    ], [
        'action_type'   => 'load_sheet',
        'mode'          => $mode,
        'salesman_id'   => (int)$salesman['id'],
        'salesman_name' => $salesman['salesman_name'],
        'warehouse_id'  => $warehouseId,
        'delivery_date' => $delDate,
        'order_ids'     => $selectedOrderIds,
        'total_amount'  => round($totAmt, 2),
        'remarks'       => $remarks,
    ], $ctx);

    $pendingAction = $uiPreview;
    return [
        'status'      => 'ready_for_confirmation',
        'message'     => "Load Sheet preview for {$salesman['salesman_name']} (" . count($selectedOrderIds) . " orders) ready.",
        'orders_count'=> count($selectedOrderIds),
    ];
}

/**
 * Tool 17: Prepare Cancel Unsettled Invoice Preview
 */
function ai_tool_prepare_cancel_invoice(array $args, array $ctx, ?array &$pendingAction): array {
    if (!ai_can_perform_action('invoice_cancel', $ctx)) {
        return ['error' => 'Access denied: you need AI sales write permission and invoices_cancel permission.'];
    }

    $invQuery = trim((string)($args['invoice_query'] ?? ''));
    $reason   = clean_input((string)($args['reason'] ?? 'Cancelled via DMS Personalized AI'));
    if ($invQuery === '') {
        return ['error' => 'Invoice number or shop name is required.'];
    }

    $rows = ai_resolve_invoice_match($invQuery, true);
    if (empty($rows)) {
        return ['status' => 'needs_clarification', 'reason' => "No active invoice matched '{$invQuery}'."];
    }
    $inv = $rows[0];
    if ($inv['status'] === 'settled') {
        return ['error' => "Invoice #{$inv['invoice_number']} is already settled and cannot be cancelled directly. Use Sales Return or Reopen (if eligible) instead."];
    }
    if ((float)$inv['paid_amount'] > 0.01 || (float)$inv['return_amount'] > 0.01) {
        return ['error' => "Invoice #{$inv['invoice_number']} has recorded cash receipts or returns and cannot be cancelled directly."];
    }

    $isDirect = empty($inv['load_sheet_id']);
    $uiPreview = ai_store_pending_action([
        'action_type'   => 'invoice_cancel',
        'badge'         => 'CANCEL INVOICE',
        'badge_color'   => 'danger',
        'title'         => "Cancel #{$inv['invoice_number']} — {$inv['shop_name']}",
        'subtitle'      => "Date: {$inv['invoice_date']} • Net: Rs. " . number_format((float)$inv['net_amount'], 2),
        'rows'          => [
            ['label' => 'Bill Type',      'value' => $isDirect ? 'Direct Sales Invoice' : "Load Sheet Invoice (#{$inv['load_sheet_id']})"],
            ['label' => 'Current Status', 'value' => strtoupper($inv['status'])],
            ['label' => 'Cancel Reason',  'value' => $reason],
        ],
        'warnings'      => ['Cancelling marks the invoice VOID, deletes its invoice GL vouchers, and' . ($isDirect ? ' restores billed stock back to warehouse.' : ' updates customer ledger balance.')],
        'confirm_label' => 'Confirm Cancel Invoice',
    ], [
        'action_type'    => 'invoice_cancel',
        'invoice_id'     => (int)$inv['id'],
        'invoice_number' => $inv['invoice_number'],
        'reason'         => $reason,
    ], $ctx);

    $pendingAction = $uiPreview;
    return [
        'status'         => 'ready_for_confirmation',
        'message'        => "Invoice cancellation preview for #{$inv['invoice_number']} ready (NOT cancelled yet).",
        'invoice_number' => $inv['invoice_number'],
    ];
}

/**
 * Tool 18: Prepare Sales Return / Credit Note Preview
 */
function ai_tool_prepare_sales_return(array $args, array $ctx, ?array &$pendingAction): array {
    if (!ai_can_perform_action('sales_return', $ctx)) {
        return ['error' => 'Access denied: you need AI sales write permission and returns_create permission.'];
    }

    $custQuery = trim((string)($args['customer_query'] ?? ''));
    $invQuery  = trim((string)($args['invoice_query'] ?? ''));
    $defCond   = strtolower(trim((string)($args['condition_type'] ?? 'saleable')));
    if (!in_array($defCond, ['saleable', 'damaged', 'expired'], true)) $defCond = 'saleable';
    $retDate   = ai_normalize_date($args['return_date'] ?? null, date('Y-m-d'));
    $reason    = clean_input((string)($args['reason'] ?? 'Market return via DMS Personalized AI'));
    $itemsIn   = is_array($args['items'] ?? null) ? $args['items'] : [];

    if ($custQuery === '' || empty($itemsIn)) {
        return ['error' => 'Customer/shop name and returned product items are required.'];
    }

    $customers = db_fetch_all("SELECT id, customer_code, shop_name, owner_name, current_balance FROM customers WHERE is_deleted = 0 AND is_active = 1");
    $cm = ai_fuzzy_match_rows($custQuery, $customers, ['shop_name', 'owner_name', 'customer_code'], 4, 52.0);
    if (empty($cm)) {
        return ['status' => 'needs_clarification', 'reason' => "No active customer matched '{$custQuery}'."];
    }
    if (count($cm) > 1 && strcasecmp($cm[0]['shop_name'], $custQuery) !== 0 && ((float)$cm[0]['_fuzzy_score'] - (float)$cm[1]['_fuzzy_score']) < 8.0) {
        return [
            'status'     => 'needs_clarification',
            'reason'     => "Multiple customers matched '{$custQuery}'. Which shop?",
            'candidates' => array_map(fn($c) => ['shop_name' => $c['shop_name'], 'customer_code' => $c['customer_code']], $cm),
        ];
    }
    $cust = $cm[0];
    $customerId = (int)$cust['id'];

    $invoice = null;
    if ($invQuery !== '') {
        $invs = ai_resolve_invoice_match($invQuery, false);
        foreach ($invs as $candidate) {
            if ((int)$candidate['customer_id'] === $customerId) {
                $invoice = $candidate;
                break;
            }
        }
        if (!$invoice && !empty($invs)) {
            $invoice = $invs[0];
        }
        if (!$invoice) {
            return ['status' => 'needs_clarification', 'reason' => "No active invoice matched '{$invQuery}' for return."];
        }
    }

    $allProducts = db_fetch_all("SELECT * FROM products WHERE is_deleted = 0 AND is_active = 1 ORDER BY product_name ASC");
    $validItems = [];
    $previewRows = [];
    $totalAmt = 0.0;

    foreach ($itemsIn as $idx => $row) {
        $pQuery   = trim((string)($row['product_query'] ?? ''));
        $ctnQty   = max(0.0, (float)($row['cartons'] ?? 0));
        $packQty  = max(0.0, (float)($row['packs'] ?? 0));
        $pcsQty   = max(0.0, (float)($row['pieces'] ?? 0));
        $unitMode = strtolower(trim((string)($row['unit_mode'] ?? 'ctn')));
        $rateIn   = isset($row['rate']) && is_numeric($row['rate']) && (float)$row['rate'] > 0 ? round((float)$row['rate'], 4) : null;
        $cond     = strtolower(trim((string)($row['condition_type'] ?? $defCond)));
        if (!in_array($cond, ['saleable', 'damaged', 'expired'], true)) $cond = $defCond;

        if ($pQuery === '' || ($ctnQty <= 0 && $packQty <= 0 && $pcsQty <= 0)) {
            return ['error' => 'Return item ' . ($idx + 1) . ' requires a product and positive quantity.'];
        }
        $pm = ai_fuzzy_match_rows($pQuery, $allProducts, ['product_name', 'product_code', 'barcode'], 4, 52.0);
        if (empty($pm)) {
            return ['status' => 'needs_clarification', 'reason' => "No active product matched '{$pQuery}'."];
        }
        $prod = $pm[0];
        $ratios = get_product_packaging_ratios($prod);
        $packsPerCtn = $ratios['packs_per_ctn'];
        $pcsPerPack  = $ratios['pcs_per_pack'];
        $pcsPerCtn   = max(1.0, (float)$ratios['pcs_per_ctn']);

        $basePieces   = calculate_base_pieces($ctnQty, $packQty, $pcsQty, $packsPerCtn, $pcsPerPack);
        $equivCartons = calculate_carton_equivalent($ctnQty, $packQty, $pcsQty, $packsPerCtn, $pcsPerPack);

        $wsCtn = (float)($prod['carton_rate'] > 0 ? $prod['carton_rate'] : $prod['wholesale_rate']);
        $wsPcs = (float)($prod['piece_rate'] > 0 ? $prod['piece_rate'] : ($pcsPerCtn > 0 ? round($wsCtn / $pcsPerCtn, 4) : 0));
        $wsPck = round($wsPcs * $pcsPerPack, 4);

        if ($unitMode === 'pcs') {
            $unitId = 4;
            $itemQty = $basePieces;
            $rate = $rateIn !== null ? $rateIn : $wsPcs;
            $lineAmt = round($basePieces * $rate, 2);
        } elseif ($unitMode === 'pack' || $unitMode === 'pck') {
            $unitId = 3;
            $itemQty = ($ctnQty * $packsPerCtn) + $packQty + ($pcsPerPack > 0 ? ($pcsQty / $pcsPerPack) : 0);
            $rate = $rateIn !== null ? $rateIn : $wsPck;
            $lineAmt = round($itemQty * $rate, 2);
        } else {
            $unitId = 1;
            $itemQty = $equivCartons;
            $rate = $rateIn !== null ? $rateIn : $wsCtn;
            $lineAmt = round($equivCartons * $rate, 2);
        }

        $totalAmt += $lineAmt;
        $bk = breakdown_base_pieces($basePieces, $packsPerCtn, $pcsPerPack);
        $previewRows[] = [
            'label' => $prod['product_name'] . " ({$cond})",
            'value' => "+{$bk['formatted']} • Rs. " . number_format($lineAmt, 2),
        ];

        $validItems[] = [
            'product_id'     => (int)$prod['id'],
            'product_name'   => $prod['product_name'],
            'unit_id'        => $unitId,
            'carton_qty'     => $ctnQty,
            'pack_qty'       => $packQty,
            'pcs_qty'        => $pcsQty,
            'quantity'       => $itemQty,
            'base_pieces'    => $basePieces,
            'rate'           => $rate,
            'amount'         => $lineAmt,
            'condition_type' => $cond,
            'reason'         => $reason,
        ];
    }

    $totalAmt = round($totalAmt, 2);
    $previewRows[] = ['label' => 'Credit Note Total', 'value' => 'Rs. ' . number_format($totalAmt, 2)];

    $uiPreview = ai_store_pending_action([
        'action_type'   => 'sales_return',
        'badge'         => 'SALES RETURN',
        'badge_color'   => 'warning',
        'title'         => "Return from {$cust['shop_name']}" . ($invoice ? " (#{$invoice['invoice_number']})" : ''),
        'subtitle'      => "Date: {$retDate} • Condition: " . strtoupper($defCond),
        'rows'          => $previewRows,
        'warnings'      => ['Restocks returned units into warehouse (' . $defCond . '), posts Sales Return GL (4030 / 1020), and lowers customer udhaar.'],
        'confirm_label' => 'Confirm & Save Sales Return',
    ], [
        'action_type'    => 'sales_return',
        'customer_id'    => $customerId,
        'shop_name'      => $cust['shop_name'],
        'invoice_id'     => $invoice ? (int)$invoice['id'] : null,
        'invoice_number' => $invoice ? $invoice['invoice_number'] : null,
        'return_date'    => $retDate,
        'condition_type' => $defCond,
        'reason'         => $reason,
        'total_amount'   => $totalAmt,
        'items'          => $validItems,
    ], $ctx);

    $pendingAction = $uiPreview;
    return [
        'status'       => 'ready_for_confirmation',
        'message'      => "Sales return preview for {$cust['shop_name']} (Rs. " . number_format($totalAmt, 2) . ") ready (NOT saved yet).",
        'total_amount' => $totalAmt,
    ];
}

/**
 * Tool 19: Prepare Quick Create Supplier / Vendor Preview
 */
function ai_tool_prepare_create_supplier(array $args, array $ctx, ?array &$pendingAction): array {
    if (!ai_can_perform_action('supplier_create', $ctx)) {
        return ['error' => 'Access denied: you need AI write permission and suppliers_create permission.'];
    }

    $supName       = clean_input((string)($args['supplier_name'] ?? ''));
    $phone         = clean_input((string)($args['phone'] ?? ''));
    $companyName   = clean_input((string)($args['company_name'] ?? ''));
    $contactPerson = clean_input((string)($args['contact_person'] ?? ''));
    $city          = clean_input((string)($args['city'] ?? ''));
    $address       = clean_input((string)($args['address'] ?? ''));
    $openingBal    = max(0.0, round((float)($args['opening_balance'] ?? 0), 2));
    $notes         = clean_input((string)($args['notes'] ?? ''));

    if ($supName === '') {
        return ['error' => 'Supplier / vendor name is required.'];
    }
    if ($phone === '') {
        return ['status' => 'needs_clarification', 'reason' => "Please ask the user for {$supName}'s phone number before creating the supplier."];
    }

    $dup = db_fetch_one("SELECT id, supplier_code, supplier_name FROM suppliers WHERE LOWER(supplier_name) = LOWER(?) AND is_deleted = 0 LIMIT 1", [$supName]);
    if ($dup) {
        return ['error' => "Supplier '{$dup['supplier_name']}' ({$dup['supplier_code']}) already exists."];
    }

    $seq = (int)db_fetch_val("SELECT COUNT(*) FROM suppliers") + 1;
    do {
        $supCode = 'SUP-' . sprintf('%05d', $seq);
        $exists = (bool)db_fetch_val("SELECT 1 FROM suppliers WHERE supplier_code = ? LIMIT 1", [$supCode]);
        if ($exists) $seq++;
    } while ($exists);

    $uiPreview = ai_store_pending_action([
        'action_type'   => 'supplier_create',
        'badge'         => 'NEW SUPPLIER',
        'badge_color'   => 'success',
        'title'         => $supName . ($companyName !== '' ? " ({$companyName})" : ''),
        'subtitle'      => "Code: {$supCode} • Phone: {$phone}",
        'rows'          => [
            ['label' => 'Supplier Name',   'value' => $supName],
            ['label' => 'Company / Rep',   'value' => ($companyName ?: '—') . ($contactPerson !== '' ? " ({$contactPerson})" : '')],
            ['label' => 'City / Address',  'value' => ($city ?: '—') . ($address !== '' ? " • {$address}" : '')],
            ['label' => 'Opening Payable', 'value' => 'Rs. ' . number_format($openingBal, 2)],
        ],
        'warnings'      => $openingBal > 0 ? ['Opening balance > 0 will post an Opening Payable Journal Entry (DR 3010 / CR 2010).'] : [],
        'confirm_label' => 'Confirm & Register Supplier',
    ], [
        'action_type'     => 'supplier_create',
        'supplier_code'   => $supCode,
        'supplier_name'   => $supName,
        'company_name'    => $companyName,
        'contact_person'  => $contactPerson,
        'phone'           => $phone,
        'city'            => $city,
        'address'         => $address,
        'opening_balance' => $openingBal,
        'notes'           => $notes,
    ], $ctx);

    $pendingAction = $uiPreview;
    return [
        'status'        => 'ready_for_confirmation',
        'message'       => "New supplier preview for '{$supName}' ({$supCode}) ready (NOT saved yet).",
        'supplier_code' => $supCode,
    ];
}

/**
 * Atomically commit a verified server-stored pending action AFTER explicit user Confirm click.
 */
function ai_execute_confirmed_action(string $actionToken, array $ctx): array {
    if (!ai_write_actions_enabled()) {
        throw new Exception('AI Write Actions are currently disabled in System Settings or System Features.');
    }
    if (session_status() !== PHP_SESSION_ACTIVE || empty($_SESSION['ai_pending_actions'][$actionToken])) {
        throw new Exception('Action confirmation expired or invalid. Please ask the assistant to prepare it again.');
    }

    $payload = $_SESSION['ai_pending_actions'][$actionToken];
    if ((int)($payload['user_id'] ?? 0) !== (int)$ctx['user_id']) {
        throw new Exception('Action ownership mismatch.');
    }
    if (time() - (int)($payload['created_at'] ?? 0) > 1800) {
        unset($_SESSION['ai_pending_actions'][$actionToken]);
        throw new Exception('Action preview expired (30 min limit). Please prepare it again.');
    }

    $type = (string)($payload['action_type'] ?? '');
    $canErp = !empty($ctx['can_erp']);

    switch ($type) {
        case 'order_status':
            $target = (string)$payload['target_status'];
            if (!ai_can_perform_action('order_status', $ctx, $target)) {
                throw new Exception('Permission denied for this order action.');
            }
            $oid = (int)$payload['order_id'];
            $reason = (string)$payload['reason'];
            $orderNum = db_transaction(function () use ($oid, $target, $reason) {
                $ord = db_fetch_one("SELECT * FROM orders WHERE id = ? FOR UPDATE", [$oid]);
                if (!$ord) {
                    throw new Exception('Order not found.');
                }
                if ($target === 'confirmed') {
                    if ($ord['status'] !== 'draft') {
                        throw new Exception("Order #{$ord['order_number']} is '{$ord['status']}' and can no longer be confirmed.");
                    }
                    db()->prepare("UPDATE orders SET status = 'confirmed', confirmed_at = NOW(), updated_at = NOW() WHERE id = ?")->execute([$oid]);
                    log_audit('confirm_order', 'orders', (string)$oid, "Confirmed order #{$ord['order_number']} via AI");
                    log_audit('ai_action_order_confirm', 'ai_assistant', (string)$oid, "AI confirmed Order #{$ord['order_number']}");
                } else {
                    if (in_array($ord['status'], ['loaded', 'delivered', 'cancelled'], true)) {
                        throw new Exception("Order #{$ord['order_number']} is '{$ord['status']}' and cannot be cancelled.");
                    }
                    $hasLinks = (int)db_fetch_val("SELECT COUNT(*) FROM load_sheet_orders WHERE order_id = ?", [$oid])
                              + (int)db_fetch_val("SELECT COUNT(*) FROM sales_invoices WHERE order_id = ?", [$oid]);
                    if ($hasLinks > 0) {
                        throw new Exception("Order #{$ord['order_number']} is linked to a Load Sheet or Invoice.");
                    }
                    db()->prepare("UPDATE orders SET status = 'cancelled', cancelled_at = NOW(), cancel_reason = ?, updated_at = NOW() WHERE id = ?")->execute([$reason, $oid]);
                    log_audit('cancel_order', 'orders', (string)$oid, "Cancelled order #{$ord['order_number']} via AI: {$reason}");
                    log_audit('ai_action_order_cancel', 'ai_assistant', (string)$oid, "AI cancelled Order #{$ord['order_number']}: {$reason}");
                }
                return $ord['order_number'];
            });
            unset($_SESSION['ai_pending_actions'][$actionToken]);
            return [
                'action_type'      => 'order_status',
                'reference_number' => $orderNum,
                'summary'          => $target === 'confirmed'
                    ? "Order #{$orderNum} confirmed successfully!"
                    : "Order #{$orderNum} cancelled successfully.",
                'view_url'         => $canErp ? (APP_URL . '/modules/orders/view.php?id=' . $oid) : null,
            ];

        case 'expense_entry':
            if (!ai_can_perform_action('expense_entry', $ctx)) {
                throw new Exception('Permission denied to record operating expenses.');
            }
            $data             = $payload['data'];
            $isPartnerEnabled = !empty($payload['is_partner_enabled']);
            $userId           = (int)$ctx['user_id'];

            $result = db_transaction(function () use ($data, $isPartnerEnabled, $userId) {
                $category = db_fetch_one("SELECT * FROM expense_categories WHERE id = ?", [$data['expense_category_id']]);
                if (!$category) {
                    throw new Exception('Expense category not found.');
                }
                $expenseNumber = generate_document_number(PREFIX_EXPENSE, 'expenses', 'expense_number');
                db()->prepare("
                    INSERT INTO expenses (
                        expense_number, expense_date, expense_category_id, amount,
                        paid_from_account_id, payment_mode, payee_name, description,
                        reference_voucher, paid_by_type, paid_by_partner_id, split_type, split_details,
                        created_by, created_at
                    ) VALUES (
                        ?, ?, ?, ?,
                        ?, ?, ?, ?,
                        ?, ?, ?, ?, ?,
                        ?, NOW()
                    )
                ")->execute([
                    $expenseNumber, $data['expense_date'], $data['expense_category_id'], $data['amount'],
                    $data['paid_from_account_id'], $data['payment_mode'], $data['payee_name'], $data['description'],
                    $data['reference_voucher'], $data['paid_by_type'], $data['paid_by_partner_id'], $data['split_type'], $data['split_details'],
                    $userId,
                ]);
                $expenseId = (int)db()->lastInsertId();

                sync_expense_partner_transactions($expenseId, [
                    'amount'             => $data['amount'],
                    'expense_date'       => $data['expense_date'],
                    'paid_by_type'       => $data['paid_by_type'],
                    'paid_by_partner_id' => $data['paid_by_partner_id'],
                    'split_type'         => $data['split_type'],
                    'split_details'      => $data['split_details'],
                    'description'        => $data['description'],
                    'category_name'      => $category['category_name'],
                ]);

                [$journalHeader, $journalLines] = build_expense_journal_payload($expenseId, $data, $category, $isPartnerEnabled);
                post_journal_entry($journalHeader, $journalLines);

                log_audit('create_expense', 'expenses', (string)$expenseId, "Recorded expense {$expenseNumber} (" . format_currency($data['amount']) . ") via AI");
                log_audit('ai_action_expense_create', 'ai_assistant', (string)$expenseId, "AI recorded {$expenseNumber} ({$category['category_name']}): Rs. " . number_format((float)$data['amount'], 2));

                return ['expense_id' => $expenseId, 'expense_number' => $expenseNumber];
            });
            unset($_SESSION['ai_pending_actions'][$actionToken]);
            return [
                'action_type'      => 'expense_entry',
                'reference_number' => $result['expense_number'],
                'summary'          => "Expense {$result['expense_number']} (Rs. " . number_format((float)$data['amount'], 2) . ") saved & posted to accounts!",
                'view_url'         => $canErp ? (APP_URL . '/modules/expenses/view.php?id=' . $result['expense_id']) : null,
            ];

        case 'customer_receipt':
            if (!ai_can_perform_action('customer_receipt', $ctx)) {
                throw new Exception('Permission denied to record customer receipts.');
            }
            $isOfficeDirect = !empty($payload['is_office_direct']);
            if ($isOfficeDirect && empty($ctx['is_admin']) && !has_permission('payments_manage')) {
                throw new Exception('Permission denied for direct customer payment.');
            }
            $userId = (int)$ctx['user_id'];

            $result = db_transaction(function () use ($payload, $isOfficeDirect, $userId) {
                $customerId = (int)$payload['customer_id'];
                $cust = db_fetch_one("SELECT * FROM customers WHERE id = ? AND is_deleted = 0", [$customerId]);
                if (!$cust) {
                    throw new Exception('Customer not found.');
                }

                if ($isOfficeDirect) {
                    $paymentNumber = generate_document_number(PREFIX_PAYMENT, 'customer_payments', 'payment_number');
                    db()->prepare("
                        INSERT INTO customer_payments (
                            payment_number, payment_date, customer_id, salesman_id,
                            amount, discount_amount, payment_mode, account_id, reference_no,
                            remarks, created_by, created_at
                        ) VALUES (
                            ?, ?, ?, ?,
                            ?, ?, ?, ?, '',
                            ?, ?, NOW()
                        )
                    ")->execute([
                        $paymentNumber, $payload['receipt_date'], $customerId, $payload['salesman_id'],
                        $payload['amount'], $payload['discount_amount'], $payload['payment_mode'], $payload['account_id'],
                        $payload['remarks'], $userId,
                    ]);
                    $paymentId = (int)db()->lastInsertId();

                    $customerLabel = $cust['shop_name'] . ($cust['owner_name'] ? " - {$cust['owner_name']}" : '');
                    $journalHeader = [
                        'entry_date'     => $payload['receipt_date'],
                        'reference_type' => 'cash_receipt',
                        'reference_id'   => $paymentId,
                        'narration'      => "Customer Payment: {$customerLabel} ({$cust['customer_code']})"
                            . ($payload['discount_amount'] > 0 ? " [Disc: " . format_currency($payload['discount_amount']) . "]" : "")
                            . ($payload['remarks'] ? " | {$payload['remarks']}" : ''),
                    ];
                    $journalLines = build_customer_receipt_journal_lines(
                        $customerId,
                        $customerLabel,
                        (float)$payload['amount'],
                        (float)$payload['discount_amount'],
                        (int)$payload['account_id'],
                        (string)$payload['payment_mode']
                    );
                    post_journal_entry($journalHeader, $journalLines);
                    recalculate_customer_balance($customerId);

                    log_audit('ai_action_customer_receipt', 'ai_assistant', (string)$paymentId, "AI recorded {$paymentNumber} for {$cust['shop_name']}: Rs. " . number_format((float)$payload['amount'], 2));
                    return ['mode' => 'office', 'id' => $paymentId, 'ref' => $paymentNumber, 'shop' => $cust['shop_name']];
                } else {
                    $receiptRef = generate_document_number('FREC', 'field_recoveries', 'receipt_ref');
                    db()->prepare("
                        INSERT INTO field_recoveries (
                            receipt_ref, recovery_date, customer_id, collected_by_user_id, salesman_id,
                            amount, discount_amount, payment_mode, account_id, reference_no, notes,
                            status, created_at
                        ) VALUES (
                            ?, ?, ?, ?, ?,
                            ?, ?, ?, ?, '', ?,
                            'pending_approval', NOW()
                        )
                    ")->execute([
                        $receiptRef, $payload['receipt_date'], $customerId, $userId, $payload['salesman_id'],
                        $payload['amount'], $payload['discount_amount'], $payload['payment_mode'], $payload['account_id'], $payload['remarks'],
                    ]);
                    $recId = (int)db()->lastInsertId();

                    log_audit('submit_field_recovery', 'field_recoveries', (string)$recId, "Recorded Field Recovery #{$receiptRef} for {$cust['shop_name']}: Rs. " . number_format((float)$payload['amount'], 2) . " via AI");
                    log_audit('ai_action_field_recovery', 'ai_assistant', (string)$recId, "AI submitted Field Recovery #{$receiptRef} for {$cust['shop_name']}");
                    return ['mode' => 'field', 'id' => $recId, 'ref' => $receiptRef, 'shop' => $cust['shop_name']];
                }
            });
            unset($_SESSION['ai_pending_actions'][$actionToken]);
            return [
                'action_type'      => 'customer_receipt',
                'reference_number' => $result['ref'],
                'summary'          => $result['mode'] === 'office'
                    ? "Receipt #{$result['ref']} saved & posted for {$result['shop']}!"
                    : "Field Recovery #{$result['ref']} submitted for Head Office approval ({$result['shop']}).",
                'view_url'         => ($result['mode'] === 'office' && $canErp) ? (APP_URL . '/modules/accounts/view_customer_payment.php?id=' . $result['id']) : null,
            ];

        case 'invoice_settle':
            if (!ai_can_perform_action('invoice_settle', $ctx)) {
                throw new Exception('Permission denied to settle invoices.');
            }
            $invId = (int)$payload['invoice_id'];
            $res = settle_invoice_directly(
                $invId,
                (float)$payload['cash_received'],
                (string)$payload['settle_date'],
                (int)$payload['account_id'],
                (string)$payload['payment_mode'],
                (string)$payload['remarks'],
                (int)$ctx['user_id'],
                (float)$payload['discount_amount'],
                (float)$payload['return_amount']
            );
            log_audit('ai_action_invoice_settle', 'ai_assistant', (string)$invId, "AI direct-settled #{$payload['invoice_number']} (Cash: {$payload['cash_received']}, Ret: {$payload['return_amount']}, Disc: {$payload['discount_amount']})");
            unset($_SESSION['ai_pending_actions'][$actionToken]);
            return [
                'action_type'      => 'invoice_settle',
                'reference_number' => $payload['invoice_number'],
                'summary'          => "Invoice #{$payload['invoice_number']} settled successfully!",
                'view_url'         => $canErp ? (APP_URL . '/modules/invoices/view.php?id=' . $invId) : null,
                'details'          => $res,
            ];

        case 'invoice_reopen':
            if (!ai_can_perform_action('invoice_reopen', $ctx)) {
                throw new Exception('Permission denied to reopen invoices.');
            }
            $invId = (int)$payload['invoice_id'];
            $res = reopen_settled_invoice($invId, (int)$ctx['user_id'], (string)$payload['reason']);
            log_audit('ai_action_invoice_reopen', 'ai_assistant', (string)$invId, "AI reopened settled invoice #{$payload['invoice_number']}: {$payload['reason']}");
            unset($_SESSION['ai_pending_actions'][$actionToken]);
            return [
                'action_type'      => 'invoice_reopen',
                'reference_number' => $payload['invoice_number'],
                'summary'          => "Invoice #{$payload['invoice_number']} reopened to Finalized (ready to edit)!",
                'view_url'         => $canErp ? (APP_URL . '/modules/invoices/edit.php?id=' . $invId) : null,
                'details'          => $res,
            ];

        case 'field_approval':
            if (!ai_can_perform_action('field_approval', $ctx)) {
                throw new Exception('Permission denied for field approvals.');
            }
            $recType  = (string)$payload['record_type'];
            $recId    = (int)$payload['record_id'];
            $decision = (string)$payload['decision'];
            $notes    = (string)$payload['notes'];
            $userId   = (int)$ctx['user_id'];

            if ($recType === 'recovery') {
                if ($decision === 'approve') {
                    $res = approve_field_recovery($recId, $userId, (int)$payload['account_id'], $notes);
                    log_audit('ai_action_approve_recovery', 'ai_assistant', (string)$recId, "AI approved field recovery #{$payload['ref_number']} -> {$res['payment_number']}");
                    unset($_SESSION['ai_pending_actions'][$actionToken]);
                    return [
                        'action_type'      => 'field_approval',
                        'reference_number' => $res['payment_number'],
                        'summary'          => "Field recovery #{$payload['ref_number']} approved -> Payment #{$res['payment_number']}!",
                        'view_url'         => $canErp ? (APP_URL . '/modules/accounts/view_customer_payment.php?id=' . $res['customer_payment_id']) : null,
                    ];
                } else {
                    $updated = db()->prepare("UPDATE field_recoveries SET status='rejected', reviewed_by=?, reviewed_at=NOW(), review_notes=? WHERE id=? AND status IN ('pending_approval','pending')");
                    $updated->execute([$userId, $notes, $recId]);
                    if ($updated->rowCount() === 0) throw new Exception('Recovery is no longer pending.');
                    log_audit('reject_field_recovery', 'field_recoveries', (string)$recId, "Rejected field recovery #{$payload['ref_number']} via AI: {$notes}");
                    log_audit('ai_action_reject_recovery', 'ai_assistant', (string)$recId, "AI rejected field recovery #{$payload['ref_number']}");
                    unset($_SESSION['ai_pending_actions'][$actionToken]);
                    return [
                        'action_type'      => 'field_approval',
                        'reference_number' => $payload['ref_number'],
                        'summary'          => "Field recovery #{$payload['ref_number']} rejected.",
                        'view_url'         => $canErp ? (APP_URL . '/modules/invoices/recovery.php') : null,
                    ];
                }
            } else {
                if ($decision === 'approve') {
                    $res = finalize_delivery_run_approval($recId, (float)$payload['cash_received'], $notes, $userId, (int)$payload['account_id']);
                    log_audit('ai_action_approve_handover', 'ai_assistant', (string)$recId, "AI approved handover Run #{$payload['ref_number']} -> {$res['settlement_number']}");
                    unset($_SESSION['ai_pending_actions'][$actionToken]);
                    return [
                        'action_type'      => 'field_approval',
                        'reference_number' => $res['settlement_number'],
                        'summary'          => "Handover Run #{$payload['ref_number']} approved -> Settlement #{$res['settlement_number']}!",
                        'view_url'         => $canErp ? (APP_URL . '/modules/settlements/view.php?id=' . $res['settlement_id']) : null,
                    ];
                } else {
                    $updated = db()->prepare("UPDATE delivery_runs SET handover_status='rejected', handover_reviewed_by=?, handover_reviewed_at=NOW(), handover_notes=?, updated_at=NOW() WHERE id=? AND handover_status='pending_approval' AND status != 'completed'");
                    $updated->execute([$userId, $notes, $recId]);
                    if ($updated->rowCount() === 0) throw new Exception('Handover is no longer pending approval.');
                    log_audit('reject_handover', 'delivery_runs', (string)$recId, "Rejected handover Run #{$payload['ref_number']} via AI: {$notes}");
                    log_audit('ai_action_reject_handover', 'ai_assistant', (string)$recId, "AI rejected handover Run #{$payload['ref_number']}");
                    unset($_SESSION['ai_pending_actions'][$actionToken]);
                    return [
                        'action_type'      => 'field_approval',
                        'reference_number' => $payload['ref_number'],
                        'summary'          => "Handover Run #{$payload['ref_number']} returned to salesman for correction.",
                        'view_url'         => $canErp ? (APP_URL . '/modules/delivery/index.php') : null,
                    ];
                }
            }

        case 'manual_jv':
            if (!ai_can_perform_action('manual_jv', $ctx)) {
                throw new Exception('Permission denied to post Journal Vouchers.');
            }
            $entryDate  = (string)$payload['entry_date'];
            $narration  = (string)$payload['narration'];
            $validLines = (array)$payload['valid_lines'];
            $userId     = (int)$ctx['user_id'];

            $result = db_transaction(function () use ($entryDate, $narration, $validLines, $userId) {
                $journalId = post_journal_entry([
                    'entry_date'     => $entryDate,
                    'reference_type' => 'manual_journal',
                    'reference_id'   => null,
                    'narration'      => $narration,
                    'created_by'     => $userId,
                ], $validLines);
                sync_journal_parties_and_accounts($validLines);
                $entryNumber = (string)(db_fetch_val("SELECT entry_number FROM journal_entries WHERE id = ?", [$journalId]) ?: "JV-{$journalId}");
                log_audit('create_journal', 'accounts', (string)$journalId, "Posted Manual JV {$entryNumber}: {$narration} via AI");
                log_audit('ai_action_manual_jv', 'ai_assistant', (string)$journalId, "AI posted Manual JV {$entryNumber}: {$narration}");
                return ['journal_id' => $journalId, 'entry_number' => $entryNumber];
            });
            unset($_SESSION['ai_pending_actions'][$actionToken]);
            return [
                'action_type'      => 'manual_jv',
                'reference_number' => $result['entry_number'],
                'summary'          => "Manual Journal Voucher {$result['entry_number']} posted & accounts synced!",
                'view_url'         => $canErp ? (APP_URL . '/modules/accounts/journal_view.php?id=' . $result['journal_id']) : null,
            ];

        case 'supplier_payment':
            if (!ai_can_perform_action('supplier_payment', $ctx)) {
                throw new Exception('Permission denied to record Supplier Payments.');
            }
            $supplierId = (int)$payload['supplier_id'];
            $amount     = (float)$payload['amount'];
            $userId     = (int)$ctx['user_id'];

            $result = db_transaction(function () use ($payload, $supplierId, $amount, $userId) {
                $supplier = db_fetch_one("SELECT * FROM suppliers WHERE id = ? AND is_deleted = 0", [$supplierId]);
                if (!$supplier) {
                    throw new Exception('Selected supplier not found.');
                }
                $paymentNumber = generate_document_number(PREFIX_PAYMENT, 'supplier_payments', 'payment_number');
                db()->prepare("
                    INSERT INTO supplier_payments (
                        payment_number, payment_date, supplier_id,
                        amount, payment_mode, account_id, reference_no,
                        remarks, created_by, created_at
                    ) VALUES (
                        ?, ?, ?,
                        ?, ?, ?, ?,
                        ?, ?, NOW()
                    )
                ")->execute([
                    $paymentNumber, $payload['payment_date'], $supplierId,
                    $amount, $payload['payment_mode'], (int)$payload['account_id'], $payload['reference_no'],
                    $payload['remarks'], $userId,
                ]);
                $paymentId = (int)db()->lastInsertId();

                update_supplier_balance($supplierId, $amount, 'decrease');

                post_journal_entry([
                    'entry_date'     => $payload['payment_date'],
                    'reference_type' => 'supplier_payment',
                    'reference_id'   => $paymentId,
                    'narration'      => "Supplier Payment: {$supplier['supplier_name']} ({$supplier['supplier_code']})"
                        . ($payload['remarks'] ? " | {$payload['remarks']}" : ''),
                    'created_by'     => $userId,
                ], [
                    [
                        'account_id'  => ACC_PAYABLES,
                        'debit'       => $amount,
                        'credit'      => 0.00,
                        'description' => "Disbursement to {$supplier['supplier_name']}",
                        'party_type'  => 'supplier',
                        'party_id'    => $supplierId,
                    ],
                    [
                        'account_id'  => (int)$payload['account_id'],
                        'debit'       => 0.00,
                        'credit'      => $amount,
                        'description' => "Paid via {$payload['payment_mode']} to {$supplier['supplier_name']}",
                        'party_type'  => null,
                        'party_id'    => null,
                    ],
                ]);

                log_audit('create_supplier_payment', 'accounts', (string)$paymentId, "Recorded Supplier Payment {$paymentNumber} (" . format_currency($amount) . ") to {$supplier['supplier_name']} via AI");
                log_audit('ai_action_supplier_payment', 'ai_assistant', (string)$paymentId, "AI paid {$supplier['supplier_name']} Rs. " . number_format($amount, 2) . " ({$paymentNumber})");
                return ['payment_id' => $paymentId, 'payment_number' => $paymentNumber, 'supplier_name' => $supplier['supplier_name']];
            });
            unset($_SESSION['ai_pending_actions'][$actionToken]);
            return [
                'action_type'      => 'supplier_payment',
                'reference_number' => $result['payment_number'],
                'summary'          => "Supplier Payment {$result['payment_number']} (Rs. " . number_format($amount, 2) . ") recorded for {$result['supplier_name']}!",
                'view_url'         => $canErp ? (APP_URL . '/modules/accounts/view_supplier_payment.php?id=' . $result['payment_id']) : null,
            ];

        case 'partner_txn':
            if (!ai_can_perform_action('partner_txn', $ctx)) {
                throw new Exception('Permission denied for Partner Khata transactions.');
            }
            if (!function_exists('is_partner_expense_sharing_enabled') || !is_partner_expense_sharing_enabled()) {
                throw new Exception('Partner transactions are disabled in Standard Business Mode.');
            }
            $kind       = (string)$payload['txn_kind'];
            $partnerId  = (int)$payload['partner_id'];
            $toId       = (int)$payload['to_partner_id'];
            $amount     = (float)$payload['amount'];
            $date       = (string)$payload['transaction_date'];
            $mode       = (string)$payload['payment_mode'];
            $accId      = (int)$payload['account_id'];
            $desc       = (string)$payload['description'];
            $settleType = (string)($payload['settlement_type'] ?? 'cash');

            $result = db_transaction(function () use ($kind, $partnerId, $toId, $amount, $date, $mode, $accId, $desc, $settleType, $payload) {
                $txnId = 0;
                $refNo = '';
                switch ($kind) {
                    case 'drawing':
                        $txnId = record_partner_drawing($partnerId, $amount, $date, $mode, $accId, $desc);
                        break;
                    case 'handover':
                        $txnId = record_partner_cash_handover($partnerId, $amount, $date, $accId, $desc);
                        break;
                    case 'cash_received':
                        $txnId = record_partner_cash_received($partnerId, $amount, $date, $accId, $mode, $desc);
                        break;
                    case 'inter_settlement':
                        $typeLabel = match ($settleType) {
                            'stock_offset'   => 'Stock / Cross Sales Offset',
                            'return_offset'  => 'Sales Return / Claim Adjustment',
                            'balance_offset' => 'Khata Balance Reconciliation',
                            default          => 'Direct Cash / Bank Settlement',
                        };
                        $fullDesc = "Type: {$typeLabel}" . ($desc !== '' ? " | Notes: {$desc}" : '');
                        record_partner_settlement($partnerId, $toId, $amount, $date, $fullDesc);
                        $txnId = (int)(db_fetch_val("SELECT MAX(id) FROM partner_transactions WHERE partner_id = ? AND transaction_type = 'inter_settlement'", [$partnerId]) ?: 0);
                        break;
                }
                if ($txnId > 0) {
                    $refNo = (string)(db_fetch_val("SELECT transaction_number FROM partner_transactions WHERE id = ?", [$txnId]) ?: "PTXN-{$txnId}");
                }
                log_audit('ai_action_partner_txn', 'ai_assistant', (string)$txnId, "AI recorded partner {$kind} ({$refNo}) for {$payload['partner_name']}: Rs. " . number_format($amount, 2));
                return ['txn_id' => $txnId, 'ref_no' => $refNo];
            });
            unset($_SESSION['ai_pending_actions'][$actionToken]);
            return [
                'action_type'      => 'partner_txn',
                'reference_number' => $result['ref_no'],
                'summary'          => "Partner transaction {$result['ref_no']} (Rs. " . number_format($amount, 2) . ") recorded & Khata updated!",
                'view_url'         => $canErp ? (APP_URL . '/modules/partners/ledger.php?partner_id=' . $partnerId) : null,
            ];

        case 'stock_adjustment':
            if (!ai_can_perform_action('stock_adjustment', $ctx)) {
                throw new Exception('Permission denied to adjust warehouse inventory.');
            }
            $warehouseId  = (int)$payload['warehouse_id'];
            $adjDate      = (string)$payload['adjustment_date'];
            $reason       = (string)$payload['reason'];
            $items        = (array)$payload['items'];
            $isOpening    = !empty($payload['is_opening_stock']);
            $netAddVal    = (float)$payload['net_add_value'];
            $netSubVal    = (float)$payload['net_sub_value'];
            $userId       = (int)$ctx['user_id'];

            $result = db_transaction(function () use ($warehouseId, $adjDate, $reason, $items, $isOpening, $netAddVal, $netSubVal, $userId) {
                $adjNumber = generate_document_number(PREFIX_ADJUSTMENT, 'stock_adjustments', 'adjustment_number');
                db()->prepare("
                    INSERT INTO stock_adjustments (
                        adjustment_number, warehouse_id, adjustment_date, reason, status, created_by, created_at
                    ) VALUES (
                        ?, ?, ?, ?, 'approved', ?, NOW()
                    )
                ")->execute([$adjNumber, $warehouseId, $adjDate, $reason, $userId]);
                $adjId = (int)db()->lastInsertId();

                $stmtItem = db()->prepare("
                    INSERT INTO stock_adjustment_items (
                        stock_adjustment_id, product_id, carton_qty, pack_qty, pcs_qty,
                        adjustment_type, condition_type, quantity, unit_cost, total_amount, remarks, created_at
                    ) VALUES (
                        ?, ?, ?, ?, ?,
                        ?, ?, ?, ?, ?, ?, NOW()
                    )
                ");

                foreach ($items as $vi) {
                    $stmtItem->execute([
                        $adjId, $vi['product_id'], $vi['carton_qty'], $vi['pack_qty'], $vi['pcs_qty'],
                        $vi['adjustment_type'], $vi['condition_type'],
                        $vi['quantity'], $vi['unit_cost'], $vi['total_amount'], $vi['remarks'],
                    ]);

                    if ($vi['adjustment_type'] === 'add') {
                        $movType = $isOpening ? 'opening_stock' : 'stock_adjustment_add';
                        $refType = $isOpening ? 'opening' : 'adjustment';
                        $movRemarks = $isOpening
                            ? "Opening Stock #{$adjNumber} [{$vi['breakdown_text']}] ({$vi['remarks']})"
                            : "Stock surplus #{$adjNumber} [{$vi['breakdown_text']}] ({$vi['remarks']})";

                        record_stock_movement([
                            'product_id'     => $vi['product_id'],
                            'warehouse_id'   => $warehouseId,
                            'movement_type'  => $movType,
                            'reference_type' => $refType,
                            'reference_id'   => $adjId,
                            'qty_in'         => $vi['quantity'],
                            'qty_out'        => 0,
                            'unit_cost'      => $vi['unit_cost'],
                            'total_cost'     => $vi['total_amount'],
                            'remarks'        => $movRemarks,
                            'condition_type' => $vi['condition_type'],
                        ]);
                    } else {
                        record_stock_movement([
                            'product_id'     => $vi['product_id'],
                            'warehouse_id'   => $warehouseId,
                            'movement_type'  => 'stock_adjustment_sub',
                            'reference_type' => 'adjustment',
                            'reference_id'   => $adjId,
                            'qty_in'         => 0,
                            'qty_out'        => $vi['quantity'],
                            'unit_cost'      => $vi['unit_cost'],
                            'total_cost'     => $vi['total_amount'],
                            'remarks'        => "Stock write-off #{$adjNumber} [{$vi['breakdown_text']}] ({$vi['remarks']})",
                            'condition_type' => $vi['condition_type'],
                        ]);
                    }
                }

                if ($isOpening) {
                    if ($netAddVal > 0) {
                        post_journal_entry([
                            'entry_date'     => $adjDate,
                            'reference_type' => 'manual_journal',
                            'reference_id'   => $adjId,
                            'narration'      => "Initial Opening Stock Entry #{$adjNumber} - Valuation: " . format_currency($netAddVal),
                            'created_by'     => $userId,
                        ], [
                            ['account_id' => ACC_INVENTORY, 'debit' => $netAddVal, 'credit' => 0.00, 'description' => "Opening Inventory Asset - #{$adjNumber}"],
                            ['account_id' => 3010, 'debit' => 0.00, 'credit' => $netAddVal, 'description' => "Owner Opening Equity / Capital - #{$adjNumber}"],
                        ]);
                    }
                    if ($netSubVal > 0) {
                        post_journal_entry([
                            'entry_date'     => $adjDate,
                            'reference_type' => 'manual_journal',
                            'reference_id'   => $adjId,
                            'narration'      => "Opening Stock Reconciliation Write-off #{$adjNumber}",
                            'created_by'     => $userId,
                        ], [
                            ['account_id' => 3010, 'debit' => $netSubVal, 'credit' => 0.00, 'description' => "Opening Equity Adjustment - #{$adjNumber}"],
                            ['account_id' => ACC_INVENTORY, 'debit' => 0.00, 'credit' => $netSubVal, 'description' => "Inventory reduced - #{$adjNumber}"],
                        ]);
                    }
                } else {
                    if ($netSubVal > 0) {
                        post_journal_entry([
                            'entry_date'     => $adjDate,
                            'reference_type' => 'manual_journal',
                            'reference_id'   => $adjId,
                            'narration'      => "Stock adjustment shortage write-off #{$adjNumber}",
                            'created_by'     => $userId,
                        ], [
                            ['account_id' => ACC_COGS, 'debit' => $netSubVal, 'credit' => 0.00, 'description' => "Stock loss write-off #{$adjNumber}"],
                            ['account_id' => ACC_INVENTORY, 'debit' => 0.00, 'credit' => $netSubVal, 'description' => "Inventory reduced - #{$adjNumber}"],
                        ]);
                    }
                    if ($netAddVal > 0) {
                        post_journal_entry([
                            'entry_date'     => $adjDate,
                            'reference_type' => 'manual_journal',
                            'reference_id'   => $adjId,
                            'narration'      => "Stock adjustment surplus gain #{$adjNumber}",
                            'created_by'     => $userId,
                        ], [
                            ['account_id' => ACC_INVENTORY, 'debit' => $netAddVal, 'credit' => 0.00, 'description' => "Inventory added - #{$adjNumber}"],
                            ['account_id' => ACC_COGS, 'debit' => 0.00, 'credit' => $netAddVal, 'description' => "Stock gain adjustment #{$adjNumber}"],
                        ]);
                    }
                }

                log_audit('stock_adjustment', 'inventory', (string)$adjId, "Applied Stock Adjustment {$adjNumber} ({$reason}) via AI");
                log_audit('ai_action_stock_adjustment', 'ai_assistant', (string)$adjId, "AI applied Stock Adjustment {$adjNumber}: {$reason}");
                return ['adj_id' => $adjId, 'adj_number' => $adjNumber];
            });
            unset($_SESSION['ai_pending_actions'][$actionToken]);
            return [
                'action_type'      => 'stock_adjustment',
                'reference_number' => $result['adj_number'],
                'summary'          => "Stock Adjustment {$result['adj_number']} applied cleanly & posted to Inventory GL!",
                'view_url'         => $canErp ? (APP_URL . '/modules/inventory/ledger.php') : null,
            ];

        case 'customer_create':
            if (!ai_can_perform_action('customer_create', $ctx)) {
                throw new Exception('Permission denied to create customers.');
            }
            $userId = (int)$ctx['user_id'];
            $result = db_transaction(function () use ($payload, $userId) {
                $dup = db_fetch_val("
                    SELECT id FROM customers
                    WHERE LOWER(shop_name) = LOWER(?) AND area_id = ? AND is_deleted = 0
                    LIMIT 1
                ", [$payload['shop_name'], (int)$payload['area_id']]);
                if ($dup) {
                    throw new Exception("Customer '{$payload['shop_name']}' already exists in {$payload['area_name']}.");
                }
                $code = (string)$payload['customer_code'];
                while (db_fetch_val("SELECT 1 FROM customers WHERE customer_code = ? LIMIT 1", [$code])) {
                    $code = 'CUST-' . sprintf('%05d', ((int)preg_replace('/\D/', '', $code)) + 1);
                }
                $openingBal = (float)$payload['opening_balance'];
                db()->prepare("
                    INSERT INTO customers (
                        customer_code, shop_name, owner_name, phone, cnic_or_ntn, address,
                        area_id, booker_id, credit_limit, credit_days, opening_balance,
                        current_balance, default_discount_percent, notes, is_active, whatsapp_status, created_at
                    ) VALUES (
                        ?, ?, ?, ?, '', ?,
                        ?, ?, ?, ?, ?,
                        ?, 0.00, ?, 1, ?, NOW()
                    )
                ")->execute([
                    $code, $payload['shop_name'], $payload['owner_name'], $payload['phone'], $payload['address'],
                    (int)$payload['area_id'], $payload['booker_id'], (float)$payload['credit_limit'], (int)$payload['credit_days'], $openingBal,
                    $openingBal, $payload['notes'], $payload['whatsapp_status'],
                ]);
                $customerId = (int)db()->lastInsertId();

                if ($openingBal > 0) {
                    post_journal_entry([
                        'entry_date'     => date('Y-m-d'),
                        'reference_type' => 'opening',
                        'reference_id'   => $customerId,
                        'narration'      => "Opening Receivable Balance for Customer: {$payload['shop_name']}",
                        'created_by'     => $userId,
                    ], [
                        [
                            'account_id'  => ACC_RECEIVABLES,
                            'debit'       => $openingBal,
                            'credit'      => 0.00,
                            'description' => "Opening debit balance for {$payload['shop_name']}",
                            'party_type'  => 'customer',
                            'party_id'    => $customerId,
                        ],
                        [
                            'account_id'  => ACC_CAPITAL,
                            'debit'       => 0.00,
                            'credit'      => $openingBal,
                            'description' => "Opening capital reserve for {$payload['shop_name']}",
                            'party_type'  => null,
                            'party_id'    => null,
                        ],
                    ]);
                }

                log_audit('create_customer', 'customers', (string)$customerId, "Created customer: {$payload['shop_name']} ({$code}), Opening Balance: {$openingBal} via AI");
                log_audit('ai_action_customer_create', 'ai_assistant', (string)$customerId, "AI registered customer {$payload['shop_name']} ({$code})");
                return ['customer_id' => $customerId, 'customer_code' => $code];
            });
            unset($_SESSION['ai_pending_actions'][$actionToken]);
            return [
                'action_type'      => 'customer_create',
                'reference_number' => $result['customer_code'],
                'summary'          => "Customer '{$payload['shop_name']}' ({$result['customer_code']}) registered cleanly!",
                'view_url'         => $canErp ? (APP_URL . '/modules/customers/index.php') : null,
            ];

        case 'product_price_update':
            if (!ai_can_perform_action('product_price_update', $ctx)) {
                throw new Exception('Permission denied to update product prices.');
            }
            $pid    = (int)$payload['product_id'];
            $cRate  = (float)$payload['carton_rate'];
            $pRate  = (float)$payload['piece_rate'];
            $purC   = (float)$payload['purchase_carton_rate'];
            $purP   = (float)$payload['purchase_piece_rate'];
            $retC   = (float)$payload['retail_carton_rate'];
            $retP   = (float)$payload['retail_piece_rate'];

            db_transaction(function () use ($pid, $cRate, $pRate, $purC, $purP, $retC, $retP, $payload) {
                $exists = db_fetch_val("SELECT id FROM products WHERE id = ? AND is_deleted = 0", [$pid]);
                if (!$exists) {
                    throw new Exception('Product no longer exists.');
                }
                db()->prepare("
                    UPDATE products SET
                        carton_rate          = ?,
                        piece_rate           = ?,
                        wholesale_rate       = ?,
                        default_sale_rate    = ?,
                        purchase_carton_rate = ?,
                        purchase_piece_rate  = ?,
                        purchase_rate        = ?,
                        retail_carton_rate   = ?,
                        retail_piece_rate    = ?,
                        retail_rate          = ?,
                        updated_at           = NOW()
                    WHERE id = ?
                ")->execute([
                    $cRate, $pRate, $cRate, $cRate,
                    $purC, $purP, $purC,
                    $retC, $retP, $retC,
                    $pid,
                ]);
                log_audit('update_product_rates_single', 'products', (string)$pid, "Updated rates via AI: Carton Sale: {$cRate}, Pcs Sale: {$pRate}, Cost: {$purC}, MRP: {$retC}");
                log_audit('ai_action_product_price', 'ai_assistant', (string)$pid, "AI updated rates for {$payload['product_name']} (W/S Ctn: Rs. {$cRate}, MRP Ctn: Rs. {$retC})");
            });
            unset($_SESSION['ai_pending_actions'][$actionToken]);
            return [
                'action_type'      => 'product_price_update',
                'reference_number' => $payload['product_name'],
                'summary'          => "Prices saved cleanly for '{$payload['product_name']}'!",
                'view_url'         => $canErp ? (APP_URL . '/modules/products/bulk_prices.php') : null,
            ];

        case 'audit_fix':
            if (!ai_can_perform_action('audit_fix', $ctx)) {
                throw new Exception('Permission denied to run Audit-to-Fix resync.');
            }
            $items = (array)$payload['items'];
            $fixedCount = db_transaction(function () use ($items) {
                $cnt = 0;
                foreach ($items as $item) {
                    $et = (string)($item['entity_type'] ?? '');
                    $eid = (int)($item['entity_id'] ?? 0);
                    if ($eid <= 0) continue;
                    switch ($et) {
                        case 'customer':
                            recalculate_customer_balance($eid);
                            $cnt++;
                            break;
                        case 'supplier':
                            recalculate_supplier_balance($eid);
                            $cnt++;
                            break;
                        case 'partner':
                            recalculate_partner_balance($eid);
                            $cnt++;
                            break;
                        case 'account':
                            recalculate_account_balance($eid);
                            $cnt++;
                            break;
                    }
                }
                log_audit('ai_action_audit_fix', 'ai_assistant', '0', "AI Audit-to-Fix recalculated & synced {$cnt} cached ledger balance(s).");
                return $cnt;
            });
            unset($_SESSION['ai_pending_actions'][$actionToken]);
            return [
                'action_type'      => 'audit_fix',
                'reference_number' => "{$fixedCount} synced",
                'summary'          => "Audit-to-Fix completed: recalculated & resynced {$fixedCount} cached balance(s) from posted ledger history!",
                'view_url'         => $canErp ? (APP_URL . '/modules/settings/audit.php?category=ai') : null,
            ];

        case 'purchase_order':
            if (!ai_can_perform_action('purchase_order', $ctx)) {
                throw new Exception('Permission denied to create Purchase Orders.');
            }
            $userId = (int)$ctx['user_id'];
            $result = db_transaction(function () use ($payload, $userId) {
                $poNumber = generate_document_number(PREFIX_PURCHASE, 'purchase_orders', 'purchase_number');
                db()->prepare("
                    INSERT INTO purchase_orders (
                        purchase_number, supplier_id, supplier_invoice_no, discount_mode, free_loose_pieces,
                        order_date, expected_delivery_date, total_amount, discount_amount,
                        subtotal_discount_percent, subtotal_discount_amount, total_cartons, total_units,
                        net_amount, status, remarks, created_by, created_at
                    ) VALUES (
                        ?, ?, '', 'item_rate', 0,
                        ?, ?, ?, ?,
                        0, 0, ?, ?,
                        ?, ?, ?, ?, NOW()
                    )
                ")->execute([
                    $poNumber, (int)$payload['supplier_id'], $payload['order_date'], $payload['expected_delivery_date'],
                    (float)$payload['gross_amount'], (float)$payload['discount_amount'],
                    (float)$payload['total_cartons'], (float)$payload['total_units'],
                    (float)$payload['net_amount'], $payload['status'], $payload['remarks'], $userId,
                ]);
                $poId = (int)db()->lastInsertId();

                $stmtItem = db()->prepare("
                    INSERT INTO purchase_order_items (
                        purchase_order_id, product_id, unit_id, carton_qty, pack_qty, pcs_qty,
                        quantity, rate, discount_percent, discount_amount, line_total, received_quantity, created_at
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0.00, NOW())
                ");
                foreach ($payload['items'] as $vi) {
                    $stmtItem->execute([
                        $poId, $vi['product_id'], $vi['unit_id'],
                        $vi['carton_qty'], $vi['pack_qty'], $vi['pcs_qty'],
                        $vi['quantity'], $vi['rate'], $vi['discount_percent'],
                        $vi['discount_amount'], $vi['line_total'],
                    ]);
                }

                log_audit('create_po', 'purchase_orders', (string)$poId, "Created purchase order {$poNumber} for {$payload['total_cartons']} ctns, Net: {$payload['net_amount']}, Status: {$payload['status']} via AI");
                log_audit('ai_action_purchase_order', 'ai_assistant', (string)$poId, "AI created PO {$poNumber} for {$payload['supplier_name']} (Rs. " . number_format((float)$payload['net_amount'], 2) . ")");
                return ['po_id' => $poId, 'po_number' => $poNumber];
            });
            unset($_SESSION['ai_pending_actions'][$actionToken]);
            return [
                'action_type'      => 'purchase_order',
                'reference_number' => $result['po_number'],
                'summary'          => "Purchase Order {$result['po_number']} created for {$payload['supplier_name']}!",
                'view_url'         => $canErp ? (APP_URL . '/modules/purchases/view.php?id=' . $result['po_id']) : null,
            ];

        case 'goods_receipt':
            if (!ai_can_perform_action('goods_receipt', $ctx)) {
                throw new Exception('Permission denied to record Goods Receipts (GRN).');
            }
            $userId = (int)$ctx['user_id'];
            $result = db_transaction(function () use ($payload, $userId) {
                $poId = (int)$payload['po_id'];
                $po = db_fetch_one("SELECT * FROM purchase_orders WHERE id = ? FOR UPDATE", [$poId]);
                if (!$po || !in_array($po['status'], ['ordered', 'partially_received'], true)) {
                    throw new Exception("PO #{$payload['purchase_number']} is no longer open for receiving.");
                }
                $grnNumber = generate_document_number(PREFIX_GRN, 'goods_receipts', 'grn_number');
                db()->prepare("
                    INSERT INTO goods_receipts (
                        grn_number, purchase_order_id, supplier_id, supplier_bill_no,
                        grn_date, warehouse_id, total_amount, status, remarks, received_by, created_at
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, 'posted', ?, ?, NOW())
                ")->execute([
                    $grnNumber, $poId, (int)$payload['supplier_id'], $payload['supplier_bill_no'],
                    $payload['grn_date'], (int)$payload['warehouse_id'], (float)$payload['total_amount'],
                    $payload['remarks'], $userId,
                ]);
                $grnId = (int)db()->lastInsertId();

                $stmtItem = db()->prepare("
                    INSERT INTO goods_receipt_items (
                        goods_receipt_id, product_id, unit_id, carton_qty, pack_qty, pcs_qty, ordered_qty, received_qty,
                        short_qty, damaged_qty, unit_rate, line_total, created_at
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, ?, NOW())
                ");
                $stmtUpdPo = db()->prepare("UPDATE purchase_order_items SET received_quantity = received_quantity + ? WHERE purchase_order_id = ? AND product_id = ?");

                foreach ($payload['items'] as $vi) {
                    $stmtItem->execute([
                        $grnId, $vi['product_id'], $vi['unit_id'],
                        $vi['carton_qty'], $vi['pack_qty'], $vi['pcs_qty'],
                        $vi['ordered_qty'], $vi['equiv_ctns'], $vi['unit_rate'], $vi['line_total'],
                    ]);
                    $pieceCost = $vi['base_pieces'] > 0 ? round($vi['line_total'] / $vi['base_pieces'], 6) : 0;
                    if ($vi['base_pieces'] > 0) {
                        record_stock_movement([
                            'product_id'     => $vi['product_id'],
                            'warehouse_id'   => (int)$payload['warehouse_id'],
                            'movement_type'  => 'purchase_grn',
                            'reference_type' => 'grn',
                            'reference_id'   => $grnId,
                            'qty_in'         => $vi['base_pieces'],
                            'qty_out'        => 0,
                            'unit_cost'      => $pieceCost,
                            'total_cost'     => $vi['line_total'],
                            'remarks'        => "Stock received via GRN #{$grnNumber}",
                            'condition_type' => 'saleable',
                        ]);
                    }
                    $stmtUpdPo->execute([$vi['received_qty'], $poId, $vi['product_id']]);
                }

                $pendingPoItems = (int)db_fetch_val("SELECT COUNT(*) FROM purchase_order_items WHERE purchase_order_id = ? AND received_quantity < quantity", [$poId]);
                $newPoStatus = ($pendingPoItems === 0) ? 'received' : 'partially_received';
                db()->prepare("UPDATE purchase_orders SET status = ?, updated_at = NOW() WHERE id = ?")->execute([$newPoStatus, $poId]);

                update_supplier_balance((int)$payload['supplier_id'], (float)$payload['total_amount'], 'increase');
                post_journal_entry([
                    'entry_date'     => $payload['grn_date'],
                    'reference_type' => 'grn',
                    'reference_id'   => $grnId,
                    'narration'      => "Goods Receipt Note #{$grnNumber}",
                    'created_by'     => $userId,
                ], [
                    ['account_id' => ACC_INVENTORY, 'debit' => (float)$payload['total_amount'], 'credit' => 0.00, 'description' => "Inventory added - GRN #{$grnNumber}"],
                    ['account_id' => ACC_PAYABLES, 'debit' => 0.00, 'credit' => (float)$payload['total_amount'], 'party_type' => 'supplier', 'party_id' => (int)$payload['supplier_id'], 'description' => "Supplier payable - GRN #{$grnNumber}"],
                ]);

                log_audit('create_grn', 'goods_receiving', (string)$grnId, "Posted GRN #{$grnNumber} for PO #{$payload['purchase_number']} (Rs. " . number_format((float)$payload['total_amount'], 2) . ") via AI");
                log_audit('ai_action_goods_receipt', 'ai_assistant', (string)$grnId, "AI received GRN #{$grnNumber} for {$payload['supplier_name']}");
                return ['grn_id' => $grnId, 'grn_number' => $grnNumber];
            });
            unset($_SESSION['ai_pending_actions'][$actionToken]);
            return [
                'action_type'      => 'goods_receipt',
                'reference_number' => $result['grn_number'],
                'summary'          => "GRN {$result['grn_number']} posted! Stock added & Supplier payable updated.",
                'view_url'         => $canErp ? (APP_URL . '/modules/goods_receiving/view.php?id=' . $result['grn_id']) : null,
            ];

        case 'load_sheet':
            $mode = (string)$payload['mode'];
            if (!ai_can_perform_action('load_sheet', $ctx, $mode)) {
                throw new Exception("Permission denied for load sheet mode '{$mode}'.");
            }
            $userId = (int)$ctx['user_id'];

            $result = db_transaction(function () use ($payload, $mode, $userId) {
                $issueAndBuildInvoices = function (int $lsId, string $lsNum, int $whId, int $smId, string $delDate, array $orderIds) use ($userId) {
                    $ph = implode(',', array_fill(0, count($orderIds), '?'));
                    $stmtUpdOrd = db()->prepare("UPDATE orders SET status = 'loaded', updated_at = NOW() WHERE id = ?");
                    $stmtInv = db()->prepare("
                        INSERT INTO sales_invoices (
                            invoice_number, invoice_date, order_id, load_sheet_id, customer_id,
                            booker_id, salesman_id, area_id, pricing_mode, discount_mode, free_loose_pieces, gross_amount, item_discount_amount,
                            extra_discount_amount, subtotal_discount_percent, net_amount, previous_balance, status, reconciliation_status, payment_status,
                            created_by, finalized_at, created_at
                        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'finalized', 'pending', 'unpaid', ?, NOW(), NOW())
                    ");
                    $stmtInvItem = db()->prepare("
                        INSERT INTO sales_invoice_items (
                            invoice_id, product_id, unit_id, carton_qty, pack_qty, pcs_qty,
                            quantity, rate, discount_percent, discount_amount, line_total, created_at
                        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
                    ");

                    $ords = db_fetch_all("SELECT * FROM orders WHERE id IN ({$ph}) ORDER BY order_number ASC, id ASC", $orderIds);
                    foreach ($ords as $ord) {
                        $ordId = (int)$ord['id'];
                        $stmtUpdOrd->execute([$ordId]);
                        $existsInv = db_fetch_val("SELECT id FROM sales_invoices WHERE order_id = ? AND load_sheet_id = ? AND status != 'cancelled'", [$ordId, $lsId]);
                        if (!$existsInv) {
                            $isSub = ($ord['discount_mode'] ?? 'item_rate') === 'subtotal';
                            $itemD = $isSub ? 0.00 : (float)$ord['discount_amount'];
                            $extD  = $isSub ? (float)$ord['discount_amount'] : 0.00;
                            $subP  = $isSub ? (float)($ord['subtotal_discount_percent'] ?? 0) : 0.00;
                            $invNo = generate_document_number(PREFIX_INVOICE, 'sales_invoices', 'invoice_number');
                            $cBal  = recalculate_customer_balance((int)$ord['customer_id']);

                            $stmtInv->execute([
                                $invNo, $delDate, $ordId, $lsId, $ord['customer_id'],
                                $ord['booker_id'], $smId, $ord['area_id'], $ord['pricing_mode'] ?? 'wholesale', $ord['discount_mode'] ?? 'item_rate', (int)($ord['free_loose_pieces'] ?? 0),
                                $ord['gross_amount'], $itemD, $extD, $subP, $ord['net_amount'], $cBal, $userId,
                            ]);
                            $invId = (int)db()->lastInsertId();
                            $oIts = db_fetch_all("SELECT * FROM order_items WHERE order_id = ?", [$ordId]);
                            foreach ($oIts as $toi) {
                                $stmtInvItem->execute([
                                    $invId, $toi['product_id'], $toi['unit_id'],
                                    $toi['carton_qty'], $toi['pack_qty'], $toi['pcs_qty'],
                                    $toi['quantity'], $toi['rate'], $toi['discount_percent'],
                                    $toi['discount_amount'], $toi['line_total'],
                                ]);
                            }
                        }
                    }
                };

                if ($mode === 'cancel') {
                    $lsId = (int)$payload['load_sheet_id'];
                    $sheet = db_fetch_one("SELECT * FROM load_sheets WHERE id = ? FOR UPDATE", [$lsId]);
                    if (!$sheet || $sheet['status'] === 'cancelled' || $sheet['status'] === 'returned_closed') {
                        throw new Exception("Load sheet #{$payload['load_number']} cannot be cancelled.");
                    }
                    if ($sheet['status'] === 'issued') {
                        $items = db_fetch_all("SELECT * FROM load_sheet_items WHERE load_sheet_id = ?", [$lsId]);
                        foreach ($items as $it) {
                            $lq = (float)$it['loaded_qty'];
                            if ($lq > 0) {
                                record_stock_movement([
                                    'product_id'     => (int)$it['product_id'],
                                    'warehouse_id'   => (int)$sheet['warehouse_id'],
                                    'movement_type'  => 'stock_adjustment_add',
                                    'reference_type' => 'load_sheet',
                                    'reference_id'   => $lsId,
                                    'qty_in'         => $lq,
                                    'qty_out'        => 0,
                                    'unit_cost'      => round((float)$it['total_amount'] / $lq, 6),
                                    'total_cost'     => (float)$it['total_amount'],
                                    'remarks'        => "Stock reversal for cancelled Load Sheet #{$sheet['load_number']}",
                                    'condition_type' => 'saleable',
                                ]);
                            }
                        }
                        $invs = db_fetch_all("SELECT id, status FROM sales_invoices WHERE load_sheet_id = ?", [$lsId]);
                        foreach ($invs as $iv) {
                            if ($iv['status'] === 'settled') throw new Exception("Invoice #{$iv['id']} on this load sheet is already settled.");
                            db()->prepare("UPDATE sales_invoices SET status = 'cancelled', cancel_reason = 'Load sheet cancelled', cancelled_at = NOW() WHERE id = ?")->execute([$iv['id']]);
                        }
                    }
                    $oLinks = db_fetch_all("SELECT order_id FROM load_sheet_orders WHERE load_sheet_id = ?", [$lsId]);
                    $stmtOrd = db()->prepare("UPDATE orders SET status = 'confirmed', updated_at = NOW() WHERE id = ?");
                    foreach ($oLinks as $ol) $stmtOrd->execute([(int)$ol['order_id']]);
                    db()->prepare("UPDATE load_sheets SET status = 'cancelled', updated_at = NOW() WHERE id = ?")->execute([$lsId]);
                    log_audit('cancel_load_sheet', 'loading', (string)$lsId, "Cancelled Load Sheet #{$sheet['load_number']} via AI");
                    log_audit('ai_action_load_sheet_cancel', 'ai_assistant', (string)$lsId, "AI cancelled Load Sheet #{$sheet['load_number']}");
                    return ['ls_id' => $lsId, 'ls_number' => $sheet['load_number'], 'msg' => "Load Sheet #{$sheet['load_number']} cancelled & orders/stock restored!"];
                }

                if ($mode === 'issue_existing') {
                    $lsId = (int)$payload['load_sheet_id'];
                    $sheet = db_fetch_one("SELECT * FROM load_sheets WHERE id = ? FOR UPDATE", [$lsId]);
                    if (!$sheet || $sheet['status'] !== 'draft') throw new Exception("Load sheet is no longer draft.");
                    $items = db_fetch_all("SELECT lsi.*, p.product_name FROM load_sheet_items lsi JOIN products p ON p.id = lsi.product_id WHERE lsi.load_sheet_id = ?", [$lsId]);
                    foreach ($items as $it) {
                        $avail = (float)(db_fetch_val("SELECT saleable_qty FROM stock_balances WHERE warehouse_id = ? AND product_id = ?", [(int)$sheet['warehouse_id'], (int)$it['product_id']]) ?: 0);
                        if ($avail < (float)$it['required_qty']) throw new Exception("Insufficient stock for {$it['product_name']}");
                    }
                    db()->prepare("UPDATE load_sheets SET status = 'issued', issued_at = NOW(), issued_by = ?, updated_at = NOW() WHERE id = ?")->execute([$userId, $lsId]);
                    $stmtUpd = db()->prepare("UPDATE load_sheet_items SET loaded_qty = required_qty WHERE id = ?");
                    foreach ($items as $it) {
                        $stmtUpd->execute([(int)$it['id']]);
                        $rq = (float)$it['required_qty'];
                        record_stock_movement([
                            'product_id'     => (int)$it['product_id'],
                            'warehouse_id'   => (int)$sheet['warehouse_id'],
                            'movement_type'  => 'sales_dispatch',
                            'reference_type' => 'load_sheet',
                            'reference_id'   => $lsId,
                            'qty_in'         => 0,
                            'qty_out'        => $rq,
                            'unit_cost'      => $rq > 0 ? round((float)$it['total_amount'] / $rq, 6) : 0,
                            'total_cost'     => (float)$it['total_amount'],
                            'remarks'        => "Stock dispatch for Load Sheet #{$sheet['load_number']}",
                            'condition_type' => 'saleable',
                        ]);
                    }
                    $ordIds = array_column(db_fetch_all("SELECT order_id FROM load_sheet_orders WHERE load_sheet_id = ?", [$lsId]), 'order_id');
                    $issueAndBuildInvoices($lsId, $sheet['load_number'], (int)$sheet['warehouse_id'], (int)$sheet['salesman_id'], $sheet['delivery_date'], $ordIds);
                    log_audit('issue_load_sheet', 'loading', (string)$lsId, "Issued Load Sheet #{$sheet['load_number']} via AI");
                    log_audit('ai_action_load_sheet_issue', 'ai_assistant', (string)$lsId, "AI issued Load Sheet #{$sheet['load_number']}");
                    return ['ls_id' => $lsId, 'ls_number' => $sheet['load_number'], 'msg' => "Load Sheet #{$sheet['load_number']} issued & bills generated!"];
                }

                // create_draft or create_issue
                $orderIds = array_map('intval', (array)$payload['order_ids']);
                $ph = implode(',', array_fill(0, count($orderIds), '?'));
                $orderItems = db_fetch_all("
                    SELECT oi.*, p.product_name, p.base_unit_id
                    FROM order_items oi
                    JOIN products p ON p.id = oi.product_id
                    JOIN orders o ON o.id = oi.order_id
                    WHERE oi.order_id IN ({$ph}) AND o.status = 'confirmed'
                ", $orderIds);
                if (empty($orderItems)) throw new Exception('Selected orders are no longer confirmed.');

                $agg = [];
                $totLoadAmt = 0.0;
                foreach ($orderItems as $oi) {
                    $pid = (int)$oi['product_id'];
                    if (!isset($agg[$pid])) {
                        $agg[$pid] = ['product_id' => $pid, 'unit_id' => (int)$oi['base_unit_id'], 'product_name' => $oi['product_name'], 'carton_qty' => 0.0, 'pack_qty' => 0.0, 'pcs_qty' => 0.0, 'req' => 0.0, 'rate' => (float)$oi['rate'], 'tot' => 0.0];
                    }
                    $agg[$pid]['carton_qty'] += (float)$oi['carton_qty'];
                    $agg[$pid]['pack_qty']   += (float)$oi['pack_qty'];
                    $agg[$pid]['pcs_qty']    += (float)$oi['pcs_qty'];
                    $agg[$pid]['req']        += (float)$oi['quantity'];
                    $agg[$pid]['tot']        += (float)$oi['line_total'];
                    $totLoadAmt              += (float)$oi['line_total'];
                }
                $whId = (int)$payload['warehouse_id'];
                foreach ($agg as $pid => $a) {
                    $avail = (float)(db_fetch_val("SELECT saleable_qty FROM stock_balances WHERE warehouse_id = ? AND product_id = ?", [$whId, $pid]) ?: 0);
                    if ($avail < $a['req']) throw new Exception("Insufficient stock for {$a['product_name']}");
                }

                $lsNum = generate_document_number(PREFIX_LOAD, 'load_sheets', 'load_number');
                $isIssue = ($mode === 'create_issue');
                $st = $isIssue ? 'issued' : 'draft';
                db()->prepare("
                    INSERT INTO load_sheets (
                        load_number, load_date, delivery_date, salesman_id, warehouse_id,
                        total_orders, total_amount, status, remarks, created_by, issued_at, issued_by, created_at
                    ) VALUES (?, CURDATE(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
                ")->execute([
                    $lsNum, $payload['delivery_date'], (int)$payload['salesman_id'], $whId,
                    count($orderIds), $totLoadAmt, $st, $payload['remarks'], $userId,
                    $isIssue ? date('Y-m-d H:i:s') : null, $isIssue ? $userId : null,
                ]);
                $lsId = (int)db()->lastInsertId();

                $stmtLso = db()->prepare("INSERT INTO load_sheet_orders (load_sheet_id, order_id, created_at) VALUES (?, ?, NOW())");
                foreach ($orderIds as $oid) $stmtLso->execute([$lsId, $oid]);

                $stmtLsi = db()->prepare("
                    INSERT INTO load_sheet_items (
                        load_sheet_id, product_id, unit_id, carton_qty, pack_qty, pcs_qty, ordered_qty, required_qty,
                        loaded_qty, short_qty, returned_qty, rate, total_amount, created_at
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, ?, NOW())
                ");
                foreach ($agg as $a) {
                    $lq = $isIssue ? $a['req'] : 0.0;
                    $stmtLsi->execute([$lsId, $a['product_id'], $a['unit_id'], $a['carton_qty'], $a['pack_qty'], $a['pcs_qty'], $a['req'], $a['req'], $lq, $a['rate'], $a['tot']]);
                    if ($isIssue) {
                        record_stock_movement([
                            'product_id'     => $a['product_id'],
                            'warehouse_id'   => $whId,
                            'movement_type'  => 'sales_dispatch',
                            'reference_type' => 'load_sheet',
                            'reference_id'   => $lsId,
                            'qty_in'         => 0,
                            'qty_out'        => $a['req'],
                            'unit_cost'      => $a['req'] > 0 ? round($a['tot'] / $a['req'], 6) : 0,
                            'total_cost'     => $a['tot'],
                            'remarks'        => "Stock dispatch for Load Sheet #{$lsNum}",
                            'condition_type' => 'saleable',
                        ]);
                    }
                }
                if ($isIssue) {
                    $issueAndBuildInvoices($lsId, $lsNum, $whId, (int)$payload['salesman_id'], $payload['delivery_date'], $orderIds);
                }
                log_audit('create_load_sheet', 'loading', (string)$lsId, "Created Load Sheet #{$lsNum} ({$st}) via AI");
                log_audit('ai_action_load_sheet', 'ai_assistant', (string)$lsId, "AI created Load Sheet #{$lsNum} ({$st})");
                return ['ls_id' => $lsId, 'ls_number' => $lsNum, 'msg' => $isIssue ? "Load Sheet #{$lsNum} dispatched & invoices created!" : "Draft Load Sheet #{$lsNum} saved!"];
            });
            unset($_SESSION['ai_pending_actions'][$actionToken]);
            return [
                'action_type'      => 'load_sheet',
                'reference_number' => $result['ls_number'],
                'summary'          => $result['msg'],
                'view_url'         => $canErp ? (APP_URL . '/modules/loading/view.php?id=' . $result['ls_id']) : null,
            ];

        case 'invoice_cancel':
            if (!ai_can_perform_action('invoice_cancel', $ctx)) {
                throw new Exception('Permission denied to cancel invoices.');
            }
            $invId = (int)$payload['invoice_id'];
            $reason = (string)$payload['reason'];
            $invNum = db_transaction(function () use ($invId, $reason) {
                $inv = db_fetch_one("SELECT * FROM sales_invoices WHERE id = ? FOR UPDATE", [$invId]);
                if (!$inv || $inv['status'] === 'cancelled') throw new Exception('Invoice already cancelled or missing.');
                if ($inv['status'] === 'settled') throw new Exception('Settled bills cannot be cancelled directly.');

                if (empty($inv['load_sheet_id'])) {
                    $items = db_fetch_all("SELECT * FROM sales_invoice_items WHERE invoice_id = ?", [$invId]);
                    foreach ($items as $it) {
                        $rq = (float)$it['quantity'];
                        if ($rq > 0) {
                            record_stock_movement([
                                'product_id'     => (int)$it['product_id'],
                                'warehouse_id'   => 1,
                                'movement_type'  => 'stock_adjustment_add',
                                'reference_type' => 'adjustment',
                                'reference_id'   => $invId,
                                'qty_in'         => $rq,
                                'qty_out'        => 0,
                                'unit_cost'      => round((float)$it['line_total'] / $rq, 6),
                                'total_cost'     => (float)$it['line_total'],
                                'remarks'        => "Stock reversal for cancelled invoice #{$inv['invoice_number']}",
                                'condition_type' => 'saleable',
                            ]);
                        }
                    }
                }

                $pat = "%#{$inv['invoice_number']}%";
                $jes = db_fetch_all("
                    SELECT id FROM journal_entries
                    WHERE reference_id = ? AND (reference_type IN ('invoice','sales_invoice') OR ((reference_type='' OR reference_type IS NULL) AND narration LIKE ?))
                ", [$invId, $pat]);
                $accs = [];
                foreach ($jes as $je) {
                    foreach (db_fetch_all("SELECT DISTINCT account_id FROM journal_entry_lines WHERE journal_entry_id = ?", [$je['id']]) as $lr) {
                        $accs[(int)$lr['account_id']] = true;
                    }
                    db()->prepare("DELETE FROM journal_entries WHERE id = ?")->execute([$je['id']]);
                }
                foreach (array_keys($accs) as $aid) recalculate_account_balance((int)$aid);
                db()->prepare("UPDATE sales_invoices SET status = 'cancelled', cancel_reason = ?, cancelled_at = NOW(), updated_at = NOW() WHERE id = ?")->execute([$reason, $invId]);
                if (!empty($inv['customer_id'])) recalculate_customer_balance((int)$inv['customer_id']);

                log_audit('cancel_invoice', 'invoices', (string)$invId, "Cancelled invoice #{$inv['invoice_number']} via AI: {$reason}");
                log_audit('ai_action_invoice_cancel', 'ai_assistant', (string)$invId, "AI cancelled Invoice #{$inv['invoice_number']}: {$reason}");
                return $inv['invoice_number'];
            });
            unset($_SESSION['ai_pending_actions'][$actionToken]);
            return [
                'action_type'      => 'invoice_cancel',
                'reference_number' => $invNum,
                'summary'          => "Invoice #{$invNum} cancelled cleanly & ledger/stock restored!",
                'view_url'         => $canErp ? (APP_URL . '/modules/invoices/index.php') : null,
            ];

        case 'sales_return':
            if (!ai_can_perform_action('sales_return', $ctx)) {
                throw new Exception('Permission denied to record Sales Returns.');
            }
            $userId = (int)$ctx['user_id'];
            $result = db_transaction(function () use ($payload, $userId) {
                $retNum = generate_document_number(PREFIX_RETURN, 'sales_returns', 'return_number');
                $custId = (int)$payload['customer_id'];
                $invId  = !empty($payload['invoice_id']) ? (int)$payload['invoice_id'] : null;
                $totAmt = (float)$payload['total_amount'];

                db()->prepare("
                    INSERT INTO sales_returns (
                        return_number, invoice_id, customer_id, settlement_id, return_date,
                        total_amount, free_loose_pieces, reason, condition_type, status, stock_settled, created_by, created_at
                    ) VALUES (?, ?, ?, NULL, ?, ?, 0, ?, ?, 'processed', 1, ?, NOW())
                ")->execute([
                    $retNum, $invId, $custId, $payload['return_date'], $totAmt,
                    $payload['reason'], $payload['condition_type'], $userId,
                ]);
                $retId = (int)db()->lastInsertId();

                $stmtItem = db()->prepare("
                    INSERT INTO sales_return_items (
                        sales_return_id, product_id, unit_id, carton_qty, pack_qty, pcs_qty,
                        quantity, rate, discount_percent, amount, reason, condition_type, created_at
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, NOW())
                ");
                foreach ($payload['items'] as $vi) {
                    $stmtItem->execute([
                        $retId, $vi['product_id'], $vi['unit_id'], $vi['carton_qty'], $vi['pack_qty'], $vi['pcs_qty'],
                        $vi['quantity'], $vi['rate'], $vi['amount'], $vi['reason'], $vi['condition_type'],
                    ]);
                    $movType = ($vi['condition_type'] === 'damaged' || $vi['condition_type'] === 'expired') ? 'sales_return_damaged' : 'sales_return_saleable';
                    $rq = (float)$vi['base_pieces'];
                    $ra = (float)$vi['amount'];
                    record_stock_movement([
                        'product_id'     => $vi['product_id'],
                        'warehouse_id'   => 1,
                        'movement_type'  => $movType,
                        'reference_type' => 'sales_return',
                        'reference_id'   => $retId,
                        'qty_in'         => $rq,
                        'qty_out'        => 0,
                        'unit_cost'      => $rq > 0 ? round($ra / $rq, 6) : 0,
                        'total_cost'     => $ra,
                        'remarks'        => "Sales return #{$retNum} ({$vi['condition_type']})",
                        'condition_type' => $vi['condition_type'],
                    ]);
                }

                post_journal_entry([
                    'entry_date'     => $payload['return_date'],
                    'reference_type' => 'sales_return',
                    'reference_id'   => $retId,
                    'narration'      => "Sales Return #{$retNum} ({$payload['condition_type']})",
                    'created_by'     => $userId,
                ], [
                    ['account_id' => ACC_RETURNS, 'debit' => $totAmt, 'credit' => 0.00, 'description' => "Sales Return Voucher #{$retNum}"],
                    ['account_id' => ACC_RECEIVABLES, 'debit' => 0.00, 'credit' => $totAmt, 'party_type' => 'customer', 'party_id' => $custId, 'description' => "Credit note for goods returned #{$retNum}"],
                ]);
                recalculate_customer_balance($custId);

                if ($invId > 0) {
                    $invFin = db_fetch_one("SELECT net_amount, paid_amount, COALESCE(settlement_discount, 0) AS sdisc FROM sales_invoices WHERE id = ?", [$invId]);
                    if ($invFin) {
                        $sumRets = round((float)db_fetch_val("SELECT COALESCE(SUM(total_amount),0) FROM sales_returns WHERE invoice_id = ? AND status = 'processed'", [$invId]), 2);
                        $newCred = max(0.0, round((float)$invFin['net_amount'] - (float)$invFin['paid_amount'] - $sumRets - (float)$invFin['sdisc'], 2));
                        db()->prepare("UPDATE sales_invoices SET return_amount = ?, credit_amount = ?, updated_at = NOW() WHERE id = ?")->execute([$sumRets, $newCred, $invId]);
                    }
                }

                log_audit('create_return', 'returns', (string)$retId, "Recorded Sales Return #{$retNum} for {$payload['shop_name']} (Rs. " . number_format($totAmt, 2) . ") via AI");
                log_audit('ai_action_sales_return', 'ai_assistant', (string)$retId, "AI recorded Sales Return #{$retNum} ({$payload['shop_name']})");
                return ['ret_id' => $retId, 'ret_number' => $retNum];
            });
            unset($_SESSION['ai_pending_actions'][$actionToken]);
            return [
                'action_type'      => 'sales_return',
                'reference_number' => $result['ret_number'],
                'summary'          => "Sales Return {$result['ret_number']} saved, stock restocked & customer balance updated!",
                'view_url'         => $canErp ? (APP_URL . '/modules/returns/view.php?id=' . $result['ret_id']) : null,
            ];

        case 'supplier_create':
            if (!ai_can_perform_action('supplier_create', $ctx)) {
                throw new Exception('Permission denied to create suppliers.');
            }
            $userId = (int)$ctx['user_id'];
            $result = db_transaction(function () use ($payload, $userId) {
                $dup = db_fetch_val("SELECT id FROM suppliers WHERE LOWER(supplier_name) = LOWER(?) AND is_deleted = 0 LIMIT 1", [$payload['supplier_name']]);
                if ($dup) throw new Exception("Supplier '{$payload['supplier_name']}' already exists.");
                $code = (string)$payload['supplier_code'];
                while (db_fetch_val("SELECT 1 FROM suppliers WHERE supplier_code = ? LIMIT 1", [$code])) {
                    $code = 'SUP-' . sprintf('%05d', ((int)preg_replace('/\D/', '', $code)) + 1);
                }
                $openBal = (float)$payload['opening_balance'];
                db()->prepare("
                    INSERT INTO suppliers (
                        supplier_code, supplier_name, company_name, contact_person, phone,
                        email, address, city, opening_balance, current_balance, notes, is_active, created_at
                    ) VALUES (?, ?, ?, ?, ?, '', ?, ?, ?, ?, ?, 1, NOW())
                ")->execute([
                    $code, $payload['supplier_name'], $payload['company_name'], $payload['contact_person'],
                    $payload['phone'], $payload['address'], $payload['city'], $openBal, $openBal, $payload['notes'],
                ]);
                $supId = (int)db()->lastInsertId();

                if ($openBal > 0) {
                    post_journal_entry([
                        'entry_date'     => date('Y-m-d'),
                        'reference_type' => 'opening',
                        'reference_id'   => $supId,
                        'narration'      => "Opening Payable Balance for Supplier: {$payload['supplier_name']}",
                        'created_by'     => $userId,
                    ], [
                        ['account_id' => ACC_CAPITAL, 'debit' => $openBal, 'credit' => 0.00, 'description' => "Opening debit reserve for {$payload['supplier_name']}"],
                        ['account_id' => ACC_PAYABLES, 'debit' => 0.00, 'credit' => $openBal, 'party_type' => 'supplier', 'party_id' => $supId, 'description' => "Opening payable balance for {$payload['supplier_name']}"],
                    ]);
                }

                log_audit('create_supplier', 'suppliers', (string)$supId, "Created supplier: {$payload['supplier_name']} ({$code}) via AI");
                log_audit('ai_action_supplier_create', 'ai_assistant', (string)$supId, "AI registered supplier {$payload['supplier_name']} ({$code})");
                return ['supplier_id' => $supId, 'supplier_code' => $code];
            });
            unset($_SESSION['ai_pending_actions'][$actionToken]);
            return [
                'action_type'      => 'supplier_create',
                'reference_number' => $result['supplier_code'],
                'summary'          => "Supplier '{$payload['supplier_name']}' ({$result['supplier_code']}) registered cleanly!",
                'view_url'         => $canErp ? (APP_URL . '/modules/suppliers/index.php') : null,
            ];

        default:
            throw new Exception("Unsupported action type '{$type}'.");
    }
}
