<?php
/**
 * DMS - Distribution Management System
 * Shared Expense Form & Partner Allocation Script (used by create.php and edit.php)
 */

if (!defined('DMS_RUNNING')) {
    exit('Direct access not permitted.');
}

$isEditMode      = ($formMode ?? 'create') === 'edit';
$selectedPaidBy  = $formData['paid_by_select'] ?? 'central_cash';
$selectedSplit   = $formData['split_type'] ?? 'equal_50_50';
$customSplitsMap = $formData['custom_shares'] ?? [];
$hasInitialCustom = ($selectedSplit === 'custom' && !empty($customSplitsMap));
?>
        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger shadow-sm py-2">
                <ul class="mb-0 ps-3">
                    <?php foreach ($errors as $err): ?>
                        <li><?= htmlspecialchars($err) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <div class="row justify-content-center">
            <div class="col-lg-8 col-md-10">
                <div class="card border-0 shadow-sm">
                    <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center">
                        <div class="fw-bold text-navy">
                            <i class="bi bi-receipt me-1"></i>
                            <?= $isEditMode ? 'Edit Expense Voucher #' . htmlspecialchars($formData['expense_number'] ?? '') : 'Expense Voucher Details' ?>
                        </div>
                        <?php if ($isEditMode): ?>
                            <span class="badge bg-warning-subtle text-dark border border-warning-subtle">Editing Voucher</span>
                        <?php endif; ?>
                    </div>
                    <div class="card-body p-4">
                        <form method="POST" action="<?= htmlspecialchars($formAction) ?>" id="expenseForm">
                            
                            <div class="row g-3 mb-3">
                                <div class="col-md-6">
                                    <label class="form-label fw-semibold">Expense Date <span class="text-danger">*</span></label>
                                    <input type="date" name="expense_date" class="form-control" value="<?= htmlspecialchars($formData['expense_date'] ?? date('Y-m-d')) ?>" required autofocus>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label fw-semibold">Expense Category <span class="text-danger">*</span></label>
                                    <select name="expense_category_id" class="form-select" required>
                                        <option value="">-- Select Expense Category --</option>
                                        <?php foreach ($categories as $cat): ?>
                                            <option value="<?= $cat['id'] ?>" <?= ((int)($formData['expense_category_id'] ?? 0) === (int)$cat['id']) ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($cat['category_name']) ?> (<?= htmlspecialchars($cat['category_code']) ?>)
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>

                            <div class="row g-3 mb-3">
                                <div class="col-md-6">
                                    <label class="form-label fw-semibold">Paid From Account <span class="text-danger">*</span></label>
                                    <?php
                                        $groupedAccs = ['cash' => [], 'bank' => [], 'wallet' => []];
                                        foreach ($paymentAccounts as $pa) {
                                            $groupedAccs[$pa['sub_type']][] = $pa;
                                        }
                                        $selectedAccId = (int)($formData['paid_from_account_id'] ?? ACC_CASH_MAIN);
                                    ?>
                                    <select name="paid_from_account_id" class="form-select" required>
                                        <?php if (!empty($groupedAccs['cash'])): ?>
                                            <optgroup label="💵 Cash in Hand / Drawers">
                                                <?php foreach ($groupedAccs['cash'] as $acc): ?>
                                                    <option value="<?= $acc['id'] ?>" <?= ($selectedAccId === (int)$acc['id']) ? 'selected' : '' ?>>
                                                        <?= htmlspecialchars($acc['account_code']) ?> - <?= htmlspecialchars($acc['account_name']) ?> [Bal: <?= format_currency($acc['current_balance']) ?>]
                                                    </option>
                                                <?php endforeach; ?>
                                            </optgroup>
                                        <?php endif; ?>
                                        <?php if (!empty($groupedAccs['bank'])): ?>
                                            <optgroup label="🏦 Commercial Bank Accounts">
                                                <?php foreach ($groupedAccs['bank'] as $acc): ?>
                                                    <option value="<?= $acc['id'] ?>" <?= ($selectedAccId === (int)$acc['id']) ? 'selected' : '' ?>>
                                                        <?= htmlspecialchars($acc['account_code']) ?> - <?= htmlspecialchars($acc['account_name']) ?> <?= $acc['bank_name'] ? "({$acc['bank_name']})" : "" ?> [Bal: <?= format_currency($acc['current_balance']) ?>]
                                                    </option>
                                                <?php endforeach; ?>
                                            </optgroup>
                                        <?php endif; ?>
                                        <?php if (!empty($groupedAccs['wallet'])): ?>
                                            <optgroup label="📱 Digital Wallets (JazzCash / EasyPaisa / Raast)">
                                                <?php foreach ($groupedAccs['wallet'] as $acc): ?>
                                                    <option value="<?= $acc['id'] ?>" <?= ($selectedAccId === (int)$acc['id']) ? 'selected' : '' ?>>
                                                        <?= htmlspecialchars($acc['account_code']) ?> - <?= htmlspecialchars($acc['account_name']) ?> <?= $acc['account_number'] ? "({$acc['account_number']})" : "" ?> [Bal: <?= format_currency($acc['current_balance']) ?>]
                                                    </option>
                                                <?php endforeach; ?>
                                            </optgroup>
                                        <?php endif; ?>
                                    </select>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label fw-semibold">Payment Mode <span class="text-danger">*</span></label>
                                    <?php $selMode = $formData['payment_mode'] ?? 'cash'; ?>
                                    <select name="payment_mode" class="form-select" required>
                                        <option value="cash" <?= $selMode === 'cash' ? 'selected' : '' ?>>Cash (Drawer / Handover)</option>
                                        <option value="bank" <?= $selMode === 'bank' ? 'selected' : '' ?>>Bank (Transfer / Cheque / Online)</option>
                                        <option value="wallet" <?= $selMode === 'wallet' ? 'selected' : '' ?>>Digital Wallet (JazzCash / EasyPaisa / Raast)</option>
                                    </select>
                                </div>
                            </div>

                            <div class="row g-3 mb-3">
                                <div class="col-md-6">
                                    <label class="form-label fw-semibold">Expense Amount (Rs.) <span class="text-danger">*</span></label>
                                    <div class="input-group">
                                        <span class="input-group-text bg-light fw-bold text-navy">Rs.</span>
                                        <input type="number" step="0.01" min="0.01" name="amount" id="expenseAmountInput" class="form-control form-control-lg fw-bold text-navy" value="<?= htmlspecialchars((string)($formData['amount'] ?? '')) ?>" placeholder="0.00" required>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label fw-semibold">Payee / Recipient Name</label>
                                    <input type="text" name="payee_name" class="form-control" value="<?= htmlspecialchars($formData['payee_name'] ?? '') ?>" placeholder="e.g. PSO Petrol Pump, Driver Saghar, Tea Vendor">
                                </div>
                            </div>

                            <div class="row g-3 mb-3">
                                <div class="col-md-6">
                                    <label class="form-label fw-semibold">Bill / Slip / Reference #</label>
                                    <input type="text" name="reference_voucher" class="form-control" value="<?= htmlspecialchars($formData['reference_voucher'] ?? '') ?>" placeholder="e.g. Fuel receipt #, Invoice ref">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label fw-semibold">Description / Purpose</label>
                                    <input type="text" name="description" class="form-control" value="<?= htmlspecialchars($formData['description'] ?? '') ?>" placeholder="e.g. 20 Litres Diesel for Route Delivery Van">
                                </div>
                            </div>

                            <?php if ($isPartnerEnabled): ?>
                            <!-- Partner Khata & Expense Sharing System -->
                            <div class="card bg-light border-primary border-opacity-25 mb-4 shadow-sm">
                                <div class="card-header bg-primary bg-opacity-10 py-2 d-flex justify-content-between align-items-center">
                                    <span class="fw-bold text-navy small">
                                        <i class="bi bi-people-fill me-1 text-primary"></i> Partner Accounts & Expense Allocation
                                    </span>
                                    <span class="badge bg-primary">Automated Khata Ledger</span>
                                </div>
                                <div class="card-body p-3">
                                    <div class="row g-3">
                                        <div class="col-md-6">
                                            <label class="form-label small fw-semibold">
                                                Paid By (Payment Source) <span class="text-danger">*</span>
                                            </label>
                                            <select name="paid_by_type" id="paidByType" class="form-select form-select-sm" onchange="onPayerChange()">
                                                <option value="central_cash" <?= $selectedPaidBy === 'central_cash' ? 'selected' : '' ?>>
                                                    🏢 Central Company Fund / Drawer Cash
                                                </option>
                                                <?php foreach ($activePartners as $p): 
                                                    $pKey = 'partner_' . $p['id'];
                                                ?>
                                                    <option value="<?= $pKey ?>" <?= $selectedPaidBy === $pKey ? 'selected' : '' ?>>
                                                        👤 <?= htmlspecialchars($p['partner_name']) ?> <?= !empty($p['urdu_name']) ? '(' . htmlspecialchars($p['urdu_name']) . ')' : '' ?> (Paid Out of Pocket)
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                            <div class="form-text small" id="payerNote">
                                                Select Central Company Fund if paid from company drawer, or choose the specific partner who funded this expense.
                                            </div>
                                        </div>

                                        <div class="col-md-6">
                                            <label class="form-label small fw-semibold">
                                                Expense Division / Split Method <span class="text-danger">*</span>
                                            </label>
                                            <select name="split_type" id="splitType" class="form-select form-select-sm" onchange="onSplitChange()">
                                                <option value="equal_50_50" <?= ($selectedSplit === 'equal_50_50' || $selectedSplit === 'equal') ? 'selected' : '' ?>>
                                                    ⚖️ Shared Equal Split (Among All Partners)
                                                </option>
                                                <option value="by_percentage" <?= $selectedSplit === 'by_percentage' ? 'selected' : '' ?>>
                                                    📊 By Configured Share % (Partnership Ratios)
                                                </option>
                                                <?php foreach ($activePartners as $p): 
                                                    $optVal = 'only_' . $p['id'];
                                                ?>
                                                    <option value="<?= $optVal ?>" <?= $selectedSplit === $optVal ? 'selected' : '' ?>>
                                                        👤 100% <?= htmlspecialchars($p['partner_name']) ?> (Exclusive to Partner)
                                                    </option>
                                                <?php endforeach; ?>
                                                <option value="custom" <?= $selectedSplit === 'custom' ? 'selected' : '' ?>>
                                                    ✏️ Custom Split (Manual Proportions)
                                                </option>
                                                <option value="none" <?= $selectedSplit === 'none' ? 'selected' : '' ?>>
                                                    🏢 General Company Expense (Unallocated Pool)
                                                </option>
                                            </select>
                                        </div>
                                    </div>

                                    <!-- Custom Split Inputs -->
                                    <div id="customSplitRow" class="mt-3 p-3 bg-white rounded border <?= $selectedSplit === 'custom' ? '' : 'd-none' ?>">
                                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2 pb-2 border-bottom">
                                            <span class="small fw-bold text-navy">
                                                <i class="bi bi-sliders me-1 text-primary"></i> Custom Partner Split (Max: Total Expense)
                                            </span>
                                            <div class="d-flex align-items-center gap-2">
                                                <span class="badge bg-light text-dark border" id="customSplitStatusBadge">Allocated: Rs. 0.00</span>
                                                <button type="button" class="btn btn-xs btn-outline-primary py-0 px-2" onclick="autoFillCustomShares(true)" title="Split total expense automatically">
                                                    <i class="bi bi-magic me-1"></i> Auto-Split
                                                </button>
                                            </div>
                                        </div>
                                        <div class="row g-2">
                                            <?php foreach ($activePartners as $p): 
                                                $pid = (int)$p['id'];
                                                $prefillVal = isset($customSplitsMap[$pid]) ? number_format((float)$customSplitsMap[$pid], 2, '.', '') : '';
                                            ?>
                                                <div class="col-md-6 mb-1">
                                                    <label class="form-label small text-muted mb-1"><?= htmlspecialchars($p['partner_name']) ?> Share (Rs.):</label>
                                                    <input type="number"
                                                           step="0.01"
                                                           min="0"
                                                           name="custom_split_<?= $pid ?>"
                                                           class="form-control form-control-sm custom-partner-split"
                                                           data-partner="<?= htmlspecialchars($p['partner_name']) ?>"
                                                           data-partner-id="<?= $pid ?>"
                                                           data-share-type="<?= htmlspecialchars($p['expense_share_type'] ?? 'equal') ?>"
                                                           data-share-value="<?= (float)($p['expense_share_value'] ?? 0) ?>"
                                                           value="<?= htmlspecialchars($prefillVal) ?>"
                                                           placeholder="0.00"
                                                           oninput="onCustomSplitInput()">
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                        <div id="customSplitErrorAlert" class="alert alert-danger py-1 px-2 mt-2 mb-0 small d-none"></div>
                                    </div>

                                    <!-- Live Khata Split Preview Banner -->
                                    <div class="alert alert-info py-2 px-3 mt-3 mb-0 small" id="splitPreviewBanner">
                                        <div class="d-flex align-items-center">
                                            <i class="bi bi-info-circle-fill me-2 fs-6"></i>
                                            <div id="splitPreviewText">
                                                <strong>Equal Split:</strong> Expense is shared equally among all active partners.
                                            </div>
                                        </div>
                                    </div>

                                </div>
                            </div>
                            <?php else: ?>
                            <!-- Standard Business Mode Notice -->
                            <div class="alert alert-light border border-secondary-subtle py-2 px-3 mb-4 small text-muted d-flex align-items-center">
                                <i class="bi bi-info-circle text-primary me-2 fs-5"></i>
                                <div>
                                    <strong>Standard Business Mode:</strong>
                                    This expense is debited directly from the selected payment account without partner capital allocation.
                                </div>
                            </div>
                            <?php endif; ?>

                            <div class="d-flex justify-content-between align-items-center mt-4 pt-3 border-top">
                                <a href="<?= $isEditMode ? 'view.php?id=' . (int)$formData['id'] : 'index.php' ?>" class="btn btn-light">Cancel</a>
                                <button type="submit" class="btn btn-primary px-4 fw-bold" id="btnSaveExpense">
                                    <i class="bi bi-check-circle me-1"></i> <?= $isEditMode ? 'Update & Post Voucher' : 'Save & Post Voucher' ?>
                                </button>
                            </div>

                        </form>
                    </div>
                </div>
            </div>
        </div>

