# Personalized AI Voice, Q&A & Safe Write Engine — Master Implementation Prompt

Use this Master Prompt to replicate the complete **Personalized AI Assistant architecture** in **any other software project** (ERP, POS, SaaS, Inventory, Clinic, Real Estate, CRM, Accounting, etc.) in minutes.

---

## How to Use This File

1. Copy the **Project Input Variables** block + the **Master Prompt** below.
2. Replace the `{{...}}` placeholders with your target software's exact details (AI name, stack, modules, read tools, write actions).
3. Paste it to your coding AI agent in that new software's workspace.
4. Implement **Phase by Phase** (`Read-Only Core -> Phase 1 Writes -> Phase 2 Writes -> ...`), verifying each phase before proceeding.

---

## Step 1: Fill In Your Target Software Details

```yaml
AI_BRAND_NAME: "{{e.g. ClinicAI / StoreMind AI / FinBot AI}}"      # Replaces "DMS Personalized AI" everywhere (FAB, header, settings, errors)
AI_FAB_LABEL: "{{e.g. Clinic AI / Smart AI}}"                      # Short label on floating bottom-right button
SOFTWARE_NAME: "{{e.g. MediCare HMS / SmartPOS / BuildERP}}"
COMPANY_OR_CLIENT: "{{Default Business Name}}"
TECH_STACK: "{{e.g. Core PHP 8 + MySQL / Laravel / Node.js + Express / Next.js + Prisma}}"
UI_FRAMEWORK: "{{e.g. Bootstrap 5 + Bootstrap Icons / Tailwind CSS}}"
CURRENCY_LABEL: "{{e.g. Rs. / $ / AED / SAR}}"
PRIMARY_LANGUAGES: "{{e.g. English, Roman Urdu, Urdu}}"
AUTH_AND_RBAC_SYSTEM: "{{Describe existing login session + permission helper names, e.g. has_permission(), require_login()}}"
AUDIT_LOG_HELPER: "{{Describe existing audit logger, e.g. log_audit($action, $module, $recordId, $details)}}"
USER_SCOPING_ROLES: "{{e.g. Doctor sees own patients; Salesman sees own routes; Admin sees all}}"

# List the Read-Only Q&A Tools this software needs:
READ_ONLY_DOMAINS:
  - "{{e.g. Daily Sales / Revenue & Cash Summary (by date range)}}"
  - "{{e.g. Customer / Patient / Client Ledger & Pending Balances}}"
  - "{{e.g. Staff / Booker / Agent Performance}}"
  - "{{e.g. Inventory / Stock & Low-Stock Alerts}}"
  - "{{e.g. Profit & Loss / Expenses / Payables}}"
  - "{{e.g. Data Discrepancy & Mistake Diagnostics + Fix Steps}}"

# Group Write Actions into Safe Rollout Phases (each MUST use 2-step Preview -> Confirm):
WRITE_PHASES:
  Phase_1_Daily_Ops:
    - "{{e.g. Draft Transaction / Order Creation}}"
    - "{{e.g. Confirm / Cancel Pending Record}}"
    - "{{e.g. Record Daily Expense}}"
    - "{{e.g. Record Payment / Receipt}}"
  Phase_2_Workflow_And_Approvals:
    - "{{e.g. Settle / Close Open Invoice or Bill}}"
    - "{{e.g. Safely Reopen or Cancel Unsettled Invoice}}"
    - "{{e.g. Dispatch / Load Sheet (Create, Issue, Cancel)}}"
    - "{{e.g. Sales / Market Return & Restock}}"
    - "{{e.g. Approve / Reject Staff Submissions}}"
  Phase_3_Purchasing_Finance_And_Stock:
    - "{{e.g. Purchase Order (PO) with auto-detected vendor from product catalog}}"
    - "{{e.g. Goods Receipt Note (GRN) against open PO}}"
    - "{{e.g. Balanced Double-Entry Journal / Transfer}}"
    - "{{e.g. Vendor / Supplier Payment}}"
    - "{{e.g. Partner / Owner Capital & Settlement Transactions}}"
    - "{{e.g. Inventory / Stock Adjustment}}"
  Phase_4_Masters_And_Self_Heal:
    - "{{e.g. Quick Create Customer / Client & Vendor / Supplier}}"
    - "{{e.g. Update Product / Service Pricing}}"
    - "{{e.g. 1-Click Audit-to-Fix Balance/Cache Sync}}"
```

