# Admin UX Upgrade Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Upgrade the Filament admin backend — flat authored sidebar with live queue badges, standard confirmation/step-up/toast feedback on every sensitive action, one secret-field standard with explicit blank/clear semantics, and one search palette with permission-checked record search.

**Architecture:** Surgical changes on the existing structure (Approach A of the spec): no new layers, no schema changes. Phase 1 normalizes all 19 nav items + 2 badges and gates the vendor-dependent dynamic badge-colour API. Phase 2 hardens `AdminStepUp` (10-min grace proof for repeat money ops, always-password list for configuration, throttle on every password path) and rewires every mutating action to the tier table, including an import-commit rewrite onto a server-side staged snapshot. Phase 3 unifies secret fields behind `keyField()` in `ManageSettings` with merge-on-save blank-keep semantics, direct-DB clear actions, and a no-persist probe matrix backed by a token override on `TelegramBotService`. Phase 4 kills Filament's built-in global search, upgrades the existing Blade/Alpine palette (payload, keyboard, per-admin recents), and adds a panel-authenticated record-search endpoint.

**Tech Stack:** PHP 8.5, Laravel 13.17, Filament 5.12.5, Livewire, Alpine.js (inline in Blade), PHPUnit 12.5. No new dependencies.

**Spec:** `docs/superpowers/specs/2026-12-13-admin-ux-upgrade-design.md`

## Global Constraints

Copied verbatim from the spec; every task implicitly includes this section.

