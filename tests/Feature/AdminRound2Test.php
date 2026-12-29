<?php

namespace Tests\Feature;

use App\Console\Commands\CreateAdminCommand;
use App\Filament\Pages\ManageSettings;
use App\Filament\Resources\AffiliateAccounts\Pages\EditAffiliateAccount;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Withdrawals\Pages\ListWithdrawals;
use App\Models\AffiliateAccount;
use App\Models\AppSetting;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\ShopeeAffiliateService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Support\WebAuthn;
use Livewire\Livewire;
use Mockery;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Tests\TestCase;

class AdminRound2Test extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'name' => 'Round2 Admin',
            'email' => 'round2-admin@example.test',
            'is_admin' => true,
        ]);
    }

    public function test_affiliate_sub_ids_are_capped_at_50_and_existing_values_are_truncated(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        $account = AffiliateAccount::query()->create([
            'name' => 'Sub Limit Account',
            'affiliate_id' => '17344445555',
            'default_sub1' => 'u1',
            'default_sub2' => 'cb',
            'default_sub3' => 'web',
            'is_active' => true,
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(EditAffiliateAccount::class, ['record' => $account->getKey()])
            ->fillForm([
                'default_sub2' => str_repeat('b', 60),
                'confirmation_password' => 'password',
            ])
            ->call('save')
            ->assertHasFormErrors(['default_sub2']);

        $this->assertSame('cb', $account->fresh()->default_sub2);

        $truncated = AffiliateAccount::query()->create([
            'name' => 'Long Subs',
            'affiliate_id' => '17344446666',
            'default_sub1' => str_repeat('a', 60),
            'default_sub2' => str_repeat('b', 60),
            'default_sub3' => str_repeat('c', 60),
            'is_active' => true,
        ]);
        $this->assertSame(50, strlen((string) $truncated->fresh()->default_sub1));
        $this->assertSame(50, strlen((string) $truncated->fresh()->default_sub2));
        $this->assertSame(50, strlen((string) $truncated->fresh()->default_sub3));

        $response = $this->postJson(route('converter.convert'), [
            'input' => 'https://shopee.vn/product/1608621545/43363310862',
        ]);
        $response->assertOk()->assertJsonPath('ok', true);
        $query = [];
        parse_str((string) parse_url((string) $response->json('affiliate_link'), PHP_URL_QUERY), $query);
        $subId = (string) ($query['sub_id'] ?? '');
        $this->assertStringContainsString(str_repeat('b', 50), $subId);
        $this->assertStringNotContainsString(str_repeat('b', 51), $subId);
        $this->assertLessThanOrEqual(255, strlen($subId));

        DB::table('affiliate_accounts')->where('id', $account->id)->update([
            'default_sub1' => str_repeat('z', 64),
            'default_sub2' => str_repeat('y', 64),
            'default_sub3' => str_repeat('x', 64),
        ]);
        $migration = require database_path('migrations/2026_12_28_130500_truncate_affiliate_account_sub_ids.php');
        $migration->up();

        $migrated = $account->fresh();
        $this->assertSame(str_repeat('z', 50), $migrated->default_sub1);
        $this->assertSame(str_repeat('y', 50), $migrated->default_sub2);
        $this->assertSame(str_repeat('x', 50), $migrated->default_sub3);

        $service = app(ShopeeAffiliateService::class);
        $this->assertSame(
            str_repeat('z', 50).'-'.str_repeat('y', 50).'-'.str_repeat('x', 50),
            $service->formatSubId([$migrated->default_sub1, $migrated->default_sub2, $migrated->default_sub3]),
        );
    }

    public function test_deactivating_last_active_affiliate_is_blocked_even_with_fallback(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        AppSetting::current(fresh: true)->applySectionPayload('shopee', [
            'shopee_fallback_affiliate_id' => '17399998888',
        ]);
        $account = AffiliateAccount::query()->create([
            'name' => 'Sole Active',
            'affiliate_id' => '17355556666',
            'is_active' => true,
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(EditAffiliateAccount::class, ['record' => $account->getKey()])
            ->fillForm(['is_active' => false, 'confirmation_password' => 'password'])
            ->call('save')
            ->assertHasFormErrors(['is_active']);

        $this->assertTrue($account->fresh()->is_active);

        $other = AffiliateAccount::query()->create([
            'name' => 'Second Active',
            'affiliate_id' => '17355557777',
            'is_active' => false,
        ]);
        DB::table('affiliate_accounts')
            ->whereIn('id', [$account->id, $other->id])
            ->update(['is_active' => true]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(EditAffiliateAccount::class, ['record' => $account->getKey()])
            ->fillForm(['is_active' => false, 'confirmation_password' => 'password'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse($account->fresh()->is_active);
        $this->assertTrue($other->fresh()->is_active);
    }

    public function test_withdrawal_search_tokens_are_synced_and_used_for_account_and_name(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        $member = User::factory()->create();

        $target = Withdrawal::query()->create([
            'user_id' => $member->id,
            'amount_vnd' => 50000,
            'fee_vnd' => 0,
            'net_amount_vnd' => 50000,
            'bank_code' => 'VCB',
            'bank_account_number' => '9988776655',
            'bank_account_name' => 'Nguyễn Văn Đạt',
            'transfer_code' => 'RTOKEN0001',
            'status' => Withdrawal::STATUS_PENDING,
        ]);
        $other = Withdrawal::query()->create([
            'user_id' => $member->id,
            'amount_vnd' => 50000,
            'fee_vnd' => 0,
            'net_amount_vnd' => 50000,
            'bank_code' => 'VCB',
            'bank_account_number' => '1112223334',
            'bank_account_name' => 'Trần Khác',
            'transfer_code' => 'RTOKEN0002',
            'status' => Withdrawal::STATUS_PENDING,
        ]);

        $this->assertDatabaseHas('withdrawal_search_tokens', ['withdrawal_id' => $target->id]);
        $this->assertDatabaseHas('withdrawal_search_tokens', ['withdrawal_id' => $other->id]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListWithdrawals::class)
            ->searchTable('9988776655')
            ->assertCanSeeTableRecords([$target])
            ->assertCanNotSeeTableRecords([$other])
            ->searchTable('văn đạt')
            ->assertCanSeeTableRecords([$target])
            ->assertCanNotSeeTableRecords([$other])
            ->searchTable('tran khac')
            ->assertCanSeeTableRecords([$other])
            ->assertCanNotSeeTableRecords([$target]);

        $target->update(['bank_account_number' => '5555666677']);
        $this->assertDatabaseMissing('withdrawal_search_tokens', [
            'withdrawal_id' => $target->id,
            'token' => Withdrawal::queryTokenHashes(Withdrawal::SEARCH_SCOPE_ACCOUNT, '9988776655')[0],
        ]);

        Livewire::actingAs($this->admin, 'admin')
            ->test(ListWithdrawals::class)
            ->searchTable('5555666677')
            ->assertCanSeeTableRecords([$target])
            ->searchTable('9988776655')
            ->assertCanNotSeeTableRecords([$target]);
    }

    public function test_withdrawal_search_token_migration_backfills_existing_rows(): void
    {
        $member = User::factory()->create();
        $now = now()->format('Y-m-d H:i:s');

        DB::table('withdrawals')->insert([
            'user_id' => $member->id,
            'amount_vnd' => 50000,
            'fee_vnd' => 0,
            'net_amount_vnd' => 50000,
            'bank_code' => 'TCB',
            'bank_account_number' => Crypt::encryptString('9988776611'),
            'bank_account_name' => Crypt::encryptString('NGUYEN BACKFILL'),
            'transfer_code' => 'RTBACKFILL01',
            'status' => Withdrawal::STATUS_PENDING,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        Schema::dropIfExists('withdrawal_search_tokens');
        $migration = require database_path('migrations/2026_12_28_130400_create_withdrawal_search_tokens_table.php');
        $migration->up();

        $withdrawal = Withdrawal::query()->where('transfer_code', 'RTBACKFILL01')->firstOrFail();
        $tokens = Withdrawal::queryTokenHashes(Withdrawal::SEARCH_SCOPE_ACCOUNT, '9988776611');
        $this->assertDatabaseHas('withdrawal_search_tokens', [
            'withdrawal_id' => $withdrawal->id,
            'scope' => Withdrawal::SEARCH_SCOPE_ACCOUNT,
            'token' => $tokens[0],
        ]);

        $this->actingAsVerifiedAdmin($this->admin);
        Livewire::actingAs($this->admin, 'admin')
            ->test(ListWithdrawals::class)
            ->searchTable('9988776611')
            ->assertCanSeeTableRecords([$withdrawal]);
    }

    public function test_admin_create_command_requires_secure_password_and_does_not_use_fixed_default(): void
    {
        $this->assertSame(0, Artisan::call('admin:create', ['email' => 'owner@example.test']));
        $this->assertSame(0, Artisan::call('admin:create', ['email' => 'owner2@example.test']));
        $output = trim(Artisan::output());
        $this->assertMatchesRegularExpression('/Mật khẩu tạm thời[^\n]*: (\S+)/u', $output);
        preg_match('/Mật khẩu tạm thời[^\n]*: (\S+)/u', $output, $matches);

        $created = User::query()->where('email', 'owner2@example.test')->firstOrFail();
        $this->assertTrue($created->is_admin);
        $this->assertNotNull($created->email_verified_at);
        $this->assertTrue(Hash::check($matches[1], (string) $created->password));
        $this->assertNotSame('password', $matches[1]);

        $first = User::query()->where('email', 'owner@example.test')->firstOrFail();
        $this->assertTrue($first->is_admin);

        $this->artisan('admin:create', [
            'email' => 'supplied@example.test',
            '--password' => 'Str0ng-Supplied-Pass!',
        ])->assertSuccessful();
        $supplied = User::query()->where('email', 'supplied@example.test')->firstOrFail();
        $this->assertTrue(Hash::check('Str0ng-Supplied-Pass!', (string) $supplied->password));

        $this->artisan('admin:create', [
            'email' => 'weak@example.test',
            '--password' => 'short',
        ])->assertFailed();
        $this->assertDatabaseMissing('users', ['email' => 'weak@example.test']);

        $this->artisan('admin:create', [
            'email' => 'supplied@example.test',
            '--password' => 'An0ther-Strong-Pass!',
        ])->assertFailed();
        $this->assertTrue(Hash::check('Str0ng-Supplied-Pass!', (string) $supplied->fresh()->password));
    }

    public function test_admin_create_prints_temporary_password_symbols_literally(): void
    {
        Artisan::registerCommand(new class extends CreateAdminCommand
        {
            protected function generateTemporaryPassword(): string
            {
                return 'Sample7\<value\>!<info>';
            }
        });

        $this->assertSame(0, Artisan::call('admin:create', ['email' => 'symbols@example.test']));

        $this->assertStringContainsString('Sample7\<value\>!<info>', Artisan::output());
    }

    public function test_manage_settings_key_probe_falls_back_to_saved_effective_key(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        AppSetting::current(fresh: true)->update([
            'shopee_data_api_url' => 'https://data.example.test/product-data.php',
            'shopee_data_api_key' => 'SAVED_FALLBACK_KEY',
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'data.example.test/*' => Http::response([
                'status' => 'success',
                'productInfo' => ['itemId' => 1589295236, 'productName' => 'Probe product'],
            ]),
        ]);

        $page = Livewire::actingAs($this->admin, 'admin')
            ->test(ManageSettings::class, ['section' => 'shopee']);
        $this->assertSame('', trim((string) ($page->get('data.shopee_data_api_key') ?? '')));

        $page->callAction(TestAction::make('testDataKey')->schemaComponent('shopee_data_api_key'))
            ->assertSee('Kết nối thành công');

        Http::assertSent(fn ($request): bool => $request->header('X-API-Key') === ['SAVED_FALLBACK_KEY']);
        Http::assertSentCount(1);
    }

    public function test_last_admin_guard_locks_all_admin_rows_instead_of_exists_subquery(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        $second = User::factory()->create(['is_admin' => true]);

        $editPage = new class extends EditUser
        {
            public function invokeHandleRecordUpdate(Model $record, array $data): Model
            {
                return $this->handleRecordUpdate($record, $data);
            }
        };

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $editPage->invokeHandleRecordUpdate($this->admin->fresh(), [
                'is_admin' => false,
                'confirmation_password' => 'password',
            ]);
        } finally {
            $queries = collect(DB::getQueryLog())->pluck('query');
            DB::disableQueryLog();
        }

        $this->assertFalse($this->admin->fresh()->is_admin);
        $this->assertTrue($second->fresh()->is_admin);

        $guardQuery = $queries->first(static function (string $sql): bool {
            $normalized = str_replace(['"', '`'], '', strtolower($sql));

            return str_contains($normalized, 'from users')
                && str_contains($normalized, 'is_admin = ?')
                && str_contains($normalized, 'order by id')
                && ! str_contains($normalized, 'exists');
        });
        $this->assertNotNull($guardQuery, 'Expected a full ordered admin-row select with lockForUpdate.');

        $second->forceFill(['is_admin' => false])->save();
        $lastAdmin = User::factory()->create(['is_admin' => true]);

        try {
            $editPage->invokeHandleRecordUpdate($lastAdmin->fresh(), [
                'is_admin' => false,
                'confirmation_password' => 'password',
            ]);
            $this->fail('Expected last-admin demotion to be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('data.is_admin', $exception->errors());
        }
        $this->assertTrue($lastAdmin->fresh()->is_admin);
    }

    public function test_gmail_smtp_endpoint_rejects_non_scalar_confirmation_password(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        $this->post('/admin/gmail-smtp/save', [
            'email' => 'owner@example.test',
            'password' => str_repeat('a', 16),
            'confirmation_password' => ['not', 'scalar'],
        ])->assertRedirect('/admin/gmail-smtp')
            ->assertSessionHas('smtp_error');

        $this->post('/admin/gmail-smtp/save', [
            'email' => 'owner@example.test',
            'password' => str_repeat('a', 16),
            'confirmation_password' => str_repeat('x', 4097),
        ])->assertRedirect('/admin/gmail-smtp')
            ->assertSessionHas('smtp_error');

        $this->assertDatabaseCount('gmail_smtp_settings', 0);
    }

    public function test_passkey_login_endpoint_verifies_admin_and_rejects_ineligible_accounts(): void
    {
        $rawId = 'fixture-discovery-passkey';
        $admin = User::factory()->create(['is_admin' => true]);
        $adminKey = $admin->passkeys()->create([
            'name' => 'Discovery Key',
            'credential_id' => Base64UrlSafe::encodeUnpadded($rawId),
            'credential' => [],
        ]);

        $verify = Mockery::mock(VerifyPasskey::class);
        $verify->shouldReceive('__invoke')->once()->andReturn($adminKey);
        $this->app->instance(VerifyPasskey::class, $verify);

        $response = $this->withSession($this->passkeyLoginSession())
            ->postJson(route('filament.admin.passkeys.login'), [
                'credential' => $this->credentialPayload($rawId),
            ]);
        $response->assertOk()->assertJsonStructure(['redirect']);
        $this->assertAuthenticatedAs($admin, 'admin');

        foreach ([
            ['disabled', User::factory()->create(['is_admin' => true, 'admin_passkey_disabled_at' => now()])],
            ['customer', User::factory()->create(['is_admin' => false])],
        ] as $case => [$label, $user]) {
            $key = $user->passkeys()->create([
                'name' => "Rejected {$label}",
                'credential_id' => Base64UrlSafe::encodeUnpadded('fixture-'.$label),
                'credential' => [],
            ]);
            $mock = Mockery::mock(VerifyPasskey::class);
            $mock->shouldReceive('__invoke')->once()->andReturn($key);
            $this->app->instance(VerifyPasskey::class, $mock);

            $this->withSession($this->passkeyLoginSession())
                ->postJson(route('filament.admin.passkeys.login'), [
                    'credential' => $this->credentialPayload('fixture-'.$label),
                ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('credential');
        }

        $revokedMock = Mockery::mock(VerifyPasskey::class);
        $revokedMock->shouldReceive('__invoke')->once()->andThrow(InvalidPasskeyException::make('Revoked passkey'));
        $this->app->instance(VerifyPasskey::class, $revokedMock);

        $this->withSession($this->passkeyLoginSession())
            ->postJson(route('filament.admin.passkeys.login'), [
                'credential' => $this->credentialPayload('fixture-revoked'),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('credential');
    }

    public function test_passkey_registration_and_revocation_write_admin_audit_logs(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);
        $this->postJson(route('filament.admin.passkeys.registration-options'), [
            'confirmation_password' => 'password',
        ])->assertOk();

        $store = Mockery::mock(StorePasskey::class);
        $store->shouldReceive('__invoke')->once()->andReturnUsing(
            fn (User $user, string $name): Passkey => $user->passkeys()->create([
                'name' => $name,
                'credential_id' => Base64UrlSafe::encodeUnpadded('fixture-registered'),
                'credential' => [],
            ])
        );
        $this->app->instance(StorePasskey::class, $store);

        $this->postJson(route('filament.admin.passkeys.register'), [
            'name' => 'Round2 Key',
            'credential' => $this->credentialPayload('fixture-registered'),
        ])->assertCreated();

        $this->assertDatabaseHas('admin_audit_logs', [
            'action' => 'passkey.registered',
            'admin_id' => $this->admin->id,
            'subject_id' => $this->admin->id,
        ]);

        $revokeKey = $this->admin->passkeys()->create([
            'name' => 'Revoke Me',
            'credential_id' => Base64UrlSafe::encodeUnpadded('fixture-revoke'),
            'credential' => [],
        ]);
        $this->admin->passkeys()->create([
            'name' => 'Backup Key',
            'credential_id' => Base64UrlSafe::encodeUnpadded('fixture-backup'),
            'credential' => [],
        ]);

        $this->deleteJson(route('filament.admin.passkeys.revoke', $revokeKey->id), [
            'confirmation_password' => 'password',
        ])->assertOk();

        $this->assertDatabaseHas('admin_audit_logs', [
            'action' => 'passkey.revoked',
            'admin_id' => $this->admin->id,
            'subject_id' => $this->admin->id,
        ]);
    }

    public function test_passkey_policy_and_cloudflare_changes_write_admin_audit_logs(): void
    {
        $this->freezeTime();
        $admin = $this->admin;
        $key = $admin->passkeys()->create([
            'name' => 'Policy Key',
            'credential_id' => Base64UrlSafe::encodeUnpadded('fixture-policy'),
            'credential' => [],
        ]);
        $admin->passkeys()->create([
            'name' => 'Policy Backup',
            'credential_id' => Base64UrlSafe::encodeUnpadded('fixture-policy-backup'),
            'credential' => [],
        ]);

        $file = tempnam(sys_get_temp_dir(), 'round2-access-');
        $account = str_repeat('1', 32);
        $app = '11111111-1111-1111-1111-111111111111';
        $policy = '22222222-2222-2222-2222-222222222222';
        file_put_contents($file, json_encode([
            'account_id' => $account,
            'app_id' => $app,
            'owner_email' => $admin->email,
            'token' => str_repeat('x', 32),
        ], JSON_THROW_ON_ERROR));
        config(['services.cloudflare_admin_access.credentials_file' => $file]);
        $url = 'https://api.cloudflare.com/client/v4/accounts/'.$account.'/access/apps/'.$app;
        $allow = ['name' => 'Owner allow', 'decision' => 'allow', 'precedence' => 1];
        $bypass = ['id' => $policy, 'name' => 'Shopee Cashback - temporary admin Access bypass', 'decision' => 'bypass', 'precedence' => 2, 'include' => [['everyone' => []]], 'exclude' => [], 'require' => []];
        $policies = [$allow];
        Http::preventStrayRequests();
        Http::fake([
            $url => Http::response(['success' => true, 'result' => ['type' => 'self_hosted', 'domain' => parse_url(config('app.url'), PHP_URL_HOST).'/admin']]),
            $url.'/policies*' => function ($request) use (&$policies, $allow, $bypass) {
                if ($request->method() === 'POST') {
                    $policies = [$allow, $bypass];
                } elseif ($request->method() === 'DELETE') {
                    $policies = [$allow];
                }

                return Http::response(['success' => true, 'result' => $policies]);
            },
        ]);

        try {
            $this->actingAsVerifiedAdmin($admin)
                ->withSession(['admin.authentication.passkey' => $key->id]);

            $this->patchJson(route('filament.admin.passkeys.cloudflare-access'), [
                'enabled' => false,
                'confirmation_password' => 'password',
            ])->assertOk();
            $this->assertDatabaseHas('admin_audit_logs', [
                'action' => 'cloudflare_access.changed',
                'admin_id' => $admin->id,
            ]);

            $this->withSession(['admin.authentication.passkey' => $key->id])
                ->patchJson(route('filament.admin.passkeys.status'), [
                    'enabled' => false,
                    'confirmation_password' => 'password',
                ])->assertOk();
            $this->assertDatabaseHas('admin_audit_logs', [
                'action' => 'passkey.policy_changed',
                'admin_id' => $admin->id,
            ]);
        } finally {
            unlink($file);
        }
    }

    /**
     * @return array<string, string|int>
     */
    private function passkeyLoginSession(): array
    {
        $options = app(GenerateVerificationOptions::class)(null);

        return [
            'admin.passkey_login_expires' => now()->addMinute()->timestamp,
            'passkey.verification_options' => WebAuthn::toJson($options),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function credentialPayload(string $rawId): array
    {
        $encodedId = Base64UrlSafe::encodeUnpadded($rawId);
        $clientData = Base64UrlSafe::encodeUnpadded(json_encode([
            'type' => 'webauthn.get',
            'challenge' => Base64UrlSafe::encodeUnpadded('fixture-challenge'),
            'origin' => 'https://localhost',
        ], JSON_THROW_ON_ERROR));

        return [
            'id' => $encodedId,
            'rawId' => $encodedId,
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => $clientData,
                'authenticatorData' => Base64UrlSafe::encodeUnpadded(str_repeat("\0", 37)),
                'signature' => Base64UrlSafe::encodeUnpadded('signature'),
            ],
        ];
    }
}
