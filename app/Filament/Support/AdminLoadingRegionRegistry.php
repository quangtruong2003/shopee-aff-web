<?php

namespace App\Filament\Support;

use App\Filament\Pages\AdminPasskeys;
use App\Filament\Pages\GmailSmtpSettings;
use App\Filament\Pages\ImportShopeeReport;
use App\Filament\Pages\ManageSettings;
use App\Filament\Pages\OperationsDashboard;
use App\Filament\Pages\ShopeeBrowserWorker;
use App\Filament\Resources\AdminAuditLogs\Tables\AdminAuditLogsTable;
use App\Filament\Resources\AffiliateAccounts\Tables\AffiliateAccountsTable;
use App\Filament\Resources\ArticleCategories\ArticleCategoryResource;
use App\Filament\Resources\Articles\Tables\ArticlesTable;
use App\Filament\Resources\CashbackOrders\Tables\CashbackOrdersTable;
use App\Filament\Resources\ConvertedLinks\Tables\ConvertedLinksTable;
use App\Filament\Resources\FlashCampaigns\Tables\FlashCampaignsTable;
use App\Filament\Resources\ImportBatches\Tables\ImportBatchesTable;
use App\Filament\Resources\LegalDocuments\LegalDocumentResource;
use App\Filament\Resources\Missions\Tables\MissionsTable;
use App\Filament\Resources\PrivacyRequests\PrivacyRequestResource;
use App\Filament\Resources\PromoCodes\Tables\PromoCodesTable;
use App\Filament\Resources\ReferralCommissions\Tables\ReferralCommissionsTable;
use App\Filament\Resources\Referrals\Tables\ReferralsTable;
use App\Filament\Resources\SeoMetadata\SeoMetadataResource;
use App\Filament\Resources\SeoRedirects\SeoRedirectResource;
use App\Filament\Resources\Users\Tables\UsersTable;
use App\Filament\Resources\VipPlans\Tables\VipPlansTable;
use App\Filament\Resources\VipSubscriptions\Tables\VipSubscriptionsTable;

/**
 * Shared static geometry registry for compact sidebar navigation links.
 * Withdrawals and wallet keep explicit full attributes for their restore and
 * geometry contracts, so they are intentionally not duplicated here.
 */
final class AdminLoadingRegionRegistry
{
    /** @return array<string, string> */
    public static function encoded(): array
    {
        $regions = [
            '/admin' => OperationsDashboard::loadingRegion(),
            '/admin/admin-audit-logs' => AdminAuditLogsTable::loadingRegion(),
            '/admin/affiliate-accounts' => AffiliateAccountsTable::loadingRegion(),
            '/admin/article-categories' => ArticleCategoryResource::loadingRegion(),
            '/admin/articles' => ArticlesTable::loadingRegion(),
            '/admin/cashback-orders' => CashbackOrdersTable::loadingRegion(),
            '/admin/converted-links' => ConvertedLinksTable::loadingRegion(),
            '/admin/flash-campaigns' => FlashCampaignsTable::loadingRegion(),
            '/admin/import-batches' => ImportBatchesTable::loadingRegion(),
            '/admin/legal-documents' => LegalDocumentResource::loadingRegion(),
            '/admin/missions' => MissionsTable::loadingRegion(),
            '/admin/privacy-requests' => PrivacyRequestResource::loadingRegion(),
            '/admin/promo-codes' => PromoCodesTable::loadingRegion(),
            '/admin/referral-commissions' => ReferralCommissionsTable::loadingRegion(),
            '/admin/referrals' => ReferralsTable::loadingRegion(),
            '/admin/seo-metadata' => SeoMetadataResource::loadingRegion(),
            '/admin/seo-redirects' => SeoRedirectResource::loadingRegion(),
            '/admin/users' => UsersTable::loadingRegion(),
            '/admin/vip-plans' => VipPlansTable::loadingRegion(),
            '/admin/vip-subscriptions' => VipSubscriptionsTable::loadingRegion(),
            '/admin/gmail-smtp' => GmailSmtpSettings::loadingRegion(),
            '/admin/import-shopee-report' => ImportShopeeReport::loadingRegion(),
            '/admin/manage-settings' => ManageSettings::loadingRegionFor('general'),
            '/admin/passkeys' => AdminPasskeys::loadingRegion(),
            '/admin/shopee-browser-worker' => ShopeeBrowserWorker::loadingRegion(),
        ];

        $encoded = [];
        foreach ($regions as $path => $region) {
            $encoded[$path] = $region->navigationAttributes()['data-admin-loading-region'];
        }
        ksort($encoded);

        return $encoded;
    }
}
