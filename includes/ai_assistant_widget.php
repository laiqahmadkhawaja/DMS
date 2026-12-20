<?php
/**
 * DMS - Distribution Management System
 * Floating AI Voice & Chat Assistant Widget (Desktop ERP + Mobile App)
 */

if (!defined('DMS_RUNNING')) {
    return;
}

if (!function_exists('is_ai_assistant_feature_enabled') || !is_ai_assistant_feature_enabled()) {
    return;
}

require_once INCLUDES_PATH . '/ai_gemini_service.php';

if (!ai_user_can_see_widget()) {
    return;
}

$aiCfg         = ai_get_config();
$aiCtx         = ai_get_user_context();
$aiQuick       = ai_get_quick_prompts($aiCtx);
$aiIsMobile    = !empty($aiWidgetIsMobileApp);
$aiConfigured  = $aiCfg['api_key'] !== '';
$aiCanSettings = $aiCtx['is_admin'] || has_permission('settings_manage');
$aiReadOn       = !empty($aiCtx['read_feature_on']);
$aiWriteOn      = !empty($aiCtx['write_feature_on']);
$aiModeSubtitle = ($aiReadOn && $aiWriteOn)
    ? 'Q&amp;A + Safe Actions'
    : ($aiReadOn ? 'Read-Only Q&amp;A' : 'Safe Actions Only');