- Scope: Filament admin only (`/admin`). Public frontend untouched.
- No nested/collapsible submenus (flat groups only).
- No new Composer/npm dependencies.
- No schema changes. No value masking of stored secrets beyond input masking.
- Anti-goal: a "test" action must never persist settings; a blank field must never silently change which secret is effective.
- Flat groups, Dashboard ungrouped on top, max 4 items/group. Group strings match character-for-character between `AdminPanelProvider::navigationGroups()` and each item's `$navigationGroup`.
- "Pháp lý & quyền riêng tư" keeps the current lowercase-q string; only the SEO group is renamed/split.
- Badges: real queues only, hidden at 0, one `SUM(CASE…)` aggregate query each. CashbackOrders: `ready` count `info` only — no clawback badge (lifetime-ever flag, no reset path). PrivacyRequests: `received` + `reviewing` count; colour `warning`, `danger` when any counted request is past `response_due_at`; number shown is always the open count. `response_due_at` is an internal target, not a statutory deadline.
- Step-up grace: 10 minutes, grace-eligible = withdrawal approve/VietQR/reject, unlock single/bulk, review attribution, adjust wallet, import commit. Always-password = ManageSettings save + mutating settings ops, per-secret clear, webhook-secret generate, EditUser save, every `AdminPasskeyController` endpoint. Proof = admin ID + `sha256(password-hash)` fingerprint + issued-at, written ONLY after `current_password:admin` passes in the same request; password login writes grace, passkey login does NOT; never outlives the 30-min login proof; session ID regenerated on first proof write; wrong password never clears an existing fresh proof.
- Throttle: `RateLimiter` 5 failures / 15 min per admin+IP on every step-up path. Audit `Log::notice` on step-up success/failure and secret save/clear — field names only, never values, never `$data`.
- Secrets: `password()` + `revealable()` + `copyable()`, `autocomplete="off"`, saved values reload masked. Remove `x-init isPasswordRevealed=true` everywhere (grep gate).
- Blank semantics: singleton secrets blank = keep DB value (unset from fill map); non-secrets keep blank→`null`. AddLiveTag extra-keys: wholesale overwrite, blank rows dropped, empty list clears. Resend: two grouped repeaters `resend_api_keys[primary]`/`[backup]` KEPT, each row `keyField()` UX, dedupe per group, cap 5 total, write-only toggle-merge flow deleted.
- Explicit clear (singleton secrets): danger suffix action, always-password modal, direct DB write bypassing blank-keep merge, modal computes and shows the effective-source consequence before confirming.
- Probes never persist. AddLiveTag probe: field key allowed unsaved, URL from effective/saved config only, https required, throttle 10/min/admin. Telegram matrix: test/sync/check/send-test never persist; register requires saved token+secret (block-with-toast if form differs), URL validated before any secret handling, auto-generate-and-save secret block deleted.
- `TelegramBotService` gains optional `?string $token` override threaded through `getMe`/`setMyCommands`/`getWebhookInfo`/`sendMessage`/`deleteWebhook`/`setWebhook`; default keeps today's `AppSetting::current()` behaviour. Telegram user-facing errors are generic; logs strip the bot token.
- Record search: POST inside panel `authenticatedRoutes`, throttle 60/min per admin+IP, `Cache-Control: private, no-store`, query trimmed ≤64 chars, min 2 chars, `%_\` escaped, prefix/exact operators only, `$user->can('viewAny', Model::class)` per type in the endpoint. User opens the edit page (no view page exists).
- Palette recents: `localStorage` keyed `admin-command-recent:{adminId}`, cleared on logout, cap 5. Legacy `sessionStorage` entries discarded.
- Verify vendor APIs at the start of the owning phase (`vendor/` absent in the authoring worktree): dynamic `getNavigationBadgeColor()`, global-search disabling + render-hook behaviour, conditional field `required`/`rules`/`visible` evaluation, BulkAction `schema()` support, EditUser validation ordering. Named fallbacks in each task; stop and report if a fallback changes approved behaviour.
- Verification per phase: `php artisan test --compact <targets>` green, `vendor/bin/pint --format agent` on touched PHP, manual smoke on Herd.

## Review Focus

Failure modes the spec implies that no existing test exercises; each is pinned by a test added in the owning task.

1. **Grace proof written without a passing password** (e.g. proof written during render/hydrate, or passkey login writing grace) — a reasonable operator expects grace to mean "I just typed my password"; any other write path silently widens the window. Pinned in Task 3.
2. **Hijacked session abusing grace for configuration** (settings save, secret clear, EditUser `is_admin` grant succeeding on grace alone) — expected: always-password refuses grace. Pinned in Task 3 and Task 6.
3. **Blank secret submit wiping the stored key and resurrecting the `.env` secret** — expected: blank keeps the DB value; only the explicit clear action removes it, showing the consequence first. Pinned in Task 7 and Task 8.
4. **Probe exfiltrating a saved key to an attacker URL** (form URL honoured, http allowed) — expected: probe uses effective URL + https only. Pinned in Task 9.
5. **Import commit committing data never previewed** (staged public props swapped between dry-run and commit) — expected: server-side snapshot re-verified at commit, tamper refuses. Pinned in Task 5.
6. **Palette endpoint leaking records** (custom route bypassing `AdminSessionSecurity`, unescaped `%` enumerating everyone, non-admin 200) — expected: panel-authenticated route, escaped prefix operators, per-type `viewAny`, non-admin 403. Pinned in Task 12.

---

## File Structure

**Create:**
- `app/Filament/Auth/AdminStepUp.php` (modified, not created — listed here for its new API surface) — `passwordField(bool $graceEligible = false)`, `hasFreshProof(User $user): bool`, `recordProof(User $user): void`, `clearProof(): void`, `throttleKey(User $user, string $ip): string`, `assertNotThrottled(User $user, string $ip): void`, `recordFailure(User $user, string $ip): void`, `clearFailures(User $user, string $ip): void`, audit logging. Single authority for all three proof kinds.
- `app/Http/Controllers/AdminRecordSearchController.php` — POST record search for the palette (Task 12).
- `tests/Feature/AdminNavBadgeTest.php` — nav groups/labels/sorts/icons model labels + badges (Task 1, Task 2).
- `tests/Feature/AdminStepUpGraceTest.php` — grace lifecycle, always-password refusal, throttle (Task 3).
- `tests/Feature/AdminSensitiveActionsTest.php` — tier wiring + toast behaviour for unlock/import/legal/privacy/passkey-adjacent paths (Tasks 4, 5).
- `tests/Feature/AdminSecretFieldsTest.php` — blank-keep, explicit clear consequence, repeater semantics, status helpers, rendered masking (Tasks 7, 8).
- `tests/Feature/AdminProbeMatrixTest.php` — Telegram no-persist matrix + AddLiveTag probe hardening (Task 9).
- `tests/Feature/AdminPaletteSearchTest.php` — endpoint auth/throttle/escaping/permissions/operators (Task 12).

**Modify (Phase 1):**
- `app/Providers/Filament/AdminPanelProvider.php` — group order/strings (lines 69-77).
- All 13 resources + 6 pages under `app/Filament/Resources/**` and `app/Filament/Pages/**` — `$navigationGroup`, `$navigationSort`, `$navigationIcon`, `$navigationLabel`, `$modelLabel`, `$pluralModelLabel` normalized to spec table.
- `app/Filament/Resources/PrivacyRequests/PrivacyRequestResource.php` — new `getNavigationBadge()` + colour.
- `app/Filament/Resources/LegalDocuments/LegalDocumentResource.php` / `SeoMetadataResource.php` — de-duplicate `document-text` icon.

**Modify (Phase 2):**
- `app/Filament/Auth/AdminStepUp.php` — grace API (above); `AdminLogin.php` writes grace after password success.
- `app/Filament/Resources/Withdrawals/WithdrawalResource.php` — `recordProof()` funnel in `handleApprove()` (line 173) + reject closure; Throwable catches; reject toast `warning`→`success`.
- `app/Filament/Resources/CashbackOrders/CashbackOrderResource.php` — unlock action (line 86-123) gains `AdminStepUp::passwordField(graceEligible: true)` + try/catch; review attribution (line 137) gains `recordProof()` + Throwable catch.
- `app/Filament/Resources/CashbackOrders/Tables/CashbackOrdersTable.php` — bulk unlock (line 138) same treatment.
- `app/Filament/Resources/Users/UserResource.php` — adjust wallet (line 104) `recordProof()` + Throwable catch (adjust already catches domain types at :127).
- `app/Filament/Resources/Users/Schemas/UserForm.php` — EditUser password stays unconditional/always-password (explicit comment/assertion only).
- `app/Filament/Pages/ImportShopeeReport.php` + `resources/views/filament/pages/import-shopee-report.blade.php` — commit rewrite, staged snapshot, `finally` password clear, generic Throwable toasts, API dry-run wrap, `resetPreview` info toast (Task 5).
- `app/Filament/Resources/LegalDocuments/LegalDocumentResource.php` — publish/edit unexpected-Throwable → danger toast (keep abort guards).
- `app/Filament/Resources/PrivacyRequests/PrivacyRequestResource.php` — respond action try/catch.
- `app/Filament/Pages/AddLiveTagTools.php` — info toast on `retryBatchPending` no-batch guard; generic danger toast on unhandled batch exception.
- `app/Http/Controllers/AdminPasskeyController.php` — throttle `confirmPassword()` (line 230); Cloudflare toggle success toast; disable-logout flash-if-renders (verify in smoke).
- `app/Filament/Pages/ManageSettings.php` — `confirmSettingsAction` (line 109) + header send-test action (line 900) keep always-password copy trick; throttle wiring via `AdminStepUp` validation failures (full secret rework is Phase 3).

**Modify (Phase 3):**
- `app/Filament/Pages/ManageSettings.php` — `keyField()` replaces `credentialField()` (line 98); `persistSettings()` (line 946) merge-on-blank; repeater semantics; Resend two-group repeaters replace toggle-merge; per-secret clear suffix actions; status helpers; Telegram ops matrix (lines 546/608/651/725/779/895); probe hardening in `checkDataKey()` (line 492); delete `testShopeeDataApi()` (line 830) + allowlist entry (line 122) + dead blade block.
- `app/Services/TelegramBotService.php` — optional `?string $token` on `getMe()` (352), `setMyCommands()` (370), `getWebhookInfo()` (290), `sendMessage()` (194), `deleteWebhook()` (334), `setWebhook()` (306); `apiUrl()` (470) unchanged internally but logs redacted at call sites.
- `resources/views/filament/pages/manage-settings.blade.php` — remove dead `dataApiStatus` block (lines 27-70); telegram action buttons unchanged in shape.
- `resources/views/filament/partials/telegram-settings-actions.blade.php` — modal copy updated (register requires saved state wording).

**Modify (Phase 4):**
- `app/Providers/Filament/AdminPanelProvider.php` — disable built-in global search (vendor API gate); register record-search POST in `authenticatedRoutes` (precedent lines 52-61).
- `resources/views/filament/partials/command-palette.blade.php` — payload (icon/keywords/badge), Ctrl+K toggle-close, Home/End, per-admin `localStorage` recents keyed by admin ID, combined nav+record list, loading/empty/error rows.
- `public/filament-admin.css` — palette record-row + loading styles (lines 1134-1153 region; mtime-versioned asset, no build step).

**Modify (tests, owning phases):**
- `tests/Feature/FilamentAdminTest.php` — unlock test (line 530) gains password/grace steps; import workflow test (line 584) goes through modal action; Resend tests (lines 380/404) rewritten to masked-reload semantics.
- `tests/Feature/AdminIntegrationSettingsTest.php` — persist-on-test assertions (lines 143-191) rewritten to no-persist matrix.

---

### Task 1: Sidebar normalization (groups, sorts, icons, labels)

**Files:**
- Modify: `app/Providers/Filament/AdminPanelProvider.php:69-77`
- Modify: all files under `app/Filament/Resources/**/*.php` (Resource classes only) and `app/Filament/Pages/*.php`
- Test: `tests/Feature/AdminNavBadgeTest.php` (create)

**Interfaces:**
- Produces: the final sidebar tree exactly as the spec table; consumed by Task 2 (badge placement assumes groups) and Task 11 (palette payload reads group/label/icon from navigation).

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/AdminNavBadgeTest.php` asserting the rendered navigation structure via Filament's navigation builder (following the pattern of `test_admin_can_access_dashboard_all_pages_resources_and_vietqr_withdrawal_view` in `FilamentAdminTest.php:181` for acting as admin):

```php
public function test_sidebar_groups_and_order_match_spec(): void
{
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin, 'admin');

    $groups = collect(Filament::getNavigation())
        ->map(fn ($item) => [$item->getGroup(), $item->getLabel(), $item->getSort()])
        ->values();

    $this->assertSame([
        [null, 'Tổng quan', 0], // Dashboard ungrouped (vendor default label/sort — adjust assertion to actual vendor values observed, keep group null)
        ['Hoàn tiền & Đơn hàng', 'Đơn hoàn tiền', 1],
        ['Hoàn tiền & Đơn hàng', 'Import & Đồng bộ đơn', 2],
        ['Hoàn tiền & Đơn hàng', 'Lịch sử Import', 3],
        ['Tài chính', 'Lệnh rút tiền', 1],
        ['Tài chính', 'Sổ cái ví', 2],
        ['Thành viên', 'Người dùng', 1],
        ['Affiliate & Dữ liệu', 'Tài khoản Affiliate', 1],
        ['Affiliate & Dữ liệu', 'Lịch sử đổi link', 2],
        ['Affiliate & Dữ liệu', 'Công cụ AddLiveTag', 3],
        ['Nội dung', 'Bài viết', 1],
        ['Nội dung', 'Danh mục bài viết', 2],
        ['SEO & Phân tích', 'Thống kê tăng trưởng', 1],
        ['SEO & Phân tích', 'SEO Center', 2],
        ['SEO & Phân tích', 'Metadata SEO', 3],
        ['SEO & Phân tích', 'Redirect 301', 4],
        ['Pháp lý & quyền riêng tư', 'Tài liệu pháp lý', 1],
        ['Pháp lý & quyền riêng tư', 'Yêu cầu dữ liệu và khiếu nại', 2],
        ['Cấu hình hệ thống', 'Cài đặt hệ thống', 1],
        ['Cấu hình hệ thống', 'Bảo mật tài khoản', 2],
    ], $groups->all());
}
```

Plus assertions: every grouped item has a non-null icon; no group exceeds 4 items; the 5 resources missing labels (`ArticleCategory`, `LegalDocument`, `PrivacyRequest`, `SeoMetadata`, `SeoRedirect`) expose Vietnamese `$modelLabel`/`$pluralModelLabel` (assert via `::getModelLabel()` / `::getPluralModelLabel()`).

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test --compact tests/Feature/AdminNavBadgeTest.php --filter=test_sidebar_groups_and_order_match_spec`
Expected: FAIL — group order/labels/sorts differ (SEO group still combined, sorts null).

- [ ] **Step 3: Normalize provider + every nav item**

- `AdminPanelProvider.php:69-77`: replace the 7 group strings with the 8 from the spec table, in table order.
- For each of the 19 items set `$navigationGroup`, `$navigationSort` (1-based within group, per Step 1), `$navigationIcon`, `$navigationLabel` per the spec table. Renames: group `SEO & Nội dung` → split into `Nội dung` (Bài viết, Danh mục bài viết) and `SEO & Phân tích` (Thống kê tăng trưởng, SEO Center, Metadata SEO, Redirect 301); `Analytics` label → `Thống kê tăng trưởng`; `Metadata` label → `Metadata SEO`; `AdminPasskeys` label → `Bảo mật tài khoản` (= page title).
- Icon fixes: `AdminPasskeys` gains an icon (e.g. `Heroicon::OutlinedKey` or `OutlinedShieldCheck` — pick one not used by adjacent Cấu hình items); de-duplicate `document-text` between `LegalDocumentResource.php:28` and `SeoMetadataResource.php:27` (keep on LegalDocuments, change SeoMetadata to e.g. `Heroicon::OutlinedTag`).
- Add `$modelLabel`/`$pluralModelLabel` (Vietnamese, mirroring existing resources' pattern of `modelLabel = pluralModelLabel = nav label` where already the convention) to: `ArticleCategoryResource`, `LegalDocumentResource`, `PrivacyRequestResource`, `SeoMetadataResource`, `SeoRedirectResource`. Copy the nav-label string from the spec table.
- Dashboard: leave vendor default untouched (ungrouped, on top). Do not create a Dashboard override.

- [ ] **Step 4: Run test to verify it passes**

Run: `php artisan test --compact tests/Feature/AdminNavBadgeTest.php`
Expected: PASS.

- [ ] **Step 5: Pint + commit**

```bash
vendor/bin/pint --format agent --dirty
git add app/Providers/Filament/AdminPanelProvider.php app/Filament/Resources app/Filament/Pages tests/Feature/AdminNavBadgeTest.php
git commit -m "feat(admin): normalize sidebar groups, sorts, icons and Vietnamese labels"
```

---

### Task 2: Privacy + Cashback navigation badges

**Files:**
- Modify: `app/Filament/Resources/PrivacyRequests/PrivacyRequestResource.php`
- Modify: `app/Filament/Resources/CashbackOrders/CashbackOrderResource.php:62-74` (no clawback badge — verify ready badge stays `info`)
- Test: `tests/Feature/AdminNavBadgeTest.php` (append)

**Interfaces:**
- Consumes: Task 1 sidebar. Produces: `PrivacyRequestResource::getNavigationBadge(): ?string` and `::getNavigationBadgeColor(): ?string` — Task 11 palette payload calls `getNavigationBadge()`; Task 1 test file asserts them.

- [ ] **Step 1: Vendor prototype gate (do first, 10 min)**

`vendor/` is absent in the authoring worktree. In the implementation environment, check the installed Filament 5.12.5 `Resource`/`NavigationItem` classes: does `getNavigationBadgeColor()` support a dynamic (per-request computed) return, or is it effectively static? Existing code returns a static string (`WithdrawalResource.php:71`, `CashbackOrderResource.php:71`).

Decision rule (from spec): if dynamic colour is supported → implement danger-on-overdue. If not → static `warning`, overdue still counted in the open number. Record which branch was taken in the commit message.

- [ ] **Step 2: Write the failing test**

Append to `AdminNavBadgeTest`:

```php
public function test_privacy_badge_counts_open_requests_and_flags_overdue(): void
{
    [$open, $overdue] = [PrivacyRequest::factory()->count(2)->create(['status' => 'reviewing']),
        PrivacyRequest::factory()->create(['status' => 'received', 'response_due_at' => now()->subDay()])];
    PrivacyRequest::factory()->create(['status' => 'responded']);

    $this->actingAs(User::factory()->admin()->create(), 'admin');

    $this->assertSame('3', PrivacyRequestResource::getNavigationBadge());
    // Dynamic-colour branch: assertSame('danger', PrivacyRequestResource::getNavigationBadgeColor());
    // Static fallback branch: assertSame('warning', PrivacyRequestResource::getNavigationBadgeColor());
}

public function test_privacy_badge_hidden_when_no_open_requests(): void
{
    PrivacyRequest::factory()->create(['status' => 'responded']);
    $this->assertNull(PrivacyRequestResource::getNavigationBadge());
}

public function test_cashback_badge_counts_ready_only_never_clawback(): void
{
    CashbackOrder::factory()->count(2)->create(['payout_status' => CashbackOrder::PAYOUT_READY]);
    CashbackOrder::factory()->create(['payout_status' => CashbackOrder::PAYOUT_CLAWBACK, 'has_clawback' => true]);

    $this->assertSame('2', CashbackOrderResource::getNavigationBadge());
    $this->assertSame('info', CashbackOrderResource::getNavigationBadgeColor());
}
```

(Adjust factory states to the factories that actually exist; if a factory state for privacy statuses doesn't exist, set attributes directly as shown.)

- [ ] **Step 3: Run test to verify it fails**

Run: `php artisan test --compact tests/Feature/AdminNavBadgeTest.php --filter=badge`
Expected: FAIL — privacy badge methods absent (returns null), clawback assertion may already pass (documents intent).

- [ ] **Step 4: Implement badges**

In `PrivacyRequestResource`:

```php
public static function getNavigationBadge(): ?string
{
    $open = PrivacyRequest::query()
        ->whereIn('status', ['received', 'reviewing'])
        ->count();

    return $open > 0 ? (string) $open : null;
}

public static function getNavigationBadgeColor(): ?string
{
    // Dynamic branch (if vendor-gated in Step 1):
    $overdue = PrivacyRequest::query()
        ->whereIn('status', ['received', 'reviewing'])
        ->where('response_due_at', '<', now())
        ->exists();

    return $overdue ? 'danger' : 'warning';
    // Static fallback branch:
    // return 'warning';
}
```

One aggregate preferred if cheap: `selectRaw("SUM(CASE WHEN status IN ('received','reviewing') THEN 1 ELSE 0 END) as open_count, SUM(CASE WHEN status IN ('received','reviewing') AND response_due_at < ? THEN 1 ELSE 0 END) as overdue_count", [now()])` — use this if both values are needed (dynamic branch); the two-query form is acceptable otherwise (tiny table, no index — accepted in spec).

CashbackOrders: no code change expected; the test pins `ready`-only. If the existing badge query differs, align to `PAYOUT_READY` count.

- [ ] **Step 5: Run test + commit**

Run: `php artisan test --compact tests/Feature/AdminNavBadgeTest.php && vendor/bin/pint --format agent --dirty`
Expected: PASS.

```bash
git add app/Filament/Resources/PrivacyRequests/PrivacyRequestResource.php app/Filament/Resources/CashbackOrders/CashbackOrderResource.php tests/Feature/AdminNavBadgeTest.php
git commit -m "feat(admin): add privacy queue badge, pin cashback badge to ready-only"
```

---

### Task 3: Step-up grace proof, throttle, audit (Phase 2a)

**Files:**
- Modify: `app/Filament/Auth/AdminStepUp.php` (19 lines today)
- Modify: `app/Filament/Auth/AdminLogin.php` (password login records grace — find the success path next to `AdminSessionSecurity::record()` usage)
- Test: `tests/Feature/AdminStepUpGraceTest.php` (create)

**Interfaces:**
- Produces (consumed by Tasks 4, 5, 6, 8):
  - `AdminStepUp::passwordField(bool $graceEligible = false): TextInput` — when `$graceEligible` and proof fresh: not required, `current_password:admin` rule skipped, hidden with "Đã xác thực gần đây" notice helper. Default (always-password) behaviour identical to today except throttle hook (below).
  - `AdminStepUp::hasFreshProof(User $user): bool` — same ID, `hash_equals(sha256(password-hash))`, issued <10 min ago, and login proof (`admin.authentication.expires`) still valid; expired/wrong proof cleared lazily by this reader.
  - `AdminStepUp::recordProof(User $user): void` — writes session key `admin.step_up` = `['id' =>…, 'password' => sha256…, 'issued_at' => ts]`; regenerates session ID on first write (`session()->regenerate()` guarded to call once when no proof existed); audits `Log::notice('admin.step_up.success', ['admin_id' => …])` (no values).
  - `AdminStepUp::clearProof(): void`.
  - `AdminStepUp::throttleKey(User $user, string $ip): string` (`admin-step-up:{adminId}:{ip}`), `AdminStepUp::assertNotThrottled(User $user, string $ip): void` (throws `ValidationException` generic message at 5 fails/15min), `AdminStepUp::recordFailure(User $user, string $ip): void`, `AdminStepUp::clearFailures(User $user, string $ip): void` — shared by the Filament field path (this task) and `AdminPasskeyController::confirmPassword()` (Task 4). Failure-recording hookup (field validation hooks vs funnel calls) is decided at the Step 1 vendor gate.

- [ ] **Step 1: Vendor gate**

Verify in installed vendor: (a) `TextInput::required(fn…)`, `->rules(fn…)`, `->visible(fn…)` closures evaluate at validation time with access to current auth user/session; (b) BulkAction `schema()` accepts form components (needed Task 4); (c) `AdminLogin` success hook point. If (a) fails for any host, that host drops to always-password in Task 4 — do not invent a weaker check.

- [ ] **Step 2: Write the failing tests**

In `AdminStepUpGraceTest`, use `livewire()` against an existing grace-eligible host after Task 4 lands? No — test the mechanism host-independently where possible, plus one integration host (withdrawal approve, the simplest existing schema-modal host):

```php
public function test_correct_password_writes_proof_and_second_action_skips_password(): void
{
    $admin = User::factory()->admin()->create();
    $withdrawal = Withdrawal::factory()->pending()->create();
    $this->actingAs($admin, 'admin');
    session(['admin.authentication' => [...valid proof array mirroring AdminSessionSecurity::record...]]);

    // First approve WITH password (existing test pattern in FilamentAdminTest:463).
    livewire(WithdrawalResource::class) // or mounted table action per existing test style
        ->callTableAction('approve', $withdrawal, data: ['confirmation_password' => 'password', /* existing approve fields */])
        ->assertHasNoFormErrors();

    $this->assertTrue(AdminStepUp::hasFreshProof($admin));

    // Second approve WITHOUT password field data — must pass validation.
    $second = Withdrawal::factory()->pending()->create();
    livewire(...)
        ->callTableAction('approve', $second, data: [/* approve fields, no confirmation_password */])
        ->assertHasNoFormErrors();
}

