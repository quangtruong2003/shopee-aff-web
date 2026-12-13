<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\LegalDocument;
use App\Models\PrivacyRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

class LegalCenterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        AppSetting::clearCache();
        AppSetting::create(AppSetting::defaults());
    }

    public function test_public_documents_and_privacy_center_are_accessible(): void
    {
        $this->get(route('seo.privacy'))->assertOk()->assertSee('Nguyễn Quang Trường')->assertSee('Nghị định 356/2025/NĐ-CP');
        $this->get(route('seo.terms'))->assertOk()->assertSee('Điều khoản sử dụng');
        $this->get(route('seo.privacy-center'))->assertOk()->assertSee('Trung tâm quyền riêng tư')->assertSee('data-analytics-preferences', false);
        $this->get(route('privacy.export', 'json'))->assertRedirect(route('login'));
    }

    public function test_acceptance_is_explicit_idempotent_and_bound_to_current_version(): void
    {
        $user = User::factory()->create(['legal_registration_pending' => true]);
        $terms = LegalDocument::current('terms');
        $this->actingAs($user)->postJson(route('legal.accept'), ['document_id' => $terms->id])->assertUnprocessable();
        $this->assertDatabaseCount('legal_acceptances', 0);
        $this->post(route('legal.accept'), ['document_id' => $terms->id, 'accept_terms' => '1'])->assertRedirect(route('seo.privacy-center'));
        $this->post(route('legal.accept'), ['document_id' => $terms->id, 'accept_terms' => '1'])->assertRedirect();
        $this->assertDatabaseCount('legal_acceptances', 1);
        $this->assertFalse($user->fresh()->legal_registration_pending);
        $this->assertTrue(LegalDocument::hasAccepted($user));
        $this->travel(1)->minutes();
        $new = LegalDocument::create(['kind' => 'terms', 'version' => '1.1', 'title' => 'New terms', 'sections' => $terms->sections, 'published_at' => now(), 'effective_at' => now()]);
        $this->assertFalse(LegalDocument::hasAccepted($user));
        $this->postJson(route('legal.accept'), ['document_id' => $terms->id, 'accept_terms' => true])->assertConflict();
        $this->post(route('legal.accept'), ['document_id' => $new->id, 'accept_terms' => '1'])->assertRedirect();
        $this->assertDatabaseCount('legal_acceptances', 2);
        $this->get(route('legal.version', ['kind' => 'terms', 'version' => '1.0']))->assertOk();
    }

    public function test_published_document_cannot_be_edited(): void
    {
        $this->expectException(LogicException::class);
        LegalDocument::current('terms')->update(['title' => 'Altered']);
    }

    public function test_request_is_encrypted_owner_scoped_and_does_not_delete_balance(): void
    {
        $owner = User::factory()->create(['available_balance' => 50000]);
        $other = User::factory()->create();
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($owner)->post(route('privacy.requests.store'), ['kind' => 'erase', 'privacy_message' => 'Please review my data'])->assertRedirect();
        $record = PrivacyRequest::firstOrFail();
        $this->assertSame('Please review my data', $record->message);
        $this->assertNotSame($record->message, DB::table('privacy_requests')->value('message'));
        $this->assertSame(50000, $owner->fresh()->available_balance);
        $this->assertNotNull($record->completion_due_at);
        $this->get(route('privacy.requests.show', $record->reference))->assertOk()->assertSee('Please review my data')->assertHeader('Referrer-Policy', 'no-referrer');
        $this->postJson(route('privacy.requests.store'), ['kind' => 'erase', 'privacy_message' => 'Duplicate'])->assertUnprocessable();
        $this->actingAs($other)->get(route('privacy.requests.show', $record->reference))->assertNotFound();
        $record->respond($admin, 'responded', 'Identity review required');
        $record->respond($admin, 'closed', 'Review completed');
        $this->assertSame(3, $record->events()->count());
        $this->assertNotNull($record->fresh()->closed_at);
        $this->assertSame(50000, $owner->fresh()->available_balance);
        $this->actingAs($owner)->get(route('privacy.requests.show', $record->reference))->assertOk()->assertSee('Identity review required');
    }

    public function test_data_export_requires_fresh_verification_and_omits_secrets(): void
    {
        AppSetting::current()->update(['profile_reauth_required' => true]);
        $owner = User::factory()->create(['name' => 'Export Owner']);
        $other = User::factory()->create(['name' => 'Other Account']);
        PrivacyRequest::submit($other, 'access', 'Other secret content');
        $this->actingAs($owner)->getJson(route('privacy.export', 'json'))->assertUnprocessable();
        $this->post(route('profile.reauth'), ['scope' => 'privacy', 'current_password' => 'password'])->assertRedirect();
        $response = $this->get(route('privacy.export', 'json'))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $data = json_decode($response->streamedContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Export Owner', $data['account']['name']);
        $this->assertArrayNotHasKey('password', $data['account']);
        $this->assertArrayNotHasKey('remember_token', $data['account']);
        $this->assertEmpty($data['requests']);
        $this->get(route('privacy.export', 'orders'))->assertOk();
        $this->travel(6)->minutes();
        $this->getJson(route('privacy.export', 'json'))->assertUnprocessable();
    }

    public function test_admin_pages_are_accessible_only_to_admins(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAsVerifiedAdmin($admin)->get('/admin/legal-documents')->assertOk();
        $this->get('/admin/privacy-requests')->assertOk();
        $this->actingAs(User::factory()->create(), 'admin')->get('/admin/privacy-requests')->assertForbidden();
    }
}