<script>
<?php if ($isPartnerEnabled): ?>
let customSplitDirty = <?= $hasInitialCustom ? 'true' : 'false' ?>;

function onPayerChange() {
    const payerEl = document.getElementById('paidByType');
    if (!payerEl) return;
    const payer = payerEl.value;
    const paidFromGroup = document.querySelector('select[name="paid_from_account_id"]').closest('.col-md-6');
    const payerNote = document.getElementById('payerNote');

    if (payer === 'central_cash') {
        paidFromGroup.style.opacity = '1';
        paidFromGroup.style.pointerEvents = 'auto';
        if (payerNote) payerNote.innerHTML = '<span class="text-success"><i class="bi bi-check-circle me-1"></i> Expense funded from central company drawer.</span>';
    } else {
        paidFromGroup.style.opacity = '0.5';
        const optText = payerEl.options[payerEl.selectedIndex]?.text || 'Partner';
        if (payerNote) payerNote.innerHTML = `<span class="text-primary fw-semibold"><i class="bi bi-wallet2 me-1"></i> ${optText} - Partner capital account will be credited.</span>`;
    }
    updateSplitPreview();
}

function autoFillCustomShares(force = false) {
    const splitEl = document.getElementById('splitType');
    const amountInput = document.getElementById('expenseAmountInput');
    const inputs = Array.from(document.querySelectorAll('.custom-partner-split'));
    if (!splitEl || !amountInput || inputs.length === 0) return;
    if (splitEl.value !== 'custom' && !force) return;

    const amount = Math.max(0, parseFloat(amountInput.value) || 0);
    if (!force && customSplitDirty) {
        const hasAnyValue = inputs.some(inp => (parseFloat(inp.value) || 0) > 0);
        if (hasAnyValue) return;
    }

    if (force) {
        customSplitDirty = false;
    }

    const totalCents = Math.round(amount * 100);
    if (totalCents <= 0) {
        inputs.forEach(inp => inp.value = '0.00');
        updateSplitPreview();
        return;
    }

    // Check if partners have configured percentage ratios; otherwise split equally
    let totalPct = 0;
    let hasPct = false;
    inputs.forEach(inp => {
        const st = inp.getAttribute('data-share-type');
        const sv = parseFloat(inp.getAttribute('data-share-value')) || 0;
        if (st === 'percentage' && sv > 0) {
            hasPct = true;
            totalPct += sv;
        }
    });

    if (hasPct && totalPct > 0) {
        let allocatedCents = 0;
        inputs.forEach((inp, idx) => {
            const sv = parseFloat(inp.getAttribute('data-share-value')) || 0;
            let cents;
            if (idx === inputs.length - 1) {
                cents = Math.max(0, totalCents - allocatedCents);
            } else {
                cents = Math.round((totalCents * sv) / totalPct);
                allocatedCents += cents;
            }
            inp.value = (cents / 100).toFixed(2);
        });
    } else {
        const count = inputs.length;
        const baseCents = Math.floor(totalCents / count);
        const remainder = totalCents % count;
        inputs.forEach((inp, idx) => {
            const cents = baseCents + (idx < remainder ? 1 : 0);
            inp.value = (cents / 100).toFixed(2);
        });
    }

    updateSplitPreview();
}

