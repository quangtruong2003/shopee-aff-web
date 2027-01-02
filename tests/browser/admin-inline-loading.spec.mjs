import { expect, test } from '@playwright/test';
import { createV2AuthState, gotoAdmin, openAdminContext, waitRuntime } from './admin-v2-helpers.mjs';

let auth;
test.beforeAll(async ({ browser }) => { auth = await createV2AuthState(browser); });
test.afterAll(() => auth?.cleanup());

function gate() {
    let hit, release;
    const started = new Promise(resolve => { hit = resolve; });
    const held = new Promise(resolve => { release = resolve; });
    return { started, release, hold: async route => { hit(); await held; await route.continue().catch(() => {}); } };
}

test('cold navigation uses real content landmark and never a destination proxy', async ({ browser }) => {
    const { context, page } = await openAdminContext(browser, { authState: auth.statePath });
    const navigation = gate();
    try {
        await gotoAdmin(page, '/admin/withdrawals');
        await expect(page.locator('.fi-ta-row').first()).toBeVisible();
        const current = page.locator('.fi-main-sidebar a[href*="/admin/withdrawals"][aria-current="page"]');
        const committedCount = await current.count();
        expect(committedCount).toBeGreaterThan(0);
        await page.route('**/admin/referrals*', route => route.request().headers()['x-livewire-navigate'] === '1' ? navigation.hold(route) : route.continue());
        await page.evaluate(() => window.Livewire.navigate('/admin/referrals'));
        await navigation.started;
        const status = page.locator('main#fi-main-content #admin-navigation-status');
        await expect(status).toBeVisible({ timeout: 4_000 });
        await expect(status.getByRole('status')).toContainText('Lượt giới thiệu');
        await expect(page.locator('#admin-spa-skeleton-portal')).toHaveCount(0);
        await expect(page.locator('main > .fi-page')).toBeHidden();
        await expect(page.locator('main > .fi-page')).toHaveAttribute('inert', '');
        await expect(current).toHaveCount(committedCount);
        await expect(page.locator('.fi-main-sidebar a[href*="/admin/referrals"][aria-current="page"]')).toHaveCount(0);
        expect(await status.evaluate(el => window.getComputedStyle(el).position)).not.toMatch(/fixed|absolute/);
        await expect(page.locator('#nprogress .bar')).toBeHidden();
        navigation.release();
        await expect(page).toHaveURL(/\/admin\/referrals$/);
        await expect(page.locator('main > .fi-page')).toBeVisible();
        await expect(page.locator('#admin-navigation-status')).toHaveCount(0);
        await expect(page.locator('[data-admin-skel-locked]')).toHaveCount(0);
        await page.goBack();
        await expect(page).toHaveURL(/\/admin\/withdrawals/);
        await expect(page.locator('.fi-ta-row').first()).toBeVisible();
        await expect(page.locator('[data-admin-skel-locked]')).toHaveCount(0);
    } finally { navigation.release(); await context.close(); }
});

