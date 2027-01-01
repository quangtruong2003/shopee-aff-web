import { expect, test } from '@playwright/test';
import { createV2AuthState, openAdminContext, ORIGIN, waitRuntime, logoutAdmin } from './admin-v2-helpers.mjs';

test('native warm admin navigation reuses only neutral feedback and repairs a missing template', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name === 'tablet', 'Desktop and phone navigation contract');
    const isMobile = testInfo.project.name === 'mobile';
    const auth = await createV2AuthState(browser);
    const { context, page } = await openAdminContext(browser, {
        authState: auth.statePath,
        viewport: isMobile ? { width: 390, height: 844 } : { width: 1440, height: 900 },
        isMobile,
        hasTouch: isMobile,
        reducedMotion: 'reduce',
    });
    const portal = page.locator('#admin-navigation-status');
    const template = page.locator('#admin-spa-skeleton-templates');
    const native = page.locator('#nprogress .bar');
    const isNavigation = request => request.method() === 'GET' && request.headers()['x-livewire-navigate'] === '1';
    const navigationResponse = (route) => page.waitForResponse(response => new URL(response.url()).pathname === route && isNavigation(response.request()));
    const gate = () => {
        let release;
        let started;
        const hit = new Promise(resolve => { started = resolve; });
        const hold = new Promise(resolve => { release = resolve; });
        return {
            hit,
            release,
            handler: async route => {
                if (!isNavigation(route.request())) return route.continue();
                started();
                await hold;
                await route.continue();
            },
        };
    };
    const first = gate();
    const fallback = gate();
    try {
        const direct = await page.goto(`${ORIGIN}/admin/import-batches`);
        expect(direct?.status()).toBe(200);
        const directBytes = (await direct.body()).length;
        await waitRuntime(page);
        await expect(page.locator('main .fi-ta-row').first()).toBeVisible();
        const initial = await template.evaluate(el => {
            window.__skeletonReuseTestTemplate = el;
            window.__skeletonReuseTestController = window.__shopeeAdminSkeleton;
            return {
                version: el.dataset.adminSkeletonVersion,
                instance: el.dataset.adminSkeletonInstance,
                archetypes: el.content.children.length,
                shortcutCount: el.content.querySelectorAll('[data-skel-shortcuts] .admin-jump--quick').length,
            };
        });
        expect(initial.version).toMatch(/^[a-f0-9]{64}$/);
        expect(initial.instance).toMatch(/^[a-f0-9]{32}$/);
        expect(initial.archetypes).toBe(2);
        expect(initial.shortcutCount).toBe(0);
        await expect(page.locator('#admin-spa-skeleton-shortcuts')).toHaveCount(0);
        const capability = `${initial.version}:${initial.instance}`;

        await page.route('**/admin/cashback-orders*', first.handler);
        const warmResponse = navigationResponse('/admin/cashback-orders');
        await page.evaluate(() => window.Livewire.navigate('/admin/cashback-orders'));
        await first.hit;
        await expect(portal).toBeVisible();
        await expect(portal.locator('.admin-skel-status')).toHaveCount(1);
        await expect(native).toBeHidden();
        first.release();
        const warm = await warmResponse;
        expect(warm.request().headers()['x-admin-skeleton-capability']).toBe(capability);
        expect(await warm.text()).not.toContain('window.__shopeeAdminSkeletonBound');
        await expect(page).toHaveURL(/\/admin\/cashback-orders$/);
        await expect(page.locator('main .fi-ta-row').first()).toBeVisible();
        await expect(portal).toHaveCount(0);
        await expect(page.locator('[data-admin-skel-locked="true"]')).toHaveCount(0);
        expect(await template.evaluate(el => el === window.__skeletonReuseTestTemplate && window.__shopeeAdminSkeleton === window.__skeletonReuseTestController)).toBe(true);

        const repeatResponse = navigationResponse('/admin/import-batches');
        await page.evaluate(() => window.Livewire.navigate('/admin/import-batches'));
        const repeat = await repeatResponse;
        expect(repeat.request().headers()['x-admin-skeleton-capability']).toBe(capability);
        expect(directBytes, 'No obsolete 36-route registry on cold import').toBeLessThan(700_000);
        expect(directBytes - (await repeat.body()).length).toBeGreaterThan(45_000);
        await expect(page).toHaveURL(/\/admin\/import-batches$/);
        await expect(portal).toHaveCount(0);
        expect(await template.evaluate(el => el === window.__skeletonReuseTestTemplate && el.content.children.length === 2)).toBe(true);

        await page.goBack();
        await expect(page).toHaveURL(/\/admin\/cashback-orders$/);
        await expect(portal).toHaveCount(0);
        await expect(page.locator('[data-admin-skel-locked="true"]')).toHaveCount(0);
        expect(await template.evaluate(el => el.content.children.length)).toBe(2);

        // Intentional fixture corruption: capability must not be sent if the
        // actual template node is missing, and native loading remains usable.
        await template.evaluate(el => el.remove());
        await page.route('**/admin/referrals*', fallback.handler);
        const repairResponse = navigationResponse('/admin/referrals');
        await page.evaluate(() => window.Livewire.navigate('/admin/referrals'));
        await fallback.hit;
        await expect(native).toBeVisible();
        await expect(portal).toHaveCount(0);
        fallback.release();
        const repair = await repairResponse;
        expect(repair.request().headers()['x-admin-skeleton-capability']).toBeUndefined();
        expect(await repair.text()).toContain('window.__shopeeAdminSkeletonBound');
        await expect(page).toHaveURL(/\/admin\/referrals$/);
        await expect(page.locator('main .fi-ta-row').first()).toBeVisible();
        await expect(native).toHaveCount(0);
        const repaired = await template.evaluate(el => ({
            instance: el.dataset.adminSkeletonInstance,
            archetypes: el.content.children.length,
            sameController: window.__shopeeAdminSkeleton === window.__skeletonReuseTestController,
            legacyShortcuts: el.content.querySelectorAll('[data-skel-shortcuts] .admin-jump--quick').length,
        }));
        expect(repaired.instance).not.toBe(initial.instance);
        expect(repaired.archetypes).toBe(2);
        expect(repaired.sameController).toBe(true);
        expect(repaired.legacyShortcuts).toBe(0);

        const refresh = await page.reload();
        expect((await refresh.text())).toContain('window.__shopeeAdminSkeletonBound');
        await waitRuntime(page);
        await expect(template).toHaveCount(1);
        expect(await template.evaluate(el => el.dataset.adminSkeletonInstance)).not.toBe(repaired.instance);

        if (!isMobile) {
            await logoutAdmin(page);
            await expect(template).toHaveCount(0);
            await expect(page.locator('#admin-spa-skeleton-shortcuts')).toHaveCount(0);
            expect(await page.evaluate(() => Boolean(window.__shopeeAdminSkeletonBound))).toBe(false);
        }
    } finally {
        first.release();
        fallback.release();
        await context.close();
        auth.cleanup();
    }
});
