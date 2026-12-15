<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageSettings;
use App\Filament\Pages\TelegramCenter;
use App\Filament\Resources\AccountMergeRequests\AccountMergeRequestResource;
use App\Filament\Resources\AccountMergeRequests\Pages\ManageAccountMergeRequests;
use App\Filament\Resources\MemberSupportRequests\MemberSupportRequestResource;
use App\Filament\Resources\MemberSupportRequests\Pages\ManageMemberSupportRequests;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Models\AccountMergeRequest;
use App\Models\AppSetting;
use App\Models\MemberRiskEvent;
use App\Models\MemberSupportRequest;
use App\Models\User;
use App\Models\Withdrawal;
use App\Models\WithdrawalOtpChallenge;
use App\Services\AddLiveTagClient;
use App\Services\MemberRiskEngine;
use Filament\Actions\Testing\TestAction;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class Track2SecurityAdminRiskTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'name' => 'Admin Hardened',
            'email' => 'admin-hardened@example.test',
            'is_admin' => true,
            'telegram_id' => 999001,
        ]);

        $this->member = User::factory()->create([
            'name' => 'Nguyen Van B',
            'email' => 'member-b@example.test',
            'email_verified_at' => now(),
            'is_admin' => false,
            'available_balance' => 150000,
            'pending_balance' => 25000,
            'telegram_id' => 999002,
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'NGUYEN VAN B',
        ]);
    }

    public function test_sec01_manage_settings_never_hydrates_singleton_secrets_into_livewire_state_or_html(): void
    {
        $secrets = [
            'telegram' => [
                'telegram_bot_token' => '123456:test-bot-fixture-01',
                'telegram_webhook_secret' => 'test-webhook-fixture-01',
            ],
            'google' => [
                'google_client_secret' => 'test-google-fixture-01',
            ],
            'shopee' => [
                'shopee_open_api_secret' => 'test-shopee-open-fixture-01',
                'shopee_data_api_key' => 'test-data-api-fixture-01',
            ],
            'vouchers' => [
                'accesstrade_api_token' => 'test-accesstrade-fixture-01',
            ],
            'ai' => [
                'seo_openrouter_key' => 'test-openrouter-fixture-01',
            ],
        ];

        $flatSecrets = array_merge(...array_values($secrets));
        AppSetting::current(fresh: true)->update([
            'admin_operational_reauth_required' => false,
            ...$flatSecrets,
        ]);

        $this->actingAsVerifiedAdmin($this->admin);

        foreach ($secrets as $section => $sectionSecrets) {
            $page = Livewire::actingAs($this->admin, 'admin')
                ->test(ManageSettings::class, ['section' => $section]);

            $html = $page->html();
            $data = $page->get('data');

            foreach ($sectionSecrets as $field => $plaintext) {
                $this->assertNull($data[$field] ?? null, "Field {$field} must stay write-only null in Livewire data.");
                $this->assertStringNotContainsString($plaintext, $html, "Plaintext secret {$field} leaked into HTML/wire:snapshot.");
            }

            $this->assertStringContainsString('Đã cấu hình — để trống để giữ nguyên', $html);

            // Blank submit preserves stored ciphertext without wiping DB values.
            $page->call('save')->assertHasNoFormErrors();
        }

        $fresh = AppSetting::current(fresh: true);
        $this->assertSame($flatSecrets['telegram_bot_token'], $fresh->effectiveTelegramBotToken());
        $this->assertSame($flatSecrets['telegram_webhook_secret'], $fresh->effectiveTelegramWebhookSecret());
        $this->assertSame($flatSecrets['google_client_secret'], $fresh->effectiveGoogleClientSecret());
        $this->assertSame($flatSecrets['shopee_open_api_secret'], $fresh->effectiveShopeeOpenApiSecret());
        $this->assertSame($flatSecrets['shopee_data_api_key'], $fresh->effectiveShopeeDataApiKey());
        $this->assertSame($flatSecrets['accesstrade_api_token'], $fresh->effectiveAccessTradeToken());
        $this->assertSame($flatSecrets['seo_openrouter_key'], $fresh->effectiveOpenRouterKey());
    }

    public function test_sec02_composite_mini_app_rate_limiters_enforce_both_user_and_ip_buckets(): void
    {
        $expected = [
            'mini-app-read' => [60, 240],
            'mini-app-payout' => [30, 120],
            'mini-app-merge' => [15, 60],
            'mini-app-sensitive' => [5, 30],
            'mini-app-shopping' => [30, 120],
        ];

        $request = Request::create('/api/mini-app/wallet', 'GET', [], [], [], ['REMOTE_ADDR' => '203.0.113.10']);
        $request->attributes->set('telegram_mini_user', $this->member);

        foreach ($expected as $name => [$userCap, $ipCap]) {
            $limiter = RateLimiter::limiter($name);
            $this->assertNotNull($limiter, "Missing named rate limiter {$name}");

            /** @var array<int, Limit> $limits */
            $limits = $limiter($request);
            $this->assertCount(2, $limits);
            $this->assertSame($userCap, $limits[0]->maxAttempts);
            $this->assertSame("{$name}:user:{$this->member->id}", $limits[0]->key);
            $this->assertSame($ipCap, $limits[1]->maxAttempts);
            $this->assertSame("{$name}:ip:203.0.113.10", $limits[1]->key);
        }

        // Unauthenticated requests still fall back to per-IP bucket.
        $guestRequest = Request::create('/api/mini-app/auth', 'POST', [], [], [], ['REMOTE_ADDR' => '198.51.100.22']);
        $guestLimits = RateLimiter::limiter('mini-app-sensitive')($guestRequest);
        $this->assertCount(1, $guestLimits);
        $this->assertSame(30, $guestLimits[0]->maxAttempts);
        $this->assertSame('mini-app-sensitive:ip:198.51.100.22', $guestLimits[0]->key);
    }

    public function test_sec05_and_q40_addlivetag_client_blocks_ssrf_redirects_and_vendor_leaks(): void
    {
        $client = app(AddLiveTagClient::class);

        $blockedUrls = [
            'http://data.addlivetag.com/product-data/product-data.php',
            'https://127.0.0.1/product-data.php',
            'https://169.254.169.254/latest/meta-data/',
            'https://localhost/product-data.php',
            'https://evil.attacker.invalid/product-data.php',
            'https://user:pass@data.addlivetag.com/product-data/product-data.php',
            'https://data.addlivetag.com:8443/product-data/product-data.php',
        ];

        Http::preventStrayRequests();
        Http::fake();

        foreach ($blockedUrls as $badUrl) {
            $this->assertFalse($client->isAllowedEndpoint($badUrl), "Expected SSRF URL to be rejected: {$badUrl}");

            $settings = new AppSetting([
                'shopee_data_api_key' => 'SAFE_KEY',
                'shopee_data_api_url' => $badUrl,
            ]);
            $result = $client->getProductData('1589295236', $settings, bypassCache: true);
            $this->assertFalse($result['ok']);
            $this->assertStringNotContainsStringIgnoringCase('AddLiveTag', (string) $result['error']);
        }

        Http::assertNothingSent();

        // Allowed host works and network failures never expose vendor name or raw exception text.
        $this->assertTrue($client->isAllowedEndpoint('https://data.addlivetag.com/product-data/product-data.php'));
        $this->assertTrue($client->isAllowedEndpoint('https://addlivetag.com/api/v1/conversions.php'));

        Http::fake(static function (): never {
            throw new \RuntimeException('cURL error 28: sensitive internal host details');
        });

        $validSettings = new AppSetting([
            'shopee_data_api_key' => 'SAFE_KEY',
            'shopee_data_api_url' => 'https://data.addlivetag.com/product-data/product-data.php',
        ]);
        $failed = $client->getProductData('1589295236', $validSettings, bypassCache: true);
        $this->assertFalse($failed['ok']);
        $this->assertStringNotContainsString('cURL error 28', (string) $failed['error']);
        $this->assertStringNotContainsStringIgnoringCase('AddLiveTag', (string) $failed['error']);
    }

    public function test_sec07_merge_and_support_policies_restrict_access_and_block_destructive_ops(): void
    {
        $reviewMerge = new AccountMergeRequest;
        $reviewMerge->forceFill([
            'id' => (string) Str::uuid(),
            'target_user_id' => $this->member->id,
            'source_user_id' => User::factory()->create()->id,
            'token_hash' => hash('sha256', 'tok-1'),
            'web_session_hash' => hash('sha256', 'web-1'),
            'target_identity' => hash('sha256', 'id-1'),
            'status' => 'review',
            'expires_at' => now()->addHour(),
        ])->save();

        $completedMerge = new AccountMergeRequest;
        $completedMerge->forceFill([
            'id' => (string) Str::uuid(),
            'target_user_id' => $this->member->id,
            'token_hash' => hash('sha256', 'tok-2'),
            'web_session_hash' => hash('sha256', 'web-2'),
            'target_identity' => hash('sha256', 'id-2'),
            'status' => 'completed',
            'expires_at' => now()->addHour(),
        ])->save();

        $support = new MemberSupportRequest;
        $support->forceFill([
            'reference' => (string) Str::uuid(),
            'user_id' => $this->member->id,
            'kind' => 'missing_order',
            'status' => 'received',
            'details' => ['message' => 'Missing order'],
        ])->save();

        // Admin permissions on AccountMergeRequest
        $this->assertTrue($this->admin->can('viewAny', AccountMergeRequest::class));
        $this->assertTrue($this->admin->can('view', $reviewMerge));
        $this->assertTrue($this->admin->can('update', $reviewMerge));
        $this->assertFalse($this->admin->can('update', $completedMerge));
        $this->assertFalse($this->admin->can('create', AccountMergeRequest::class));
        $this->assertFalse($this->admin->can('delete', $reviewMerge));
        $this->assertFalse($this->admin->can('deleteAny', AccountMergeRequest::class));
        $this->assertFalse($this->admin->can('restore', $reviewMerge));
        $this->assertFalse($this->admin->can('forceDelete', $reviewMerge));
        $this->assertFalse($this->admin->can('reorder', AccountMergeRequest::class));

        // Admin permissions on MemberSupportRequest
        $this->assertTrue($this->admin->can('viewAny', MemberSupportRequest::class));
        $this->assertTrue($this->admin->can('view', $support));
        $this->assertTrue($this->admin->can('update', $support));
        $this->assertFalse($this->admin->can('create', MemberSupportRequest::class));
        $this->assertFalse($this->admin->can('delete', $support));
        $this->assertFalse($this->admin->can('deleteAny', MemberSupportRequest::class));
        $this->assertFalse($this->admin->can('restore', $support));
        $this->assertFalse($this->admin->can('forceDelete', $support));
        $this->assertFalse($this->admin->can('reorder', MemberSupportRequest::class));

        // Non-admin member denied everything
        $this->assertFalse($this->member->can('viewAny', AccountMergeRequest::class));
        $this->assertFalse($this->member->can('view', $reviewMerge));
        $this->assertFalse($this->member->can('update', $reviewMerge));
        $this->assertFalse($this->member->can('viewAny', MemberSupportRequest::class));
        $this->assertFalse($this->member->can('view', $support));
        $this->assertFalse($this->member->can('update', $support));
    }

    public function test_sec04_account_merge_close_requires_step_up_audits_and_notifies(): void
    {
        config(['services.telegram.outbox_enabled' => true]);
        AppSetting::current(fresh: true)->update(['admin_operational_reauth_required' => true]);

        $source = User::factory()->create(['telegram_id' => 999010]);
        $merge = new AccountMergeRequest;
        $merge->forceFill([
            'id' => (string) Str::uuid(),
            'target_user_id' => $this->member->id,
            'source_user_id' => $source->id,
            'token_hash' => hash('sha256', 'tok-merge-sec04'),
            'web_session_hash' => hash('sha256', 'web-merge-sec04'),
            'target_identity' => hash('sha256', 'id-merge-sec04'),
            'preview' => ['conflicts' => ['different_bank', 'open_withdrawal']],
            'status' => 'review',
            'expires_at' => now()->addHour(),
        ])->save();

        $formatted = AccountMergeRequestResource::formatMergePreview($merge->preview);
        $this->assertStringContainsString('Hai tài khoản đang gắn thông tin ngân hàng khác nhau', $formatted);
        $this->assertStringContainsString('Một trong hai tài khoản đang có lệnh rút tiền chờ xử lý', $formatted);

        $this->actingAsVerifiedAdmin($this->admin);

        // Wrong password rejected; record remains in review.
        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageAccountMergeRequests::class)
            ->callAction(TestAction::make('review')->table($merge), data: [
                'confirmation_password' => 'wrong-password',
                'reason' => 'Đóng yêu cầu do sai thông tin ngân hàng.',
            ])
            ->assertHasActionErrors(['confirmation_password']);

        $this->assertSame('review', $merge->fresh()->status);

        // Correct password closes atomically, audits, and emits member notification.
        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageAccountMergeRequests::class)
            ->callAction(TestAction::make('review')->table($merge), data: [
                'confirmation_password' => 'password',
                'reason' => 'Đã đối soát ngân hàng và đóng yêu cầu xét duyệt.',
            ])
            ->assertHasNoActionErrors();

        $this->assertSame('review_closed', $merge->fresh()->status);
        $this->assertDatabaseHas('telegram_operations_audit', [
            'actor_id' => $this->admin->id,
            'action' => 'merge_review_closed',
            'subject' => $merge->id,
        ]);
        $this->assertDatabaseHas('member_notifications', [
            'user_id' => $this->member->id,
            'kind' => 'support_updated',
        ]);
    }

    public function test_ux03_and_sec11_support_reply_defaults_away_from_received_and_evidence_download_detects_mime_and_audits(): void
    {
        Storage::fake('local');

        $pngHeader = "\x89PNG\r\n\x1A\n".str_repeat("\x00", 24);
        $jpegHeader = "\xFF\xD8\xFF\xE0".str_repeat("\x00", 24);

        $this->assertSame(['image/png', 'png'], MemberSupportRequestResource::detectEvidenceMimeAndExtension($pngHeader));
        $this->assertSame(['image/jpeg', 'jpg'], MemberSupportRequestResource::detectEvidenceMimeAndExtension($jpegHeader));
        $this->assertSame(['application/octet-stream', 'bin'], MemberSupportRequestResource::detectEvidenceMimeAndExtension('arbitrary-bytes'));

        $this->assertArrayNotHasKey('received', MemberSupportRequestResource::REPLY_STATUSES);

        $uuid = (string) Str::uuid();
        $evidencePath = 'support-evidence/'.$uuid.'.enc';
        Storage::disk('local')->put($evidencePath, Crypt::encryptString($pngHeader));

        $support = new MemberSupportRequest;
        $support->forceFill([
            'reference' => (string) Str::uuid(),
            'user_id' => $this->member->id,
            'kind' => 'missing_order',
            'status' => 'received',
            'details' => ['order_code' => 'ORD-99', 'message' => 'Đơn hàng chưa hiển thị'],
            'evidence_path' => $evidencePath,
        ])->save();

        $this->actingAsVerifiedAdmin($this->admin);

        // Reply action defaults to 'reviewing' (not 'received') and succeeds cleanly without 409.
        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageMemberSupportRequests::class)
            ->callAction(TestAction::make('respond')->table($support), data: [
                'reply' => 'Đã tiếp nhận và đang đối soát đơn ORD-99 với sàn.',
            ])
            ->assertHasNoActionErrors();

        $support->refresh();
        $this->assertSame('reviewing', $support->status);
        $this->assertSame('Đã tiếp nhận và đang đối soát đơn ORD-99 với sàn.', $support->reply);

        // Evidence download emits image/png with .png filename and audits the download.
        $download = Livewire::actingAs($this->admin, 'admin')
            ->test(ManageMemberSupportRequests::class)
            ->callAction(TestAction::make('evidence')->table($support));

        $download->assertFileDownloaded('evidence-'.$support->reference.'.png', contentType: 'image/png');
        $this->assertDatabaseHas('telegram_operations_audit', [
            'actor_id' => $this->admin->id,
            'action' => 'support_evidence_downloaded',
            'subject' => $support->reference,
        ]);
    }

    public function test_a11_sec22_sec23_edit_user_masks_bank_resets_email_verification_and_guards_merged_users(): void
    {
        AppSetting::current(fresh: true)->update(['admin_operational_reauth_required' => false]);
        $this->actingAsVerifiedAdmin($this->admin);

        // Bank account number is masked in form state and HTML (never plaintext 0123456789).
        $page = Livewire::actingAs($this->admin, 'admin')
            ->test(EditUser::class, ['record' => $this->member->getKey()]);

        $this->assertSame('******6789', $page->get('data.bank_account_number'));
        $this->assertStringNotContainsString('0123456789', $page->html());

        // Changing email resets email_verified_at to null.
        $this->assertNotNull($this->member->email_verified_at);
        $page->fillForm([
            'email' => 'changed-member-b@example.test',
        ])->call('save')->assertHasNoFormErrors();

        $this->member->refresh();
        $this->assertSame('changed-member-b@example.test', $this->member->email);
        $this->assertNull($this->member->email_verified_at);
        // Stored encrypted bank account remains untouched despite masked display.
        $this->assertSame('0123456789', $this->member->bank_account_number);

        // Merged user cannot be edited and does not crash with DomainException.
        $mergedUser = User::factory()->create(['name' => 'Merged Old User']);
        $mergedUser->forceFill(['merged_into_user_id' => $this->member->id])->save();

        Livewire::actingAs($this->admin, 'admin')
            ->test(EditUser::class, ['record' => $mergedUser->getKey()])
            ->assertSee('Đã hợp nhất vào u'.$this->member->id)
            ->fillForm(['name' => 'Attempted Edit'])
            ->call('save');

        $this->assertSame('Merged Old User', $mergedUser->fresh()->name);
    }

    public function test_sec23_send_test_telegram_html_escapes_brand_name(): void
    {
        AppSetting::current(fresh: true)->update([
            'admin_operational_reauth_required' => false,
            'brand_name' => 'Shopee <script>alert(1)</script> & Co',
            'telegram_bot_token' => '555:ESCAPED_TOKEN',
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://api.telegram.org/bot555:ESCAPED_TOKEN/sendMessage' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 101],
            ]),
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'telegram'])
            ->callAction('sendTestTelegram', data: ['chat_id' => '999001'])
            ->assertHasNoActionErrors();

        Http::assertSent(static function ($request): bool {
            $text = (string) ($request->data()['text'] ?? '');

            return str_contains($text, 'Shopee &lt;script&gt;alert(1)&lt;/script&gt; &amp; Co')
                && ! str_contains($text, '<script>');
        });
    }

    public function test_sec04_telegram_center_enforces_step_up_and_supports_audited_risk_review(): void
    {
        config(['services.telegram.outbox_enabled' => true]);
        AppSetting::current(fresh: true)->update(['admin_operational_reauth_required' => true]);
        $this->actingAsVerifiedAdmin($this->admin);

        // Flag pause blocked without valid admin step-up password.
        Livewire::actingAs($this->admin, 'admin')
            ->test(TelegramCenter::class)
            ->set('reason', 'Tạm dừng hàng đợi để bảo trì hệ thống')
            ->set('confirmationPassword', 'wrong-password')
            ->call('changeFlag', 'outbox_enabled', true)
            ->assertHasErrors(['confirmationPassword'])
            ->assertSet('confirmationPassword', '');

        $this->assertDatabaseMissing('telegram_runtime_flags', ['name' => 'outbox_enabled', 'paused' => true]);

        // Flag pause succeeds with valid password and clears password from Livewire state.
        Livewire::actingAs($this->admin, 'admin')
            ->test(TelegramCenter::class)
            ->set('reason', 'Tạm dừng hàng đợi để bảo trì hệ thống')
            ->set('confirmationPassword', 'password')
            ->call('changeFlag', 'outbox_enabled', true)
            ->assertHasNoErrors()
            ->assertSet('confirmationPassword', '');

        $this->assertDatabaseHas('telegram_runtime_flags', ['name' => 'outbox_enabled', 'paused' => true]);
    }

    public function test_a12_member_risk_engine_scores_financial_signals_ignores_vpn_and_never_confiscates_funds(): void
    {
        $engine = app(MemberRiskEngine::class);

        // VPN / IP / multi-device signals are strictly ignored.
        foreach (['vpn_ip', 'ip_change', 'multi_device_login', 'user_agent_change'] as $ignored) {
            $this->assertTrue($engine->isIgnoredSignal($ignored));
            $this->assertNull($engine->recordSignal($this->member, $ignored, MemberRiskEvent::TIER_HIGH, ['ip' => '1.2.3.4']));
        }
        $this->assertDatabaseCount('member_risk_events', 0);

        // Simulate bank change + rapid withdrawals draining >= 80% balance + merge conflict burst.
        $this->member->forceFill([
            'bank_changed_at' => now()->subHours(2),
            'available_balance' => 10000,
        ])->save();

        for ($i = 1; $i <= 3; $i++) {
            Withdrawal::create([
                'user_id' => $this->member->id,
                'amount_vnd' => 50000,
                'fee_vnd' => 0,
                'net_amount_vnd' => 50000,
                'bank_code' => 'VCB',
                'bank_account_number' => '0123456789',
                'bank_account_name' => 'NGUYEN VAN B',
                'transfer_code' => 'RT000000000'.$i,
                'status' => Withdrawal::STATUS_PENDING,
            ]);
        }

        for ($m = 1; $m <= 2; $m++) {
            $req = new AccountMergeRequest;
            $req->forceFill([
                'id' => (string) Str::uuid(),
                'target_user_id' => $this->member->id,
                'token_hash' => hash('sha256', 'risk-merge-'.$m),
                'web_session_hash' => hash('sha256', 'risk-web-'.$m),
                'target_identity' => hash('sha256', 'risk-id-'.$m),
                'status' => 'review',
                'expires_at' => now()->addHour(),
            ])->save();
        }

        $events = $engine->evaluateUser($this->member);
        $codes = array_map(static fn (MemberRiskEvent $e): string => $e->signal_code, $events);

        $this->assertContains(MemberRiskEngine::SIGNAL_RAPID_WITHDRAWAL_RETRIES, $codes);
        $this->assertContains(MemberRiskEngine::SIGNAL_BANK_CHANGE_MAX_PAYOUT, $codes);
        $this->assertContains(MemberRiskEngine::SIGNAL_MERGE_CONFLICT_BURST, $codes);

        // Strict invariant: risk scoring NEVER modifies member balances or wallet transactions.
        $this->assertSame(10000, $this->member->fresh()->available_balance);
        $this->assertSame(25000, $this->member->fresh()->pending_balance);
        $this->assertDatabaseCount('wallet_transactions', 0);

        // Admin review via TelegramCenter audits and transitions event cleanly.
        AppSetting::current(fresh: true)->update(['admin_operational_reauth_required' => false]);
        $this->actingAsVerifiedAdmin($this->admin);
        $firstEvent = $events[0];

        Livewire::actingAs($this->admin, 'admin')
            ->test(TelegramCenter::class)
            ->assertSee('Cảnh báo rủi ro hành vi & tài chính')
            ->set('riskReviewNote', 'Đã kiểm tra và xác minh giao dịch của thành viên.')
            ->call('reviewRiskEvent', $firstEvent->id, MemberRiskEvent::STATUS_REVIEWED)
            ->assertHasNoErrors();

        $firstEvent->refresh();
        $this->assertSame(MemberRiskEvent::STATUS_REVIEWED, $firstEvent->status);
        $this->assertSame($this->admin->id, $firstEvent->reviewed_by);
        $this->assertDatabaseHas('telegram_operations_audit', [
            'actor_id' => $this->admin->id,
            'action' => 'risk_event_reviewed',
            'subject' => 'risk:'.$firstEvent->id.':u'.$this->member->id,
        ]);
    }

    public function test_wave3_risk_engine_scores_unconsumed_otp_failures_using_consumed_at_and_evaluates_safely(): void
    {
        $engine = app(MemberRiskEngine::class);

        // Consumed challenge with 5 attempts must NOT trigger the unconsumed OTP failure spike.
        WithdrawalOtpChallenge::create([
            'user_id' => $this->member->id,
            'channel' => 'telegram',
            'session_hash' => hash('sha256', 'sess-consumed'),
            'identity_fingerprint' => hash('sha256', 'fp-consumed'),
            'idempotency_key' => (string) Str::uuid(),
            'amount_vnd' => 50000,
            'fee_vnd' => 0,
            'net_amount_vnd' => 50000,
            'bank_code' => 'VCB',
            'payout_hash' => hash('sha256', 'payout-consumed'),
            'email_hash' => hash('sha256', 'dest-consumed'),
            'otp_hash' => hash('sha256', '123456'),
            'attempts' => 5,
            'consumed_at' => now()->subMinute(),
            'expires_at' => now()->addMinutes(5),
        ]);

        $this->assertSame([], $engine->evaluateUser($this->member));

        // Unconsumed challenge (consumed_at = null) with attempts >= 5 MUST trigger SIGNAL_OTP_FAILURE_SPIKE.
        WithdrawalOtpChallenge::create([
            'user_id' => $this->member->id,
            'channel' => 'telegram',
            'session_hash' => hash('sha256', 'sess-failed'),
            'identity_fingerprint' => hash('sha256', 'fp-failed'),
            'idempotency_key' => (string) Str::uuid(),
            'amount_vnd' => 50000,
            'fee_vnd' => 0,
            'net_amount_vnd' => 50000,
            'bank_code' => 'VCB',
            'payout_hash' => hash('sha256', 'payout-failed'),
            'email_hash' => hash('sha256', 'dest-failed'),
            'otp_hash' => hash('sha256', '654321'),
            'attempts' => 5,
            'consumed_at' => null,
            'expires_at' => now()->addMinutes(5),
        ]);

        $engine->evaluateSafely($this->member, 'withdrawal_otp');

        $this->assertDatabaseHas('member_risk_events', [
            'user_id' => $this->member->id,
            'signal_code' => MemberRiskEngine::SIGNAL_REPEATED_OTP_FAILURES,
            'tier' => MemberRiskEvent::TIER_MEDIUM,
            'status' => MemberRiskEvent::STATUS_OPEN,
        ]);
        $this->assertSame(150000, $this->member->fresh()->available_balance);
    }

    public function test_wave3_sec01_shopee_data_api_extra_keys_never_hydrate_preserve_on_blank_and_clear_via_action(): void
    {
        AppSetting::current(fresh: true)->update([
            'admin_operational_reauth_required' => true,
            'shopee_data_api_extra_keys' => ['EXTRA_SECRET_ONE_999', 'EXTRA_SECRET_TWO_888'],
        ]);
        $this->actingAsVerifiedAdmin($this->admin);

        $page = Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'shopee']);

        $this->assertSame([], $page->get('data.shopee_data_api_extra_keys'));
        $html = $page->html();
        $this->assertStringNotContainsString('EXTRA_SECRET_ONE_999', $html);
        $this->assertStringNotContainsString('EXTRA_SECRET_TWO_888', $html);
        $this->assertStringContainsString('Đã lưu 2 key bổ sung tại admin', $html);

        // Blank submit preserves existing encrypted extra keys.
        $page->set('data.confirmation_password', 'password')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(
            ['EXTRA_SECRET_ONE_999', 'EXTRA_SECRET_TWO_888'],
            AppSetting::current(fresh: true)->safeDecryptedArray('shopee_data_api_extra_keys'),
        );

        // Explicit step-up clear action wipes stored extra keys.
        $page->callFormComponentAction(
            'shopee_data_api_extra_keys',
            'clear_shopee_data_api_extra_keys',
            data: ['confirmation_password' => 'wrong-password'],
        )->assertHasFormComponentActionErrors(['confirmation_password']);

        $this->assertSame(
            ['EXTRA_SECRET_ONE_999', 'EXTRA_SECRET_TWO_888'],
            AppSetting::current(fresh: true)->safeDecryptedArray('shopee_data_api_extra_keys'),
        );

        $page->callFormComponentAction(
            'shopee_data_api_extra_keys',
            'clear_shopee_data_api_extra_keys',
            data: ['confirmation_password' => 'password'],
        )->assertHasNoFormComponentActionErrors()->assertNotified();

        $this->assertSame([], AppSetting::current(fresh: true)->safeDecryptedArray('shopee_data_api_extra_keys'));
    }

    public function test_wave3_merge_preview_formats_nested_payload_and_all_canonical_codes_and_policy_locks_non_review_statuses(): void
    {
        $this->assertArrayHasKey('issued', AccountMergeRequestResource::STATUS_LABELS);
        $this->assertArrayHasKey('claimed', AccountMergeRequestResource::STATUS_LABELS);

        $canonicalReasons = [
            'identity_conflict',
            'credential_conflict',
            'bank_review',
            'restriction_or_policy',
            'terms_required',
            'pending_withdrawal',
            'open_review',
            'alias_chain',
            'active_shopping',
            'duplicate_order',
            'duplicate_favorite',
            'ledger_mismatch',
        ];

        $preview = [
            'source' => [
                'member_code' => 'u101',
                'available' => 120000,
                'pending' => 30000,
                'orders' => 4,
                'links' => 7,
                'withdrawals' => 1,
            ],
            'target' => [
                'member_code' => 'u202',
                'available' => 50000,
                'pending' => 10000,
                'orders' => 2,
                'links' => 3,
                'withdrawals' => 0,
            ],
            'total' => [
                'available' => 170000,
                'pending' => 40000,
            ],
            'reasons' => $canonicalReasons,
        ];

        $formatted = AccountMergeRequestResource::formatMergePreview($preview);

        $this->assertStringContainsString('120.000 đ', $formatted);
        $this->assertStringContainsString('170.000 đ', $formatted);
        $this->assertStringNotContainsString('{', $formatted);
        $this->assertStringNotContainsString('}', $formatted);
        foreach ($canonicalReasons as $code) {
            $this->assertStringNotContainsString($code, $formatted);
        }

        // AccountMergeRequestPolicy::update must allow ONLY 'review' status.
        foreach (['issued', 'claimed', 'confirmed', 'completed', 'review_closed', 'cancelled', 'expired'] as $lockedStatus) {
            $req = new AccountMergeRequest;
            $req->forceFill([
                'id' => (string) Str::uuid(),
                'target_user_id' => $this->member->id,
                'token_hash' => hash('sha256', 'tok-policy-'.$lockedStatus),
                'web_session_hash' => hash('sha256', 'web-policy-'.$lockedStatus),
                'target_identity' => hash('sha256', 'id-policy-'.$lockedStatus),
                'status' => $lockedStatus,
                'expires_at' => now()->addHour(),
            ])->save();

            $this->assertFalse($this->admin->can('update', $req), "Expected update denied for status {$lockedStatus}");
        }
    }

    public function test_wave3_support_details_formats_kind_and_followups_without_raw_json(): void
    {
        $formatted = MemberSupportRequestResource::formatSupportDetails([
            'kind' => 'missing_order',
            'order_code' => '260501ABCXYZ',
            'message' => 'Đơn mua hôm qua chưa thấy hoàn tiền.',
            'followups' => [
                [
                    'created_at' => '2026-05-01T10:30:00Z',
                    'message' => 'Mình đã gửi thêm ảnh chụp hóa đơn.',
                    'has_evidence' => true,
                ],
            ],
        ]);

        $this->assertStringContainsString('Thiếu đơn hàng', $formatted);
        $this->assertStringContainsString('260501ABCXYZ', $formatted);
        $this->assertStringContainsString('17:30 · 01/05/2026', $formatted);
        $this->assertStringContainsString('Mình đã gửi thêm ảnh chụp hóa đơn.', $formatted);
        $this->assertStringNotContainsString('{', $formatted);
        $this->assertStringNotContainsString('}', $formatted);
        $this->assertStringNotContainsString('missing_order', $formatted);
    }

    public function test_wave3_telegram_center_price_drop_preview_and_scoped_template_reason_error(): void
    {
        AppSetting::current(fresh: true)->update(['admin_operational_reauth_required' => false]);
        $this->actingAsVerifiedAdmin($this->admin);

        Livewire::actingAs($this->admin, 'admin')
            ->test(TelegramCenter::class)
            ->set('templateKind', 'price_drop')
            ->set('templateBody', 'Sản phẩm {product} giảm từ {old_amount} đ xuống {amount} đ.')
            ->assertSee('Sản phẩm Tai nghe Bluetooth không dây giảm từ 350.000 đ xuống 249.000 đ.')
            ->set('templateReason', '')
            ->set('reason', '')
            ->call('saveTemplate')
            ->assertHasErrors(['templateReason'])
            ->assertHasNoErrors(['reason']);
    }
}
