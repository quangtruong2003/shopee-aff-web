<?php

namespace Tests\Feature;

use App\Jobs\ConvertTelegramShoppingItem;
use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\ConvertedLink;
use App\Models\User;
use App\Models\VoucherFeed;
use App\Services\AddLiveTagClient;
use App\Services\ShoppingPriceAlerts;
use App\Services\ShoppingService;
use App\Services\TelegramBotService;
use App\Services\TelegramShoppingBulk;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ShoppingTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456:shopping-test-token';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.bot_token' => self::TOKEN, 'services.telegram.webhook_secret' => 'shopping-secret', 'services.telegram.mini_app_enabled' => true, 'services.telegram.shopping_bulk_enabled' => true, 'app.url' => 'https://cashback.example.test']);
        AppSetting::clearCache();
        AffiliateAccount::create(['name' => 'Shopping test', 'affiliate_id' => '17300001111', 'default_sub2' => 'cb', 'is_active' => true]);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 42]])]);
    }

    public function test_conversion_and_favorites_share_account_and_preserve_attribution(): void
    {
        $user = User::factory()->acceptedTerms()->create(['telegram_id' => 12345001]);
        $token = $this->launch(12345001);
        $result = $this->withToken($token)->postJson('/api/telegram/mini-app/shopping/convert', [
            'input' => 'https://shopee.vn/San-Pham-i.123456.789012345?utm_source=foo',
            'affiliate_id' => '99999999999', 'sub_ids' => ['spoof'], 'source' => 'web',
        ])->assertOk()->assertJsonPath('source', 'tg')->assertJsonMissingPath('cashback_rate_snapshot')->assertJsonMissingPath('estimated_commission_rate')->json();
        $link = ConvertedLink::findOrFail($result['id']);
        $this->assertSame($user->id, $link->user_id);
        $this->assertSame('17300001111', $link->affiliate_id);
        $this->assertSame($user->attribution_code.'-cb-tg-'.$link->attribution_code, $link->sub_id);
        $this->assertSame($link->affiliate_link, $result['affiliate_link']);
        $this->assertStringStartsWith('https://s.shopee.vn/an_redir?', $result['affiliate_link']);
        $this->withToken($token)->putJson('/api/telegram/mini-app/shopping/favorites/'.$link->id)->assertOk();
        $this->withToken($token)->putJson('/api/telegram/mini-app/shopping/favorites/'.$link->id)->assertOk();
        $this->assertDatabaseCount('shopping_favorites', 1);
        $this->actingAs($user)->getJson('/shopping/data/favorites')->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $link->id);
        $webLink = $this->postJson('/shopping/data/convert', ['input' => 'https://shopee.vn/product/123456/789012345'])->assertOk()->assertJsonPath('source', 'web')->json('id');
        $this->putJson('/shopping/data/favorites/'.$webLink)->assertOk();
        $this->assertDatabaseCount('shopping_favorites', 1);
        $this->withToken($token)->getJson('/api/telegram/mini-app/shopping/favorites')->assertOk()->assertJsonPath('items.0.id', $webLink);
        $this->getJson('/shopping/data/history?source=tg&q=789012345')->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $link->id);
        $this->getJson('/shopping/data/history?source=web')->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $webLink);
        $this->deleteJson('/shopping/data/favorites/'.$link->id)->assertOk();
        $this->assertDatabaseCount('shopping_favorites', 0);
        $this->assertDatabaseCount('converted_links', 2);
        $this->assertSame(0, (int) $user->fresh()->available_balance);
    }

    public function test_owner_scope_and_mini_session_revocation(): void
    {
        $a = User::factory()->acceptedTerms()->create(['telegram_id' => 12345002]);
        $b = User::factory()->acceptedTerms()->create(['telegram_id' => 12345003]);
        $aToken = $this->launch(12345002);
        $bToken = $this->launch(12345003);
        $id = $this->withToken($aToken)->postJson('/api/telegram/mini-app/shopping/convert', ['input' => 'https://shopee.vn/product/123456/789012345'])->assertOk()->json('id');
        $this->withToken($bToken)->putJson('/api/telegram/mini-app/shopping/favorites/'.$id)->assertNotFound();
        $this->withToken($bToken)->deleteJson('/api/telegram/mini-app/shopping/favorites/'.$id)->assertNotFound();
        $this->withToken($bToken)->getJson('/api/telegram/mini-app/shopping/history?user_id='.$a->id)->assertOk()->assertJsonCount(0, 'items');
        $this->withToken($bToken)->deleteJson('/api/telegram/mini-app/session')->assertNoContent();
        $this->withToken($bToken)->getJson('/api/telegram/mini-app/shopping/history')->assertUnauthorized();
        $this->actingAs($b)->putJson('/shopping/data/favorites/'.$id)->assertNotFound();
        $this->assertDatabaseCount('shopping_favorites', 0);
    }

    public function test_bulk_limits_partial_failure_and_backend_feature_flag(): void
    {
        User::factory()->acceptedTerms()->create(['telegram_id' => 12345004]);
        $token = $this->launch(12345004);
        $this->withToken($token)->postJson('/api/telegram/mini-app/shopping/bulk', ['inputs' => array_fill(0, 11, 'https://shopee.vn/product/123456/789012345')])->assertUnprocessable();
        $this->assertDatabaseCount('converted_links', 0);
        $this->withToken($token)->postJson('/api/telegram/mini-app/shopping/bulk', ['inputs' => ['https://shopee.vn/product/123456/789012345', 'https://example.test/no', 'https://shopee.vn/product/123456/789012346']])
            ->assertOk()->assertJsonPath('items.0.ok', true)->assertJsonPath('items.1.ok', false)->assertJsonPath('items.2.ok', true);
        $this->assertDatabaseCount('converted_links', 2);
        config(['services.telegram.shopping_bulk_enabled' => false]);
        $this->withToken($token)->postJson('/api/telegram/mini-app/shopping/bulk', ['inputs' => ['https://shopee.vn/product/123456/789012345']])->assertServiceUnavailable();
        $this->assertDatabaseCount('converted_links', 2);
    }

    public function test_terms_are_required_and_vouchers_do_not_expose_provider_tracking(): void
    {
        $user = User::factory()->create(['telegram_id' => 12345005]);
        $token = $this->launch(12345005);
        $this->withToken($token)->postJson('/api/telegram/mini-app/shopping/convert', ['input' => 'https://shopee.vn/product/123456/789012345'])->assertForbidden();
        $this->assertDatabaseCount('converted_links', 0);
        config(['vouchers.accesstrade_token' => 'fixture', 'vouchers.accesstrade_merchant' => 'merchant']);
        VoucherFeed::create(['source' => 'accesstrade', 'synced_at' => now(), 'items' => [
            ['id' => '1', 'title' => 'Giảm giá toàn sàn', 'code' => 'SALE10', 'description' => 'Điều kiện', 'starts_at' => now()->subHour()->timestamp, 'ends_at' => now()->addHour()->timestamp, 'source' => 'accesstrade', 'affiliate_link' => 'https://external.test/affiliate'],
            ['id' => '2', 'title' => 'Hết hạn', 'code' => 'OLD', 'starts_at' => now()->subDays(2)->timestamp, 'ends_at' => now()->subDay()->timestamp, 'source' => 'accesstrade'],
        ]]);
        $this->withToken($token)->getJson('/api/telegram/mini-app/shopping/vouchers')->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.code', 'SALE10')->assertJsonMissingPath('items.0.affiliate_link');
        $this->assertDatabaseCount('users', 1);
    }

    public function test_bot_favorite_callback_is_owner_scoped_and_shared_with_web(): void
    {
        $user = User::factory()->acceptedTerms()->create(['telegram_id' => 12345006]);
        $other = User::factory()->acceptedTerms()->create(['telegram_id' => 12345007]);
        $token = $this->launch(12345006);
        $id = $this->withToken($token)->postJson('/api/telegram/mini-app/shopping/convert', ['input' => 'https://shopee.vn/product/123456/789012345'])->assertOk()->json('id');
        foreach ([$other, $user] as $i => $actor) {
            $this->postJson('/api/telegram/webhook', ['update_id' => 1000 + $i, 'callback_query' => ['id' => 'favorite-'.$i, 'from' => ['id' => $actor->telegram_id], 'message' => ['chat' => ['type' => 'private', 'id' => $actor->telegram_id], 'message_id' => 42], 'data' => 'shop:save:'.$id]], ['X-Telegram-Bot-Api-Secret-Token' => 'shopping-secret'])->assertOk();
        }
        $this->assertDatabaseCount('shopping_favorites', 1);
        $this->assertDatabaseHas('shopping_favorites', ['user_id' => $user->id, 'converted_link_id' => $id]);
        $this->actingAs($user)->getJson('/shopping/data/favorites')->assertOk()->assertJsonPath('items.0.id', $id);
    }

    public function test_price_alert_is_opt_in_shared_owner_scoped_and_notifies_only_fresh_drop(): void
    {
        $user = User::factory()->acceptedTerms()->create(['telegram_id' => 12345008]);
        $other = User::factory()->acceptedTerms()->create(['telegram_id' => 12345009]);
        $token = $this->launch(12345008);
        $id = $this->withToken($token)->postJson('/api/telegram/mini-app/shopping/convert', ['input' => 'https://shopee.vn/product/123456/789012345'])->assertOk()->json('id');
        $this->putJson('/api/telegram/mini-app/shopping/favorites/'.$id)->assertOk();
        $this->getJson('/api/telegram/mini-app/shopping/favorites')->assertOk()->assertJsonPath('items.0.price_alert_enabled', false);
        $this->putJson('/api/telegram/mini-app/shopping/favorites/'.$id.'/price-alert', ['enabled' => true])->assertOk();
        $this->actingAs($other)->putJson('/shopping/data/favorites/'.$id.'/price-alert', ['enabled' => false])->assertNotFound();
        $this->actingAs($user)->getJson('/shopping/data/favorites')->assertOk()->assertJsonPath('items.0.price_alert_enabled', true);

        config(['services.telegram.price_alerts_enabled' => true, 'shopee.data_api_key' => 'fixture']);
        AppSetting::clearCache();
        AppSetting::current()->forceFill(['shopee_data_api_key' => 'fixture'])->save();
        AppSetting::clearCache();
        $data = $this->mock(AddLiveTagClient::class);
        $data->shouldReceive('getProductData')->with('789012345', \Mockery::type(AppSetting::class))->times(4)->andReturn(
            ['ok' => true, 'data' => ['product_name' => 'Fixture', 'product_price_vnd' => 100000]],
            ['ok' => true, 'data' => ['product_price_vnd' => 80000, 'stale' => true]],
            ['ok' => true, 'data' => ['product_name' => 'Fixture', 'product_price_vnd' => 90000]],
            ['ok' => true, 'data' => ['product_price_vnd' => 90000]],
        );
        $alerts = app(ShoppingPriceAlerts::class);
        for ($i = 0; $i < 4; $i++) {
            $alerts->check();
            $this->travel(61)->minutes();
        }
        $this->assertCount(1, Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage') && str_contains($request['text'], 'giảm giá')));
        $this->assertDatabaseHas('shopping_favorites', ['user_id' => $user->id, 'last_price_vnd' => 90000]);
        $this->putJson('/shopping/data/favorites/'.$id.'/price-alert', ['enabled' => false])->assertOk();
        $this->assertDatabaseHas('shopping_favorites', ['user_id' => $user->id, 'price_alert_enabled' => false, 'last_price_vnd' => null]);
    }

    public function test_bot_bulk_partial_failure_retry_and_queue_dedup(): void
    {
        $user = User::factory()->acceptedTerms()->create(['telegram_id' => 12345010]);
        $other = User::factory()->acceptedTerms()->create(['telegram_id' => 12345011]);
        Http::fake(['https://s.shopee.vn/badfixture' => Http::response('', 404)]);
        $service = app(TelegramShoppingBulk::class);
        $service->start($user, ['https://shopee.vn/product/123456/789012345', 'https://example.test/invalid']);
        $this->assertDatabaseCount('converted_links', 1);
        $this->assertDatabaseHas('telegram_shopping_items', ['user_id' => $user->id, 'position' => 1, 'status' => 'done', 'input' => null]);
        $failed = DB::table('telegram_shopping_items')->where('status', 'failed')->first();
        $this->assertNotNull($failed);
        $this->assertFalse($service->retry($other, $failed->id));
        $this->assertTrue($service->retry($user, $failed->id));
        $this->assertDatabaseHas('telegram_shopping_items', ['id' => $failed->id, 'attempts' => 2, 'status' => 'failed']);
        $this->assertDatabaseCount('converted_links', 1);
        $done = DB::table('telegram_shopping_items')->where('status', 'done')->first();
        (new ConvertTelegramShoppingItem($done->id))->handle(app(ShoppingService::class), app(TelegramBotService::class));
        $this->assertDatabaseCount('converted_links', 1);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage') && str_contains($request['text'], 'Link 1/2'));
    }

    public function test_deals_and_price_only_expose_public_fields_even_for_admin_identity(): void
    {
        $user = User::factory()->acceptedTerms()->create(['telegram_id' => 12345012, 'is_admin' => true]);
        $token = $this->launch(12345012);
        $data = $this->mock(AddLiveTagClient::class);
        $data->shouldReceive('getOffers')->once()->with('product', ['keyword' => 'tai nghe', 'sortType' => 2, 'page' => 1, 'limit' => 15], \Mockery::type(AppSetting::class))->andReturn([
            'ok' => true, 'items' => [['shop_id' => 123456, 'item_id' => 789012345, 'name' => 'Tai nghe', 'price_vnd' => 100000, 'commission_rate' => 10, 'rating' => 4.9]], 'has_next_page' => false,
        ]);
        $data->shouldReceive('getPriceCommissionHistory')->once()->with('789012345', 'price', 90, true)->andReturn([
            'ok' => true, 'status' => 'success', 'price' => ['chart' => ['labels' => ['2026-12-13', '2026-12-14'], 'price' => [100000, 90000]]], 'commission' => ['rate' => 70],
        ]);
        $this->withToken($token)->getJson('/api/telegram/mini-app/shopping/deals?q=tai%20nghe')->assertOk()
            ->assertJsonPath('items.0.input', 'https://shopee.vn/product/123456/789012345')
            ->assertJsonMissingPath('items.0.commission_rate')->assertJsonMissingPath('items.0.cashback_rate_percent');
        $this->getJson('/api/telegram/mini-app/shopping/price/789012345?days=90&type=both')->assertOk()
            ->assertJsonPath('points.1.price_vnd', 90000)->assertJsonMissingPath('commission');
        $this->getJson('/api/telegram/mini-app/shopping/price/789012345?days=91')->assertUnprocessable();
    }

    private function launch(int $id): string
    {
        $fields = ['auth_date' => (string) now()->timestamp, 'user' => json_encode(['id' => $id, 'first_name' => 'Minh'], JSON_THROW_ON_ERROR)];
        ksort($fields);
        $pairs = [];
        foreach ($fields as $key => $value) {
            $pairs[] = $key.'='.$value;
        }
        $fields['hash'] = hash_hmac('sha256', implode("\n", $pairs), hash_hmac('sha256', self::TOKEN, 'WebAppData', true));

        return $this->postJson('/api/telegram/mini-app/session', ['init_data' => http_build_query($fields, '', '&', PHP_QUERY_RFC3986)])->assertCreated()->json('token');
    }
}
