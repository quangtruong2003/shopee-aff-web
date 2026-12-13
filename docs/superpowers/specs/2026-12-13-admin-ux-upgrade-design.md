# Admin UX Upgrade — Design

Date: 2026-12-13
Status: Revised after 3-lens review (builder check, security, fact-check), awaiting final approval
Scope: Filament admin only (`/admin`). Public frontend untouched.

## Why

Admin is a money-operations console (cashback orders, withdrawals, imports,
API credentials). Audit found: sidebar group overloaded with unauthored order,
no live queue badges where money/SLA waits, money-moving unlock actions without
password step-up, test buttons that silently save all settings, four different
secret-field patterns (one auto-reveals every saved key on page load), blank
secret fields silently falling back to `.env`, two overlapping search systems,
and several silent successes / unhandled exception paths.

## Goals

1. Flat sidebar, ≤4 items/group, authored sort/icon/Vietnamese labels,
   badges only for real queues.
2. Standard Filament feedback everywhere: confirmation dialogs for sensitive
   actions, step-up password where money/security moves, success + danger
   toasts on every mutation, no silent paths.
3. One secret-field standard for every API key: saved value reloaded masked,
   reveal/copy/test affordances, encrypted at rest, explicit blank semantics.
4. One search surface (`Ctrl/Cmd+K`): instant nav filter + debounced,
   permission-checked record search jumping straight to the record.
5. Tests green, Pint clean, no behaviour change outside admin.

## Non-goals / anti-goals

- No nested/collapsible submenus (flat groups only).
- No public-frontend changes.
- No new Composer/npm dependencies.
- No schema changes. No value masking of stored secrets beyond input masking.
- Anti-goal: a "test" action must never persist settings; a blank field must
  never silently change which secret is effective.

## Constraints (from code)

- Filament v5.12.5 (`AdminPanelProvider.php:35-101`): guard `admin`,
  `strictAuthorization`, custom `AdminLogin`, render hook injects palette.
- Secrets live in `AppSetting` singleton row, Laravel `encrypted` casts
  (`AppSetting.php:56-63`), env fallback via `effective*()` accessors —
  except Resend (DB-only, `TransactionalEmail::resendKeys()`) and
  AccessTrade (inline env in `VoucherSyncService`).
- Three distinct proofs exist after this change and must never be conflated:
  (1) `admin.authentication` 30-min fixed login proof (`AdminSessionSecurity`,
  written at password AND passkey login); (2) step-up grace 10-min proof
  (new, written only after a correct password entry — see below);
  (3) `hasRecentPasskey` 5-min gate (passkey disable + Cloudflare toggle only).
- `vendor/` absent in this worktree. Filament v5 APIs used below (badge colour
  callbacks, global-search disabling, conditional field required/rules at
  validation time) must be verified against the installed vendor tree at the
  start of the owning phase; each such item names a fallback if the API
  differs. Prototype-gate badge colours at Phase 1 start.

## Approaches considered

**A. Surgical standardization (chosen).** Keep current architecture
(Resources/Pages/settings DB). Unify the four secret patterns behind one
`keyField()` builder, add step-up+grace to the sensitive action set, rewire
test buttons to test unsaved values, extend the existing palette instead of
replacing it, disable built-in global search. Lowest risk, every audit gap
closed, diff stays reviewable per phase.

**B. Settings refactor first.** Split `ManageSettings.php` (1059 lines) into
per-tab form classes + a settings service before touching UX. Cleaner long
term, but delays the UX wins by a full refactor cycle and risks introducing
regressions in the most security-sensitive page. Rejected for this round;
the `keyField()` unification removes the worst duplication without the split.

**C. Replace palette with Filament global search.** Configure record titles +
URLs per resource and drop the custom Blade palette. Less custom JS, but loses
the instant client-side nav filter and settings-tab deep links already built,
and record search quality is capped by Filament's default behaviour. Rejected:
extend what exists.

## Decisions (approved 2026-12-13, revised post-review)

### Sidebar