public function test_wrong_password_writes_no_proof_and_does_not_clear_existing_proof(): void { /* … */ }
public function test_passkey_login_does_not_write_grace_proof(): void { /* simulate passkey login path from AdminPasskeyTest, assert hasFreshProof false */ }
public function test_expired_proof_is_cleared_and_password_required_again(): void { /* travel(11)->minutes() */ }
public function test_sixth_failed_password_is_throttled(): void { /* 5 wrong attempts, 6th blocked with throttle message even with correct password reset-counter behaviour per spec */ }
public function test_proof_from_other_admin_is_rejected_and_cleared(): void { /* seed session proof for admin A, act as admin B */ }
```

Match the existing test styles in `FilamentAdminTest.php` (lines 377-475 show the wrong-password-blocks-action pattern) for `callTableAction` vs `callAction` shapes actually in use. Session proof seeding: reuse the helper the existing tests use to satisfy `AdminSessionSecurity`, if one exists; otherwise set `admin.authentication` directly with the same shape `record()` writes.

- [ ] **Step 3: Run tests to verify they fail**

Run: `php artisan test --compact tests/Feature/AdminStepUpGraceTest.php`
Expected: FAIL — `hasFreshProof`/`recordProof` undefined; second approve requires password.

- [ ] **Step 4: Implement AdminStepUp grace API**

Rewrite `AdminStepUp` keeping today's default output identical (`current_password:admin`, `dehydrated(false)`, `autocomplete=current-password`, maxLength 4096):

```php
public static function passwordField(bool $graceEligible = false): TextInput
{
    $field = TextInput::make('confirmation_password')
        ->label('Mật khẩu quản trị hiện tại')
        ->password()
        ->autocomplete('current-password')
        ->maxLength(4096)
        ->dehydrated(false);

    if (! $graceEligible) {
        return $field->required()->rule('current_password:admin');
    }

    return $field
        ->visible(fn (): bool => ! AdminStepUp::hasFreshProof(auth()->user()))
        ->required(fn (): bool => ! AdminStepUp::hasFreshProof(auth()->user()))
        ->rules(fn (): array => AdminStepUp::hasFreshProof(auth()->user())
            ? []
            : ['current_password:admin'])
        ->helperText(fn (): ?string => AdminStepUp::hasFreshProof(auth()->user())
            ? 'Đã xác thực gần đây — không cần nhập lại mật khẩu.'
            : null);
}
```

Plus `hasFreshProof()` / `recordProof()` / `clearProof()` / session key `admin.step_up` exactly per Interfaces above. `recordProof()` first-write session regeneration: `if (! session()->has('admin.step_up')) { session()->regenerate(); }` before `put` — note: regenerating migrates session data, so write after regenerate.

Throttle: add `RateLimiter` integration — on validation failure of the `current_password` rule record the failure; the clean vendor-supported hook is preferred (Step 1 gate: check `afterValidation`/`failedValidation` on fields, or a form-level failure callback). Fallback shape decided in Step 1 and documented in the commit: check `RateLimiter::tooManyAttempts($key, 5)` in a `beforeValidation` closure throwing `ValidationException::withMessages(['confirmation_password' => 'Quá nhiều lần nhập sai. Vui lòng thử lại sau 15 phút.'])`, and increment on failure at each action funnel (Task 4 calls `AdminStepUp::recordFailure($user)` in the catch/validation-error path only where the funnel can observe it — if no funnel can observe failures at the field level, throttle enforcement moves to a Livewire `updated` hook on the page/resource class: check `RateLimiter` inside `updated($property)` when `$property === 'mountedActions.….confirmation_password'`… — this fallback is ugly; prefer the field-hook branch and stop-and-report if neither works).

Password-login grace write: in `AdminLogin` success path (same place `AdminSessionSecurity::record()` is called, `FilamentAdminTest:83` covers the flow), add `AdminStepUp::recordProof($user)` — password entry just proved the password. Passkey login (`AdminPasskeyController:62` area) must NOT call it.

Audit logging: `Log::notice('admin.step_up.success', ['admin_id' => $user->getKey()])` in `recordProof()`; failure log in the throttle failure path. Never log `$data`/values.

- [ ] **Step 5: Run tests + existing admin tests**

Run: `php artisan test --compact tests/Feature/AdminStepUpGraceTest.php tests/Feature/FilamentAdminTest.php tests/Feature/AdminPasskeyTest.php`
Expected: PASS (existing tests unchanged — grace defaults off, always-password behaviour preserved).

- [ ] **Step 6: Pint + commit**

```bash
vendor/bin/pint --format agent --dirty
git add app/Filament/Auth/AdminStepUp.php app/Filament/Auth/AdminLogin.php tests/Feature/AdminStepUpGraceTest.php
git commit -m "feat(admin): add 10-minute step-up grace proof with throttle and audit"
```

---

### Task 4: Tier S/C wiring on existing money actions (Phase 2b, part 1)

**Files:**
- Modify: `app/Filament/Resources/Withdrawals/WithdrawalResource.php` (approve :98-107, VietQR :120, reject :142-171, `handleApprove()` :173)
- Modify: `app/Filament/Resources/CashbackOrders/CashbackOrderResource.php` (unlock :86-123, review attribution :125-145)
- Modify: `app/Filament/Resources/CashbackOrders/Tables/CashbackOrdersTable.php` (bulk unlock :129-158)
- Modify: `app/Filament/Resources/Users/UserResource.php` (adjust wallet :69-135)
- Modify: `app/Filament/Resources/LegalDocuments/LegalDocumentResource.php` (publish :65-76, edit using :53-64)
- Modify: `app/Filament/Resources/PrivacyRequests/PrivacyRequestResource.php` (respond :44-61)
- Modify: `app/Filament/Pages/AddLiveTagTools.php` (retry guard :228-230, batch exception :209)
- Modify: `app/Http/Controllers/AdminPasskeyController.php` (Cloudflare toggle :187-207, `confirmPassword()` :230-236 throttle)
- Test: `tests/Feature/AdminSensitiveActionsTest.php` (create); update `tests/Feature/FilamentAdminTest.php:463,530` (withdrawal + unlock flows gain password/grace steps)

**Interfaces:**
- Consumes: Task 3 `AdminStepUp::passwordField(graceEligible:)`, `::recordProof(User)`.
- Produces: every listed action at its spec tier. Unlock actions become grace-eligible hosts proving the Task 3 mechanism end-to-end (single + bulk).

- [ ] **Step 1: Write failing tests**

In `AdminSensitiveActionsTest` (mirror existing call styles from `FilamentAdminTest:463-530`):

```php
test_unlock_without_password_is_blocked_and_with_password_succeeds_and_writes_grace()
// callAction('unlockOrder', $readyOrder, data: []) -> assertHasFormErrors(['confirmation_password'])
// callAction('unlockOrder', $readyOrder, data: ['confirmation_password' => 'password']) -> assertHasNoFormErrors + AdminStepUp::hasFreshProof($admin)
// second unlock without password passes (grace)

