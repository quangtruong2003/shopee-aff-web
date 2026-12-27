<?php

namespace Tests\Feature;

use App\Filament\Pages\ShopeeBrowserWorker;
use App\Filament\Resources\ConvertedLinks\Pages\ListConvertedLinks;
use App\Models\AffiliateAccount;
use App\Models\ConvertedLink;
use App\Models\User;
use App\Services\ManualShortlinkService;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ManualShortlinkWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private const PRODUCT = 'https://shopee.vn/product/1608621545/43363310862';

    private const WRONG_PRODUCT = 'https://shopee.vn/product/1608621545/99999999999';

    private const ACCOUNT = '17300001111';

    private const OTHER_ACCOUNT = '99999999999';

    private const SHORT = 'https://s.shopee.vn/ManOk123';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_admin_can_prepare_verify_and_save_new_short_link_with_empty_interior_sub_id_slot(): void
    {
        AffiliateAccount::create([
            'name' => 'Main VN',
            'affiliate_id' => self::ACCOUNT,
            'default_sub1' => 'def1',
            'default_sub2' => 'def2',
            'default_sub3' => 'def3',
            'is_active' => true,
        ]);
        $admin = User::factory()->create(['is_admin' => true]);

        Http::fake([
            self::SHORT => Http::response('', 302, [
                'Location' => $this->redirectUrl(self::PRODUCT, ['u42', '', 'messenger', 'camp7', 'note5']),
            ]),
        ]);

        $this->actingAsVerifiedAdmin($admin)
            ->get('/admin/shopee-browser-worker')
            ->assertOk()
            ->assertSee('Chế độ link rút gọn VPS 24/7 (không cần Browser Worker)')
            ->assertSee('Tạo & xác minh link ngắn s.shopee.vn (Chrome chính chủ)');

        $page = Livewire::actingAs($admin, 'admin')
            ->test(ShopeeBrowserWorker::class)
            ->assertSet('manualSub1', 'def1')
            ->assertSet('manualSub2', 'def2')
            ->assertSet('manualSub3', 'def3')
            ->assertSet('manualSub4', '')
            ->assertSet('manualSub5', '')
            ->set('manualProductInput', 'https://shopee.vn/Ao-Thun-Nam-i.1608621545.43363310862?sp_atk=abc')
            ->set('manualSub1', 'u42')
            ->set('manualSub2', '')
            ->set('manualSub3', 'messenger')
            ->set('manualSub4', 'camp7')
            ->set('manualSub5', 'note5')
            ->call('prepareManualShortlink')
            ->assertNotified()
            ->assertSet('manualError', null)
            ->assertSet('preparedPayload.clean_landing_url', self::PRODUCT)
            ->assertSet('preparedPayload.affiliate_id', self::ACCOUNT)
            ->assertSet('preparedPayload.sub_ids', ['u42', '', 'messenger', 'camp7', 'note5'])
            ->assertSet('preparedPayload.sub_id', 'u42--messenger-camp7-note5')
            ->assertSet('preparedPayload.custom_link_url', ManualShortlinkService::CUSTOM_LINK_URL)
            ->assertSee(self::PRODUCT)
            ->assertSee(self::ACCOUNT)
            ->assertSee('(để trống)')
            ->assertSee(ManualShortlinkService::CUSTOM_LINK_URL);

        $page->set('pastedShortLink', self::SHORT)
            ->call('verifyAndSaveManualShortlink')
            ->assertNotified()
            ->assertSet('manualError', null)
            ->assertSet('preparedPayload', null)
            ->assertSet('manualProductInput', '')
            ->assertSet('manualSub1', 'def1')
            ->assertSet('manualSub2', 'def2')
            ->assertSet('manualSub3', 'def3')
            ->assertSet('manualSub4', '')
            ->assertSet('manualSub5', '')
            ->assertSet('verifiedResult.short_link', self::SHORT);

        Http::assertSent(fn ($request): bool => $request->url() === self::SHORT);

        $link = ConvertedLink::query()->sole();
        $this->assertSame(self::SHORT, $link->affiliate_link);
        $this->assertSame(self::ACCOUNT, $link->affiliate_id);
        $this->assertSame(self::PRODUCT, $link->clean_landing_url);
        $this->assertSame('Ao Thun Nam', $link->product_name);
        $this->assertSame('u42--messenger-camp7-note5', $link->sub_id);
        $this->assertSame($admin->id, $link->user_id);
        $this->assertSame(ConvertedLink::SOURCE_WEB, $link->source);
        $this->assertNotNull($link->short_code);
        $this->assertTrue($link->hasExternalShortLink());
        $this->assertSame(self::SHORT, $link->shareUrl());

        $internalShortUrl = route('shortlink.redirect', ['code' => $link->short_code]);
        $page->assertSet('verifiedResult.internal_short_url', $internalShortUrl);

        $this->get($internalShortUrl)
            ->assertRedirect(self::SHORT);
    }

    public function test_admin_can_upgrade_existing_converted_link_from_shopee_browser_worker_preserving_tracking_and_short_code(): void
    {
        $account = AffiliateAccount::create([
            'name' => 'Main VN',
            'affiliate_id' => self::ACCOUNT,
            'is_active' => true,
        ]);
        $admin = User::factory()->create(['is_admin' => true]);
        $member = User::factory()->create(['is_admin' => false]);

        $record = ConvertedLink::create([
            'user_id' => $member->id,
            'affiliate_account_id' => $account->id,
            'affiliate_id' => self::ACCOUNT,
            'country' => 'vn',
            'shop_id' => '1608621545',
            'item_id' => '43363310862',
            'product_name' => 'Tai nghe Bluetooth',
            'raw_input' => self::PRODUCT,
            'clean_landing_url' => self::PRODUCT,
            'affiliate_link' => 'https://s.shopee.vn/an_redir?origin_link='.urlencode(self::PRODUCT).'&affiliate_id='.self::ACCOUNT.'&sub_id=u99--web-l55-vip',
            'short_code' => 'keepcode12',
            'sub_id' => 'u99--web-l55-vip',
            'source' => ConvertedLink::SOURCE_WEB,
            'cashback_rate_snapshot' => 70,
            'was_short_link' => false,
        ]);
        $originalAttributionCode = $record->attribution_code;

        $upgradedShort = 'https://s.shopee.vn/UpgradeOk1';
        Http::fake([
            $upgradedShort => Http::response('', 302, [
                'Location' => $this->redirectUrl(self::PRODUCT, ['u99', '', 'web', 'l55', 'vip']),
            ]),
        ]);

        $page = Livewire::actingAs($admin, 'admin')
            ->test(ShopeeBrowserWorker::class)
            ->assertSee('Tai nghe Bluetooth')
            ->call('selectRecordForManualUpgrade', $record->id)
            ->assertNotified()
            ->assertSet('selectedConvertedLinkId', $record->id)
            ->assertSet('preparedPayload.mode', 'upgrade')
            ->assertSet('preparedPayload.affiliate_id', self::ACCOUNT)
            ->assertSet('preparedPayload.sub_ids', ['u99', '', 'web', 'l55', 'vip'])
            ->set('manualSub1', 'tampered')
            ->call('prepareManualShortlink')
            ->assertSet('manualSub1', 'u99')
            ->assertSet('preparedPayload.sub_ids', ['u99', '', 'web', 'l55', 'vip'])
            ->set('pastedShortLink', $upgradedShort)
            ->call('verifyAndSaveManualShortlink')
            ->assertNotified()
            ->assertSet('manualError', null)
            ->assertSet('selectedConvertedLinkId', null)
            ->assertSet('verifiedResult.short_link', $upgradedShort)
            ->assertSet('verifiedResult.internal_short_url', route('shortlink.redirect', ['code' => 'keepcode12']));

        $record->refresh();
        $this->assertSame($upgradedShort, $record->affiliate_link);
        $this->assertSame('keepcode12', $record->short_code);
        $this->assertSame(self::ACCOUNT, $record->affiliate_id);
        $this->assertSame('u99--web-l55-vip', $record->sub_id);
        $this->assertSame($originalAttributionCode, $record->attribution_code);
        $this->assertTrue($record->hasExternalShortLink());
        $this->assertSame($upgradedShort, $record->shareUrl());

        $this->assertSame(0, $page->instance()->pendingUpgradeLinks->where('id', $record->id)->count());

        $this->get('/go/keepcode12')
            ->assertRedirect($upgradedShort);
    }

    public function test_admin_can_upgrade_existing_converted_link_via_converted_links_table_modal_action(): void
    {
        $account = AffiliateAccount::create([
            'name' => 'Main VN',
            'affiliate_id' => self::ACCOUNT,
            'is_active' => true,
        ]);
        $admin = User::factory()->create(['is_admin' => true]);
        $member = User::factory()->create(['is_admin' => false]);

        $pendingVn = ConvertedLink::create([
            'user_id' => $member->id,
            'affiliate_account_id' => $account->id,
            'affiliate_id' => self::ACCOUNT,
            'country' => 'vn',
            'shop_id' => '1608621545',
            'item_id' => '43363310862',
            'product_name' => 'Bàn phím cơ',
            'raw_input' => self::PRODUCT,
            'clean_landing_url' => self::PRODUCT,
            'affiliate_link' => 'https://s.shopee.vn/an_redir?origin_link='.urlencode(self::PRODUCT).'&affiliate_id='.self::ACCOUNT.'&sub_id=u77--tg-abc12',
            'short_code' => 'modalcode1',
            'sub_id' => 'u77--tg-abc12',
            'source' => ConvertedLink::SOURCE_TELEGRAM,
            'cashback_rate_snapshot' => 70,
            'was_short_link' => false,
        ]);
        $originalAttributionCode = $pendingVn->attribution_code;

        $alreadyOfficial = ConvertedLink::create([
            'user_id' => $member->id,
            'affiliate_account_id' => $account->id,
            'affiliate_id' => self::ACCOUNT,
            'country' => 'vn',
            'shop_id' => '1608621545',
            'item_id' => '43363310863',
            'raw_input' => 'https://shopee.vn/product/1608621545/43363310863',
            'clean_landing_url' => 'https://shopee.vn/product/1608621545/43363310863',
            'affiliate_link' => 'https://s.shopee.vn/Already1',
            'short_code' => 'donecode12',
            'sub_id' => 'u77-cb-web',
            'source' => ConvertedLink::SOURCE_WEB,
            'cashback_rate_snapshot' => 70,
            'was_short_link' => false,
        ]);

        $nonVn = ConvertedLink::create([
            'user_id' => $member->id,
            'affiliate_account_id' => $account->id,
            'affiliate_id' => self::ACCOUNT,
            'country' => 'th',
            'shop_id' => '1608621545',
            'item_id' => '43363310864',
            'raw_input' => 'https://shopee.co.th/product/1608621545/43363310864',
            'clean_landing_url' => 'https://shopee.co.th/product/1608621545/43363310864',
            'affiliate_link' => 'https://s.shopee.co.th/an_redir?origin_link=https%3A%2F%2Fshopee.co.th%2Fproduct%2F1608621545%2F43363310864&affiliate_id='.self::ACCOUNT,
            'short_code' => 'thaicode12',
            'source' => ConvertedLink::SOURCE_WEB,
            'cashback_rate_snapshot' => 70,
            'was_short_link' => false,
        ]);

        $officialShort = 'https://s.shopee.vn/ModalOk99';
        Http::fake([
            $officialShort => Http::response('', 302, [
                'Location' => $this->redirectUrl(self::PRODUCT, ['u77', '', 'tg', 'abc12', '']),
            ]),
        ]);

        Livewire::actingAs($admin, 'admin')
            ->test(ListConvertedLinks::class)
            ->assertSee('Nội bộ /go')
            ->assertSee('Chính thức s.shopee.vn')
            ->assertActionVisible(TestAction::make('assignOfficialShortLink')->table($pendingVn))
            ->assertActionHidden(TestAction::make('assignOfficialShortLink')->table($alreadyOfficial))
            ->assertActionHidden(TestAction::make('assignOfficialShortLink')->table($nonVn))
            ->mountAction(TestAction::make('assignOfficialShortLink')->table($pendingVn))
            ->assertSchemaStateSet([
                'preview_clean_landing_url' => self::PRODUCT,
                'preview_affiliate_id' => self::ACCOUNT,
                'preview_sub_1' => 'u77',
                'preview_sub_2' => '',
                'preview_sub_3' => 'tg',
                'preview_sub_4' => 'abc12',
                'preview_sub_5' => '',
            ])
            ->assertMountedActionModalSeeHtml(ManualShortlinkService::CUSTOM_LINK_URL)
            ->setActionData([
                'pasted_short_link' => $officialShort,
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Đã xác minh và gắn link s.shopee.vn');

        $pendingVn->refresh();
        $this->assertSame($officialShort, $pendingVn->affiliate_link);
        $this->assertSame('modalcode1', $pendingVn->short_code);
        $this->assertSame(self::ACCOUNT, $pendingVn->affiliate_id);
        $this->assertSame('u77--tg-abc12', $pendingVn->sub_id);
        $this->assertSame($originalAttributionCode, $pendingVn->attribution_code);
        $this->assertSame($officialShort, $pendingVn->shareUrl());

        $this->get('/go/modalcode1')
            ->assertRedirect($officialShort);
    }

    /**
     * @return array<string, array{pastedShortLink: string, status: ?int, location: ?string, expectedErrorFragment: string}>
     */
    public static function failClosedRejectionProvider(): array
    {
        return [
            'wrong affiliate_id' => [
                'pastedShortLink' => self::SHORT,
                'status' => 302,
                'location' => self::PRODUCT.'?'.http_build_query([
                    'utm_source' => 'an_'.self::OTHER_ACCOUNT,
                    'utm_content' => 'u1--messenger-c9',
                ]),
                'expectedErrorFragment' => 'Affiliate ID',
            ],
            'shifted interior empty sub_id slot' => [
                'pastedShortLink' => self::SHORT,
                'status' => 302,
                'location' => self::PRODUCT.'?'.http_build_query([
                    'utm_source' => 'an_'.self::ACCOUNT,
                    'utm_content' => 'u1-messenger-c9',
                ]),
                'expectedErrorFragment' => 'Sub ID',
            ],
            'wrong product destination' => [
                'pastedShortLink' => self::SHORT,
                'status' => 302,
                'location' => self::WRONG_PRODUCT.'?'.http_build_query([
                    'utm_source' => 'an_'.self::ACCOUNT,
                    'utm_content' => 'u1--messenger-c9',
                ]),
                'expectedErrorFragment' => 'Đích sản phẩm',
            ],
            'non-shopee short link url' => [
                'pastedShortLink' => 'https://evil.example/Ab123',
                'status' => null,
                'location' => null,
                'expectedErrorFragment' => 'định dạng chính thức',
            ],
            'non-3xx redirect response' => [
                'pastedShortLink' => self::SHORT,
                'status' => 200,
                'location' => null,
                'expectedErrorFragment' => '3xx',
            ],
            'nested universal-link redirect smuggling' => [
                'pastedShortLink' => self::SHORT,
                'status' => 302,
                'location' => 'https://shopee.vn/universal-link?'.http_build_query([
                    'redir' => 'https://s.shopee.vn/an_redir?origin_link='.urlencode(self::PRODUCT).'&affiliate_id='.self::OTHER_ACCOUNT,
                    'utm_source' => 'an_'.self::ACCOUNT,
                    'utm_content' => 'u1--messenger-c9',
                ]),
                'expectedErrorFragment' => 'không thuộc domain Shopee VN an toàn',
            ],
            'nested redirect query param on product url' => [
                'pastedShortLink' => self::SHORT,
                'status' => 302,
                'location' => self::PRODUCT.'?'.http_build_query([
                    'redir' => 'https://s.shopee.vn/an_redir?origin_link='.urlencode(self::PRODUCT).'&affiliate_id='.self::OTHER_ACCOUNT,
                    'utm_source' => 'an_'.self::ACCOUNT,
                    'utm_content' => 'u1--messenger-c9',
                ]),
                'expectedErrorFragment' => 'chuyển hướng lồng nhau',
            ],
        ];
    }

    #[DataProvider('failClosedRejectionProvider')]
    public function test_worker_page_rejects_unverified_short_link_without_persisting_record(
        string $pastedShortLink,
        ?int $status,
        ?string $location,
        string $expectedErrorFragment,
    ): void {
        AffiliateAccount::create([
            'name' => 'Main VN',
            'affiliate_id' => self::ACCOUNT,
            'is_active' => true,
        ]);
        $admin = User::factory()->create(['is_admin' => true]);

        if ($status !== null) {
            $headers = $location !== null ? ['Location' => $location] : [];
            Http::fake([
                $pastedShortLink => Http::response('', $status, $headers),
            ]);
        } else {
            Http::fake();
        }

        $page = Livewire::actingAs($admin, 'admin')
            ->test(ShopeeBrowserWorker::class)
            ->set('manualProductInput', self::PRODUCT)
            ->set('manualSub1', 'u1')
            ->set('manualSub2', '')
            ->set('manualSub3', 'messenger')
            ->set('manualSub4', 'c9')
            ->set('manualSub5', '')
            ->call('prepareManualShortlink')
            ->set('pastedShortLink', $pastedShortLink)
            ->call('verifyAndSaveManualShortlink')
            ->assertNotified()
            ->assertSet('verifiedResult', null);

        $this->assertStringContainsString($expectedErrorFragment, (string) $page->get('manualError'));
        $this->assertSame(0, ConvertedLink::query()->count());

        if ($status === null) {
            Http::assertNothingSent();
        }
    }

    #[DataProvider('failClosedRejectionProvider')]
    public function test_converted_links_table_modal_rejects_unverified_short_link_without_modifying_record(
        string $pastedShortLink,
        ?int $status,
        ?string $location,
        string $expectedErrorFragment,
    ): void {
        $account = AffiliateAccount::create([
            'name' => 'Main VN',
            'affiliate_id' => self::ACCOUNT,
            'is_active' => true,
        ]);
        $admin = User::factory()->create(['is_admin' => true]);

        $originalAffiliateLink = 'https://s.shopee.vn/an_redir?origin_link='.urlencode(self::PRODUCT).'&affiliate_id='.self::ACCOUNT.'&sub_id=u1--messenger-c9';
        $record = ConvertedLink::create([
            'affiliate_account_id' => $account->id,
            'affiliate_id' => self::ACCOUNT,
            'country' => 'vn',
            'shop_id' => '1608621545',
            'item_id' => '43363310862',
            'raw_input' => self::PRODUCT,
            'clean_landing_url' => self::PRODUCT,
            'affiliate_link' => $originalAffiliateLink,
            'short_code' => 'safeorig12',
            'sub_id' => 'u1--messenger-c9',
            'source' => ConvertedLink::SOURCE_WEB,
            'cashback_rate_snapshot' => 70,
            'was_short_link' => false,
        ]);

        if ($status !== null) {
            $headers = $location !== null ? ['Location' => $location] : [];
            Http::fake([
                $pastedShortLink => Http::response('', $status, $headers),
            ]);
        } else {
            Http::fake();
        }

        Livewire::actingAs($admin, 'admin')
            ->test(ListConvertedLinks::class)
            ->callAction(TestAction::make('assignOfficialShortLink')->table($record), data: [
                'pasted_short_link' => $pastedShortLink,
            ])
            ->assertActionHalted(TestAction::make('assignOfficialShortLink')->table($record));

        $mailbox = app(NotificationMailbox::class);
        $mailbox->flush();
        $notifications = $mailbox->tryPull() ?? [];
        $latest = is_array($notifications) && $notifications !== [] ? end($notifications) : null;

        $this->assertIsArray($latest);
        $this->assertSame('Xác minh link thất bại', $latest['title'] ?? null);
        $this->assertSame('danger', $latest['status'] ?? null);
        $this->assertStringContainsString($expectedErrorFragment, (string) ($latest['body'] ?? ''));

        $record->refresh();
        $this->assertSame($originalAffiliateLink, $record->affiliate_link);
        $this->assertSame('safeorig12', $record->short_code);
        $this->assertSame('u1--messenger-c9', $record->sub_id);

        if ($status === null) {
            Http::assertNothingSent();
        }
    }

    public function test_non_admin_user_cannot_access_worker_page_or_invoke_manual_shortlink_actions(): void
    {
        $account = AffiliateAccount::create([
            'name' => 'Main VN',
            'affiliate_id' => self::ACCOUNT,
            'is_active' => true,
        ]);
        $member = User::factory()->create(['is_admin' => false]);

        $record = ConvertedLink::create([
            'user_id' => $member->id,
            'affiliate_account_id' => $account->id,
            'affiliate_id' => self::ACCOUNT,
            'country' => 'vn',
            'shop_id' => '1608621545',
            'item_id' => '43363310862',
            'raw_input' => self::PRODUCT,
            'clean_landing_url' => self::PRODUCT,
            'affiliate_link' => 'https://s.shopee.vn/an_redir?origin_link='.urlencode(self::PRODUCT).'&affiliate_id='.self::ACCOUNT,
            'short_code' => 'member1234',
            'source' => ConvertedLink::SOURCE_WEB,
            'cashback_rate_snapshot' => 70,
            'was_short_link' => false,
        ]);

        $this->get('/admin/shopee-browser-worker')->assertRedirect('/admin/login');
        $this->actingAs($member, 'admin')->get('/admin/shopee-browser-worker')->assertForbidden();
        $this->actingAs($member, 'admin')->get('/admin/converted-links')->assertForbidden();

        Livewire::actingAs($member, 'admin')
            ->test(ShopeeBrowserWorker::class)
            ->assertForbidden();

        Livewire::actingAs($member, 'admin')
            ->test(ListConvertedLinks::class)
            ->assertForbidden();

        $this->actingAs($member, 'admin');
        $this->assertFalse(ShopeeBrowserWorker::canAccess());

        $workerPage = new ShopeeBrowserWorker;
        foreach ([
            fn () => $workerPage->prepareManualShortlink(),
            fn () => $workerPage->selectRecordForManualUpgrade($record->id),
            fn () => $workerPage->verifyAndSaveManualShortlink(),
            fn () => $workerPage->resetManualWorkflow(),
        ] as $invocation) {
            try {
                $invocation();
                $this->fail('Expected 403 HttpException for non-admin user.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }

        $record->refresh();
        $this->assertFalse($record->hasExternalShortLink());
    }

    public function test_worker_page_escapes_untrusted_product_names_and_enforces_verification_rate_limit(): void
    {
        $account = AffiliateAccount::create([
            'name' => 'Main VN',
            'affiliate_id' => self::ACCOUNT,
            'is_active' => true,
        ]);
        $admin = User::factory()->create(['is_admin' => true]);

        $record = ConvertedLink::create([
            'affiliate_account_id' => $account->id,
            'affiliate_id' => self::ACCOUNT,
            'country' => 'vn',
            'shop_id' => '1608621545',
            'item_id' => '43363310862',
            'product_name' => "Safe <script>alert('xss')</script> Product",
            'raw_input' => self::PRODUCT,
            'clean_landing_url' => self::PRODUCT,
            'affiliate_link' => 'https://s.shopee.vn/an_redir?origin_link='.urlencode(self::PRODUCT).'&affiliate_id='.self::ACCOUNT,
            'short_code' => 'xsstest123',
            'source' => ConvertedLink::SOURCE_WEB,
            'cashback_rate_snapshot' => 70,
            'was_short_link' => false,
        ]);

        $response = $this->actingAsVerifiedAdmin($admin)
            ->get('/admin/shopee-browser-worker')
            ->assertOk();

        $response->assertSee('&lt;script&gt;alert(&#039;xss&#039;)&lt;/script&gt;', false);
        $response->assertDontSee("<script>alert('xss')</script>", false);

        $workerRateLimitKey = 'shopee.manual_shortlink.verify:'.$admin->id;
        RateLimiter::clear($workerRateLimitKey);
        for ($i = 0; $i < 20; $i++) {
            RateLimiter::hit($workerRateLimitKey, 60);
        }

        Http::fake();

        $page = Livewire::actingAs($admin, 'admin')
            ->test(ShopeeBrowserWorker::class)
            ->set('manualProductInput', self::PRODUCT)
            ->set('pastedShortLink', self::SHORT)
            ->call('verifyAndSaveManualShortlink')
            ->assertNotified('Quá nhiều lần xác minh')
            ->assertSet('verifiedResult', null);

        $this->assertStringContainsString('quá nhanh', (string) $page->get('manualError'));
        Http::assertNothingSent();
        RateLimiter::clear($workerRateLimitKey);

        $tableRateLimitKey = 'shopee.manual_shortlink.assign:'.$admin->id;
        RateLimiter::clear($tableRateLimitKey);
        for ($i = 0; $i < 20; $i++) {
            RateLimiter::hit($tableRateLimitKey, 60);
        }

        Livewire::actingAs($admin, 'admin')
            ->test(ListConvertedLinks::class)
            ->callAction(TestAction::make('assignOfficialShortLink')->table($record), data: [
                'pasted_short_link' => self::SHORT,
            ])
            ->assertNotified('Quá nhiều lần xác minh');

        $this->assertFalse($record->fresh()->hasExternalShortLink());
        Http::assertNothingSent();
        RateLimiter::clear($tableRateLimitKey);
    }

    public function test_editing_create_mode_inputs_invalidates_stale_prepared_payload(): void
    {
        AffiliateAccount::create([
            'name' => 'Main VN',
            'affiliate_id' => self::ACCOUNT,
            'is_active' => true,
        ]);
        $admin = User::factory()->create(['is_admin' => true]);

        Http::fake([
            self::SHORT => Http::response('', 302, [
                'Location' => $this->redirectUrl(self::PRODUCT, ['u1', '', 'messenger', '', '']),
            ]),
        ]);

        $page = Livewire::actingAs($admin, 'admin')
            ->test(ShopeeBrowserWorker::class)
            ->set('manualProductInput', self::PRODUCT)
            ->set('manualSub1', 'u1')
            ->set('manualSub2', '')
            ->set('manualSub3', 'messenger')
            ->call('prepareManualShortlink')
            ->assertSet('preparedPayload.sub_id', 'u1--messenger')
            ->set('manualSub1', 'u2')
            ->assertSet('preparedPayload', null)
            ->assertSet('manualError', null)
            ->set('pastedShortLink', self::SHORT)
            ->call('verifyAndSaveManualShortlink')
            ->assertSet('verifiedResult', null);

        $this->assertStringContainsString('Sub ID', (string) $page->get('manualError'));
        $this->assertSame(0, ConvertedLink::query()->count());

        $page->call('prepareManualShortlink')
            ->assertSet('preparedPayload.sub_id', 'u2--messenger')
            ->set('manualProductInput', self::WRONG_PRODUCT)
            ->assertSet('preparedPayload', null)
            ->assertSet('manualError', null);
    }

    /**
     * @param  list<string>  $slots
     */
    private function redirectUrl(string $product, array $slots, string $affiliate = self::ACCOUNT): string
    {
        return $product.'?'.http_build_query([
            'utm_source' => 'an_'.$affiliate,
            'utm_content' => implode('-', $slots),
        ]);
    }
}