test('inline cancellation and authorization errors never expose a fabricated or expired destination', async ({ browser }) => {
    const { context, page } = await openAdminContext(browser, { authState: auth.statePath });
    const navigation = gate();
    try {
        await gotoAdmin(page, '/admin/withdrawals');
        const oldPage = page.locator('main > .fi-page');
        const status = page.locator('#admin-navigation-status');
        await page.route('**/admin/referrals*', route => route.request().headers()['x-livewire-navigate'] === '1' ? navigation.hold(route) : route.continue());
        await page.evaluate(() => window.Livewire.navigate('/admin/referrals'));
        await navigation.started;
        await expect(status).toBeVisible();
        await expect(oldPage).toBeHidden();
        await status.getByRole('button', { name: 'Dừng' }).click();
        await expect(oldPage).toBeVisible();
        await expect(status).toHaveCount(0);
        navigation.release();
        await expect(page).toHaveURL(/\/admin\/withdrawals/);

        // Real target-only denial: the fixture lacks a console grant or the
        // required Origin. This endpoint never generates a grant for this GET.
        const deniedResponse = page.waitForResponse(response => new URL(response.url()).pathname === '/admin/shopee-worker-console/authorize');
        await page.evaluate(() => window.Livewire.navigate('/admin/shopee-worker-console/authorize'));
        const denied = await deniedResponse;
        expect(denied.status()).toBe(403);
        expect(denied.headers()['x-shopee-console-grant']).toBeUndefined();
        await expect(status.getByRole('alert')).toContainText('Không có quyền truy cập trang này');
        await expect(status).not.toContainText('shopee-worker-console/authorize');
        await expect(oldPage).toBeHidden();
        await expect(page.locator('html')).toHaveAttribute('data-admin-auth-quarantine', 'true');
        await expect(page.locator('.fi-main-sidebar')).toHaveAttribute('inert', '');
        await expect(page.locator('.fi-main-sidebar')).toHaveCSS('opacity', '0');
        await page.keyboard.press('Control+k');
        await page.evaluate(() => window.__adminOpenPalette?.());
        await expect(page.locator('dialog.admin-command-dialog[open]')).toHaveCount(0);
        const currentInstance = await page.locator('#admin-spa-skeleton-templates').getAttribute('data-admin-skeleton-instance');
        const verifiedSource = page.waitForResponse(response => new URL(response.url()).pathname === '/admin/withdrawals'
            && response.request().isNavigationRequest() && !response.request().headers()['x-livewire-navigate']);
        await status.getByRole('button', { name: 'Đóng' }).click();
        expect((await verifiedSource).status()).toBe(200);
        await expect(oldPage).toBeVisible();
        await expect(page.locator('html')).not.toHaveAttribute('data-admin-auth-quarantine', 'true');
        await expect(page.locator('#admin-spa-skeleton-templates')).not.toHaveAttribute('data-admin-skeleton-instance', currentInstance);
        await waitRuntime(page);

        await page.route('**/admin/unknown-audit-record', async route => {
            if (route.request().headers()['x-livewire-navigate'] !== '1') return route.continue();
            await route.fulfill({ status: 401, contentType: 'text/html', body: 'Expired' });
        });
        await page.evaluate(() => window.Livewire.navigate('/admin/unknown-audit-record'));
        await expect(status.getByRole('alert')).toContainText('Phiên đăng nhập quản trị đã hết hạn');
        await expect(status.getByRole('button', { name: 'Đăng nhập lại' })).toBeVisible();
        await expect(page.locator('.fi-main-sidebar')).toHaveAttribute('inert', '');
        await expect(page.locator('.fi-main-sidebar')).toHaveCSS('opacity', '0');
        await expect(status.locator('[data-admin-skel-dismiss]')).toBeHidden();
        await page.keyboard.press('Escape');
        await expect(oldPage).toBeHidden();
        await expect(status).toBeVisible();
        await page.route('**/admin/login', route => route.fulfill({ status: 200, contentType: 'text/html', body: '<!doctype html><h1>Fixture login required</h1>' }));
        const login = page.waitForResponse(response => new URL(response.url()).pathname === '/admin/login' && response.request().isNavigationRequest());
        await status.getByRole('button', { name: 'Đăng nhập lại' }).click();
        expect((await login).status()).toBe(200);
        await expect(page.getByRole('heading', { name: 'Fixture login required' })).toBeVisible();
        await expect(page.locator('.fi-ta-row')).toHaveCount(0);
    } finally { navigation.release(); await context.close(); }
});

