<?php

namespace Tests\Unit;

use App\Filament\Pages\AdminPasskeys;
use App\Filament\Pages\GmailSmtpSettings;
use App\Filament\Pages\ImportShopeeReport;
use App\Filament\Pages\ManageSettings;
use App\Filament\Pages\OperationsDashboard;
use App\Filament\Pages\Settings\Schemas\IntegrationsSettingsSchema;
use App\Filament\Pages\ShopeeBrowserWorker;
use App\Filament\Resources\AdminAuditLogs\Schemas\AdminAuditLogInfolist;
use App\Filament\Resources\AdminAuditLogs\Tables\AdminAuditLogsTable;
use App\Filament\Resources\AffiliateAccounts\Schemas\AffiliateAccountForm;
use App\Filament\Resources\AffiliateAccounts\Tables\AffiliateAccountsTable;
use App\Filament\Resources\ArticleCategories\ArticleCategoryResource;
use App\Filament\Resources\Articles\Schemas\ArticleForm;
use App\Filament\Resources\Articles\Tables\ArticlesTable;
use App\Filament\Resources\CashbackOrders\Schemas\CashbackOrderInfolist;
use App\Filament\Resources\CashbackOrders\Tables\CashbackOrdersTable;
use App\Filament\Resources\ConvertedLinks\Schemas\ConvertedLinkInfolist;
use App\Filament\Resources\ConvertedLinks\Tables\ConvertedLinksTable;
use App\Filament\Resources\FlashCampaigns\Schemas\FlashCampaignForm;
use App\Filament\Resources\FlashCampaigns\Tables\FlashCampaignsTable;
use App\Filament\Resources\ImportBatches\Schemas\ImportBatchInfolist;
use App\Filament\Resources\ImportBatches\Tables\ImportBatchesTable;
use App\Filament\Resources\LegalDocuments\LegalDocumentResource;
use App\Filament\Resources\Missions\Schemas\MissionForm;
use App\Filament\Resources\Missions\Tables\MissionsTable;
use App\Filament\Resources\PrivacyRequests\PrivacyRequestResource;
use App\Filament\Resources\PromoCodes\Schemas\PromoCodeForm;
use App\Filament\Resources\PromoCodes\Tables\PromoCodesTable;
use App\Filament\Resources\ReferralCommissions\Schemas\ReferralCommissionInfolist;
use App\Filament\Resources\ReferralCommissions\Tables\ReferralCommissionsTable;
use App\Filament\Resources\Referrals\Schemas\ReferralInfolist;
use App\Filament\Resources\Referrals\Tables\ReferralsTable;
use App\Filament\Resources\SeoMetadata\SeoMetadataResource;
use App\Filament\Resources\SeoRedirects\SeoRedirectResource;
use App\Filament\Resources\Users\Schemas\UserForm;
use App\Filament\Resources\Users\Tables\UsersTable;
use App\Filament\Resources\VipPlans\Schemas\VipPlanForm;
use App\Filament\Resources\VipPlans\Tables\VipPlansTable;
use App\Filament\Resources\VipSubscriptions\Schemas\VipSubscriptionInfolist;
use App\Filament\Resources\VipSubscriptions\Tables\VipSubscriptionsTable;
use App\Filament\Resources\WalletTransactions\Schemas\WalletTransactionInfolist;
use App\Filament\Resources\WalletTransactions\Tables\WalletTransactionsTable;
use App\Filament\Resources\Withdrawals\Schemas\WithdrawalInfolist;
use App\Filament\Resources\Withdrawals\Tables\WithdrawalsTable;
use App\Filament\Support\AdminLoadingRegion;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AdminFullSkeletonProjectionTest extends TestCase
{
    private const SETTINGS_SECTIONS = [
        'general' => false,
        'storefront' => false,
        'cashback' => false,
        'withdrawals' => false,
        'shopee' => true,
        'telegram' => true,
        'google' => true,
        'vouchers' => true,
        'seo' => false,
        'analytics' => false,
        'ai' => true,
        'security' => false,
        'margin_guardrails' => true,
        'referral' => true,
        'vip_membership' => true,
        'promotions_missions' => true,
    ];

    private const BREAKPOINTS = ['default', 'sm', 'md', 'lg', 'xl', '2xl'];

    private const TABLE_SLOTS = ['short', 'medium', 'long', 'control', 'button'];

    private const TABLE_VARIANTS = ['text', 'badge', 'copy', 'lines', 'icon', 'image', 'toggle'];

    private const SETTINGS_FIELD_KINDS = ['input', 'textarea', 'toggle', 'select', 'help', 'controls', 'repeater', 'fieldset'];

    private const SCHEMA_FIELD_KINDS = ['input', 'toggle', 'select', 'textarea', 'datetime', 'repeater'];

    private const SCHEMA_ENTRY_KINDS = ['text', 'copy', 'badge', 'icon', 'panel'];

    /** @return array<string, class-string> */
    private static function tableClasses(): array
    {
        return [
            'admin-audit-logs' => AdminAuditLogsTable::class,
            'affiliate-accounts' => AffiliateAccountsTable::class,
            'articles' => ArticlesTable::class,
            'cashback-orders' => CashbackOrdersTable::class,
            'converted-links' => ConvertedLinksTable::class,
            'flash-campaigns' => FlashCampaignsTable::class,
            'import-batches' => ImportBatchesTable::class,
            'missions' => MissionsTable::class,
            'promo-codes' => PromoCodesTable::class,
            'referral-commissions' => ReferralCommissionsTable::class,
            'referrals' => ReferralsTable::class,
            'users' => UsersTable::class,
            'vip-plans' => VipPlansTable::class,
            'vip-subscriptions' => VipSubscriptionsTable::class,
            'wallet-transactions' => WalletTransactionsTable::class,
            'withdrawals' => WithdrawalsTable::class,
            'article-categories' => ArticleCategoryResource::class,
            'legal-documents' => LegalDocumentResource::class,
            'privacy-requests' => PrivacyRequestResource::class,
            'seo-metadata' => SeoMetadataResource::class,
            'seo-redirects' => SeoRedirectResource::class,
        ];
    }

    public function test_every_admin_table_projects_bounded_safe_columns(): void
    {
        foreach (self::tableClasses() as $name => $class) {
            $raw = $class::loadingRegion()->navigationAttributes()['data-admin-loading-region'];
            $payload = self::decodeRaw($raw);

            self::assertLessThanOrEqual(32000, strlen($raw), $name.' encoded size');
            self::assertSame(['v', 'kind', 'columns', 'tabs', 'tabLabels', 'tabBadges', 'afterActions', 'toolbar', 'preferencesKey', 'densityFamily'], array_keys($payload), $name);
            self::assertSame(2, $payload['v'], $name);
            self::assertSame('table', $payload['kind'], $name);
            self::assertIsArray($payload['columns'], $name);
            self::assertGreaterThanOrEqual(1, count($payload['columns']), $name);
            self::assertLessThanOrEqual(32, count($payload['columns']), $name);
            self::assertIsBool($payload['afterActions'], $name);
            self::assertContains($payload['densityFamily'], [null, 'finance'], $name);

            foreach (['tabs', 'toolbar'] as $slotGroup) {
                self::assertIsArray($payload[$slotGroup], $name.' '.$slotGroup);
                self::assertLessThanOrEqual(16, count($payload[$slotGroup]), $name.' '.$slotGroup);
                foreach ($payload[$slotGroup] as $slot) {
                    self::assertContains($slot, self::TABLE_SLOTS, $name.' '.$slotGroup);
                }
            }

            self::assertIsArray($payload['tabLabels'], $name);
            self::assertContains(count($payload['tabLabels']), [0, count($payload['tabs'])], $name.' tabLabels');
            foreach ($payload['tabLabels'] as $label) {
                self::assertLayoutText($label, 70, $name.' tabLabel');
            }

            self::assertIsArray($payload['tabBadges'], $name);
            self::assertContains(count($payload['tabBadges']), [0, count($payload['tabs'])], $name.' tabBadges');
            foreach ($payload['tabBadges'] as $badge) {
                self::assertIsBool($badge, $name.' tabBadge');
            }

            foreach ($payload['columns'] as $column) {
                self::assertSame(['width', 'align', 'minRem', 'label', 'sortable', 'variant', 'preferenceKey', 'hiddenByDefault'], array_keys($column), $name.' column keys');
                self::assertContains($column['width'], ['short', 'medium', 'long'], $name);
                self::assertContains($column['align'], ['start', 'end'], $name);
                self::assertTrue($column['minRem'] === null || in_array($column['minRem'], [6.5, 8.6, 9, 9.5, 10.2, 10.5], true), $name.' minRem');
                if ($column['label'] !== null) {
                    self::assertLayoutText($column['label'], 96, $name.' column label');
                }
                self::assertIsBool($column['sortable'], $name);
                self::assertContains($column['variant'], self::TABLE_VARIANTS, $name.' variant');
                self::assertIsBool($column['hiddenByDefault'], $name);
                if ($column['hiddenByDefault']) {
                    self::assertIsString($column['preferenceKey'], $name.' hidden default preference key');
                }
                if ($column['preferenceKey'] !== null) {
                    self::assertIsString($payload['preferencesKey'], $name.' owner for preference column');
                    self::assertContains($column['preferenceKey'], AdminLoadingRegion::tablePreferenceColumns()[$payload['preferencesKey']], $name.' preference key');
                }
            }

            self::assertSafeProjection($raw, $name);
        }
    }

    public function test_every_registered_preference_owner_is_represented_with_native_tabs_and_density(): void
    {
        $owners = [];
        $variants = [];

        foreach (self::tableClasses() as $name => $class) {
            $payload = self::decodeRaw($class::loadingRegion()->navigationAttributes()['data-admin-loading-region']);
            $used = array_values(array_filter(array_column($payload['columns'], 'preferenceKey')));
            $owner = $payload['preferencesKey'];

            if ($owner !== null) {
                $owners[$owner] = $payload;
                self::assertSame(AdminLoadingRegion::tablePreferenceColumns()[$owner], $used, $name.' optional column order');
            } else {
                self::assertSame([], $used, $name.' without owner cannot expose preference columns');
            }

            foreach ($payload['columns'] as $column) {
                $variants[$column['variant']] = true;
            }
        }

        ksort($owners);
        $registered = AdminLoadingRegion::tablePreferenceColumns();
        ksort($registered);
        self::assertSame(array_keys($registered), array_keys($owners));

        foreach (['withdrawals', 'referrals', 'cashback-orders', 'privacy-requests'] as $owner) {
            self::assertCount(4, $owners[$owner]['tabs'], $owner.' tabs');
            self::assertCount(4, $owners[$owner]['tabLabels'], $owner.' tab labels');
        }
        self::assertCount(2, $owners['vip-subscriptions']['tabs']);
        self::assertCount(2, $owners['vip-subscriptions']['tabLabels']);

        foreach (['wallet-transactions', 'withdrawals'] as $owner) {
            self::assertSame('finance', $owners[$owner]['densityFamily'], $owner.' density family');
        }
        self::assertSame(['finance'], array_values(array_unique(array_filter(array_column($owners, 'densityFamily')))));

        foreach (['text', 'badge', 'copy', 'lines', 'icon', 'image', 'toggle'] as $variant) {
            self::assertArrayHasKey($variant, $variants, 'Missing table loading variant '.$variant);
        }
    }

    public function test_every_settings_section_projects_status_and_bounded_fields(): void
    {
        $kindsBySection = [];

        foreach (self::SETTINGS_SECTIONS as $section => $hasStatus) {
            $raw = ManageSettings::loadingRegionFor($section)->navigationAttributes()['data-admin-loading-region'];
            $payload = self::decodeRaw($raw);

            self::assertLessThanOrEqual(32000, strlen($raw), $section);
            self::assertSame(['v', 'kind', 'status', 'headerActionLabel', 'sections'], array_keys($payload), $section);
            self::assertSame(2, $payload['v'], $section);
            self::assertSame('settings', $payload['kind'], $section);
            self::assertSame($hasStatus, $payload['status'], $section.' status');
            if ($section === 'telegram') {
                self::assertSame(IntegrationsSettingsSchema::TELEGRAM_HEADER_ACTION_LABEL, $payload['headerActionLabel']);
            } else {
                self::assertNull($payload['headerActionLabel'], $section);
            }

            self::assertGreaterThanOrEqual(1, count($payload['sections']), $section);
            self::assertLessThanOrEqual(16, count($payload['sections']), $section);

            $kinds = [];
            $hasCollapsed = false;

            foreach ($payload['sections'] as $sectionIndex => $projectedSection) {
                $collapsed = $projectedSection['collapsed'] ?? false;
                $expectedKeys = $collapsed
                    ? ['columns', 'heading', 'description', 'fields', 'collapsed']
                    : ['columns', 'heading', 'description', 'fields'];
                self::assertSame($expectedKeys, array_keys($projectedSection), $section.' section '.$sectionIndex);
                self::assertIsInt($projectedSection['columns']);
                self::assertGreaterThanOrEqual(1, $projectedSection['columns']);
                self::assertLessThanOrEqual(4, $projectedSection['columns']);
                self::assertLayoutText($projectedSection['heading'], 96, $section.' heading');
                if ($projectedSection['description'] !== null) {
                    self::assertLayoutText($projectedSection['description'], 280, $section.' description');
                }
                self::assertIsArray($projectedSection['fields']);

                if ($collapsed) {
                    self::assertTrue($collapsed);
                    self::assertSame([], $projectedSection['fields'], $section.' collapsed fields');
                    $hasCollapsed = true;

                    continue;
                }

                self::assertGreaterThanOrEqual(1, count($projectedSection['fields']), $section);
                self::assertLessThanOrEqual(32, count($projectedSection['fields']), $section);

                foreach ($projectedSection['fields'] as $field) {
                    $kind = $field['kind'] ?? null;
                    self::assertContains($kind, self::SETTINGS_FIELD_KINDS, $section.' field kind');
                    $kinds[$kind] = true;

                    $expectedFieldKeys = ['kind', 'span', 'label', 'helperLines', 'rows', 'controlTitle', 'controlLabels', 'controlWidths', 'controlSize', 'controlKeylines', 'afterControl'];
                    if ($kind === 'fieldset') {
                        $expectedFieldKeys = [...$expectedFieldKeys, 'fieldsetColumns', 'fieldsetCount'];
                        if (array_key_exists('fieldsetDefaultColumns', $field)) {
                            $expectedFieldKeys[] = 'fieldsetDefaultColumns';
                        }
                    }
                    self::assertSame($expectedFieldKeys, array_keys($field), $section.' field keys');
                    self::assertIsInt($field['span']);
                    self::assertGreaterThanOrEqual(1, $field['span']);
                    self::assertLessThanOrEqual($projectedSection['columns'], $field['span']);
                    if ($field['label'] !== null) {
                        self::assertLayoutText($field['label'], 96, $section.' field label');
                    }
                    if ($field['helperLines'] !== null) {
                        self::assertSame(['desktop', 'mobile'], array_keys($field['helperLines']), $section.' helper lines');
                        foreach (['desktop', 'mobile'] as $viewport) {
                            self::assertIsInt($field['helperLines'][$viewport]);
                            self::assertGreaterThanOrEqual(1, $field['helperLines'][$viewport]);
                            self::assertLessThanOrEqual(4, $field['helperLines'][$viewport]);
                        }
                    }
                    self::assertTrue($field['rows'] === null || ($kind === 'textarea' && is_int($field['rows']) && $field['rows'] >= 1 && $field['rows'] <= 24), $section.' rows');

                    if ($kind === 'fieldset') {
                        self::assertIsInt($field['fieldsetColumns']);
                        self::assertGreaterThanOrEqual(1, $field['fieldsetColumns']);
                        self::assertLessThanOrEqual(7, $field['fieldsetColumns']);
                        self::assertIsInt($field['fieldsetCount']);
                        self::assertGreaterThanOrEqual(1, $field['fieldsetCount']);
                        self::assertLessThanOrEqual(12, $field['fieldsetCount']);
                        if (array_key_exists('fieldsetDefaultColumns', $field)) {
                            self::assertIsInt($field['fieldsetDefaultColumns']);
                            self::assertGreaterThanOrEqual(1, $field['fieldsetDefaultColumns']);
                            self::assertLessThanOrEqual(7, $field['fieldsetDefaultColumns']);
                        }
                    }

                    if ($kind === 'controls') {
                        self::assertNull($field['label']);
                        self::assertNull($field['helperLines']);
                        self::assertIsArray($field['controlWidths']);
                        self::assertGreaterThanOrEqual(1, count($field['controlWidths']));
                        self::assertLessThanOrEqual(6, count($field['controlWidths']));
                        foreach ($field['controlWidths'] as $width) {
                            self::assertContains($width, self::TABLE_SLOTS);
                        }
                        if ($field['controlTitle'] !== null) {
                            self::assertLayoutText($field['controlTitle'], 96, $section.' control title');
                        }
                        if ($field['controlLabels'] !== null) {
                            self::assertCount(count($field['controlWidths']), $field['controlLabels']);
                            foreach ($field['controlLabels'] as $label) {
                                self::assertLayoutText($label, 70, $section.' control label');
                            }
                        }
                        self::assertTrue($field['controlSize'] === null || in_array($field['controlSize'], ['xs', 'sm', 'md'], true));
                        self::assertTrue($field['controlKeylines'] === null || (is_array($field['controlKeylines']) && count($field['controlKeylines']) === count($field['controlWidths'])));
                    } else {
                        self::assertNull($field['controlWidths']);
                        self::assertNull($field['controlTitle']);
                        self::assertNull($field['controlLabels']);
                        self::assertNull($field['controlSize']);
                        self::assertNull($field['controlKeylines']);
                    }

                    if ($field['afterControl'] !== null) {
                        self::assertSame('input', $kind);
                        self::assertSame(['size', 'label', 'keyline'], array_keys($field['afterControl']));
                        self::assertContains($field['afterControl']['size'], ['xs', 'sm', 'md']);
                        self::assertLayoutText($field['afterControl']['label'], 96, $section.' after control');
                        self::assertIsBool($field['afterControl']['keyline']);
                    }
                }
            }

            $kindsBySection[$section] = $kinds;
            if ($section === 'shopee') {
                self::assertTrue($hasCollapsed, 'Shopee settings must keep its collapsed section');
                self::assertArrayHasKey('repeater', $kinds, 'Shopee settings must project its repeater');
            }
            if ($section === 'referral' || $section === 'promotions_missions') {
                self::assertArrayHasKey('fieldset', $kinds, $section.' settings must project its fieldset');
            }
            if ($section === 'telegram') {
                self::assertArrayHasKey('controls', $kinds, 'Telegram settings must project its command controls');
            }

            self::assertSafeProjection($raw, $section);
            $settingsJson = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            foreach (['shopee_data_api_key', 'telegram_bot_token', 'google_client_secret', 'openrouter_api_key', 'smtp_password', 'fixture-'] as $secret) {
                self::assertStringNotContainsString($secret, $settingsJson, $section.' leaked '.$secret);
            }
        }

        self::assertCount(16, $kindsBySection);
    }

    public function test_resource_forms_infolists_and_custom_pages_project_bounded_schema_geometry(): void
    {
        $forms = [
            AffiliateAccountForm::class => ['create', 'edit'],
            ArticleForm::class => ['create', 'edit'],
            FlashCampaignForm::class => ['create', 'edit'],
            MissionForm::class => ['create', 'edit'],
            PromoCodeForm::class => ['create', 'edit'],
            VipPlanForm::class => ['create', 'edit'],
            UserForm::class => ['edit'],
        ];

        foreach ($forms as $class => $purposes) {
            foreach ($purposes as $purpose) {
                $raw = $class::loadingRegion($purpose)->navigationAttributes()['data-admin-loading-region'];
                self::assertLessThanOrEqual(32000, strlen($raw), $class.' '.$purpose);
                self::assertSafeProjection($raw, $class.' '.$purpose);
                self::assertSchemaProjection(self::decodeRaw($raw), $purpose, $class.' '.$purpose);
            }
        }

        $affiliateCreate = self::decodeRaw(AffiliateAccountForm::loadingRegion('create')->navigationAttributes()['data-admin-loading-region']);
        self::assertSame('schema-root', $affiliateCreate['nodes'][0]['variant']);
        $createSections = $affiliateCreate['nodes'][0]['children'];
        self::assertSame('collapsed-section', $createSections[1]['variant']);
        self::assertSame([], $createSections[1]['children']);

        $affiliateEdit = self::decodeRaw(AffiliateAccountForm::loadingRegion('edit')->navigationAttributes()['data-admin-loading-region']);
        self::assertSame('affiliate-edit-root', $affiliateEdit['nodes'][0]['variant']);
        self::assertSame('affiliate-edit-section', $affiliateEdit['nodes'][0]['children'][1]['variant']);

        $userEdit = self::decodeRaw(UserForm::loadingRegion('edit')->navigationAttributes()['data-admin-loading-region']);
        self::assertSame('member-edit-root', $userEdit['nodes'][0]['variant']);
        $userVariants = array_column($userEdit['nodes'][0]['children'], 'variant');
        foreach (['member-wallet-section', 'member-bank-section', 'member-identity-section', 'compact-section'] as $variant) {
            self::assertContains($variant, $userVariants);
        }
        $userJson = json_encode($userEdit, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        foreach (['bank_account_number', 'bank_account_name', 'wallet_pending_summary', 'active_vip_summary', 'referral_frozen_meta', 'confirmation_password'] as $statePath) {
            self::assertStringNotContainsString($statePath, $userJson);
        }

        $infolists = [
            CashbackOrderInfolist::class,
            ConvertedLinkInfolist::class,
            ImportBatchInfolist::class,
            ReferralInfolist::class,
            ReferralCommissionInfolist::class,
            VipSubscriptionInfolist::class,
            WalletTransactionInfolist::class,
            WithdrawalInfolist::class,
            AdminAuditLogInfolist::class,
        ];

        foreach ($infolists as $class) {
            $raw = $class::loadingRegion()->navigationAttributes()['data-admin-loading-region'];
            self::assertLessThanOrEqual(32000, strlen($raw), $class);
            self::assertSafeProjection($raw, $class);
            self::assertSchemaProjection(self::decodeRaw($raw), 'detail', $class);
        }

        $withdrawalJson = json_encode(self::decodeRaw(WithdrawalInfolist::loadingRegion()->navigationAttributes()['data-admin-loading-region']), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        foreach (['bank_account_number', 'bank_account_name', 'idempotency_key', 'transfer_code'] as $statePath) {
            self::assertStringNotContainsString($statePath, $withdrawalJson);
        }

        $customPages = [
            GmailSmtpSettings::class,
            ImportShopeeReport::class,
            ShopeeBrowserWorker::class,
            AdminPasskeys::class,
        ];

        foreach ($customPages as $class) {
            $raw = $class::loadingRegion()->navigationAttributes()['data-admin-loading-region'];
            self::assertLessThanOrEqual(32000, strlen($raw), $class);
            self::assertSafeProjection($raw, $class);
            self::assertSchemaProjection(self::decodeRaw($raw), 'edit', $class);
        }
    }

    public function test_overview_dashboard_projects_bounded_landmark_layout(): void
    {
        $raw = OperationsDashboard::loadingRegion()->navigationAttributes()['data-admin-loading-region'];

        self::assertLessThanOrEqual(32000, strlen($raw));
        self::assertSafeProjection($raw, 'overview');
        self::assertSame([
            'v' => 2,
            'kind' => 'overview',
            'workRows' => 7,
            'plots' => 2,
            'serviceRows' => 6,
            'balanceRows' => 3,
            'quickLinks' => 5,
        ], self::decodeRaw($raw));
        self::assertSame(['data-admin-loading-region-ref' => '/admin'], AdminLoadingRegion::referenceAttributes('/admin'));
    }

    public function test_settings_and_schema_extensions_fail_closed_for_invalid_shapes(): void
    {
        $collapsed = AdminLoadingRegion::settings([[
            'columns' => 1,
            'heading' => 'Collapsed section',
            'description' => 'Static description',
            'collapsed' => true,
            'fields' => [['kind' => 'input', 'label' => 'Hidden field']],
        ]]);
        $collapsedPayload = self::decodeRaw($collapsed->navigationAttributes()['data-admin-loading-region']);
        self::assertTrue($collapsedPayload['sections'][0]['collapsed']);
        self::assertSame([], $collapsedPayload['sections'][0]['fields']);

        $this->assertInvalid(static fn () => AdminLoadingRegion::settings([[
            'columns' => 1,
            'heading' => 'Invalid fieldset',
            'description' => 'Static description',
            'fields' => [['kind' => 'fieldset', 'label' => 'Columns', 'fieldsetColumns' => 8, 'fieldsetCount' => 1]],
        ]]), 'Fieldset columns above the projection bound must fail closed.');

        $this->assertInvalid(static fn () => AdminLoadingRegion::table([
            ['width' => 'short', 'preferenceKey' => 'not_registered'],
        ], preferencesKey: 'users'), 'Unregistered optional column must fail closed.');

        $this->assertInvalid(static fn () => UserForm::loadingRegion('create'), 'Edit-only member entries must not project on the create purpose.');

        self::assertSame(['data-admin-loading-region-ref' => '/admin/users'], AdminLoadingRegion::referenceAttributes('/admin/users'));
        $this->assertInvalid(static fn () => AdminLoadingRegion::referenceAttributes('https://example.test/admin/users'), 'References must stay on bounded admin paths.');
    }

    private function assertInvalid(callable $action, string $message): void
    {
        try {
            $action();
            self::fail($message);
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    /** @param array<string, mixed> $payload */
    private static function assertSchemaProjection(array $payload, string $purpose, string $label): void
    {
        self::assertSame(['v', 'kind', 'purpose', 'nodes'], array_keys($payload), $label);
        self::assertSame(2, $payload['v'], $label);
        self::assertSame('schema', $payload['kind'], $label);
        self::assertSame($purpose, $payload['purpose'], $label);
        self::assertCount(1, $payload['nodes'], $label);
        $root = $payload['nodes'][0];
        self::assertSame('grid', $root['kind'], $label);
        self::assertContains($root['variant'], ['schema-root', 'affiliate-edit-root', 'member-edit-root'], $label);
        self::assertSame([], $root['span'], $label);
        self::assertTrackSet($root['columns'], false, $label);
        self::assertNotEmpty($root['children'], $label);
        self::assertLessThanOrEqual(32, count($root['children']), $label);

        foreach ($root['children'] as $child) {
            self::assertSchemaNode($child, $purpose, 1, $label);
        }
    }

    /** @param array<string, mixed> $node */
    private static function assertSchemaNode(array $node, string $purpose, int $depth, string $label): void
    {
        self::assertContains($node['kind'], ['grid', 'section', 'field', 'entry'], $label);
        self::assertLessThanOrEqual(6, $depth, $label.' depth');
        self::assertTrackSet($node['span'], true, $label);

        if ($node['kind'] === 'field') {
            self::assertSame(['kind', 'type', 'label', 'helper', 'rows', 'span', 'variant'], array_keys($node), $label.' field keys');
            self::assertNotSame('detail', $purpose, $label.' field purpose');
            self::assertNull($node['variant'], $label);
            self::assertContains($node['type'], self::SCHEMA_FIELD_KINDS, $label);
            self::assertLayoutText($node['label'], 96, $label.' field label');
            if ($node['helper'] !== null) {
                self::assertLayoutText($node['helper'], 280, $label.' field helper', true);
            }
            self::assertTrue($node['rows'] === null || ($node['type'] === 'textarea' && is_int($node['rows']) && $node['rows'] >= 1 && $node['rows'] <= 24), $label.' rows');

            return;
        }

        if ($node['kind'] === 'entry') {
            self::assertSame(['kind', 'type', 'label', 'span', 'variant'], array_keys($node), $label.' entry keys');
            self::assertContains($purpose, ['detail', 'edit'], $label.' entry purpose');
            self::assertNull($node['variant'], $label);
            self::assertContains($node['type'], self::SCHEMA_ENTRY_KINDS, $label);
            self::assertTrue($node['label'] === null ? $node['type'] === 'panel' : is_string($node['label']), $label.' entry label');
            if ($node['label'] !== null) {
                self::assertLayoutText($node['label'], 96, $label.' entry label');
            }

            return;
        }

        if ($node['kind'] === 'grid') {
            self::assertSame(['kind', 'columns', 'span', 'variant', 'children'], array_keys($node), $label.' grid keys');
            self::assertNull($node['variant'], $label.' nested grid variant');
            self::assertTrackSet($node['columns'], false, $label);
        } else {
            self::assertSame(['kind', 'heading', 'description', 'columns', 'span', 'variant', 'children'], array_keys($node), $label.' section keys');
            self::assertLayoutText($node['heading'], 96, $label.' section heading');
            if ($node['description'] !== null) {
                self::assertLayoutText($node['description'], 280, $label.' section description');
            }
            self::assertContains($node['variant'], [
                null,
                'affiliate-edit-section',
                'collapsed-section',
                'compact-section',
                'member-wallet-section',
                'member-bank-section',
                'member-identity-section',
            ], $label.' section variant');
            if (in_array($node['variant'], ['affiliate-edit-section', 'member-wallet-section', 'member-bank-section', 'member-identity-section'], true)) {
                self::assertSame('edit', $purpose, $label.' edit-only section');
            }
            if ($node['variant'] === 'collapsed-section') {
                self::assertContains($purpose, ['create', 'detail'], $label.' collapsed purpose');
                self::assertSame([], $node['children'], $label.' collapsed children');

                return;
            }
            self::assertTrackSet($node['columns'], false, $label);
        }

        self::assertIsArray($node['children'], $label.' children');
        self::assertGreaterThanOrEqual(1, count($node['children']), $label.' children');
        self::assertLessThanOrEqual(32, count($node['children']), $label.' children');
        foreach ($node['children'] as $child) {
            self::assertSchemaNode($child, $purpose, $depth + 1, $label);
        }
    }

    /** @param array<string, mixed> $tracks */
    private static function assertTrackSet(array $tracks, bool $span, string $label): void
    {
        if ($span && $tracks === []) {
            return;
        }

        self::assertNotSame([], $tracks, $label.' tracks');
        self::assertLessThanOrEqual(count(self::BREAKPOINTS), count($tracks), $label.' tracks');
        if (! $span) {
            self::assertArrayHasKey('default', $tracks, $label.' tracks');
        }
        foreach ($tracks as $breakpoint => $value) {
            self::assertContains($breakpoint, self::BREAKPOINTS, $label.' breakpoint');
            self::assertTrue(($span && $value === 'full') || (is_int($value) && $value >= 1 && $value <= 12), $label.' track value');
        }
    }

    private static function assertLayoutText(string $value, int $max, string $label, bool $allowUidLiteral = false): void
    {
        self::assertGreaterThanOrEqual(1, mb_strlen($value, 'UTF-8'), $label);
        self::assertLessThanOrEqual($max, mb_strlen($value, 'UTF-8'), $label);
        $checked = $allowUidLiteral ? str_replace('u<id>', 'uid', $value) : $value;
        self::assertSame(0, preg_match('/[\x00-\x1f\x7f<>]/u', $checked), $label.' control characters');
    }

    private static function assertSafeProjection(string $raw, string $label): void
    {
        $encoded = json_decode(base64_decode($raw, true), true, flags: JSON_THROW_ON_ERROR);
        $json = json_encode($encoded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        foreach (['https://', 'http://', '/admin/', 'Browser fixture', '17335480149', 'browser-desktop@example.test', '123400001234', 'fixture-'] as $disallowed) {
            self::assertStringNotContainsString($disallowed, $json, $label.' leaked '.$disallowed);
        }
    }

    /** @return array<string, mixed> */
    private static function decodeRaw(string $raw): array
    {
        return json_decode(base64_decode($raw, true), true, flags: JSON_THROW_ON_ERROR);
    }
}
