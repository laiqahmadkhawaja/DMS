<?php
/**
 * DMS - Distribution Management System
 * Edit Manual Double-Entry Journal Voucher (JV)
 *
 * Updates the manual JV atomically and recalculates all old + new GL account
 * and party subledger balances so balances remain exact.
 */

define('DMS_RUNNING', true);
require_once __DIR__ . '/../../config/config.php';
require_once INCLUDES_PATH . '/auth.php';
require_once INCLUDES_PATH . '/permission.php';

require_login();
require_permission('journal_edit');

$journalId = (int)($_GET['id'] ?? $_POST['journal_id'] ?? 0);
if ($journalId <= 0) {
    set_flash('danger', 'Invalid Journal Voucher ID.');
    header('Location: journal_list.php');
    exit;
}

$entry = db_fetch_one("SELECT * FROM journal_entries WHERE id = ?", [$journalId]);
if (!$entry) {
    set_flash('danger', 'Journal Voucher not found.');
    header('Location: journal_list.php');
    exit;
}

if (!is_manual_journal_editable($entry)) {
    set_flash('warning', 'Only standalone Manual Journal Vouchers can be edited directly. System-linked vouchers remain locked to protect subledger and stock balances.');
    header('Location: journal_view.php?id=' . $journalId);
    exit;
}

$existingLines = db_fetch_all("
    SELECT id, account_id, debit, credit, description, party_type, party_id
    FROM journal_entry_lines
    WHERE journal_entry_id = ?
    ORDER BY id ASC
", [$journalId]);

$pageTitle = "Edit Journal Voucher - " . $entry['entry_number'];
$activeMenu = "journal_entries";
$errors = [];

$formDate = (string)$entry['entry_date'];
$formNarration = (string)$entry['narration'];
$formLines = [];

foreach ($existingLines as $el) {
    $partyVal = (!empty($el['party_type']) && !empty($el['party_id']))
        ? ($el['party_type'] . ':' . (int)$el['party_id'])
        : '';
    $formLines[] = [
        'account_id'  => (int)$el['account_id'],
        'debit'       => ((float)$el['debit'] > 0) ? number_format((float)$el['debit'], 2, '.', '') : '',
        'credit'      => ((float)$el['credit'] > 0) ? number_format((float)$el['credit'], 2, '.', '') : '',
        'description' => (string)($el['description'] ?? ''),
        'party'       => $partyVal,
    ];
}

// Handle Form Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $formDate      = clean_input($_POST['entry_date'] ?? '');
    $formNarration = clean_input($_POST['narration'] ?? '');
    $accounts      = $_POST['account_id'] ?? [];
    $debits        = $_POST['debit'] ?? [];
    $credits       = $_POST['credit'] ?? [];
    $descs         = $_POST['description'] ?? [];
    $parties       = $_POST['party'] ?? [];

    $formLines = [];
    foreach ($accounts as $idx => $accRaw) {
        $formLines[] = [
            'account_id'  => (int)$accRaw,
            'debit'       => trim((string)($debits[$idx] ?? '')),
            'credit'      => trim((string)($credits[$idx] ?? '')),
            'description' => clean_input($descs[$idx] ?? ''),
            'party'       => clean_input($parties[$idx] ?? ''),
        ];
    }

    if (empty($formDate) || !strtotime($formDate)) {
        $errors[] = "Valid voucher date is required.";
    }
    if (empty($formNarration)) {
        $errors[] = "Voucher narration / explanation is required.";
    }

    $parsed = parse_manual_journal_post_lines($accounts, $debits, $credits, $descs, $parties, $formNarration);
    if (!empty($parsed['errors'])) {
        $errors = array_merge($errors, $parsed['errors']);
    }

    if (empty($errors)) {
        try {
            $result = update_manual_journal_entry(
                $journalId,
                [
                    'entry_date' => $formDate,
                    'narration'  => $formNarration,
                ],
                $parsed['validLines']
            );

            set_flash('success', "Manual Journal Voucher {$result['entry_number']} updated cleanly and all affected balances resynchronized.");
            header('Location: journal_view.php?id=' . $journalId);
            exit;
        } catch (Exception $e) {
            $errors[] = "Failed to update journal voucher: " . $e->getMessage();
        }
    }
}