test('denied source revalidation cannot reveal the previously authorized rows', async ({ browser }) => {
    const { context, page } = await openAdminContext(browser, { authState: auth.statePath });
    try {
        await gotoAdmin(page, '/admin/users');
        await expect(page.locator('.fi-ta-row').first()).toBeVisible();
        await page.route('**/admin/referrals', async route => {
            if (route.request().headers()['x-livewire-navigate'] === '1') {
                await route.fulfill({ status: 403, contentType: 'text/html', body: 'Forbidden destination fixture' });
                return;
            }
            await route.continue();
        });
        // The native command dialog must leave the top layer even if a denied
        // navigation occurs while it is still open.
        await page.keyboard.press('Control+k');
        await expect(page.locator('dialog.admin-command-dialog[open]')).toBeVisible();
        await page.evaluate(() => window.Livewire.navigate('/admin/referrals'));
        const status = page.locator('#admin-navigation-status');
        await expect(status.getByRole('alert')).toContainText('Không có quyền truy cập trang này');
        await expect(page.locator('dialog.admin-command-dialog[open]')).toHaveCount(0);
        await expect(status.getByRole('button', { name: 'Thử lại' })).toBeFocused();
        // The source may now also be denied (role revoked). Simulate only the
        // second server response; do not change any actual user's permissions.
        await page.route('**/admin/users', async route => {
            if (route.request().isNavigationRequest() && !route.request().headers()['x-livewire-navigate']) {
                await route.fulfill({ status: 403, contentType: 'text/html', body: '<!doctype html><h1>Fixture source forbidden</h1>' });
                return;
            }
            await route.continue();
        });
        await page.evaluate(() => {
            const remember = () => {
                const old = document.querySelector('main > .fi-page');
                const nav = document.querySelector('.fi-main-sidebar');
                sessionStorage.setItem('wave3b-denied-exit', JSON.stringify({ quarantined: document.documentElement.dataset.adminAuthQuarantine === 'true', hidden: old?.hidden, inert: old?.inert, navInert: nav?.inert }));
            };
            window.addEventListener('beforeunload', remember, { once: true });
            window.addEventListener('pagehide', remember, { once: true });
            window.__shopeeAdminSkeleton.hide();
            window.__shopeeAdminSkeleton.cancelActiveNavigation();
            window.__shopeeAdminSkeleton.showRecovery('/admin/users', 'Late unrelated fixture error');
        });
        await expect(page.locator('main > .fi-page')).toBeHidden();
        await expect(page.locator('.fi-main-sidebar')).toHaveAttribute('inert', '');
        await expect(status.getByRole('alert')).toContainText('Không có quyền truy cập trang này');
        await status.getByRole('button', { name: 'Đóng' }).click();
        await expect(page.getByRole('heading', { name: 'Fixture source forbidden' })).toBeVisible();
        await expect(page.locator('.fi-ta-row, #admin-navigation-status')).toHaveCount(0);
        const proof = await page.evaluate(() => JSON.parse(sessionStorage.getItem('wave3b-denied-exit')));
        expect(proof).toEqual({ quarantined: true, hidden: true, inert: true, navInert: true });
    } finally { await context.close(); }
});

test('Back after permission denial revalidates the document instead of unlocking a cached SPA snapshot', async ({ browser }) => {
    const { context, page } = await openAdminContext(browser, { authState: auth.statePath });
    try {
        await gotoAdmin(page, '/admin/withdrawals');
        await page.evaluate(() => window.Livewire.navigate('/admin/users'));
        await expect(page).toHaveURL(/\/admin\/users$/);
        await expect(page.locator('.fi-ta-row').first()).toBeVisible();
        await page.route('**/admin/referrals', route => route.request().headers()['x-livewire-navigate'] === '1'
            ? route.fulfill({ status: 403, contentType: 'text/html', body: 'Denied destination fixture' }) : route.continue());
        await page.evaluate(() => window.Livewire.navigate('/admin/referrals'));
        await expect(page.locator('#admin-navigation-status [role=alert]')).toBeVisible();
        await expect(page.locator('main > .fi-page')).toBeHidden();
        const verified = page.waitForResponse(response => new URL(response.url()).pathname === '/admin/withdrawals'
            && response.request().isNavigationRequest() && !response.request().headers()['x-livewire-navigate']);
        await page.evaluate(() => window.history.back());
        expect((await verified).status()).toBe(200);
        await expect(page).toHaveURL(/\/admin\/withdrawals/);
        await expect(page.locator('.fi-ta-row').first()).toBeVisible();
        await expect(page.locator('html')).not.toHaveAttribute('data-admin-auth-quarantine', 'true');
        await expect(page.locator('#admin-navigation-status')).toHaveCount(0);
    } finally { await context.close(); }
});

