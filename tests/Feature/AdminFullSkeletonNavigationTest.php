<?php

namespace Tests\Feature;

use App\Filament\Pages\AdminPasskeys;
use App\Filament\Pages\AdminSettings;
use App\Filament\Pages\GmailSmtpSettings;
use App\Filament\Pages\ImportShopeeReport;
use App\Filament\Pages\ManageSettings;
use App\Filament\Pages\OperationsDashboard;
use App\Filament\Pages\ShopeeApiData;
use App\Filament\Pages\ShopeeBrowserWorker;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminLoadingRegionRegistry;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminFullSkeletonNavigationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'name' => 'Admin Full Skeleton',
            'email' => 'admin-full-skeleton@example.test',
            'is_admin' => true,
        ]);
    }

    public function test_every_admin_resource_navigation_item_carries_its_static_table_region(): void
    {
        $panel = Filament::getPanel('admin');
        Filament::setCurrentPanel($panel);
        self::assertNotNull($panel);

        $resources = $panel->getResources();
        self::assertCount(21, $resources);
        $registry = AdminLoadingRegionRegistry::encoded();

        $owners = [];
        foreach ($resources as $resource) {
            $items = $resource::getNavigationItems();
            self::assertNotEmpty($items, $resource);

            $attributes = $items[0]->getExtraAttributes();
            $reference = $attributes['data-admin-loading-region-ref'] ?? null;
            $raw = $attributes['data-admin-loading-region'] ?? null;
            if (is_string($reference)) {
                self::assertArrayHasKey($reference, $registry, $resource);
                $raw = $registry[$reference];
            }
            self::assertIsString($raw, $resource);
            self::assertLessThanOrEqual(32000, strlen($raw), $resource);

            $payload = json_decode(base64_decode($raw, true), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(2, $payload['v'] ?? null, $resource);
            self::assertSame('table', $payload['kind'] ?? null, $resource);
            self::assertNotEmpty($payload['columns'] ?? [], $resource);

            if (($payload['preferencesKey'] ?? null) !== null) {
                $owners[] = $payload['preferencesKey'];
            }
        }

        $owners = array_values(array_unique($owners));
        sort($owners);
        $registered = array_keys(AdminLoadingRegion::tablePreferenceColumns());
        sort($registered);
        self::assertSame($registered, $owners);
    }

    public function test_configured_pages_attach_regions_while_status_only_routes_stay_plain(): void
    {
        $panel = Filament::getPanel('admin');
        Filament::setCurrentPanel($panel);

        $pageRegions = [
            AdminPasskeys::class => fn (): AdminLoadingRegion => AdminPasskeys::loadingRegion(),
            GmailSmtpSettings::class => fn (): AdminLoadingRegion => GmailSmtpSettings::loadingRegion(),
            ImportShopeeReport::class => fn (): AdminLoadingRegion => ImportShopeeReport::loadingRegion(),
            ManageSettings::class => fn (): AdminLoadingRegion => ManageSettings::loadingRegionFor('general'),
            OperationsDashboard::class => fn (): AdminLoadingRegion => OperationsDashboard::loadingRegion(),
            ShopeeBrowserWorker::class => fn (): AdminLoadingRegion => ShopeeBrowserWorker::loadingRegion(),
        ];

        $registry = AdminLoadingRegionRegistry::encoded();
        self::assertArrayHasKey('/admin', $registry);
        self::assertSame(
            OperationsDashboard::loadingRegion()->navigationAttributes()['data-admin-loading-region'],
            $registry['/admin'],
        );

        foreach ($pageRegions as $page => $regionFactory) {
            $items = $page::getNavigationItems();
            self::assertNotEmpty($items, $page);
            $attributes = $items[0]->getExtraAttributes();
            $reference = $attributes['data-admin-loading-region-ref'] ?? null;
            self::assertIsString($reference, $page);
            self::assertArrayHasKey($reference, $registry, $page);
            self::assertSame(
                $regionFactory()->navigationAttributes()['data-admin-loading-region'],
                $registry[$reference],
                $page,
            );
        }

        foreach ([AdminSettings::class, ShopeeApiData::class] as $statusPage) {
            $attributes = $statusPage::getNavigationItems()[0]->getExtraAttributes();
            self::assertArrayNotHasKey('data-admin-loading-region', $attributes, $statusPage);
            self::assertArrayNotHasKey('data-admin-loading-region-ref', $attributes, $statusPage);
        }
    }

    public function test_ready_admin_tables_forms_and_settings_declare_shared_markers(): void
    {
        $this->actingAsVerifiedAdmin($this->admin);

        $tables = [
            '/admin/users' => 'users',
            '/admin/cashback-orders' => 'cashback-orders',
            '/admin/referrals' => 'referrals',
            '/admin/privacy-requests' => 'privacy-requests',
            '/admin/seo-metadata' => 'seo-metadata',
            '/admin/article-categories' => 'article-categories',
            '/admin/wallet-transactions' => 'wallet-transactions',
            '/admin/withdrawals' => 'withdrawals',
        ];

        foreach ($tables as $path => $owner) {
            $this->get($path)
                ->assertOk()
                ->assertSee('data-admin-loading-ready="table"', false)
                ->assertSee('data-admin-loading-owner="'.$owner.'"', false);
        }

        $createForms = [
            '/admin/articles/create',
            '/admin/affiliate-accounts/create',
            '/admin/flash-campaigns/create',
            '/admin/missions/create',
            '/admin/promo-codes/create',
            '/admin/vip-plans/create',
        ];

        foreach ($createForms as $path) {
            $this->get($path)
                ->assertOk()
                ->assertSee('data-admin-loading-ready="schema"', false);
        }

        $member = User::factory()->create(['is_admin' => false]);
        $this->get('/admin/users/'.$member->getKey().'/edit')
            ->assertOk()
            ->assertSee('data-admin-loading-ready="schema"', false)
            ->assertSee('admin-member-context-grid', false);

        foreach (['general', 'storefront', 'cashback', 'withdrawals', 'shopee', 'telegram', 'google', 'vouchers', 'seo', 'analytics', 'ai', 'security', 'margin_guardrails', 'referral', 'vip_membership', 'promotions_missions'] as $section) {
            $response = $this->get('/admin/manage-settings/'.$section)
                ->assertOk()
                ->assertSee('data-admin-loading-ready="settings"', false);

            if (in_array($section, ['shopee', 'telegram', 'google', 'vouchers', 'ai', 'margin_guardrails', 'referral', 'vip_membership', 'promotions_missions'], true)) {
                $response->assertSee('shopee-admin-settings__status', false);
            }
        }
    }
}
