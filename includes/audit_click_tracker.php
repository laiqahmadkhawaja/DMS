<?php
/**
 * Global Non-Blocking Client-Side Click & Filter Change Audit Tracker
 * Included cleanly in both ERP footer and Mobile App layout.
 */
if (!defined('DMS_RUNNING') || empty($_SESSION['user_id'])) {
    return;
}
?>
<script>
(function() {
    if (window.__dmsAuditTrackerBound) return;
    window.__dmsAuditTrackerBound = true;

    const TRACK_URL = <?= json_encode(APP_URL . '/ajax/audit/track_click.php') ?>;
    const SELECTOR = 'a, button, [role="button"], input[type="submit"], input[type="button"], input[type="checkbox"], input[type="radio"], .nav-link, .dropdown-item, .page-link, .pos-product-card, [onclick], [data-bs-toggle]';
    let lastSig = '';
    let lastAt = 0;

    function sendEvent(payload) {
        const now = Date.now();
        const sig = payload.event_type + '|' + payload.label + '|' + payload.target;
        if (sig === lastSig && (now - lastAt) < 150) {
            return;
        }
        lastSig = sig;
        lastAt = now;

        const body = JSON.stringify(payload);
        try {
            if (navigator.sendBeacon) {
                const blob = new Blob([body], { type: 'application/json' });
                if (navigator.sendBeacon(TRACK_URL, blob)) return;
            }
        } catch (e) {}

        try {
            fetch(TRACK_URL, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: body,
                keepalive: true,
                credentials: 'same-origin'
            }).catch(function() {});
        } catch (e) {}
    }

    function extractLabel(el) {
        if (!el) return '';
        if (el.tagName === 'SELECT') {
            const opt = el.options && el.selectedIndex >= 0 ? el.options[el.selectedIndex] : null;
            const nameOrId = el.getAttribute('name') || el.id || 'select';
            return nameOrId + '=' + (opt ? (opt.text || opt.value) : el.value);
        }
        const txt = (el.innerText || el.textContent || '').replace(/\s+/g, ' ').trim();
        if (txt) return txt.slice(0, 100);
        if (el.value && (el.type === 'submit' || el.type === 'button')) return String(el.value).slice(0, 100);
        return (el.getAttribute('title') || el.getAttribute('aria-label') || el.getAttribute('name') || el.id || el.tagName || '').slice(0, 100);
    }

    function extractTarget(el) {
        if (!el) return '';
        return el.getAttribute('href')
            || el.getAttribute('data-bs-target')
            || el.getAttribute('onclick')
            || el.id
            || el.getAttribute('name')
            || '';
    }

    function extractRecordId(el, targetStr) {
        const attrId = el.getAttribute('data-id') || el.getAttribute('data-record-id') || '';
        if (attrId) return attrId;
        const m = String(targetStr || '').match(/[?&](?:id|invoice_id|order_id|settlement_id|load_sheet_id|customer_id|return_id)=([A-Za-z0-9_-]+)/);
        if (m) return m[1];
        const pm = String(window.location.search || '').match(/[?&](?:id|invoice_id|order_id|settlement_id|load_sheet_id|customer_id|return_id)=([A-Za-z0-9_-]+)/);
        return pm ? pm[1] : '';
    }

    document.addEventListener('click', function(ev) {
        const rawTarget = ev.target;
        if (!rawTarget || !rawTarget.closest) return;
        const el = rawTarget.closest(SELECTOR);
        if (!el) return;
        // Skip bare <select> click (change event handles value selection cleanly)
        if (el.tagName === 'SELECT') return;

        const target = extractTarget(el);
        sendEvent({
            event_type: 'click',
            tag: el.tagName.toLowerCase(),
            label: extractLabel(el),
            target: target,
            page: window.location.pathname + window.location.search,
            record_id: extractRecordId(el, target)
        });
    }, { capture: true, passive: true });

    document.addEventListener('change', function(ev) {
        const el = ev.target;
        if (!el || el.tagName !== 'SELECT') return;
        const target = el.id || el.getAttribute('name') || 'select';
        sendEvent({
            event_type: 'change',
            tag: 'select',
            label: extractLabel(el),
            target: target,
            page: window.location.pathname + window.location.search,
            record_id: extractRecordId(el, target)
        });
    }, { capture: true, passive: true });
})();
</script>