---

## Step 2: Copy & Paste Master Prompt (Including Your YAML Above)

```markdown
You are tasked with implementing the complete **{{AI_BRAND_NAME}}** system inside **{{SOFTWARE_NAME}}** ({{TECH_STACK}}, {{UI_FRAMEWORK}}).

Inspect the existing codebase first so you reuse native database helpers, transaction wrappers, accounting/ledger functions, authentication/session helpers, RBAC permission system, and audit logging. Implement **one phase at a time**, verifying syntax and running non-destructive DB/browser tests after each phase.

---

### 1. Strict Branding & White-Label Rules
1. Name the assistant strictly **`{{AI_BRAND_NAME}}`** (button label: **`{{AI_FAB_LABEL}}`**) across ALL UI drawers, settings cards, audit badges, tooltips, and error messages.
2. **NEVER mention third-party AI vendor or model names** (such as Google, Gemini, OpenAI, GPT, Claude, LLM model IDs) anywhere in user-facing UI, settings labels, dropdown options, or error text.
3. Map underlying API models in Settings `<select>` to user-friendly intelligence modes:
   - Fast Standard Mode (Recommended — Free Tier & Local Languages)
   - Auto-Updated Balanced Mode
   - High-Quota Light Mode
   - Deep Reasoning Mode
   - Preview Reasoning Mode
4. Keep the AI API key stored strictly on the server (masked password input with Show/Hide toggle + server-side `Test Key` endpoint).

---

### 2. Dual Independent `system_features` Switches (Read vs. Write Per Client)
Create a `system_features` table (or reuse it if present) with TWO independent client-level switches defaulting to `'off'`:
- `ai_assistant` (`ENUM('on','off')` default `'off'`): Controls **Read-Only Q&A & Diagnostics**.
- `ai_write_actions` (`ENUM('on','off')` default `'off'`): Controls **Draft Creations & Confirmed Safe Write Actions**.

Helper functions:
- `is_system_feature_enabled(key, forceFresh)`
- `is_ai_read_feature_enabled()` -> checks `ai_assistant == 'on'`
- `is_ai_write_feature_enabled()` -> checks `ai_write_actions == 'on'`
- `is_ai_assistant_feature_enabled()` -> returns `read || write`

Gate behavior across all 4 client combinations:
1. Both `'off'`: Hide widget FAB, hide Settings AI card, return HTTP `403` on AI AJAX/API endpoints.
2. Read `'on'` / Write `'off'`: Show widget + Settings (hide write toggles). Expose ONLY read-only Q&A & diagnostic tools; block any write/draft tool calls and `confirm_action` / `confirm_draft` endpoints with `403`. Update widget subtitle to `Read-Only Q&A` and tell the LLM that write actions are disabled.
3. Read `'off'` / Write `'on'`: Show widget + Settings. Expose ONLY `prepare_*` write/draft tools; hide read-only analytics tools. Update widget subtitle to `Safe Actions Only`.
4. Both `'on'`: Show `Q&A + Safe Actions` with all authorized Read + Write tools.

---

### 3. Security, Double-Lock RBAC & Scope Isolation
1. Register granular RBAC permissions:
   - `ai_assistant_use`: Access Read-Only Voice & Text Q&A
   - `ai_assistant_draft_order` (or primary draft permission): Prepare draft previews
   - `ai_assistant_write_sales` / module-group write permissions (adapt to `{{SOFTWARE_NAME}}` modules)
   - `ai_assistant_write_finance` (for financial/ledger/approval writes)
2. **Double-Lock Rule for Every Write Action**: A non-admin user MUST hold **BOTH** the matching `ai_assistant_write_*` permission **AND** the native module permission (e.g., `expenses_manage`, `payments_manage`, `orders_confirm`, `inventory_adjust`) before:
   - The tool is declared to the AI model,
   - The `prepare_*` preview runs, OR
   - `ai_execute_confirmed_action()` commits the action.
3. **Tenant / Staff Isolation**: Respect `{{USER_SCOPING_ROLES}}` inside SQL queries for every read tool AND write lookup, and inject the resolved scope into the system prompt. Never trust client-sent role flags; re-resolve user context server-side on every request.
4. **SQL Safety & Report-Aligned Totals**: All queries must use parameterized prepared statements and never alias aggregate expressions in `HAVING`/`WHERE` incorrectly (use derived subqueries if filtering on computed sums). Aggregate read tools (e.g. customer market receivables / booker performance) MUST return full authoritative totals aligned with the system's aging/credit reports (explicitly separating live ledger balance from period-only billed credit, plus unassigned/inactive-staff totals) rather than truncated `LIMIT` subsets alone.
5. **Strict Admin / Settings Exclusion Boundary**: Cover **all operational business workflows** (sales, purchasing/PO, goods receiving/GRN, dispatch/load sheets, returns, invoices, payments, expenses, journals, inventory, and party/product masters — auto-resolving defaults like vendor from product catalog when omitted), **EXCEPT** System Configuration. **NEVER expose AI write tools for System Settings, Users, Roles & Permissions, Database Backups, Migrations, or `system_features` switches**, and explicitly forbid modifying system configuration in the AI system prompt.

---

### 4. Backend AI Service & Multi-Turn Tool Engine
Create a dedicated service (`ai_service` + `ai_action_service`):
1. **Live Tool Calling Loop (max ~5 rounds)**:
   - Use Google Gemini `generateContent` REST API (or configured provider) with `functionDeclarations` filtered strictly by user RBAC + active `system_features`.
   - **Protobuf Sanitization**: Before encoding `contents` for multi-turn retries, convert empty `functionCall['args']` and `functionResponse['response']` to JSON objects (`(object)[]`), never JSON arrays `[]`, to prevent `Proto field is not repeating` errors.
2. **Phonetic + Fuzzy Search (`ai_score_match` / `ai_fuzzy_match_rows`)**:
   - Users type informal `{{PRIMARY_LANGUAGES}}` typos or voice-recognition mistakes (e.g., doubled letters, swapped vowels/consonants).
   - Build a phonetic normalizer + similarity/token scorer across names, codes, and phone numbers.
   - Return `matched_via: 'fuzzy_correction'` when corrected so the AI gently confirms the matched entity name.
   - If multiple close matches exist within a small score gap (e.g. `< 8-10` points), return `status: 'needs_clarification'` with structured `candidates` so the AI asks the user instead of guessing!
3. **Filtered Deep Links & Universal Inline Document/Entity/Report Linker (`ai_build_tool_links`, `ai_resolve_reply_inline_links`, `?action=open_doc`)**:
   - Collect permission-gated summary pills (`links[]`) AND granular inline link mappings (`inline_links[]`: `{match, url, title}`) from executed tool results — covering every document/voucher code (e.g., orders, invoices, receipts, returns, POs, GRNs, journals, appointments, tickets), every party/entity name (customers/patients/clients, vendors, staff, products, accounts), and every named report/register/screen in `{{SOFTWARE_NAME}}`.
   - **Post-Reply Batch Resolver**: Before finalizing a reply, scan `$finalReply` for any document prefix codes or named reports/screens from an authoritative RBAC-checked registry, batch-resolve missing document codes against their tables (enforcing tenant/staff scope isolation), and sort `inline_links` longest-match-first.
   - **On-Demand Document Redirect Fallback (`?action=open_doc&doc=...`)**: Provide a lightweight authenticated, RBAC-scoped `GET` endpoint that resolves any document code to its `view` URL via `302 Location` redirect so links remain reliable even across older restored chat histories.
   - **Backward-Compatible Persistence**: Store `{pills, inline}` in `links_json` (supporting legacy pill-only arrays and enriching older saved messages on `history_load`). Instruct the AI NEVER to fabricate raw URLs in text.
4. **Data-Entry Discrepancy Audit Tool (`audit_data_discrepancies`)**:
   - Scan for common real-world user mistakes in `{{SOFTWARE_NAME}}` (e.g., pending check-ins/settlements, cached balance vs ledger mismatches, unbalanced journals, negative inventory, stuck drafts).
   - Return BOTH the exact affected records AND clear step-by-step fix instructions + deep links.
5. **Strict TLS & Local Windows CA Resolution (`ai_apply_curl_ssl_options`)**:
   - Keep `CURLOPT_SSL_VERIFYPEER => true` and `CURLOPT_SSL_VERIFYHOST => 2` strictly enabled at all times.
   - When `php.ini` has no valid `curl.cainfo` / `openssl.cafile` (common on Windows WAMP/XAMPP), automatically use `CURLSSLOPT_NATIVE_CA` on Windows (and retry with detected system/app CA bundle paths via `CURLOPT_CAINFO` on `curlErrno === 60`), preventing `unable to get local issuer certificate` failures locally and in production.

---

### 5. Mandatory 2-Step Confirmed Safe Write Engine
**Rule: The AI NEVER directly inserts, updates, or deletes business data during a chat turn.**

All write capabilities MUST follow this lifecycle:
1. **Step 1 (`prepare_*` tool call during chat):**
   - Check feature gate (`is_ai_write_feature_enabled()` + setting `ai_write_actions_enabled == '1'`) and Double-Lock RBAC.
   - Fuzzy-resolve entities (customer/party/account/item/document), check native business guards (duplicate checks, status transitions, zero-balance checks, stock warnings).
   - Return `needs_clarification` if ambiguous or missing required info (like a phone number or item qty).
   - Generate a random single-use `action_token` (`32`-char hex), store the verified authoritative server payload in `$_SESSION['ai_pending_actions'][$token]` bound to `user_id` and `created_at` (30-min expiry, keep max 25 active tokens so multi-action stacks never evict earlier cards).
   - Return a structured UI preview card (`action_token`, `action_type`, `badge`, `badge_color`, `title`, `subtitle`, `rows[]`, `warnings[]`, `confirm_label`) alongside tool output `"ready_for_confirmation (NOT saved yet)"`.
   - Support **Compound Multi-Action Parsing (`pending_actions[]` / `pending_drafts[]`)**: if a user requests multiple actions in one voice/text turn (e.g., recording an expense AND settling a bill AND creating a draft order), collect ALL generated preview tokens in arrays (`actions[]`, `drafts[]`), persist them cleanly in `pending_draft_json`, and render stacked Preview Cards in the UI with both per-card Confirm/Cancel buttons AND a **Confirm All / Cancel All** bar.
2. **Step 2 (User clicks Confirm or Cancel on the card in UI):**
   - **Cancel**: Calls `discard_action` AJAX endpoint -> removes token from session -> logs `ai_discard_action` to Audit Trail -> card updates to `"Cancelled. Nothing was saved."`
   - **Confirm**: Calls `confirm_action` AJAX endpoint -> verifies feature switch, token existence, `user_id` ownership, 30-min TTL, and re-verifies Double-Lock RBAC -> runs inside atomic `db_transaction()` with row locking (`SELECT ... FOR UPDATE`) -> reuses native `{{SOFTWARE_NAME}}` creation/posting/ledger helpers -> deletes single-use token -> writes BOTH native module audit log AND `ai_action_*` audit log -> returns `summary` + `view_url` link.

---

### 6. Floating Widget UI, Voice Input, Enhanced TTS & Persistent History
Build a floating bottom-right widget (supporting both Desktop UI and Mobile WebApp view if applicable):
1. **Controls & Layout**:
   - Floating FAB (`{{AI_FAB_LABEL}}`) + slide-up Drawer (`400px` desktop, responsive mobile).
   - Header: AI Name, dynamic mode subtitle, Language selector (`en-PK` / local language e.g. `ur-PK`), History drawer toggle, `+ New Chat` button, Auto-Speak toggle (`OFF` by default unless enabled in Settings or clicked by user), Close button.
   - Role-scoped Quick Prompt chips at the top.
   - **Inline Clickable Links Inside Chat Bubbles (`target="_blank"`)**: Format markdown headings (`###`) cleanly and run an HTML-tag-safe inline linkifier across message text nodes (skipping `<...>` tags and existing `<a>` elements, HTML-escaping match needles like `&`, matching longest-first with whole-token boundaries, plus fallback document-prefix detection to `?action=open_doc&doc=...`). Every document/voucher code, customer/party/staff/item name, and report/register name mentioned directly inside chat messages—as well as bottom link pills—opens its exact `{{SOFTWARE_NAME}}` page in a new tab (`target="_blank" rel="noopener noreferrer"`).
   - Structured Preview Cards rendered inline in chat (including stacked multi-action cards + **Confirm All / Cancel All** bar when 2+ actions are prepared in one turn) with loading spinner on Confirm, success banner + `Open` link on commit, or error handling allowing retry.
