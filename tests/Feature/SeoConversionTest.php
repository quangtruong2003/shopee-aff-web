<?php

namespace Tests\Feature;

use App\Models\CashbackOrder;
use App\Models\ConvertedLink;
use App\Models\LegalDocument;
use App\Models\User;
use App\Services\SeoConversionTracker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SeoConversionTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://hoantienshopee.online';

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance('env', 'production');
        config(['seo.ga4_enabled' => true, 'seo.ga4_measurement_id' => 'G-SEO12345']);
        Http::preventStrayRequests();
        $this->withHeader('Sec-Fetch-Site', 'same-origin')->withCredentials();
    }

    private function consent(): string
    {
        $this->postJson(self::ORIGIN.'/analytics/consent', ['granted' => true, 'client_id' => '123456.789012'])->assertNoContent()->assertCookie(SeoConversionTracker::COOKIE);

        return DB::table('seo_analytics_consents')->value('id');
    }

    private function requestWithConsent(string $id): Request
    {
        return Request::create(self::ORIGIN.'/', 'GET', [], [SeoConversionTracker::COOKIE => $id]);
    }

    private function link(User $user): ConvertedLink
    {
        return ConvertedLink::create([
            'user_id' => $user->id, 'affiliate_id' => '123', 'country' => 'vn', 'shop_id' => '123', 'item_id' => '456',
            'raw_input' => 'https://shopee.vn/product/123/456', 'clean_landing_url' => 'https://shopee.vn/product/123/456',
            'affiliate_link' => 'https://shopee.vn/product/123/456', 'source' => 'web', 'cashback_rate_snapshot' => 70, 'was_short_link' => false,
        ]);
    }

    public function test_consent_validates_client_and_revocation_erases_identifier(): void
    {
        $this->postJson(self::ORIGIN.'/analytics/consent', ['granted' => true, 'client_id' => 'email@example.com'])->assertUnprocessable();
        $this->postJson('https://other.example.com/analytics/consent', ['granted' => true, 'client_id' => '123.456'])->assertNotFound();
        $id = $this->consent();
        $this->assertSame('123456.789012', Crypt::decryptString(DB::table('seo_analytics_consents')->where('id', $id)->value('client_id')));
        app(SeoConversionTracker::class)->capture($this->requestWithConsent($id), 'sign_up', 1);
        $this->withCookie(SeoConversionTracker::COOKIE, $id)->postJson(self::ORIGIN.'/analytics/consent', ['granted' => false])->assertNoContent();
        $this->assertDatabaseHas('seo_analytics_consents', ['id' => $id, 'client_id' => null]);
        $this->assertDatabaseHas('seo_conversion_events', ['event_name' => 'sign_up', 'state' => 'revoked']);
    }

    public function test_browser_optout_blocks_capture_and_grant_before_server_revocation(): void
    {
        $id = $this->consent();
        $request = Request::create(self::ORIGIN.'/', 'GET', [], [SeoConversionTracker::COOKIE => $id, 'seo_analytics_optout' => '1']);
        app(SeoConversionTracker::class)->capture($request, 'sign_up', 42);
        $this->assertDatabaseCount('seo_conversion_events', 0);
        $this->withCookie(SeoConversionTracker::COOKIE, $id)->withUnencryptedCookie('seo_analytics_optout', '1')->postJson(self::ORIGIN.'/analytics/consent', ['granted' => true, 'client_id' => '123.456'])->assertConflict();
        $this->withCookie(SeoConversionTracker::COOKIE, $id)->withUnencryptedCookie('seo_analytics_optout', '1')->postJson(self::ORIGIN.'/analytics/consent', ['granted' => false])->assertNoContent();
        $this->assertDatabaseHas('seo_analytics_consents', ['id' => $id, 'client_id' => null]);
    }

    public function test_consent_deadline_is_not_extended_by_a_new_client_or_session(): void
    {
        $this->freezeTime();
        $deadline = now()->addDays(5)->timestamp;
        $this->postJson(self::ORIGIN.'/analytics/consent', ['granted' => true, 'client_id' => '123.456', 'expires_at' => $deadline])->assertNoContent()->assertHeader('X-Analytics-Expires-At', (string) $deadline);
        $id = DB::table('seo_analytics_consents')->value('id');
        $this->withCookie(SeoConversionTracker::COOKIE, $id)->getJson(self::ORIGIN.'/analytics/consent/status')->assertOk()->assertJsonPath('expires_at', $deadline);
        $this->withCookie(SeoConversionTracker::COOKIE, $id)->postJson(self::ORIGIN.'/analytics/consent', ['granted' => true, 'client_id' => '555.666', 'expires_at' => now()->addDays(90)->timestamp])->assertNoContent()->assertHeader('X-Analytics-Expires-At', (string) $deadline);
        $replacement = DB::table('seo_analytics_consents')->whereNotNull('client_id')->value('id');
        $this->travel(6)->days();
        $this->withCookie(SeoConversionTracker::COOKIE, $replacement)->getJson(self::ORIGIN.'/analytics/consent/status')->assertOk()->assertJsonPath('expires_at', null);
        $this->withCookie(SeoConversionTracker::COOKIE, $replacement)->postJson(self::ORIGIN.'/analytics/consent', ['granted' => true, 'client_id' => '555.666', 'expires_at' => $deadline])->assertNoContent()->assertHeader('X-Analytics-Expires-At', '0');
        $this->assertSame(0, DB::table('seo_analytics_consents')->whereNotNull('client_id')->count());
    }

    public function test_registration_requires_consent_and_records_success_only(): void
    {
        $id = $this->consent();
        $input = ['accept_terms' => true, 'document_id' => LegalDocument::current('terms')->id, 'name' => 'Test Member', 'email' => 'member@example.com', 'password' => 'test-password-longer', 'password_confirmation' => 'test-password-longer'];
        $this->withCookie(SeoConversionTracker::COOKIE, $id)->post(self::ORIGIN.'/register', $input)->assertRedirect();
        $this->assertDatabaseCount('seo_conversion_events', 1);
        $this->assertDatabaseHas('seo_conversion_events', ['event_name' => 'sign_up', 'consent_id' => $id]);
        app(SeoConversionTracker::class)->capture(Request::create(self::ORIGIN.'/'), 'sign_up', 999);
        $this->assertDatabaseCount('seo_conversion_events', 1);
    }

    public function test_link_click_and_order_milestones_are_deduplicated_and_consent_scoped(): void
    {
        $id = $this->consent();
        $member = User::factory()->create();
        $link = $this->link($member);
        $other = $this->link(User::factory()->create());
        $tracker = app(SeoConversionTracker::class);
        $req = $this->requestWithConsent($id);
        $tracker->capture($req, 'affiliate_link_created', $link->id, $link->id);
        $tracker->capture($req, 'affiliate_link_created', $link->id, $link->id);
        $this->withCookie(SeoConversionTracker::COOKIE, $id)->postJson(self::ORIGIN.'/analytics/click', ['link_id' => $other->id])->assertNoContent();
        $this->assertDatabaseCount('seo_conversion_events', 1);
        for ($i = 0; $i < 2; $i++) {
            $this->withCookie(SeoConversionTracker::COOKIE, $id)->postJson(self::ORIGIN.'/analytics/click', ['link_id' => $link->id])->assertNoContent();
            CashbackOrder::create(['unique_item_key' => 'item-'.$i, 'order_id' => 'order-A', 'user_id' => $member->id, 'converted_link_id' => $link->id, 'shopee_status' => 'completed', 'payout_status' => CashbackOrder::PAYOUT_UNLOCKED, 'unlocked_amount_vnd' => 1000, 'unlocked_at' => now()]);
        }
        $tracker->syncOrders();
        $tracker->syncOrders();
        $this->assertDatabaseCount('seo_conversion_events', 4);
        foreach (['affiliate_link_created', 'affiliate_click', 'cashback_order_created', 'cashback_confirmed'] as $event) {
            $this->assertSame(1, DB::table('seo_conversion_events')->where('event_name', $event)->count());
        }
    }

    public function test_sender_uses_private_file_and_does_not_resend_accepted_events(): void
    {
        $id = $this->consent();
        app(SeoConversionTracker::class)->capture($this->requestWithConsent($id), 'sign_up', 42);
        $file = tempnam(sys_get_temp_dir(), 'ga4-test-');
        try {
            file_put_contents($file, 'test-only-secret');
            config(['seo.ga4_api_secret_file' => $file]);
            Http::fake(['https://www.google-analytics.com/mp/collect*' => Http::response('', 204)]);
            $this->artisan('seo:send-conversions')->assertSuccessful();
            $this->artisan('seo:send-conversions')->assertSuccessful();
            Http::assertSentCount(1);
            Http::assertSent(function ($request): bool {
                return $request['client_id'] === '123456.789012' && $request['events'][0]['name'] === 'sign_up'
                    && array_keys($request['events'][0]['params']) === ['engagement_time_msec']
                    && ! isset($request['user_id']) && ! isset($request['user_properties']);
            });
            $this->assertDatabaseHas('seo_conversion_events', ['event_name' => 'sign_up', 'state' => 'accepted']);
        } finally {
            unlink($file);
        }
    }

    public function test_session_attribution_is_snapshotted_for_online_events_only(): void
    {
        $this->freezeTime();
        $sessionId = (string) now()->subMinutes(2)->timestamp;
        $this->postJson(self::ORIGIN.'/analytics/consent', ['granted' => true, 'client_id' => '123456.789012', 'session_id' => $sessionId])->assertNoContent();
        $id = DB::table('seo_analytics_consents')->value('id');
        $this->assertSame($sessionId, Crypt::decryptString(DB::table('seo_analytics_consents')->value('session_id')));
        $tracker = app(SeoConversionTracker::class);
        $tracker->capture($this->requestWithConsent($id), 'sign_up', 42);
        $this->travel(31)->minutes();
        $tracker->capture($this->requestWithConsent($id), 'sign_up', 43);
        $file = tempnam(sys_get_temp_dir(), 'ga4-test-');
        try {
            file_put_contents($file, 'test-only-secret');
            config(['seo.ga4_api_secret_file' => $file]);
            Http::fake(['https://www.google-analytics.com/mp/collect*' => Http::response('', 204)]);
            $this->artisan('seo:send-conversions')->assertSuccessful();

            $requests = Http::recorded();
            $this->assertSame((int) $sessionId, $requests[0][0]['events'][0]['params']['session_id']);
            $this->assertSame(['engagement_time_msec' => 1], $requests[1][0]['events'][0]['params']);
            $this->assertSame(0, DB::table('seo_conversion_events')->whereNotNull('session_id')->count());
        } finally {
            unlink($file);
        }
    }

    public function test_dns_failure_leaves_pending_events_and_recovery_does_not_duplicate(): void
    {
        $id = $this->consent();
        app(SeoConversionTracker::class)->capture($this->requestWithConsent($id), 'sign_up', 42);
        $file = tempnam(sys_get_temp_dir(), 'ga4-test-');
        try {
            file_put_contents($file, 'test-only-secret');
            config(['seo.ga4_api_secret_file' => $file, 'seo.ga4_dns_over_https' => true]);
            Http::fake([
                'https://dns.google/resolve*' => Http::sequence()
                    ->push(['Status' => 0, 'Answer' => [['type' => 1, 'data' => '0.0.0.0']]])
                    ->push(['Status' => 0, 'Answer' => [['type' => 1, 'data' => '8.8.8.8']]]),
                'https://www.google-analytics.com/mp/collect*' => Http::response('', 204),
            ]);
            $this->artisan('seo:send-conversions')->assertFailed();
            $this->assertDatabaseHas('seo_conversion_events', ['event_name' => 'sign_up', 'state' => 'pending']);
            Http::assertSentCount(1);
            $this->artisan('seo:send-conversions')->assertSuccessful();
            $this->artisan('seo:send-conversions')->assertSuccessful();
            Http::assertSentCount(3);
            $this->assertDatabaseHas('seo_conversion_events', ['event_name' => 'sign_up', 'state' => 'accepted']);
        } finally {
            unlink($file);
        }
    }

    public function test_ambiguous_delivery_is_not_retried_and_unattempted_events_remain_pending(): void
    {
        $id = $this->consent();
        $tracker = app(SeoConversionTracker::class);
        $tracker->capture($this->requestWithConsent($id), 'sign_up', 42);
        $tracker->capture($this->requestWithConsent($id), 'affiliate_link_created', 43);
        $file = tempnam(sys_get_temp_dir(), 'ga4-test-');
        try {
            file_put_contents($file, 'test-only-secret');
            config(['seo.ga4_api_secret_file' => $file]);
            Http::fake(['https://www.google-analytics.com/mp/collect*' => Http::sequence()->push('', 503)->push('', 204)]);
            $this->artisan('seo:send-conversions')->assertFailed();
            $this->assertDatabaseHas('seo_conversion_events', ['event_name' => 'sign_up', 'state' => 'unknown']);
            $this->assertDatabaseHas('seo_conversion_events', ['event_name' => 'affiliate_link_created', 'state' => 'pending']);
            $this->artisan('seo:send-conversions')->assertSuccessful();
            $this->artisan('seo:send-conversions')->assertSuccessful();
            Http::assertSentCount(2);
            $this->assertDatabaseHas('seo_conversion_events', ['event_name' => 'sign_up', 'state' => 'unknown']);
            $this->assertDatabaseHas('seo_conversion_events', ['event_name' => 'affiliate_link_created', 'state' => 'accepted']);
        } finally {
            unlink($file);
        }
    }

    public function test_connection_failure_and_stale_sending_events_are_not_blindly_retried(): void
    {
        $id = $this->consent();
        $tracker = app(SeoConversionTracker::class);
        $tracker->capture($this->requestWithConsent($id), 'sign_up', 42);
        $tracker->capture($this->requestWithConsent($id), 'affiliate_link_created', 43);
        DB::table('seo_conversion_events')->where('event_name', 'affiliate_link_created')->update(['state' => 'sending', 'updated_at' => now()->subMinutes(11)]);
        $file = tempnam(sys_get_temp_dir(), 'ga4-test-');
        try {
            file_put_contents($file, 'test-only-secret');
            config(['seo.ga4_api_secret_file' => $file]);
            Http::fake(['https://www.google-analytics.com/mp/collect*' => Http::failedConnection()]);
            $this->artisan('seo:send-conversions')->assertFailed();
            $this->assertDatabaseHas('seo_conversion_events', ['event_name' => 'sign_up', 'state' => 'unknown']);
            $this->assertDatabaseHas('seo_conversion_events', ['event_name' => 'affiliate_link_created', 'state' => 'unknown']);
            $this->artisan('seo:send-conversions')->assertSuccessful();
        } finally {
            unlink($file);
        }
    }

    public function test_validation_fails_when_ga4_is_disabled(): void
    {
        config(['seo.ga4_enabled' => false]);

        $this->artisan('seo:send-conversions', ['--validate' => true])->assertFailed();
        Http::assertNothingSent();
    }

    public function test_validation_endpoint_does_not_record_real_events(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'ga4-test-');
        try {
            file_put_contents($file, 'test-only-secret');
            config(['seo.ga4_api_secret_file' => $file]);
            Http::fake(['https://www.google-analytics.com/debug/mp/collect*' => Http::response(['validationMessages' => []])]);
            $this->artisan('seo:send-conversions', ['--validate' => true])->assertSuccessful();
            Http::assertSent(fn ($request) => count($request['events']) === 5);
            $this->assertDatabaseCount('seo_conversion_events', 0);
        } finally {
            unlink($file);
        }
    }
}
