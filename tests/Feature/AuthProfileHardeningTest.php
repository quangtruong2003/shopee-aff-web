<?php

namespace Tests\Feature;

use App\Jobs\SendTelegramMessageJob;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\ConvertedLink;
use App\Models\LegalDocument;
use App\Models\PrivacyRequest;
use App\Models\Referral;
use App\Models\ReferralCommission;
use App\Models\TelegramLinkToken;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Services\GmailSmtp;
use App\Services\ProfileSecurity;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Mockery;
use Tests\TestCase;

class AuthProfileHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        AppSetting::clearCache();
        AppSetting::create(AppSetting::defaults());
    }

    public function test_verified_google_email_claims_unverified_local_account_and_invalidates_unproven_credentials(): void
    {
        Queue::fake([SendTelegramMessageJob::class]);
        config(['services.google.client_id' => 'fixture-google', 'services.google.client_secret' => 'fixture-secret']);
        $this->mockGoogleUser('google-claimed', 'victim@example.test', true);

        $attackerReferrer = tap(User::factory()->create(), fn (User $u) => $u->forceFill(['pending_balance' => 5000])->save());
        $victim = User::factory()->unverified()->create([
            'email' => 'victim@example.test',
            'password' => 'password',
            'remember_token' => 'squatter-token',
            'telegram_id' => 555444333,
            'telegram_username' => 'squatter',
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'NGUYEN VAN A',
        ]);
        $victim->forceFill([
            'referred_by_user_id' => $attackerReferrer->id,
            'legal_registration_pending' => true,
            'available_balance' => 100000,
        ])->save();

        $oldTerms = LegalDocument::create([
            'kind' => 'terms',
            'version' => '0.9',
            'title' => 'Old terms',
            'sections' => [],
            'published_at' => now()->subDays(2),
            'effective_at' => now()->subDays(2),
        ]);
        DB::table('legal_acceptances')->insert([
            'user_id' => $victim->id,
            'legal_document_id' => $oldTerms->id,
            'accepted_at' => now()->subDay(),
        ]);
        $referral = Referral::create([
            'referrer_id' => $attackerReferrer->id,
            'referred_user_id' => $victim->id,
            'referral_code_used' => $attackerReferrer->referral_code,
            'source' => 'web',
        ]);
        ReferralCommission::create([
            'idempotency_key' => 'claim-commission-fixture',
            'referral_id' => $referral->id,
            'referrer_id' => $attackerReferrer->id,
            'referred_user_id' => $victim->id,
            'source_type' => ReferralCommission::SOURCE_ORDER,
            'source_id' => 1,
            'tier_key' => ReferralCommission::TIER_BRONZE,
            'rate_percent' => 10,
            'base_amount_vnd' => 50000,
            'raw_commission_vnd' => 5000,
            'commission_vnd' => 5000,
            'status' => ReferralCommission::STATUS_PENDING,
        ]);
        ConvertedLink::create([
            'user_id' => $victim->id,
            'affiliate_id' => '17392840123',
            'country' => 'vn',
            'shop_id' => '123',
            'item_id' => '456',
            'raw_input' => 'https://shopee.vn/product/123/456',
            'clean_landing_url' => 'https://shopee.vn/product/123/456',
            'affiliate_link' => 'https://s.shopee.vn/an_redir?x=1',
            'sub_id' => $victim->trackingCode().'-web',
            'source' => ConvertedLink::SOURCE_WEB,
            'cashback_rate_snapshot' => 70,
            'was_short_link' => false,
        ]);
        $pendingWithdrawal = app(WalletService::class)->createWithdrawal($victim->fresh(), 50000);
        $this->assertSame(Withdrawal::STATUS_PENDING, $pendingWithdrawal->status);

        $linkToken = TelegramLinkToken::issue($victim, TelegramLinkToken::PURPOSE_MAGIC_LOGIN);
        $resetToken = Password::createToken($victim);
        config(['session.driver' => 'database']);
        DB::table('sessions')->insert([
            'id' => 'squatter-session',
            'user_id' => $victim->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'test',
            'payload' => base64_encode('a:0:{}'),
            'last_activity' => now()->timestamp,
        ]);

        $this->get(route('auth.google.callback'))->assertRedirect(route('converter.index'));

        $this->assertAuthenticatedAs($victim->fresh());
        $fresh = $victim->fresh();
        $this->assertSame('google-claimed', $fresh->google_id);
        $this->assertNotNull($fresh->email_verified_at);
        $this->assertNull($fresh->password);
        $this->assertNull($fresh->telegram_id);
        $this->assertNull($fresh->telegram_username);
        $this->assertNotNull($linkToken->fresh()->used_at);
        $this->assertNotSame('squatter-token', $fresh->remember_token);
        $this->assertStringContainsString('googleusercontent.com', (string) $fresh->google_avatar_url);
        $this->assertDatabaseMissing('sessions', ['id' => 'squatter-session']);
        $this->assertFalse(Password::tokenExists($victim, $resetToken));

        $this->assertSame(1, $fresh->session_epoch);
        $this->assertFalse($fresh->legal_registration_pending);
        $this->assertNull($fresh->bank_code);
        $this->assertNull($fresh->bank_account_number);
        $this->assertNull($fresh->bank_account_name);
        $this->assertNull($fresh->bank_account_hash);
        $this->assertNull($fresh->referred_by_user_id);
        $this->assertDatabaseMissing('referrals', ['referred_user_id' => $victim->id]);
        $this->assertDatabaseMissing('referral_commissions', ['referred_user_id' => $victim->id]);
        $this->assertSame(0, (int) $attackerReferrer->fresh()->pending_balance);
        $this->assertDatabaseMissing('converted_links', ['user_id' => $victim->id]);
        $this->assertDatabaseMissing('legal_acceptances', ['user_id' => $victim->id, 'legal_document_id' => $oldTerms->id]);
        $this->assertDatabaseHas('legal_acceptances', ['user_id' => $victim->id, 'legal_document_id' => LegalDocument::current('terms')->id]);
        $this->assertSame(Withdrawal::STATUS_REJECTED, $pendingWithdrawal->fresh()->status);
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $victim->id,
            'type' => WalletTransaction::TYPE_WITHDRAWAL_REFUND,
        ]);
        $this->assertSame(100000, (int) $fresh->available_balance);
        $this->assertDatabaseHas('admin_audit_logs', [
            'action' => 'auth.google_claim',
            'subject_id' => $victim->id,
        ]);
    }

    public function test_owner_can_claim_even_when_attacker_linked_a_different_google_account(): void
    {
        config(['services.google.client_id' => 'fixture-google', 'services.google.client_secret' => 'fixture-secret']);
        $this->mockGoogleUser('google-real-owner', 'victim2@example.test', true);

        $victim = User::factory()->unverified()->create([
            'email' => 'victim2@example.test',
            'password' => 'password',
            'google_id' => 'google-attacker-linked',
            'bank_code' => 'VCB',
            'bank_account_number' => '1112223334',
            'bank_account_name' => 'NGUYEN VAN B',
        ]);

        $this->get(route('auth.google.callback'))->assertRedirect(route('converter.index'));

        $this->assertAuthenticatedAs($victim);
        $fresh = $victim->fresh();
        $this->assertSame('google-real-owner', $fresh->google_id);
        $this->assertNotNull($fresh->email_verified_at);
        $this->assertNull($fresh->password);
        $this->assertNull($fresh->bank_account_number);
        $this->assertNull($fresh->bank_code);
        $this->assertSame(1, $fresh->session_epoch);
    }

    public function test_linking_google_to_unverified_account_rejects_mismatched_email_and_allows_matching_email(): void
    {
        config(['services.google.client_id' => 'fixture-google', 'services.google.client_secret' => 'fixture-secret']);
        $mismatch = Mockery::mock(\Laravel\Socialite\Two\User::class);
        $mismatch->shouldReceive('getId')->andReturn('google-mismatch');
        $mismatch->shouldReceive('getEmail')->andReturn('other@example.test');
        $mismatch->shouldReceive('getName')->andReturn('Other');
        $mismatch->shouldReceive('getRaw')->andReturn(['email_verified' => true]);

        $matching = Mockery::mock(\Laravel\Socialite\Two\User::class);
        $matching->shouldReceive('getId')->andReturn('google-matching');
        $matching->shouldReceive('getEmail')->andReturn('unverified-owner@example.test');
        $matching->shouldReceive('getName')->andReturn('Owner');
        $matching->shouldReceive('getRaw')->andReturn(['email_verified' => true]);

        $provider = Mockery::mock(Provider::class);
        $provider->shouldReceive('user')->twice()->andReturn($mismatch, $matching);
        Socialite::shouldReceive('driver')->with('google')->twice()->andReturn($provider);

        $user = User::factory()->unverified()->create([
            'email' => 'unverified-owner@example.test',
            'password' => 'password',
        ]);
        $this->actingAs($user);
        $this->postJson(route('profile.reauth'), ['scope' => 'connections', 'current_password' => 'password'])->assertOk();

        $flow = ['profile.google_flow' => ['user' => $user->id, 'mode' => 'link', 'expires' => now()->addMinutes(5)->timestamp]];
        $this->withSession($flow)->get(route('auth.google.callback'))
            ->assertRedirect(route('profile.edit', ['section' => 'connections']))
            ->assertSessionHas('error');
        $this->assertNull($user->fresh()->google_id);

        $this->postJson(route('profile.reauth'), ['scope' => 'connections', 'current_password' => 'password'])->assertOk();
        $this->withSession($flow)->get(route('auth.google.callback'))
            ->assertRedirect(route('profile.edit', ['section' => 'connections']))
            ->assertSessionHas('success');
        $this->assertSame('google-matching', $user->fresh()->google_id);
    }

    public function test_google_signup_is_atomic_when_terms_cannot_be_recorded(): void
    {
        config(['services.google.client_id' => 'fixture-google', 'services.google.client_secret' => 'fixture-secret']);
        $this->mockGoogleUser('google-no-terms', 'noterms@example.test', true);
        LegalDocument::query()->update([
            'published_at' => now()->addDay(),
            'effective_at' => now()->addDay(),
        ]);

        $this->get(route('auth.google.callback'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('error');

        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['google_id' => 'google-no-terms']);
        $this->assertDatabaseMissing('users', ['email' => 'noterms@example.test']);
    }

    public function test_unverified_google_email_or_established_local_account_cannot_be_claimed(): void
    {
        config(['services.google.client_id' => 'fixture-google', 'services.google.client_secret' => 'fixture-secret']);
        $unverified = User::factory()->unverified()->create(['email' => 'unverified@example.test', 'password' => 'password']);
        $established = User::factory()->create(['email' => 'established@example.test', 'password' => 'password']);

        $unverifiedSocial = Mockery::mock(\Laravel\Socialite\Two\User::class);
        $unverifiedSocial->shouldReceive('getId')->andReturn('google-unverified');
        $unverifiedSocial->shouldReceive('getEmail')->andReturn('unverified@example.test');
        $unverifiedSocial->shouldReceive('getName')->andReturn('Unverified');
        $unverifiedSocial->shouldReceive('getRaw')->andReturn(['email_verified' => false]);

        $establishedSocial = Mockery::mock(\Laravel\Socialite\Two\User::class);
        $establishedSocial->shouldReceive('getId')->andReturn('google-established');
        $establishedSocial->shouldReceive('getEmail')->andReturn('established@example.test');
        $establishedSocial->shouldReceive('getName')->andReturn('Established');
        $establishedSocial->shouldReceive('getRaw')->andReturn(['email_verified' => true]);

        $provider = Mockery::mock(Provider::class);
        $provider->shouldReceive('user')->twice()->andReturn($unverifiedSocial, $establishedSocial);
        Socialite::shouldReceive('driver')->with('google')->twice()->andReturn($provider);

        $this->get(route('auth.google.callback'))->assertRedirect(route('login'))->assertSessionHas('error');
        $this->assertGuest();
        $this->assertNull($unverified->fresh()->google_id);
        $this->assertNotNull($unverified->fresh()->password);

        $this->get(route('auth.google.callback'))->assertRedirect(route('login'))->assertSessionHas('error');
        $this->assertGuest();
        $this->assertNull($established->fresh()->google_id);
        $this->assertNotNull($established->fresh()->email_verified_at);
    }

    public function test_google_signup_records_current_terms_acceptance(): void
    {
        config(['services.google.client_id' => 'fixture-google', 'services.google.client_secret' => 'fixture-secret']);
        $this->mockGoogleUser('google-new', 'new.google@example.test', true);

        $this->get(route('auth.google.callback'))->assertRedirect(route('converter.index'));

        $user = User::query()->where('google_id', 'google-new')->firstOrFail();
        $this->assertDatabaseHas('legal_acceptances', [
            'user_id' => $user->id,
            'legal_document_id' => LegalDocument::current('terms')->id,
        ]);
        $this->assertTrue(LegalDocument::hasAccepted($user));
    }

    public function test_login_and_register_show_explicit_social_consent_notice(): void
    {
        config(['services.google.client_id' => 'fixture-google', 'services.google.client_secret' => 'fixture-secret']);

        foreach (['login', 'register'] as $route) {
            $this->get(route($route))
                ->assertOk()
                ->assertSee('Bằng cách tiếp tục với Google hoặc Telegram')
                ->assertSee('Điều khoản sử dụng');
        }
    }

    public function test_unlink_last_social_provider_is_blocked_when_verified_account_required(): void
    {
        config(['auth.require_verified_account' => true]);
        AppSetting::current()->update(['telegram_bot_username' => 'ExampleBot', 'telegram_bot_token' => 'test-token']);

        $user = User::factory()->create(['google_id' => 'google-owner']);
        $this->actingAs($user);

        $this->postJson(route('profile.reauth'), ['scope' => 'connections', 'current_password' => 'password'])->assertOk();
        $this->deleteJson(route('profile.unlink', 'google'), ['confirmed' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['connection' => 'Cần giữ ít nhất một phương thức đăng nhập đã xác minh.']);
        $this->assertSame('google-owner', $user->fresh()->google_id);

        $user->forceFill(['telegram_id' => 123456789])->save();
        $this->postJson(route('profile.reauth'), ['scope' => 'connections', 'current_password' => 'password'])->assertOk();
        $this->deleteJson(route('profile.unlink', 'google'), ['confirmed' => true])->assertOk();
        $this->assertNull($user->fresh()->google_id);

        $this->postJson(route('profile.reauth'), ['scope' => 'connections', 'current_password' => 'password'])->assertOk();
        $this->deleteJson(route('profile.unlink', 'telegram'), ['confirmed' => true])->assertUnprocessable();
        $this->assertSame(123456789, $user->fresh()->telegram_id);
    }

    public function test_profile_reauth_password_locks_after_five_failures_and_resets_on_success(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson(route('profile.reauth'), ['scope' => 'connections', 'current_password' => 'wrong'])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['current_password' => 'Mật khẩu hiện tại không chính xác.']);
        }

        $this->postJson(route('profile.reauth'), ['scope' => 'connections', 'current_password' => 'password'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.current_password.0', fn (string $message): bool => str_contains($message, 'quá nhiều lần'));

        $this->travel(16)->minutes();
        $this->postJson(route('profile.reauth'), ['scope' => 'connections', 'current_password' => 'password'])->assertOk();
        $this->postJson(route('profile.reauth'), ['scope' => 'connections', 'current_password' => 'wrong'])->assertUnprocessable();
        $this->postJson(route('profile.reauth'), ['scope' => 'connections', 'current_password' => 'password'])->assertOk();
    }

    public function test_profile_reauth_requirement_honors_setting_and_requires_grant_when_enabled(): void
    {
        AppSetting::current()->update(['profile_reauth_required' => false, 'bank_cooldown_hours' => 0]);
        AppSetting::clearCache();
        $user = User::factory()->create();
        $this->actingAs($user);

        // With the setting disabled, users can use sensitive scopes without a fresh grant.
        $this->getJson(route('privacy.export', 'json'))->assertOk();
        $this->putJson(route('profile.bank.update'), [
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'NGUYEN VAN AN',
            'confirmed' => true,
        ])->assertOk();

        // With the setting enabled (the production default), every sensitive scope requires reauth.
        AppSetting::current()->update(['profile_reauth_required' => true]);
        AppSetting::clearCache();
        $this->get(route('seo.privacy-center'))
            ->assertOk()
            ->assertSee('Xác minh lại danh tính để tải dữ liệu')
            ->assertDontSee(route('privacy.export', 'json'), false);
        $this->getJson(route('privacy.export', 'json'))->assertUnprocessable()->assertJsonValidationErrors('reauth');
        $this->putJson(route('profile.bank.update'), [
            'bank_code' => 'VCB',
            'bank_account_number' => '9988776655',
            'bank_account_name' => 'NGUYEN VAN AN',
            'confirmed' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('reauth');
        $this->postJson(route('profile.telegram.link'))->assertUnprocessable()->assertJsonValidationErrors('reauth');
        $this->patchJson(route('profile.password.update'), [
            'password' => 'Changed123-Longer',
            'password_confirmation' => 'Changed123-Longer',
        ])->assertUnprocessable()->assertJsonValidationErrors('reauth');

        $this->postJson(route('profile.reauth'), ['scope' => 'privacy', 'current_password' => 'password'])->assertOk();
        $this->get(route('privacy.export', 'json'))->assertOk();
        $this->assertSame('0123456789', $user->fresh()->bank_account_number);
    }

    public function test_password_only_user_can_add_bank_through_real_password_reauth(): void
    {
        AppSetting::current()->update(['profile_reauth_required' => true, 'bank_cooldown_hours' => 0]);
        AppSetting::clearCache();
        $user = User::factory()->create([
            'email' => 'password-only@example.test',
            'password' => 'password',
            'google_id' => null,
            'telegram_id' => null,
        ]);
        $this->actingAs($user);

        $this->get(route('profile.edit', ['section' => 'bank']))
            ->assertOk()
            ->assertSee('Xác minh bằng mật khẩu');
        $this->getJson(route('profile.bank'))->assertUnprocessable()->assertJsonValidationErrors('reauth');
        $this->putJson(route('profile.bank.update'), [
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'NGUYEN VAN AN',
            'confirmed' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('reauth');

        $this->postJson(route('profile.reauth'), ['scope' => 'bank', 'current_password' => 'wrong'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('current_password');
        $this->getJson(route('profile.bank'))->assertUnprocessable();
        $this->postJson(route('profile.reauth'), ['scope' => 'bank', 'current_password' => 'password'])->assertOk();
        $this->getJson(route('profile.bank'))->assertOk();
        $this->putJson(route('profile.bank.update'), [
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'NGUYEN VAN AN',
            'confirmed' => true,
        ])->assertOk();
        $this->assertSame('0123456789', $user->fresh()->bank_account_number);
    }

    public function test_bank_change_sends_email_alert_when_smtp_is_available(): void
    {
        $user = User::factory()->create(['email' => 'bank.owner@example.test']);
        $this->actingAs($user)->get(route('profile.edit'))->assertOk();
        app(ProfileSecurity::class)->grant(request(), 'bank');

        $smtp = Mockery::mock(GmailSmtp::class);
        $smtp->shouldReceive('status')->once()->andReturn(['email' => 'noreply@gmail.com', 'accepted_at' => now()->toDateTimeString()]);
        $smtp->shouldReceive('sendTemplate')->once()->withArgs(function (string $recipient, string $subject, array $template): bool {
            return $recipient === 'bank.owner@example.test'
                && str_contains($subject, 'tài khoản nhận tiền')
                && str_contains(implode(' ', $template['lines']), 'Thông tin tài khoản nhận tiền đã thay đổi')
                && ! str_contains(implode(' ', $template['lines']), '0123456789');
        });
        $this->app->instance(GmailSmtp::class, $smtp);

        $this->putJson(route('profile.bank.update'), [
            'bank_code' => 'VCB',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'NGUYEN VAN AN',
            'confirmed' => true,
        ])->assertOk();
    }

    public function test_legal_csv_export_has_utf8_bom_and_preserves_negative_numbers(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->postJson(route('profile.reauth'), ['scope' => 'privacy', 'current_password' => 'password'])->assertOk();

        WalletTransaction::create([
            'user_id' => $user->id,
            'type' => WalletTransaction::TYPE_CLAWBACK_DEDUCT,
            'balance_bucket' => WalletTransaction::BUCKET_AVAILABLE,
            'amount_vnd' => -50000,
            'balance_before' => 50000,
            'balance_after' => 0,
            'note' => 'Fixture',
        ]);
        CashbackOrder::create([
            'unique_item_key' => 'CSV-ORDER-1',
            'user_id' => $user->id,
            'order_id' => 'CSVORDER1',
            'item_id' => 'ITEM1',
            'item_name' => 'Bàn phím cơ tiếng Việt',
            'shopee_status' => 'Completed',
            'payout_status' => CashbackOrder::PAYOUT_UNLOCKED,
            'order_amount_vnd' => 200000,
            'net_commission_vnd' => 10000,
            'cashback_rate_percent' => 70,
            'cashback_amount_vnd' => 7000,
            'ordered_at' => now()->subDay(),
        ]);

        $wallet = $this->get(route('privacy.export', 'wallet'))->assertOk()->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $wallet);
        $this->assertStringContainsString(',-50000,', $wallet);
        $this->assertStringNotContainsString("'-50000", $wallet);

        $orders = $this->get(route('privacy.export', 'orders'))->assertOk()->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $orders);
        $this->assertStringContainsString('Bàn phím cơ tiếng Việt', $orders);
    }

    public function test_bank_form_warns_about_cooldown_before_saving_and_offers_close_link(): void
    {
        AppSetting::current()->update(['bank_cooldown_hours' => 24]);
        $user = User::factory()->create();
        $this->actingAs($user)->get(route('profile.edit'))->assertOk();
        app(ProfileSecurity::class)->grant(request(), 'bank');

        $this->get(route('profile.bank'))
            ->assertOk()
            ->assertSee('tạm thời chưa thể dùng để rút tiền trong')
            ->assertSee('24 giờ')
            ->assertSee('Đóng')
            ->assertSee(route('profile.edit', ['section' => 'bank']), false);

        AppSetting::current()->update(['bank_cooldown_hours' => 0]);
        $this->get(route('profile.bank'))
            ->assertOk()
            ->assertDontSee('tạm thời chưa thể dùng để rút tiền trong');
    }

    public function test_privacy_center_reflects_admin_internal_analytics_setting(): void
    {
        config(['internal-analytics.enabled' => true]);
        $setting = AppSetting::current(fresh: true);
        $setting->applySectionPayload('analytics', ['internal_analytics_enabled' => false]);
        AppSetting::clearCache();

        $this->get(route('seo.privacy-center'))
            ->assertOk()
            ->assertSee('<span>Đã tắt</span>', false)
            ->assertDontSee('<span>Đang bật</span>', false);

        config(['internal-analytics.enabled' => false]);
        $setting = AppSetting::current(fresh: true);
        $setting->applySectionPayload('analytics', ['internal_analytics_enabled' => true]);
        AppSetting::clearCache();

        $this->get(route('seo.privacy-center'))
            ->assertOk()
            ->assertSee('<span>Đang bật</span>', false);
    }

    public function test_privacy_request_response_notifies_requester_and_marks_notice_read_on_visit(): void
    {
        AppSetting::current()->update(['telegram_bot_token' => 'test-token', 'telegram_bot_username' => 'ExampleBot']);
        Queue::fake([SendTelegramMessageJob::class]);

        $owner = User::factory()->create(['telegram_id' => 123456789, 'email' => 'owner@example.test']);
        $admin = User::factory()->create(['is_admin' => true]);
        $record = PrivacyRequest::submit($owner, 'access', 'Please send a copy');

        $smtp = Mockery::mock(GmailSmtp::class);
        $smtp->shouldReceive('status')->once()->andReturn(['email' => 'noreply@gmail.com', 'accepted_at' => now()->toDateTimeString()]);
        $smtp->shouldReceive('sendTemplate')->once()->withArgs(function (string $recipient, string $subject, array $template) use ($record): bool {
            return $recipient === 'owner@example.test'
                && str_contains($subject, 'yêu cầu dữ liệu cá nhân')
                && str_contains((string) ($template['actionUrl'] ?? ''), $record->reference);
        });
        $this->app->instance(GmailSmtp::class, $smtp);

        $record->respond($admin, 'responded', 'We reviewed your request.');

        Queue::assertPushed(SendTelegramMessageJob::class, fn (SendTelegramMessageJob $job): bool => (int) $job->chatId === 123456789
            && str_contains($job->htmlMessage, $record->reference)
            && str_contains($job->htmlMessage, 'Đã phản hồi')
            && str_contains($job->htmlMessage, route('privacy.requests.show', $record->reference, false)));
        $this->assertSame(1, $owner->notifications()->where('type', 'privacy_request_update')->count());
        $notification = $owner->notifications()->where('type', 'privacy_request_update')->sole();
        $this->assertSame($record->reference, $notification->data['reference']);
        $this->assertSame('responded', $notification->data['status']);

        $this->actingAs($owner)->get(route('seo.privacy-center'))
            ->assertOk()
            ->assertSee('Thông báo mới')
            ->assertSee('Yêu cầu dữ liệu cá nhân đã được cập nhật: Đã phản hồi')
            ->assertSee(route('privacy.requests.show', $record->reference), false);
        $this->assertNotNull($notification->fresh()->read_at);
    }

    public function test_array_query_parameters_do_not_break_register_or_reset_pages(): void
    {
        $setting = AppSetting::current(fresh: true);
        $setting->applySectionPayload('referral', ['referral_enabled' => true, 'referral_attribution_mode' => 'first_touch']);
        AppSetting::clearCache();

        $this->get(route('register', ['ref' => ['boom']]))->assertOk()->assertSee('Tạo tài khoản');

        $this->get(route('password.reset', ['token' => 'invalid-token']).'?email[]=boom')
            ->assertOk()
            ->assertSee('Liên kết đặt lại mật khẩu không hợp lệ hoặc đã hết hạn');
    }

    public function test_intended_redirect_keeps_detail_urls_and_strips_partial_shell_flags(): void
    {
        $user = User::factory()->create();
        $cases = [
            [route('orders.show').'?order_id=98765&partial=1&shell=1', route('orders.show').'?order_id=98765'],
            [route('wallet.withdrawal', 42).'?partial=1', route('wallet.withdrawal', 42)],
            [route('wallet.transaction', 7).'?shell=1', route('wallet.transaction', 7)],
            [route('wallet.withdrawal', 42).'/edit?partial=1', route('converter.index')],
        ];

        foreach ($cases as [$intended, $expected]) {
            $this->withSession(['url.intended' => $intended])
                ->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
                ->assertRedirect($expected);
            $this->post(route('logout'));
        }
    }

    public function test_profile_partial_is_only_returned_for_ajax_requests(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->get(route('profile.edit', ['partial' => 1]))
            ->assertOk()
            ->assertSee('data-profile-root', false);
        $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->get(route('profile.edit', ['partial' => 1]))
            ->assertOk()
            ->assertDontSee('data-profile-root', false);
    }

    private function mockGoogleUser(string $id, string $email, bool $verified): void
    {
        $social = Mockery::mock(\Laravel\Socialite\Two\User::class);
        $social->shouldReceive('getId')->andReturn($id);
        $social->shouldReceive('getEmail')->andReturn($email);
        $social->shouldReceive('getName')->andReturn('Google Member');
        $social->shouldReceive('getRaw')->andReturn([
            'email_verified' => $verified,
            'picture' => 'https://lh3.googleusercontent.com/a/fixture-avatar',
        ]);
        $provider = Mockery::mock(Provider::class);
        $provider->shouldReceive('user')->once()->andReturn($social);
        Socialite::shouldReceive('driver')->with('google')->once()->andReturn($provider);
    }
}