test_bulk_unlock_requires_password()          // same three-step shape via callTableBulkAction
test_unlock_unexpected_throwable_shows_generic_danger_toast()  // mock service to throw RuntimeException('db secret detail'); assert notification danger + message does NOT contain 'db secret detail'
test_withdrawal_reject_success_toast_is_success_not_warning() // assert notification type
test_legal_publish_unexpected_throwable_shows_danger_toast_but_guards_still_abort() // published record -> 409 path unchanged; service throwing RuntimeException -> danger toast
test_privacy_respond_validation_error_shows_danger_toast()     // model ValidationException -> danger notification, no exception bubble
test_cloudflare_toggle_sends_success_notification()            // controller test via HTTP as in AdminPasskeyTest patterns
test_addlivetag_retry_without_batch_shows_info_toast()         // no exception, info notification asserted
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --compact tests/Feature/AdminSensitiveActionsTest.php`
Expected: FAIL — unlock has no password field today; toasts missing.

- [ ] **Step 3: Wire each action**

Pattern per grace-eligible action (example = single unlock in `CashbackOrderResource.php`):

```php
Action::make('unlockOrder')
    ->requiresConfirmation()
    ->modalHeading('…') // existing copy kept
    ->modalDescription('…') // existing copy kept
    ->schema([AdminStepUp::passwordField(graceEligible: true)]) // ADD — check existing schema shape first; unlock today has no schema
    ->action(function (CashbackOrder $record, array $data): void {
        try {
            AdminStepUp::recordProof(auth()->user());
            // …existing body…
        } catch (DomainException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();
        } catch (Throwable $e) {
            report($e);
            Notification::make()->title('Không thể mở khoá đơn. Vui lòng thử lại sau.')->danger()->send();
        }
    })
```

Apply per table:
- **Withdrawal approve/VietQR**: existing schema keeps `AdminStepUp::passwordField(graceEligible: true)`; `handleApprove()` (:173) gains `recordProof()` as first line after validation (funnel covers both approve paths); add generic `Throwable` catch beside the `DomainException` catch (:187).
- **Withdrawal reject**: same field change; toast `->warning()` (:161) → `->success()`; `Throwable` catch beside :163.
- **Cashback unlock single**: as pattern above; existing `warning` when not-ready stays.
- **Cashback bulk unlock** (`CashbackOrdersTable.php:138`): `->schema([AdminStepUp::passwordField(graceEligible: true)])` on the `BulkAction`; `recordProof()` first line in closure; try/catch (none today).
- **Review attribution** (:137): field → `graceEligible: true`; `recordProof()` first line; add `Throwable` catch beside `DomainException` (:141).
- **Adjust wallet** (`UserResource.php:104`): field → `graceEligible: true`; `recordProof()` first line; add `Throwable` catch beside :127 (currently catches `Domain|InvalidArgument`).
- **Legal publish** (:68): keep `abort_unless`/`abort_if` guards; wrap body: `catch (Throwable) → report + generic danger toast`. Same for edit `using()` aborts (:55,59) — wrap the callback body, keep the 409 for published.
- **Privacy respond** (:58): wrap in try/catch — `ValidationException $e → danger toast with first message`, `Throwable → report + generic danger toast`.
- **AddLiveTagTools**: `retryBatchPending` no-batch guard (:228-230) → `Notification::make()->title('Chưa có batch nào để thử lại.')->info()->send()` then return; wrap `getProductDataBatch` call (:209) — today only affiliate-resolve is wrapped (:194-199) — add `Throwable → danger generic toast` (keep existing affiliate `Throwable` swallow at :197-199 but convert to danger toast instead of silent: check current shape first; spec says "danger generic toast on unhandled batch exception" — the affiliate swallow should also toast danger, not pass silently).
- **AdminPasskeyController**: `confirmPassword()` (:230) gains the same `RateLimiter` 5/15min check + audit log (share logic with Task 3 via `AdminStepUp::assertNotThrottled`/`recordFailure` if the controller can call them with the current user — design: `AdminStepUp::throttleKey(User $user, string $ip): string` + `recordFailure()`/`clearFailures()` reused); Cloudflare toggle success branch adds a success `Notification`/flash consistent with the controller's existing response style (check how register's toast at :109 is delivered — mirror it); disable-logout path (:174-180): after `invalidate()`, flash `'passkeyDisabled' => true` on the fresh session and verify in smoke test whether the login page renders flashes — if Filament login doesn't render custom flashes, commit the flash anyway (harmless) and record in commit message that the redirect is the signal.

EditUser (`UserForm.php:65`): NO `graceEligible` — stays always-password. Add a one-line comment `// Always-password per spec: grace must never cover privileged user edits.` above the field.

- [ ] **Step 4: Update existing tests that encode old behaviour**

`FilamentAdminTest::test_withdrawal_resource_approve_and_reject_actions_work_via_wallet_service` (:463) and `test_cashback_order_resource_unlock_record_and_bulk_actions` (:530): add `confirmation_password` to action data where the existing flow already supplies it (withdrawal), add it for unlock; where the test calls unlock twice, second call omits password (grace). Keep all status/balance assertions.

- [ ] **Step 5: Run tests + commit**

Run: `php artisan test --compact tests/Feature/AdminSensitiveActionsTest.php tests/Feature/FilamentAdminTest.php && vendor/bin/pint --format agent --dirty`
Expected: PASS.

```bash
git add app/Filament/Resources/Withdrawals app/Filament/Resources/CashbackOrders app/Filament/Resources/Users app/Filament/Resources/LegalDocuments app/Filament/Resources/PrivacyRequests app/Filament/Pages/AddLiveTagTools.php app/Http/Controllers/AdminPasskeyController.php tests/Feature/AdminSensitiveActionsTest.php tests/Feature/FilamentAdminTest.php
git commit -m "feat(admin): confirmation + password step-up on unlock and hardened toasts on money actions"
```

---

### Task 5: Import commit rewrite with server-side staged snapshot (Phase 2b, part 2)

**Files:**
- Modify: `app/Filament/Pages/ImportShopeeReport.php` (props :48-91, `runDryRun()` :134, `runApiSyncDryRun()` :227, `canCommit()` :283, `commitImport()` :304, `resetPreview()` :372, `resetStagedState()` :436)
- Modify: `resources/views/filament/pages/import-shopee-report.blade.php` (password input + `wire:confirm` :304-319)
- Test: `tests/Feature/AdminSensitiveActionsTest.php` (append); update `FilamentAdminTest::test_import_shopee_report_page_dry_run_then_commit_workflow` (:584)

**Interfaces:**
- Consumes: Task 3 `AdminStepUp` (grace-eligible host); Task 4 toast pattern.
- Produces: `commitImportAction(): Action` (Filament action with schema `[AdminStepUp::passwordField(graceEligible: true)]`, confirmation heading/description stating preview counts); session snapshot key `admin.import_snapshot` = `['path' => stagedRelativePath, 'filters' => stagedApiFilters, 'hash' => sha256(serialize([path, filters, preview]))]` written at dry-run success; `commitImport()` public method replaced by the action closure which re-verifies snapshot + re-runs `canCommit()` + checks proof internally before any mutation.