2. **Resilient Cross-Browser Voice Input + Preprocessed Text-to-Speech (TTS)**:
   - **Web Speech API + Safe Locale Mapping**: Use `SpeechRecognition` / `webkitSpeechRecognition` with supported recognition locales (map `en-PK` -> `en-IN` and auto-retry `en-US` on `language-not-supported`), stop active TTS playback before starting the mic, guard against stale recognition events via session sequence IDs, and report clear permission/device errors (`not-allowed`, `audio-capture`, `no-speech`).
   - **Automatic `MediaRecorder` + Multimodal `transcribe_audio` Fallback**: Whenever `SpeechRecognition` is unavailable (Firefox/Safari) OR fails immediately (`network`, `service-not-allowed`, `language-not-supported`, or `<500ms` empty abort — common in Microsoft Edge & Brave), automatically fall back to `navigator.mediaDevices.getUserMedia({ audio: true })` + `MediaRecorder` (recording up to 45s until user taps Stop), POST base64 audio to `?action=transcribe_audio` (`ai_transcribe_audio()` using multimodal `inlineData` with 5 MB guard and domain/language hints), and submit the returned transcript through the normal chat pipeline. Abort active mic/recording cleanly on drawer close or `+ New Chat`.
   - **Speech Preprocessor (`prepareTextForSpeech`)**: Before `speechSynthesis.speak()`, strip markdown (`*`, `#`, `|`), expand document prefixes (`ORD-2026-00012` -> `Order 12`, `INV-2026-00005` -> `Invoice 5`), normalize currency (`{{CURRENCY_LABEL}} 1,250.00` -> `1250 ...`), lowercase ALL-CAPS product/entity words so browser TTS does not spell them letter-by-letter, apply phonetic spelling fixes for Roman-Urdu / local words, and split into `<=170`-char sentence chunks so speech never cuts off.