test('table refresh masks only real data slots and leaves the actual stacked labels and search focused', async ({ browser }) => {
    const { context, page } = await openAdminContext(browser, {
        authState: auth.statePath, viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, colorScheme: 'dark',
    });
    const update = gate();
    try {
        await gotoAdmin(page, '/admin/withdrawals');
        const table = page.locator('.fi-ta-content-ctn');
        const row = page.locator('.fi-ta-row').first();
        await expect(row).toBeVisible();
        const labels = row.locator('.fi-ta-cell-label');
        const before = await labels.allTextContents();
        expect(before.length).toBeGreaterThanOrEqual(8);
        const metrics = await row.boundingBox();
        const search = page.locator('.fi-ta-search-field input[type=search]').first();
        await page.route('**/livewire*/update', route => route.request().method() === 'POST' ? update.hold(route) : route.continue());
        await search.fill('wave3-inline-no-match');
        await update.started;
        await expect(table).toHaveAttribute('data-admin-ta-skel', 'visible', { timeout: 4_000 });
        await expect(page.locator('.admin-ta-skeleton-overlay')).toHaveCount(0);
        await expect(labels.first()).toBeVisible();
        expect(await labels.allTextContents()).toEqual(before);
        await expect(search).toBeFocused();
        await expect(row.locator('.fi-ta-cell-transfer-code .fi-ta-text')).toHaveCSS('color', 'rgba(0, 0, 0, 0)');
        expect(await row.evaluate(el => Boolean(el.closest('[inert]')))).toBe(true);
        const after = await row.boundingBox();
        expect(Math.abs(after.y - metrics.y)).toBeLessThanOrEqual(1);
        expect(Math.abs(after.height - metrics.height)).toBeLessThanOrEqual(1);
        update.release();
        await expect(page.locator('.fi-ta-empty-state')).toBeVisible();
        await expect(table).not.toHaveAttribute('data-admin-ta-skel', 'visible');
        await expect(search).toBeFocused();
    } finally { update.release(); await context.close(); }
});

test('mobile header releases logo space while drawer keeps the authorized home', async ({ browser }) => {
    const { context, page } = await openAdminContext(browser, {
        authState: auth.statePath, viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true,
    });
    try {
        await gotoAdmin(page, '/admin/withdrawals');
        const brand = page.locator('.fi-topbar .admin-brand-box');
        await expect(brand).toBeHidden();
        const menu = page.locator('.admin-mobile-menu');
        const box = await menu.boundingBox();
        expect(box.x).toBeLessThanOrEqual(12);
        expect(box.width).toBeGreaterThanOrEqual(44);
        expect(box.height).toBeGreaterThanOrEqual(44);
        await menu.click();
        const drawerBrand = page.locator('.admin-drawer-head .admin-drawer-brand');
        await expect(drawerBrand).toBeVisible();
        await expect(drawerBrand).toHaveAttribute('href', /\/admin\/?$/);
        // Visibility alone can precede the native slide-in and overlay hit-test readiness.
        // Require the settled drawer below the header and every interior hit point.
        await expect.poll(() => drawerBrand.evaluate(el => {
            const box = el.getBoundingClientRect();
            const topbar = document.querySelector('.fi-topbar-ctn').getBoundingClientRect();
            if (box.top < topbar.bottom || box.width <= 12 || box.height <= 12) return 0;
            // Inset by the brand's 6px corner radius; include the original centre hit.
            const xs = [box.left + 6, box.left + box.width / 2, box.right - 6];
            const ys = [box.top + 6, box.top + box.height / 2, box.bottom - 6];
            return xs.flatMap(x => ys.map(y => el.contains(document.elementFromPoint(x, y)))).filter(Boolean).length;
        }), { timeout: 2000 }).toBe(9);
        await drawerBrand.click();
        await expect(page).toHaveURL(/\/admin\/?$/);
    } finally { await context.close(); }
});