- [ ] **Step 1: Write failing tests**

```php
test_commit_without_password_is_blocked()                       // mount action, empty data -> form error confirmation_password
test_commit_with_password_succeeds_and_snapshot_matches_preview()
test_commit_refuses_when_staged_props_tampered_after_dry_run() // dry-run, then mutate public props stagedRelativePath/stagedApiFilters via set(), commit -> refused (danger toast / action error), no batch created
test_commit_clears_password_state()                             // after attempt (success AND failure), no password remains in component state/session snapshot for password
test_api_dry_run_throwable_shows_generic_danger_toast()         // mock sync service throwing RuntimeException with secret-looking message; assert generic copy, no leak
test_reset_preview_shows_info_toast()
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --compact tests/Feature/AdminSensitiveActionsTest.php --filter=import`
Expected: FAIL — no modal action exists; tamper test commits successfully today.

- [ ] **Step 3: Implement**

- Dry-run success (both `runDryRun()` :134 and `runApiSyncDryRun()` :227 paths): after preview built, write snapshot:
  ```php
  session(['admin.import_snapshot' => [
      'path' => $this->stagedRelativePath,
      'filters' => $this->stagedApiFilters,
      'hash' => hash('sha256', json_encode([$this->stagedRelativePath, $this->stagedApiFilters, $this->preview])),
  ]]);
  ```
  (For API sync, path may be null — hash covers what exists; snapshot still written.)
