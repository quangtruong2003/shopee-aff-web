import { expect, test } from '@playwright/test';
import { createV2AuthState, gotoAdmin, openAdminContext } from './admin-v2-helpers.mjs';

let auth;
test.beforeAll(async ({ browser }) => { auth = await createV2AuthState(browser); });
test.afterAll(() => auth?.cleanup());

const targetPath = '/admin/withdrawals';
const sourcePath = '/admin/admin-settings';
// Livewire 4.4.14 keeps ten entries. Eleven distinct SPA destinations
// after the target guarantee its snapshot has been evicted.
const steps = [
    ['/admin/wallet-transactions', 'Sổ cái ví'],
    ['/admin/users', 'Thành viên'],
    ['/admin/vip-subscriptions', 'Đơn & Gói VIP'],
    ['/admin/referrals', 'Lượt giới thiệu'],
    ['/admin/referral-commissions', 'Hoa hồng giới thiệu'],
    ['/admin/vip-plans', 'Gói VIP'],
    ['/admin/promo-codes', 'Mã khuyến mãi'],
    ['/admin/flash-campaigns', 'Chiến dịch Flash Boost'],
    ['/admin/missions', 'Nhiệm vụ thành viên'],
    ['/admin/articles', 'Bài viết'],
    [sourcePath, 'Cài đặt admin'],
];

function gate() {
    let resolve;
    const promise = new Promise(callback => { resolve = callback; });
    return { promise, resolve };
}

const history = (page) => page.evaluate(() => ({
    url: window.location.href,
    index: window.navigation?.currentEntry?.index ?? window.history.state?.__shopeeAdminHistoryIndex ?? null,
    key: window.navigation?.currentEntry?.key ?? window.history.state?.alpine?.snapshotIdx ?? null,
    length: window.history.length,
}));
const snapshot = (page) => page.evaluate(() => ({
    heading: document.querySelector('main h1')?.innerText,
    title: document.title,
    selected: Array.from(document.querySelectorAll('.fi-main-sidebar a[aria-current="page"], .fi-main-sidebar .fi-sidebar-item.fi-active a, [data-admin-footer-settings].is-active'))
        .map(el => el.href).sort(),
    focus: document.activeElement instanceof window.HTMLElement
        ? { tag: document.activeElement.tagName, action: document.activeElement.getAttribute('data-admin-action'), id: document.activeElement.id }
        : null,
}));

async function warmHistory(page) {
    await gotoAdmin(page, targetPath);
    await expect(page.locator('h1')).toHaveText('Lệnh rút tiền');
    const target = await history(page);
    for (let i = 0; i < steps.length; i++) {
        const [path, heading] = steps[i];
        await page.evaluate(([path, token]) => {
            document.addEventListener('livewire:navigated', () => { window.__fixtureWarmNavigation = token; }, { once: true });
            window.Livewire.navigate(path);
        }, [path, i + 1]);
        await expect(page).toHaveURL(new RegExp(path + '$'));
        await expect(page.locator('h1')).toHaveText(heading);
        await page.waitForFunction(token => window.__fixtureWarmNavigation === token, i + 1);
        await expect(page.locator('#admin-spa-skeleton-portal')).toHaveCount(0);
    }
    const source = await history(page);
    expect(source.index - target.index).toBe(11);
    expect(source.length - target.length).toBe(11);
    await page.locator('[data-admin-action="font-inc"]').focus();
    await expect(page.locator('[data-admin-action="font-inc"]')).toBeFocused();
    await expect(page.locator('[data-admin-footer-settings]')).toHaveClass(/is-active/);
    return { target, source, old: await snapshot(page) };
}