Flat groups, Dashboard ungrouped on top, max 4 items/group, explicit
`$navigationSort`/`$navigationIcon` on all 19 grouped items (Dashboard +
ManageSettings' 8 child nav items excluded from this count), Vietnamese
`$modelLabel`/`$pluralModelLabel` on all 13 resources. Group strings must
match character-for-character between `AdminPanelProvider::navigationGroups()`
and each item's `$navigationGroup` — a case difference splits the group.

| Group | Items (in order) |
|---|---|
| Hoàn tiền & Đơn hàng | Đơn hoàn tiền → Import & Đồng bộ đơn → Lịch sử Import |
| Tài chính | Lệnh rút tiền → Sổ cái ví |
| Thành viên | Người dùng |
| Affiliate & Dữ liệu | Tài khoản Affiliate → Lịch sử đổi link → Công cụ AddLiveTag |
| Nội dung | Bài viết → Danh mục bài viết |
| SEO & Phân tích | Thống kê tăng trưởng → SEO Center → Metadata SEO → Redirect 301 |
| Pháp lý & quyền riêng tư | Tài liệu pháp lý → Yêu cầu dữ liệu và khiếu nại |
| Cấu hình hệ thống | Cài đặt hệ thống → Bảo mật tài khoản |

("Pháp lý & quyền riêng tư" keeps the current lowercase-q string to avoid
group splits; only the SEO group is renamed/split. Provider group order is
edited to match this table. Nav label = page title except the two explicit
table entries: Import "Import & Đồng bộ đơn", AddLiveTag "Công cụ AddLiveTag".
Fix duplicate `document-text` icon (LegalDocuments vs SeoMetadata); add
missing icon for Bảo mật tài khoản.)

Badges (real queues only, hidden at 0, one `SUM(CASE…)` aggregate query each):

- Withdrawals: `pending` count, `warning` (exists today, keep).
- PrivacyRequests: count of `received` + `reviewing` (awaiting response =
  the actionable queue; `responded` is already answered, excluded even though
  the model treats it as in-flight for duplicate-guard). Colour `warning`
  normally, `danger` when any counted request is past `response_due_at`.
  The number shown is always the open count — overdue changes colour only.
  `response_due_at` is an internal target, not a statutory deadline; copy
  must not imply a legal breach.
- CashbackOrders: `ready` count, `info` (exists today, keep). No clawback
  badge in nav: `has_clawback` is a lifetime-ever flag with no reset path —
  a permanent red badge would mask the actionable ready queue forever. The
  Dashboard clawback stat remains the clawback surface.

Dynamic badge colour (`getNavigationBadgeColor()` returning per-request) is
vendor-unverified: prototype at Phase 1 start; fallback if unsupported is a
static `warning` colour (privacy) with overdue still counted in the open
number. Badge queries reuse one aggregate; palette payload badges call
`getNavigationBadge()` once per render, never re-query.

### Sensitive actions: confirmation + step-up + toasts

Tiers. Tier S: confirmation modal (Filament schema modal counts as the
confirmation) + `AdminStepUp` password (grace-eligible list below) + success
toast + danger toast on `DomainException` (message shown) and on unexpected
`Throwable` (generic message, server-logged with token/state redacted — see
Secret fields). Tier C: `requiresConfirmation()` + heading/description +
toasts. Tier D: standard Filament CRUD defaults, no password.
Always-password (Tier S-AP): Tier S but grace never applies.

| Action | Tier |
|---|---|
| Withdrawal approve / VietQR approve / reject | S-grace (exists; add Throwable catch). Reject toast `warning` → `success` (completed operation, not a warning state). |
| CashbackOrder unlock single + bulk unlock | S-grace (NEW password + try/catch; modal heading/description exist) |
| Review attribution | S-grace (exists; add Throwable catch) |
| Adjust wallet | S-grace (exists; add Throwable catch) |
| Import commit (file + API) | S-grace via Filament action modal + `AdminStepUp`; drop `wire:confirm` + manual `Hash::check` + raw password prop. Server-side staged snapshot (file path + filters + preview hash in session at dry-run) re-verified at commit — staged public Livewire props must not be trusted at commit time. Commit entrypoint guarded internally (proof check + `canCommit()` re-run server-side). Password state cleared in `finally`. File path today leaks `$e->getMessage()` — generic message rule covers both paths. |
| ManageSettings save, Telegram mutating ops (register/delete webhook), per-secret clear, webhook-secret generate | S-AP (exists for save/ops; clear/generate are new — see Secret fields) |
| EditUser save | S-AP (password is unconditional on the whole form today — kept as is, no grace) |
| Passkey register/rename/revoke/enable/disable, Cloudflare toggle | Always-password via `AdminPasskeyController::confirmPassword()` (separate mechanism, NO grace, never satisfies the 5-min `hasRecentPasskey` gate). Add missing success toast: Cloudflare toggle. Passkey-disable-logout path: flash after `invalidate()` on the fresh session if it renders, otherwise the redirect itself is the signal — verify in smoke, do not promise a toast. |
| Legal publish + edit | C (KEEP the `abort_unless`/`abort_if` guards 403/409; add try/catch so unexpected `Throwable` becomes a danger toast instead of a raw error) |
| Privacy respond | C (add try/catch: `ValidationException` → danger toast, `Throwable` → generic danger toast + log) |
| Settings per-key probe (AddLiveTag) | No password, but throttled + saved-URL + https only (see Secret fields); toasts required |
| AddLiveTag tools (read-only) | Danger generic toast on unhandled batch exception (`getProductDataBatch`); info toast on `retryBatchPending` no-batch guard |
| Import dry-run (file + API) | Toasts exist for file; wrap API sync path (`runApiSyncDryRun`) `Throwable` → generic danger toast + log. `resetPreview` gets an info toast. |

Every Tier S/C handler logs unexpected `Throwable` server-side. Log context
must never include form state (`$data`), passwords, or secret values.

### Step-up grace (10 minutes)

Threat model (accepted risk, stated explicitly): within 10 minutes of a
correct password entry, a hijacked admin session can run grace-eligible
money operations without re-entering the password. This trades a bounded
window on repeat money ops for daily usability. Configuration and privilege
operations are excluded from grace entirely (always-password list above), so
a hijacked session cannot rotate secrets, clear keys, or grant `is_admin`
inside the window. All admins are equal-privilege (`is_admin`) today; the
eligible/always split is also future-proofing for a tiered admin model.

Rules:

- Grace-eligible: withdrawal approve/VietQR/reject, unlock single/bulk,
  review attribution, adjust wallet, import commit.
- Always-password: ManageSettings save + all mutating settings ops,
  per-secret clear, webhook-secret generate, EditUser save, every
  `AdminPasskeyController` endpoint.
- Proof (session): admin ID + `sha256(password-hash)` fingerprint + issued-at.
  Written ONLY after `current_password:admin` passes in the same request that
  handles the action — never during render/hydrate, never inside
  `AdminSessionSecurity::record()`. Password login (`AdminLogin`) writes
  grace (operator just proved the password); passkey login does NOT.
- Use-time check mirrors `AdminSessionSecurity`: same admin ID,
  `hash_equals` fingerprint, age < 10 min, and never outlives the 30-min
  login proof. Expired/wrong-admin proof is cleared lazily by the reader.
- Regenerate the session ID when the first proof is written (fixation guard).
- Wrong password: field error on the modal, proof NOT written, and any
  still-fresh proof from earlier legitimate entry is NOT cleared (an attacker
  must not be able to kill the operator's proof). Fresh proof hides the field,
  so a wrong attempt while fresh is impossible by construction.
- Field behaviour when fresh: not required, `current_password` rule skipped,
  hidden with a "Đã xác thực gần đây" notice. Confirmation modal still shows.
- Throttle: `RateLimiter` 5 failures / 15 min per admin+IP on every step-up
  path (`AdminStepUp` validation failures and
  `AdminPasskeyController::confirmPassword()`). Audit: `Log::notice` on
  step-up success/failure and on every secret save/clear — field names only,
  never values.

Implementation shape (invariants above are pinned; mechanism is the
builder's, with a recommended funnel): closures inside
`AdminStepUp::passwordField()` keyed off the proof reader (`required`/
`rules`/`visible`), plus `AdminStepUp::recordProof()` as the first line of
each grace-eligible action closure (schema validation has already run by
then — proven by today's wrong-password-blocks-action behaviour). Keep
ManageSettings' `dehydrated(true)` password-copy trick for its always-password
paths (non-grace); grace never applies there. Vendor-verify at Phase 2 start:
conditional required/rules/visible evaluation timing, BulkAction `schema()`
support, EditUser post-validation ordering. If a host cannot support the
closure shape, that host falls back to always-password rather than a bespoke
weaker check.

### Secret fields: one standard

Single builder `keyField()` in `ManageSettings`, replacing `credentialField()`
and the raw Resend `TextInput`:

- `password()` + `revealable()` + `copyable()`, `autocomplete="off"`.
  Saved values reload **masked**; eye/copy act per field on demand.
- **Remove `x-init isPasswordRevealed=true`** everywhere (grep gate in tests:
  no `isPasswordRevealed` in `app/` or `resources/views/filament/`).
- Optional suffix probe action (only where a real non-mutating probe exists —
  see matrix below) and optional suffix generate action (webhook secret only).
- Accepted residual risk, stated: masked reload + revealable/copyable means
  decrypted values sit in the DOM/Livewire snapshot (same exposure as today,
  minus auto-reveal). Any admin XSS reads all keys. Mitigation is input
  masking + per-field reveal only; rendered-HTML tests assert
  `type="password"` on load.
- Encrypted at rest unchanged (`encrypted`/`encrypted:array` casts).

Blank semantics, per kind (save path merges, never overwrites with blanks):

- **Singleton secrets** (telegram token/secret, Google secret, Shopee OpenAPI
  secret, data key, AccessTrade token): blank on submit = keep DB value
  (unset the key from the fill map in `persistSettings()`). Non-secret fields
  keep today's blank→`null` behaviour.
- **AddLiveTag extra-keys repeater**: wholesale overwrite stands. Blank rows
  are dropped before persist (drop `required()` on the simple repeater field
  and filter empty rows); removing a row deletes that key; empty list clears
  all extra keys.
- **Resend keys**: two grouped repeaters `resend_api_keys[primary]` /
  `[backup]` are KEPT (each group binds to its own verified sender domain and
  failover order in `TransactionalEmail` — flattening to one sender would
  silently kill backup sending). Each row uses `keyField()` UX: saved values
  reload masked, editing a row replaces its key, removing a row deletes it,
  dedupe within group, cap 5 total across groups preserved. The write-only
  toggle-merge flow (`replace_resend_api_keys`) is deleted; persist replaces
  per group.
- **Explicit clear** (singleton secrets only): danger suffix action with its
  own always-password modal; writes the DB directly (bypasses blank-keep
  merge); modal shows the computed consequence before confirming — "key in
  admin will be removed; effective source becomes `.env`" or "…becomes none
  configured" — so an operator never believes a revoked key is gone while an
  env key silently resurrects. Lists delete by row removal (no clear action).
- **Status helper** under each secret, server-computed, source-accurate:
  singleton-with-accessor fields use the three states "Đã lưu tại admin" /
  "Đang dùng key từ `.env`" / "Chưa cấu hình". Resend: "Đã lưu tại admin" /
  "Chưa cấu hình trong admin — mail dùng transport dự phòng" (no env state;
  `TransactionalEmail` never reads `RESEND_API_KEY`). AccessTrade: state from
  its actual source (`VoucherSyncService` env fallback).

Probes and Telegram ops never persist. Per-operation matrix:

| Operation | Token/key source | Persists? |
|---|---|---|
| AddLiveTag per-key probe | Value in the field (may be unsaved — that is the point), but URL from **effective/saved config only** (form URL ignored), https required, throttle 10/min/admin | No |
| `testTelegramBot` (getMe) | Unsaved-or-stored token | No (username → form state only; kill the auto-save write-back) |
| `syncTelegramCommands` | Effective token | No |
| `checkTelegramWebhook` | Effective token | No |
| Header `sendTestTelegram` | Unsaved-or-stored token | No (token check before any send; currently persists at `:910` before the token check at `:913`) |
| `registerTelegramWebhook` | **Saved** token + secret required; if form differs from saved, block with toast "Lưu cấu hình trước khi đăng ký webhook". Order: validate URL → (secret already saved; delete the auto-generate-and-save block, which today rotates the live secret even when registration then fails on localhost URL) → `setWebhook` | No silent save |
| `deleteTelegramWebhook` | Saved/effective token | No |

Prerequisite refactor: `TelegramBotService` gains an optional `?string $token`
override threaded through `getMe`/`setMyCommands`/`getWebhookInfo`/
`sendMessage`/`deleteWebhook` (defaults to today's `AppSetting::current()`
behaviour for its ~15 existing callers). Telegram `Throwable` handling: user
sees a generic message (today 5 sites render `$e->getMessage()`); logs strip
the bot token (`apiUrl()` embeds it in the URL).

Probe matrix honesty: suffix probes exist ONLY for AddLiveTag keys and the
Telegram ops above. Google secret, Shopee OpenAPI secret, AccessTrade token,
Resend keys have no cheap non-mutating probe — they get no test button (the
status helper is their signal). Do not invent send-email/token-exchange
probes. Delete the dead `testShopeeDataApi()` method, its allowlist entry
(`ManageSettings.php:122`), and the dead `dataApiStatus` blade block
(`manage-settings.blade.php:27-70`) — it is dispatchable server-side via the
allowlist even though no button mounts it.

Webhook-secret generate (suffix action): Tier S-AP. Confirmation modal must
state: the old secret stops working after save and the webhook must be
re-registered. It only mutates form state, but the next ordinary save rotates
the live secret — hence always-password, never grace.

### Search: one palette

- Disable Filament built-in global search in the panel (verify v5 API +
  whether the `GLOBAL_SEARCH_BEFORE` hook still renders; fallback hook
  `TOPBAR_END`). The custom palette becomes the only search surface.
- Trigger: button + `Ctrl/Cmd+K`; second press closes (fix current guard).
  Esc/backdrop/close as today; focus restore kept.
- Payload per nav entry: label, group, url, icon, keywords (synonyms,
  e.g. "rút tiền"), badge text when the item has a badge. Built once per
  render; badge values reuse `getNavigationBadge()` (no extra queries).
  Settings-tab child entries keep working. Icon via `NavigationItem` getter
  if vendor supports it; fallback is a static map in Blade.
- Keyboard: ↑/↓ wrap, Home/End, Enter, Esc; hover selects; ARIA retained.
  Empty query: recents first, then all entries. Typed: substring match on
  label+group+keywords+url, diacritics stripped, no network.
- Record search: POST endpoint registered inside the panel's
  `authenticatedRoutes` (inherits `Authenticate` + persistent
  `AdminSessionSecurity` — a custom route would bypass both, and
  `strictAuthorization` does not apply to custom routes). Throttle 60/min
  per admin+IP, `Cache-Control: private, no-store`, query trimmed to ≤64
  chars, min 2 chars, `%_\` escaped. Permission per type:
  `$user->can('viewAny', Model::class)` evaluated in the endpoint (all
  policies are `is_admin` today — fail-closed future-proofing, stated
  honestly). Operators are prefix/exact only (no substring scans):
  CashbackOrder — numeric → internal ID exact, else `order_id` prefix
  (indexed); User — ID exact, email prefix, name prefix;
  Withdrawal — ID exact, `transfer_code` prefix; WalletTransaction — ID exact.
  Max 5/type. Row: type label + human identifier (Shopee `order_id`, email,
  `transfer_code` ?? `#id`, `#id`) + status chip (`payoutStatusLabel()` /
  `statusLabel()`). Navigation resolves per type: view pages for
  CashbackOrder/Withdrawal/WalletTransaction, **edit** page for User (no
  view page exists). Combined selectable list (nav + records); selection
  spans both. Loading/empty/error rows visible; Enter on empty shows the
  empty row, never silently returns. `x-for` keyed by type+index+url.
- Recents: `localStorage` keyed by admin ID (`admin-command-recent:{id}`),
  cleared on logout, cap 5 stored. (Per-admin keying because `localStorage`
  survives logout and would leak the previous admin's record URLs on a
  shared browser. Old `sessionStorage` entries are discarded, not migrated.)
- Debounce 250ms client-side via Alpine timer; no Livewire per keystroke.

### Dashboard

Unchanged. Stats link to filtered lists where a filter applies; the clawback
stat stays the clawback surface (nav carries no clawback badge).

## Phases (each ends with tests + Pint + report; approval gate between phases)

Phase 2 internal order is fixed: grace mechanism first (2a), sensitive-action
wiring second (2b) — import rewrite and secret clear-actions depend on it.

1. **Nav + badges.** Prototype-gate dynamic badge colour. Groups/labels/
   sorts/icons/model labels, privacy + cashback badges.
2. **Sensitive actions.** 2a: grace proof + throttle + audit logging in
   `AdminStepUp`. 2b: Tier S/C wiring, Throwable→toast everywhere listed,
   silent-success fixes, import-commit rewrite + staged snapshot.
3. **Secret-field standard.** `keyField()`, blank-keep merge, repeater
   semantics, explicit clear actions, status helpers, Resend two-group
   unification, `TelegramBotService` token override + op matrix, probe
   hardening, dead `testShopeeDataApi` removal.
4. **Palette.** Global search off, payload upgrade, keyboard/toggle fixes,
   per-admin recents, record-search endpoint + UI states.

Per-phase verification: `php artisan test` (targeted files per phase +
`FilamentAdminTest`), `vendor/bin/pint --format agent` on touched PHP,
`npm run build` only if JS assets change (palette CSS is mtime-versioned in
`public/filament-admin.css`; palette JS is inline Alpine). Manual smoke per
phase on Herd (desktop + mobile widths for palette/settings).

Named test updates (existing tests encode old behaviour and must be rewritten
in the owning phase, not merely kept green):
- Phase 2: unlock tests (`FilamentAdminTest` calls `unlockOrder` without
  password) gain password/grace steps; import commit test goes through the
  modal action.
- Phase 3: `AdminIntegrationSettingsTest` persist-on-test assertions
  (telegram ops) rewritten to the no-persist matrix; `FilamentAdminTest`
  Resend write-only assertions (`assertDontSee` on saved keys) reversed to
  masked-reload semantics, ciphertext/`hidden` assertions kept.
- New coverage: nav groups/badges, grace lifecycle (proof written only after
  correct password, wrong-admin proof rejected, expiry, always-password ops
  reject grace), step-up throttle, blank-keep + explicit-clear fallback,
  probe saved-URL/https, palette endpoint (auth, throttle, LIKE escaping,
  per-type permission, 403 for non-admin), rendered-HTML `type=password` +
  `isPasswordRevealed` grep gate.

## Risks / open implementation facts to verify at build start

- `vendor/` absent here: confirm Filament v5.12.5 APIs for disabling global
  search, dynamic navigation badge colours, and conditional field
  required/rules/visible evaluation. Each has a named fallback above; stop
  and report if a fallback changes approved behaviour.
- `ManageSettings` mirror maps (`persistSettings`/`fillFormFromSetting`)
  change with blank-keep semantics — save path must merge, not overwrite with
  blanks. Highest-risk edit in the project.
- Privacy badge counts have no status index (table is tiny today; accept
  seq-scan, revisit only if the table grows).
- Palette record endpoint is the only network surface: keep operators
  prefix/exact so every lookup stays index-friendly.

## Resolved builder calls (from review, recorded here)

- Withdrawal-reject toast: `warning` → `success`.
- EditUser keeps unconditional whole-form password; no grace.
- ManageSettings keeps its `dehydrated(true)` password-copy trick on
  always-password paths.
- Badge queries: one `SUM(CASE…)` aggregate per badge; raw count strings.
- Palette endpoint: POST inside panel `authenticatedRoutes`.
- Recents: `localStorage` per admin ID; legacy `sessionStorage` discarded.
- Legal publish/edit keep `abort` guards; toasts wrap unexpected throwables.
- User record search opens the edit page (no view page exists).
