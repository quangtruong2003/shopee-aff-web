import { readFile } from 'node:fs/promises';
import { expect, test } from '@playwright/test';

// Selector-level regression only. The actual index pages and their native
// preference restores are verified separately with authorized held responses.
// This tests the real stylesheet against abstract sibling owner containers,
// not fabricated app screens or financial behavior.
test('the column restoration stylesheet only masks its exact registered owner', async ({ browser }, testInfo) => {
    test.skip(!['desktop', 'webkit390'].includes(testInfo.project.name), 'Desktop/mobile engines verify the same CSS selector');
    // Keep in sync with AdminLoadingRegion::tablePreferenceColumns().
    const owners = [
        'admin-audit-logs', 'affiliate-accounts', 'articles', 'cashback-orders',
        'converted-links', 'flash-campaigns', 'import-batches', 'missions',
        'privacy-requests', 'promo-codes', 'referral-commissions', 'referrals',
        'seo-metadata', 'users', 'vip-plans', 'vip-subscriptions',
        'wallet-transactions', 'withdrawals',
    ];
    const context = await browser.newContext();
    try {
        const page = await context.newPage();
        const css = await readFile(new URL('../../public/filament-admin.css', import.meta.url), 'utf8');
        const ownerMarkup = (id, owner, slot) => (
            '<div id="' + id + '" class="fi-ta" data-admin-loading-ready="table" data-admin-loading-owner="' + owner + '">'
            + '<div class="fi-ta-ctn"><div class="fi-ta-main">'
            + '<div hidden data-admin-table-column-restore-slot="' + slot + '"></div>'
            + '<div class="fi-ta-content-ctn">Data region</div></div></div></div>'
        );
        await page.setContent('<body class="fi-panel-admin"><main class="fi-main" data-admin-table-column-restore="withdrawals">'
            + owners.map(owner => ownerMarkup('owner-' + owner, owner, owner)).join('')
            + ownerMarkup('mismatched-owner', 'withdrawals', 'wallet-transactions')
            + ownerMarkup('unregistered-owner', 'other', 'other') + '</main></body>');
        await page.addStyleTag({ content: css });
        const data = id => page.locator('#owner-' + id + ' .fi-ta-content-ctn');
        async function expectOnlyMasked(owner) {
            for (const candidate of owners) {
                if (candidate === owner) await expect(data(candidate)).toHaveCSS('display', 'none');
                else await expect(data(candidate)).not.toHaveCSS('display', 'none');
            }
            await expect(page.locator('#mismatched-owner .fi-ta-content-ctn')).not.toHaveCSS('display', 'none');
            await expect(page.locator('#unregistered-owner .fi-ta-content-ctn')).not.toHaveCSS('display', 'none');
        }

        for (const owner of owners) {
            await page.locator('main').evaluate((node, key) => { node.dataset.adminTableColumnRestore = key; }, owner);
            await expectOnlyMasked(owner);
        }
        await page.locator('main').evaluate(node => { delete node.dataset.adminTableColumnRestore; });
        for (const candidate of owners) {
            await expect(data(candidate)).not.toHaveCSS('display', 'none');
        }
    } finally {
        await context.close();
    }
});