$aiEndpoint    = APP_URL . '/ajax/ai/assistant.php';
$aiSettingsUrl = APP_URL . '/modules/settings/index.php#aiGeminiKeyInput';
?>
<style>
#dmsAiFab {
    position: fixed;
    right: <?= $aiIsMobile ? '16px' : '22px' ?>;
    bottom: <?= $aiIsMobile ? '78px' : '46px' ?>;
    z-index: 1048;
    border: 0;
    border-radius: 999px;
    padding: 11px 16px;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    background: linear-gradient(135deg, #2563eb 0%, #4f46e5 100%);
    color: #fff;
    font-weight: 600;
    font-size: 0.875rem;
    box-shadow: 0 10px 25px rgba(37, 99, 235, 0.35);
    cursor: pointer;
    transition: transform .18s ease, box-shadow .18s ease;
}
#dmsAiFab:hover {
    transform: translateY(-2px);
    box-shadow: 0 14px 30px rgba(37, 99, 235, 0.45);
}
#dmsAiDrawer {
    position: fixed;
    right: <?= $aiIsMobile ? '12px' : '22px' ?>;
    bottom: <?= $aiIsMobile ? '76px' : '102px' ?>;
    width: 400px;
    max-width: calc(100vw - 24px);
    height: 560px;
    max-height: calc(100vh - <?= $aiIsMobile ? '104px' : '124px' ?>);
    z-index: 1052;
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 16px;
    box-shadow: 0 22px 50px rgba(15, 23, 42, 0.24);
    display: none;
    flex-direction: column;
    overflow: hidden;
    font-family: inherit;
}
#dmsAiDrawer.open {
    display: flex;
}
.dms-ai-header {
    background: linear-gradient(135deg, #1e293b 0%, #312e81 100%);
    color: #fff;
    padding: 12px 14px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
}
.dms-ai-title {
    display: flex;
    align-items: center;
    gap: 8px;
    min-width: 0;
}
.dms-ai-badge {
    font-size: 0.65rem;
    background: rgba(255,255,255,0.16);
    padding: 2px 7px;
    border-radius: 999px;
    font-weight: 500;
    white-space: nowrap;
}
.dms-ai-header-actions {
    display: flex;
    align-items: center;
    gap: 3px;
}
.dms-ai-icon-btn {
    background: rgba(255,255,255,0.14);
    color: #fff;
    border: 0;
    border-radius: 8px;
    width: 28px;
    height: 28px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    font-size: 0.82rem;
}
.dms-ai-icon-btn:hover, .dms-ai-icon-btn.active { background: rgba(255,255,255,0.28); }
.dms-ai-lang {
    background: rgba(255,255,255,0.14);
    color: #fff;
    border: 1px solid rgba(255,255,255,0.22);
    border-radius: 8px;
    font-size: 0.72rem;
    padding: 3px 6px;
    height: 30px;
}
.dms-ai-lang option { color: #0f172a; background: #fff; }
.dms-ai-prompts {
    display: flex;
    gap: 6px;
    overflow-x: auto;
    padding: 8px 12px;
    background: #f8fafc;
    border-bottom: 1px solid #e2e8f0;
    scrollbar-width: thin;
}
.dms-ai-chip {
    flex: 0 0 auto;
    border: 1px solid #cbd5e1;
    background: #fff;
    color: #334155;
    border-radius: 999px;
    padding: 4px 10px;
    font-size: 0.74rem;
    cursor: pointer;
    white-space: nowrap;
}
.dms-ai-chip:hover { background: #eff6ff; border-color: #93c5fd; color: #1d4ed8; }
.dms-ai-messages {
    flex: 1 1 auto;
    overflow-y: auto;
    padding: 12px;
    background: #f1f5f9;
    display: flex;
    flex-direction: column;
    gap: 10px;
}
.dms-ai-msg {
    max-width: 88%;
    padding: 9px 12px;
    border-radius: 12px;
    font-size: 0.84rem;
    line-height: 1.45;
    word-break: break-word;
}
.dms-ai-msg.user {
    align-self: flex-end;
    background: #2563eb;
    color: #fff;
    border-bottom-right-radius: 4px;
}
.dms-ai-msg.model {
    align-self: flex-start;
    background: #ffffff;
    color: #0f172a;
    border: 1px solid #e2e8f0;
    border-bottom-left-radius: 4px;
}
.dms-ai-msg-tools {
    margin-top: 6px;
    padding-top: 5px;
    border-top: 1px dashed #e2e8f0;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    font-size: 0.7rem;
    color: #64748b;
}
.dms-ai-speak-btn {
    border: 0;
    background: #eff6ff;
    color: #2563eb;
    border-radius: 6px;
    padding: 2px 7px;
    font-size: 0.7rem;
    cursor: pointer;
}
.dms-ai-links {
    margin-top: 7px;
    display: flex;
    flex-wrap: wrap;
    gap: 5px;
}
.dms-ai-link-btn {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    font-size: 0.72rem;
    font-weight: 600;
    color: #1d4ed8;
    background: #eff6ff;
    border: 1px solid #bfdbfe;
    border-radius: 999px;
    padding: 3px 9px;
    text-decoration: none;
    cursor: pointer;
    transition: background .15s ease;
}
.dms-ai-link-btn:hover {
    background: #dbeafe;
    color: #1e40af;
}
.dms-ai-inline-link {
    color: #1d4ed8;
    text-decoration: underline;
    text-decoration-color: rgba(37, 99, 235, 0.45);
    text-underline-offset: 2px;
    font-weight: 600;
    border-radius: 4px;
    padding: 0 2px;
    transition: background .12s ease, color .12s ease;
}
.dms-ai-inline-link:hover {
    background: #dbeafe;
    color: #1e40af;
    text-decoration-color: #1e40af;
}
.dms-ai-inline-link .bi {
    font-size: 0.65em;
    margin-left: 2px;
    vertical-align: 1px;
    opacity: 0.78;
}
.dms-ai-md-heading {
    font-weight: 700;
    font-size: 0.86rem;
    color: #1e293b;
    margin: 7px 0 3px;
}
.dms-ai-md-heading:first-child { margin-top: 0; }
.dms-ai-body-wrap {
    position: relative;
    flex: 1 1 auto;
    display: flex;
    flex-direction: column;
    min-height: 0;
}
.dms-ai-history-pane {
    position: absolute;
    inset: 0;
    z-index: 5;
    background: #f8fafc;
    display: none;
    flex-direction: column;
    overflow: hidden;
}
.dms-ai-history-pane.open { display: flex; }
.dms-ai-history-list {
    flex: 1 1 auto;
    overflow-y: auto;
    padding: 10px;
    display: flex;
    flex-direction: column;
    gap: 7px;
}
.dms-ai-history-item {
    background: #fff;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    padding: 8px 10px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    cursor: pointer;
    transition: border-color .15s ease, background .15s ease;
}
.dms-ai-history-item:hover { border-color: #93c5fd; background: #eff6ff; }
.dms-ai-history-item.active { border-color: #2563eb; background: #eff6ff; }
.dms-ai-draft-card {
    background: #fff;
    border: 1px solid #bfdbfe;
    border-left: 4px solid #2563eb;
    border-radius: 10px;
    padding: 10px 11px;
    font-size: 0.8rem;
    box-shadow: 0 2px 8px rgba(37,99,235,0.08);
}
.dms-ai-draft-table {
    width: 100%;
    border-collapse: collapse;
    margin: 7px 0;
    font-size: 0.75rem;
}
.dms-ai-draft-table th, .dms-ai-draft-table td {
    padding: 4px 5px;
    border-bottom: 1px solid #e2e8f0;
}
.dms-ai-inputbar {
    padding: 10px;
    background: #fff;
    border-top: 1px solid #e2e8f0;
    display: flex;
    align-items: center;
    gap: 6px;
}
.dms-ai-input {
    flex: 1 1 auto;
    border: 1px solid #cbd5e1;
    border-radius: 10px;
    padding: 8px 11px;
    font-size: 0.85rem;
    outline: none;
}
.dms-ai-input:focus { border-color: #2563eb; box-shadow: 0 0 0 2px rgba(37,99,235,0.15); }
.dms-ai-mic-btn, .dms-ai-send-btn {
    border: 0;
    border-radius: 10px;
    width: 38px;
    height: 38px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
}
.dms-ai-mic-btn { background: #f1f5f9; color: #334155; }
.dms-ai-mic-btn.listening { background: #ef4444; color: #fff; animation: dmsAiPulse 1.1s infinite; }
.dms-ai-mic-btn.processing { background: #e0f2fe; color: #0369a1; cursor: wait; }
.dms-ai-send-btn { background: #2563eb; color: #fff; }
.dms-ai-send-btn:disabled { opacity: 0.55; cursor: not-allowed; }
@keyframes dmsAiPulse {
    0%, 100% { box-shadow: 0 0 0 0 rgba(239,68,68,0.55); }
    50% { box-shadow: 0 0 0 8px rgba(239,68,68,0); }
}
@media (max-width: 576px) {
    #dmsAiFab {
        right: 14px;
        bottom: <?= $aiIsMobile ? '76px' : '18px' ?>;
        padding: 10px 14px;
    }
    #dmsAiDrawer {
        left: 8px;
        right: 8px;
        width: auto;
        max-width: none;
        bottom: <?= $aiIsMobile ? '74px' : '74px' ?>;
        height: 70vh;
    }
    .dms-ai-header { padding: 10px 10px; gap: 6px; }
    .dms-ai-title .fw-bold { font-size: 0.78rem !important; }
    .dms-ai-icon-btn { width: 26px; height: 26px; font-size: 0.78rem; }
    .dms-ai-lang { height: 26px; padding: 2px 4px; font-size: 0.68rem; }
}
</style>

<button type="button" id="dmsAiFab" aria-label="Open DMS Personalized AI" title="DMS Personalized AI">
    <i class="bi bi-stars"></i>
    <span>DMS AI</span>
</button>

<div id="dmsAiDrawer" role="dialog" aria-label="DMS Personalized AI">
    <div class="dms-ai-header">
        <div class="dms-ai-title">
            <i class="bi bi-stars text-info fs-5"></i>
            <div class="text-truncate">
                <div class="fw-bold small lh-sm">DMS Personalized AI</div>
                <div class="opacity-75" style="font-size:0.68rem;"><?= $aiModeSubtitle ?></div>
            </div>
        </div>
        <div class="dms-ai-header-actions">
            <select id="dmsAiLang" class="dms-ai-lang" title="Voice Input & Speech Language">
                <option value="en-PK">EN</option>
                <option value="ur-PK">اردو</option>
            </select>
            <button type="button" id="dmsAiHistoryBtn" class="dms-ai-icon-btn" title="Chat History">
                <i class="bi bi-clock-history"></i>
            </button>
            <button type="button" id="dmsAiNewChatBtn" class="dms-ai-icon-btn" title="New Chat">
                <i class="bi bi-plus-lg"></i>
            </button>
            <button type="button" id="dmsAiVoiceToggle" class="dms-ai-icon-btn" title="Toggle Auto Voice Reply">
                <i class="bi <?= $aiCfg['voice_reply'] ? 'bi-volume-up-fill' : 'bi-volume-mute-fill' ?>"></i>
            </button>
            <button type="button" id="dmsAiCloseBtn" class="dms-ai-icon-btn" title="Close">
                <i class="bi bi-x-lg"></i>
            </button>
        </div>
    </div>

    <?php if (!$aiConfigured): ?>
    <div class="px-3 py-2 bg-warning-subtle text-warning-emphasis border-bottom small d-flex align-items-center justify-content-between gap-2">
        <span><i class="bi bi-key me-1"></i>AI API Key not set yet.</span>
        <?php if ($aiCanSettings): ?>
        <a href="<?= htmlspecialchars($aiSettingsUrl, ENT_QUOTES, 'UTF-8') ?>" class="btn btn-xs btn-warning py-0 px-2 fw-semibold" style="font-size:0.72rem;">Setup</a>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="dms-ai-prompts" id="dmsAiPrompts">
        <?php foreach ($aiQuick as $qp): ?>
        <button type="button" class="dms-ai-chip" data-prompt="<?= htmlspecialchars($qp, ENT_QUOTES, 'UTF-8') ?>">
            <?= htmlspecialchars($qp, ENT_QUOTES, 'UTF-8') ?>
        </button>
        <?php endforeach; ?>
    </div>

    <div class="dms-ai-body-wrap">
        <div class="dms-ai-messages" id="dmsAiMessages"></div>
        <div class="dms-ai-history-pane" id="dmsAiHistoryPane">
            <div class="px-3 py-2 bg-white border-bottom d-flex align-items-center justify-content-between">
                <span class="fw-bold small text-dark"><i class="bi bi-clock-history me-1 text-primary"></i>Saved Chat History</span>
                <button type="button" class="btn btn-xs btn-outline-primary py-0 px-2" id="dmsAiHistoryNewBtn" style="font-size:0.74rem;">+ New Chat</button>
            </div>
            <div class="dms-ai-history-list" id="dmsAiHistoryList"></div>
        </div>
    </div>

    <form id="dmsAiForm" class="dms-ai-inputbar" autocomplete="off">
        <button type="button" id="dmsAiMicBtn" class="dms-ai-mic-btn" title="Speak Question (Voice Input)">
            <i class="bi bi-mic-fill"></i>
        </button>
        <input type="text" id="dmsAiInput" class="dms-ai-input" placeholder="Ask in English, Roman Urdu, or Urdu..." maxlength="1500">
        <button type="submit" id="dmsAiSendBtn" class="dms-ai-send-btn" title="Send">
            <i class="bi bi-send-fill"></i>
        </button>
    </form>
</div>

<script>
(function () {
    const endpoint = <?= json_encode($aiEndpoint) ?>;
    const isMobileApp = <?= $aiIsMobile ? 'true' : 'false' ?>;
    const canOpenInlineDocs = <?= !empty($aiCtx['can_erp']) ? 'true' : 'false' ?>;
    const storageKey = 'dms_ai_session_' + <?= (int)$aiCtx['user_id'] ?>;
    const aiReadModeOn  = <?= $aiReadOn ? 'true' : 'false' ?>;
    const aiWriteModeOn = <?= $aiWriteOn ? 'true' : 'false' ?>;
    const welcomeBody   = (aiReadModeOn && aiWriteModeOn)
        ? 'Main aap ke live DMS data par sawalon ke jawab de sakta hoon (Sales, Udhaar/Ledger, Booker Performance, Stock, Delivery) aur confirmation ke baad <strong>Safe Actions &amp; Draft Orders</strong> execute kar sakta hoon.'
        : (aiReadModeOn
            ? 'Main aap ke live DMS data par sawalon ke jawab de sakta hoon (Sales, Udhaar/Ledger, Booker Performance, Stock, Delivery aur Audit Diagnostics) — <strong>Read-Only Mode</strong>.'
            : 'Main confirmation preview card ke zariye aap ke <strong>Safe Actions &amp; Draft Orders</strong> (Orders, Expenses, Receipts, Bills, Payments, Stock) tayyar kar sakta hoon — <strong>Safe Actions Mode</strong>.');
    const welcomeHtml = 'Assalam-o-Alaikum <strong>' + <?= json_encode($aiCtx['full_name']) ?> + '</strong>! ' + welcomeBody + ' Mic dabayein ya type karein.';
    let autoSpeak = <?= $aiCfg['voice_reply'] ? 'true' : 'false' ?>;
    let activeSessionId = Number(localStorage.getItem(storageKey) || 0) || 0;
    let sessionRestored = false;
    let chatHistory = [];
    let busy = false;
    let recognition = null;
    let isListening = false;

    const fab = document.getElementById('dmsAiFab');
    const drawer = document.getElementById('dmsAiDrawer');
    const closeBtn = document.getElementById('dmsAiCloseBtn');
    const historyBtn = document.getElementById('dmsAiHistoryBtn');
    const newChatBtn = document.getElementById('dmsAiNewChatBtn');
    const historyNewBtn = document.getElementById('dmsAiHistoryNewBtn');
    const historyPane = document.getElementById('dmsAiHistoryPane');
    const historyList = document.getElementById('dmsAiHistoryList');
    const voiceToggle = document.getElementById('dmsAiVoiceToggle');
    const langSelect = document.getElementById('dmsAiLang');
    const promptsBox = document.getElementById('dmsAiPrompts');
    const msgsBox = document.getElementById('dmsAiMessages');
    const form = document.getElementById('dmsAiForm');
    const input = document.getElementById('dmsAiInput');
    const sendBtn = document.getElementById('dmsAiSendBtn');
    const micBtn = document.getElementById('dmsAiMicBtn');

    if (!fab || !drawer) return;

    function esc(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function escapeRegex(s) {
        return String(s).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    }

    function decodeBasicEntities(s) {
        return String(s)
            .replace(/&amp;/g, '&')
            .replace(/&lt;/g, '<')
            .replace(/&gt;/g, '>')
            .replace(/&quot;/g, '"')
            .replace(/&#39;/g, "'");
    }

    function linkifyAiHtml(html, inlineLinks) {
        const lookup = new Map();
        const escapedMatches = [];

        if (Array.isArray(inlineLinks)) {
            inlineLinks.forEach(item => {
                if (!item || !item.match || !item.url) return;
                const escMatch = esc(String(item.match).trim());
                if (!escMatch) return;
                const key = escMatch.toLowerCase();
                if (!lookup.has(key)) {
                    lookup.set(key, { url: item.url, title: item.title || ('Open ' + item.match + ' in new tab') });
                    escapedMatches.push(escapeRegex(escMatch));
                }
            });
        }

        // Longest matches first so full report/shop names win over shorter substrings
        escapedMatches.sort((a, b) => b.length - a.length);
        const docFallbackPattern = canOpenInlineDocs ? '(?:INV|ORD|LOAD|RUN|SET|PUR|GRN|PRTN|RET|PAY|EXP|JV|ADJ)-[A-Z0-9-]{2,}' : '';
        if (escapedMatches.length === 0 && !docFallbackPattern) {
            return html;
        }
        const combinedCore = escapedMatches.length > 0
            ? (docFallbackPattern ? (escapedMatches.join('|') + '|' + docFallbackPattern) : escapedMatches.join('|'))
            : docFallbackPattern;

        let matchRegex = null;
        try {
            matchRegex = new RegExp('(?<![A-Za-z0-9_-])(' + combinedCore + ')(?![A-Za-z0-9_-])', 'gi');
        } catch (e) {
            matchRegex = new RegExp('\\b(' + docFallbackPattern + ')\\b', 'gi');
        }

        const parts = String(html).split(/(<[^>]+>)/g);
        let anchorDepth = 0;

        for (let i = 0; i < parts.length; i++) {
            const part = parts[i];
            if (!part) continue;
            if (part.charAt(0) === '<') {
                if (/^<a[\s>]/i.test(part)) anchorDepth++;
                else if (/^<\/a>/i.test(part)) anchorDepth = Math.max(0, anchorDepth - 1);
                continue;
            }
            if (anchorDepth > 0) continue;

            parts[i] = part.replace(matchRegex, (full) => {
                const entry = lookup.get(full.toLowerCase());
                let href = '';
                let title = '';
                if (entry && entry.url) {
                    href = entry.url;
                    title = entry.title;
                } else {
                    const rawDoc = decodeBasicEntities(full).trim();
                    href = endpoint + '?action=open_doc&doc=' + encodeURIComponent(rawDoc);
                    title = 'Open ' + rawDoc + ' in new tab';
                }
                return '<a href="' + esc(href) + '" target="_blank" rel="noopener noreferrer" class="dms-ai-inline-link" title="' + esc(title) + '">' + full + '<i class="bi bi-box-arrow-up-right"></i></a>';
            });
        }
        return parts.join('');
    }

    function formatAiText(raw, inlineLinks) {
        let html = esc(raw);
        html = html.replace(/(?:^|\n)#{1,4}\s+([^\n]+)/g, '<div class="dms-ai-md-heading">$1</div>');
        html = html.replace(/\*\*([^*\n]+)\*\*/g, '<strong>$1</strong>');
        html = html.replace(/`([^`\n]+)`/g, '<code class="px-1 bg-light rounded">$1</code>');
        html = html.replace(/(?:^|\n)[-*]\s+([^\n]+)/g, '<br>&bull; $1');
        html = html.replace(/\n/g, '<br>');
        html = html.replace(/<\/div><br>/g, '</div>');
        html = linkifyAiHtml(html, inlineLinks);
        return html;
    }

    let speechGen = 0;
    let activeSpeakBtn = null;

    const ROMAN_URDU_TTS_MAP = {
        aaj: 'aahj', aajkal: 'aahj kul', aap: 'aahp', aapka: 'aahp kaa', aapki: 'aahp kee', aapke: 'aahp kay', aapne: 'aahp nay',
        ab: 'ub', abi: 'abhee', abhi: 'abhee', aik: 'aik', aur: 'awr', or: 'awr',
        b: 'bhee', bhi: 'bhee', baqi: 'baakee', batao: 'bataao', btao: 'bataao', bht: 'bohut', bohat: 'bohut', boht: 'bohut',
        chahiye: 'chaahiye', dikhao: 'dikhaao',
        galti: 'ghalti', glti: 'ghalti', galtiyan: 'ghaltiyaan', gltiyan: 'ghaltiyaan', ghalt: 'ghalat', glt: 'ghalat',
        h: 'hey', ha: 'hey', hai: 'hey', hain: 'hen', hein: 'hen', ho: 'ho', hoga: 'ho gaa', hogi: 'ho gee', hon: 'hon',
        hua: 'huwa', hui: 'huwee', hue: 'huway',
        is: 'iss', iss: 'iss', jaise: 'jaisay', jaisy: 'jaisay',
        ka: 'kaa', ke: 'kay', ki: 'kee', ko: 'ko', koi: 'koee', kr: 'kar', kro: 'karo', kar: 'kar', karo: 'karo',
        karein: 'karay', kren: 'karay', kry: 'karay', khata: 'khaata', kharcha: 'kharchaa', kaisa: 'kaisaa', kaise: 'kaisay',
        kya: 'kia', kyun: 'kyoon', ku: 'kyoon', kitna: 'kitnaa', kitni: 'kitnee', kitne: 'kitnay', kitny: 'kitnay',
        kuch: 'kuch', kis: 'kiss', kisi: 'kisee',
        lekin: 'laykin', ma: 'may', mein: 'may', main: 'may', mazeed: 'mazeed', mjhy: 'mujay', mujhe: 'mujay',
        mahina: 'maheena', mahine: 'maheenay', mahinay: 'maheenay', mahiny: 'maheenay', mahiney: 'maheenay',
        mutaliqa: 'mutalika', mutabiq: 'mutaabik',
        nh: 'naheen', nhi: 'naheen', nahi: 'naheen', na: 'naa', ne: 'nay', ny: 'nay',
        par: 'par', pe: 'pay', phir: 'phir', pooch: 'pooch',
        raha: 'rahaa', rha: 'rahaa', rahi: 'rahee', rhi: 'rahee', rahe: 'rahay', rhe: 'rahay',
        sab: 'sub', sb: 'sub', saaray: 'saaray', sari: 'saaree', se: 'say', sy: 'say', sirf: 'sirf',
        taake: 'taakay', thk: 'theek', theek: 'theek', toh: 'to',
        udhaar: 'udhaar', unka: 'un kaa', unki: 'un kee', unke: 'un kay', uska: 'us kaa', uski: 'us kee',
        wapis: 'waapis', wapsi: 'waapsee', waghera: 'waghaira', woh: 'woh', wo: 'woh',
        yeh: 'yey', yh: 'yey', yahan: 'yahaan', zyada: 'ziyaada'
    };

    function pickBestVoice(hasUrduChars) {
        const voices = window.speechSynthesis.getVoices ? window.speechSynthesis.getVoices() : [];
        if (!voices || voices.length === 0) return null;

        const preferredLang = langSelect ? langSelect.value : 'en-PK';
        const prefs = (hasUrduChars || preferredLang === 'ur-PK')
            ? ['ur-PK', 'ur-IN', 'ur', 'hi-IN']
            : ['en-IN', 'en-PK', 'en-GB', 'en-US'];

        let best = null;
        let bestScore = -1;
        voices.forEach(v => {
            const lang = (v.lang || '').replace('_', '-');
            let score = 0;
            const idx = prefs.findIndex(p => lang.toLowerCase().startsWith(p.toLowerCase()));
            if (idx !== -1) score += (100 - idx * 20);
            else if (lang.toLowerCase().startsWith('en')) score += 10;
            if (/natural|google|online/i.test(v.name || '')) score += 15;
            if (/heera|neerja|prabhat|ravi|asi/i.test(v.name || '')) score += 12;
            if (score > bestScore) {
                bestScore = score;
                best = v;
            }
        });
        return bestScore > 0 ? best : null;
    }

    if ('speechSynthesis' in window && typeof window.speechSynthesis.getVoices === 'function') {
        window.speechSynthesis.getVoices();
        window.speechSynthesis.onvoiceschanged = () => window.speechSynthesis.getVoices();
    }

    function prepareTextForSpeech(raw) {
        let s = String(raw || '');
        const hasUrduChars = /[\u0600-\u06FF]/.test(s);

        // Strip markdown syntax & dividers
        s = s.replace(/[*`#_~>]/g, ' ')
             .replace(/-{3,}/g, ' ')
             .replace(/\|/g, ', ')
             .replace(/&bull;/g, ', ');

        // Expand DMS document numbers so TTS reads them naturally instead of spelling letters
        s = s.replace(/\b(ORD|INV|RET|LOAD|SET|REC|JV)-(\d{4})-0*(\d+)\b/gi, (_, pfx, yr, num) => {
            const names = { ord: 'Order', inv: 'Invoice', ret: 'Return', load: 'Load', set: 'Settlement', rec: 'Recovery', jv: 'Voucher' };
            return (names[pfx.toLowerCase()] || pfx) + ' ' + num;
        });
        s = s.replace(/\b(BKR|CUST|PTR)-0*([A-Z0-9]+)\b/gi, (_, pfx, code) => {
            const names = { bkr: 'Booker', cust: 'Customer', ptr: 'Partner' };
            return (names[pfx.toLowerCase()] || pfx) + ' ' + code;
        });

        // Normalize Rs. currency & strip thousand commas
        s = s.replace(/\bRs\.?\s*([0-9,]+(?:\.[0-9]+)?)/gi, (_, amt) => {
            const cleanAmt = amt.replace(/,/g, '').replace(/\.00$/, '');
            return cleanAmt + ' rupees';
        });
        s = s.replace(/(\d),(?=\d{3}\b)/g, '$1');

        // Expand common DMS short units
        s = s.replace(/\bCtns?\b/gi, 'cartons')
             .replace(/\bPcks?\b/gi, 'packs')
             .replace(/\bPcs\b/gi, 'pieces')
             .replace(/\bGL\b/g, 'General Ledger')
             .replace(/\bJV\b/g, 'Journal Voucher');

        // Prevent ALL-CAPS names (e.g., UJAB NACHO CHIPS) from being spelled letter by letter
        s = s.replace(/\b([A-Z]{3,})\b/g, (w) => w.charAt(0) + w.slice(1).toLowerCase());

        if (!hasUrduChars) {
            s = s.replace(/\b[A-Za-z]+\b/g, (word) => {
                const low = word.toLowerCase();
                return Object.prototype.hasOwnProperty.call(ROMAN_URDU_TTS_MAP, low) ? ROMAN_URDU_TTS_MAP[low] : word;
            });
        }

        return s.replace(/\s+/g, ' ').trim();
    }

    function stopSpeech() {
        speechGen++;
        if ('speechSynthesis' in window) {
            try { window.speechSynthesis.cancel(); } catch (e) {}
        }
        if (activeSpeakBtn) {
            activeSpeakBtn.innerHTML = '<i class="bi bi-volume-up me-1"></i>Listen';
            activeSpeakBtn = null;
        }
    }

    function speakText(text, btnEl) {
        if (!('speechSynthesis' in window) || !text) return;
        try {
            if (btnEl && activeSpeakBtn === btnEl) {
                stopSpeech();
                return;
            }
            stopSpeech();
            const gen = speechGen;
            const prepared = prepareTextForSpeech(text);
            if (!prepared) return;

            const hasUrduChars = /[\u0600-\u06FF]/.test(prepared);
            const voice = pickBestVoice(hasUrduChars);
            const fallbackLang = hasUrduChars ? 'ur-PK' : (voice && voice.lang ? voice.lang : (langSelect ? langSelect.value : 'en-IN'));

            // Chunk into <= 170-char sentences so browser TTS never cuts off mid-response
            const rawChunks = prepared.split(/(?<=[.!?\n])\s+/);
            const chunks = [];
            let buf = '';
            rawChunks.forEach(part => {
                const p = part.trim();
                if (!p) return;
                if ((buf + ' ' + p).length > 170) {
                    if (buf) chunks.push(buf);
                    buf = p;
                } else {
                    buf = buf ? (buf + ' ' + p) : p;
                }
            });
            if (buf) chunks.push(buf);

            if (btnEl) {
                activeSpeakBtn = btnEl;
                btnEl.innerHTML = '<i class="bi bi-stop-circle me-1"></i>Stop';
            }

            let idx = 0;
            function speakNext() {
                if (gen !== speechGen || idx >= chunks.length) {
                    if (gen === speechGen && activeSpeakBtn) {
                        activeSpeakBtn.innerHTML = '<i class="bi bi-volume-up me-1"></i>Listen';
                        activeSpeakBtn = null;
                    }
                    return;
                }
                const utter = new SpeechSynthesisUtterance(chunks[idx++]);
                if (voice) utter.voice = voice;
                utter.lang = fallbackLang;
                utter.rate = 0.98;
                utter.onend = speakNext;
                utter.onerror = speakNext;
                window.speechSynthesis.speak(utter);
            }
            speakNext();
        } catch (e) { /* Ignore speech errors on unsupported devices */ }
    }

    function scrollToBottom() {
        msgsBox.scrollTop = msgsBox.scrollHeight;
    }

    function renderWelcome() {
        msgsBox.innerHTML = `<div class="dms-ai-msg model">${welcomeHtml}</div>`;
    }

    renderWelcome();

    function appendMessage(role, text, toolsUsed, links, inlineLinks) {
        const div = document.createElement('div');
        div.className = 'dms-ai-msg ' + (role === 'user' ? 'user' : 'model');

        if (role === 'user') {
            div.textContent = text;
        } else {
            const body = document.createElement('div');
            body.innerHTML = formatAiText(text, inlineLinks);
            div.appendChild(body);

            if (Array.isArray(links) && links.length > 0) {
                const linksWrap = document.createElement('div');
                linksWrap.className = 'dms-ai-links';
                links.forEach(lnk => {
                    if (lnk.app_tab && isMobileApp && typeof window.switchTab === 'function') {
                        const btn = document.createElement('button');
                        btn.type = 'button';
                        btn.className = 'dms-ai-link-btn';
                        btn.innerHTML = `<i class="bi ${esc(lnk.icon || 'bi-arrow-right-circle')}"></i><span>${esc(lnk.label)}</span>`;
                        btn.addEventListener('click', () => {
                            window.switchTab(lnk.app_tab);
                            drawer.classList.remove('open');
                        });
                        linksWrap.appendChild(btn);
                    } else if (lnk.url) {
                        const a = document.createElement('a');
                        a.className = 'dms-ai-link-btn';
                        a.href = lnk.url;
                        a.target = '_blank';
                        a.rel = 'noopener noreferrer';
                        a.innerHTML = `<i class="bi ${esc(lnk.icon || 'bi-box-arrow-up-right')}"></i><span>${esc(lnk.label)}</span>`;
                        linksWrap.appendChild(a);
                    }
                });
                if (linksWrap.children.length > 0) {
                    div.appendChild(linksWrap);
                }
            }

            const footer = document.createElement('div');
            footer.className = 'dms-ai-msg-tools';

            const left = document.createElement('span');
            if (Array.isArray(toolsUsed) && toolsUsed.length > 0) {
                left.textContent = 'Data: ' + toolsUsed.join(', ');
            } else {
                left.textContent = 'DMS Personalized AI';
            }
            footer.appendChild(left);

            if ('speechSynthesis' in window) {
                const spk = document.createElement('button');
                spk.type = 'button';
                spk.className = 'dms-ai-speak-btn';
                spk.innerHTML = '<i class="bi bi-volume-up me-1"></i>Listen';
                spk.addEventListener('click', () => speakText(text, spk));
                footer.appendChild(spk);
            }
            div.appendChild(footer);
        }

        msgsBox.appendChild(div);
        scrollToBottom();
        return div;
    }

    function appendDraftCard(draft) {
        if (!draft || !draft.draft_token) return;
        const card = document.createElement('div');
        card.className = 'dms-ai-draft-card';

        let rowsHtml = '';
        (draft.items || []).forEach(it => {
            const qtyParts = [];
            if (Number(it.carton_qty) > 0) qtyParts.push(it.carton_qty + ' Ctn');
            if (Number(it.pack_qty) > 0) qtyParts.push(it.pack_qty + ' Pck');
            if (Number(it.pcs_qty) > 0) qtyParts.push(it.pcs_qty + ' Pcs');
            rowsHtml += `<tr>
                <td>${esc(it.product_name)}</td>
                <td class="text-nowrap">${esc(qtyParts.join(' + '))}</td>
                <td class="text-end">${Number(it.rate || 0).toLocaleString()}</td>
                <td class="text-end fw-semibold">${Number(it.line_total || 0).toLocaleString()}</td>
            </tr>`;
        });

        let warnHtml = '';
        if (Array.isArray(draft.warnings) && draft.warnings.length > 0) {
            warnHtml = `<div class="alert alert-warning py-1 px-2 mb-2" style="font-size:0.72rem;">
                <i class="bi bi-exclamation-triangle me-1"></i>${draft.warnings.map(esc).join('<br>')}
            </div>`;
        }

        card.innerHTML = `
            <div class="d-flex justify-content-between align-items-start mb-1">
                <div>
                    <span class="badge bg-primary-subtle text-primary-emphasis mb-1">DRAFT ORDER PREVIEW</span>
                    <div class="fw-bold text-dark">${esc(draft.shop_name)}</div>
                    <div class="text-muted" style="font-size:0.72rem;">${esc(draft.customer_code || '')} ${draft.area_name ? '&bull; ' + esc(draft.area_name) : ''} &bull; Mode: ${esc((draft.pricing_mode || 'wholesale').toUpperCase())}</div>
                </div>
                <div class="text-end">
                    <div class="text-muted" style="font-size:0.7rem;">Net Total</div>
                    <div class="fw-bold text-primary">Rs. ${Number(draft.net_amount || 0).toLocaleString(undefined, {minimumFractionDigits:2, maximumFractionDigits:2})}</div>
                </div>
            </div>
            ${warnHtml}
            <table class="dms-ai-draft-table">
                <thead><tr class="text-muted"><th>Product</th><th>Qty</th><th class="text-end">Rate</th><th class="text-end">Total</th></tr></thead>
                <tbody>${rowsHtml}</tbody>
            </table>
            ${draft.is_expired
                ? '<div class="text-muted small fst-italic"><i class="bi bi-clock-history me-1"></i>Saved preview expired — ask the assistant to prepare again if needed.</div>'
                : `<div class="d-flex gap-2 mt-2" data-draft-actions>
                    <button type="button" class="btn btn-sm btn-success flex-fill fw-semibold" data-confirm-draft>
                        <i class="bi bi-check-circle me-1"></i>Confirm & Save Draft
                    </button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-cancel-draft>Cancel</button>
                </div>`
            }
        `;

        if (draft.is_expired) {
            msgsBox.appendChild(card);
            scrollToBottom();
            return;
        }

        const btnConfirm = card.querySelector('[data-confirm-draft]');
        const btnCancel  = card.querySelector('[data-cancel-draft]');
        const actionsBox = card.querySelector('[data-draft-actions]');

        async function runConfirm(silentSpeak) {
            if (card.dataset.resolved === '1') return true;
            btnConfirm.disabled = true;
            btnCancel.disabled = true;
            btnConfirm.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving...';
            try {
                const res = await fetch(endpoint + '?action=confirm_draft_order', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    body: JSON.stringify({ draft_token: draft.draft_token })
                }).then(r => r.json());

                if (res.success && res.data) {
                    card.dataset.resolved = '1';
                    const viewBtn = !isMobileApp && res.data.view_url
                        ? `<a href="${esc(res.data.view_url)}" class="btn btn-xs btn-outline-success ms-2 py-0 px-2" style="font-size:0.72rem;">Open Order</a>`
                        : '';
                    actionsBox.innerHTML = `<div class="alert alert-success py-1 px-2 mb-0 w-100 d-flex align-items-center justify-content-between" style="font-size:0.76rem;">
                        <span><i class="bi bi-check-circle-fill me-1"></i>Saved Draft <strong>#${esc(res.data.order_number)}</strong></span>
                        ${viewBtn}
                    </div>`;
                    if (!silentSpeak && autoSpeak) speakText('Draft order ' + res.data.order_number + ' save ho gaya hai.');
                    card.dispatchEvent(new CustomEvent('dmsAiCardResolved', { bubbles: true }));
                    return true;
                } else {
                    btnConfirm.disabled = false;
                    btnCancel.disabled = false;
                    btnConfirm.innerHTML = '<i class="bi bi-check-circle me-1"></i>Confirm & Save Draft';
                    appendMessage('model', 'Error saving draft: ' + (res.message || 'Unknown error'), []);
                    return false;
                }
            } catch (err) {
                btnConfirm.disabled = false;
                btnCancel.disabled = false;
                btnConfirm.innerHTML = '<i class="bi bi-check-circle me-1"></i>Confirm & Save Draft';
                appendMessage('model', 'Network error saving draft: ' + err.message, []);
                return false;
            }
        }

        async function runCancel() {
            if (card.dataset.resolved === '1') return;
            card.dataset.resolved = '1';
            actionsBox.innerHTML = '<div class="text-muted small fst-italic"><i class="bi bi-x-circle me-1"></i>Draft order cancelled. Nothing was saved.</div>';
            card.dispatchEvent(new CustomEvent('dmsAiCardResolved', { bubbles: true }));
            try {
                await fetch(endpoint + '?action=discard_draft_order', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    body: JSON.stringify({ draft_token: draft.draft_token })
                });
            } catch (e) {}
        }

        btnConfirm.addEventListener('click', () => runConfirm(false));
        btnCancel.addEventListener('click', runCancel);
        card._aiTriggerConfirm = () => runConfirm(true);
        card._aiTriggerCancel  = runCancel;

        msgsBox.appendChild(card);
        scrollToBottom();
        return card;
    }

    function appendActionCard(act) {
        if (!act || !act.action_token) return null;
        const card = document.createElement('div');
        card.className = 'dms-ai-draft-card';
        const colorMap = {
            success: 'bg-success-subtle text-success-emphasis',
            danger:  'bg-danger-subtle text-danger-emphasis',
            warning: 'bg-warning-subtle text-warning-emphasis',
            info:    'bg-info-subtle text-info-emphasis',
            primary: 'bg-primary-subtle text-primary-emphasis'
        };
        const badgeCls = colorMap[act.badge_color] || colorMap.primary;

        let rowsHtml = '';
        (act.rows || []).forEach(r => {
            rowsHtml += `<tr>
                <td class="text-muted">${esc(r.label)}</td>
                <td class="text-end fw-semibold text-dark">${esc(r.value)}</td>
            </tr>`;
        });

        let warnHtml = '';
        if (Array.isArray(act.warnings) && act.warnings.length > 0) {
            warnHtml = `<div class="alert alert-warning py-1 px-2 mb-2" style="font-size:0.72rem;">
                <i class="bi bi-exclamation-triangle me-1"></i>${act.warnings.map(esc).join('<br>')}
            </div>`;
        }

        card.innerHTML = `
            <div class="mb-1">
                <span class="badge ${badgeCls} mb-1">${esc(act.badge || 'ACTION PREVIEW')}</span>
                <div class="fw-bold text-dark">${esc(act.title || '')}</div>
                ${act.subtitle ? `<div class="text-muted" style="font-size:0.72rem;">${esc(act.subtitle)}</div>` : ''}
            </div>
            ${warnHtml}
            <table class="dms-ai-draft-table"><tbody>${rowsHtml}</tbody></table>
            ${act.is_expired
                ? '<div class="text-muted small fst-italic"><i class="bi bi-clock-history me-1"></i>Action preview expired or already completed.</div>'
                : `<div class="d-flex gap-2 mt-2" data-action-btns>
                    <button type="button" class="btn btn-sm btn-success flex-fill fw-semibold" data-confirm-action>
                        <i class="bi bi-check-circle me-1"></i>${esc(act.confirm_label || 'Confirm & Execute')}
                    </button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-cancel-action>Cancel</button>
                </div>`
            }
        `;

        if (act.is_expired) {
            msgsBox.appendChild(card);
            scrollToBottom();
            return;
        }

        const btnConfirm = card.querySelector('[data-confirm-action]');
        const btnCancel  = card.querySelector('[data-cancel-action]');
        const btnsBox    = card.querySelector('[data-action-btns]');
        const origLabel  = act.confirm_label || 'Confirm & Execute';

        async function runConfirm(silentSpeak) {
            if (card.dataset.resolved === '1') return true;
            btnConfirm.disabled = true;
            btnCancel.disabled = true;
            btnConfirm.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Processing...';
            try {
                const res = await fetch(endpoint + '?action=confirm_action', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    body: JSON.stringify({ action_token: act.action_token })
                }).then(r => r.json());

                if (res.success && res.data) {
                    card.dataset.resolved = '1';
                    const viewBtn = !isMobileApp && res.data.view_url
                        ? `<a href="${esc(res.data.view_url)}" class="btn btn-xs btn-outline-success ms-2 py-0 px-2" style="font-size:0.72rem;">Open</a>`
                        : '';
                    btnsBox.innerHTML = `<div class="alert alert-success py-1 px-2 mb-0 w-100 d-flex align-items-center justify-content-between" style="font-size:0.76rem;">
                        <span><i class="bi bi-check-circle-fill me-1"></i>${esc(res.data.summary || res.message)}</span>
                        ${viewBtn}
                    </div>`;
                    if (!silentSpeak && autoSpeak) speakText(res.data.summary || res.message);
                    card.dispatchEvent(new CustomEvent('dmsAiCardResolved', { bubbles: true }));
                    return true;
                } else {
                    btnConfirm.disabled = false;
                    btnCancel.disabled = false;
                    btnConfirm.innerHTML = `<i class="bi bi-check-circle me-1"></i>${esc(origLabel)}`;
                    appendMessage('model', 'Error: ' + (res.message || 'Action failed'), [], []);
                    return false;
                }
            } catch (err) {
                btnConfirm.disabled = false;
                btnCancel.disabled = false;
                btnConfirm.innerHTML = `<i class="bi bi-check-circle me-1"></i>${esc(origLabel)}`;
                appendMessage('model', 'Network error: ' + err.message, [], []);
                return false;
            }
        }

        async function runCancel() {
            if (card.dataset.resolved === '1') return;
            card.dataset.resolved = '1';
            btnsBox.innerHTML = '<div class="text-muted small fst-italic"><i class="bi bi-x-circle me-1"></i>Cancelled. Nothing was saved.</div>';
            card.dispatchEvent(new CustomEvent('dmsAiCardResolved', { bubbles: true }));
            try {
                await fetch(endpoint + '?action=discard_action', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    body: JSON.stringify({ action_token: act.action_token })
                });
            } catch (e) {}
        }

        btnConfirm.addEventListener('click', () => runConfirm(false));
        btnCancel.addEventListener('click', runCancel);
        card._aiTriggerConfirm = () => runConfirm(true);
        card._aiTriggerCancel  = runCancel;

        msgsBox.appendChild(card);
        scrollToBottom();
        return card;
    }

    function renderTurnPendingCards(payload) {
        if (!payload) return;
        const drafts = (Array.isArray(payload.pending_drafts) && payload.pending_drafts.length > 0)
            ? payload.pending_drafts
            : (payload.pending_draft ? [payload.pending_draft] : []);
        const actions = (Array.isArray(payload.pending_actions) && payload.pending_actions.length > 0)
            ? payload.pending_actions
            : (payload.pending_action ? [payload.pending_action] : []);

        const liveCards = [];
        drafts.forEach(d => {
            const el = appendDraftCard(d);
            if (el && !d.is_expired) liveCards.push(el);
        });
        actions.forEach(a => {
            const el = appendActionCard(a);
            if (el && !a.is_expired) liveCards.push(el);
        });

        if (liveCards.length >= 2) {
            const bar = document.createElement('div');
            bar.className = 'dms-ai-draft-card bg-light border-primary-subtle d-flex align-items-center justify-content-between gap-2 py-2';
            bar.innerHTML = `
                <span class="small fw-semibold text-primary-emphasis"><i class="bi bi-layers me-1"></i><span data-pending-count>${liveCards.length}</span> actions ready</span>
                <div class="d-flex gap-1">
                    <button type="button" class="btn btn-xs btn-success fw-semibold py-1 px-2" data-confirm-all>
                        <i class="bi bi-check2-all me-1"></i>Confirm All
                    </button>
                    <button type="button" class="btn btn-xs btn-outline-secondary py-1 px-2" data-cancel-all>Cancel All</button>
                </div>
            `;
            const countEl = bar.querySelector('[data-pending-count]');
            const btnAll  = bar.querySelector('[data-confirm-all]');
            const btnCanAll = bar.querySelector('[data-cancel-all]');

            const refreshBar = () => {
                const rem = liveCards.filter(c => c.dataset.resolved !== '1').length;
                if (rem <= 1) {
                    bar.remove();
                } else if (countEl) {
                    countEl.textContent = String(rem);
                }
            };
            liveCards.forEach(c => c.addEventListener('dmsAiCardResolved', refreshBar));

            btnAll.addEventListener('click', async () => {
                btnAll.disabled = true;
                btnCanAll.disabled = true;
                btnAll.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Running...';
                let ok = 0;
                for (const c of liveCards) {
                    if (c.dataset.resolved !== '1' && typeof c._aiTriggerConfirm === 'function') {
                        const resOk = await c._aiTriggerConfirm();
                        if (resOk) ok++;
                    }
                }
                if (ok > 0 && autoSpeak) speakText(ok + ' actions confirm ho gaye hain.');
                bar.remove();
            });

            btnCanAll.addEventListener('click', async () => {
                for (const c of liveCards) {
                    if (c.dataset.resolved !== '1' && typeof c._aiTriggerCancel === 'function') {
                        await c._aiTriggerCancel();
                    }
                }
                bar.remove();
            });

            msgsBox.appendChild(bar);
            scrollToBottom();
        }
    }

    async function sendPrompt(text) {
        const msg = String(text || '').trim();
        if (!msg || busy) return;

        historyPane.classList.remove('open');
        historyBtn.classList.remove('active');
        busy = true;
        sendBtn.disabled = true;
        input.value = '';
        appendMessage('user', msg);

        const typingEl = document.createElement('div');
        typingEl.className = 'dms-ai-msg model text-muted';
        typingEl.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Checking live DMS data...';
        msgsBox.appendChild(typingEl);
        scrollToBottom();

        try {
            const res = await fetch(endpoint + '?action=chat', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ message: msg, history: chatHistory, session_id: activeSessionId })
            }).then(r => r.json());

            typingEl.remove();

            if (res.success && res.data) {
                if (res.data.session_id) {
                    activeSessionId = Number(res.data.session_id);
                    localStorage.setItem(storageKey, String(activeSessionId));
                    sessionRestored = true;
                }
                const reply = res.data.reply || 'Done.';
                appendMessage('model', reply, res.data.tools_used || [], res.data.links || [], res.data.inline_links || []);
                renderTurnPendingCards(res.data);
                chatHistory.push({ role: 'user', text: msg });
                chatHistory.push({ role: 'model', text: reply });
                if (chatHistory.length > 16) chatHistory = chatHistory.slice(-16);
                if (autoSpeak) speakText(reply);
            } else {
                appendMessage('model', res.message || 'Unable to process request right now.', [], []);
            }
        } catch (err) {
            typingEl.remove();
            appendMessage('model', 'Connection error: ' + err.message, [], []);
        } finally {
            busy = false;
            sendBtn.disabled = false;
            input.focus();
        }
    }

    function startNewChat() {
        stopSpeech();
        stopActiveVoiceCapture(true);
        activeSessionId = 0;
        sessionRestored = true;
        chatHistory = [];
        localStorage.removeItem(storageKey);
        historyPane.classList.remove('open');
        historyBtn.classList.remove('active');
        renderWelcome();
        setTimeout(() => input && input.focus(), 40);
    }

    async function loadSession(sessionId, silentIfMissing) {
        if (!sessionId) return;
        try {
            const res = await fetch(endpoint + '?action=history_load&session_id=' + encodeURIComponent(sessionId), {
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            }).then(r => r.json());

            if (!res.success || !res.data || !res.data.session) {
                if (silentIfMissing) {
                    localStorage.removeItem(storageKey);
                    activeSessionId = 0;
                }
                return;
            }
            const sess = res.data.session;
            activeSessionId = Number(sess.id);
            localStorage.setItem(storageKey, String(activeSessionId));
            sessionRestored = true;
            chatHistory = [];
            msgsBox.innerHTML = '';

            (sess.messages || []).forEach(m => {
                appendMessage(m.role, m.text, m.tools_used || [], m.links || [], m.inline_links || []);
                renderTurnPendingCards(m);
                chatHistory.push({ role: m.role, text: m.text });
            });
            if (chatHistory.length > 16) chatHistory = chatHistory.slice(-16);
            historyPane.classList.remove('open');
            historyBtn.classList.remove('active');
        } catch (e) {}
    }

    async function openHistoryList() {
        historyPane.classList.add('open');
        historyBtn.classList.add('active');
        historyList.innerHTML = '<div class="text-center text-muted small py-3"><span class="spinner-border spinner-border-sm me-1"></span>Loading history...</div>';
        try {
            const res = await fetch(endpoint + '?action=history_list', {
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            }).then(r => r.json());

            const sessions = (res.success && res.data && Array.isArray(res.data.sessions)) ? res.data.sessions : [];
            if (sessions.length === 0) {
                historyList.innerHTML = '<div class="text-center text-muted small py-4"><i class="bi bi-chat-square-dots fs-4 d-block mb-1"></i>No saved chats yet. Ask a question to start!</div>';
                return;
            }
            historyList.innerHTML = '';
            sessions.forEach(s => {
                const item = document.createElement('div');
                item.className = 'dms-ai-history-item' + (Number(s.id) === activeSessionId ? ' active' : '');
                item.innerHTML = `
                    <div class="text-truncate" style="min-width:0;flex:1;">
                        <div class="fw-semibold small text-dark text-truncate">${esc(s.title)}</div>
                        <div class="text-muted" style="font-size:0.7rem;">${esc(s.updated_at)} &bull; ${Number(s.message_count || 0)} msgs</div>
                    </div>
                    <button type="button" class="btn btn-sm btn-link text-danger p-1" data-del-session="${Number(s.id)}" title="Delete Chat">
                        <i class="bi bi-trash3"></i>
                    </button>
                `;
                item.addEventListener('click', (e) => {
                    const delBtn = e.target.closest('[data-del-session]');
                    if (delBtn) {
                        e.stopPropagation();
                        deleteSession(Number(delBtn.getAttribute('data-del-session')), item);
                        return;
                    }
                    loadSession(Number(s.id), false);
                });
                historyList.appendChild(item);
            });
        } catch (err) {
            historyList.innerHTML = `<div class="text-danger small p-2">Failed to load history: ${esc(err.message)}</div>`;
        }
    }

    async function deleteSession(sessionId, rowEl) {
        try {
            const res = await fetch(endpoint + '?action=history_delete', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ session_id: sessionId })
            }).then(r => r.json());
            if (res.success) {
                if (rowEl) rowEl.remove();
                if (activeSessionId === sessionId) {
                    activeSessionId = 0;
                    chatHistory = [];
                    localStorage.removeItem(storageKey);
                    renderWelcome();
                }
                if (historyList.children.length === 0) {
                    historyList.innerHTML = '<div class="text-center text-muted small py-4">No saved chats yet.</div>';
                }
            }
        } catch (e) {}
    }

    fab.addEventListener('click', () => {
        drawer.classList.toggle('open');
        if (drawer.classList.contains('open')) {
            if (!sessionRestored && activeSessionId > 0) {
                loadSession(activeSessionId, true);
            }
            setTimeout(() => input && input.focus(), 60);
        }
    });
    closeBtn.addEventListener('click', () => {
        drawer.classList.remove('open');
        stopSpeech();
        stopActiveVoiceCapture(true);
    });
    historyBtn.addEventListener('click', () => {
        if (historyPane.classList.contains('open')) {
            historyPane.classList.remove('open');
            historyBtn.classList.remove('active');
        } else {
            openHistoryList();
        }
    });
    newChatBtn.addEventListener('click', startNewChat);
    historyNewBtn.addEventListener('click', startNewChat);
    voiceToggle.addEventListener('click', () => {
        autoSpeak = !autoSpeak;
        voiceToggle.innerHTML = autoSpeak ? '<i class="bi bi-volume-up-fill"></i>' : '<i class="bi bi-volume-mute-fill"></i>';
        if (!autoSpeak) stopSpeech();
    });

    promptsBox.addEventListener('click', (e) => {
        const chip = e.target.closest('.dms-ai-chip');
        if (!chip) return;
        sendPrompt(chip.getAttribute('data-prompt') || chip.textContent);
    });

    form.addEventListener('submit', (e) => {
        e.preventDefault();
        sendPrompt(input.value);
    });

    // Browser Voice Input: Web Speech API + Automatic MediaRecorder Audio Fallback (Edge/Brave/Firefox/Mobile)
    const SpeechRec = window.SpeechRecognition || window.webkitSpeechRecognition;
    const SR_BLOCK_KEY = 'dms_ai_sr_blocked_v1';
    const DEFAULT_INPUT_PLACEHOLDER = 'Ask in English, Roman Urdu, or Urdu...';
    let recSessionSeq = 0;
    let manualRecStop = false;
    let speechRecBlocked = false;
    try { speechRecBlocked = sessionStorage.getItem(SR_BLOCK_KEY) === '1'; } catch (e) {}

    let mediaRecorder = null;
    let mediaStream = null;
    let mediaChunks = [];
    let isRecordingAudio = false;
    let isTranscribingAudio = false;
    let recordStopTimer = null;
    let cancelRecordingOnStop = false;

    function getSpeechRecLang() {
        const raw = langSelect ? langSelect.value : 'en-PK';
        if (raw === 'ur-PK') return 'ur-PK';
        return 'en-IN';
    }

    function supportsMediaRecorder() {
        return !!(navigator.mediaDevices && navigator.mediaDevices.getUserMedia && typeof MediaRecorder !== 'undefined');
    }

    function setMicUiState(mode, placeholderText) {
        if (mode === 'listening' || mode === 'recording') {
            micBtn.disabled = false;
            micBtn.classList.remove('processing');
            micBtn.classList.add('listening');
            micBtn.innerHTML = '<i class="bi bi-stop-circle-fill"></i>';
            micBtn.title = mode === 'recording' ? 'Recording... click mic to send' : 'Listening... click mic to stop';
            input.placeholder = placeholderText || (mode === 'recording' ? 'Recording voice... tap mic to send' : 'Listening... speak now');
        } else if (mode === 'processing') {
            micBtn.disabled = true;
            micBtn.classList.remove('listening');
            micBtn.classList.add('processing');
            micBtn.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';
            micBtn.title = 'Transcribing voice...';
            input.placeholder = placeholderText || 'Transcribing voice...';
        } else {
            micBtn.disabled = false;
            micBtn.classList.remove('listening', 'processing');
            micBtn.innerHTML = '<i class="bi bi-mic-fill"></i>';
            micBtn.title = 'Speak Question (Voice Input)';
            input.placeholder = DEFAULT_INPUT_PLACEHOLDER;
        }
    }

    function stopStreamTracks() {
        if (mediaStream) {
            try { mediaStream.getTracks().forEach(t => t.stop()); } catch (e) {}
            mediaStream = null;
        }
    }

    function stopActiveVoiceCapture(discard) {
        if (recordStopTimer) {
            clearTimeout(recordStopTimer);
            recordStopTimer = null;
        }
        if (isListening && recognition) {
            manualRecStop = true;
            const r = recognition;
            recognition = null;
            isListening = false;
            try { discard ? r.abort() : r.stop(); } catch (e) {}
        }
        if (isRecordingAudio && mediaRecorder) {
            cancelRecordingOnStop = !!discard;
            try {
                if (mediaRecorder.state !== 'inactive') {
                    mediaRecorder.stop();
                }
            } catch (e) {
                isRecordingAudio = false;
                stopStreamTracks();
            }
        }
        if (discard && !isTranscribingAudio) {
            setMicUiState('idle');
        }
    }

    async function startMediaRecorderFallback() {
        if (isRecordingAudio || isTranscribingAudio) return;
        if (!supportsMediaRecorder()) {
            setMicUiState('idle');
            const hint = window.isSecureContext
                ? 'Voice microphone is not supported in this browser. Please use Chrome or Edge, or type your question below.'
                : 'Voice microphone requires HTTPS or localhost. Please type your question below.';
            appendMessage('model', hint, []);
            return;
        }

        setMicUiState('recording', 'Starting microphone...');
        try {
            mediaStream = await navigator.mediaDevices.getUserMedia({ audio: true });
        } catch (err) {
            setMicUiState('idle');
            const name = String(err && err.name || '');
            if (name === 'NotAllowedError' || name === 'PermissionDeniedError' || name === 'SecurityError') {
                appendMessage('model', 'Microphone permission blocked. Please click the lock/site icon in your browser address bar and allow Microphone access.', []);
            } else if (name === 'NotFoundError' || name === 'DevicesNotFoundError') {
                appendMessage('model', 'No microphone device detected. Please connect or enable a microphone and try again.', []);
            } else {
                appendMessage('model', 'Unable to access microphone: ' + (err && err.message ? err.message : 'Unknown error'), []);
            }
            return;
        }

        const mimeCandidates = ['audio/webm;codecs=opus', 'audio/webm', 'audio/ogg;codecs=opus', 'audio/mp4', ''];
        let selectedMime = '';
        if (typeof MediaRecorder.isTypeSupported === 'function') {
            selectedMime = mimeCandidates.find(m => m === '' || MediaRecorder.isTypeSupported(m)) || '';
        }

        try {
            mediaRecorder = selectedMime
                ? new MediaRecorder(mediaStream, { mimeType: selectedMime })
                : new MediaRecorder(mediaStream);
        } catch (e) {
            stopStreamTracks();
            setMicUiState('idle');
            appendMessage('model', 'Could not initialize audio recorder in this browser. Please type your question below.', []);
            return;
        }

        mediaChunks = [];
        cancelRecordingOnStop = false;
        isRecordingAudio = true;
        setMicUiState('recording', 'Recording voice... tap mic to send');

        mediaRecorder.ondataavailable = (ev) => {
            if (ev.data && ev.data.size > 0) {
                mediaChunks.push(ev.data);
            }
        };

        mediaRecorder.onstop = async () => {
            if (recordStopTimer) {
                clearTimeout(recordStopTimer);
                recordStopTimer = null;
            }
            const actualMime = (mediaRecorder && mediaRecorder.mimeType) || selectedMime || 'audio/webm';
            const wasCancelled = cancelRecordingOnStop;
            const chunksCopy = mediaChunks.slice();
            mediaChunks = [];
            mediaRecorder = null;
            isRecordingAudio = false;
            stopStreamTracks();

            if (wasCancelled) {
                setMicUiState('idle');
                return;
            }

            const audioBlob = new Blob(chunksCopy, { type: actualMime });
            if (audioBlob.size < 900) {
                setMicUiState('idle');
                appendMessage('model', 'Recording too short. Tap the mic, speak your question, then tap the red Stop button to send.', []);
                return;
            }

            isTranscribingAudio = true;
            setMicUiState('processing', 'Transcribing voice...');
            try {
                const dataUrl = await new Promise((resolve, reject) => {
                    const reader = new FileReader();
                    reader.onloadend = () => resolve(String(reader.result || ''));
                    reader.onerror = () => reject(new Error('Failed to read recorded audio.'));
                    reader.readAsDataURL(audioBlob);
                });

                const res = await fetch(endpoint + '?action=transcribe_audio', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    body: JSON.stringify({
                        audio_base64: dataUrl,
                        mime_type: actualMime,
                        lang: langSelect ? langSelect.value : 'en-PK'
                    })
                }).then(r => r.json());

                isTranscribingAudio = false;
                setMicUiState('idle');

                if (res && res.success && res.data && res.data.transcript) {
                    sendPrompt(res.data.transcript);
                } else {
                    appendMessage('model', (res && res.message) ? res.message : 'Could not transcribe voice. Please speak clearly and try again.', []);
                }
            } catch (err) {
                isTranscribingAudio = false;
                setMicUiState('idle');
                appendMessage('model', 'Voice transcription error: ' + (err && err.message ? err.message : 'Connection failed'), []);
            }
        };

        try {
            mediaRecorder.start(250);
            recordStopTimer = setTimeout(() => {
                if (isRecordingAudio && mediaRecorder && mediaRecorder.state !== 'inactive') {
                    mediaRecorder.stop();
                }
            }, 45000);
        } catch (err) {
            isRecordingAudio = false;
            mediaRecorder = null;
            stopStreamTracks();
            setMicUiState('idle');
            appendMessage('model', 'Failed to start microphone recording: ' + (err && err.message ? err.message : 'Unknown error'), []);
        }
    }

    function startSpeechRecognition(overrideLang, retriedLang) {
        const seq = ++recSessionSeq;
        const rec = new SpeechRec();
        recognition = rec;
        manualRecStop = false;

        rec.lang = overrideLang || getSpeechRecLang();
        rec.continuous = false;
        rec.interimResults = true;
        rec.maxAlternatives = 1;

        let finalTranscript = '';
        let gotAnyResult = false;
        let handedOff = false;
        const startedAt = Date.now();

        isListening = true;
        setMicUiState('listening', 'Listening... speak now');

        rec.onstart = () => {
            if (seq !== recSessionSeq) return;
            isListening = true;
            setMicUiState('listening', 'Listening... speak now');
        };

        rec.onresult = (event) => {
            if (seq !== recSessionSeq) return;
            gotAnyResult = true;
            let interim = '';
            for (let i = event.resultIndex; i < event.results.length; i++) {
                const tr = event.results[i][0].transcript;
                if (event.results[i].isFinal) finalTranscript += tr + ' ';
                else interim += tr;
            }
            input.value = (finalTranscript + interim).trim();
        };

        rec.onerror = (event) => {
            if (seq !== recSessionSeq) return;
            const err = String(event && event.error || '');

            if (err === 'language-not-supported' && !retriedLang && rec.lang !== 'en-US') {
                handedOff = true;
                isListening = false;
                recognition = null;
                try { rec.abort(); } catch (e) {}
                startSpeechRecognition('en-US', true);
                return;
            }

            if ((err === 'network' || err === 'service-not-allowed' || err === 'language-not-supported') && !gotAnyResult) {
                handedOff = true;
                isListening = false;
                recognition = null;
                speechRecBlocked = true;
                try { sessionStorage.setItem(SR_BLOCK_KEY, '1'); } catch (e) {}
                try { rec.abort(); } catch (e) {}
                if (supportsMediaRecorder()) {
                    startMediaRecorderFallback();
                    return;
                }
                setMicUiState('idle');
                appendMessage('model', 'Browser speech service is unavailable (' + err + '). Please use Chrome or type your question below.', []);
                return;
            }

            isListening = false;
            recognition = null;
            setMicUiState('idle');

            if (err === 'not-allowed') {
                appendMessage('model', 'Microphone permission blocked. Please allow microphone access in your browser address bar.', []);
            } else if (err === 'audio-capture') {
                appendMessage('model', 'No microphone detected. Please connect or enable a microphone and try again.', []);
            } else if (err === 'no-speech') {
                appendMessage('model', 'No speech detected. Tap the mic and speak clearly.', []);
            } else if (err !== 'aborted') {
                appendMessage('model', 'Voice input stopped (' + err + '). Please try again or type your question.', []);
            }
        };

        rec.onend = () => {
            if (seq !== recSessionSeq || handedOff) return;
            const elapsed = Date.now() - startedAt;
            isListening = false;
            recognition = null;

            // Some browsers (e.g., Edge/Brave) close SpeechRecognition within <500ms without firing onerror
            if (elapsed < 500 && !gotAnyResult && !manualRecStop && supportsMediaRecorder()) {
                speechRecBlocked = true;
                try { sessionStorage.setItem(SR_BLOCK_KEY, '1'); } catch (e) {}
                startMediaRecorderFallback();
                return;
            }

            setMicUiState('idle');
            if (finalTranscript.trim()) {
                sendPrompt(finalTranscript.trim());
            }
        };

        try {
            rec.start();
        } catch (err) {
            if (seq !== recSessionSeq) return;
            isListening = false;
            recognition = null;
            if (supportsMediaRecorder()) {
                startMediaRecorderFallback();
            } else {
                setMicUiState('idle');
                appendMessage('model', 'Could not start voice recognition: ' + (err && err.message ? err.message : 'Unknown error'), []);
            }
        }
    }

    micBtn.addEventListener('click', () => {
        if (busy || isTranscribingAudio) return;

        if (isRecordingAudio && mediaRecorder) {
            stopActiveVoiceCapture(false);
            return;
        }
        if (isListening && recognition) {
            stopActiveVoiceCapture(false);
            return;
        }

        stopSpeech();

        if (!SpeechRec || speechRecBlocked) {
            startMediaRecorderFallback();
            return;
        }
        startSpeechRecognition();
    });
})();
</script>