function onCustomSplitInput() {
    customSplitDirty = true;
    updateSplitPreview();
}

function onSplitChange() {
    const splitEl = document.getElementById('splitType');
    if (!splitEl) return;
    const splitType = splitEl.value;
    const customRow = document.getElementById('customSplitRow');
    if (customRow) {
        if (splitType === 'custom') {
            customRow.classList.remove('d-none');
            autoFillCustomShares(false);
        } else {
            customRow.classList.add('d-none');
        }
    }
    updateSplitPreview();
}

function getCustomSplitTotals() {
    const amountInput = document.getElementById('expenseAmountInput');
    const amount = Math.max(0, parseFloat(amountInput?.value) || 0);
    const customInputs = Array.from(document.querySelectorAll('.custom-partner-split'));
    let sum = 0;
    let hasNegative = false;
    let parts = [];

    customInputs.forEach(inp => {
        const rawVal = parseFloat(inp.value);
        const val = isNaN(rawVal) ? 0 : rawVal;
        if (val < 0) hasNegative = true;
        sum += Math.max(0, val);
        const pName = inp.getAttribute('data-partner') || 'Partner';
        parts.push(`${pName}: Rs. ${val.toFixed(2)}`);
    });

    sum = Math.round(sum * 100) / 100;
    const roundedAmount = Math.round(amount * 100) / 100;
    const remaining = Math.round((roundedAmount - sum) * 100) / 100;
    const exceeds = sum > roundedAmount;

    return { amount: roundedAmount, sum, remaining, exceeds, hasNegative, parts, customInputs };
}

