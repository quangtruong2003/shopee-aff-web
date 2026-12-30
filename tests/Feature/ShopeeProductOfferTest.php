<?php

namespace Tests\Feature;

use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\ShopeePortalShortlinkClient;
use App\Services\ShopeeProductMetadataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ShopeeProductOfferTest extends TestCase
{
    use RefreshDatabase;

    private const PORTAL = 'https://affiliate.shopee.vn/api/v3/offer/product';

    private const LG = 'http://127.0.0.1:8767/v1/product-offers';

    private function configurePortal(): void
    {
        Http::preventStrayRequests();
        AffiliateAccount::create(['name' => 'Demo', 'affiliate_id' => '123456', 'is_active' => true]);
        $settings = AppSetting::current(fresh: true);
        $settings->update(['default_cashback_rate' => 60]);
        $settings->saveShopeePortalCookie('SPC_EC=sample', ['status' => 'ready', 'affiliate_id' => '123456']);
        Cache::put(ShopeePortalShortlinkClient::CSRF_CACHE_KEY, 'sample', 300);
    }

    private function offer(string $id, int $sellerRate = 5000): array
    {
        return [
            'item_id' => $id,
            'batch_item_for_item_card_full' => [
                'itemid' => $id, 'shopid' => 789, 'name' => 'Bình giữ nhiệt Inox '.$id,
                'price' => 136000000000, 'stock' => 7, 'image' => 'vn-11134207-testimage',
            ],
            'commission_rate_detail' => [
                'shopee_commission_detail' => [
                    'social_media_shop_base_exist_commission_rate' => 2500,
                    'shopee_video_shop_base_discovery_commission_rate' => 8000,
                ],
                'seller_commission_detail' => ['social_media_default_exist_commission_rate' => $sellerRate],
                'channel_cap' => ['exist_user' => ['social_media_cap' => 4000000000]],
            ],
        ];
    }

    public function test_link_preview_uses_social_offer_and_reuses_only_the_account_amount_across_cashback_rates(): void
    {
        $this->configurePortal();
        Http::fake([self::PORTAL.'?item_id=123' => Http::response(['code' => 0, 'data' => $this->offer('123')])]);
        $this->postJson(route('converter.preview'), ['input' => 'https://shopee.vn/product/789/123'])
            ->assertOk()->assertJsonPath('metadata_source', 'portal_cookie')
            ->assertJsonPath('estimated_cashback_vnd', 61200)
            ->assertJsonMissingPath('estimated_commission_vnd')->assertJsonMissingPath('seller_rate_percent')
            ->assertJsonMissingPath('estimated_retained_vnd');
        $data = app(ShopeeProductMetadataService::class)->resolveMetadata('vn', '789', '123', userCashbackRate: 45);
        $this->assertSame(102000, $data['estimated_commission_vnd']);
        $this->assertSame(45900, $data['estimated_cashback_vnd']);
        $this->assertSame(7.5, $data['estimated_commission_rate']);
        Http::assertSentCount(1);
    }

    public function test_lg_fallback_limits_only_platform_commission_and_returns_admin_breakdown(): void
    {
        $this->configurePortal();
        AppSetting::current()->clearShopeePortalCookie();
        $file = tempnam(sys_get_temp_dir(), 'offer-lg-');
        file_put_contents($file, str_repeat('b', 64));
        config()->set('shopee.browser_shortlink.lg_token_path', $file);
        $offer = $this->offer('123');
        $offer['commission_rate_detail']['channel_cap']['exist_user']['social_media_cap'] = 2000000000;
        try {
            Http::fake([
                self::LG => Http::response(['ok' => true, 'affiliate_id' => '123456', 'offers' => [$offer]]),
            ]);
            $admin = User::factory()->create(['is_admin' => true, 'custom_cashback_rate' => 45]);
            $this->actingAs($admin)->postJson(route('converter.preview'), ['input' => 'https://shopee.vn/product/789/123'])
                ->assertOk()->assertJsonPath('metadata_source', 'lg_worker')
                ->assertJsonPath('is_capped', true)->assertJsonPath('shopee_com_vnd', 20000)
                ->assertJsonPath('seller_com_vnd', 68000)->assertJsonPath('estimated_commission_vnd', 88000)
                ->assertJsonPath('estimated_cashback_vnd', 39600)->assertJsonPath('estimated_retained_vnd', 48400);
            Http::assertSentCount(1);
        } finally {
            unlink($file);
        }
    }

    public function test_fractional_platform_and_xtra_commissions_round_like_shopee_per_product(): void
    {
        $this->configurePortal();
        $offer = $this->offer('123', 7000);
        $offer['batch_item_for_item_card_full']['price'] = 30078400000;
        $offer['commission_rate_detail']['shopee_commission_detail']['social_media_shop_base_exist_commission_rate'] = 7000;
        $offer['commission_rate_detail']['channel_cap']['exist_user']['social_media_cap'] = 4000000000;
        Http::fake([self::PORTAL.'?item_id=123' => Http::response(['code' => 0, 'data' => $offer])]);

        $data = app(ShopeeProductMetadataService::class)->resolveMetadata('vn', '789', '123', userCashbackRate: 50);

        $this->assertSame('portal_cookie', $data['metadata_source']);
        $this->assertSame(14.0, $data['estimated_commission_rate']);
        $this->assertSame(7.0, $data['shopee_rate_percent']);
        $this->assertSame(7.0, $data['seller_rate_percent']);
        $this->assertSame(42110, $data['estimated_commission_vnd']);
        $this->assertSame(21055, $data['shopee_com_vnd']);
        $this->assertSame(21055, $data['seller_com_vnd']);
        $this->assertTrue($data['is_xtra']);
        $this->assertFalse($data['is_capped']);
    }

    public function test_offers_from_another_shop_are_discarded_and_missing_account_data_does_not_break_preview(): void
    {
        $this->configurePortal();
        Http::fake([self::PORTAL.'?item_id=123' => Http::response(['code' => 0, 'data' => $this->offer('123')])]);
        $this->postJson(route('converter.preview'), ['input' => 'https://shopee.vn/product/888/123'])
            ->assertOk()->assertJsonPath('estimated_cashback_vnd', null);
        $this->postJson(route('converter.compare'), ['shop_id' => '888', 'item_id' => '123'])
            ->assertServiceUnavailable()->assertExactJson(['ok' => false]);
        Http::assertSentCount(1);
    }

    public function test_comparison_pages_only_distinct_similar_products_with_higher_cashback_without_creating_links(): void
    {
        $this->configurePortal();
        $other = $this->offer('901', 9000);
        $other['batch_item_for_item_card_full']['stock'] = 0;
        $products = [
            $this->offer('123', 9000), $this->offer('125', 6000), $other, $this->offer('125', 6000),
            $this->offer('129', 7000), $this->offer('128', 8000), $this->offer('126', 5000),
            $this->offer('127', 7500), $this->offer('130', 1000), $this->offer('131', 5500),
            $this->offer('132', 9000),
        ];
        $offer = $this->offer('123');
        foreach ($products as $product) {
            $seller = $product['commission_rate_detail']['seller_commission_detail']['social_media_default_exist_commission_rate'] / 1000;
            unset($product['commission_rate_detail']);
            $product['seller_commission_rate'] = number_format($seller, 1, ',', '').'%';
            $product['default_commission_rate'] = number_format(2.5 + $seller, 1, ',', '').'%';
            $offer['similar_product_offers']['list'][] = $product;
        }
        $responses = [self::PORTAL.'?item_id=123' => Http::response(['code' => 0, 'data' => $offer])];
        foreach ($products as $product) {
            if ($product['item_id'] === '123') {
                continue;
            }
            // Its optimistic card does not match the current product-specific platform cap.
            if ($product['item_id'] === '129') {
                $product['commission_rate_detail']['channel_cap']['exist_user']['social_media_cap'] = 100000;
            }
            if ($product['item_id'] === '132') {
                $product['batch_item_for_item_card_full']['stock'] = 0;
            }
            $responses[self::PORTAL.'?item_id='.$product['item_id']] = Http::response(['code' => 0, 'data' => $product]);
        }
        Http::fake($responses);
        $params = ['shop_id' => '789', 'item_id' => '123', 'cashback_rate_percent' => 99];
        $this->postJson(route('converter.compare'), $params)
            ->assertOk()->assertJsonCount(3, 'items')->assertJsonPath('has_more', true)->assertJsonPath('partial', false)->assertJsonPath('baseline_cashback_vnd', 61200)
            ->assertJsonPath('items.0.url', 'https://shopee.vn/product/789/128')
            ->assertJsonPath('items.0.cashback_vnd', 85680)
            ->assertJsonMissingPath('items.0.estimated_commission_rate');
        $this->postJson(route('converter.compare'), $params + ['page' => 2])
            ->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('has_more', false)
            ->assertJsonPath('items.0.url', 'https://shopee.vn/product/789/131');
        $this->assertSame(1, Http::recorded(fn ($req) => $req->url() === self::PORTAL.'?item_id=125')->count());
        $this->assertDatabaseCount('converted_links', 0);
    }

    public function test_zero_user_share_is_known_zero_and_no_comparison_lookup_is_needed(): void
    {
        $this->configurePortal();
        AppSetting::current()->update(['default_cashback_rate' => 0]);
        Http::fake([self::PORTAL.'?item_id=123' => Http::response(['code' => 0, 'data' => $this->offer('123')])]);
        $this->postJson(route('converter.compare'), ['shop_id' => '789', 'item_id' => '123'])
            ->assertOk()->assertExactJson(['items' => [], 'has_more' => false, 'partial' => false, 'baseline_cashback_vnd' => 0]);
        Http::assertNothingSent();
        $this->postJson(route('converter.preview'), ['input' => 'https://shopee.vn/product/789/123'])
            ->assertOk()->assertJsonPath('estimated_cashback_vnd', 0);
        Http::assertSentCount(1);
    }

    public function test_one_monotonic_budget_is_shared_by_the_original_and_every_candidate(): void
    {
        $this->configurePortal();
        $original = $this->offer('700');
        $candidate = $this->offer('701', 8500);
        $original['similar_product_offers']['list'] = [$candidate];
        $deadlines = [];
        $this->mock(ShopeePortalShortlinkClient::class)->shouldReceive('productOffer')->twice()
            ->andReturnUsing(function ($settings, $account, string $item, int $deadline) use ($original, $candidate, &$deadlines): array {
                $deadlines[] = $deadline;

                return ['source' => 'portal_cookie', 'offer' => $item === '700' ? $original : $candidate];
            });
        $before = hrtime(true);
        $this->postJson(route('converter.compare'), ['shop_id' => '789', 'item_id' => '700'])
            ->assertOk()->assertJsonCount(1, 'items');
        $this->assertSame($deadlines[0], $deadlines[1]);
        $this->assertGreaterThan($before, $deadlines[0]);
        $this->assertLessThanOrEqual(hrtime(true) + 20_000_000_000, $deadlines[0]);
    }

    public function test_unverified_or_malformed_account_offer_is_never_presented_as_an_account_estimate(): void
    {
        $this->configurePortal();
        $badCap = $this->offer('271');
        unset($badCap['commission_rate_detail']['channel_cap']);
        $zeroCap = $this->offer('272');
        $zeroCap['commission_rate_detail']['channel_cap']['exist_user']['social_media_cap'] = 0;
        $badName = $this->offer('273');
        $badName['batch_item_for_item_card_full']['name'] = ['not a string'];
        $overflow = $this->offer('274');
        $overflow['batch_item_for_item_card_full']['price'] = '1000000000000000000000000000';
        $missingDetail = $this->offer('275');
        $missingDetail['commission_rate_detail'] = [];
        $missingDetail['default_commission_rate'] = '7,5%';
        $missingDetail['seller_commission_rate'] = '5%';
        $offers = [$badCap, $zeroCap, $badName, $overflow, $missingDetail];
        $responses = [];
        foreach ($offers as $offer) {
            $responses[self::PORTAL.'?item_id='.$offer['item_id']] = Http::response(['code' => 0, 'data' => $offer]);
        }
        Http::fake($responses);
        foreach ($offers as $offer) {
            $this->postJson(route('converter.preview'), ['input' => 'https://shopee.vn/product/789/'.$offer['item_id']])
                ->assertOk()->assertJsonPath('estimated_cashback_vnd', null);
        }
    }

    public function test_unconfirmed_recommendation_is_not_promoted_or_mistaken_for_a_complete_empty_search(): void
    {
        $this->configurePortal();
        $original = $this->offer('200');
        $original['similar_product_offers']['list'] = [$this->offer('201', 8000), $this->offer('202', 6000)];
        Http::fake([
            self::PORTAL.'?item_id=200' => Http::response(['code' => 0, 'data' => $original]),
            self::PORTAL.'?item_id=201' => Http::response([], 403),
        ]);
        $this->postJson(route('converter.compare'), ['shop_id' => '789', 'item_id' => '200'])
            ->assertOk()->assertExactJson(['items' => [], 'has_more' => false, 'partial' => true, 'baseline_cashback_vnd' => 61200]);
        Http::assertSentCount(2);
        $this->assertDatabaseCount('converted_links', 0);
    }

    public function test_absent_similar_list_is_distinct_from_an_explicitly_empty_list(): void
    {
        $this->configurePortal();
        $empty = $this->offer('203');
        $empty['similar_product_offers']['list'] = [];
        Http::fake([
            self::PORTAL.'?item_id=203' => Http::response(['code' => 0, 'data' => $empty]),
            self::PORTAL.'?item_id=204' => Http::response(['code' => 0, 'data' => $this->offer('204')]),
        ]);
        foreach (['203' => false, '204' => true] as $id => $partial) {
            $this->postJson(route('converter.compare'), ['shop_id' => '789', 'item_id' => (string) $id])
                ->assertOk()->assertExactJson(['items' => [], 'partial' => $partial, 'has_more' => false, 'baseline_cashback_vnd' => 61200]);
        }
    }

    public function test_missing_detail_stock_or_malformed_candidate_produces_partial_results_not_a_false_recommendation(): void
    {
        $this->configurePortal();
        $original = $this->offer('210');
        $candidate = $this->offer('211', 8000);
        $original['similar_product_offers']['list'] = [$candidate, ['item_id' => []]];
        unset($candidate['batch_item_for_item_card_full']['stock']);
        Http::fake([
            self::PORTAL.'?item_id=210' => Http::response(['code' => 0, 'data' => $original]),
            self::PORTAL.'?item_id=211' => Http::response(['code' => 0, 'data' => $candidate]),
        ]);
        $this->postJson(route('converter.compare'), ['shop_id' => '789', 'item_id' => '210'])
            ->assertOk()->assertExactJson(['items' => [], 'has_more' => false, 'partial' => true, 'baseline_cashback_vnd' => 61200]);
        Http::assertSentCount(2);
    }

    public function test_comparison_rejects_invalid_product_ids_and_unbounded_pages(): void
    {
        $this->postJson(route('converter.compare'), ['shop_id' => '0', 'item_id' => '12?x', 'page' => 11])
            ->assertUnprocessable()->assertJsonValidationErrors(['shop_id', 'item_id', 'page']);
    }

    public function test_mismatched_lg_session_never_supplies_the_offer_or_discloses_credentials(): void
    {
        $this->configurePortal();
        AppSetting::current()->clearShopeePortalCookie();
        $file = tempnam(sys_get_temp_dir(), 'offer-lg-');
        file_put_contents($file, str_repeat('a', 64));
        config()->set('shopee.browser_shortlink.lg_token_path', $file);
        try {
            Http::fake([
                self::LG => Http::response(['ok' => true, 'affiliate_id' => '987654', 'offers' => [['item_id' => '123']]]),
            ]);
            $result = app(ShopeePortalShortlinkClient::class)->productOffer(AppSetting::current(), '123456', '123');
            $this->assertNull($result);
            Http::assertSent(fn ($request) => $request->url() === self::LG && $request->data() === ['affiliate_id' => '123456', 'item_ids' => ['123']]);
            Http::assertSentCount(1);
        } finally {
            unlink($file);
        }
    }
}
