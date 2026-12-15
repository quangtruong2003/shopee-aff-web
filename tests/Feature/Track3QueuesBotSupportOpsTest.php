<?php

namespace Tests\Feature;

use App\Http\Controllers\MemberOperationsController;
use App\Jobs\ConvertTelegramShoppingItem;
use App\Jobs\DeliverMemberNotificationJob;
use App\Jobs\SendTelegramMessageJob;
use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\ConvertedLink;
use App\Models\MemberSupportRequest;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Services\AddLiveTagClient;
use App\Services\MemberNotificationOutbox;
use App\Services\ShoppingPriceAlerts;
use App\Services\ShoppingService;
use App\Services\TelegramBotService;
use App\Services\TelegramShoppingBulk;
use App\Services\TelegramUpdateInbox;
use App\Services\VoucherSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class Track3QueuesBotSupportOpsTest extends TestCase
{
    use RefreshDatabase;

    private const BOT_TOKEN = '123456:track3-fixture-token';

    private const WEBHOOK_SECRET = 'track3-webhook-secret';

    private const APP_URL = 'https://cashback.example.test';

    private int $nextUpdateId = 50000;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => self::APP_URL,
            'services.telegram.bot_token' => self::BOT_TOKEN,
            'services.telegram.bot_username' => 'HoanTienShopeeBot',
            'services.telegram.webhook_secret' => self::WEBHOOK_SECRET,
            'services.telegram.mini_app_enabled' => true,
            'services.telegram.shopping_bulk_enabled' => true,
            'services.telegram.outbox_enabled' => true,
            'services.telegram.order_notifications_enabled' => true,
            'services.telegram.price_alerts_enabled' => true,
            'services.telegram.admin_commands_enabled' => false,
            'shopee.affiliate_id' => '17392840123',
        ]);

        AppSetting::clearCache();
        AppSetting::current(true)->update([
            'brand_name' => 'Hoàn Tiền Shopee',
            'default_cashback_rate' => 70,
            'first_withdrawal_min_vnd' => 50000,
            'subsequent_withdrawal_min_vnd' => 10000,
            'withdrawal_fee_vnd' => 0,
        ]);

        AffiliateAccount::create([
            'name' => 'Track3 Primary Affiliate',
            'affiliate_id' => '17392840123',
            'default_sub2' => 'cb',
            'is_active' => true,
        ]);

        Http::preventStrayRequests();
    }

    public function test_q38_queue_priority_lanes_and_immediate_outbox_delivery_after_commit(): void
    {
        config([
            'queue.default' => 'database',
            'queue.connections.database.connection' => null,
            'queue.connections.database.after_commit' => false,
        ]);

        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 77]], 200)]);

        $user = User::factory()->acceptedTerms()->create(['telegram_id' => 930001]);

        // 1. Webhook update routes to 'interactions' queue.
        app(TelegramUpdateInbox::class)->accept($this->privateMessage($user->telegram_id, '/vi'), self::BOT_TOKEN);
        $this->assertDatabaseHas('jobs', ['queue' => 'interactions']);

        // 2. Bulk conversion routes to 'bulk' queue.
        app(TelegramShoppingBulk::class)->start($user, ['https://shopee.vn/product/100/200']);
        $this->assertDatabaseHas('jobs', ['queue' => 'bulk']);

        // 3. Direct telegram message job defaults to 'notifications' queue.
        SendTelegramMessageJob::dispatch($user->telegram_id, 'Test notification');
        $this->assertDatabaseHas('jobs', ['queue' => 'notifications']);

        // 4. Outbox emit inside rolled-back transaction must NOT dispatch DeliverMemberNotificationJob.
        DB::table('jobs')->delete();
        $outbox = app(MemberNotificationOutbox::class);
        DB::beginTransaction();
        $outbox->emit($user, 'withdrawal_pending', 'rb-1', ['amount' => 50000]);
        DB::rollBack();
        $this->assertDatabaseCount('member_notifications', 0);
        $this->assertDatabaseCount('jobs', 0);

        // 5. Committed critical event dispatches immediately onto 'critical' queue; order event onto 'notifications'.
        DB::transaction(function () use ($outbox, $user): void {
            $outbox->emit($user, 'withdrawal_pending', 'commit-1', ['amount' => 50000]);
            $outbox->emit($user, 'order', 'commit-2', ['code' => 'ORD-T3', 'amount' => 12000]);
        });

        $this->assertDatabaseHas('jobs', ['queue' => 'critical']);
        $this->assertDatabaseHas('jobs', ['queue' => 'notifications']);

        $criticalJob = Queue::connection('database')->pop('critical');
        $this->assertNotNull($criticalJob);
        $criticalJob->fire();
        $criticalJob->delete();

        $this->assertDatabaseHas('member_notifications', [
            'kind' => 'withdrawal_pending',
            'status' => 'delivered',
        ]);
        $this->assertDatabaseHas('member_notifications', [
            'kind' => 'order',
            'status' => 'queued',
        ]);
    }

    public function test_outbox_priority_drain_retention_prune_and_sec13_phishing_filter(): void
    {
        $outbox = app(MemberNotificationOutbox::class);

        // SEC-13 phishing filter must reject handles, Telegram links, and bare domains.
        $phishingSamples = [
            'Đơn {code} hoàn {amount} — liên hệ @fakeadmin để nhận thưởng',
            'Đơn {code} hoàn {amount} — vào t.me/scamgroup ngay',
            'Đơn {code} hoàn {amount} — mở telegram.me/fakebot',
            'Đơn {code} hoàn {amount} — mở tg://resolve?domain=scam',
            'Đơn {code} hoàn {amount} — truy cập www.evil-cashback.com',
            'Đơn {code} hoàn {amount} — nhận tiền tại phish.vn ngay',
            'Đơn {code} hoàn {amount} — đăng nhập tại scam.online',
            'Đơn {code} hoàn {amount} — vui lòng gửi mã OTP cho CSKH',
        ];
        foreach ($phishingSamples as $sample) {
            $this->assertFalse(MemberNotificationOutbox::validTemplate('order', $sample), "Phishing sample was not rejected: {$sample}");
        }
        $this->assertTrue(MemberNotificationOutbox::validTemplate('order', 'Đơn hàng {code} vừa cập nhật. Hoàn tiền dự kiến {amount}.'));

        $user = User::factory()->acceptedTerms()->create(['telegram_id' => 930002]);
        $outbox->emit($user, 'order', 'prio-order', ['code' => 'ORD-LOW', 'amount' => 10000]);
        $outbox->emit($user, 'bank_changed', 'prio-crit');

        $sentTexts = [];
        Http::fake([
            'https://api.telegram.org/*' => function (HttpClientRequest $request) use (&$sentTexts) {
                $sentTexts[] = (string) ($request->data()['text'] ?? '');

                return Http::response(['ok' => true], 200);
            },
        ]);

        $outbox->drain();
        $this->assertCount(2, $sentTexts);
        $this->assertStringContainsString('tài khoản nhận tiền', $sentTexts[0]);
        $this->assertStringContainsString('ORD-LOW', $sentTexts[1]);

        // Retention prune removes >90d terminal notifications while keeping queued and recent rows.
        DB::table('member_notifications')->insert([
            [
                'user_id' => $user->id,
                'event_key' => 'old-delivered',
                'kind' => 'order',
                'body' => 'Old delivered',
                'status' => 'delivered',
                'attempts' => 1,
                'next_attempt_at' => now()->subDays(120),
                'created_at' => now()->subDays(120),
                'updated_at' => now()->subDays(120),
            ],
            [
                'user_id' => $user->id,
                'event_key' => 'old-queued',
                'kind' => 'order',
                'body' => 'Old queued must stay',
                'status' => 'queued',
                'attempts' => 0,
                'next_attempt_at' => now()->subDays(120),
                'created_at' => now()->subDays(120),
                'updated_at' => now()->subDays(120),
            ],
        ]);

        $pruned = $outbox->pruneOld(90);
        $this->assertSame(1, $pruned);
        $this->assertDatabaseMissing('member_notifications', ['event_key' => 'old-delivered']);
        $this->assertDatabaseHas('member_notifications', ['event_key' => 'old-queued']);
        $this->assertDatabaseHas('member_notifications', ['kind' => 'bank_changed', 'status' => 'delivered']);
    }

    public function test_a16_price_drop_alert_includes_sanitized_product_old_and_new_price(): void
    {
        $user = User::factory()->acceptedTerms()->create(['telegram_id' => 930003]);
        $link = ConvertedLink::create([
            'user_id' => $user->id,
            'affiliate_id' => '17392840123',
            'country' => 'vn',
            'shop_id' => '1001',
            'item_id' => '2002',
            'product_name' => 'Tai nghe Bluetooth @scam t.me/fake deal.vn',
            'raw_input' => 'https://shopee.vn/product/1001/2002',
            'clean_landing_url' => 'https://shopee.vn/product/1001/2002',
            'affiliate_link' => 'https://s.shopee.vn/an_redir?origin_link=test',
            'sub_id' => $user->attribution_code.'-cb-tg',
            'source' => ConvertedLink::SOURCE_TELEGRAM,
            'cashback_rate_snapshot' => 70,
            'was_short_link' => false,
        ]);

        DB::table('shopping_favorites')->insert([
            'user_id' => $user->id,
            'country' => 'vn',
            'shop_id' => '1001',
            'item_id' => '2002',
            'converted_link_id' => $link->id,
            'price_alert_enabled' => true,
            'last_price_vnd' => 250000,
            'price_checked_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        AppSetting::current(true)->update([
            'shopee_data_api_key' => 'TRACK3_DATA_KEY',
        ]);

        $mockData = $this->mock(AddLiveTagClient::class);
        $mockData->shouldReceive('getProductData')
            ->once()
            ->with('2002', \Mockery::type(AppSetting::class))
            ->andReturn([
                'ok' => true,
                'data' => [
                    'product_name' => 'Tai nghe Bluetooth @scam t.me/fake deal.vn',
                    'product_price_vnd' => 199000,
                ],
            ]);

        app(ShoppingPriceAlerts::class)->check();

        $notification = DB::table('member_notifications')->where('kind', 'price_drop')->first();
        $this->assertNotNull($notification);
        $this->assertStringContainsString('Tai nghe Bluetooth', $notification->body);
        $this->assertStringContainsString('250.000', $notification->body);
        $this->assertStringContainsString('199.000', $notification->body);
        $this->assertStringNotContainsString('@scam', $notification->body);
        $this->assertStringNotContainsString('t.me', $notification->body);
        $this->assertStringNotContainsString('deal.vn', $notification->body);
    }

    public function test_a10_support_needs_info_reply_and_sec11_gd_polyglot_sanitization(): void
    {
        Storage::fake('local');
        $owner = User::factory()->acceptedTerms()->create(['telegram_id' => 930004]);
        $other = User::factory()->acceptedTerms()->create(['telegram_id' => 930005]);
        $token = $this->launchMiniApp($owner->telegram_id);

        $polyglotPng = $this->createPolyglotPng('<?php echo "POLYGLOT_MARKER"; ?>');

        // 1. Submit initial support request with polyglot PNG.
        $ref = $this->withToken($token)
            ->post('/api/telegram/mini-app/member/support', [
                'kind' => 'general',
                'message' => 'Đơn hàng cần kiểm tra',
                'evidence' => $polyglotPng,
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('reference');

        $record = MemberSupportRequest::query()->where('reference', $ref)->firstOrFail();
        $initialPath = (string) $record->evidence_path;
        $decrypted = Crypt::decryptString((string) Storage::disk('local')->get($initialPath));
        $this->assertNotFalse(getimagesizefromstring($decrypted));
        $this->assertStringNotContainsString('POLYGLOT_MARKER', $decrypted);
        $this->assertStringNotContainsString('<?php', $decrypted);

        // 2. Cannot reply while status is 'received' (409).
        $this->withToken($token)
            ->postJson('/api/telegram/mini-app/member/support/'.$ref.'/reply', ['message' => 'Chưa đến lượt'])
            ->assertConflict();

        // 3. Admin sets status to 'needs_info'; foreign user still gets 404.
        $record->forceFill(['status' => 'needs_info', 'reply' => 'Vui lòng gửi thêm ảnh hóa đơn'])->save();
        $this->actingAs($other)
            ->postJson('/profile/activity/data/support/'.$ref.'/reply', ['message' => 'IDOR attempt'])
            ->assertNotFound();

        // 4. Owner submits follow-up with replacement JPEG containing polyglot payload -> transitions to 'reviewing'.
        $polyglotJpg = $this->createPolyglotJpeg('<?php system("id"); ?>EXIF_POISON');
        $this->withToken($token)
            ->post('/api/telegram/mini-app/member/support/'.$ref.'/reply', [
                'message' => 'Đã bổ sung ảnh hóa đơn đầy đủ',
                'evidence' => $polyglotJpg,
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('status', 'reviewing');

        $record->refresh();
        $this->assertSame('reviewing', $record->status);
        $this->assertCount(1, $record->details['followups'] ?? []);
        $this->assertSame('Đã bổ sung ảnh hóa đơn đầy đủ', $record->details['followups'][0]['message']);
        $this->assertTrue($record->details['followups'][0]['has_evidence']);
        $this->assertNotSame($initialPath, $record->evidence_path);
        Storage::disk('local')->assertMissing($initialPath);

        $newDecrypted = Crypt::decryptString((string) Storage::disk('local')->get((string) $record->evidence_path));
        $this->assertNotFalse(getimagesizefromstring($newDecrypted));
        $this->assertStringNotContainsString('EXIF_POISON', $newDecrypted);
        $this->assertStringNotContainsString('<?php', $newDecrypted);
    }

    public function test_a21_mini_app_and_web_privacy_export_includes_merged_ledger_and_escapes_csv(): void
    {
        $canonical = User::factory()->acceptedTerms()->create([
            'name' => '=CMD("calc")',
            'telegram_id' => 930006,
        ]);
        $mergedAlias = User::factory()->acceptedTerms()->create([
            'merged_into_user_id' => $canonical->id,
        ]);

        $mergeRequestId = (string) Str::uuid();
        DB::table('account_merge_requests')->insert([
            'id' => $mergeRequestId,
            'target_user_id' => $canonical->id,
            'source_user_id' => $mergedAlias->id,
            'token_hash' => hash('sha256', 'merge-token-fixture'),
            'web_session_hash' => hash('sha256', 'web-session-fixture'),
            'target_identity' => hash('sha256', 'target-identity-fixture'),
            'status' => 'completed',
            'expires_at' => now()->addHour(),
            'completed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('attribution_aliases')->insert([
            'source_user_id' => $mergedAlias->id,
            'canonical_user_id' => $canonical->id,
            'attribution_code' => $mergedAlias->attribution_code,
            'merge_request_id' => $mergeRequestId,
            'created_at' => now(),
        ]);

        CashbackOrder::create([
            'unique_item_key' => 'PRIV-ORD-1',
            'user_id' => $canonical->id,
            'order_id' => '=HYPERLINK("http://evil")',
            'item_name' => '+SUM(A1:A2)',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'order_amount_vnd' => 150000,
            'net_commission_vnd' => 15000,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 10500,
            'ordered_at' => now()->subDay(),
        ]);

        WalletTransaction::create([
            'user_id' => $mergedAlias->id,
            'type' => WalletTransaction::TYPE_UNLOCK_TO_AVAILABLE,
            'balance_bucket' => WalletTransaction::BUCKET_AVAILABLE,
            'amount_vnd' => 10500,
            'balance_before' => 0,
            'balance_after' => 10500,
            'note' => 'Alias historical unlock',
        ]);

        ConvertedLink::create([
            'user_id' => $canonical->id,
            'affiliate_id' => '17392840123',
            'country' => 'vn',
            'shop_id' => '100',
            'item_id' => '200',
            'product_name' => '@EVIL_FORMULA',
            'raw_input' => 'https://shopee.vn/product/100/200',
            'clean_landing_url' => 'https://shopee.vn/product/100/200',
            'affiliate_link' => 'https://s.shopee.vn/an_redir?origin_link=test',
            'sub_id' => $canonical->attribution_code.'-cb-tg',
            'source' => ConvertedLink::SOURCE_TELEGRAM,
            'cashback_rate_snapshot' => 70,
            'was_short_link' => false,
        ]);

        $token = $this->launchMiniApp($canonical->telegram_id);

        // JSON export via Mini App includes merged alias wallet ledger with strict security headers.
        $jsonResp = $this->withToken($token)
            ->get('/api/telegram/mini-app/member/privacy/export/json')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', (string) $jsonResp->headers->get('Cache-Control'));

        $payload = json_decode((string) $jsonResp->streamedContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(1, $payload['orders']);
        $this->assertCount(1, $payload['wallet']);
        $this->assertSame($mergedAlias->id, $payload['wallet'][0]['user_id']);
        $this->assertSame('=HYPERLINK("http://evil")', $payload['orders'][0]['order_id']);

        // CSV export escapes dangerous leading characters (=, +, -, @).
        $csvResp = $this->actingAs($canonical)
            ->get('/profile/activity/data/privacy/export/csv')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $csvBody = (string) $csvResp->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $csvBody);
        $this->assertStringContainsString("'+SUM(A1:A2)", $csvBody);
        $this->assertStringContainsString("'@EVIL_FORMULA", $csvBody);

        // Invalid format rejected with 404.
        $this->withToken($token)->get('/api/telegram/mini-app/member/privacy/export/xml')->assertNotFound();
    }

    public function test_sec12_admin_bot_commands_disabled_by_default_and_clean_customer_copy(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 10]], 200)]);

        $admin = User::factory()->acceptedTerms()->create(['telegram_id' => 930010, 'is_admin' => true]);
        $member = User::factory()->acceptedTerms()->create(['telegram_id' => 930011, 'is_admin' => false]);
        $canonical = User::factory()->acceptedTerms()->create(['telegram_id' => 930012]);
        $mergedAdmin = User::factory()->acceptedTerms()->create([
            'telegram_id' => 930013,
            'is_admin' => true,
            'merged_into_user_id' => $canonical->id,
        ]);

        // Default admin_commands_enabled = false blocks even active admins on all 4 commands + sync callback.
        foreach (['/thongke', '/dongbo 7', '/thitruong tai nghe', '/giolive rising'] as $cmd) {
            $this->postWebhook($this->privateMessage($admin->telegram_id, $cmd))->assertOk();
        }
        $this->postWebhook($this->callbackQuery($admin->telegram_id, 'sync:confirm:7'))->assertOk();

        $sent = $this->recordedTelegram('sendMessage');
        $this->assertCount(4, $sent);
        foreach ($sent as $msg) {
            $this->assertStringContainsString('hiện đang tắt', $msg['text']);
        }

        // Merged admin cannot invoke admin commands even when admin_commands_enabled = true (0 replies sent).
        config(['services.telegram.admin_commands_enabled' => true]);
        $this->postWebhook($this->privateMessage($mergedAdmin->telegram_id, '/thongke'))->assertOk();
        $this->assertCount(4, $this->recordedTelegram('sendMessage'));

        // Regular member /myid hides ADMIN_TELEGRAM_IDS env hint; /deal & /gia never leak "AddLiveTag".
        $this->postWebhook($this->privateMessage($member->telegram_id, '/myid'))->assertOk();
        $this->postWebhook($this->privateMessage($member->telegram_id, '/deal tai nghe'))->assertOk();
        $this->postWebhook($this->privateMessage($member->telegram_id, '/gia 123456'))->assertOk();

        $sent = $this->recordedTelegram('sendMessage');
        $this->assertStringNotContainsString('ADMIN_TELEGRAM_IDS', $sent[4]['text']);
        $this->assertStringNotContainsString('AddLiveTag', $sent[5]['text']);
        $this->assertStringNotContainsString('AddLiveTag', $sent[6]['text']);
    }

    public function test_a13_telegram_blocked_cleared_on_dm_and_callback_and_ux22_onboarding_gate(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 55]], 200)]);

        $accepted = User::factory()->acceptedTerms()->create(['telegram_id' => 930020]);
        DB::table('member_notification_preferences')->insert([
            'user_id' => $accepted->id,
            'orders' => true,
            'wallet' => true,
            'email_fallback' => false,
            'telegram_blocked' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->postWebhook($this->privateMessage($accepted->telegram_id, '/vi'))->assertOk();
        $this->assertDatabaseHas('member_notification_preferences', ['user_id' => $accepted->id, 'telegram_blocked' => false]);

        DB::table('member_notification_preferences')->where('user_id', $accepted->id)->update(['telegram_blocked' => true]);
        $this->postWebhook($this->callbackQuery($accepted->telegram_id, 'tf:deadbeefdeadbeef:home'))->assertOk();
        $this->assertDatabaseHas('member_notification_preferences', ['user_id' => $accepted->id, 'telegram_blocked' => false]);

        // UX-22: Unaccepted user running /vi sees onboarding terms; /hotro remains accessible.
        $newUser = User::factory()->create(['telegram_id' => 930021]);
        $this->postWebhook($this->privateMessage($newUser->telegram_id, '/vi'))->assertOk();
        $this->postWebhook($this->privateMessage($newUser->telegram_id, '/hotro'))->assertOk();

        $sent = $this->recordedTelegram('sendMessage');
        $lastTwo = array_slice($sent, -2);
        $this->assertStringContainsString('Không cần email', $lastTwo[0]['text']);
        $this->assertStringNotContainsString('Ví hoàn tiền', $lastTwo[0]['text']);
        $this->assertStringContainsString('Hỗ trợ CSKH', $lastTwo[1]['text']);

        // UX-24: setMyCommands registers extended slash command list.
        app(TelegramBotService::class)->setMyCommands();
        Http::assertSent(function (HttpClientRequest $req): bool {
            if (! str_ends_with($req->url(), '/setMyCommands')) {
                return false;
            }
            $commands = collect($req->data()['commands'] ?? [])->pluck('command')->all();

            return in_array('giaodich', $commands, true)
                && in_array('lenhrut', $commands, true)
                && in_array('voucher', $commands, true)
                && in_array('yeuthich', $commands, true)
                && in_array('cancel', $commands, true)
                && in_array('back', $commands, true);
        });
    }

    public function test_ux13_single_link_error_retry_is_owner_scoped_and_single_use(): void
    {
        $owner = User::factory()->acceptedTerms()->create(['telegram_id' => 930030]);
        $other = User::factory()->acceptedTerms()->create(['telegram_id' => 930031]);

        Http::fake([
            'https://s.shopee.vn/failonce' => Http::sequence()
                ->push('', 500)
                ->push('', 302, ['Location' => 'https://shopee.vn/San-Pham-Retry-i.111222.333444']),
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 88]], 200),
        ]);

        // Initial attempt fails -> instant ACK edited with retry callback button.
        $this->postWebhook($this->privateMessage($owner->telegram_id, 'https://s.shopee.vn/failonce'))->assertOk();
        $edits = $this->recordedTelegram('editMessageText');
        $this->assertCount(1, $edits);
        $callbackData = (string) ($edits[0]['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? '');
        $this->assertMatchesRegularExpression('/\Ashop:retry_single:[0-9a-f]{16}\z/', $callbackData);

        // Another user tapping the retry token gets rejected and token remains intact for owner.
        $this->postWebhook($this->callbackQuery($other->telegram_id, $callbackData))->assertOk();
        $this->assertDatabaseCount('converted_links', 0);

        // Owner taps retry -> succeeds and consumes token.
        $this->postWebhook($this->callbackQuery($owner->telegram_id, $callbackData))->assertOk();
        $this->assertDatabaseCount('converted_links', 1);

        // Second tap by owner does NOT re-convert (token already consumed).
        $this->postWebhook($this->callbackQuery($owner->telegram_id, $callbackData))->assertOk();
        $this->assertDatabaseCount('converted_links', 1);
    }

    public function test_ux14_a18_l6_batched_bulk_cancel_cap_and_consolidated_bot_progress(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 123]], 200)]);

        $user = User::factory()->acceptedTerms()->create(['telegram_id' => 930040]);
        $other = User::factory()->acceptedTerms()->create(['telegram_id' => 930041]);
        $token = $this->launchMiniApp($user->telegram_id);

        // 1. Batched POST /bulk accepts { inputs } in one request.
        $resp = $this->withToken($token)
            ->postJson('/api/telegram/mini-app/shopping/bulk', [
                'inputs' => [
                    'https://shopee.vn/product/100/101',
                    'https://shopee.vn/product/100/102',
                ],
            ])
            ->assertOk();
        $this->assertCount(2, $resp->json('items'));
        $this->assertTrue($resp->json('items.0.ok'));
        $this->assertTrue($resp->json('items.1.ok'));

        // 2. Consolidated Bot progress + cancel batch (using database queue so queued items stay pending until worker runs).
        config([
            'queue.default' => 'database',
            'queue.connections.database.connection' => null,
            'queue.connections.database.after_commit' => false,
        ]);
        $bulk = app(TelegramShoppingBulk::class);
        $batchId = $bulk->start($user, [
            'https://shopee.vn/product/200/201',
            'https://shopee.vn/product/200/202',
        ], 123);

        $firstItemId = (int) DB::table('telegram_shopping_items')
            ->where('batch_id', $batchId)
            ->orderBy('position')
            ->value('id');
        (new ConvertTelegramShoppingItem($firstItemId))->handle(app(ShoppingService::class), app(TelegramBotService::class));

        $edits = $this->recordedTelegram('editMessageText');
        $this->assertNotEmpty($edits);
        $this->assertStringContainsString('#1.', $edits[0]['text']);

        // Foreign user cannot cancel owner's batch.
        $this->actingAs($other)->deleteJson('/shopping/data/bulk/'.$batchId)->assertOk()->assertJsonPath('cancelled', 0);
        // Owner cancels remaining queued item via API.
        $this->withToken($token)->deleteJson('/api/telegram/mini-app/shopping/bulk/'.$batchId)->assertOk()->assertJsonPath('cancelled', 1);
        $this->assertDatabaseHas('telegram_shopping_items', ['batch_id' => $batchId, 'position' => 2, 'status' => 'discarded']);

        // 3. L6: Active cap (MAX_ACTIVE_ITEMS = 20) rejects overflow with 429.
        $bulk->start($user, array_map(fn (int $i): string => "https://shopee.vn/product/300/{$i}", range(1, 10)));
        $bulk->start($user, array_map(fn (int $i): string => "https://shopee.vn/product/301/{$i}", range(1, 10)));
        try {
            $bulk->start($user, ['https://shopee.vn/product/302/1']);
            $this->fail('Expected active bulk item cap to throw 429 HttpException.');
        } catch (HttpException $e) {
            $this->assertSame(429, $e->getStatusCode());
        }
    }

    public function test_cache_prune_expired_command_deletes_only_expired_rows(): void
    {
        config(['cache.default' => 'database']);

        $now = now()->timestamp;
        DB::table('cache')->insert([
            ['key' => 'expired-key-1', 'value' => 'a', 'expiration' => $now - 60],
            ['key' => 'expired-key-2', 'value' => 'b', 'expiration' => $now - 1],
            ['key' => 'telegram:update:99999', 'value' => '1', 'expiration' => $now + 3600],
        ]);

        $this->artisan('cache:prune-expired')->assertSuccessful();

        $this->assertDatabaseMissing('cache', ['key' => 'expired-key-1']);
        $this->assertDatabaseMissing('cache', ['key' => 'expired-key-2']);
        $this->assertDatabaseHas('cache', ['key' => 'telegram:update:99999']);
    }

    public function test_voucher_sync_auth_cooldown_stops_403_spam_and_clears_on_token_rotation(): void
    {
        AppSetting::current(true)->update([
            'accesstrade_api_token' => 'bad-token-v1',
            'accesstrade_shopee_merchant' => 'shopee',
            'addlivetag_vouchers_enabled' => false,
        ]);

        Http::fake([
            VoucherSyncService::AT_URL.'*' => Http::sequence()
                ->push(['message' => 'Invalid token'], 403)
                ->push(['data' => [
                    ['id' => 'v1', 'name' => 'Mã Shopee 20K', 'domain' => 'shopee.vn', 'coupons' => [['coupon_code' => 'SHP20K']]],
                ]], 200)
                ->push(['data' => []], 200),
        ]);

        $sync = app(VoucherSyncService::class);

        // First call hits 403 -> fails and arms 60-min cooldown.
        $first = $sync->sync();
        $this->assertFalse($first['accesstrade']['ok']);
        Http::assertSentCount(1);

        // Second call within cooldown skips remote HTTP cleanly.
        $second = $sync->sync();
        $this->assertTrue($second['accesstrade']['ok']);
        $this->assertTrue($second['accesstrade']['skipped'] ?? false);
        Http::assertSentCount(1);

        // Rotating token changes cache key so next sync immediately proceeds and succeeds.
        AppSetting::current(true)->update(['accesstrade_api_token' => 'rotated-token-v2']);
        $third = $sync->sync();
        $this->assertTrue($third['accesstrade']['ok']);
        $this->assertSame(1, $third['accesstrade']['count']);
    }

    public function test_t07_readiness_strict_vs_cutover_and_webhook_refuses_active_poll_lock(): void
    {
        config([
            'app.url' => 'https://hoantienshopee.online',
            'mail.default' => 'smtp',
            'queue.default' => 'database',
            'queue.connections.database.connection' => null,
            'queue.connections.database.after_commit' => false,
            'queue.connections.database.retry_after' => 120,
            'cache.default' => 'database',
            'services.telegram.financial_writes_enabled' => false,
        ]);
        AppSetting::clearCache();

        app()->instance('env', 'production');
        try {
            // Dark-launch: --strict passes while financial_writes_enabled = false, --cutover fails.
            $this->artisan('telegram:readiness', ['--strict' => true])->assertSuccessful();
            $this->artisan('telegram:readiness', ['--cutover' => true])->assertFailed();

            // Cutover: once financial_writes_enabled = true, --cutover passes.
            config(['services.telegram.financial_writes_enabled' => true]);
            $this->artisan('telegram:readiness', ['--cutover' => true])->assertSuccessful();
        } finally {
            app()->instance('env', 'testing');
        }

        // Polling lock conflict refuses telegram:set-webhook.
        $lockPath = storage_path('app/private/telegram-poll.lock');
        if (! is_dir(dirname($lockPath))) {
            mkdir(dirname($lockPath), 0755, true);
        }
        $handle = fopen($lockPath, 'c');
        $this->assertNotFalse($handle);
        $this->assertTrue(flock($handle, LOCK_EX | LOCK_NB));
        try {
            $this->artisan('telegram:set-webhook')->assertFailed();
            Http::assertNothingSent();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public function test_mini_app_csp_headers_and_merged_user_session_rejection(): void
    {
        $canonical = User::factory()->acceptedTerms()->create(['telegram_id' => 930050]);
        $merged = User::factory()->acceptedTerms()->create([
            'telegram_id' => 930051,
            'merged_into_user_id' => $canonical->id,
        ]);

        // Mini App frame-ancestors includes webk + webz; /shopping sends Referrer-Policy: no-referrer.
        $miniAppResp = $this->get('/telegram/mini-app')->assertOk();
        $csp = (string) $miniAppResp->headers->get('Content-Security-Policy');
        $this->assertStringContainsString('https://webk.telegram.org', $csp);
        $this->assertStringContainsString('https://webz.telegram.org', $csp);

        $this->actingAs($canonical)
            ->get('/shopping')
            ->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer');

        // Existing session token for a user that was subsequently merged is rejected with 401.
        $active = User::factory()->acceptedTerms()->create(['telegram_id' => 930052]);
        $token = $this->launchMiniApp($active->telegram_id);
        $active->forceFill(['merged_into_user_id' => $canonical->id])->save();
        $this->withToken($token)->getJson('/api/telegram/mini-app/account')->assertUnauthorized();

        // Direct launch for merged telegram_id must not create a session for the merged record.
        $mergedInitData = $this->signedInitData($merged->telegram_id);
        $launchResp = $this->postJson('/api/telegram/mini-app/session', ['init_data' => $mergedInitData]);
        $this->assertNotSame(201, $launchResp->status(), 'Merged account must not receive a fresh Mini App session.');

        // ARCH-W2-10: Merged user hitting MemberOperationsController & ShoppingController receives 401 (not 404).
        $this->withToken($token)->getJson('/api/telegram/mini-app/member/inbox')->assertUnauthorized();
        $this->withToken($token)->getJson('/api/telegram/mini-app/shopping/history')->assertUnauthorized();

        // SEC-W2-09: Account recovery routes send no-store + no-referrer (for guest users).
        auth()->logout();
        $forgotResp = $this->get('/forgot-password')->assertOk()->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', (string) $forgotResp->headers->get('Cache-Control'));
        $recoveryResp = $this->postJson('/account/recovery/send', ['email' => 'not-an-email'])
            ->assertUnprocessable()
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', (string) $recoveryResp->headers->get('Cache-Control'));
    }

    public function test_sec_w2_01_privacy_export_masks_bank_omits_ip_and_requires_web_reauth_when_enabled(): void
    {
        $user = User::factory()->acceptedTerms()->create([
            'telegram_id' => 930060,
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'NGUYEN VAN TEST',
        ]);

        Withdrawal::create([
            'user_id' => $user->id,
            'amount_vnd' => 50000,
            'fee_vnd' => 0,
            'net_amount_vnd' => 50000,
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'NGUYEN VAN TEST',
            'transfer_code' => 'HOANTIENW3',
            'status' => Withdrawal::STATUS_PAID,
            'processed_at' => now()->subHour(),
        ]);

        ConvertedLink::create([
            'user_id' => $user->id,
            'affiliate_id' => '17392840123',
            'country' => 'vn',
            'shop_id' => '111',
            'item_id' => '222',
            'product_name' => 'San Pham Test',
            'raw_input' => 'https://shopee.vn/product/111/222',
            'clean_landing_url' => 'https://shopee.vn/product/111/222',
            'affiliate_link' => 'https://s.shopee.vn/an_redir?origin_link=test',
            'sub_id' => $user->attribution_code.'-cb-tg',
            'source' => ConvertedLink::SOURCE_TELEGRAM,
            'cashback_rate_snapshot' => 70,
            'was_short_link' => false,
            'ip_address' => '203.0.113.42',
        ]);

        $token = $this->launchMiniApp($user->telegram_id);
        $jsonResp = $this->withToken($token)->get('/api/telegram/mini-app/member/privacy/export/json')->assertOk();
        $rawJson = (string) $jsonResp->streamedContent();
        $this->assertStringNotContainsString('0123456789', $rawJson);
        $this->assertStringNotContainsString('203.0.113.42', $rawJson);
        $payload = json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('•••• 6789', $payload['account']['bank_account_number']);
        $this->assertSame('•••• 6789', $payload['withdrawals'][0]['bank_account_number']);
        $this->assertArrayNotHasKey('ip_address', $payload['links'][0]);

        $withdrawCsv = (string) $this->withToken($token)->get('/api/telegram/mini-app/member/privacy/export/withdrawals')->assertOk()->streamedContent();
        $this->assertStringNotContainsString('0123456789', $withdrawCsv);
        $this->assertStringContainsString('•••• 6789', $withdrawCsv);

        // When profile_reauth_required is true, Web privacy export requires privacy step-up grant.
        AppSetting::current(true)->update(['profile_reauth_required' => true]);
        $this->actingAs($user)
            ->getJson('/profile/activity/data/privacy/export/json')
            ->assertStatus(422);
    }

    public function test_sec_w2_02_progressive_jpeg_inter_scan_exif_stripped_and_over_6mp_png_rejected(): void
    {
        Storage::fake('local');
        $user = User::factory()->acceptedTerms()->create(['telegram_id' => 930061]);
        $token = $this->launchMiniApp($user->telegram_id);

        // Build a minimal valid 2500x2500 (>6MP) PNG (exceeds 6,000,000 pixels while <= 2560px edge).
        $ihdrData = pack('NNCCCCC', 2500, 2500, 8, 2, 0, 0, 0);
        $oversizedPng = "\x89PNG\r\n\x1a\n"
            .$this->pngChunk('IHDR', $ihdrData)
            .$this->pngChunk('IDAT', gzcompress("\x00\x00\x00\x00"))
            .$this->pngChunk('IEND', '');
        $upload = UploadedFile::fake()->createWithContent('bomb.png', $oversizedPng);
        $this->withToken($token)
            ->post('/api/telegram/mini-app/member/support', [
                'kind' => 'general',
                'message' => 'Upload 6.25MP image',
                'evidence' => $upload,
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable();

        // Synthetic progressive multi-scan JPEG containing pre-scan APP1 + inter-scan APP1/COM + trailing polyglot.
        $makeSeg = static fn (int $marker, string $body): string => "\xFF".chr($marker).pack('n', strlen($body) + 2).$body;
        $progressive = "\xFF\xD8"
            .$makeSeg(0xE1, "Exif\x00\x00PRE_SCAN_GPS_SECRET")
            .$makeSeg(0xC2, "\x08\x00\x01\x00\x01\x01\x01\x11\x00") // SOF2 (progressive)
            .$makeSeg(0xDA, "\x01\x01\x00\x00\x00\x00")."\x12\xFF\x00\x34" // Scan 1 with stuffed 0xFF 0x00
            .$makeSeg(0xE1, "Exif\x00\x00INTER_SCAN_EXIF_LEAK")
            .$makeSeg(0xFE, 'INTER_SCAN_COMMENT_LEAK')
            .$makeSeg(0xDA, "\x01\x01\x00\x01\x3F\x00")."\x56\xFF\xD0\x78" // Scan 2 with RST0
            ."\xFF\xD9"
            .'<?php echo "TRAILING_POLYGLOT"; ?>';

        $stripped = MemberOperationsController::stripJpegMetadata($progressive);
        $this->assertNotNull($stripped);
        $this->assertStringStartsWith("\xFF\xD8", $stripped);
        $this->assertStringEndsWith("\xFF\xD9", $stripped);
        $this->assertStringNotContainsString('PRE_SCAN_GPS_SECRET', $stripped);
        $this->assertStringNotContainsString('INTER_SCAN_EXIF_LEAK', $stripped);
        $this->assertStringNotContainsString('INTER_SCAN_COMMENT_LEAK', $stripped);
        $this->assertStringNotContainsString('TRAILING_POLYGLOT', $stripped);
        // Both scans preserved cleanly.
        $this->assertStringContainsString("\x12\xFF\x00\x34", $stripped);
        $this->assertStringContainsString("\x56\xFF\xD0\x78", $stripped);

        // Hardened PNG stripper rejects duplicate IHDR and non-empty IEND.
        $smallIhdr = pack('NNCCCCC', 1, 1, 8, 2, 0, 0, 0);
        $dupIhdrPng = "\x89PNG\r\n\x1a\n"
            .$this->pngChunk('IHDR', $smallIhdr)
            .$this->pngChunk('IHDR', $smallIhdr)
            .$this->pngChunk('IDAT', gzcompress("\x00\x00\x00\x00"))
            .$this->pngChunk('IEND', '');
        $this->assertNull(MemberOperationsController::stripPngMetadata($dupIhdrPng));

        $badIendPng = "\x89PNG\r\n\x1a\n"
            .$this->pngChunk('IHDR', $smallIhdr)
            .$this->pngChunk('IDAT', gzcompress("\x00\x00\x00\x00"))
            .$this->pngChunk('IEND', 'POISON');
        $this->assertNull(MemberOperationsController::stripPngMetadata($badIendPng));
    }

    public function test_sec_w2_03_and_07_admin_duyet_bulk_gated_and_callbacks_require_terms(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 11]], 200)]);

        $admin = User::factory()->acceptedTerms()->create(['telegram_id' => 930062, 'is_admin' => true]);
        $unaccepted = User::factory()->create(['telegram_id' => 930063]);

        // SEC-W2-03: With default admin_commands_enabled = false, /duyet, '🏦 Duyệt rút', /bulk, and multi-link admin bulk are blocked.
        $this->postWebhook($this->privateMessage($admin->telegram_id, '/duyet'))->assertOk();
        $this->postWebhook($this->privateMessage($admin->telegram_id, '🏦 Duyệt rút'))->assertOk();
        $this->postWebhook($this->privateMessage($admin->telegram_id, '/bulk promo https://shopee.vn/product/10/20'))->assertOk();
        $this->postWebhook($this->privateMessage($admin->telegram_id, "Deal:\nhttps://shopee.vn/product/10/21\nhttps://shopee.vn/product/10/22"))->assertOk();

        $sent = $this->recordedTelegram('sendMessage');
        $this->assertStringContainsString('hiện đang tắt', $sent[0]['text']);
        $this->assertStringContainsString('hiện đang tắt', $sent[1]['text']);
        $this->assertStringContainsString('hiện đang tắt', $sent[2]['text']);
        // Multi-link paste by admin while admin_commands_enabled=false must NOT run admin caption replacement.
        $this->assertStringNotContainsString('Deal:', $sent[3]['text']);

        // SEC-W2-07: Unaccepted user tapping price:*, menu:keyboard, nav:wallet gets onboarding prompt, not wallet/price data.
        $this->postWebhook($this->callbackQuery($unaccepted->telegram_id, 'price:123456'))->assertOk();
        $this->postWebhook($this->callbackQuery($unaccepted->telegram_id, 'menu:keyboard'))->assertOk();
        $this->postWebhook($this->callbackQuery($unaccepted->telegram_id, 'nav:wallet'))->assertOk();

        $allSent = $this->recordedTelegram('sendMessage');
        $forUnaccepted = array_values(array_filter($allSent, static fn (array $m): bool => (int) ($m['chat_id'] ?? 0) === 930063));
        $this->assertNotEmpty($forUnaccepted);
        foreach ($forUnaccepted as $msg) {
            $this->assertStringContainsString('Không cần email', $msg['text']);
        }
    }

    public function test_arch_w2_04_bulk_progress_handles_not_modified_and_persists_fallback_message_id(): void
    {
        config([
            'queue.default' => 'database',
            'queue.connections.database.connection' => null,
            'queue.connections.database.after_commit' => false,
        ]);

        $user = User::factory()->acceptedTerms()->create(['telegram_id' => 930064]);
        $bulk = app(TelegramShoppingBulk::class);
        $bot = app(TelegramBotService::class);
        $batchId = $bulk->start($user, ['https://shopee.vn/product/500/501'], 500);

        Http::fake([
            'https://api.telegram.org/*/editMessageText' => Http::sequence()
                ->push(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: message is not modified'], 400)
                ->push(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: message to edit not found'], 400)
                ->push(['ok' => true, 'result' => ['message_id' => 777]], 200),
            'https://api.telegram.org/*/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 777]], 200),
        ]);

        // 1. "message is not modified" must NOT fall through to sendMessage() spam.
        $bot->renderBulkProgress($user->telegram_id, $batchId, 500);
        $this->assertCount(0, $this->recordedTelegram('sendMessage'));

        // 2. "message to edit not found" sends replacement message AND persists new message_id (777).
        $bot->renderBulkProgress($user->telegram_id, $batchId, 500);
        $this->assertCount(1, $this->recordedTelegram('sendMessage'));
        $this->assertSame(777, $bulk->progressMessageId($batchId));

        // 3. Next render edits message 777 directly without sending another message.
        $bot->renderBulkProgress($user->telegram_id, $batchId);
        $this->assertCount(1, $this->recordedTelegram('sendMessage'));
        $edits = $this->recordedTelegram('editMessageText');
        $this->assertSame(777, $edits[2]['message_id']);
    }

    public function test_sec_w2_05_outbox_blocks_tg_scheme_shorteners_and_fullwidth_homoglyphs(): void
    {
        $badTemplates = [
            'Đơn {code} hoàn {amount} — mở tg:resolve?domain=scam',
            'Đơn {code} hoàn {amount} — truy cập bit.ly/scam ngay',
            'Đơn {code} hoàn {amount} — nhận thưởng tại evil.co',
            'Đơn {code} hoàn {amount} — liên hệ ＠fakeadmin',
            'Đơn {code} hoàn {amount} — vào t．me／scamgroup',
            'Đơn {code} hoàn {amount} — mở ｂｉｔ．ｌｙ／phish',
            'Đơn {code} hoàn {amount} — mở tg：resolve?domain=bad',
        ];
        foreach ($badTemplates as $sample) {
            $this->assertFalse(MemberNotificationOutbox::validTemplate('order', $sample), "Bypassed SEC-W2-05: {$sample}");
        }

        // Legitimate Vietnamese amounts with thousands dot must remain valid.
        $this->assertTrue(MemberNotificationOutbox::validTemplate('order', 'Đơn {code} vừa cập nhật 125.000 đ — hoàn {amount} đ.'));

        $sanitized = MemberNotificationOutbox::sanitizeProductName('Áo khoác bit.ly/x tg:resolve?domain=y t．me／z ＠bad');
        $this->assertSame('Áo khoác', $sanitized);
    }

    private function pngChunk(string $type, string $data): string
    {
        return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data) & 0xFFFFFFFF);
    }

    private function launchMiniApp(int $telegramId): string
    {
        return (string) $this->postJson('/api/telegram/mini-app/session', [
            'init_data' => $this->signedInitData($telegramId),
        ])->assertCreated()->json('token');
    }

    private function signedInitData(int $telegramId): string
    {
        $fields = [
            'auth_date' => (string) now()->timestamp,
            'user' => json_encode(['id' => $telegramId, 'first_name' => 'Track3'], JSON_THROW_ON_ERROR),
        ];
        ksort($fields);
        $pairs = [];
        foreach ($fields as $key => $value) {
            $pairs[] = $key.'='.$value;
        }
        $fields['hash'] = hash_hmac('sha256', implode("\n", $pairs), hash_hmac('sha256', self::BOT_TOKEN, 'WebAppData', true));

        return http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array<string, mixed> */
    private function privateMessage(int $telegramId, string $text): array
    {
        return [
            'update_id' => ++$this->nextUpdateId,
            'message' => [
                'message_id' => $this->nextUpdateId,
                'from' => ['id' => $telegramId, 'is_bot' => false, 'first_name' => 'Member'],
                'chat' => ['id' => $telegramId, 'type' => 'private'],
                'date' => now()->timestamp,
                'text' => $text,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function callbackQuery(int $telegramId, string $data): array
    {
        return [
            'update_id' => ++$this->nextUpdateId,
            'callback_query' => [
                'id' => 'cbq-'.Str::random(8),
                'from' => ['id' => $telegramId, 'is_bot' => false, 'first_name' => 'Member'],
                'message' => ['message_id' => 88, 'chat' => ['id' => $telegramId, 'type' => 'private']],
                'data' => $data,
            ],
        ];
    }

    /** @param array<string, mixed> $payload */
    private function postWebhook(array $payload)
    {
        return $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => self::WEBHOOK_SECRET])
            ->postJson('/api/telegram/webhook', $payload);
    }

    /** @return array<int, array<string, mixed>> */
    private function recordedTelegram(string $method): array
    {
        $result = [];
        foreach (Http::recorded() as [$request]) {
            if (str_ends_with($request->url(), '/'.$method)) {
                $result[] = $request->data();
            }
        }

        return $result;
    }

    private function createPolyglotPng(string $trailingPayload): UploadedFile
    {
        $base = UploadedFile::fake()->image('evidence.png', 32, 32);
        $bytes = file_get_contents($base->getPathname()).$trailingPayload;

        return UploadedFile::fake()->createWithContent('evidence.png', $bytes);
    }

    private function createPolyglotJpeg(string $trailingPayload): UploadedFile
    {
        $base = UploadedFile::fake()->image('evidence.jpg', 32, 32);
        $bytes = file_get_contents($base->getPathname()).$trailingPayload;

        return UploadedFile::fake()->createWithContent('evidence.jpg', $bytes);
    }
}
