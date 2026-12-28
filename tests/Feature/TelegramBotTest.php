<?php

namespace Tests\Feature;

use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\CashbackOrderEvent;
use App\Models\ConvertedLink;
use App\Models\LegalDocument;
use App\Models\TelegramLinkToken;
use App\Models\User;
use App\Models\Withdrawal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TelegramBotTest extends TestCase
{
    use RefreshDatabase;

    private const BOT_TOKEN = '123456:TEST_BOT_TOKEN';

    private const WEBHOOK_SECRET = 'super-secret-telegram-token-2026';

    private const APP_URL = 'https://cashback.example.test';

    private int $nextUpdateId = 10000;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => self::APP_URL,
            'services.telegram.bot_token' => self::BOT_TOKEN,
            'services.telegram.bot_username' => 'ShopeeCashbackBot',
            'services.telegram.webhook_secret' => self::WEBHOOK_SECRET,
            'shopee.affiliate_id' => '17392840123',
        ]);

        AppSetting::clearCache();
        AppSetting::current(true)->update([
            'brand_name' => 'ShopeeCash VN',
            'default_cashback_rate' => 70,
            'first_withdrawal_min_vnd' => 50000,
            'subsequent_withdrawal_min_vnd' => 10000,
            'withdrawal_fee_vnd' => 0,
            'support_url' => 'https://t.me/shopeecash_support',
        ]);

        AffiliateAccount::create([
            'name' => 'Primary VN Affiliate',
            'affiliate_id' => '17392840123',
            'default_sub2' => 'cb',
            'is_active' => true,
        ]);
    }

    public function test_webhook_verifies_secret_token_header_strictly(): void
    {
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]], 200),
        ]);

        $payload = $this->privateMessageUpdate(900001, '/start');

        // Missing secret header -> 403
        $this->postJson('/api/telegram/webhook', $payload)
            ->assertStatus(403)
            ->assertJson(['ok' => false]);

        // Wrong secret header -> 403
        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => 'wrong-secret'])
            ->postJson('/api/telegram/webhook', $payload)
            ->assertStatus(403)
            ->assertJson(['ok' => false]);

        // Valid secret header -> 200 {ok: true}
        $this->postWebhook($payload)
            ->assertOk()
            ->assertJson(['ok' => true]);
    }

    public function test_webhook_rejects_updates_when_secret_is_not_configured(): void
    {
        Http::fake();
        config(['services.telegram.webhook_secret' => '']);
        AppSetting::clearCache();

        $this->postWebhook($this->privateMessageUpdate(900002, '/start'))->assertForbidden();
        $this->artisan('telegram:set-webhook')->assertFailed();
        Http::assertNothingSent();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_webhook_limits_requests_before_processing_updates(): void
    {
        Http::fake();
        for ($request = 0; $request < 120; $request++) {
            $this->postWebhook([])->assertUnprocessable();
        }

        $this->postWebhook([])->assertTooManyRequests();
        Http::assertNothingSent();
    }

    public function test_webhook_deduplicates_updates_and_rejects_mismatched_chat_identity(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        $payload = $this->privateMessageUpdate(900003, '/web');

        $this->postWebhook($payload)->assertOk();
        $this->postWebhook($payload)->assertOk();
        $this->assertDatabaseCount('telegram_link_tokens', 1);
        $this->assertCount(1, $this->recordedSendMessages());

        $mismatched = $this->privateMessageUpdate(900004, '/web');
        $mismatched['message']['chat']['id'] = 900005;
        $this->postWebhook($mismatched)->assertOk();
        $this->assertDatabaseCount('telegram_link_tokens', 1);
        $this->assertDatabaseMissing('users', ['telegram_id' => 900004]);

        $this->postWebhook(['message' => $payload['message']])->assertStatus(422);
    }

    public function test_webhook_silently_ignores_group_supergroup_and_channel_messages(): void
    {
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);

        foreach (['group', 'supergroup', 'channel'] as $idx => $chatType) {
            $update = [
                'update_id' => 100 + $idx,
                'message' => [
                    'message_id' => 10 + $idx,
                    'from' => [
                        'id' => 777001 + $idx,
                        'is_bot' => false,
                        'first_name' => 'GroupUser',
                        'username' => 'groupuser'.$idx,
                    ],
                    'chat' => [
                        'id' => -1001234567890 - $idx,
                        'type' => $chatType,
                    ],
                    'text' => 'https://shopee.vn/product/12345/67890',
                ],
            ];

            $this->postWebhook($update)
                ->assertOk()
                ->assertJson(['ok' => true]);
        }

        Http::assertNothingSent();
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('converted_links', 0);
    }

    public function test_start_command_auto_creates_telegram_user_and_sends_welcome_card(): void
    {
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 10]], 200),
        ]);

        $this->postWebhook($this->privateMessageUpdate(
            telegramId: 500112233,
            text: '/start',
            firstName: 'Nguyễn',
            lastName: 'Minh',
            username: 'nguyenminh',
        ))->assertOk()->assertJson(['ok' => true]);

        $user = User::query()->where('telegram_id', 500112233)->first();
        $this->assertNotNull($user);
        $this->assertSame('Nguyễn Minh', $user->name);
        $this->assertSame('nguyenminh', $user->telegram_username);
        $this->assertNull($user->email);
        $this->assertNull($user->password);
        $this->assertFalse($user->is_admin);
        $this->assertTrue($user->legal_registration_pending);
        $this->assertFalse(LegalDocument::hasAccepted($user));

        $sent = $this->recordedSendMessages();
        $this->assertCount(1, $sent);
        $this->assertSame(500112233, $sent[0]['chat_id']);
        $this->assertStringContainsString('ShopeeCash VN', $sent[0]['text']);
        $this->assertStringContainsString($user->trackingCode(), $sent[0]['text']);
        $this->assertStringContainsString('Điều khoản sử dụng', $sent[0]['text']);
        $this->assertStringContainsString('Chính sách bảo mật', $sent[0]['text']);

        $keyboard = $sent[0]['reply_markup']['inline_keyboard'] ?? [];
        $this->assertSame('💰 Xem ví & đơn hàng', $keyboard[0][0]['text']);
        $this->assertSame(self::APP_URL.'/wallet', $keyboard[0][0]['url']);
        $this->assertSame('🌐 Mở Website', $keyboard[1][0]['text']);
        $this->assertSame(self::APP_URL, $keyboard[1][0]['url']);
        $this->assertContains('legal:accept', collect($keyboard)->flatten(1)->pluck('callback_data')->all());

        $this->postWebhook([
            'update_id' => 10002,
            'callback_query' => [
                'id' => 'cbq-legal-accept',
                'from' => ['id' => 500112233, 'is_bot' => false, 'first_name' => 'Nguyễn'],
                'message' => ['message_id' => 10, 'chat' => ['id' => 500112233, 'type' => 'private']],
                'data' => 'legal:accept',
            ],
        ])->assertOk();

        $user->refresh();
        $this->assertFalse($user->legal_registration_pending);
        $this->assertTrue(LegalDocument::hasAccepted($user));
        $this->assertDatabaseHas('legal_acceptances', [
            'user_id' => $user->id,
            'legal_document_id' => LegalDocument::current('terms')->id,
        ]);
    }

    public function test_start_link_token_links_to_web_user_and_cleans_up_empty_stub(): void
    {
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);

        // Case 1: Brand new Telegram user linking to Web account
        $webUser1 = User::create([
            'name' => 'Web Buyer One',
            'email' => 'buyer1@example.test',
            'password' => 'secret123',
        ]);
        $token1 = TelegramLinkToken::issue($webUser1, TelegramLinkToken::PURPOSE_LINK_TELEGRAM, 10);

        $this->postWebhook($this->privateMessageUpdate(
            telegramId: 600111222,
            text: '/start link_'.$token1->plainToken,
            firstName: 'Buyer',
            lastName: 'One',
            username: 'buyer_one',
        ))->assertOk();

        $webUser1->refresh();
        $this->assertSame(600111222, $webUser1->telegram_id);
        $this->assertSame('buyer_one', $webUser1->telegram_username);
        $this->assertNotNull($token1->fresh()->used_at);

        // Reusing the consumed token fails gracefully
        $this->postWebhook($this->privateMessageUpdate(
            telegramId: 600999888,
            text: '/start link_'.$token1->plainToken,
        ))->assertOk();
        $this->assertDatabaseMissing('users', ['telegram_id' => 600999888]);

        // Case 2: Existing EMPTY auto-created Telegram stub (0 orders/0 withdrawals/0 balances)
        $emptyStub = tap(User::create([
            'name' => 'Stub User',
            'email' => null,
            'password' => null,
            'telegram_id' => 600333444,
            'telegram_username' => 'old_stub',
        ]), fn ($u) => $u->forceFill(['pending_balance' => 0, 'available_balance' => 0])->save());
        LegalDocument::recordAcceptance($emptyStub, LegalDocument::current('terms')->id);

        $webUser2 = User::create([
            'name' => 'Web Buyer Two',
            'email' => 'buyer2@example.test',
            'password' => 'secret123',
        ]);
        $token2 = TelegramLinkToken::issue($webUser2, TelegramLinkToken::PURPOSE_LINK_TELEGRAM, 10);

        $this->postWebhook($this->privateMessageUpdate(
            telegramId: 600333444,
            text: '/start link_'.$token2->plainToken,
            firstName: 'Buyer',
            lastName: 'Two',
            username: 'buyer_two',
        ))->assertOk();

        $this->assertDatabaseMissing('users', ['id' => $emptyStub->id]);
        $webUser2->refresh();
        $this->assertSame(600333444, $webUser2->telegram_id);
        $this->assertSame('buyer_two', $webUser2->telegram_username);
        $this->assertTrue(LegalDocument::hasAccepted($webUser2));
    }

    public function test_start_link_token_refuses_hijack_if_existing_telegram_account_holds_orders_or_balance(): void
    {
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);

        // Existing Telegram account holding balance
        $tgWithBalance = tap(User::create([
            'name' => 'Rich TG User',
            'email' => null,
            'password' => null,
            'telegram_id' => 611222333,
            'telegram_username' => 'rich_tg',
        ]), fn ($u) => $u->forceFill(['available_balance' => 45000])->save());

        $webUser1 = User::create([
            'name' => 'Target Web 1',
            'email' => 'target1@example.test',
            'password' => 'secret123',
        ]);
        $token1 = TelegramLinkToken::issue($webUser1, TelegramLinkToken::PURPOSE_LINK_TELEGRAM, 10);

        $this->postWebhook($this->privateMessageUpdate(
            telegramId: 611222333,
            text: '/start link_'.$token1->plainToken,
        ))->assertOk();

        // Both users must remain completely untouched
        $this->assertSame(611222333, $tgWithBalance->fresh()->telegram_id);
        $this->assertSame(45000, $tgWithBalance->fresh()->available_balance);
        $this->assertNull($webUser1->fresh()->telegram_id);

        // Existing Telegram account with 0 balance but holding a CashbackOrder
        $tgWithOrder = tap(User::create([
            'name' => 'Order TG User',
            'email' => null,
            'password' => null,
            'telegram_id' => 622333444,
        ]), fn ($u) => $u->forceFill(['pending_balance' => 0, 'available_balance' => 0])->save());

        CashbackOrder::create([
            'unique_item_key' => 'ORD-PROTECT-1_ITEM-1',
            'user_id' => $tgWithOrder->id,
            'order_id' => 'ORD-PROTECT-1',
            'item_id' => 'ITEM-1',
            'item_name' => 'Tai nghe Bluetooth',
            'shopee_status' => 'Pending',
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
            'order_amount_vnd' => 200000,
            'net_commission_vnd' => 10000,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 7000,
        ]);

        $webUser2 = User::create([
            'name' => 'Target Web 2',
            'email' => 'target2@example.test',
            'password' => 'secret123',
        ]);
        $token2 = TelegramLinkToken::issue($webUser2, TelegramLinkToken::PURPOSE_LINK_TELEGRAM, 10);

        $this->postWebhook($this->privateMessageUpdate(
            telegramId: 622333444,
            text: '/start link_'.$token2->plainToken,
        ))->assertOk();

        $this->assertSame(622333444, $tgWithOrder->fresh()->telegram_id);
        $this->assertNull($webUser2->fresh()->telegram_id);

        $sent = $this->recordedSendMessages();
        $this->assertCount(2, $sent);
        $this->assertStringContainsString('Không thể tự động gộp', $sent[0]['text']);
        $this->assertStringContainsString('CSKH', $sent[0]['text']);
        $this->assertStringContainsString('Không thể tự động gộp', $sent[1]['text']);
    }

    public function test_customer_shopee_link_conversion_sends_clean_card_without_raw_url_and_handles_non_shopee_text(): void
    {
        Http::fake([
            'https://s.shopee.vn/xyz999' => Http::response('', 302, [
                'Location' => 'https://shopee.vn/Ao-Thun-Cotton-i.123456.789012345?utm_source=app',
            ]),
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 20]], 200),
        ]);

        User::factory()->acceptedTerms()->create(['telegram_id' => 700111222, 'email' => null, 'password' => null]);

        // 1. Mobile share text with Shopee short link
        $shareText = 'Áo thun cotton 100% siêu mát đang sale https://s.shopee.vn/xyz999 mua ngay!';
        $this->postWebhook($this->privateMessageUpdate(
            telegramId: 700111222,
            text: $shareText,
            firstName: 'Khách',
            lastName: 'Hàng',
        ))->assertOk();

        $user = User::query()->where('telegram_id', 700111222)->firstOrFail();
        $converted = ConvertedLink::query()->where('user_id', $user->id)->first();
        $this->assertNotNull($converted);
        $this->assertSame(ConvertedLink::SOURCE_TELEGRAM, $converted->source);
        $this->assertSame(70, $converted->cashback_rate_snapshot);
        $this->assertSame('123456', $converted->shop_id);
        $this->assertSame('789012345', $converted->item_id);
        $this->assertStringContainsString('s.shopee.vn/an_redir?', $converted->affiliate_link);

        $sent = $this->recordedSendMessages();
        $this->assertCount(1, $sent);

        // Must show clean human-friendly product title, private rate, checkout reminder, and NOT expose raw an_redir or robotic Shop/Item IDs
        $messageText = $sent[0]['text'];
        $this->assertStringContainsString('Ao Thun Cotton', $messageText);
        $this->assertStringNotContainsString('Shop ID:', $messageText);
        $this->assertStringNotContainsString('Item ID:', $messageText);
        $this->assertStringNotContainsString('70%', $messageText);
        $this->assertStringContainsString('trong cùng phiên', $messageText);
        $this->assertStringNotContainsString('an_redir', $messageText);
        $this->assertStringNotContainsString($converted->affiliate_link, $messageText);

        // Must have exact 2-row inline buttons
        $keyboard = $sent[0]['reply_markup']['inline_keyboard'] ?? [];
        $this->assertCount(2, $keyboard);
        $this->assertSame('🛒 Mở Shopee', $keyboard[0][0]['text']);
        $this->assertSame($converted->affiliate_link, $keyboard[0][0]['url']);
        $this->assertSame('💰 Xem ví & đơn hàng', $keyboard[1][0]['text']);
        $this->assertSame(self::APP_URL.'/wallet', $keyboard[1][0]['url']);

        // 2. Non-Shopee text receives friendly hint
        $this->postWebhook($this->privateMessageUpdate(
            telegramId: 700111222,
            text: 'Chào shop, hướng dẫn mình lấy link với',
        ))->assertOk();

        $sent = $this->recordedSendMessages();
        $this->assertCount(2, $sent);
        $this->assertStringContainsString('Chia sẻ', $sent[1]['text']);
        $this->assertStringContainsString('Sao chép đường dẫn', $sent[1]['text']);
    }

    public function test_customer_vi_don_rut_and_web_commands(): void
    {
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);

        AppSetting::current(true)->update([
            'last_reconciled_at' => now()->setDate(2026, 12, 10)->setTime(14, 30),
        ]);

        $user = tap(User::create([
            'name' => 'Lê Thị Hoa',
            'email' => null,
            'password' => null,
            'telegram_id' => 755666777,
            'telegram_username' => 'lehoa',
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'LE THI HOA',
        ]), fn ($u) => $u->forceFill(['pending_balance' => 32000, 'available_balance' => 25000])->save());

        // Seed 6 orders so we can verify /don returns only the 5 most recent
        for ($i = 1; $i <= 6; $i++) {
            CashbackOrder::create([
                'unique_item_key' => "ORD-{$i}_ITEM-{$i}",
                'user_id' => $user->id,
                'order_id' => "SP2026000{$i}",
                'item_id' => "9900{$i}",
                'item_name' => "Sản phẩm thử nghiệm số {$i}",
                'shopee_status' => $i === 6 ? 'Completed' : 'Pending',
                'payout_status' => $i === 6 ? CashbackOrder::PAYOUT_UNLOCKED : CashbackOrder::PAYOUT_PENDING,
                'order_amount_vnd' => 100000 * $i,
                'net_commission_vnd' => 10000 * $i,
                'cashback_rate_percent' => 70,
                'cashback_amount_vnd' => 7000 * $i,
                'ordered_at' => now()->subDays(10 - $i),
            ]);
        }

        // /vi (before any paid withdrawal -> 50k first tier)
        $this->postWebhook($this->privateMessageUpdate(755666777, '/vi'))->assertOk();
        $sent = $this->recordedSendMessages();
        $this->assertStringContainsString('32.000đ', $sent[0]['text']);
        $this->assertStringContainsString('25.000đ', $sent[0]['text']);
        $this->assertStringContainsString('50.000đ', $sent[0]['text']);
        $this->assertSame(self::APP_URL.'/wallet', $sent[0]['reply_markup']['inline_keyboard'][0][0]['url']);

        // Add a paid withdrawal -> /vi switches to 10k subsequent tier & /rut shows eligible
        Withdrawal::create([
            'user_id' => $user->id,
            'amount_vnd' => 50000,
            'fee_vnd' => 0,
            'net_amount_vnd' => 50000,
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'LE THI HOA',
            'transfer_code' => 'HOANTIEN1',
            'status' => Withdrawal::STATUS_PAID,
            'processed_at' => now()->subDay(),
        ]);

        $this->postWebhook($this->privateMessageUpdate(755666777, '/vi'))->assertOk();
        $this->postWebhook($this->privateMessageUpdate(755666777, '/rut'))->assertOk();
        $this->postWebhook($this->privateMessageUpdate(755666777, '/don'))->assertOk();
        $this->postWebhook($this->privateMessageUpdate(755666777, '/web'))->assertOk();

        $sent = $this->recordedSendMessages();
        $this->assertCount(5, $sent);

        // Second /vi reflects subsequent tier 10.000đ & eligible
        $this->assertStringContainsString('10.000đ', $sent[1]['text']);
        $this->assertStringContainsString('Đủ điều kiện rút tiền', $sent[1]['text']);

        // /rut shows eligibility & wallet inline button
        $this->assertStringContainsString('25.000đ', $sent[2]['text']);
        $this->assertStringContainsString('10.000đ', $sent[2]['text']);
        $this->assertSame(self::APP_URL.'/wallet', $sent[2]['reply_markup']['inline_keyboard'][0][0]['url']);

        // /don shows 5 most recent orders (#6..#2), excludes oldest (#1), and includes last_reconciled_at
        $donText = $sent[3]['text'];
        $this->assertStringContainsString('SP20260006', $donText);
        $this->assertStringContainsString('SP20260002', $donText);
        $this->assertStringNotContainsString('SP20260001', $donText);
        $this->assertStringContainsString('Đã cộng ví', $donText);
        $this->assertStringContainsString('42.000đ', $donText);
        $this->assertStringContainsString('10/12/2026', $donText);

        // /web creates magic login token (10 min TTL) and sends exact inline URL
        $magicToken = TelegramLinkToken::query()
            ->where('user_id', $user->id)
            ->where('purpose', TelegramLinkToken::PURPOSE_MAGIC_LOGIN)
            ->first();
        $this->assertNotNull($magicToken);
        $this->assertTrue($magicToken->isUsable());
        $this->assertTrue($magicToken->expires_at->greaterThan(now()->addMinutes(8)));
        $this->assertTrue($magicToken->expires_at->lessThanOrEqualTo(now()->addMinutes(11)));

        $webButton = $sent[4]['reply_markup']['inline_keyboard'][0][0];
        $this->assertSame('🔐 Mở Web (tự đăng nhập 10 phút)', $webButton['text']);
        $this->assertStringStartsWith(self::APP_URL.'/auth/telegram/magic/', $webButton['url']);
        $this->assertSame($magicToken->id, TelegramLinkToken::findValid(basename($webButton['url']), TelegramLinkToken::PURPOSE_MAGIC_LOGIN)?->id);
    }

    public function test_bot_don_order_id_shows_only_owner_buyer_safe_detail(): void
    {
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]], 200),
        ]);

        $owner = User::factory()->create(['telegram_id' => 755700001]);
        $other = User::factory()->create(['telegram_id' => 755700002]);

        $order = CashbackOrder::create([
            'unique_item_key' => 'SP-OWN-001:ITEM-1:nomodel',
            'user_id' => $owner->id,
            'order_id' => 'SP-OWN-001',
            'item_id' => 'ITEM-1',
            'item_name' => 'Tai nghe kiểm tra',
            'quantity' => 2,
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_PENDING,
            'order_amount_vnd' => 500000,
            'gross_commission_vnd' => 91827,
            'mcn_fee_vnd' => 11223,
            'net_commission_vnd' => 80604,
            'cashback_rate_percent' => 77,
            'cashback_amount_vnd' => 62065,
            'unlocked_amount_vnd' => 0,
            'sub1' => 'SUB_FIXTURE_1',
            'sub2' => 'SUB_FIXTURE_2',
            'sub3' => 'SUB_FIXTURE_3',
            'sub4' => 'SUB_FIXTURE_4',
            'sub5' => 'SUB_FIXTURE_5',
            'raw_row_json' => ['secret_raw_key' => 'RAW_FIXTURE_999'],
            'attribution_review_note' => 'ADMIN_NOTE_FIXTURE',
            'ordered_at' => now()->subDay(),
            'last_synced_at' => now(),
        ]);

        CashbackOrderEvent::record($order, CashbackOrderEvent::TYPE_SYNCED, [
            'cashback_amount_vnd' => 62065,
            'cashback_delta_vnd' => 62065,
            'note' => 'Đơn hàng được ghi nhận từ hệ thống đối soát Shopee',
        ]);
        CashbackOrderEvent::record($order, CashbackOrderEvent::TYPE_ATTRIBUTION_APPROVED, [
            'note' => 'ADMIN_NOTE_FIXTURE',
        ]);

        CashbackOrder::create([
            'unique_item_key' => 'SP-OTHER-001:ITEM-9:nomodel',
            'user_id' => $other->id,
            'order_id' => 'SP-OTHER-001',
            'item_id' => 'ITEM-9',
            'item_name' => 'Đơn riêng người khác',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'order_amount_vnd' => 999000,
            'net_commission_vnd' => 50000,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 35000,
            'unlocked_amount_vnd' => 35000,
            'ordered_at' => now()->subDay(),
        ]);

        $this->postWebhook($this->privateMessageUpdate(755700001, '/don SP-OWN-001'))->assertOk();
        $this->postWebhook($this->privateMessageUpdate(755700001, '/don SP-OTHER-001'))->assertOk();
        $this->postWebhook($this->privateMessageUpdate(755700001, '/don SP-NOT-FOUND'))->assertOk();

        $sent = $this->recordedSendMessages();
        $this->assertCount(3, $sent);

        $detail = $sent[0]['text'];
        $this->assertStringContainsString('Chi tiết đơn hàng', $detail);
        $this->assertStringContainsString('SP-OWN-001', $detail);
        $this->assertStringContainsString('Tai nghe kiểm tra', $detail);
        $this->assertStringContainsString('Hoàn tiền: Chờ duyệt', $detail);
        $this->assertStringContainsString('Sàn: Hoàn thành', $detail);
        $this->assertStringContainsString('SL: 2', $detail);
        $this->assertStringContainsString('Giá trị: 500.000đ', $detail);
        $this->assertStringContainsString('Hoàn tiền: <b>62.065đ</b>', $detail);
        $this->assertStringContainsString('Lịch sử cập nhật gần nhất', $detail);
        $this->assertStringContainsString('Ghi nhận đơn hàng', $detail);
        $this->assertSame(
            self::APP_URL.'/orders/detail?order_id=SP-OWN-001',
            $sent[0]['reply_markup']['inline_keyboard'][0][0]['url'],
        );

        foreach ([
            '91827', '91.827', '11223', '11.223', '80604', '80.604', '77%',
            'SUB_FIXTURE_1', 'SUB_FIXTURE_2', 'SUB_FIXTURE_3', 'SUB_FIXTURE_4', 'SUB_FIXTURE_5',
            'RAW_FIXTURE_999', 'ADMIN_NOTE_FIXTURE',
        ] as $secret) {
            $this->assertStringNotContainsString($secret, $detail);
        }

        $this->assertStringContainsString('Không tìm thấy đơn hàng', $sent[1]['text']);
        $this->assertStringNotContainsString('Đơn riêng người khác', $sent[1]['text']);
        $this->assertStringContainsString('Không tìm thấy đơn hàng', $sent[2]['text']);
    }

    public function test_mobile_telegram_start_web_issues_a_login_token_for_the_sender(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);

        $user = User::factory()->create(['telegram_id' => 900008]);
        $this->postWebhook($this->privateMessageUpdate(900008, '/start web'))->assertOk();

        $sent = $this->recordedSendMessages();
        $this->assertCount(1, $sent);
        $url = $sent[0]['reply_markup']['inline_keyboard'][0][0]['url'];
        $this->assertStringStartsWith(self::APP_URL.'/auth/telegram/magic/', $url);
        $token = TelegramLinkToken::findValid(basename($url), TelegramLinkToken::PURPOSE_MAGIC_LOGIN);
        $this->assertNotNull($token);
        $this->assertSame($user->id, $token->user_id);
        $this->assertNull($token->used_at);
        $this->assertTrue($token->expires_at->greaterThan(now()->addMinutes(8)));
    }

    public function test_admin_bulk_and_multi_link_replacement_and_non_admin_denial(): void
    {
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);

        $regularUser = User::create([
            'name' => 'Normal User',
            'telegram_id' => 810000001,
        ]);

        $admin = tap(User::create([
            'name' => 'Super Admin',
            'email' => 'admin@example.test',
            'password' => 'secret123',
            'telegram_id' => 810000002,
        ]), fn ($u) => $u->forceFill(['is_admin' => true])->save());

        // Non-admin /bulk must be denied
        $this->postWebhook($this->privateMessageUpdate(
            $regularUser->telegram_id,
            '/bulk sale12 https://shopee.vn/product/111/222'
        ))->assertOk();
        $this->assertDatabaseCount('converted_links', 0);

        // Admin /bulk <sub2> <caption with 2 Shopee links + non-Shopee URL>
        $bulkInput = "/bulk flash1212 🔥 DEAL SỐC 12.12:\n"
            ."1. Áo khoác: https://shopee.vn/Ao-Khoac-i.111222.333444?utm_medium=share\n"
            ."2. Giày thể thao: https://shopee.vn/product/555666/777888\n"
            .'Xem thêm tại https://example.com/blog';

        $this->postWebhook($this->privateMessageUpdate($admin->telegram_id, $bulkInput))->assertOk();

        // Admin plain multi-link message (>=2 Shopee links without /bulk) also uses bulk replacement mode
        $multiLinkPost = "💥 TOP 2 DEAL HÔM NAY:\n"
            ."• Tai nghe: https://shopee.vn/product/1001/2002\n"
            .'• Chuột gaming: https://shopee.vn/product/3003/4004';

        $this->postWebhook($this->privateMessageUpdate($admin->telegram_id, $multiLinkPost))->assertOk();

        $sent = $this->recordedSendMessages();
        $this->assertCount(3, $sent);

        // 0: Non-admin denied
        $this->assertStringContainsString('Quản trị viên', $sent[0]['text']);

        // 1: Admin /bulk returns full caption with both links replaced and sub2=flash1212
        $bulkReply = $sent[1];
        $this->assertArrayNotHasKey('parse_mode', $bulkReply);
        $this->assertStringContainsString('🔥 DEAL SỐC 12.12:', $bulkReply['text']);
        $this->assertStringContainsString('https://example.com/blog', $bulkReply['text']);
        $this->assertStringContainsString('https://s.shopee.vn/an_redir?', $bulkReply['text']);
        $this->assertStringContainsString(rawurlencode('https://shopee.vn/product/111222/333444'), $bulkReply['text']);
        $this->assertStringContainsString(rawurlencode('https://shopee.vn/product/555666/777888'), $bulkReply['text']);
        $this->assertStringContainsString('flash1212', $bulkReply['text']);

        // 2: Admin multi-link message returns full caption with both links replaced
        $multiReply = $sent[2];
        $this->assertArrayNotHasKey('parse_mode', $multiReply);
        $this->assertStringContainsString('💥 TOP 2 DEAL HÔM NAY:', $multiReply['text']);
        $this->assertStringContainsString(rawurlencode('https://shopee.vn/product/1001/2002'), $multiReply['text']);
        $this->assertStringContainsString(rawurlencode('https://shopee.vn/product/3003/4004'), $multiReply['text']);

        $this->assertDatabaseCount('converted_links', 4);
    }

    public function test_admin_thongke_reports_accurate_metrics_and_denies_non_admin(): void
    {
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);

        $member = User::create([
            'name' => 'Regular Member',
            'telegram_id' => 820000001,
        ]);

        $admin = tap(User::create([
            'name' => 'Admin Boss',
            'telegram_id' => 820000002,
        ]), fn ($u) => $u->forceFill(['is_admin' => true])->save());

        // Seed ConvertedLink records: today (2 web, 1 tg), 4 days ago (1 web, 2 tg), 20 days ago (1 web - excluded from 7d)
        $this->seedConvertedLink($member, ConvertedLink::SOURCE_WEB, now());
        $this->seedConvertedLink($member, ConvertedLink::SOURCE_WEB, now());
        $this->seedConvertedLink($member, ConvertedLink::SOURCE_TELEGRAM, now());
        $this->seedConvertedLink($member, ConvertedLink::SOURCE_WEB, now()->subDays(4));
        $this->seedConvertedLink($member, ConvertedLink::SOURCE_TELEGRAM, now()->subDays(4));
        $this->seedConvertedLink($member, ConvertedLink::SOURCE_TELEGRAM, now()->subDays(4));
        $this->seedConvertedLink($member, ConvertedLink::SOURCE_WEB, now()->subDays(20));

        // Seed CashbackOrder records for this month:
        // Active order: net_commission=100,000, cashback=70,000
        // Clawback order: net_commission=50,000, cashback=35,000, has_clawback=true
        // Cancelled order (excluded from financials): net_commission=99,000, cashback=0
        CashbackOrder::create([
            'unique_item_key' => 'STAT-1',
            'user_id' => $member->id,
            'order_id' => 'STAT-1',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'net_commission_vnd' => 100000,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 70000,
            'has_clawback' => false,
            'ordered_at' => now(),
        ]);
        CashbackOrder::create([
            'unique_item_key' => 'STAT-2',
            'user_id' => $member->id,
            'order_id' => 'STAT-2',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_CLAWBACK,
            'net_commission_vnd' => 50000,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 35000,
            'has_clawback' => true,
            'ordered_at' => now(),
        ]);
        CashbackOrder::create([
            'unique_item_key' => 'STAT-3',
            'user_id' => $member->id,
            'order_id' => 'STAT-3',
            'shopee_status' => 'Cancelled',
            'payout_status' => CashbackOrder::PAYOUT_CANCELLED,
            'net_commission_vnd' => 99000,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 0,
            'has_clawback' => false,
            'ordered_at' => now(),
        ]);

        // Seed 2 pending withdrawals (60k + 40k = 100k) and 1 paid withdrawal (ignored in pending count)
        Withdrawal::create([
            'user_id' => $member->id,
            'amount_vnd' => 60000,
            'fee_vnd' => 0,
            'net_amount_vnd' => 60000,
            'bank_code' => 'VCB',
            'bank_account_number' => '11111111',
            'bank_account_name' => 'MEMBER',
            'transfer_code' => 'HOANTIEN101',
            'status' => Withdrawal::STATUS_PENDING,
        ]);
        Withdrawal::create([
            'user_id' => $member->id,
            'amount_vnd' => 40000,
            'fee_vnd' => 0,
            'net_amount_vnd' => 40000,
            'bank_code' => 'MB',
            'bank_account_number' => '22222222',
            'bank_account_name' => 'MEMBER',
            'transfer_code' => 'HOANTIEN102',
            'status' => Withdrawal::STATUS_PENDING,
        ]);
        Withdrawal::create([
            'user_id' => $member->id,
            'amount_vnd' => 80000,
            'fee_vnd' => 0,
            'net_amount_vnd' => 80000,
            'bank_code' => 'MB',
            'bank_account_number' => '22222222',
            'bank_account_name' => 'MEMBER',
            'transfer_code' => 'HOANTIEN103',
            'status' => Withdrawal::STATUS_PAID,
        ]);

        // 1. Non-admin denied
        $this->postWebhook($this->privateMessageUpdate($member->telegram_id, '/thongke'))->assertOk();
        // 2. Admin receives accurate metrics
        $this->postWebhook($this->privateMessageUpdate($admin->telegram_id, '/thongke'))->assertOk();

        $sent = $this->recordedSendMessages();
        $this->assertCount(2, $sent);

        $this->assertStringContainsString('Quản trị viên', $sent[0]['text']);
        $this->assertStringNotContainsString('150.000đ', $sent[0]['text']);

        $statsText = $sent[1]['text'];
        $this->assertStringContainsString('Hôm nay: <b>3</b> (Web: 2 · TG: 1)', $statsText);
        $this->assertStringContainsString('7 ngày qua: <b>6</b> (Web: 3 · TG: 3)', $statsText);
        $this->assertStringContainsString('150.000đ', $statsText); // month net commission
        $this->assertStringContainsString('105.000đ', $statsText); // month user cashback
        $this->assertStringContainsString('45.000đ', $statsText);  // month net profit
        $this->assertStringContainsString('<b>2</b> lệnh · <b>100.000đ</b>', $statsText); // pending withdrawals
        $this->assertStringContainsString('<b>1</b> đơn', $statsText); // clawback alerts
    }

    public function test_artisan_set_webhook_and_poll_commands(): void
    {
        Http::fake([
            'https://api.telegram.org/*/setWebhook' => Http::response(['ok' => true, 'result' => true], 200),
            'https://api.telegram.org/*/deleteWebhook' => Http::response(['ok' => true, 'result' => true], 200),
            'https://api.telegram.org/*/getWebhookInfo' => Http::sequence()
                ->push(['ok' => true, 'result' => ['url' => 'https://old.example.test/api/telegram/webhook']], 200)
                ->push(['ok' => true, 'result' => ['url' => 'https://old.example.test/api/telegram/webhook']], 200),
            'https://api.telegram.org/*/getUpdates' => Http::response([
                'ok' => true,
                'result' => [
                    $this->privateMessageUpdate(910000001, '/start', 'Poll', 'User', 'poll_user', 501),
                ],
            ], 200),
            'https://api.telegram.org/*/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 99]], 200),
        ]);

        // 1. telegram:set-webhook registers APP_URL/api/telegram/webhook with secret_token
        $this->artisan('telegram:set-webhook')
            ->assertExitCode(0);

        Http::assertSent(function (HttpClientRequest $request): bool {
            return str_ends_with($request->url(), '/setWebhook')
                && $request['url'] === self::APP_URL.'/api/telegram/webhook'
                && $request['secret_token'] === self::WEBHOOK_SECRET;
        });

        // 2. telegram:set-webhook --delete removes webhook
        $this->artisan('telegram:set-webhook', ['--delete' => true])
            ->assertExitCode(0);

        // 3. telegram:poll --once warns & fails if active webhook exists without --drop-webhook
        $this->artisan('telegram:poll', ['--once' => true])
            ->assertExitCode(1);

        // 4. telegram:poll --once --drop-webhook deletes active webhook, polls update, and handles /start
        $this->artisan('telegram:poll', ['--once' => true, '--drop-webhook' => true])
            ->assertExitCode(0);

        $this->assertDatabaseHas('users', [
            'telegram_id' => 910000001,
            'telegram_username' => 'poll_user',
        ]);
        $this->assertCount(1, $this->recordedSendMessages());
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function postWebhook(array $payload)
    {
        return $this->withHeaders([
            'X-Telegram-Bot-Api-Secret-Token' => self::WEBHOOK_SECRET,
        ])->postJson('/api/telegram/webhook', $payload);
    }

    /**
     * @return array<string, mixed>
     */
    private function privateMessageUpdate(
        int $telegramId,
        string $text,
        string $firstName = 'Test',
        string $lastName = 'User',
        ?string $username = 'testuser',
        ?int $updateId = null,
    ): array {
        $updateId ??= ++$this->nextUpdateId;

        return [
            'update_id' => $updateId,
            'message' => [
                'message_id' => $updateId + 100,
                'from' => [
                    'id' => $telegramId,
                    'is_bot' => false,
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                    'username' => $username,
                ],
                'chat' => [
                    'id' => $telegramId,
                    'type' => 'private',
                ],
                'text' => $text,
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function recordedSendMessages(): array
    {
        $messages = [];
        foreach (Http::recorded() as [$request]) {
            if (str_ends_with($request->url(), '/sendMessage')) {
                $messages[] = $request->data();
            }
        }

        return $messages;
    }

    private function seedConvertedLink(User $user, string $source, \DateTimeInterface $createdAt): void
    {
        $link = ConvertedLink::create([
            'user_id' => $user->id,
            'affiliate_id' => '17392840123',
            'country' => 'vn',
            'shop_id' => '123',
            'item_id' => '456',
            'raw_input' => 'https://shopee.vn/product/123/456',
            'clean_landing_url' => 'https://shopee.vn/product/123/456',
            'affiliate_link' => 'https://s.shopee.vn/an_redir?origin_link=https%3A%2F%2Fshopee.vn%2Fproduct%2F123%2F456&affiliate_id=17392840123',
            'sub_id' => $user->trackingCode().'-cb-'.$source,
            'source' => $source,
            'cashback_rate_snapshot' => 70,
            'was_short_link' => false,
        ]);

        ConvertedLink::query()->whereKey($link->id)->update([
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    public function test_reply_menu_quick_buttons_recent_links_support_and_in_bot_withdrawal_confirmation(): void
    {
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 99]], 200),
        ]);

        AppSetting::current(fresh: true)->update([
            'support_url' => 'https://t.me/cskh_cam',
        ]);

        $user = tap(User::create([
            'name' => 'Khách Telegram',
            'telegram_id' => 600112233,
            'telegram_username' => 'khachvip',
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'KHACH TELEGRAM',
        ]), fn ($u) => $u->forceFill(['available_balance' => 80000, 'pending_balance' => 15000])->save());
        $this->seedConvertedLink($user, ConvertedLink::SOURCE_TELEGRAM, now()->subMinutes(5));

        // 1. /menu activates persistent quick-tap reply keyboard
        $this->postWebhook($this->privateMessageUpdate(600112233, '/menu'))->assertOk();
        $sent = $this->recordedSendMessages();
        $this->assertTrue((bool) ($sent[0]['reply_markup']['is_persistent'] ?? false));
        $this->assertSame('💰 Ví tiền', $sent[0]['reply_markup']['keyboard'][0][0]);

        // 2. Tapping quick button "🔗 Link gần đây" & "💬 Hỗ trợ" works without `/`
        $this->postWebhook($this->privateMessageUpdate(600112233, '🔗 Link gần đây'))->assertOk();
        $this->postWebhook($this->privateMessageUpdate(600112233, '💬 Hỗ trợ'))->assertOk();
        $sent = $this->recordedSendMessages();
        $this->assertStringContainsString('5 sản phẩm bạn vừa đổi link gần đây', $sent[1]['text']);
        $this->assertStringNotContainsString('Item 456', $sent[1]['text']);
        $this->assertStringContainsString('https://t.me/cskh_cam', $sent[2]['text']);

        // The bot links to the website; old callbacks must not debit the wallet.
        $this->postWebhook($this->privateMessageUpdate(600112233, '/rut 60000'))->assertOk();
        $sent = $this->recordedSendMessages();
        $confirmRow = $sent[3]['reply_markup']['inline_keyboard'][0] ?? [];
        $this->assertSame(self::APP_URL.'/wallet', $confirmRow[0]['url']);

        $this->postWebhook([
            'update_id' => 9991,
            'callback_query' => [
                'id' => 'cbq-1',
                'from' => ['id' => 600112233, 'is_bot' => false, 'first_name' => 'Khách'],
                'message' => ['message_id' => 99, 'chat' => ['id' => 600112233, 'type' => 'private']],
                'data' => 'withdraw:confirm:60000',
            ],
        ])->assertOk();

        $this->assertSame(80000, $user->fresh()->available_balance);
        $this->assertDatabaseCount('withdrawals', 0);
    }

    public function test_admin_duyet_lists_pending_withdrawals_with_vietqr_links_and_blocks_non_admins(): void
    {
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 100]], 200),
        ]);

        $member = tap(User::create([
            'name' => 'Member',
            'telegram_id' => 700001,
            'bank_code' => 'MB',
            'bank_account_number' => '99887766',
            'bank_account_name' => 'MEMBER TEST',
        ]), fn ($u) => $u->forceFill(['available_balance' => 100000])->save());
        $admin = tap(User::create([
            'name' => 'Admin Boss',
            'email' => 'boss@example.test',
            'password' => 'secret123',
            'telegram_id' => 700002,
        ]), fn ($u) => $u->forceFill(['is_admin' => true])->save());

        $withdrawal = Withdrawal::create([
            'user_id' => $member->id,
            'amount_vnd' => 50000,
            'fee_vnd' => 0,
            'net_amount_vnd' => 50000,
            'bank_code' => 'MB',
            'bank_account_number' => '99887766',
            'bank_account_name' => 'MEMBER TEST',
            'transfer_code' => 'HOANTIEN77',
            'status' => Withdrawal::STATUS_PENDING,
        ]);

        $this->postWebhook($this->privateMessageUpdate(700001, '/duyet'))->assertOk();
        $this->postWebhook($this->privateMessageUpdate(700002, '/duyet'))->assertOk();

        $sent = $this->recordedSendMessages();
        $this->assertStringContainsString('chỉ dành cho Quản trị viên', $sent[0]['text']);
        $this->assertStringContainsString('HOANTIEN77', $sent[1]['text']);
        $this->assertStringNotContainsString('99887766', $sent[1]['text']);
        $this->assertStringNotContainsString('MEMBER TEST', $sent[1]['text']);
        $this->assertSame(
            self::APP_URL."/admin/withdrawals/{$withdrawal->id}",
            $sent[1]['reply_markup']['inline_keyboard'][0][0]['url']
        );
    }

    public function test_bot_addlivetag_rich_product_photo_card_price_history_and_deals_commands(): void
    {
        AppSetting::current(true)->update([
            'shopee_data_api_key' => 'BOT_ALT_KEY',
            'shopee_data_api_base_rate' => 8,
            'shopee_data_api_cap_vnd' => 20000,
        ]);

        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 200]], 200),
            'https://data.addlivetag.com/product-data/product-data.php*' => Http::response([
                'status' => 'success',
                'productInfo' => [
                    'itemId' => 45364504028,
                    'catName' => 'Thiết bị âm thanh',
                    'productName' => 'Tai Nghe Bluetooth ANC Xtra',
                    'shopName' => 'Audio Flagship',
                    'imageUrl' => 'https://cf.shopee.vn/file/tg-sample-photo',
                    'price' => 200000,
                    'sales' => 1500,
                    'rating' => 4.9,
                    'commission' => 36000,
                    'sellerComFinal' => 24000,
                    'shopeeComFinal' => 12000,
                    'sellerRatePercent' => 12,
                    'shopeeRatePercent' => 6,
                    'totalRatePercent' => 18,
                    'isXtra' => true,
                    'isCapped' => false,
                ],
            ], 200),
            'https://data.addlivetag.com/price-tracking/history.php*' => Http::response([
                'status' => 'success',
                'type' => 'price',
                'range' => ['days' => 90],
                'items' => [[
                    'itemId' => 45364504028,
                    'status' => 'success',
                    'price' => [
                        'count' => 2,
                        'chart' => [
                            'labels' => ['2026-10-10', '2026-12-01'],
                            'price' => [250000, 200000],
                            'discountPercent' => [0, 20],
                        ],
                        'stats' => [
                            'min' => 200000,
                            'max' => 250000,
                            'avg' => 225000,
                            'last' => 200000,
                            'minDate' => '2026-12-01',
                            'maxDate' => '2026-10-10',
                            'isLowest' => true,
                        ],
                        'allTime' => ['minPrice' => 195000],
                    ],
                ]],
            ], 200),
            'https://data.addlivetag.com/offers/product-offer.php*' => Http::response([
                'status' => 'success',
                'page' => 1,
                'limit' => 5,
                'hasNextPage' => false,
                'count' => 1,
                'products' => [[
                    'itemId' => 45364504028,
                    'shopId' => 1806348695,
                    'name' => 'Tai Nghe Bluetooth ANC Xtra',
                    'image' => 'https://cf.shopee.vn/file/tg-sample-photo',
                    'link' => 'https://shopee.vn/product/1806348695/45364504028',
                    'commissionRate' => 0.18,
                    'price' => 200000,
                    'rating' => 4.9,
                ]],
            ], 200),
        ]);

        User::factory()->acceptedTerms()->create(['telegram_id' => 880101, 'email' => null, 'password' => null]);

        // 1. Pasting Shopee link sends sendPhoto with Xtra, category, breakdown, and inline "📈 Lịch sử giá 90 ngày"
        $this->postWebhook($this->privateMessageUpdate(880101, 'https://shopee.vn/product/1806348695/45364504028'))
            ->assertOk();

        $photos = [];
        foreach (Http::recorded() as [$request]) {
            if (str_ends_with($request->url(), '/sendPhoto')) {
                $photos[] = $request->data();
            }
        }
        $this->assertCount(1, $photos);
        $this->assertSame('https://cf.shopee.vn/file/tg-sample-photo', $photos[0]['photo']);
        $this->assertStringContainsString('Tai Nghe Bluetooth ANC Xtra', $photos[0]['caption']);
        $this->assertStringContainsString('Hoa hồng Xtra', $photos[0]['caption']);
        $this->assertStringContainsString('Thiết bị âm thanh', $photos[0]['caption']);
        $this->assertStringNotContainsString('Shop 12% + Sàn 6%', $photos[0]['caption']);
        $this->assertStringContainsString('25.200đ', $photos[0]['caption']);
        $this->assertSame('price:45364504028', $photos[0]['reply_markup']['inline_keyboard'][2][0]['callback_data']);

        // 2. Tapping price history callback sends 90-day report with "Đang giá thấp nhất"
        $this->postWebhook([
            'update_id' => 9101,
            'callback_query' => [
                'id' => 'cbq-price-1',
                'from' => ['id' => 880101, 'is_bot' => false, 'first_name' => 'Minh'],
                'message' => ['message_id' => 200, 'chat' => ['id' => 880101, 'type' => 'private']],
                'data' => 'price:45364504028',
            ],
        ])->assertOk();

        // 3. /deal tai nghe returns deal list with 1-tap callback button + tapping deal:convert creates cashback link
        $this->postWebhook($this->privateMessageUpdate(880101, '/deal tai nghe'))->assertOk();
        $this->postWebhook([
            'update_id' => 9102,
            'callback_query' => [
                'id' => 'cbq-deal-1',
                'from' => ['id' => 880101, 'is_bot' => false, 'first_name' => 'Minh'],
                'message' => ['message_id' => 201, 'chat' => ['id' => 880101, 'type' => 'private']],
                'data' => 'deal:convert:1806348695:45364504028',
            ],
        ])->assertOk();

        // 4. /lichsu displays ⚡Xtra tag
        $this->postWebhook($this->privateMessageUpdate(880101, '/lichsu'))->assertOk();

        $sent = $this->recordedSendMessages();
        $this->assertStringContainsString('Đang giá thấp nhất', $sent[0]['text']);
        $this->assertStringContainsString('200.000đ', $sent[0]['text']);
        $this->assertStringContainsString('Top deal hoàn cao', $sent[1]['text']);
        $this->assertSame('deal:convert:1806348695:45364504028', $sent[1]['reply_markup']['inline_keyboard'][0][0]['callback_data']);
        $this->assertStringContainsString('⚡Xtra', $sent[2]['text']);
    }

    public function test_bot_price_history_failure_does_not_leak_internal_upstream_errors(): void
    {
        AppSetting::current(true)->update([
            'shopee_data_api_key' => 'BOT_ALT_KEY',
        ]);

        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 250]], 200),
            'https://data.addlivetag.com/price-tracking/history.php*' => Http::response([
                'error' => 'SQLSTATE[HY000] secret upstream SQL BOT_ALT_KEY',
            ], 500),
        ]);

        User::factory()->acceptedTerms()->create([
            'telegram_id' => 881001,
            'email' => null,
            'password' => null,
        ]);

        $this->postWebhook($this->privateMessageUpdate(881001, '/gia 99887766'))->assertOk();

        $sent = $this->recordedSendMessages();
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('Không tải được lịch sử giá', $sent[0]['text']);
        $this->assertStringNotContainsString('SQLSTATE', $sent[0]['text']);
        $this->assertStringNotContainsString('BOT_ALT_KEY', $sent[0]['text']);
    }

    public function test_bot_admin_addlivetag_commands_sync_market_and_live_cart_and_block_non_admins(): void
    {
        AppSetting::current(true)->update([
            'shopee_data_api_key' => 'BOT_ADMIN_ALT_KEY',
        ]);

        $member = User::create(['name' => 'Member', 'telegram_id' => 880201]);
        $admin = tap(User::create([
            'name' => 'Boss Admin',
            'email' => 'boss-alt@example.test',
            'password' => 'secret123',
            'telegram_id' => 880202,
        ]), fn ($u) => $u->forceFill(['is_admin' => true])->save());

        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 300]], 200),
            'https://addlivetag.com/api/v1/conversions.php*' => Http::response([
                'ok' => true,
                'meta' => ['type' => 'items', 'page' => 1, 'page_size' => 200, 'total' => 1],
                'summary' => ['orders' => 1, 'gmv' => 180000, 'estimated_total_commission' => 18000, 'clicks' => 12],
                'data' => [[
                    'order_sn' => 'ORD_TG_SYNC_01',
                    'item_id' => '555666',
                    'item_name' => 'Sản phẩm sync từ Telegram',
                    'order_value' => '180000',
                    'commission' => '20000',
                    'mcn_fee' => '2000',
                    'status_code' => 'pending',
                    'utm' => "{$member->attribution_code}-cb-tg",
                    'purchase_time' => 1796870400,
                ]],
            ], 200),
            'https://data.addlivetag.com/search/market.php*' => Http::response([
                'status' => 'success',
                'market' => ['totalProducts' => 500, 'totalShops' => 120, 'totalRevenue' => 900000000, 'totalSold' => 6000, 'avgPrice' => 150000, 'avgCommissionRate' => 0.12, 'maxCommissionRate' => 0.25, 'hhi' => 0.05, 'blueOceanScore' => 48.2, 'sellThroughRate' => 0.25],
                'products' => [['productName' => 'Áo mưa siêu nhẹ', 'price' => 139000, 'commissionRate' => 0.15, 'sold30d' => 320]],
            ], 200),
            'https://data.addlivetag.com/live/cart-suggest.php*' => Http::response([
                'status' => 'success',
                'mode' => 'rising',
                'count' => 1,
                'shops' => 1,
                'poolSize' => 800,
                'dataAsOf' => '2026-12-10',
                'items' => [['name' => 'Quạt mini cầm tay', 'price' => 89000, 'commissionRate' => 0.14, 'sold7d' => 400, 'score' => 91.5]],
            ], 200),
        ]);

        // Non-admin blocked from all 3 commands
        $this->postWebhook($this->privateMessageUpdate($member->telegram_id, '/dongbo 7'))->assertOk();
        $this->postWebhook($this->privateMessageUpdate($member->telegram_id, '/thitruong áo mưa'))->assertOk();
        $this->postWebhook($this->privateMessageUpdate($member->telegram_id, '/giolive rising'))->assertOk();

        // Admin uses /dongbo 7 -> dry-run preview -> confirms via callback sync:confirm:7
        $this->postWebhook($this->privateMessageUpdate($admin->telegram_id, '/dongbo 7'))->assertOk();
        $this->postWebhook([
            'update_id' => 9201,
            'callback_query' => [
                'id' => 'cbq-sync-1',
                'from' => ['id' => $admin->telegram_id, 'is_bot' => false, 'first_name' => 'Boss'],
                'message' => ['message_id' => 300, 'chat' => ['id' => $admin->telegram_id, 'type' => 'private']],
                'data' => 'sync:confirm:7',
            ],
        ])->assertOk();

        // Admin uses /thitruong & /giolive
        $this->postWebhook($this->privateMessageUpdate($admin->telegram_id, '/thitruong áo mưa'))->assertOk();
        $this->postWebhook($this->privateMessageUpdate($admin->telegram_id, '/giolive rising'))->assertOk();

        $sent = $this->recordedSendMessages();
        $this->assertStringContainsString('Quản trị viên', $sent[0]['text']);
        $this->assertStringContainsString('Quản trị viên', $sent[1]['text']);
        $this->assertStringContainsString('Quản trị viên', $sent[2]['text']);
        $this->assertStringContainsString('Xem trước đồng bộ đơn AddLiveTag', $sent[3]['text']);
        $this->assertSame(self::APP_URL.'/admin/import-shopee-report', $sent[3]['reply_markup']['inline_keyboard'][0][0]['url']);
        $this->assertStringContainsString('Vui lòng xác nhận đồng bộ đơn hàng', $sent[4]['text']);
        $this->assertStringContainsString('48.2/100', $sent[5]['text']);
        $this->assertStringContainsString('Áo mưa siêu nhẹ', $sent[5]['text']);
        $this->assertStringContainsString('Quạt mini cầm tay', $sent[6]['text']);
        $this->assertSame(0, $member->fresh()->pending_balance);
        $this->assertDatabaseCount('cashback_orders', 0);
    }

    public function test_start_help_omits_diemdanh_and_disabled_monetization_commands_reply_gracefully(): void
    {
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 10]], 200),
        ]);

        $this->postWebhook($this->privateMessageUpdate(905551, '/start'))->assertOk();
        $this->postWebhook($this->privateMessageUpdate(905551, '/moi'))->assertOk();
        $this->postWebhook($this->privateMessageUpdate(905551, '/diemdanh'))->assertOk();

        $sent = $this->recordedSendMessages();
        $this->assertCount(3, $sent);
        $this->assertStringNotContainsString('/diemdanh', $sent[0]['text']);
        $this->assertStringContainsString('chưa mở', mb_strtolower($sent[1]['text']));
        $this->assertStringContainsString('không còn áp dụng', mb_strtolower($sent[2]['text']));
    }
}