for (const outcome of ['500', 'timeout', 'success', 'retry']) {
    test(`uncached native Back after eviction: ${outcome} is safe for DOM, URL, history, selection and focus`, async ({ browser }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'Actual cache-eviction acceptance');
        test.setTimeout(120_000);
        const { context, page } = await openAdminContext(browser, { authState: auth.statePath });
        const started = gate();
        const release = gate();
        const settled = gate();
        let requests = 0;
        try {
            const before = await warmHistory(page);
            await page.route('**/admin/withdrawals*', async (route) => {
                if (route.request().method() !== 'GET' || route.request().headers()['x-livewire-navigate'] !== '1') {
                    await route.continue();
                    return;
                }
                requests++;
                if (requests === 1) {
                    started.resolve();
                    try {
                        if (outcome === '500' || outcome === 'retry') {
                            await release.promise;
                            await route.fulfill({ status: 500, contentType: 'text/html', body: 'Server error fixture' });
                        } else {
                            const response = await route.fetch();
                            await release.promise;
                            await route.fulfill({ response });
                        }
                    } catch {
                        // A canceled browser request may correctly reject its late fixture response.
                    } finally {
                        settled.resolve();
                    }
                } else {
                    await route.continue().catch(() => {});
                }
            });
            await page.evaluate(() => window.history.go(-11));
            await started.promise; // actual GET proves Livewire did not restore a cached page
            expect(requests).toBe(1);
            await expect(page.locator('h1')).toHaveText('Cài đặt admin');
            const portal = page.locator('#admin-spa-skeleton-portal');
            await expect(portal).toBeVisible();

            if (outcome === 'success') {
                release.resolve();
                await settled.promise;
                await expect(page).toHaveURL(new RegExp(targetPath + '$'));
                const heading = page.locator('main h1');
                await expect(heading).toHaveText('Lệnh rút tiền');
                await expect(portal).toHaveCount(0);
                await expect(heading).toBeFocused();
                const actual = await history(page);
                expect(actual.index).toBe(before.target.index);
                expect(actual.key).toBe(before.target.key);
                expect(actual.length).toBe(before.source.length);
                await expect(page.locator('.fi-main-sidebar a[href$="/admin/withdrawals"][aria-current="page"]').first()).toBeAttached();
                expect(requests).toBe(1);
                return;
            }

            if (outcome === '500' || outcome === 'retry') release.resolve();
            const error = page.locator('#admin-spa-skeleton-portal[data-admin-skeleton-archetype="error"]');
            await expect(error).toBeVisible({ timeout: outcome === 'timeout' ? 19500 : 9000 });
            if (outcome === 'retry') {
                await error.locator('[data-admin-skel-retry]').click();
                await expect(page).toHaveURL(new RegExp(targetPath + '$'));
                const heading = page.locator('main h1');
                await expect(heading).toHaveText('Lệnh rút tiền');
                await expect(portal).toHaveCount(0);
                await expect(heading).toBeFocused();
                const actual = await history(page);
                expect(actual.index).toBe(before.target.index);
                expect(actual.key).toBe(before.target.key);
                expect(actual.length).toBe(before.source.length);
                expect(requests, 'One fresh GET to the existing native history entry').toBe(2);
                return;
            }
            await error.locator('[data-admin-skel-dismiss]').click();
            await expect(portal).toHaveCount(0);
            await expect(page).toHaveURL(before.source.url);
            await expect(page.locator('h1')).toHaveText('Cài đặt admin');
            await expect(page.locator('[data-admin-action="font-inc"]')).toBeFocused();
            expect(await history(page), 'Dismiss must restore the existing committed entry, not push/replace the target').toEqual(before.source);
            expect(await snapshot(page)).toEqual(before.old);

            // The late success in the timeout case cannot commit after Close.
            release.resolve();
            await settled.promise;
            await page.evaluate(() => new Promise(resolve => window.requestAnimationFrame(() => window.requestAnimationFrame(resolve))));
            expect(await history(page)).toEqual(before.source);
            expect(await snapshot(page)).toEqual(before.old);
            expect(requests, 'No implicit duplicate GET or late commit').toBe(1);
        } finally {
            release.resolve();
            await context.close();
        }
    });
}