function updateSplitPreview() {
    const amountInput = document.getElementById('expenseAmountInput');
    const payerEl = document.getElementById('paidByType');
    const splitEl = document.getElementById('splitType');
    const textEl = document.getElementById('splitPreviewText');
    const bannerEl = document.getElementById('splitPreviewBanner');
    const statusBadge = document.getElementById('customSplitStatusBadge');
    const errorAlert = document.getElementById('customSplitErrorAlert');
    const saveBtn = document.getElementById('btnSaveExpense');
    if (!amountInput || !payerEl || !splitEl || !textEl) return;

    const amount = parseFloat(amountInput.value) || 0;
    const splitType = splitEl.value;
    const payerText = payerEl.options[payerEl.selectedIndex]?.text || 'Central Fund';

    if (bannerEl) {
        bannerEl.classList.remove('alert-danger', 'alert-warning');
        bannerEl.classList.add('alert-info');
    }
    if (errorAlert) errorAlert.classList.add('d-none');
    if (saveBtn) saveBtn.disabled = false;

    if (splitType === 'equal_50_50' || splitType === 'equal') {
        textEl.innerHTML = `<strong>Allocation Summary:</strong> Total Rs. ${amount.toFixed(2)} split equally across all active partners. Payer: <strong>${payerText}</strong>`;
    } else if (splitType === 'by_percentage') {
        textEl.innerHTML = `<strong>Allocation Summary:</strong> Total Rs. ${amount.toFixed(2)} divided by configured partner share %. Payer: <strong>${payerText}</strong>`;
    } else if (splitType.startsWith('only_')) {
        const selText = splitEl.options[splitEl.selectedIndex]?.text || 'Partner';
        textEl.innerHTML = `<strong>Allocation Summary:</strong> Entire expense (Rs. ${amount.toFixed(2)}) debited directly to <strong>${selText}</strong>.`;
    } else if (splitType === 'custom') {
        const totals = getCustomSplitTotals();
        totals.customInputs.forEach(inp => {
            inp.classList.toggle('is-invalid', totals.exceeds || (parseFloat(inp.value) || 0) < 0);
        });

        if (statusBadge) {
            statusBadge.className = 'badge border';
            if (totals.hasNegative) {
                statusBadge.classList.add('bg-danger-subtle', 'text-danger', 'border-danger');
                statusBadge.textContent = 'Negative share not allowed';
            } else if (totals.exceeds) {
                statusBadge.classList.add('bg-danger', 'text-white', 'border-danger');
                statusBadge.textContent = `Exceeds by Rs. ${Math.abs(totals.remaining).toFixed(2)}`;
            } else if (totals.amount > 0 && Math.abs(totals.remaining) <= 0.01) {
                statusBadge.classList.add('bg-success-subtle', 'text-success', 'border-success');
                statusBadge.textContent = `Allocated: Rs. ${totals.sum.toFixed(2)} / Rs. ${totals.amount.toFixed(2)}`;
            } else {
                statusBadge.classList.add('bg-info-subtle', 'text-dark', 'border-info');
                statusBadge.textContent = `Allocated: Rs. ${totals.sum.toFixed(2)} | Remaining: Rs. ${totals.remaining.toFixed(2)}`;
            }
        }

        if (totals.hasNegative || totals.exceeds) {
            if (errorAlert) {
                errorAlert.classList.remove('d-none');
                errorAlert.innerHTML = totals.hasNegative
                    ? '<i class="bi bi-exclamation-triangle-fill me-1"></i> Partner share amounts cannot be negative.'
                    : `<i class="bi bi-exclamation-triangle-fill me-1"></i> Total partner shares (<strong>Rs. ${totals.sum.toFixed(2)}</strong>) cannot exceed total expense (<strong>Rs. ${totals.amount.toFixed(2)}</strong>). Reduce shares by Rs. ${Math.abs(totals.remaining).toFixed(2)}.`;
            }
            if (bannerEl) {
                bannerEl.classList.remove('alert-info');
                bannerEl.classList.add('alert-danger');
            }
            if (saveBtn) saveBtn.disabled = true;
        }

        textEl.innerHTML = `<strong>Custom Allocation:</strong> ` + (totals.parts.length > 0 ? totals.parts.join(' | ') : 'Enter split amounts');
    } else {
        textEl.innerHTML = `<strong>Company Overhead:</strong> This expense will not affect partner individual accounts and will be paid from the general fund.`;
    }
}

