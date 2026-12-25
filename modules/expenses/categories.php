<?php
/**
 * DMS - Distribution Management System
 * Expense Categories Management
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';

require_login();
require_permission('expenses_manage');

$pageTitle = "Expense Categories";
$activeMenu = "expenses";
$errors = [];

$editId = (int)($_GET['edit_id'] ?? 0);
$formCat = [
    'id'            => 0,
    'category_code' => '',
    'category_name' => '',
    'account_id'    => 6050,
    'description'   => '',
    'is_active'     => 1,
];

if ($editId > 0 && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $existingCat = db_fetch_one("SELECT * FROM expense_categories WHERE id = ?", [$editId]);
    if ($existingCat) {
        $formCat = [
            'id'            => (int)$existingCat['id'],
            'category_code' => $existingCat['category_code'],
            'category_name' => $existingCat['category_name'],
            'account_id'    => (int)$existingCat['account_id'],
            'description'   => $existingCat['description'] ?? '',
            'is_active'     => (int)$existingCat['is_active'],
        ];
    } else {
        set_flash('danger', 'Expense category not found.');
        header('Location: categories.php');
        exit;
    }
}

// Handle Add / Edit Category
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $categoryId  = (int)($_POST['category_id'] ?? 0);
    $code        = strtoupper(trim(clean_input($_POST['category_code'] ?? '')));
    $name        = trim(clean_input($_POST['category_name'] ?? ''));
    $accountId   = (int)($_POST['account_id'] ?? 6050);
    $description = clean_input($_POST['description'] ?? '');
    $isActive    = $categoryId > 0 ? (isset($_POST['is_active']) ? 1 : 0) : 1;

    $formCat = [
        'id'            => $categoryId,
        'category_code' => $code,
        'category_name' => $name,
        'account_id'    => $accountId,
        'description'   => $description,
        'is_active'     => $isActive,
    ];

    if (empty($code)) {
        $errors[] = "Category code is required (e.g. EXP-MARKET).";
    }
    if (empty($name)) {
        $errors[] = "Category name is required.";
    }
    if ($accountId <= 0) {
        $errors[] = "Please select a linked General Ledger account.";
    }

    if (empty($errors)) {
        $dup = $categoryId > 0
            ? db_fetch_one("SELECT id FROM expense_categories WHERE category_code = ? AND id != ?", [$code, $categoryId])
            : db_fetch_one("SELECT id FROM expense_categories WHERE category_code = ?", [$code]);
        if ($dup) {
            $errors[] = "Category code '{$code}' is already in use by another category.";
        }
    }

    if (empty($errors)) {
        try {
            if ($categoryId > 0) {
                $stmt = db()->prepare("
                    UPDATE expense_categories
                    SET category_code = ?, category_name = ?, account_id = ?, description = ?, is_active = ?
                    WHERE id = ?
                ");
                $stmt->execute([$code, $name, $accountId, $description, $isActive, $categoryId]);
                log_audit('update_expense_category', 'expenses', $categoryId, "Updated expense category {$code} ({$name})");
                set_flash('success', "Expense category '{$name}' updated successfully.");
            } else {
                $stmt = db()->prepare("
                    INSERT INTO expense_categories (category_code, category_name, account_id, description, is_active)
                    VALUES (?, ?, ?, ?, 1)
                ");
                $stmt->execute([$code, $name, $accountId, $description]);
                $newCatId = (int)db()->lastInsertId();
                log_audit('create_expense_category', 'expenses', $newCatId, "Created expense category {$code} ({$name})");
                set_flash('success', "Expense category '{$name}' created successfully.");
            }
            header('Location: categories.php');
            exit;
        } catch (Exception $e) {
            $errors[] = "Database error: " . $e->getMessage();
        }
    }
}

// Fetch categories and expense accounts
$categories = db_fetch_all("
    SELECT ec.*, a.account_code, a.account_name,
        (SELECT COUNT(e.id) FROM expenses e WHERE e.expense_category_id = ec.id) as expense_count,
        (SELECT COALESCE(SUM(e.amount), 0) FROM expenses e WHERE e.expense_category_id = ec.id) as total_spent
    FROM expense_categories ec
    LEFT JOIN accounts a ON ec.account_id = a.id
    ORDER BY ec.id ASC
");

$expenseAccounts = db_fetch_all("
    SELECT id, account_code, account_name 
    FROM accounts 
    WHERE account_type = 'expense' AND is_active = 1 
    ORDER BY account_code ASC
");

require_once INCLUDES_PATH . '/header.php';
require_once INCLUDES_PATH . '/sidebar.php';
require_once INCLUDES_PATH . '/topbar.php';
?>

        <div class="d-flex justify-content-between align-items-center mb-3">
            <div>
                <h4 class="mb-1 text-navy fw-bold">
                    <i class="bi bi-tags me-2"></i>Expense Categories
                </h4>
                <p class="text-muted small mb-0">Configure operational cost heads and map them to corresponding General Ledger expense accounts.</p>
            </div>
            <div>
                <a href="index.php" class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-arrow-left me-1"></i> Back to Expenses
                </a>
            </div>
        </div>

        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger shadow-sm py-2">
                <ul class="mb-0 ps-3">
                    <?php foreach ($errors as $err): ?>
                        <li><?= htmlspecialchars($err) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <div class="row g-4">
            
            <!-- Inline Create / Edit Category Form -->
            <div class="col-lg-4">
                <div class="card border-0 shadow-sm sticky-top" style="top: 20px;">
                    <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center">
                        <div class="fw-bold text-navy">
                            <i class="bi bi-<?= $formCat['id'] > 0 ? 'pencil-square' : 'plus-square' ?> me-1"></i>
                            <?= $formCat['id'] > 0 ? 'Edit Category' : 'Add Category' ?>
                        </div>
                        <?php if ($formCat['id'] > 0): ?>
                            <a href="categories.php" class="btn btn-outline-secondary btn-sm py-0 px-2">Cancel</a>
                        <?php endif; ?>
                    </div>
                    <div class="card-body p-3">
                        <form method="POST" action="categories.php<?= $formCat['id'] > 0 ? '?edit_id=' . (int)$formCat['id'] : '' ?>">
                            <input type="hidden" name="category_id" value="<?= (int)$formCat['id'] ?>">
                            
                            <div class="mb-3">
                                <label class="form-label small fw-semibold">Category Code <span class="text-danger">*</span></label>
                                <input type="text" name="category_code" class="form-control form-control-sm text-uppercase" value="<?= htmlspecialchars($formCat['category_code']) ?>" placeholder="e.g. EXP-MARKET" required>
                                <div class="form-text">Unique code identifier</div>
                            </div>

                            <div class="mb-3">
                                <label class="form-label small fw-semibold">Category Name <span class="text-danger">*</span></label>
                                <input type="text" name="category_name" class="form-control form-control-sm" value="<?= htmlspecialchars($formCat['category_name']) ?>" placeholder="e.g. Market Promotion & Samples" required>
                            </div>

                            <div class="mb-3">
                                <label class="form-label small fw-semibold">Linked General Ledger Account <span class="text-danger">*</span></label>
                                <select name="account_id" class="form-select form-select-sm" required>
                                    <?php foreach ($expenseAccounts as $acc): ?>
                                        <option value="<?= $acc['id'] ?>" <?= (int)$acc['id'] === (int)$formCat['account_id'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($acc['account_code']) ?> - <?= htmlspecialchars($acc['account_name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="form-text">Which GL expense account will be debited</div>
                            </div>

                            <div class="mb-3">
                                <label class="form-label small fw-semibold">Description</label>
                                <textarea name="description" class="form-control form-control-sm" rows="2" placeholder="Description of this expense head"><?= htmlspecialchars($formCat['description']) ?></textarea>
                            </div>

                            <?php if ($formCat['id'] > 0): ?>
                                <div class="form-check form-switch mb-3">
                                    <input class="form-check-input" type="checkbox" id="catIsActive" name="is_active" value="1" <?= !empty($formCat['is_active']) ? 'checked' : '' ?>>
                                    <label class="form-check-label small fw-semibold" for="catIsActive">Active Category</label>
                                </div>
                            <?php endif; ?>

                            <button type="submit" class="btn btn-primary btn-sm w-100 fw-bold">
                                <i class="bi bi-save me-1"></i> <?= $formCat['id'] > 0 ? 'Update Category' : 'Save Category' ?>
                            </button>

                        </form>
                    </div>
                </div>
            </div>

            <!-- Categories Table -->
            <div class="col-lg-8">
                <div class="card border-0 shadow-sm">
                    <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center">
                        <div class="fw-bold text-navy"><i class="bi bi-list-ul me-1"></i> Expense Categories List</div>
                        <span class="badge bg-light text-dark border"><?= count($categories) ?> categories</span>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0 dms-datatable">
                                <thead class="table-light">
                                    <tr>
                                        <th>Code</th>
                                        <th>Category Name</th>
                                        <th>Linked GL Account</th>
                                        <th>Description</th>
                                        <th class="text-center">Vouchers</th>
                                        <th class="text-end">Total Spent</th>
                                        <th class="text-center">Status</th>
                                        <th class="text-center" style="width: 75px;">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($categories as $cat): ?>
                                        <tr class="<?= ((int)$formCat['id'] === (int)$cat['id']) ? 'table-primary' : '' ?>">
                                            <td class="fw-bold text-navy text-nowrap"><?= htmlspecialchars($cat['category_code']) ?></td>
                                            <td class="fw-semibold"><?= htmlspecialchars($cat['category_name']) ?></td>
                                            <td class="small text-muted text-nowrap">
                                                <?= htmlspecialchars($cat['account_code']) ?> - <?= htmlspecialchars($cat['account_name'] ?? 'Default Expense') ?>
                                            </td>
                                            <td class="small text-muted"><?= htmlspecialchars($cat['description'] ?: '—') ?></td>
                                            <td class="text-center">
                                                <span class="badge bg-light text-dark border"><?= (int)$cat['expense_count'] ?></span>
                                            </td>
                                            <td class="text-end fw-bold text-navy">
                                                <?= format_currency($cat['total_spent']) ?>
                                            </td>
                                            <td class="text-center">
                                                <?php if ((int)$cat['is_active'] === 1): ?>
                                                    <span class="badge bg-success-subtle text-success border border-success-subtle">Active</span>
                                                <?php else: ?>
                                                    <span class="badge bg-secondary-subtle text-secondary border border-secondary-subtle">Inactive</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-center text-nowrap">
                                                <a href="categories.php?edit_id=<?= (int)$cat['id'] ?>" class="btn btn-sm btn-outline-secondary" title="Edit Category">
                                                    <i class="bi bi-pencil"></i>
                                                </a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

        </div>

<?php require_once INCLUDES_PATH . '/footer.php'; ?>
