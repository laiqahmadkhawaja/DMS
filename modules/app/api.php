<?php
/**
 * DMS - Mobile App Backend API
 * Handles Order Booking, Delivery Run Entries, Field Returns, Warehouse Verification, and Cashier Handover
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/response.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';
require_once INCLUDES_PATH . '/inventory_functions.php';
require_once INCLUDES_PATH . '/accounting_functions.php';
require_once INCLUDES_PATH . '/mobile_app_helpers.php';

header('Content-Type: application/json; charset=utf-8');

if (!is_logged_in()) {
    json_error('Session expired. Please log in again.', [], 401);
}

if (!can_access_mobile_app()) {
    json_error('Access denied: Your role does not permit Mobile App access.', [], 403);
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';

$isBookerScoped       = is_booker_scoped_user();
$scopedBookerId       = get_scoped_booker_id(); // 0 = unrestricted, >0 = strict booker_id, -1 = unlinked SRO/booker fail-closed
$canSwitchMobileStaff = !$isBookerScoped && (has_permission('mobile_switch_staff') || can_access_erp());
$isFieldOnlyUser      = is_field_staff() || $isBookerScoped;

try {
    switch ($action) {
        // -------------------------------------------------------------
        // 1. INITIAL APP DATA
        // -------------------------------------------------------------
        case 'init':
            $userId = current_user_id();
            $currentUser = db_fetch_one("SELECT id, username, full_name, phone FROM users WHERE id = ?", [$userId]);

            $canBookOrder       = has_permission('mobile_order_book');
            $canCreateRet       = has_permission('mobile_returns_create');
            $canCollectRecovery = has_permission('mobile_recovery_collect');
            $canViewRecovery    = has_permission('mobile_recovery_view');
            $canViewReports     = !$isBookerScoped && has_permission('mobile_reports_view');
            $canVerifyCashier   = has_permission('mobile_verify_cashier');
            $canCustomerLedger  = has_any_permission(['mobile_customer_ledger', 'customers_statement']);
            $needCatalog        = $canBookOrder || $canCreateRet;
            $needAreas          = $needCatalog || $canViewRecovery || $canCollectRecovery || $canViewReports || $canCustomerLedger;

            $salesmen = $canSwitchMobileStaff ? db_fetch_all("
                SELECT id, employee_code, salesman_name, phone, vehicle_number, assigned_area_id 
                FROM salesmen 
                WHERE is_deleted = 0 AND is_active = 1 
                ORDER BY salesman_name ASC
            ") : [];

            $bookers = $canSwitchMobileStaff ? db_fetch_all("
                SELECT id, booker_code, booker_name, phone 
                FROM bookers 
                WHERE is_deleted = 0 AND is_active = 1 
                ORDER BY booker_name ASC
            ") : [];

            $areas = $needAreas ? db_fetch_all("
                SELECT id, area_code, area_name 
                FROM areas 
                WHERE is_deleted = 0 AND is_active = 1 
                ORDER BY area_name ASC
            ") : [];

            $accounts = ($canCollectRecovery || $canVerifyCashier || $canViewReports) ? db_fetch_all("
                SELECT id, account_code, account_name, sub_type, current_balance
                FROM accounts
                WHERE sub_type IN ('cash', 'bank', 'wallet') AND is_active = 1
                ORDER BY FIELD(sub_type, 'cash', 'bank', 'wallet'), account_code ASC
            ") : [];

            $categories = $needCatalog ? db_fetch_all("
                SELECT id, category_name 
                FROM product_categories 
                WHERE is_active = 1 
                ORDER BY category_name ASC
            ") : [];

            $products = $needCatalog ? db_fetch_all("
                SELECT 
                    p.id, p.product_name, p.product_code, p.barcode, p.category_id, p.brand_id,
                    cat.category_name,
                    p.carton_rate, p.piece_rate, p.wholesale_rate, p.retail_rate, p.retail_carton_rate, p.retail_piece_rate, p.default_sale_rate,
                    p.carton_qty, p.pack_qty, p.packing_description, p.base_unit_id,
                    u.symbol as unit_symbol, u.unit_name,
                    COALESCE(sb.saleable_qty, 0) as saleable_qty
                FROM products p
                JOIN units u ON u.id = p.base_unit_id
                LEFT JOIN product_categories cat ON cat.id = p.category_id
                LEFT JOIN stock_balances sb ON p.id = sb.product_id AND sb.warehouse_id = 1
                WHERE p.is_deleted = 0 AND p.is_active = 1
                ORDER BY p.product_name ASC
            ") : [];

            // Format packaging ratios and Wholesale / MRP pricing tiers for fast mobile cart calculation
            foreach ($products as &$p) {
                $ratios = get_product_packaging_ratios($p);
                $packsPerCtn = (float)$ratios['packs_per_ctn'];
                $pcsPerPack  = (float)$ratios['pcs_per_pack'];
                $pcsPerCtn   = (float)$ratios['pcs_per_ctn'];

                $p['packs_per_ctn'] = $packsPerCtn;
                $p['pcs_per_pack']  = $pcsPerPack;
                $p['pcs_per_ctn']   = $pcsPerCtn;

                // Wholesale rates
                $wsCarton = (float)($p['carton_rate'] > 0 ? $p['carton_rate'] : ($p['wholesale_rate'] ?: 0));
                $wsPack   = $packsPerCtn > 0 ? round($wsCarton / $packsPerCtn, 2) : $wsCarton;
                $wsPiece  = (float)($p['piece_rate'] > 0 ? $p['piece_rate'] : ($pcsPerCtn > 0 ? round($wsCarton / $pcsPerCtn, 2) : $wsCarton));

                // Retail / MRP rates
                $mrpCarton = (float)($p['retail_carton_rate'] > 0 ? $p['retail_carton_rate'] : ($p['retail_rate'] > 0 ? $p['retail_rate'] : $wsCarton));
                $mrpPack   = $packsPerCtn > 0 ? round($mrpCarton / $packsPerCtn, 2) : $mrpCarton;
                $mrpPiece  = (float)($p['retail_piece_rate'] > 0 ? $p['retail_piece_rate'] : ($pcsPerCtn > 0 ? round($mrpCarton / $pcsPerCtn, 2) : $mrpCarton));

                $p['wholesale_carton_rate'] = $wsCarton;
                $p['wholesale_pack_rate']   = $wsPack;
                $p['wholesale_piece_rate']  = $wsPiece;

                $p['mrp_carton_rate']       = $mrpCarton;
                $p['mrp_pack_rate']         = $mrpPack;
                $p['mrp_piece_rate']        = $mrpPiece;

                // Backwards-compatible aliases
                $p['carton_rate']  = $wsCarton;
                $p['pack_rate']    = $wsPack;
                $p['piece_rate']   = $wsPiece;
                $p['saleable_qty'] = (float)$p['saleable_qty'];
            }
            unset($p);

            // Resolve staff identity & linked salesman/booker records
            $linkedSalesman = (!$isBookerScoped && function_exists('get_current_salesman')) ? get_current_salesman() : null;
            $linkedBooker   = $isBookerScoped
                ? get_scoped_booker_record()
                : (function_exists('get_current_booker') ? get_current_booker() : null);

            $assignedSalesmanId = $linkedSalesman ? (int)$linkedSalesman['id'] : 0;
            $assignedBookerId   = $linkedBooker ? (int)$linkedBooker['id'] : 0;

            $isField = $isFieldOnlyUser;
            $staffRole = 'ERP Staff';
            $staffName = $currentUser['full_name'] ?? 'Staff';
            $staffVehicle = '';

            if ($isBookerScoped) {
                $staffRole = has_role('sro') ? 'SRO / Order Booker' : 'Order Booker';
                if ($linkedBooker) {
                    $staffName = $linkedBooker['booker_name'];
                }
            } elseif (in_array('salesman', $_SESSION['roles'] ?? [], true)) {
                $staffRole = 'Delivery Salesman';
                if ($linkedSalesman) {
                    $staffName = $linkedSalesman['salesman_name'];
                    $staffVehicle = $linkedSalesman['vehicle_number'] ?? '';
                }
            } elseif (in_array('booker', $_SESSION['roles'] ?? [], true)) {
                $staffRole = 'Order Booker';
                if ($linkedBooker) {
                    $staffName = $linkedBooker['booker_name'];
                }
            } elseif (!empty($_SESSION['roles'])) {
                $staffRole = ucwords(str_replace('_', ' ', (string)$_SESSION['roles'][0]));
                if ($linkedSalesman) {
                    $staffName = $linkedSalesman['salesman_name'];
                    $staffVehicle = $linkedSalesman['vehicle_number'] ?? '';
                } elseif ($linkedBooker) {
                    $staffName = $linkedBooker['booker_name'];
                }
            }

            json_success('Initial app data loaded', [
                'user'                 => $currentUser,
                'is_field_staff'       => $isField,
                'is_booker_scoped'     => $isBookerScoped,
                'scoped_booker_id'     => $scopedBookerId,
                'can_switch_staff'     => $canSwitchMobileStaff,
                'staff_name'           => $staffName,
                'staff_role'           => $staffRole,
                'staff_vehicle'        => $staffVehicle,
                'assigned_salesman_id' => $assignedSalesmanId,
                'assigned_booker_id'   => $assignedBookerId,
                'salesmen'             => $salesmen,
                'bookers'              => $bookers,
                'areas'                => $areas,
                'accounts'             => $accounts,
                'categories'           => $categories,
                'products'             => $products,
                'default_salesman_id'  => $assignedSalesmanId,
                'default_booker_id'    => $assignedBookerId,
                'distributor_name'     => get_setting('distributor_name', CLIENT_NAME),
                'currency'             => get_setting('currency_symbol', 'Rs.'),
                'pharma_enabled'       => function_exists('is_pharma_feature_enabled') && is_pharma_feature_enabled(),
                'permissions'          => [
                    'home_kpis'         => has_permission('mobile_home_kpis'),
                    'order_book'        => $canBookOrder,
                    'order_pricing'     => has_permission('mobile_order_pricing_mode'),
                    'order_free_loose'  => has_permission('mobile_order_free_loose'),
                    'booker_analytics'  => has_permission('mobile_booker_analytics'),
                    'customer_ledger'   => $canCustomerLedger,
                    'delivery_view'     => has_permission('mobile_delivery_view'),
                    'delivery_update'   => has_permission('mobile_delivery_update'),
                    'delivery_handover' => has_permission('mobile_delivery_handover'),
                    'recovery_view'     => $canViewRecovery,
                    'recovery_collect'  => $canCollectRecovery,
                    'returns_view'      => has_permission('mobile_returns_view'),
                    'returns_create'    => $canCreateRet,
                    'verify_warehouse'  => has_permission('mobile_verify_warehouse'),
                    'verify_cashier'    => $canVerifyCashier,
                    'reports_view'      => $canViewReports,
                    'switch_staff'      => $canSwitchMobileStaff,
                    'review_approvals'  => can_review_field_approvals(),
                ],
            ]);
            break;

        // -------------------------------------------------------------
        // 2. FETCH CUSTOMERS (WITH LIVE OUTSTANDING BALANCE)
        // -------------------------------------------------------------
        case 'customers':
        case 'debtor_customers':
            if (!has_any_permission(['mobile_order_book', 'mobile_recovery_view', 'mobile_recovery_collect', 'mobile_booker_analytics', 'mobile_reports_view', 'mobile_customer_ledger', 'customers_statement', 'customers_view'])) {
                json_error('Permission denied to view mobile customer directory.', [], 403);
            }
            $areaId          = isset($_GET['area_id']) ? (int)$_GET['area_id'] : 0;
            $bookerId        = isset($_GET['booker_id']) ? (int)$_GET['booker_id'] : 0;
            $includeInactive = !empty($_GET['include_inactive']);
            $debtorsOnly     = ($action === 'debtor_customers')
                ? (isset($_GET['debtors_only']) ? (int)$_GET['debtors_only'] : 1)
                : (int)($_GET['debtors_only'] ?? 0);
            $search          = isset($_GET['q']) ? trim($_GET['q']) : '';

            $sql = "
                SELECT 
                    c.id, c.customer_code, c.shop_name, c.owner_name, c.phone, c.address,
                    c.area_id, a.area_name, c.booker_id, b.booker_name,
                    c.credit_limit, c.current_balance, c.default_discount_percent, c.is_active
                FROM customers c
                LEFT JOIN areas a ON a.id = c.area_id
                LEFT JOIN bookers b ON b.id = c.booker_id
                WHERE c.is_deleted = 0
            ";
            if (!$includeInactive && $debtorsOnly !== 1) {
                $sql .= " AND c.is_active = 1";
            }
            $params = [];

            if ($scopedBookerId !== 0) {
                $sql .= apply_customer_booker_scope_sql('c', $params, $scopedBookerId);
            } elseif ($bookerId > 0) {
                $sql .= " AND c.booker_id = ?";
                $params[] = $bookerId;
            }

            if ($areaId > 0) {
                $sql .= " AND c.area_id = ?";
                $params[] = $areaId;
            }
            if ($debtorsOnly === 1) {
                $sql .= " AND c.current_balance > 0.01";
            }
            if (!empty($search)) {
                $sql .= " AND (c.shop_name LIKE ? OR c.owner_name LIKE ? OR c.customer_code LIKE ? OR c.phone LIKE ? OR a.area_name LIKE ?)";
                $like = "%{$search}%";
                $params[] = $like;
                $params[] = $like;
                $params[] = $like;
                $params[] = $like;
                $params[] = $like;
            }

            $sql .= ($action === 'debtor_customers')
                ? " ORDER BY c.current_balance DESC, c.shop_name ASC"
                : " ORDER BY c.shop_name ASC";
            $customers = db_fetch_all($sql, $params);

            json_success('Customers retrieved', $customers);
            break;

        // -------------------------------------------------------------
        // 2B. CUSTOMER FULL KHATA / LEDGER STATEMENT (BOOKER-SCOPED SAFE)
        // -------------------------------------------------------------
        case 'customer_ledger':
            if (!has_any_permission(['mobile_customer_ledger', 'customers_statement', 'customers_ledger', 'customers_view'])) {
                json_error('Permission denied to view customer ledger statement.', [], 403);
            }
            $customerId = (int)($_GET['customer_id'] ?? 0);
            if ($customerId <= 0) {
                json_error('Customer ID is required.');
            }
            if (!can_user_access_customer($customerId)) {
                json_error('Access denied: This customer is not linked to your Order Booker account.', [], 403);
            }

            $custRow = db_fetch_one("
                SELECT c.id, c.customer_code, c.shop_name, c.owner_name, c.phone, c.address,
                       c.credit_limit, c.credit_days, c.current_balance, c.opening_balance,
                       a.area_name, b.booker_name
                FROM customers c
                LEFT JOIN areas a ON a.id = c.area_id
                LEFT JOIN bookers b ON b.id = c.booker_id
                WHERE c.id = ? AND c.is_deleted = 0
            ", [$customerId]);
            if (!$custRow) {
                json_error('Customer not found.', [], 404);
            }

            $rawFrom = trim((string)($_GET['from_date'] ?? ''));
            $rawTo   = trim((string)($_GET['to_date'] ?? ''));
            [$fromDate, $toDate] = resolve_customer_ledger_date_range(
                $customerId,
                $rawFrom !== '' ? clean_input($rawFrom) : null,
                $rawTo !== '' ? clean_input($rawTo) : null
            );

            $liveBalance    = recalculate_customer_balance($customerId);
            $ledgerData     = get_customer_ledger_statement($customerId, $fromDate, $toDate);
            $openingBalance = (float)($ledgerData['opening_balance'] ?? 0);
            $runningBal     = $openingBalance;
            $totalDebit     = 0.0;
            $totalCredit    = 0.0;
            $formattedRows  = [];

            foreach (($ledgerData['entries'] ?? []) as $entry) {
                $dr = (float)($entry['debit'] ?? 0);
                $cr = (float)($entry['credit'] ?? 0);
                $totalDebit  += $dr;
                $totalCredit += $cr;
                $runningBal  += ($dr - $cr);

                $formattedRows[] = [
                    'id'              => (int)($entry['id'] ?? 0),
                    'entry_date'      => (string)($entry['entry_date'] ?? ''),
                    'entry_number'    => (string)($entry['entry_number'] ?? ''),
                    'reference_type'  => (string)($entry['reference_type'] ?? ''),
                    'reference_id'    => (int)($entry['reference_id'] ?? 0),
                    'description'     => (string)($entry['description'] ?? ''),
                    'debit'           => round($dr, 2),
                    'credit'          => round($cr, 2),
                    'running_balance' => round($runningBal, 2),
                ];
            }

            $custRow['current_balance'] = round((float)$liveBalance, 2);

            json_success('Customer ledger statement loaded', [
                'customer'        => $custRow,
                'from_date'       => $fromDate,
                'to_date'         => $toDate,
                'opening_balance' => round($openingBalance, 2),
                'total_debit'     => round($totalDebit, 2),
                'total_credit'    => round($totalCredit, 2),
                'closing_balance' => round($runningBal, 2),
                'live_balance'    => round((float)$liveBalance, 2),
                'entries'         => $formattedRows,
            ]);
            break;

        // -------------------------------------------------------------
        // 3. BOOK ORDER (DIRECT APP ORDER PLACEMENT)
        // -------------------------------------------------------------
        case 'book_order':
            if (!has_permission('mobile_order_book')) {
                json_error('Permission denied to book orders in the Mobile App.', [], 403);
            }

            $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;

            $customerId   = (int)($input['customer_id'] ?? 0);
            $bookerId     = (int)($input['booker_id'] ?? 0);
            $salesmanId   = !empty($input['salesman_id']) ? (int)$input['salesman_id'] : null;
            $orderDate    = !empty($input['order_date']) ? clean_input($input['order_date']) : date('Y-m-d');
            $deliveryDate = !empty($input['delivery_date']) ? clean_input($input['delivery_date']) : date('Y-m-d', strtotime('+1 day'));
            $remarks      = clean_input($input['remarks'] ?? 'Booked via Mobile App');
            $orderStatus  = !empty($input['confirm_now']) ? 'confirmed' : 'confirmed'; // Default confirmed for fast workflow

            $pricingMode = has_permission('mobile_order_pricing_mode')
                ? clean_input($input['pricing_mode'] ?? get_default_pricing_mode())
                : get_default_pricing_mode();
            if ($pricingMode !== 'mrp') {
                $pricingMode = 'wholesale';
            }

            $discountMode = clean_input($input['discount_mode'] ?? 'item_rate');
            if ($discountMode !== 'subtotal') {
                $discountMode = 'item_rate';
            }
            $freeLoosePieces = (has_permission('mobile_order_free_loose') && !empty($input['free_loose_pieces'])) ? 1 : 0;
            $subtotalDiscountPercent = (float)($input['subtotal_discount_percent'] ?? 0);
            $subtotalDiscountAmount  = (float)($input['subtotal_discount_amount'] ?? 0);

            $items = $input['items'] ?? [];
            if ($customerId <= 0) {
                json_error('Please select a customer / shop.');
            }
            if (empty($items) || !is_array($items)) {
                json_error('Please add at least one product to the order cart.');
            }

            $customer = db_fetch_one("SELECT id, area_id, booker_id FROM customers WHERE id = ? AND is_deleted = 0", [$customerId]);
            if (!$customer) {
                json_error('Selected customer does not exist.');
            }
            if (!can_user_access_customer($customerId)) {
                json_error('Access denied: This customer is not linked to your Order Booker account.', [], 403);
            }

            $areaId = (int)$customer['area_id'];
            if ($scopedBookerId > 0) {
                $bookerId = $scopedBookerId;
            } elseif ($bookerId <= 0) {
                $bookerId = (int)($customer['booker_id'] ?: 1);
            }

            // Strictly lock salesman and booker IDs unless permitted to act across all staff
            if ($scopedBookerId === 0 && !$canSwitchMobileStaff && $isFieldOnlyUser) {
                $mySm = function_exists('get_current_salesman') ? get_current_salesman() : null;
                $myBk = function_exists('get_current_booker') ? get_current_booker() : null;
                if ($myBk) {
                    $bookerId = (int)$myBk['id'];
                }
                if ($mySm) {
                    $salesmanId = (int)$mySm['id'];
                }
            }

            db()->beginTransaction();

            $orderNumber = generate_document_number(PREFIX_ORDER, 'orders', 'order_number');
            $userId = current_user_id();

            $grossAmount   = 0.0;
            $discountTotal = 0.0;
            $totalCartons  = 0.0;
            $totalUnits    = 0.0;
            $validItems    = [];

            foreach ($items as $item) {
                $productId = (int)($item['product_id'] ?? 0);
                $cartonQty = (float)($item['carton_qty'] ?? 0);
                $packQty   = (float)($item['pack_qty'] ?? 0);
                $pcsQty    = (float)($item['pcs_qty'] ?? 0);
                $rate      = (float)($item['rate'] ?? 0);
                $discPct   = (float)($item['discount_percent'] ?? 0);
                $unitCode  = strtolower(trim((string)($item['unit'] ?? 'ctn')));

                if ($productId <= 0) continue;
                if ($cartonQty <= 0 && $packQty <= 0 && $pcsQty <= 0) continue;

                $prod = db_fetch_one("SELECT * FROM products WHERE id = ?", [$productId]);
                if (!$prod) continue;

                $ratios = get_product_packaging_ratios($prod);
                $packsPerCtn = (float)$ratios['packs_per_ctn'];
                $pcsPerPack  = (float)$ratios['pcs_per_pack'];
                $pcsPerCtn   = (float)$ratios['pcs_per_ctn'];

                $totalPieces = calculate_base_pieces($cartonQty, $packQty, $pcsQty, $packsPerCtn, $pcsPerPack);
                $cartonEquiv = calculate_carton_equivalent($cartonQty, $packQty, $pcsQty, $packsPerCtn, $pcsPerPack);

                // If Free Loose Pieces scheme is active, loose pieces are not charged
                $billablePcs = $freeLoosePieces ? 0 : $pcsQty;
                $billableBasePieces = calculate_base_pieces($cartonQty, $packQty, $billablePcs, $packsPerCtn, $pcsPerPack);
                $billableCartons    = calculate_carton_equivalent($cartonQty, $packQty, $billablePcs, $packsPerCtn, $pcsPerPack);

                // Determine effective rate if not provided or zero
                if ($rate <= 0) {
                    if ($pricingMode === 'mrp') {
                        $cRate = (float)($prod['retail_carton_rate'] > 0 ? $prod['retail_carton_rate'] : ($prod['retail_rate'] > 0 ? $prod['retail_rate'] : ($prod['carton_rate'] ?: $prod['wholesale_rate'])));
                    } else {
                        $cRate = (float)($prod['carton_rate'] > 0 ? $prod['carton_rate'] : ($prod['wholesale_rate'] ?: 0));
                    }
                    if ($unitCode === 'pcs') {
                        $rate = (float)($pricingMode === 'mrp' && $prod['retail_piece_rate'] > 0 ? $prod['retail_piece_rate'] : ($prod['piece_rate'] > 0 ? $prod['piece_rate'] : ($pcsPerCtn > 0 ? round($cRate / $pcsPerCtn, 2) : $cRate)));
                    } elseif ($unitCode === 'pack' || $unitCode === 'pck') {
                        $rate = $packsPerCtn > 0 ? round($cRate / $packsPerCtn, 2) : $cRate;
                    } else {
                        $rate = $cRate;
                    }
                }

                if ($unitCode === 'pcs') {
                    $lineGross = round($billableBasePieces * $rate, 2);
                    $unitId = 4; // Piece unit
                } elseif ($unitCode === 'pack' || $unitCode === 'pck') {
                    $billablePacks = ($cartonQty * $packsPerCtn) + $packQty + ($pcsPerPack > 0 ? ($billablePcs / $pcsPerPack) : 0);
                    $lineGross = round($billablePacks * $rate, 2);
                    $unitId = 3; // Packet unit
                } else {
                    $lineGross = round($billableCartons * $rate, 2);
                    $unitId = 1; // Carton unit
                }

                if ($discountMode === 'subtotal') {
                    $lineDisc = 0.0;
                    $discPct = 0.0;
                    $lineNet = $lineGross;
                } else {
                    $lineDisc = round($lineGross * ($discPct / 100), 2);
                    $lineNet  = round($lineGross - $lineDisc, 2);
                    $discountTotal += $lineDisc;
                }

                $grossAmount   += $lineGross;
                $totalCartons  += $cartonQty;
                $totalPieces   += $pcsQty;
                $totalUnits    += $totalPieces;

                $validItems[] = [
                    'product_id'       => $productId,
                    'unit_id'          => $unitId,
                    'carton_qty'       => $cartonQty,
                    'pack_qty'         => $packQty,
                    'pcs_qty'          => $pcsQty,
                    'quantity'         => $totalPieces,
                    'rate'             => $rate,
                    'discount_percent' => $discPct,
                    'discount_amount'  => $lineDisc,
                    'line_total'       => $lineNet
                ];
            }

            if (empty($validItems)) {
                db()->rollBack();
                json_error('Order has no valid products with positive quantities.');
            }

            // Apply subtotal discount if subtotal discount mode is chosen
            if ($discountMode === 'subtotal') {
                if ($subtotalDiscountAmount > 0) {
                    $discountTotal = min($grossAmount, $subtotalDiscountAmount);
                    $subtotalDiscountPercent = $grossAmount > 0 ? round(($discountTotal / $grossAmount) * 100, 2) : 0;
                } elseif ($subtotalDiscountPercent > 0) {
                    $discountTotal = round($grossAmount * ($subtotalDiscountPercent / 100), 2);
                    $subtotalDiscountAmount = $discountTotal;
                }
            }

            $netAmount = round(max(0, $grossAmount - $discountTotal), 2);

            $stmtOrd = db()->prepare("
                INSERT INTO orders (
                    order_number, order_date, delivery_date, customer_id, booker_id, 
                    area_id, salesman_id, pricing_mode, discount_mode, free_loose_pieces,
                    subtotal_discount_percent, subtotal_discount_amount,
                    gross_amount, discount_amount, net_amount, total_cartons, total_units,
                    status, remarks, created_by, confirmed_at, created_at
                ) VALUES (
                    ?, ?, ?, ?, ?, 
                    ?, ?, ?, ?, ?,
                    ?, ?,
                    ?, ?, ?, ?, ?, 
                    ?, ?, ?, NOW(), NOW()
                )
            ");
            $stmtOrd->execute([
                $orderNumber, $orderDate, $deliveryDate, $customerId, $bookerId,
                $areaId, $salesmanId, $pricingMode, $discountMode, $freeLoosePieces,
                $subtotalDiscountPercent, $subtotalDiscountAmount,
                $grossAmount, $discountTotal, $netAmount, $totalCartons, $totalUnits,
                $orderStatus, $remarks, $userId
            ]);
            $orderId = (int)db()->lastInsertId();

            $stmtItem = db()->prepare("
                INSERT INTO order_items (
                    order_id, product_id, unit_id, carton_qty, pack_qty, pcs_qty, 
                    quantity, rate, discount_percent, discount_amount, line_total, created_at
                ) VALUES (
                    ?, ?, ?, ?, ?, ?, 
                    ?, ?, ?, ?, ?, NOW()
                )
            ");

            foreach ($validItems as $vi) {
                $stmtItem->execute([
                    $orderId, $vi['product_id'], $vi['unit_id'], $vi['carton_qty'], $vi['pack_qty'], $vi['pcs_qty'],
                    $vi['quantity'], $vi['rate'], $vi['discount_percent'], $vi['discount_amount'], $vi['line_total']
                ]);
            }

            db()->commit();

            json_success("Order #{$orderNumber} placed successfully!", [
                'order_id'      => $orderId,
                'order_number'  => $orderNumber,
                'pricing_mode'  => $pricingMode,
                'gross_amount'  => $grossAmount,
                'discount'      => $discountTotal,
                'net_amount'    => $netAmount,
                'total_cartons' => round($totalCartons, 2),
                'total_units'   => round($totalUnits, 0),
                'items_count'   => count($validItems)
            ]);
            break;

        // -------------------------------------------------------------
        // 4. FETCH DELIVERY RUNS & SHOP BILLS
        // -------------------------------------------------------------
        case 'delivery_runs':
            if (!has_any_permission(['mobile_delivery_view', 'mobile_delivery_handover', 'mobile_verify_cashier', 'mobile_reports_view'])) {
                json_error('Permission denied to view delivery runs.', [], 403);
            }
            $salesmanId       = isset($_GET['salesman_id']) ? (int)$_GET['salesman_id'] : 0;
            $pendingApprovals = !empty($_GET['pending_approvals']) && can_review_field_approvals();
            if (!$canSwitchMobileStaff && $isFieldOnlyUser) {
                $mySm = function_exists('get_current_salesman') ? get_current_salesman() : null;
                if (!$mySm) {
                    json_success('Delivery runs fetched', []);
                }
                $salesmanId = (int)$mySm['id'];
            }
            $runDate = isset($_GET['run_date']) ? clean_input($_GET['run_date']) : date('Y-m-d');

            $sql = "
                SELECT 
                    dr.id, dr.run_number, dr.run_date, dr.salesman_id, dr.total_bills, 
                    dr.total_amount, dr.status, dr.route_notes,
                    dr.handover_status, dr.handover_cash_declared, dr.handover_submitted_at,
                    dr.handover_reviewed_at, dr.handover_notes,
                    s.salesman_name, s.phone as salesman_phone,
                    ls.load_number,
                    u_rev.full_name as handover_reviewer_name
                FROM delivery_runs dr
                JOIN salesmen s ON s.id = dr.salesman_id
                LEFT JOIN load_sheets ls ON ls.id = dr.load_sheet_id
                LEFT JOIN users u_rev ON u_rev.id = dr.handover_reviewed_by
                WHERE 1=1
            ";
            $params = [];
            if ($salesmanId > 0) {
                $sql .= " AND dr.salesman_id = ?";
                $params[] = $salesmanId;
            }
            if ($pendingApprovals) {
                $sql .= " AND dr.handover_status = 'pending_approval' AND dr.status != 'completed'";
            } elseif (!empty($runDate)) {
                $sql .= " AND dr.run_date = ?";
                $params[] = $runDate;
            }
            $sql .= " ORDER BY dr.id DESC";

            $runs = db_fetch_all($sql, $params);

            // Fetch bills for each run
            foreach ($runs as &$run) {
                $bills = db_fetch_all("
                    SELECT 
                        drb.id as run_bill_id,
                        drb.delivery_run_id,
                        drb.invoice_id,
                        drb.customer_id,
                        drb.stop_sequence,
                        drb.delivery_status,
                        drb.cash_collected,
                        drb.excess_collected,
                        drb.credit_given,
                        drb.return_value,
                        drb.return_items_json,
                        drb.remarks,
                        drb.delivered_at,
                        COALESCE(inv.invoice_number, drb.bill_number) as invoice_number,
                        CASE
                            WHEN drb.invoice_id IS NOT NULL THEN COALESCE(inv.net_amount, drb.bill_amount, 0)
                            ELSE COALESCE(drb.bill_amount, 0)
                        END as bill_amount,
                        COALESCE(c.shop_name, c_inv.shop_name) as shop_name,
                        COALESCE(c.owner_name, c_inv.owner_name) as owner_name,
                        COALESCE(c.phone, c_inv.phone) as customer_phone,
                        COALESCE(c.address, c_inv.address) as customer_address,
                        COALESCE(c.current_balance, c_inv.current_balance, 0) as customer_current_balance,
                        COALESCE(a.area_name, a_inv.area_name, '-') as area_name
                    FROM delivery_run_bills drb
                    LEFT JOIN sales_invoices inv ON inv.id = drb.invoice_id
                    LEFT JOIN customers c ON c.id = drb.customer_id
                    LEFT JOIN customers c_inv ON c_inv.id = inv.customer_id
                    LEFT JOIN areas a ON a.id = c.area_id
                    LEFT JOIN areas a_inv ON a_inv.id = inv.area_id
                    WHERE drb.delivery_run_id = ?
                    ORDER BY drb.stop_sequence ASC, drb.id ASC
                ", [$run['id']]);

                // Calculate total due, excess ledger recovery & remaining for each bill
                foreach ($bills as &$b) {
                    $billAmt  = (float)$b['bill_amount'];
                    $prevBal  = (float)$b['customer_current_balance'];
                    $cashColl = (float)$b['cash_collected'];
                    $retVal   = (float)$b['return_value'];
                    $credGiv  = (float)$b['credit_given'];
                    $billCap  = !empty($b['invoice_id']) ? max(0.0, round($billAmt - $retVal, 2)) : 0.0;
                    $excess   = !empty($b['invoice_id']) ? max(0.0, round($cashColl - $billCap, 2)) : $cashColl;

                    $b['bill_amount']      = $billAmt;
                    $b['cash_collected']   = $cashColl;
                    $b['excess_collected'] = max((float)($b['excess_collected'] ?? 0), $excess);
                    $b['credit_given']     = $credGiv;
                    $b['return_value']     = $retVal;
                    $b['total_due']        = $billAmt + $prevBal;
                    $b['remaining_bill_due'] = max(0, round($billAmt - ($cashColl + $retVal), 2));
                    $b['return_items']     = !empty($b['return_items_json']) ? json_decode($b['return_items_json'], true) : [];
                }
                unset($b);

                $run['bills'] = $bills;
                $run['delivered_count']        = count(array_filter($bills, fn($b) => $b['delivery_status'] === 'delivered'));
                $run['total_cash_collected']   = array_sum(array_column($bills, 'cash_collected'));
                $run['total_excess_collected'] = array_sum(array_column($bills, 'excess_collected'));
                $run['total_credit_given']     = array_sum(array_column($bills, 'credit_given'));
                $run['total_returns_value']    = array_sum(array_column($bills, 'return_value'));
                $run['handover_cash_declared'] = (float)($run['handover_cash_declared'] ?? 0);
            }
            unset($run);

            json_success('Delivery runs fetched', $runs);
            break;

        // -------------------------------------------------------------
        // 5. RECORD DELIVERY & CASH COLLECTION FOR A BILL
        // -------------------------------------------------------------
        case 'save_delivery_entry':
            if (!has_permission('mobile_delivery_update')) {
                json_error('Permission denied to update delivery entry or cash collection.', [], 403);
            }

            $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
            $runBillId     = (int)($input['run_bill_id'] ?? 0);
            $cashCollected = max(0.0, round((float)($input['cash_collected'] ?? 0), 2));
            $creditGiven   = max(0.0, round((float)($input['credit_given'] ?? 0), 2));
            $returnValue   = max(0.0, round((float)($input['return_value'] ?? 0), 2));
            $deliveryStatus= clean_input($input['delivery_status'] ?? 'delivered');
            $remarks       = clean_input($input['remarks'] ?? '');

            if ($runBillId <= 0) {
                json_error('Invalid delivery run bill ID.');
            }

            $bill = db_fetch_one("
                SELECT drb.*, dr.status AS run_status, dr.handover_status AS run_handover_status, dr.salesman_id AS run_salesman_id, inv.net_amount as inv_net_amount
                FROM delivery_run_bills drb
                JOIN delivery_runs dr ON dr.id = drb.delivery_run_id
                LEFT JOIN sales_invoices inv ON inv.id = drb.invoice_id
                WHERE drb.id = ?
            ", [$runBillId]);
            if (!$bill) {
                json_error('Delivery run bill not found.');
            }
            if (($bill['run_status'] ?? '') === 'completed' || ($bill['run_handover_status'] ?? '') === 'approved') {
                json_error('Completed/approved delivery runs are locked and cannot be edited.', [], 400);
            }
            if (($bill['run_handover_status'] ?? '') === 'pending_approval') {
                json_error('This run handover is currently waiting for Head Office approval and cannot be modified unless returned for revision.', [], 400);
            }
            if (!$canSwitchMobileStaff && $isFieldOnlyUser) {
                $mySm = function_exists('get_current_salesman') ? get_current_salesman() : null;
                if (!$mySm || (int)$mySm['id'] !== (int)$bill['run_salesman_id']) {
                    json_error('Access denied: You can only update your own assigned delivery runs.', [], 403);
                }
            }

            $billAmount = !empty($bill['invoice_id']) && $bill['inv_net_amount'] !== null
                ? (float)$bill['inv_net_amount']
                : (float)$bill['bill_amount'];

            // Excess collected = cash collected above (bill_amount - return_value); applied to customer balance on approval
            $billClearCap    = !empty($bill['invoice_id']) ? max(0.0, round($billAmount - $returnValue, 2)) : 0.0;
            $excessCollected = !empty($bill['invoice_id']) ? max(0.0, round($cashCollected - $billClearCap, 2)) : $cashCollected;

            // Remaining credit = max(0, bill_clear_cap - cash_collected)
            if (!isset($input['credit_given']) || $excessCollected > 0) {
                $creditGiven = max(0.0, round($billClearCap - min($cashCollected, $billClearCap), 2));
            }

            $stmt = db()->prepare("
                UPDATE delivery_run_bills 
                SET cash_collected = ?, excess_collected = ?, credit_given = ?, return_value = ?, 
                    delivery_status = ?, remarks = ?, delivered_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([$cashCollected, $excessCollected, $creditGiven, $returnValue, $deliveryStatus, $remarks, $runBillId]);

            // Update parent delivery run status to in_progress (and clear previous rejection when salesman revises)
            db()->prepare("
                UPDATE delivery_runs
                SET status = CASE WHEN status = 'assigned' THEN 'in_progress' ELSE status END,
                    handover_status = CASE WHEN handover_status = 'rejected' THEN 'not_submitted' ELSE handover_status END,
                    updated_at = NOW()
                WHERE id = ?
            ")->execute([(int)$bill['delivery_run_id']]);

            log_audit(
                'mobile_delivery_entry',
                'delivery_run_bills',
                (string)$runBillId,
                "Updated stop delivery (Cash: {$cashCollected}, Excess Credit: {$excessCollected}, Bill Credit: {$creditGiven}, Return: {$returnValue}, Status: {$deliveryStatus})"
            );

            json_success('Delivery and cash collection saved successfully!', [
                'run_bill_id'      => $runBillId,
                'bill_amount'      => $billAmount,
                'cash_collected'   => $cashCollected,
                'excess_collected' => $excessCollected,
                'credit_given'     => $creditGiven,
                'return_value'     => $returnValue,
                'delivery_status'  => $deliveryStatus
            ]);
            break;

        // -------------------------------------------------------------
        // 6. RECORD ON-THE-SPOT FIELD RETURN OF GOODS
        // -------------------------------------------------------------
        case 'save_field_return':
            if (!has_permission('mobile_returns_create')) {
                json_error('Permission denied to record field returns.', [], 403);
            }
            $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
            $runBillId   = (int)($input['run_bill_id'] ?? 0);
            $returnItems = $input['items'] ?? [];

            if ($runBillId <= 0) {
                json_error('Delivery bill ID is required.');
            }
            if (empty($returnItems) || !is_array($returnItems)) {
                json_error('Please add at least one returned item.');
            }

            $bill = db_fetch_one("
                SELECT drb.*, dr.salesman_id, dr.status AS run_status, inv.invoice_number, inv.customer_id as inv_customer_id, inv.net_amount as inv_net_amount
                FROM delivery_run_bills drb
                JOIN delivery_runs dr ON dr.id = drb.delivery_run_id
                LEFT JOIN sales_invoices inv ON inv.id = drb.invoice_id
                WHERE drb.id = ?
            ", [$runBillId]);

            if (!$bill) {
                json_error('Delivery bill record not found.');
            }
            if (($bill['run_status'] ?? '') === 'completed') {
                json_error('Completed delivery runs are locked and cannot accept field returns.', [], 400);
            }
            if (!$canSwitchMobileStaff && $isFieldOnlyUser) {
                $mySm = function_exists('get_current_salesman') ? get_current_salesman() : null;
                if (!$mySm || (int)$mySm['id'] !== (int)$bill['salesman_id']) {
                    json_error('Access denied: You can only record field returns on your own assigned runs.', [], 403);
                }
            }

            $customerId = (int)($bill['customer_id'] ?: $bill['inv_customer_id']);
            $salesmanId = (int)$bill['salesman_id'];
            $runId      = (int)$bill['delivery_run_id'];
            $invoiceId  = !empty($bill['invoice_id']) ? (int)$bill['invoice_id'] : null;

            db()->beginTransaction();

            $totalReturnValue = 0.0;
            $savedReturnItems = [];

            $stmtFri = db()->prepare("
                INSERT INTO field_return_items (
                    delivery_run_bill_id, delivery_run_id, invoice_id, customer_id, salesman_id,
                    product_id, unit_id, carton_qty, pack_qty, pcs_qty, total_pieces, rate, amount,
                    reason, condition_type, warehouse_verified, created_at
                ) VALUES (
                    ?, ?, ?, ?, ?, 
                    ?, ?, ?, ?, ?, ?, ?, ?, 
                    ?, ?, 0, NOW()
                )
            ");

            foreach ($returnItems as $ri) {
                $productId = (int)($ri['product_id'] ?? 0);
                $cartonQty = (float)($ri['carton_qty'] ?? 0);
                $packQty   = (float)($ri['pack_qty'] ?? 0);
                $pcsQty    = (float)($ri['pcs_qty'] ?? 0);
                $rate      = (float)($ri['rate'] ?? 0);
                $condition = in_array($ri['condition_type'] ?? '', ['saleable', 'damaged', 'expired']) ? $ri['condition_type'] : 'saleable';
                $reason    = clean_input($ri['reason'] ?? 'Customer Returned on Route');

                if ($productId <= 0) continue;
                if ($cartonQty <= 0 && $packQty <= 0 && $pcsQty <= 0) continue;

                $prod = db_fetch_one("SELECT * FROM products WHERE id = ?", [$productId]);
                if (!$prod) continue;

                $ratios = get_product_packaging_ratios($prod);
                $totalPieces = calculate_base_pieces($cartonQty, $packQty, $pcsQty, $ratios['packs_per_ctn'], $ratios['pcs_per_pack']);

                if ($rate <= 0) {
                    $rate = (float)($prod['piece_rate'] > 0 ? $prod['piece_rate'] : ($prod['carton_rate'] / max(1, $ratios['pcs_per_ctn'])));
                }

                $itemAmount = round($totalPieces * $rate, 2);
                $totalReturnValue += $itemAmount;

                $stmtFri->execute([
                    $runBillId, $runId, $invoiceId, $customerId, $salesmanId,
                    $productId, (int)$prod['base_unit_id'], $cartonQty, $packQty, $pcsQty,
                    $totalPieces, $rate, $itemAmount,
                    $reason, $condition
                ]);

                $savedReturnItems[] = [
                    'product_id'     => $productId,
                    'product_name'   => $prod['product_name'],
                    'carton_qty'     => $cartonQty,
                    'pack_qty'       => $packQty,
                    'pcs_qty'        => $pcsQty,
                    'total_pieces'   => $totalPieces,
                    'rate'           => $rate,
                    'amount'         => $itemAmount,
                    'condition_type' => $condition,
                    'reason'         => $reason
                ];
            }

            // Update delivery_run_bills return_value & json
            $existingReturnVal = (float)$bill['return_value'];
            $newTotalReturnVal = round($existingReturnVal + $totalReturnValue, 2);

            // Re-adjust credit given
            $billAmt = !empty($bill['invoice_id']) && $bill['inv_net_amount'] !== null
                ? (float)$bill['inv_net_amount']
                : (float)$bill['bill_amount'];
            $cash    = (float)$bill['cash_collected'];
            $newCredit = max(0, round($billAmt - ($cash + $newTotalReturnVal), 2));

            $jsonString = json_encode($savedReturnItems, JSON_UNESCAPED_UNICODE);

            $stmtUpdBill = db()->prepare("
                UPDATE delivery_run_bills 
                SET return_value = ?, credit_given = ?, return_items_json = ?, delivered_at = NOW()
                WHERE id = ?
            ");
            $stmtUpdBill->execute([$newTotalReturnVal, $newCredit, $jsonString, $runBillId]);

            db()->commit();

            json_success('Field return recorded successfully! Awaiting warehouse inspection upon return.', [
                'run_bill_id'        => $runBillId,
                'items_count'        => count($savedReturnItems),
                'new_return_value'   => $newTotalReturnVal,
                'new_credit_given'   => $newCredit,
                'items'              => $savedReturnItems
            ]);
            break;

        // -------------------------------------------------------------
        // 7. GET FIELD RETURNS LIST FOR WAREHOUSE & CASHIER
        // -------------------------------------------------------------
        case 'get_field_returns':
            if (!has_any_permission(['mobile_returns_view', 'mobile_returns_create', 'mobile_verify_warehouse'])) {
                json_error('Permission denied to view field returns.', [], 403);
            }
            $salesmanId = isset($_GET['salesman_id']) ? (int)$_GET['salesman_id'] : 0;
            if (!$canSwitchMobileStaff && !has_permission('mobile_verify_warehouse') && $isFieldOnlyUser) {
                $mySm = function_exists('get_current_salesman') ? get_current_salesman() : null;
                if (!$mySm) {
                    json_success('Field returns fetched', []);
                }
                $salesmanId = (int)$mySm['id'];
            }
            $runId      = isset($_GET['run_id']) ? (int)$_GET['run_id'] : 0;
            $verified   = isset($_GET['verified']) ? (int)$_GET['verified'] : null;

            $sql = "
                SELECT 
                    fri.*,
                    p.product_name, p.product_code,
                    u.symbol as unit_symbol,
                    c.shop_name, c.customer_code,
                    sm.salesman_name,
                    dr.run_number,
                    inv.invoice_number,
                    uv.full_name as verified_by_name
                FROM field_return_items fri
                JOIN products p ON p.id = fri.product_id
                JOIN units u ON u.id = fri.unit_id
                JOIN customers c ON c.id = fri.customer_id
                JOIN salesmen sm ON sm.id = fri.salesman_id
                JOIN delivery_runs dr ON dr.id = fri.delivery_run_id
                LEFT JOIN sales_invoices inv ON inv.id = fri.invoice_id
                LEFT JOIN users uv ON uv.id = fri.verified_by
                WHERE 1=1
            ";
            $params = [];

            if ($salesmanId > 0) {
                $sql .= " AND fri.salesman_id = ?";
                $params[] = $salesmanId;
            }
            if ($runId > 0) {
                $sql .= " AND fri.delivery_run_id = ?";
                $params[] = $runId;
            }
            if ($verified !== null) {
                $sql .= " AND fri.warehouse_verified = ?";
                $params[] = $verified;
            }

            $sql .= " ORDER BY fri.id DESC";

            $fieldReturns = db_fetch_all($sql, $params);

            json_success('Field returns fetched', $fieldReturns);
            break;

        // -------------------------------------------------------------
        // 8. WAREHOUSE CONFIRMATION OF RETURNED STOCK
        // -------------------------------------------------------------
        case 'verify_warehouse_return':
            if (!has_permission('mobile_verify_warehouse')) {
                json_error('Permission denied to verify warehouse stock returns.', [], 403);
            }
            $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
            $itemIds = $input['item_ids'] ?? [];

            if (empty($itemIds) || !is_array($itemIds)) {
                json_error('Please select at least one returned item to confirm into warehouse.');
            }

            db()->beginTransaction();
            $userId = current_user_id();

            $inPlaceholders = implode(',', array_fill(0, count($itemIds), '?'));
            $items = db_fetch_all("
                SELECT fri.*, p.product_name, p.purchase_rate, p.carton_rate, p.piece_rate
                FROM field_return_items fri
                JOIN products p ON p.id = fri.product_id
                WHERE fri.id IN ({$inPlaceholders}) AND fri.warehouse_verified = 0
            ", $itemIds);

            if (empty($items)) {
                db()->rollBack();
                json_error('Selected items have already been verified or do not exist.');
            }

            // Group verified items by customer / run to create sales_returns voucher
            $groupedByRunCustomer = [];
            foreach ($items as $it) {
                $key = $it['delivery_run_id'] . '_' . $it['customer_id'];
                $groupedByRunCustomer[$key][] = $it;
            }

            $verifiedCount = 0;
            $totalStockValue = 0.0;

            foreach ($groupedByRunCustomer as $group) {
                $first = $group[0];
                $groupTotal = array_sum(array_column($group, 'amount'));
                $totalStockValue += $groupTotal;

                $returnNumber = generate_document_number(PREFIX_RETURN, 'sales_returns', 'return_number');

                // Insert sales_returns header
                $stmtRet = db()->prepare("
                    INSERT INTO sales_returns (
                        return_number, invoice_id, customer_id, return_date, 
                        total_amount, reason, condition_type, status, stock_settled, 
                        created_by, created_at
                    ) VALUES (
                        ?, ?, ?, CURDATE(), 
                        ?, 'Field Return Verified by Warehouse', ?, 'processed', 1, 
                        ?, NOW()
                    )
                ");
                $primaryCondition = $first['condition_type'] ?? 'saleable';
                $stmtRet->execute([
                    $returnNumber, $first['invoice_id'], $first['customer_id'],
                    $groupTotal, $primaryCondition, $userId
                ]);
                $salesReturnId = (int)db()->lastInsertId();

                $stmtRetItem = db()->prepare("
                    INSERT INTO sales_return_items (
                        sales_return_id, product_id, unit_id, carton_qty, pack_qty, pcs_qty,
                        quantity, rate, discount_percent, amount, reason, condition_type, created_at
                    ) VALUES (
                        ?, ?, ?, ?, ?, ?, 
                        ?, ?, 0.00, ?, ?, ?, NOW()
                    )
                ");

                $stmtUpdFri = db()->prepare("
                    UPDATE field_return_items 
                    SET warehouse_verified = 1, verified_by = ?, verified_at = NOW(), sales_return_id = ?
                    WHERE id = ?
                ");

                foreach ($group as $gi) {
                    $stmtRetItem->execute([
                        $salesReturnId, $gi['product_id'], $gi['unit_id'],
                        $gi['carton_qty'], $gi['pack_qty'], $gi['pcs_qty'],
                        $gi['total_pieces'], $gi['rate'], $gi['amount'],
                        $gi['reason'], $gi['condition_type']
                    ]);

                    // Atomically increment warehouse inventory with proper condition movement type
                    $pieceCost = (float)$gi['rate'];
                    $retMoveType = $gi['condition_type'] === 'damaged'
                        ? 'sales_return_damaged'
                        : ($gi['condition_type'] === 'expired' ? 'sales_return_expired' : 'sales_return_saleable');
                    record_stock_movement([
                        'product_id'     => (int)$gi['product_id'],
                        'warehouse_id'   => 1, // Main Warehouse
                        'movement_type'  => $retMoveType,
                        'reference_type' => 'sales_return',
                        'reference_id'   => $salesReturnId,
                        'qty_in'         => (float)$gi['total_pieces'],
                        'qty_out'        => 0,
                        'unit_cost'      => $pieceCost,
                        'total_cost'     => (float)$gi['amount'],
                        'remarks'        => "Stock returned from field by Salesman #{$gi['salesman_id']} (Shop ID: {$gi['customer_id']})",
                        'condition_type' => $gi['condition_type']
                    ]);

                    $stmtUpdFri->execute([$userId, $salesReturnId, $gi['id']]);
                    $verifiedCount++;
                }
            }

            db()->commit();

            json_success("Warehouse verified {$verifiedCount} returned items and restocked inventory successfully!", [
                'verified_count'    => $verifiedCount,
                'total_stock_value' => $totalStockValue
            ]);
            break;

        // -------------------------------------------------------------
        // 9. SALESMAN HANDOVER SUBMIT + HEAD OFFICE APPROVAL / REJECTION
        // -------------------------------------------------------------
        case 'submit_delivery_handover':
            if (!has_any_permission(['mobile_delivery_handover', 'mobile_delivery_update'])) {
                json_error('Permission denied to submit delivery cash handover.', [], 403);
            }
            $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
            $runId        = (int)($input['delivery_run_id'] ?? 0);
            $cashDeclared = max(0.0, round((float)($input['cash_declared'] ?? 0), 2));
            $notes        = clean_input($input['notes'] ?? 'Submitted by Salesman for Head Office approval');

            if ($runId <= 0) {
                json_error('Delivery run ID is required.');
            }
            $run = db_fetch_one("SELECT * FROM delivery_runs WHERE id = ?", [$runId]);
            if (!$run) {
                json_error('Delivery run not found.');
            }
            if (($run['status'] ?? '') === 'completed' || ($run['handover_status'] ?? '') === 'approved') {
                json_error('This delivery run is already approved and completed.', [], 400);
            }
            if (!$canSwitchMobileStaff && $isFieldOnlyUser) {
                $mySm = function_exists('get_current_salesman') ? get_current_salesman() : null;
                if (!$mySm || (int)$mySm['id'] !== (int)$run['salesman_id']) {
                    json_error('Access denied: You can only submit handover for your own delivery runs.', [], 403);
                }
            }

            if ($cashDeclared <= 0) {
                $cashDeclared = (float)db_fetch_val("SELECT COALESCE(SUM(cash_collected), 0) FROM delivery_run_bills WHERE delivery_run_id = ?", [$runId]);
            }

            db()->prepare("
                UPDATE delivery_runs
                SET handover_status = 'pending_approval',
                    handover_cash_declared = ?,
                    handover_submitted_by = ?,
                    handover_submitted_at = NOW(),
                    handover_notes = ?,
                    updated_at = NOW()
                WHERE id = ?
            ")->execute([$cashDeclared, current_user_id(), $notes, $runId]);

            log_audit(
                'submit_handover',
                'delivery_runs',
                (string)$runId,
                "Submitted handover for Run #{$run['run_number']} (Declared Cash: Rs. {$cashDeclared}) awaiting Head Office approval"
            );

            json_success("Handover for Run #{$run['run_number']} submitted! Waiting for Head Office approval.", [
                'delivery_run_id'        => $runId,
                'handover_status'        => 'pending_approval',
                'handover_cash_declared' => $cashDeclared,
            ]);
            break;

        case 'verify_cashier_handover':
        case 'approve_handover':
            if (!can_review_field_approvals()) {
                json_error('Permission denied to approve cashier cash handover.', [], 403);
            }
            $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
            $runId        = (int)($input['delivery_run_id'] ?? 0);
            $cashReceived = (float)($input['cash_received'] ?? 0);
            $cashAccId    = (int)($input['cash_account_id'] ?? 0);
            $remarks      = clean_input($input['remarks'] ?? 'Handover approved via Mobile App');

            if ($runId <= 0) {
                json_error('Delivery run ID is required.');
            }

            $res = finalize_delivery_run_approval($runId, $cashReceived, $remarks, current_user_id(), $cashAccId);
            json_success("Handover approved, route settled, and customer balances updated!", $res);
            break;

        case 'reject_handover':
            if (!can_review_field_approvals()) {
                json_error('Permission denied to reject handover.', [], 403);
            }
            $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
            $runId  = (int)($input['delivery_run_id'] ?? 0);
            $reason = clean_input($input['reason'] ?? 'Returned for correction by Head Office');
            if ($runId <= 0) {
                json_error('Delivery run ID is required.');
            }
            $run = db_fetch_one("SELECT * FROM delivery_runs WHERE id = ?", [$runId]);
            if (!$run) {
                json_error('Delivery run not found.');
            }
            if (($run['status'] ?? '') === 'completed' || ($run['handover_status'] ?? '') === 'approved') {
                json_error('Completed runs cannot be rejected.', [], 400);
            }

            db()->prepare("
                UPDATE delivery_runs
                SET handover_status = 'rejected',
                    handover_reviewed_by = ?,
                    handover_reviewed_at = NOW(),
                    handover_notes = ?,
                    updated_at = NOW()
                WHERE id = ?
            ")->execute([current_user_id(), $reason, $runId]);

            log_audit(
                'reject_handover',
                'delivery_runs',
                (string)$runId,
                "Rejected Handover for Run #{$run['run_number']}: {$reason}"
            );

            json_success("Handover returned to salesman for correction.", [
                'delivery_run_id' => $runId,
                'handover_status' => 'rejected',
                'handover_notes'  => $reason,
            ]);
            break;

        // -------------------------------------------------------------
        // 10. ORDER BOOKER ANALYTICS & MARKET CREDIT DASHBOARD
        // -------------------------------------------------------------
        case 'booker_dashboard':
            if (!has_any_permission(['mobile_booker_analytics', 'mobile_order_book', 'mobile_reports_view'])) {
                json_error('Permission denied to view Order Booker analytics.', [], 403);
            }
            $fromDate = clean_input($_GET['from_date'] ?? date('Y-m-d', strtotime('-13 days')));
            $toDate   = clean_input($_GET['to_date'] ?? date('Y-m-d'));
            if ($fromDate > $toDate) {
                [$fromDate, $toDate] = [$toDate, $fromDate];
            }
            $statusFilter = clean_input($_GET['status'] ?? '');
            $bookerId     = isset($_GET['booker_id']) ? (int)$_GET['booker_id'] : 0;

            if ($scopedBookerId < 0) {
                json_error('Your account is not linked to an Order Booker profile.', [], 403);
            } elseif ($scopedBookerId > 0) {
                $bookerId = $scopedBookerId;
            } elseif (!$canSwitchMobileStaff && $isFieldOnlyUser) {
                $myBk = function_exists('get_current_booker') ? get_current_booker() : null;
                if (!$myBk) {
                    json_error('Your account is not linked to an Order Booker profile.', [], 403);
                }
                $bookerId = (int)$myBk['id'];
            }

            $ordWhere = "o.order_date BETWEEN ? AND ?";
            $ordParams = [$fromDate, $toDate];
            if ($bookerId > 0) {
                $ordWhere .= " AND o.booker_id = ?";
                $ordParams[] = $bookerId;
            }
            if ($statusFilter !== '') {
                $ordWhere .= " AND o.status = ?";
                $ordParams[] = $statusFilter;
            }

            // Aggregate counts across all statuses for the selected period & booker (without status dropdown filter for breakdown chips)
            $aggWhere = "o.order_date BETWEEN ? AND ?";
            $aggParams = [$fromDate, $toDate];
            if ($bookerId > 0) {
                $aggWhere .= " AND o.booker_id = ?";
                $aggParams[] = $bookerId;
            }

            $aggRow = db_fetch_one("
                SELECT
                    COUNT(*) as total_orders,
                    COALESCE(SUM(CASE WHEN o.status != 'cancelled' THEN o.gross_amount ELSE 0 END), 0) as gross_amount,
                    COALESCE(SUM(CASE WHEN o.status != 'cancelled' THEN o.net_amount ELSE 0 END), 0) as net_amount,
                    COALESCE(SUM(CASE WHEN o.status != 'cancelled' THEN o.total_cartons ELSE 0 END), 0) as total_cartons,
                    SUM(CASE WHEN o.status = 'draft' THEN 1 ELSE 0 END) as draft_cnt,
                    SUM(CASE WHEN o.status = 'confirmed' THEN 1 ELSE 0 END) as confirmed_cnt,
                    SUM(CASE WHEN o.status IN ('partially_loaded','loaded','dispatched') THEN 1 ELSE 0 END) as loaded_cnt,
                    SUM(CASE WHEN o.status = 'delivered' THEN 1 ELSE 0 END) as delivered_cnt,
                    SUM(CASE WHEN o.status = 'cancelled' THEN 1 ELSE 0 END) as cancelled_cnt
                FROM orders o
                WHERE {$aggWhere}
            ", $aggParams) ?: [];

            // Daily trend rows
            $dailyRows = db_fetch_all("
                SELECT
                    o.order_date,
                    COUNT(*) as orders_count,
                    COALESCE(SUM(CASE WHEN o.status != 'cancelled' THEN o.net_amount ELSE 0 END), 0) as net_amount,
                    COALESCE(SUM(CASE WHEN o.status != 'cancelled' THEN o.total_cartons ELSE 0 END), 0) as total_cartons
                FROM orders o
                WHERE {$aggWhere}
                GROUP BY o.order_date
                ORDER BY o.order_date ASC
            ", $aggParams);
            $dailyMap = [];
            foreach ($dailyRows as $dr) {
                $dailyMap[$dr['order_date']] = $dr;
            }
            $chartSeries = [];
            $curTs = strtotime($fromDate);
            $endTs = strtotime($toDate);
            $maxDays = 62;
            $step = 0;
            while ($curTs !== false && $endTs !== false && $curTs <= $endTs && $step < $maxDays) {
                $dStr = date('Y-m-d', $curTs);
                $row = $dailyMap[$dStr] ?? null;
                $chartSeries[] = [
                    'date'         => $dStr,
                    'label'        => date('d M', $curTs),
                    'orders_count' => (int)($row['orders_count'] ?? 0),
                    'net_amount'   => (float)($row['net_amount'] ?? 0),
                    'cartons'      => (float)($row['total_cartons'] ?? 0),
                ];
                $curTs = strtotime('+1 day', $curTs);
                $step++;
            }

            // Orders list
            $orders = db_fetch_all("
                SELECT
                    o.id, o.order_number, o.order_date, o.delivery_date, o.net_amount,
                    o.gross_amount, o.discount_amount, o.total_cartons, o.total_units, o.status,
                    c.shop_name, a.area_name, b.booker_name,
                    (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.id) as items_count
                FROM orders o
                JOIN customers c ON c.id = o.customer_id
                LEFT JOIN areas a ON a.id = o.area_id
                LEFT JOIN bookers b ON b.id = o.booker_id
                WHERE {$ordWhere}
                ORDER BY o.order_date DESC, o.id DESC
                LIMIT 150
            ", $ordParams);

            // Assigned Market Credit (Udhaar)
            $credSql = "
                SELECT
                    COALESCE(SUM(CASE WHEN c.current_balance > 0 THEN c.current_balance ELSE 0 END), 0) as market_credit,
                    SUM(CASE WHEN c.current_balance > 0.01 THEN 1 ELSE 0 END) as debtor_shops_count,
                    COUNT(*) as total_assigned_shops
                FROM customers c
                WHERE c.is_deleted = 0 AND c.is_active = 1
            ";
            $credParams = [];
            if ($bookerId > 0) {
                $credSql .= " AND c.booker_id = ?";
                $credParams[] = $bookerId;
            }
            $credStats = db_fetch_one($credSql, $credParams) ?: [];

            $debtorSql = "
                SELECT c.id, c.customer_code, c.shop_name, c.phone, c.current_balance, a.area_name
                FROM customers c
                LEFT JOIN areas a ON a.id = c.area_id
                WHERE c.is_deleted = 0 AND c.is_active = 1 AND c.current_balance > 0.01
            ";
            if ($bookerId > 0) {
                $debtorSql .= " AND c.booker_id = ?";
            }
            $debtorSql .= " ORDER BY c.current_balance DESC LIMIT 30";
            $debtorShops = db_fetch_all($debtorSql, $credParams);

            $totalOrders = (int)($aggRow['total_orders'] ?? 0);
            $netAmt      = (float)($aggRow['net_amount'] ?? 0);

            json_success('Booker dashboard retrieved', [
                'from_date' => $fromDate,
                'to_date'   => $toDate,
                'booker_id' => $bookerId,
                'kpis'      => [
                    'total_orders'         => $totalOrders,
                    'gross_amount'         => (float)($aggRow['gross_amount'] ?? 0),
                    'net_amount'           => $netAmt,
                    'avg_order_value'      => $totalOrders > 0 ? round($netAmt / $totalOrders, 2) : 0,
                    'total_cartons'        => (float)($aggRow['total_cartons'] ?? 0),
                    'market_credit'        => (float)($credStats['market_credit'] ?? 0),
                    'debtor_shops_count'   => (int)($credStats['debtor_shops_count'] ?? 0),
                    'total_assigned_shops' => (int)($credStats['total_assigned_shops'] ?? 0),
                    'status_counts'        => [
                        'draft'     => (int)($aggRow['draft_cnt'] ?? 0),
                        'confirmed' => (int)($aggRow['confirmed_cnt'] ?? 0),
                        'loaded'    => (int)($aggRow['loaded_cnt'] ?? 0),
                        'delivered' => (int)($aggRow['delivered_cnt'] ?? 0),
                        'cancelled' => (int)($aggRow['cancelled_cnt'] ?? 0),
                    ],
                ],
                'chart_series' => $chartSeries,
                'orders'       => $orders,
                'debtor_shops' => $debtorShops,
            ]);
            break;

        // -------------------------------------------------------------
        // 11. FIELD RECOVERY & EXTRA CUSTOMER PAYMENTS
        // -------------------------------------------------------------
        case 'submit_field_recovery':
            if (!has_permission('mobile_recovery_collect')) {
                json_error('Permission denied to record field customer recoveries.', [], 403);
            }
            $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
            $customerId   = (int)($input['customer_id'] ?? 0);
            $amount       = max(0.0, round((float)($input['amount'] ?? 0), 2));
            $discountAmt  = max(0.0, round((float)($input['discount_amount'] ?? 0), 2));
            $paymentMode  = clean_input($input['payment_mode'] ?? 'cash');
            $accountId    = !empty($input['account_id']) ? (int)$input['account_id'] : null;
            $referenceNo  = clean_input($input['reference_no'] ?? '');
            $recoveryDate = !empty($input['recovery_date']) ? clean_input($input['recovery_date']) : date('Y-m-d');
            $notes        = clean_input($input['notes'] ?? '');
            $autoApprove  = !empty($input['auto_approve']) && can_review_field_approvals();

            if (!in_array($paymentMode, ['cash', 'cheque', 'bank_transfer', 'online'], true)) {
                $paymentMode = 'cash';
            }
            if ($customerId <= 0) {
                json_error('Please select a customer / shop.');
            }
            if ($amount <= 0) {
                json_error('Recovery amount must be greater than zero.');
            }
            $cust = db_fetch_one("SELECT id, shop_name FROM customers WHERE id = ? AND is_deleted = 0", [$customerId]);
            if (!$cust) {
                json_error('Customer not found.');
            }
            if (!can_user_access_customer($customerId)) {
                json_error('Access denied: This customer is not linked to your Order Booker account.', [], 403);
            }

            $mySm = function_exists('get_current_salesman') ? get_current_salesman() : null;
            $salesmanId = !empty($input['salesman_id']) && $canSwitchMobileStaff
                ? (int)$input['salesman_id']
                : ($mySm ? (int)$mySm['id'] : null);

            $receiptRef = generate_document_number('FREC', 'field_recoveries', 'receipt_ref');
            db()->prepare("
                INSERT INTO field_recoveries (
                    receipt_ref, recovery_date, customer_id, collected_by_user_id, salesman_id,
                    amount, discount_amount, payment_mode, account_id, reference_no, notes,
                    status, created_at
                ) VALUES (
                    ?, ?, ?, ?, ?,
                    ?, ?, ?, ?, ?, ?,
                    'pending_approval', NOW()
                )
            ")->execute([
                $receiptRef, $recoveryDate, $customerId, current_user_id(), $salesmanId,
                $amount, $discountAmt, $paymentMode, $accountId, $referenceNo, $notes
            ]);
            $recoveryId = (int)db()->lastInsertId();

            log_audit(
                'submit_field_recovery',
                'field_recoveries',
                (string)$recoveryId,
                "Recorded Field Recovery #{$receiptRef} for {$cust['shop_name']}: Rs. {$amount} (Mode: {$paymentMode})"
            );

            if ($autoApprove) {
                $appRes = approve_field_recovery($recoveryId, current_user_id(), (int)$accountId, 'Instant approval by authorized reviewer');
                json_success("Recovery #{$receiptRef} recorded and approved into Customer Ledger!", array_merge($appRes, [
                    'status' => 'approved'
                ]));
            }

            json_success("Recovery #{$receiptRef} submitted! Waiting for Head Office approval.", [
                'recovery_id' => $recoveryId,
                'receipt_ref' => $receiptRef,
                'amount'      => $amount,
                'status'      => 'pending_approval',
            ]);
            break;

        case 'get_field_recoveries':
            if (!has_any_permission(['mobile_recovery_view', 'mobile_recovery_collect', 'mobile_reports_view', 'mobile_verify_cashier'])) {
                json_error('Permission denied to view field recoveries.', [], 403);
            }
            $statusFilter = clean_input($_GET['status'] ?? '');
            $fromDate     = clean_input($_GET['from_date'] ?? '');
            $toDate       = clean_input($_GET['to_date'] ?? '');

            $sql = "
                SELECT
                    fr.*,
                    c.shop_name, c.customer_code, c.current_balance as customer_current_balance,
                    a.area_name,
                    u_col.full_name as collector_name,
                    u_rev.full_name as reviewer_name,
                    cp.payment_number
                FROM field_recoveries fr
                JOIN customers c ON c.id = fr.customer_id
                LEFT JOIN areas a ON a.id = c.area_id
                LEFT JOIN users u_col ON u_col.id = fr.collected_by_user_id
                LEFT JOIN users u_rev ON u_rev.id = fr.reviewed_by
                LEFT JOIN customer_payments cp ON cp.id = fr.customer_payment_id
                WHERE 1=1
            ";
            $params = [];

            if (!$canSwitchMobileStaff && !can_review_field_approvals()) {
                $sql .= " AND fr.collected_by_user_id = ?";
                $params[] = current_user_id();
            }
            if (in_array($statusFilter, ['pending_approval', 'approved', 'rejected'], true)) {
                $sql .= " AND fr.status = ?";
                $params[] = $statusFilter;
            }
            if ($fromDate !== '' && $toDate !== '') {
                $sql .= " AND fr.recovery_date BETWEEN ? AND ?";
                $params[] = $fromDate;
                $params[] = $toDate;
            }
            $sql .= " ORDER BY FIELD(fr.status, 'pending_approval', 'rejected', 'approved'), fr.id DESC LIMIT 150";

            $rows = db_fetch_all($sql, $params);
            json_success('Field recoveries retrieved', $rows);
            break;

        case 'approve_field_recovery':
            if (!can_review_field_approvals()) {
                json_error('Permission denied to approve field recoveries.', [], 403);
            }
            $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
            $recoveryId  = (int)($input['recovery_id'] ?? 0);
            $accountId   = (int)($input['account_id'] ?? 0);
            $reviewNotes = clean_input($input['review_notes'] ?? 'Approved via Mobile App');
            if ($recoveryId <= 0) {
                json_error('Invalid recovery ID.');
            }

            $res = approve_field_recovery($recoveryId, current_user_id(), $accountId, $reviewNotes);
            json_success("Recovery #{$res['receipt_ref']} approved & posted to ledger (#{$res['payment_number']})!", $res);
            break;

        case 'reject_field_recovery':
            if (!can_review_field_approvals()) {
                json_error('Permission denied to reject field recoveries.', [], 403);
            }
            $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
            $recoveryId  = (int)($input['recovery_id'] ?? 0);
            $reviewNotes = clean_input($input['review_notes'] ?? 'Rejected by Head Office');
            if ($recoveryId <= 0) {
                json_error('Invalid recovery ID.');
            }
            $rec = db_fetch_one("SELECT * FROM field_recoveries WHERE id = ?", [$recoveryId]);
            if (!$rec) {
                json_error('Field recovery not found.');
            }
            if ($rec['status'] !== 'pending_approval') {
                json_error("Recovery #{$rec['receipt_ref']} is already {$rec['status']}.", [], 400);
            }

            db()->prepare("
                UPDATE field_recoveries
                SET status = 'rejected',
                    reviewed_by = ?,
                    reviewed_at = NOW(),
                    review_notes = ?
                WHERE id = ?
            ")->execute([current_user_id(), $reviewNotes, $recoveryId]);

            log_audit(
                'reject_field_recovery',
                'field_recoveries',
                (string)$recoveryId,
                "Rejected Field Recovery #{$rec['receipt_ref']}: {$reviewNotes}"
            );

            json_success("Recovery #{$rec['receipt_ref']} rejected.", [
                'recovery_id' => $recoveryId,
                'status'      => 'rejected',
            ]);
            break;

        // -------------------------------------------------------------
        // 12. SUPER ADMIN EXECUTIVE MOBILE REPORTS & PENDING QUEUE
        // -------------------------------------------------------------
        case 'admin_reports':
            if ($isBookerScoped || (!has_permission('mobile_reports_view') && !can_access_erp())) {
                json_error('Permission denied to access Executive Mobile Reports.', [], 403);
            }
            $fromDate = clean_input($_GET['from_date'] ?? date('Y-m-01'));
            $toDate   = clean_input($_GET['to_date'] ?? date('Y-m-d'));
            if ($fromDate > $toDate) {
                [$fromDate, $toDate] = [$toDate, $fromDate];
            }

            // A. Pending Head Office Approvals Queue
            $pendingHandovers = db_fetch_all("
                SELECT
                    dr.id, dr.run_number, dr.run_date, dr.total_bills, dr.total_amount,
                    dr.handover_status, dr.handover_cash_declared, dr.handover_submitted_at, dr.handover_notes,
                    s.salesman_name,
                    COALESCE((SELECT SUM(drb.cash_collected) FROM delivery_run_bills drb WHERE drb.delivery_run_id = dr.id), 0) as collected_cash,
                    COALESCE((SELECT SUM(drb.excess_collected) FROM delivery_run_bills drb WHERE drb.delivery_run_id = dr.id), 0) as excess_cash,
                    COALESCE((SELECT SUM(drb.credit_given) FROM delivery_run_bills drb WHERE drb.delivery_run_id = dr.id), 0) as credit_given,
                    COALESCE((SELECT SUM(drb.return_value) FROM delivery_run_bills drb WHERE drb.delivery_run_id = dr.id), 0) as return_value
                FROM delivery_runs dr
                JOIN salesmen s ON s.id = dr.salesman_id
                WHERE dr.handover_status = 'pending_approval' AND dr.status != 'completed'
                ORDER BY dr.handover_submitted_at ASC, dr.id DESC
            ");

            $pendingRecoveries = db_fetch_all("
                SELECT
                    fr.*, c.shop_name, c.current_balance as customer_current_balance,
                    a.area_name, u.full_name as collector_name
                FROM field_recoveries fr
                JOIN customers c ON c.id = fr.customer_id
                LEFT JOIN areas a ON a.id = c.area_id
                LEFT JOIN users u ON u.id = fr.collected_by_user_id
                WHERE fr.status = 'pending_approval'
                ORDER BY fr.created_at ASC, fr.id ASC
            ");

            // B. Daily Closing / Period Roznamcha Snapshot
            $invAgg = db_fetch_one("
                SELECT
                    COUNT(*) as invoices_count,
                    COALESCE(SUM(gross_amount), 0) as gross_sales,
                    COALESCE(SUM(item_discount_amount + extra_discount_amount), 0) as total_discounts,
                    COALESCE(SUM(net_amount), 0) as net_sales,
                    COALESCE(SUM(paid_amount), 0) as invoice_cash,
                    COALESCE(SUM(credit_amount), 0) as invoice_credit,
                    COALESCE(SUM(return_amount), 0) as invoice_returns
                FROM sales_invoices
                WHERE invoice_date BETWEEN ? AND ? AND status != 'cancelled'
            ", [$fromDate, $toDate]) ?: [];

            $receiptAgg = db_fetch_one("
                SELECT COALESCE(SUM(amount), 0) as total_receipts
                FROM customer_payments
                WHERE payment_date BETWEEN ? AND ?
            ", [$fromDate, $toDate]) ?: [];

            $retAgg = db_fetch_one("
                SELECT COALESCE(SUM(total_amount), 0) as total_returns
                FROM sales_returns
                WHERE return_date BETWEEN ? AND ? AND status != 'cancelled'
            ", [$fromDate, $toDate]) ?: [];

            $expAgg = db_fetch_one("
                SELECT COALESCE(SUM(amount), 0) as total_expenses
                FROM expenses
                WHERE expense_date BETWEEN ? AND ?
            ", [$fromDate, $toDate]) ?: [];

            $liquidAccs = db_fetch_all("
                SELECT id, account_code, account_name, sub_type, current_balance
                FROM accounts
                WHERE sub_type IN ('cash', 'bank', 'wallet') AND is_active = 1
                ORDER BY FIELD(sub_type, 'cash', 'bank', 'wallet'), account_code ASC
            ");
            $totalCashBank = array_sum(array_map(fn($a) => (float)$a['current_balance'], $liquidAccs));

            // C. Booker Performance (Orders + Invoiced + Market Credit)
            $bookersPerf = db_fetch_all("
                SELECT
                    b.id as booker_id, b.booker_code, b.booker_name,
                    COALESCE(ord.orders_count, 0) as orders_count,
                    COALESCE(ord.orders_value, 0) as orders_value,
                    COALESCE(inv.bills_count, 0) as bills_count,
                    COALESCE(inv.net_sales, 0) as net_sales,
                    COALESCE(cred.market_credit, 0) as market_credit
                FROM bookers b
                LEFT JOIN (
                    SELECT booker_id, COUNT(*) as orders_count, COALESCE(SUM(net_amount), 0) as orders_value
                    FROM orders
                    WHERE order_date BETWEEN ? AND ? AND status != 'cancelled'
                    GROUP BY booker_id
                ) ord ON ord.booker_id = b.id
                LEFT JOIN (
                    SELECT booker_id, COUNT(*) as bills_count, COALESCE(SUM(net_amount), 0) as net_sales
                    FROM sales_invoices
                    WHERE invoice_date BETWEEN ? AND ? AND status != 'cancelled'
                    GROUP BY booker_id
                ) inv ON inv.booker_id = b.id
                LEFT JOIN (
                    SELECT booker_id, SUM(CASE WHEN current_balance > 0 THEN current_balance ELSE 0 END) as market_credit
                    FROM customers
                    WHERE is_deleted = 0 AND booker_id IS NOT NULL
                    GROUP BY booker_id
                ) cred ON cred.booker_id = b.id
                WHERE b.is_deleted = 0
                ORDER BY orders_value DESC, net_sales DESC, market_credit DESC
            ", [$fromDate, $toDate, $fromDate, $toDate]);

            // D. Daily Trend Series for Super Admin Chart
            $salesTrend = db_fetch_all("
                SELECT
                    si.invoice_date as dt,
                    COUNT(*) as bills_count,
                    COALESCE(SUM(si.net_amount), 0) as net_sales
                FROM sales_invoices si
                WHERE si.invoice_date BETWEEN ? AND ? AND si.status != 'cancelled'
                GROUP BY si.invoice_date
                ORDER BY si.invoice_date ASC
            ", [$fromDate, $toDate]);

            // E. Market Credit / Udhaar & Aging Buckets
            $totalReceivables = (float)db_fetch_val("SELECT COALESCE(SUM(CASE WHEN current_balance > 0 THEN current_balance ELSE 0 END), 0) FROM customers WHERE is_deleted = 0");
            $agingInv = db_fetch_one("
                SELECT
                    COALESCE(SUM(CASE WHEN DATEDIFF(CURDATE(), invoice_date) <= 15 THEN (net_amount - paid_amount - return_amount) ELSE 0 END), 0) as bucket_0_15,
                    COALESCE(SUM(CASE WHEN DATEDIFF(CURDATE(), invoice_date) BETWEEN 16 AND 30 THEN (net_amount - paid_amount - return_amount) ELSE 0 END), 0) as bucket_16_30,
                    COALESCE(SUM(CASE WHEN DATEDIFF(CURDATE(), invoice_date) BETWEEN 31 AND 60 THEN (net_amount - paid_amount - return_amount) ELSE 0 END), 0) as bucket_31_60,
                    COALESCE(SUM(CASE WHEN DATEDIFF(CURDATE(), invoice_date) > 60 THEN (net_amount - paid_amount - return_amount) ELSE 0 END), 0) as bucket_60_plus
                FROM sales_invoices
                WHERE status != 'cancelled' AND (net_amount - paid_amount - return_amount) > 0.01
            ") ?: [];

            $topDebtors = db_fetch_all("
                SELECT c.id, c.shop_name, c.phone, c.current_balance, a.area_name, b.booker_name
                FROM customers c
                LEFT JOIN areas a ON a.id = c.area_id
                LEFT JOIN bookers b ON b.id = c.booker_id
                WHERE c.is_deleted = 0 AND c.current_balance > 0.01
                ORDER BY c.current_balance DESC
                LIMIT 15
            ");

            // F. Stock & Valuation Summary + Low Stock Alerts
            $stockAgg = db_fetch_one("
                SELECT
                    COUNT(DISTINCT p.id) as active_skus,
                    COALESCE(SUM(sb.saleable_qty), 0) as saleable_pieces,
                    COALESCE(SUM(sb.damaged_qty + sb.expired_qty), 0) as damaged_pieces,
                    COALESCE(SUM(sb.total_value), 0) as total_valuation
                FROM products p
                LEFT JOIN (
                    SELECT product_id, SUM(saleable_qty) as saleable_qty, SUM(damaged_qty) as damaged_qty, SUM(expired_qty) as expired_qty, SUM(total_value) as total_value
                    FROM stock_balances
                    GROUP BY product_id
                ) sb ON sb.product_id = p.id
                WHERE p.is_deleted = 0 AND p.is_active = 1
            ") ?: [];

            $lowStockItems = db_fetch_all("
                SELECT p.id, p.product_code, p.product_name, p.min_stock_level,
                       COALESCE(SUM(sb.saleable_qty), 0) as stock_qty
                FROM products p
                LEFT JOIN stock_balances sb ON sb.product_id = p.id
                WHERE p.is_deleted = 0 AND p.is_active = 1 AND p.min_stock_level > 0
                GROUP BY p.id
                HAVING stock_qty <= p.min_stock_level
                ORDER BY stock_qty ASC
                LIMIT 12
            ");

            // G. P&L Period Snapshot
            $grossSales = (float)($invAgg['gross_sales'] ?? 0);
            $discounts  = (float)($invAgg['total_discounts'] ?? 0);
            $returns    = (float)($retAgg['total_returns'] ?? 0);
            $netSales   = round($grossSales - $discounts - $returns, 2);
            $cogsRow    = db_fetch_one("
                SELECT COALESCE(SUM(
                    sii.quantity * (
                        CASE
                            WHEN p.purchase_piece_rate > 0 THEN p.purchase_piece_rate
                            WHEN (p.carton_qty * p.pack_qty) > 0 THEN p.purchase_rate / (p.carton_qty * p.pack_qty)
                            WHEN p.carton_qty > 0 THEN p.purchase_rate / p.carton_qty
                            ELSE p.purchase_rate
                        END
                    )
                ), 0) as cogs
                FROM sales_invoice_items sii
                JOIN sales_invoices si ON si.id = sii.invoice_id
                JOIN products p ON p.id = sii.product_id
                WHERE si.invoice_date BETWEEN ? AND ? AND si.status != 'cancelled'
            ", [$fromDate, $toDate]);
            $cogs       = (float)($cogsRow['cogs'] ?? 0);
            $grossProf  = round($netSales - $cogs, 2);
            $expenses   = (float)($expAgg['total_expenses'] ?? 0);
            $netProfit  = round($grossProf - $expenses, 2);

            json_success('Executive reports loaded', [
                'from_date' => $fromDate,
                'to_date'   => $toDate,
                'pending_approvals' => [
                    'handovers'       => $pendingHandovers,
                    'recoveries'      => $pendingRecoveries,
                    'handovers_count' => count($pendingHandovers),
                    'recoveries_count'=> count($pendingRecoveries),
                    'total_count'     => count($pendingHandovers) + count($pendingRecoveries),
                ],
                'daily_closing' => [
                    'invoices_count'  => (int)($invAgg['invoices_count'] ?? 0),
                    'net_sales'       => (float)($invAgg['net_sales'] ?? 0),
                    'invoice_cash'    => (float)($invAgg['invoice_cash'] ?? 0),
                    'receipts_cash'   => (float)($receiptAgg['total_receipts'] ?? 0),
                    'credit_given'    => (float)($invAgg['invoice_credit'] ?? 0),
                    'returns_value'   => $returns,
                    'expenses'        => $expenses,
                    'cash_bank_total' => $totalCashBank,
                    'liquid_accounts' => $liquidAccs,
                ],
                'booker_performance' => $bookersPerf,
                'sales_trend'        => array_map(fn($r) => [
                    'date'        => $r['dt'],
                    'label'       => date('d M', strtotime($r['dt'])),
                    'bills_count' => (int)$r['bills_count'],
                    'net_sales'   => (float)$r['net_sales'],
                ], $salesTrend),
                'market_credit' => [
                    'total_receivables' => $totalReceivables,
                    'aging' => [
                        '0_15'    => (float)($agingInv['bucket_0_15'] ?? 0),
                        '16_30'   => (float)($agingInv['bucket_16_30'] ?? 0),
                        '31_60'   => (float)($agingInv['bucket_31_60'] ?? 0),
                        '60_plus' => (float)($agingInv['bucket_60_plus'] ?? 0),
                    ],
                    'top_debtors' => $topDebtors,
                ],
                'stock_summary' => [
                    'active_skus'       => (int)($stockAgg['active_skus'] ?? 0),
                    'saleable_pieces'   => (float)($stockAgg['saleable_pieces'] ?? 0),
                    'damaged_pieces'    => (float)($stockAgg['damaged_pieces'] ?? 0),
                    'total_valuation'   => (float)($stockAgg['total_valuation'] ?? 0),
                    'low_stock_count'   => count($lowStockItems),
                    'low_stock_items'   => $lowStockItems,
                ],
                'profit_loss' => [
                    'gross_sales'  => $grossSales,
                    'discounts'    => $discounts,
                    'returns'      => $returns,
                    'net_sales'    => $netSales,
                    'cogs'         => $cogs,
                    'gross_profit' => $grossProf,
                    'expenses'     => $expenses,
                    'net_profit'   => $netProfit,
                ],
            ]);
            break;

        // -------------------------------------------------------------
        // 13. DAILY SUMMARY KPIS
        // -------------------------------------------------------------
        case 'daily_summary':
            $salesmanId = isset($_GET['salesman_id']) ? (int)$_GET['salesman_id'] : 0;
            $bookerId   = isset($_GET['booker_id']) ? (int)$_GET['booker_id'] : 0;
            if ($scopedBookerId !== 0) {
                $bookerId = $scopedBookerId;
                $salesmanId = 0;
            } elseif (!$canSwitchMobileStaff && $isFieldOnlyUser) {
                $mySm = function_exists('get_current_salesman') ? get_current_salesman() : null;
                if ($mySm) $salesmanId = (int)$mySm['id'];
                $myBk = function_exists('get_current_booker') ? get_current_booker() : null;
                if ($myBk) $bookerId = (int)$myBk['id'];
            }
            $date = isset($_GET['date']) ? clean_input($_GET['date']) : date('Y-m-d');

            // Orders booked today
            $ordSql = "SELECT COUNT(*) as cnt, COALESCE(SUM(net_amount), 0) as total FROM orders WHERE order_date = ? AND status != 'cancelled'";
            $ordParams = [$date];
            if ($scopedBookerId < 0) {
                $ordSql .= " AND 1=0";
            } elseif ($bookerId > 0) {
                $ordSql .= " AND booker_id = ?";
                $ordParams[] = $bookerId;
            } elseif ($salesmanId > 0) {
                $ordSql .= " AND (salesman_id = ? OR created_by = ?)";
                $ordParams[] = $salesmanId;
                $ordParams[] = current_user_id();
            }
            $ordRes = db_fetch_one($ordSql, $ordParams);

            // Active delivery runs today
            $delSql = "
                SELECT 
                    COUNT(DISTINCT dr.id) as runs_count,
                    COUNT(drb.id) as total_bills,
                    SUM(CASE WHEN drb.delivery_status = 'delivered' THEN 1 ELSE 0 END) as delivered_bills,
                    COALESCE(SUM(drb.cash_collected), 0) as cash_collected,
                    COALESCE(SUM(drb.excess_collected), 0) as excess_collected,
                    COALESCE(SUM(drb.credit_given), 0) as credit_given,
                    COALESCE(SUM(drb.return_value), 0) as return_value
                FROM delivery_runs dr
                LEFT JOIN delivery_run_bills drb ON drb.delivery_run_id = dr.id
                WHERE dr.run_date = ?
            ";
            $delParams = [$date];
            if ($salesmanId > 0) {
                $delSql .= " AND dr.salesman_id = ?";
                $delParams[] = $salesmanId;
            }
            $delRes = db_fetch_one($delSql, $delParams);

            // Field returns pending verification
            $retSql = "
                SELECT 
                    COUNT(*) as items_count,
                    COALESCE(SUM(amount), 0) as total_val,
                    SUM(CASE WHEN warehouse_verified = 1 THEN 1 ELSE 0 END) as verified_items,
                    SUM(CASE WHEN warehouse_verified = 0 THEN 1 ELSE 0 END) as pending_items
                FROM field_return_items
                WHERE DATE(created_at) = ?
            ";
            $retParams = [$date];
            if ($salesmanId > 0) {
                $retSql .= " AND salesman_id = ?";
                $retParams[] = $salesmanId;
            }
            $retRes = db_fetch_one($retSql, $retParams);

            // Field Recoveries summary (for Recovery Officer & Salesman)
            $recSql = "
                SELECT
                    COUNT(*) as count_all,
                    COALESCE(SUM(amount), 0) as amount_all,
                    SUM(CASE WHEN status = 'pending_approval' THEN 1 ELSE 0 END) as pending_cnt,
                    COALESCE(SUM(CASE WHEN status = 'pending_approval' THEN amount ELSE 0 END), 0) as pending_amt
                FROM field_recoveries
                WHERE recovery_date = ?
            ";
            $recParams = [$date];
            if (!$canSwitchMobileStaff && !can_review_field_approvals()) {
                $recSql .= " AND collected_by_user_id = ?";
                $recParams[] = current_user_id();
            }
            $recRes = db_fetch_one($recSql, $recParams);

            // Booker Market Credit (Udhaar under this booker's shops, or total company receivables for managers)
            $mktSql = "
                SELECT
                    COUNT(*) as total_customers,
                    SUM(CASE WHEN c.current_balance > 0.01 THEN 1 ELSE 0 END) as debtor_customers,
                    COALESCE(SUM(CASE WHEN c.current_balance > 0 THEN c.current_balance ELSE 0 END), 0) as market_credit
                FROM customers c
                WHERE c.is_deleted = 0
            ";
            $mktParams = [];
            if ($scopedBookerId !== 0) {
                $mktSql .= apply_customer_booker_scope_sql('c', $mktParams, $scopedBookerId);
            } elseif ($bookerId > 0 && !$canSwitchMobileStaff) {
                $mktSql .= " AND c.booker_id = ?";
                $mktParams[] = $bookerId;
            }
            $mktRow = db_fetch_one($mktSql, $mktParams) ?: [];
            $marketCredit = (float)($mktRow['market_credit'] ?? 0);
            $assignedCustomersCount = (int)($mktRow['total_customers'] ?? 0);
            $debtorCustomersCount   = (int)($mktRow['debtor_customers'] ?? 0);

            // Pending approvals count for Super Admin / Head Office reviewers
            $pendingApprovalsCount = 0;
            if (!$isBookerScoped && can_review_field_approvals()) {
                $pRuns = (int)db_fetch_val("SELECT COUNT(*) FROM delivery_runs WHERE handover_status = 'pending_approval' AND status != 'completed'");
                $pRecs = (int)db_fetch_val("SELECT COUNT(*) FROM field_recoveries WHERE status = 'pending_approval'");
                $pendingApprovalsCount = $pRuns + $pRecs;
            }

            json_success('Daily summary KPIs', [
                'orders_count'             => (int)($ordRes['cnt'] ?? 0),
                'orders_amount'            => (float)($ordRes['total'] ?? 0),
                'runs_count'               => (int)($delRes['runs_count'] ?? 0),
                'total_bills'              => (int)($delRes['total_bills'] ?? 0),
                'delivered_bills'          => (int)($delRes['delivered_bills'] ?? 0),
                'cash_collected'           => (float)($delRes['cash_collected'] ?? 0),
                'excess_collected'         => (float)($delRes['excess_collected'] ?? 0),
                'credit_given'             => (float)($delRes['credit_given'] ?? 0),
                'returns_value'            => (float)($delRes['return_value'] ?? 0),
                'pending_returns'          => (int)($retRes['pending_items'] ?? 0),
                'verified_returns'         => (int)($retRes['verified_items'] ?? 0),
                'recovery_count'           => (int)($recRes['count_all'] ?? 0),
                'recovery_amount'          => (float)($recRes['amount_all'] ?? 0),
                'recovery_pending_count'   => (int)($recRes['pending_cnt'] ?? 0),
                'recovery_pending_amount'  => (float)($recRes['pending_amt'] ?? 0),
                'market_credit'            => $marketCredit,
                'assigned_customers_count' => $assignedCustomersCount,
                'debtor_customers_count'   => $debtorCustomersCount,
                'is_booker_scoped'         => $isBookerScoped,
                'scoped_booker_id'         => $scopedBookerId,
                'pending_approvals_count'  => $pendingApprovalsCount,
            ]);
            break;

        // -------------------------------------------------------------
        // 13. PHARMA EXPIRY & BATCH ALERTS (FOR MOBILE + ANDROID NOTIFICATIONS)
        // -------------------------------------------------------------
        case 'pharma_alerts':
            if (!function_exists('is_pharma_feature_enabled') || !is_pharma_feature_enabled()) {
                json_success('Pharma mode disabled', ['enabled' => false, 'counts' => ['total_alert_batches' => 0], 'items' => []]);
                break;
            }
            if (!has_any_permission(['inventory_view', 'mobile_reports_view', 'mobile_order_book', 'mobile_verify_warehouse', 'mobile_customer_ledger'])) {
                json_error('Permission denied for expiry alerts.', [], 403);
            }
            $alerts = pharma_get_expiry_alerts(0);
            json_success('Pharma expiry alerts loaded', $alerts);
            break;

        default:
            json_error("Invalid or missing action parameter: '{$action}'", [], 400);
    }
} catch (Exception $e) {
    if (db()->inTransaction()) {
        db()->rollBack();
    }
    error_log("Error in Mobile App API ({$action}): " . $e->getMessage());
    json_error("Server error: " . $e->getMessage(), [], 500);
}