3. **Persistent Chat History & Soft-Delete Audit Retention (`ai_chat_sessions` & `ai_chat_messages`)**:
   - Auto-create DB tables if missing (`ai_chat_sessions(id, user_id, title, is_deleted, deleted_at, deleted_by, created_at, updated_at)` and `ai_chat_messages(id, session_id, role, message_text, tools_json, links_json, pending_draft_json, created_at)`).
   - **Never permanently delete AI chats from the database**: when a user deletes a chat in the UI (`history_delete`), soft-delete it (`is_deleted = 1, deleted_at = NOW(), deleted_by = user_id`) so it disappears from the chat history interface while preserving all session metadata and messages intact in the database for audit records (`ai_history_delete` logged in Audit Trail). Always filter `is_deleted = 0` when listing, loading, or resuming sessions.
   - Remember active `session_id` in `localStorage` per user; restore messages + links + preview cards on reload (marking cards `is_expired: true` if their server session token is no longer active so stale buttons don't confuse users).
   - Support History List drawer, switching chats, and soft-deleting sessions (`ai_history_delete`).

---

### 7. Settings Card & Audit Trail Integration
1. **System Settings UI** (rendered ONLY when `is_ai_assistant_feature_enabled()` is true):
   - Show live badges for `Read-Only Q&A: ON/OFF` and `Safe Actions: ON/OFF`.
   - Settings switches: Enable Widget (`ai_enabled`), Allow Draft Previews (`ai_draft_orders_enabled`, only if `ai_write_actions` is ON), Allow Confirmed Write Actions (`ai_write_actions_enabled`, only if `ai_write_actions` is ON), Auto-Speak by Default (`ai_voice_reply`, default `0`).
   - API Key input + Show/Hide + `Test Key` AJAX button + Intelligence Mode `<select>`.
2. **Audit Trail Explorer Integration**:
   - Add an `AI Activity` filter option (`module = 'ai_assistant' OR action LIKE 'ai_%'`), distinct badges for `ai_query`, `ai_action_*`, `ai_discard_*`, and `ai_query_error`, and exclude `ai_query` / `ai_query_error` / `ai_test_connection` from pure DB-mutation filters so logs stay crystal clear.
   - Log every chat turn (`ai_query` with prompt snippet & tools used), every confirmed write (`ai_action_*`), every discarded card (`ai_discard_*`), and errors (`ai_query_error`).

---

### 8. Phased Implementation & Verification Protocol (Mandatory)
Do NOT build all write phases at once. Follow this sequence:
1. **Foundation + Read-Only Core**: Dual `system_features` migration, Settings card, RBAC permissions, chat history tables, fuzzy read tools, deep links, diagnostic tool, widget + TTS, and Audit Trail logging. Test all read tools & RBAC scoping before continuing.
2. **Phase 1–4 Write Tools (One Phase at a Time)** mapped to `{{WRITE_PHASES}}`. After EACH phase:
   - Lint every modified backend & JS file.
   - Run automated PHP/CLI integration tests against the live DB with temporary `AITEST-*` fixtures in a `try { ... } finally { ... }` block that cleans up 100% of synthetic rows and restores balances + `system_features`.
   - Test RBAC double-lock (verify restricted roles like field/basic users are blocked) and verify DB is untouched until explicit `confirm_action`.
   - Test at least 1 live AI prompt end-to-end per phase.
   - Verify all 4 `system_features` combinations (`off/off`, `on/off`, `off/on`, `on/on`) work cleanly.
   - Finish with a live headless/browser QA check across Settings, Roles, Widget Preview Cards (Confirm + Cancel), and Audit Trail, then clean up all test records.
```

---

## Quick Deployment Checklist for Any New Client Software

1. Run your AI Settings/RBAC migrations (`ai_assistant_use`, write permissions, `system_features`).
2. Decide the client's package in `system_features`:
   - **Read-Only AI:** `UPDATE system_features SET status='on' WHERE feature_key='ai_assistant'; UPDATE system_features SET status='off' WHERE feature_key='ai_write_actions';`
   - **Safe Write Actions Only:** `UPDATE system_features SET status='off' WHERE feature_key='ai_assistant'; UPDATE system_features SET status='on' WHERE feature_key='ai_write_actions';`
   - **Full AI Suite:** `UPDATE system_features SET status='on' WHERE feature_key IN ('ai_assistant','ai_write_actions');`
3. Assign permissions cleanly in Roles Matrix (`ai_assistant_use` + write permissions as needed).
4. Open **System Settings -> {{AI_BRAND_NAME}}**, paste API Key, click **Test Key**, and save.