while (count($formLines) < 2) {
    $formLines[] = [
        'account_id'  => 0,
        'debit'       => '',
        'credit'      => '',
        'description' => '',
        'party'       => '',
    ];
}

// Fetch active accounts plus any account already referenced on this voucher
$usedAccountIds = array_values(array_unique(array_filter(array_map(
    static fn($l) => (int)($l['account_id'] ?? 0),
    $formLines
))));
if (!empty($usedAccountIds)) {
    $placeholders = implode(',', array_fill(0, count($usedAccountIds), '?'));
    $accountsList = db_fetch_all("
        SELECT id, account_code, account_name, account_type, current_balance, is_active
        FROM accounts
        WHERE is_active = 1 OR id IN ($placeholders)
        ORDER BY account_code ASC
    ", $usedAccountIds);
} else {
    $accountsList = db_fetch_all("
        SELECT id, account_code, account_name, account_type, current_balance, is_active
        FROM accounts
        WHERE is_active = 1
        ORDER BY account_code ASC
    ");
}

$customers = db_fetch_all("
    SELECT c.id, c.customer_code, c.shop_name, c.owner_name, c.phone, c.current_balance, a.area_name
    FROM customers c
    LEFT JOIN areas a ON c.area_id = a.id
    WHERE c.is_deleted = 0
    ORDER BY c.shop_name ASC, c.id ASC
");
$suppliers = db_fetch_all("
    SELECT id, supplier_code, supplier_name, company_name, current_balance
    FROM suppliers
    WHERE is_deleted = 0
    ORDER BY supplier_name ASC, id ASC
");

$knownParties = [];
foreach ($customers as $c) {
    $knownParties['customer:' . $c['id']] = true;
}
foreach ($suppliers as $s) {
    $knownParties['supplier:' . $s['id']] = true;
}

// Resolve fallback labels for any existing non-standard or soft-deleted party links
$extraPartyOptions = [];
foreach ($formLines as $fl) {
    $pVal = (string)($fl['party'] ?? '');
    if ($pVal !== '' && !isset($knownParties[$pVal]) && !isset($extraPartyOptions[$pVal])) {
        $parts = explode(':', $pVal, 2);
        $pType = $parts[0] ?? '';
        $pId = (int)($parts[1] ?? 0);
        $label = ucfirst($pType) . ' #' . $pId;
        if ($pType === 'customer' && $pId > 0) {
            $name = db_fetch_val("SELECT shop_name FROM customers WHERE id = ?", [$pId]);
            if ($name) $label = $name . ' (Archived Customer • ID #' . $pId . ')';
        } elseif ($pType === 'supplier' && $pId > 0) {
            $name = db_fetch_val("SELECT supplier_name FROM suppliers WHERE id = ?", [$pId]);
            if ($name) $label = $name . ' (Archived Supplier • ID #' . $pId . ')';
        } elseif ($pType === 'salesman' && $pId > 0) {
            $name = db_fetch_val("SELECT full_name FROM salesmen WHERE id = ?", [$pId]);
            if ($name) $label = $name . ' (Salesman • ID #' . $pId . ')';
        } elseif ($pType === 'partner' && $pId > 0) {
            $name = db_fetch_val("SELECT partner_name FROM partners WHERE id = ?", [$pId]);
            if ($name) $label = $name . ' (Partner • ID #' . $pId . ')';
        }
        $extraPartyOptions[$pVal] = $label;
    }
}

function render_jv_edit_party_options(array $customers, array $suppliers, array $extraPartyOptions = [], string $selected = ''): string {
    $html = '<option value="">-- None --</option>';
    if (!empty($extraPartyOptions)) {
        $html .= '<optgroup label="Existing Linked Party">';
        foreach ($extraPartyOptions as $pVal => $pLabel) {
            $sel = ($selected === $pVal) ? ' selected' : '';
            $html .= '<option value="' . htmlspecialchars($pVal) . '"' . $sel . '>' . htmlspecialchars($pLabel) . '</option>';
        }
        $html .= '</optgroup>';
    }

    $html .= '<optgroup label="Customers">';
    foreach ($customers as $c) {
        $optVal = 'customer:' . (int)$c['id'];
        $meta = ['Customer', 'ID #' . (int)$c['id']];
        if (!empty($c['customer_code'])) {
            $meta[] = $c['customer_code'];
        }
        if (!empty($c['area_name'])) {
            $meta[] = $c['area_name'];
        }
        $label = $c['shop_name'] . ' (' . implode(' • ', $meta) . ')';
        $sel = ($selected === $optVal) ? ' selected' : '';
        $html .= '<option value="' . htmlspecialchars($optVal) . '"'
            . ' data-code="' . htmlspecialchars($c['customer_code'] ?? '') . '"'
            . ' data-area="' . htmlspecialchars($c['area_name'] ?? '') . '"'
            . ' data-phone="' . htmlspecialchars($c['phone'] ?? '') . '"'
            . ' data-owner="' . htmlspecialchars($c['owner_name'] ?? '') . '"'
            . ' data-balance="' . htmlspecialchars((string)($c['current_balance'] ?? '')) . '"'
            . $sel . '>' . htmlspecialchars($label) . '</option>';
    }
    $html .= '</optgroup>';

    $html .= '<optgroup label="Suppliers">';
    foreach ($suppliers as $s) {
        $optVal = 'supplier:' . (int)$s['id'];
        $meta = ['Supplier', 'ID #' . (int)$s['id']];
        if (!empty($s['supplier_code'])) {
            $meta[] = $s['supplier_code'];
        }
        if (!empty($s['company_name'])) {
            $meta[] = $s['company_name'];
        }
        $label = $s['supplier_name'] . ' (' . implode(' • ', $meta) . ')';
        $sel = ($selected === $optVal) ? ' selected' : '';
        $html .= '<option value="' . htmlspecialchars($optVal) . '"'
            . ' data-code="' . htmlspecialchars($s['supplier_code'] ?? '') . '"'
            . ' data-owner="' . htmlspecialchars($s['company_name'] ?? '') . '"'
            . ' data-balance="' . htmlspecialchars((string)($s['current_balance'] ?? '')) . '"'
            . $sel . '>' . htmlspecialchars($label) . '</option>';
    }
    $html .= '</optgroup>';

    return $html;
}

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
require_once INCLUDES_PATH . '/topbar.php';
?>

<div class="content-wrapper">
    <div class="container-fluid py-3">

        <div class="d-flex justify-content-between align-items-center mb-3">
            <div>
                <h4 class="mb-1 text-navy fw-bold">
                    <i class="bi bi-pencil-square me-2"></i>Edit Manual Journal Voucher: <?= htmlspecialchars($entry['entry_number']) ?>
                </h4>
                <p class="text-muted small mb-0">Modify lines, accounts, dates, or parties safely. GL accounts and customer/supplier ledgers recalculate automatically.</p>
            </div>
            <div>
                <a href="journal_view.php?id=<?= $journalId ?>" class="btn btn-outline-secondary">
                    <i class="bi bi-arrow-left me-1"></i> Back to Voucher (ESC)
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

        <form method="POST" action="journal_edit.php?id=<?= $journalId ?>" id="jvEditForm">
            <input type="hidden" name="journal_id" value="<?= $journalId ?>">

            <!-- Header Card -->
            <div class="card border-0 shadow-sm mb-3">
                <div class="card-body p-3">
                    <div class="row g-3">
                        <div class="col-md-3">
                            <label class="form-label fw-semibold">Voucher #</label>
                            <input type="text" class="form-control bg-light fw-bold" value="<?= htmlspecialchars($entry['entry_number']) ?>" readonly>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold">Voucher Date <span class="text-danger">*</span></label>
                            <input type="date" name="entry_date" class="form-control" value="<?= htmlspecialchars($formDate) ?>" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Narration / Memo <span class="text-danger">*</span></label>
                            <input type="text" name="narration" class="form-control" value="<?= htmlspecialchars($formNarration) ?>" required autofocus>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Lines Table Card -->
            <div class="card border-0 shadow-sm mb-3">
                <div class="card-header bg-white py-2 border-bottom d-flex justify-content-between align-items-center">
                    <div class="fw-bold text-navy"><i class="bi bi-list-columns-reverse me-1"></i> Voucher Debit & Credit Lines</div>
                    <button type="button" class="btn btn-sm btn-outline-primary" id="btnAddRow">
                        <i class="bi bi-plus-circle me-1"></i> Add Line
                    </button>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive jv-lines-table-wrap">
                        <table class="table table-bordered align-middle mb-0" id="linesTable">
                            <thead class="table-light">
                                <tr>
                                    <th style="width: 27%;">Account Title <span class="text-danger">*</span></th>
                                    <th style="width: 12%;" class="text-end">Debit (Rs.)</th>
                                    <th style="width: 12%;" class="text-end">Credit (Rs.)</th>
                                    <th style="width: 19%;">Description / Sub-narration</th>
                                    <th style="width: 26%;">Party Link (Optional)</th>
                                    <th style="width: 4%;" class="text-center">Action</th>
                                </tr>
                            </thead>
                            <tbody id="linesBody">
                                <?php foreach ($formLines as $line): ?>
                                    <tr>
                                        <td>
                                            <select name="account_id[]" class="form-select form-select-sm acc-select" required>
                                                <option value="">-- Select Account --</option>
                                                <?php foreach ($accountsList as $acc): ?>
                                                    <option value="<?= $acc['id'] ?>" <?= ((int)$line['account_id'] === (int)$acc['id']) ? 'selected' : '' ?>>
                                                        <?= htmlspecialchars($acc['account_code']) ?> - <?= htmlspecialchars($acc['account_name']) ?> (<?= strtoupper($acc['account_type']) ?>)<?= empty($acc['is_active']) ? ' [INACTIVE]' : '' ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </td>
                                        <td>
                                            <input type="number" step="0.01" min="0" name="debit[]" class="form-control form-control-sm text-end fw-bold text-primary debit-input" placeholder="0.00" value="<?= htmlspecialchars((string)$line['debit']) ?>">
                                        </td>
                                        <td>
                                            <input type="number" step="0.01" min="0" name="credit[]" class="form-control form-control-sm text-end fw-bold text-danger credit-input" placeholder="0.00" value="<?= htmlspecialchars((string)$line['credit']) ?>">
                                        </td>
                                        <td>
                                            <input type="text" name="description[]" class="form-control form-control-sm" placeholder="Line details" value="<?= htmlspecialchars((string)$line['description']) ?>">
                                        </td>
                                        <td>
                                            <select name="party[]" class="form-select form-select-sm searchable-select party-select">
                                                <?= render_jv_edit_party_options($customers, $suppliers, $extraPartyOptions, (string)($line['party'] ?? '')) ?>
                                            </select>
                                        </td>
                                        <td class="text-center">
                                            <button type="button" class="btn btn-sm btn-outline-danger btn-remove" title="Remove line"><i class="bi bi-x-lg"></i></button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot class="table-light fw-bold">
                                <tr>
                                    <td class="text-end">Total:</td>
                                    <td class="text-end text-primary fs-6" id="totalDebitDisplay">Rs. 0.00</td>
                                    <td class="text-end text-danger fs-6" id="totalCreditDisplay">Rs. 0.00</td>
                                    <td colspan="3" class="align-middle">
                                        <div class="d-flex align-items-center justify-content-between">
                                            <span id="balanceStatusBadge" class="badge bg-secondary">Awaiting input</span>
                                            <span class="small text-muted" id="diffDisplay">Difference: Rs. 0.00</span>
                                        </div>
                                    </td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Submit Toolbar -->
            <div class="d-flex justify-content-between align-items-center">
                <a href="journal_view.php?id=<?= $journalId ?>" class="btn btn-light">Cancel</a>
                <button type="submit" class="btn btn-primary px-4 fw-bold" id="btnSubmitJV">
                    <i class="bi bi-check-circle me-1"></i> Save Changes & Update Balances
                </button>
            </div>

        </form>

    </div>
</div>

<template id="jvLineTemplate">
    <tr>
        <td>
            <select name="account_id[]" class="form-select form-select-sm acc-select" required>
                <option value="">-- Select Account --</option>
                <?php foreach ($accountsList as $acc): ?>
                    <option value="<?= $acc['id'] ?>">
                        <?= htmlspecialchars($acc['account_code']) ?> - <?= htmlspecialchars($acc['account_name']) ?> (<?= strtoupper($acc['account_type']) ?>)<?= empty($acc['is_active']) ? ' [INACTIVE]' : '' ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </td>
        <td>
            <input type="number" step="0.01" min="0" name="debit[]" class="form-control form-control-sm text-end fw-bold text-primary debit-input" placeholder="0.00" value="">
        </td>
        <td>
            <input type="number" step="0.01" min="0" name="credit[]" class="form-control form-control-sm text-end fw-bold text-danger credit-input" placeholder="0.00" value="">
        </td>
        <td>
            <input type="text" name="description[]" class="form-control form-control-sm" placeholder="Line details" value="">
        </td>
        <td>
            <select name="party[]" class="form-select form-select-sm searchable-select party-select">
                <?= render_jv_edit_party_options($customers, $suppliers, $extraPartyOptions, '') ?>
            </select>
        </td>
        <td class="text-center">
            <button type="button" class="btn btn-sm btn-outline-danger btn-remove" title="Remove line"><i class="bi bi-x-lg"></i></button>
        </td>
    </tr>
</template>

<style>
@media (min-width: 992px) {
    .jv-lines-table-wrap { overflow: visible; }
}
.jv-lines-table-wrap .dms-searchable-dropdown {
    min-width: 340px;
    left: auto;
    right: 0;
}
</style>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const linesBody = document.getElementById('linesBody');
    const btnAddRow = document.getElementById('btnAddRow');
    const totalDebitDisplay = document.getElementById('totalDebitDisplay');
    const totalCreditDisplay = document.getElementById('totalCreditDisplay');
    const balanceStatusBadge = document.getElementById('balanceStatusBadge');
    const diffDisplay = document.getElementById('diffDisplay');
    const btnSubmit = document.getElementById('btnSubmitJV');

    function calculateTotals() {
        let totalDCents = 0;
        let totalCCents = 0;

        document.querySelectorAll('.debit-input').forEach(input => {
            const val = parseFloat(input.value) || 0;
            totalDCents += Math.round(val * 100);
        });

        document.querySelectorAll('.credit-input').forEach(input => {
            const val = parseFloat(input.value) || 0;
            totalCCents += Math.round(val * 100);
        });

        const totalD = totalDCents / 100;
        const totalC = totalCCents / 100;
        const diffCents = Math.abs(totalDCents - totalCCents);
        const diff = diffCents / 100;

        totalDebitDisplay.textContent = 'Rs. ' + totalD.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
        totalCreditDisplay.textContent = 'Rs. ' + totalC.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
        diffDisplay.textContent = 'Difference: Rs. ' + diff.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});

        if (totalDCents > 0 && diffCents === 0) {
            balanceStatusBadge.className = 'badge bg-success';
            balanceStatusBadge.textContent = 'BALANCED (Rs. 0.00)';
            btnSubmit.disabled = false;
        } else if (totalDCents === 0 && totalCCents === 0) {
            balanceStatusBadge.className = 'badge bg-secondary';
            balanceStatusBadge.textContent = 'Awaiting input';
            btnSubmit.disabled = true;
        } else {
            balanceStatusBadge.className = 'badge bg-danger';
            balanceStatusBadge.textContent = 'UNBALANCED';
            btnSubmit.disabled = true;
        }
    }

    linesBody.addEventListener('input', function(e) {
        if (e.target.classList.contains('debit-input') || e.target.classList.contains('credit-input')) {
            calculateTotals();
        }
    });

    linesBody.addEventListener('click', function(e) {
        const btn = e.target.closest('.btn-remove');
        if (btn) {
            const rowCount = linesBody.querySelectorAll('tr').length;
            if (rowCount > 2) {
                btn.closest('tr').remove();
                calculateTotals();
            } else {
                alert('A journal voucher must have at least 2 lines.');
            }
        }
    });

    const jvLineTemplate = document.getElementById('jvLineTemplate');
    btnAddRow.addEventListener('click', function() {
        const clone = jvLineTemplate.content.firstElementChild.cloneNode(true);
        linesBody.appendChild(clone);
        const partySelect = clone.querySelector('.party-select');
        if (partySelect && typeof window.initSearchableSelect === 'function') {
            window.initSearchableSelect(partySelect);
        }
        calculateTotals();
    });

    calculateTotals();
});

document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        window.location.href = 'journal_view.php?id=<?= $journalId ?>';
    }
});
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