- Replace `commitImport()` + blade `wire:confirm`/raw password input with a Filament `Action` (header action or form action per page's existing action mounts — follow how `ManageSettings::confirmSettingsAction` is mounted from blade via `mountAction`):
  ```php
  public function commitImportAction(): Action
  {
      return Action::make('commitImport')
          ->label('Xác nhận ghi dữ liệu') // match page's existing button copy
          ->requiresConfirmation()
          ->modalHeading('Ghi dữ liệu đã xem trước?')
          ->modalDescription('Dữ liệu ghi sẽ là đúng bản xem trước. Mọi thay đổi so với bản xem trước sẽ bị từ chối.')
          ->schema([AdminStepUp::passwordField(graceEligible: true)])
          ->action(function (array $data): void {
              try {
                  $this->performCommit(); // extracted body of today's commitImport minus Hash::check
              } finally {
                  $this->commitConfirmationPassword = ''; // if prop retained during transition; delete prop once blade no longer binds it
              }
          });
  }
  ```
- `performCommit()` guards, in order: (1) `AdminStepUp::hasFreshProof(auth()->user())` OR password was validated just now — record proof first line; if neither, abort with danger toast (defence in depth: the public method must be safe even if invoked directly); (2) `$this->canCommit()` re-run; (3) snapshot exists and `hash_equals(snapshot.hash, hash('sha256', json_encode([$this->stagedRelativePath, $this->stagedApiFilters, $this->preview])))` and snapshot path/filters equal current props — mismatch → danger toast `Dữ liệu đã thay đổi so với bản xem trước. Vui lòng chạy xem trước lại.` + return, nothing committed; (4) existing commit body with `Throwable` → `report()` + generic danger toast (both file and API paths; remove the `$e->getMessage()` leak at :366).
- Delete `public string $commitConfirmationPassword` (:91) and the blade password input + `wire:confirm` (:304-319); blade commit button becomes `wire:click="mountAction('commitImport')"` (mirror `manage-settings.blade.php` pattern).
- `runApiSyncDryRun()` (:227): wrap service call `Throwable` → `report()` + generic danger toast (today unguarded at :242).
- `resetPreview()` (:372): add info toast `Đã xoá bản xem trước.`; also clear `admin.import_snapshot` in `resetStagedState()` (:436).

- [ ] **Step 4: Update existing import workflow test**

`FilamentAdminTest:584` calls `commitImport` directly — rewrite to: dry-run → `callAction('commitImport', data: ['confirmation_password' => …])` → existing batch/assertions unchanged.

- [ ] **Step 5: Run tests + commit**

Run: `php artisan test --compact tests/Feature/AdminSensitiveActionsTest.php tests/Feature/FilamentAdminTest.php && vendor/bin/pint --format agent --dirty`
Expected: PASS.

```bash
git add app/Filament/Pages/ImportShopeeReport.php resources/views/filament/pages/import-shopee-report.blade.php tests/Feature/AdminSensitiveActionsTest.php tests/Feature/FilamentAdminTest.php
git commit -m "feat(admin): import commit via step-up modal with server-side staged snapshot"
```

---

### Task 6: ManageSettings always-password confirmation (Phase 2b, part 3)

**Files:**
- Modify: `app/Filament/Pages/ManageSettings.php` (`confirmSettingsAction()` :109-130, inline step-up section :432-437, header test-send :895-942)
- Test: `tests/Feature/AdminSensitiveActionsTest.php` (append)

**Interfaces:**
- Consumes: Task 3 `AdminStepUp` (always-password branch + throttle). This task is deliberately small: Phase 3 owns the secret-field ops redesign; this task only guarantees the confirmation path stays always-password and throttled, and that grace proof is never written/consumed here.

- [ ] **Step 1: Write failing tests**

```php
test_settings_save_rejects_grace_proof_without_password()
// seed fresh grace proof in session; submit confirmSettingsAction('save') with empty data -> form error on confirmation_password
test_settings_save_throttled_after_five_wrong_passwords() // via Task 3 limiter
test_settings_save_does_not_consume_or_refresh_grace_proof() // proof issued_at unchanged after a password save (password save does NOT call recordProof — always-password path)
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --compact tests/Feature/AdminSensitiveActionsTest.php --filter=settings_save`
Expected: FAIL on throttle/grace-isolation assertions (grace proof doesn't exist yet as a concept at these call sites; the save today accepts the modal password without throttle).

- [ ] **Step 3: Implement**

- `confirmSettingsAction()` (:119): schema stays `AdminStepUp::passwordField()` (default = always-password, `graceEligible: false`). Add `AdminStepUp::assertNotThrottled(auth()->user())` as first line of the action closure; on validation failure the Task 3 field hook records the failure. Do NOT call `recordProof()` anywhere in this page (settings ops are always-password; a password entry here must not mint grace usable on money ops — spec: grace written only by grace-eligible funnels and password login).
- Header send-test action (:900): same treatment (already `dehydrated(true)` copy trick — keep; Phase 3 removes its persist-first).
- Inline step-up section (:436): keep as the always-password field for the main form save path; ensure it never renders grace state (default branch). Add comment: `// Always-password: settings changes never use grace (spec).`

- [ ] **Step 4: Run tests + commit**

Run: `php artisan test --compact tests/Feature/AdminSensitiveActionsTest.php tests/Feature/FilamentAdminTest.php tests/Feature/AdminIntegrationSettingsTest.php && vendor/bin/pint --format agent --dirty`
Expected: PASS (existing persist-on-test behaviour still intact until Task 9 — `AdminIntegrationSettingsTest` telegram persist assertions are Task 9's to rewrite, not this task's).

```bash
git add app/Filament/Pages/ManageSettings.php tests/Feature/AdminSensitiveActionsTest.php
git commit -m "feat(admin): settings confirmation stays always-password and throttled"
```

---

### Task 7: keyField standard + blank-keep merge + repeater semantics (Phase 3, part 1)

**Files:**
- Modify: `app/Filament/Pages/ManageSettings.php` (`credentialField()` :98-107, field call sites :177,:190,:300,:324,:332-342,:394,:405, `persistSettings()` :946-991, `fillFormFromSetting()` :1022-1058)
- Test: `tests/Feature/AdminSecretFieldsTest.php` (create)

**Interfaces:**
- Produces (consumed by Tasks 8, 9):
  - `private static function keyField(string $name, ?string $label = null): TextInput` — `password()->revealable()->copyable()->autocomplete('off')`, NO `x-init` auto-reveal. Replaces `credentialField()` at all call sites; `credentialField()` deleted.
  - `private static function secretStatus(string $field): string` — returns one of the spec's three status strings for singleton fields with an `effective*()` accessor; Resend/AccessTrade variants per spec (Task 8).
  - `persistSettings()` merge rule: for the 6 singleton secrets (`telegram_bot_token`, `telegram_webhook_secret`, `google_client_secret`, `shopee_open_api_secret`, `shopee_data_api_key`, `accesstrade_api_token`), a blank submitted value unsets the key from the fill map (DB value survives); non-secrets unchanged.

- [ ] **Step 1: Write failing tests**

```php
test_saved_keys_render_masked_not_auto_revealed()
// save a telegram token via settings page flow (mirror FilamentAdminTest:346 pattern), GET page, assertDontSee('isPasswordRevealed') and the token input renders type=password without the plaintext token appearing as a revealed value attribute pattern used today — assert response HTML contains no 'x-init' reveal for the field. (AssertDontSee($token) is WRONG here: masked inputs still carry value= in Livewire snapshot; assert on the x-init string + type=password instead.)

test_blank_singleton_secret_keeps_stored_value_on_save()
// seed AppSetting with telegram_bot_token; submit settings save with token field blank (all else filled validly); assert DB token unchanged

test_blank_non_secret_field_still_clears_to_null()
// pick a plain URL/text field in persistSettings map; blank submit -> null in DB

test_extra_addlivetag_keys_blank_rows_dropped_and_empty_list_clears()
test_telegram_token_can_be_revealed_and_copied_in_rendered_form() // assert revealable/copyable suffixes present in HTML (fi-icon-btn / copy classes per Filament render) — keep assertion loose: presence of reveal toggle markup for the field name
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --compact tests/Feature/AdminSecretFieldsTest.php`
Expected: FAIL — `x-init isPasswordRevealed=true` present (`ManageSettings.php:103`); blank token currently stores `null` (`persistSettings():966-977`).

- [ ] **Step 3: Implement keyField + merge semantics**

- Replace `credentialField()` (:98-107):
  ```php
  private static function keyField(string $name, ?string $label = null): TextInput
  {
      return TextInput::make($name)
          ->label($label ?? self::secretLabel($name)) // keep today's labels at call sites instead: pass label explicitly where credentialField call sites set one — inspect each site (:177,:190,:300,:324,:394,:405) and preserve exact current labels
          ->password()
          ->revealable()
          ->copyable()
          ->autocomplete('off');
  }
  ```
  (Simplest faithful form: `keyField(string $name)` + `->label(...)` chained at call sites exactly as today. Decide by inspecting call sites; preserve labels verbatim.)
- Remove `->extraAttributes(['x-init' => 'isPasswordRevealed = true'])` (or equivalent at :103) — grep confirms zero `isPasswordRevealed` left in `app/` + `resources/views/filament/`.
- `persistSettings()` (:966-977): before fill, for each of the 6 singleton secrets, if submitted value is blank (`blank($value)`) remove it from the data array being filled:
  ```php
  $secretFields = ['telegram_bot_token', 'telegram_webhook_secret', 'google_client_secret', 'shopee_open_api_secret', 'shopee_data_api_key', 'accesstrade_api_token'];
  foreach ($secretFields as $f) {
      if (blank($data[$f] ?? null)) { unset($data[$f]); }
  }
  ```
  Apply to the exact array that feeds `->fill([...])` — inspect current shape (:960-991) and adapt; non-secret keys untouched.
- Extra-keys repeater (:332-342): drop `required()` on the inner `simple(credentialField('key'))` field (today `required()` at :337 makes blank rows validation-error before persist); in persist, filter blank rows before dedupe/write (existing dedupe at :980 stays, after filtering); empty list → stores `null`/empty per current shape (keep current empty representation, test pins behaviour).
- `fillFormFromSetting()` (:1022-1058): unchanged for singles (values already reload; now masked by `keyField`).

- [ ] **Step 4: Run tests + commit**

Run: `php artisan test --compact tests/Feature/AdminSecretFieldsTest.php tests/Feature/AdminIntegrationSettingsTest.php && vendor/bin/pint --format agent --dirty`
Expected: PASS. (`AdminIntegrationSettingsTest` telegram persist-on-test assertions still pass — ops unchanged until Task 9.)

```bash
git add app/Filament/Pages/ManageSettings.php tests/Feature/AdminSecretFieldsTest.php
git commit -m "feat(admin): unify secret fields behind keyField with blank-keep merge"
```

---

### Task 8: Explicit secret clear actions + status helpers + Resend two-group unification (Phase 3, part 2)

**Files:**
- Modify: `app/Filament/Pages/ManageSettings.php` (suffix actions region :196-208 webhook generate precedent, Resend fields :419-462, `persistSettings()` Resend merge :992-1016, toggle :425-428)
- Modify: `app/Models/AppSetting.php` (only if a `clearSecret(string $field)` helper belongs there — prefer keeping in page; check existing `effective*()` accessors :156-334 for status computation reuse)
- Test: `tests/Feature/AdminSecretFieldsTest.php` (append); rewrite `FilamentAdminTest` Resend tests (:380 `test_admin_can_add_resend_keys_without_revealing_stored_keys`, :404 clear test)

**Interfaces:**
- Produces: per-singleton-secret clear suffix action `clear{Field}Action` pattern (one builder `private function clearSecretAction(string $field): Action`); Resend fields as two `Repeater`s bound to `resend_api_keys.primary` / `resend_api_keys.backup`, rows built with `keyField('key')`, persist replaces per group (no merge, no toggle), dedupe per group, cap 5 total enforced in persist (existing cap logic :1010-1013 preserved, applied to replaced data).

- [ ] **Step 1: Write failing tests**

```php
test_clear_secret_requires_password_and_removes_db_value_but_env_fallback_res_exposed_in_consequence()
// seed DB token + env fallback present (config(['services.telegram.bot_token' => 'env-token']) per effective accessor source — check AppSetting effective method for the exact config key)
// call clear action with wrong password -> DB unchanged
// call with correct password -> DB null; effective token now resolves to env value
// consequence copy: assert the action's modal description (mounted action HTML) contains the env-fallback consequence string

test_clear_secret_consequence_says_unconfigured_when_no_env_fallback()
test_secret_status_helper_three_states_for_accessor_fields()
test_resend_saved_keys_reload_masked_and_rows_editable()       // replaces FilamentAdminTest:380 assertDontSee semantics
test_resend_removing_row_deletes_key_and_persist_replaces_per_group() // replaces :404 flow
test_resend_groups_keep_separate_sender_binding()              // seed primary/backup keys, assert TransactionalEmail::resendKeys() still returns grouped shape with from addresses (service untouched)
test_resend_cap_five_total_enforced_on_replace()
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --compact tests/Feature/AdminSecretFieldsTest.php --filter=resend`
Expected: FAIL — Resend still write-only toggle-merge; no clear actions exist.

- [ ] **Step 3: Implement clear actions + status helpers**

Clear action builder (mirror `confirmSettingsAction` :109-129 shape, suffix-action precedent webhook generate :196-208):

```php
private function clearSecretAction(string $field): Action
{
    return Action::make('clear_'.$field)
        ->label('Xoá key đã lưu')
        ->color('danger')
        ->icon(Heroicon::OutlinedTrash) // verify icon name in vendor; fallback any existing trash icon used in codebase
        ->requiresConfirmation()
        ->modalHeading('Xoá key đã lưu khỏi admin?')
        ->modalDescription(fn (): string => 'Key trong admin sẽ bị xoá. ' . $this->clearConsequence($field))
        ->schema([AdminStepUp::passwordField()]) // always-password, no grace
        ->action(function () use ($field): void {
            AppSetting::current()->forceFill([$field => null])->save();
            $this->fillFormFromSetting(AppSetting::current());
            Notification::make()->title('Đã xoá key đã lưu.')->success()->send();
            Log::notice('admin.secret.cleared', ['field' => $field, 'admin_id' => auth()->id()]);
        });
}
```

`clearConsequence(string $field): string` computes from the field's effective accessor: DB present + env present → `'Sau khi xoá, hệ thống sẽ dùng key trong `.env`.'`; DB present + no env → `'Sau khi xoá, tính năng này sẽ chưa được cấu hình.'` (per-field wording via the accessor map; AccessTrade consequence uses its `VoucherSyncService` env source).

Status helper per field (server-computed string shown as `helperText`):
- Accessor fields (`AppSetting::effective*()` exists): DB non-empty → `Đã lưu tại admin`; DB empty + env non-empty → `Đang dùng key từ .env`; both empty → `Chưa cấu hình`.
- AccessTrade: same three states sourced from DB value vs `config('vouchers.accesstrade…')` env fallback (check exact keys in `config/vouchers.php:5-7` + `VoucherSyncService.php:54`).
- Resend groups: `Đã lưu tại admin` / `Chưa cấu hình trong admin — mail dùng transport dự phòng` (never the env state).

Attach clear suffix + helperText to the 6 singleton `keyField`s. Lists (extra AddLiveTag keys, Resend rows) get NO clear action — row removal is deletion.

- [ ] **Step 4: Implement Resend two-group repeaters**

Replace the toggle-merge UI (:423-462 region; inspect exact current fields first):
- Delete `replace_resend_api_keys` toggle (:425-428) and merge logic in persist (:1003-1016).
- Two `Repeater::make('resend_api_keys.primary')` / `('resend_api_keys.backup')`, each `->schema([self::keyField('key')])`, `->maxItems(5)` per group is wrong — cap is 5 TOTAL: enforce in persist (trim/validate: if primary+backup > 5 after submit, keep total ≤5 by validation error on the repeater — simplest: `->rule` closure or persist-time `ValidationException` with message `Tối đa 5 key Resend cho cả primary và backup.`; test pins whichever shape).
- `fillFormFromSetting()` (:1041-1043 today forces `[]`): fill from stored grouped array so keys reload masked.
- Persist: replace per group (submitted rows minus blanks, deduped), stored shape unchanged `['primary' => […], 'backup' => […]]`. `TransactionalEmail` untouched.
- Helper text updates: remove "cancel toggle to keep keys" copy if present; state rows tự thay thế khi lưu.

- [ ] **Step 5: Rewrite old Resend tests + run + commit**

`FilamentAdminTest:380` (`assertDontSee($first)` on saved key) → assert masked reload instead (key present in Livewire state, rendered `type=password`, no `isPasswordRevealed`); keep ciphertext-at-rest + `$hidden` assertions (:400-401 area). `:404` clear test → row-removal flow.

Run: `php artisan test --compact tests/Feature/AdminSecretFieldsTest.php tests/Feature/FilamentAdminTest.php tests/Feature/AdminIntegrationSettingsTest.php && vendor/bin/pint --format agent --dirty`
Expected: PASS.

```bash
git add app/Filament/Pages/ManageSettings.php app/Models/AppSetting.php tests/Feature/AdminSecretFieldsTest.php tests/Feature/FilamentAdminTest.php
git commit -m "feat(admin): explicit secret clear actions, status helpers, Resend two-group key fields"
```

---

### Task 9: Probe matrix — Telegram token override + no-persist ops + AddLiveTag probe hardening (Phase 3, part 3)

**Files:**
- Modify: `app/Services/TelegramBotService.php` (`sendMessage()` :194, `getWebhookInfo()` :290, `setWebhook()` :306, `deleteWebhook()` :334, `getMe()` :352, `setMyCommands()` :370, `botToken()` :465, `apiUrl()` :470)
- Modify: `app/Filament/Pages/ManageSettings.php` (`checkDataKey()` :492-532, data-key suffix tests :329,:341, `testTelegramBot()` :546, `syncTelegramCommands()` :608, `registerTelegramWebhook()` :651, `checkTelegramWebhook()` :725, `deleteTelegramWebhook()` :779, `sendTestTelegram` :895-942, delete `testShopeeDataApi()` :830 + allowlist :122)
- Modify: `resources/views/filament/pages/manage-settings.blade.php` (delete dead `dataApiStatus` block :27-70)
- Modify: `resources/views/filament/partials/telegram-settings-actions.blade.php` (register button copy: requires saved state)
- Test: `tests/Feature/AdminProbeMatrixTest.php` (create); rewrite telegram persist assertions in `tests/Feature/AdminIntegrationSettingsTest.php:143-191`

**Interfaces:**
- Produces: `TelegramBotService::getMe(?string $token = null)`, `::setMyCommands(?string $token = null)`, `::getWebhookInfo(?string $token = null)`, `::sendMessage(…, ?string $token = null)` (append param at end — check existing signature :194 params first, add nullable last), `::deleteWebhook(?string $token = null)`, `::setWebhook(string $url, ?string $secretToken = null, bool $dropPendingUpdates = false, ?string $token = null)`. Null token = today's behaviour via `botToken()`. All other callers untouched.

- [ ] **Step 1: Write failing tests**

```php
test_telegram_test_bot_uses_unsaved_token_and_persists_nothing()
// Http::fake telegram getMe; set form token to 'unsaved-token' (DB holds 'stored-token'); run testTelegramBot; assert request sent with unsaved-token; assert DB token still 'stored-token'; assert username written to form state only (assertSee / component state), DB username unchanged

test_telegram_sync_and_check_use_effective_token_without_persisting()
test_send_test_telegram_does_not_persist_settings()            // DB unchanged after send; token-empty guard fires BEFORE any persist (nothing to persist — assert no settings write by checking updated_at / values)

test_register_webhook_requires_saved_token_and_secret()        // form token != saved -> blocked toast, setWebhook NOT called
test_register_webhook_validates_url_before_touching_secret()   // localhost URL with unsaved secret -> refused; saved secret unchanged (regression pin for today's rotate-on-fail)
test_register_webhook_with_saved_state_registers_with_saved_secret()
test_delete_webhook_uses_saved_token_without_persisting()

test_addlivetag_probe_ignores_form_url_and_requires_https()
// form URL = attacker http URL, saved/effective URL = https legit; probe hits legit host only (Http::fake assert); then set effective URL http (saved config) -> probe refused with warning toast, no request sent

test_addlivetag_probe_throttled() // 10 probes/min/admin then blocked

test_test_shopee_data_api_entrypoint_removed() // calling confirmSettingsAction with 'testShopeeDataApi' argument -> refused/unknown operation (method_exists false)
```

Telegram HTTP faking: follow `AdminIntegrationSettingsTest`'s existing fake patterns for `TelegramBotService` (inspect :143-191 before writing).

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --compact tests/Feature/AdminProbeMatrixTest.php`
Expected: FAIL — ops persist first today (`persistSettings()` at :548,:610,:653,:727,:781,:910); probe honours form URL.

- [ ] **Step 3: TelegramBotService token override**

Thread `?string $token = null` through the six methods; internally `$token ??= $this->botToken()` at the top of each (or pass to `apiUrl($method, $token)` — inspect current `apiUrl()` :470 signature and keep the change minimal: prefer computing `$apiUrl = $this->apiUrl($method, $token)` only if `apiUrl` already takes the token internally via `botToken()`; otherwise add the param there too). No other callers change.

- [ ] **Step 4: Rewrite the ops to the matrix**

For each op in `ManageSettings`, delete the first-line `persistSettings()` and apply:

- `testTelegramBot()` (:546): token = form value if non-blank else effective; `getMe($token)`; username from response → `$this->data['telegram_bot_username']` form state only (delete auto-save write-back :587-591); toasts unchanged in shape; failures generic (replace `$e->getMessage()` renders at :566 etc. with generic copy + `report()` with token redacted — strip `bot<token>` from any logged message: `str_replace($token, '***', $e->getMessage())` where token may appear via `apiUrl`).
- `syncTelegramCommands()` (:608): effective token only (`getMe` default path — call without override, i.e. saved/effective). No persist.
- `checkTelegramWebhook()` (:725): effective token; no persist.
- `sendTestTelegram` (:895-942): token = form-if-nonblank else effective; empty-token guard BEFORE any send (today persists at :910 before token check :913 — reorder); `sendMessage(..., token: $token)`; wrap `Throwable` → generic danger toast + redacted report (today `sendMessage` unguarded at :922).
- `registerTelegramWebhook()` (:651): require saved state — if form token/secret differ from stored effective values, danger toast `Lưu cấu hình trước khi đăng ký webhook.` and return. Then validate webhook URL (existing localhost check :677) BEFORE anything else; delete auto-generate-and-save block (:665-672); `setWebhook($url, $savedSecret)` with saved secret; no persist anywhere in the op.
- `deleteTelegramWebhook()` (:779): effective token; no persist.
- Webhook-secret generate suffix (:196-208): wrap in confirmation action per spec Tier S-AP — modal: heading `Tạo secret webhook mới?`, description `Secret cũ sẽ ngừng hoạt động sau khi lưu. Sau khi lưu phải đăng ký lại webhook.`, schema `[AdminStepUp::passwordField()]` (always-password). It still only mutates form state on confirm.

- [ ] **Step 5: Harden AddLiveTag probe**

`checkDataKey()` (:492): replace form-URL usage (:503-510) with effective URL (`$setting->effectiveShopeeDataApiUrl()` or the accessor the page already uses for stored URL — inspect); require `str_starts_with($url, 'https://')` else warning toast `URL API phải dùng https để kiểm tra key.` and return; throttle `RateLimiter::attempt("addlivetag-probe:{adminId}", 10, fn () => …)` or check-then-record pattern matching Task 3 style; keep `sha256` cache key (`dataKeyCheckId` :489) and `#[Locked]` behaviour. Suffix test actions (:329,:341) unchanged in wiring, now call the hardened probe. Suffix tests stay password-less (probe of a user-typed key against the saved https URL leaks nothing beyond what the typist typed).

- [ ] **Step 6: Delete dead code**

Delete `testShopeeDataApi()` (:830-890), remove its allowlist entry (:122), delete `dataApiStatus` blade block (`manage-settings.blade.php:27-70`). Grep `testShopeeDataApi|dataApiStatus` → zero hits in `app/` + `resources/views/`.

- [ ] **Step 7: Rewrite integration test + run + commit**

Rewrite `AdminIntegrationSettingsTest:143-191` persist-on-test assertions to the matrix (seed saved token+secret in DB first for register/delete tests; probe tests set form-unsaved token and assert DB untouched).

Run: `php artisan test --compact tests/Feature/AdminProbeMatrixTest.php tests/Feature/AdminIntegrationSettingsTest.php tests/Feature/FilamentAdminTest.php && vendor/bin/pint --format agent --dirty`
Expected: PASS.

```bash
git add app/Services/TelegramBotService.php app/Filament/Pages/ManageSettings.php resources/views/filament/pages/manage-settings.blade.php resources/views/filament/partials/telegram-settings-actions.blade.php tests/Feature/AdminProbeMatrixTest.php tests/Feature/AdminIntegrationSettingsTest.php
git commit -m "feat(admin): probes never persist — telegram token override, probe hardening, dead test removal"
```

---

### Task 10: Global search off + palette payload/keyboard/recents (Phase 4, part 1)

**Files:**
- Modify: `app/Providers/Filament/AdminPanelProvider.php` (global search disable; render hook :68 if fallback needed)
- Modify: `resources/views/filament/partials/command-palette.blade.php` (full rework)
- Modify: `public/filament-admin.css` (palette section :1134-1153: record rows added in Task 12; this task adds icon/badge/empty-row styles)
- Test: `tests/Feature/AdminPaletteSearchTest.php` (create — endpoint tests land in Task 12; this task pins palette rendering)

**Interfaces:**
- Produces: palette payload entries `['label','group','url','icon','keywords','badge']`; Blade `x-data` exposes `commands` (nav) and is extended in Task 12 to merge server results — Task 12 consumes this file's structure, keep function names (`open`, `close`, `visit`, filter) stable.

- [ ] **Step 1: Vendor gate**

In installed vendor: (a) the disable-global-search API name/signature on `Panel` (and whether `GLOBAL_SEARCH_BEFORE` render hook still fires when search is disabled; if not, move the palette mount to `TOPBAR_END`); (b) `NavigationItem` getters for icon (`getIcon()`?) and whether `getNavigationBadge()` is reachable from the item or must be called on the resource via `getNavigationBadge()` static — the current Blade loop already iterates `filament()->getNavigation()` items + `getChildItems()` (:4-12), extend that loop: badge via the item if exposed, else resolve resource class from item URL prefix… prefer: iterate resources/pages directly (same pattern as today) and call `::getNavigationBadge()` where the class defines it (`method_exists` guard).

- [ ] **Step 2: Write failing tests**

```php
test_admin_pages_do_not_render_filament_global_search()
// GET /admin (dashboard) as admin with valid session proof (mirror FilamentAdminTest:83 setup); assertDontSee('global-search') / the vendor search input id observed in vendor markup — pin the exact marker found during Step 1

test_palette_trigger_present_and_payload_includes_badge_and_keywords()
// render any admin page; assert HTML contains 'admin-command-trigger' and the @js payload contains a keywords entry and, with a pending withdrawal seeded, badge text for the withdrawals entry
```

Browser-level keyboard behaviour (toggle-close, Home/End) is verified by manual smoke (Step 6) — PHPUnit cannot drive Alpine; do not fake it with JS tests.

- [ ] **Step 3: Run tests to verify they fail**

Run: `php artisan test --compact tests/Feature/AdminPaletteSearchTest.php --filter=global`
Expected: FAIL — vendor global search still rendered.

- [ ] **Step 4: Disable global search + move hook if needed**

Apply the vendor-verified API in `AdminPanelProvider`. If the render hook no longer fires, change `PanelsRenderHook::GLOBAL_SEARCH_BEFORE` → `PanelsRenderHook::TOPBAR_END` (verify constant exists in vendor).

- [ ] **Step 5: Rework palette Blade**

In `command-palette.blade.php`:
- Payload loop: add `icon` (string name or null), `keywords` (per-entry string; authored map for the known entries — e.g. withdrawals: `rút tiền withdraw tien`; defaults: label+group+url already matched), `badge` (`::getNavigationBadge()` when available).
- Toggle: the `if (dialog.open) return` guard (:28) becomes close-on-second-press: in the keydown handler, if open → `close()` (which restores focus :52), else `open()`.
- Keyboard: add Home/End (first/last index) alongside existing ↑/↓ wrap (:35-40).
- Recents: replace `sessionStorage['admin-command-recent']` (:30,:43) with `localStorage.getItem('admin-command-recent:' + adminId)`; adminId injected via `@js(auth('admin')->id())` into x-data; discard legacy key (no migration); clear on logout is server-side (Filament logout) — client keying already isolates admins, note in code comment.
- Empty results: render visible row `Không tìm thấy kết quả.` (styles in CSS) — Enter on empty does nothing visible beyond the row (row already visible; no silent log).
- `x-for :key` → `index + ':' + entry.url`.

- [ ] **Step 6: Run tests + manual smoke + commit**

Run: `php artisan test --compact tests/Feature/AdminPaletteSearchTest.php tests/Feature/FilamentAdminTest.php && vendor/bin/pint --format agent --dirty`
Expected: PASS.

Manual smoke (Herd, record in PR): open palette Ctrl+K, type `rut` → withdrawals entry filtered; Ctrl+K again closes; Home/End jump; click recent → reopen shows recent first; resize mobile → trigger icon-only.

```bash
git add app/Providers/Filament/AdminPanelProvider.php resources/views/filament/partials/command-palette.blade.php public/filament-admin.css tests/Feature/AdminPaletteSearchTest.php
git commit -m "feat(admin): single search surface — disable filament global search, upgrade palette payload and keys"
```

---

### Task 11: Record-search endpoint (Phase 4, part 2)

**Files:**
- Create: `app/Http/Controllers/AdminRecordSearchController.php`
- Modify: `app/Providers/Filament/AdminPanelProvider.php` (`authenticatedRoutes` :52-61)
- Test: `tests/Feature/AdminPaletteSearchTest.php` (append)

**Interfaces:**
- Produces: `POST /admin/palette-search` (panel-relative; registered inside `authenticatedRoutes` with name `palette.search`), request `{query: string}`, response JSON `{results: [{type, id, title, subtitle, status, url}]}` max 5/type. Consumed by Task 12 Blade merge.

- [ ] **Step 1: Write failing tests**

```php
test_record_search_requires_admin_auth_and_session_proof()   // guest -> 302/401; logged-in-but-no-proof (mirror FilamentAdminTest expired-session setup) -> redirect to login
test_record_search_non_admin_forbidden()                      // web-guard user -> 403/redirect
test_record_search_cashback_by_id_and_order_id_prefix()
test_record_search_user_by_email_prefix_not_substring()       // 'duc@' matches; 'gmail.com' substring must NOT match everyone — assert only prefix hit returned
test_record_search_escapes_like_wildcards()                    // query '%' and '_' -> zero results, no error
test_record_search_withdrawal_by_transfer_code_prefix()
test_record_search_wallet_transaction_by_id_exact()
test_record_search_short_and_long_queries()                    // 'a' -> empty results 200; 65-char query -> trimmed/empty, no 500
test_record_search_skips_type_without_view_permission()        // Gate::define deny for one model in-test -> type absent from results
test_record_search_urls_point_to_view_or_user_edit_pages()    // CashbackOrder -> ViewCashbackOrder url; User -> UserResource edit url
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --compact tests/Feature/AdminPaletteSearchTest.php --filter=record_search`
Expected: FAIL — route undefined (404).

- [ ] **Step 3: Implement controller**

```php
class AdminRecordSearchController
{
    public function __invoke(Request $request): JsonResponse
    {
        $query = trim((string) $request->input('query', ''));
        if (mb_strlen($query) < 2) {
            return response()->json(['results' => []]);
        }
        $query = mb_substr($query, 0, 64);
        $escaped = addcslashes($query, '%_\\');
        $user = $request->user('admin'); // guard name per panel authGuard('admin') — verify: Filament::auth() is canonical; use filament('admin')->auth()->user() if plain guard differs

        $results = [];
        if ($user?->can('viewAny', CashbackOrder::class)) { … }
        if ($user?->can('viewAny', User::class)) { … }
        if ($user?->can('viewAny', Withdrawal::class)) { … }
        if ($user?->can('viewAny', WalletTransaction::class)) { … }

        return response()->json(['results' => $results])
            ->header('Cache-Control', 'private, no-store');
    }
}
```

Per-type queries (prefix/exact only, `like "{$escaped}%"` with `escape '\\'` — use `where('order_id', 'like', $escaped.'%')` with `addcslashes` result and an explicit `escape` binding via `whereRaw`… Laravel: `->where('order_id', 'like', $escaped.'%')` relies on default escape char `\` in MySQL/SQLite — state it; tests pin behaviour):
- CashbackOrder: `is_numeric($query)` → `whereKey((int) $query)`; else `order_id` prefix. Title = `order_id ?? '#'.$id`; subtitle = user name/email if loaded cheaply (avoid N+1: `->with('user:id,name,email')`); status = `payoutStatusLabel()`; url = `CashbackOrderResource::getUrl('view', ['record' => $id])`.
- User: numeric → ID exact; else email-prefix OR name-prefix (two LIKEs OR'd, each prefix). Title = name; subtitle = email; status = null or admin flag label; url = `UserResource::getUrl('edit', ['record' => $id])`.
- Withdrawal: numeric → ID exact; else `transfer_code` prefix. Title = `transfer_code ?? '#'.$id`; status = `statusLabel()` (verify method exists — `Withdrawal.php:74-82` per review; if not, map from constants); url = view.
- WalletTransaction: ID exact only (numeric). Title = `#{$id}` subtitle = amount/type label (check model accessors; keep to existing label methods); url = view.

Limit 5 per type via `->limit(5)`.

- [ ] **Step 4: Register route**

Inside `authenticatedRoutes` (precedent :52-61), POST:
```php
Route::post('palette-search', AdminRecordSearchController::class)
    ->middleware('throttle:60,1,admin-palette-search')
    ->name('palette.search');
```
This inherits `Authenticate` + persistent `AdminSessionSecurity` from the panel's `authMiddleware` (:98-101) — verify in test (Step 1 first test).

- [ ] **Step 5: Run tests + commit**

Run: `php artisan test --compact tests/Feature/AdminPaletteSearchTest.php tests/Feature/AdminPasskeyTest.php && vendor/bin/pint --format agent --dirty`
Expected: PASS.

```bash
git add app/Http/Controllers/AdminRecordSearchController.php app/Providers/Filament/AdminPanelProvider.php tests/Feature/AdminPaletteSearchTest.php
git commit -m "feat(admin): permission-checked record search endpoint for the palette"
```

---

### Task 12: Palette record results UI (Phase 4, part 3)

**Files:**
- Modify: `resources/views/filament/partials/command-palette.blade.php` (merge server results into selection list, debounce, states)
- Modify: `public/filament-admin.css` (record-row, section-label, loading-row styles)
- Test: none new in PHPUnit (Alpine behaviour) — endpoint pinned in Task 11; smoke checklist below is the verification. (If a browser test harness exists — `package.json` has no playwright config in this repo root listing; do not add one.)

**Interfaces:**
- Consumes: Task 10 palette structure + Task 11 `POST palette-search` `{query}` → `{results}`. Produces: combined selectable list; `visit(result)` uses `window.location.assign(result.url)` and records recents under the per-admin key (nav entries and records alike).

- [ ] **Step 1: Implement merge + debounce + states**

In the palette Blade x-data:
- On input (query length ≥2, after 250ms debounce timer): `fetch` POST to the endpoint URL (inject via `@js(route('filament.admin.palette.search'))` — verify route name prefix in vendor: panel routes are named `filament.{panelId}.*`; use `url('admin/palette-search')` as fallback if route name differs — determine during implementation by inspecting `route:list` for the registered name) with `X-CSRF-TOKEN` header from `csrf_token()` meta/Blade `@csrf` token variable; parse JSON.
- Render sections: nav matches first (client-filtered, instant), then record groups by `type` label. Selection index spans the flattened combined list (nav items then records in response order); ↑/↓/Home/End/Enter operate on the combined list; hover sets selection.
- States: query ≥2 and fetch pending → `Đang tìm…` row; fetch done, zero nav + zero records → `Không tìm thấy kết quả.`; fetch error (network/non-2xx) → records section shows `Không tải được kết quả tìm kiếm.` while nav results stay usable.
- `visit(entry)`: save to recents (per-admin `localStorage` key from Task 10) then `window.location.assign(entry.url)`.
- Abort superseded fetches (`AbortController`) so a slow earlier response cannot overwrite a newer query's results.

- [ ] **Step 2: Manual smoke (Herd) — checklist, record results in PR/commit notes**

- [ ] Ctrl+K opens; type `rut` → nav filters instantly, no network record call until 2+ chars debounce.
- [ ] Type a real CashbackOrder `order_id` prefix → record row appears ~250ms after typing stops; Enter opens the order view page.
- [ ] Type a user email prefix → user row; Enter opens the user **edit** page.
- [ ] Type `%` → no results row, no error.
- [ ] Mobile width: trigger icon-only; palette full-width; tap record row navigates.
- [ ] Esc closes and focus returns to trigger; Ctrl+K toggles closed.

- [ ] **Step 3: Commit**

```bash
git add resources/views/filament/partials/command-palette.blade.php public/filament-admin.css
git commit -m "feat(admin): palette shows permission-checked record results with loading/empty/error states"
```

---

### Task 13: Full verification + phase report

**Files:** none (verification only)

- [ ] **Step 1: Full suite**

Run: `php artisan test --compact`
Expected: PASS (whole suite, not just touched files).

- [ ] **Step 2: Pint (final) + greps**

```bash
vendor/bin/pint --format agent --dirty
# expect zero matches:
# grep -rn 'isPasswordRevealed' app/ resources/views/filament/
# grep -rn 'testShopeeDataApi' app/ resources/views/
# grep -rn 'wire:confirm' resources/views/filament/pages/
# grep -rn 'x-init.*isPasswordRevealed' app/ resources/
```

- [ ] **Step 3: Build check**

Run: `npm run build` only if any JS/CSS asset under `resources/` changed (palette CSS is `public/filament-admin.css`, mtime-versioned — no build needed; `admin-passkeys.js` untouched by this plan).
Expected: not required; if run, PASS.

- [ ] **Step 4: Report**

Short report per spec §4 of the original request: issues found (from the three audits), upgrades per phase with the vendor-gate branch decisions recorded (badge colour dynamic vs static, global-search disable API + hook fallback, conditional-field evaluation), files changed, test/build/smoke results.