document.getElementById('expenseAmountInput')?.addEventListener('input', function() {
    const splitEl = document.getElementById('splitType');
    if (splitEl && splitEl.value === 'custom' && !customSplitDirty) {
        autoFillCustomShares(true);
    } else {
        updateSplitPreview();
    }
});

document.getElementById('expenseForm')?.addEventListener('submit', function(e) {
    const splitEl = document.getElementById('splitType');
    if (splitEl && splitEl.value === 'custom') {
        const totals = getCustomSplitTotals();
        if (totals.hasNegative) {
            e.preventDefault();
            alert('Partner share amounts cannot be negative.');
            return false;
        }
        if (totals.amount > 0 && totals.sum <= 0) {
            e.preventDefault();
            alert('Please enter partner share amounts for Custom Split.');
            return false;
        }
        if (totals.exceeds) {
            e.preventDefault();
            alert(`Total custom partner shares (Rs. ${totals.sum.toFixed(2)}) cannot exceed the total expense amount (Rs. ${totals.amount.toFixed(2)}).`);
            return false;
        }
    }
});

document.addEventListener('DOMContentLoaded', function() {
    onPayerChange();
    onSplitChange();
});
<?php endif; ?>

document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        window.location.href = '<?= $isEditMode ? 'view.php?id=' . (int)$formData['id'] : 'index.php' ?>';
    }
});
</script>
