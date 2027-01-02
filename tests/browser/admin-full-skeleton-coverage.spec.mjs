import { expect, test } from '@playwright/test';
import { createV2AuthState, gotoAdmin, openAdminContext, ORIGIN, waitRuntime } from './admin-v2-helpers.mjs';

let auth;
test.beforeAll(async ({ browser }) => { auth = await createV2AuthState(browser); });
test.afterAll(() => auth?.cleanup());

function heldNavigation(page, targetPath) {
    const pattern = url => url.origin === ORIGIN && url.pathname === targetPath;
    let release;
    const gate = new Promise(resolve => { release = resolve; });
    let markHit;
    const hit = new Promise(resolve => { markHit = resolve; });
    let finish;
    const completed = new Promise(resolve => { finish = resolve; });
    let requests = 0;
    let intercept = false;
    const handler = async route => {
        const request = route.request();
        if (request.method() !== 'GET' || request.headers()['x-livewire-navigate'] !== '1') return route.fallback();
        requests += 1;
        if (intercept) return route.fallback();
        intercept = true;
        try {
            const response = await route.fetch({ maxRedirects: 0, timeout: 15_000 });
            markHit(response.status());
            await gate;
            await route.fulfill({ response });
        } finally {
            finish();
        }
    };
    return {
        start: async () => page.route(pattern, handler),
        hit,
        requests: () => requests,
        release,
        completed,
        async cleanup() {
            release();
            if (intercept) await completed;
            await page.unroute(pattern, handler).catch(() => {});
        },
    };
}

test('full skeleton coverage: sidebar registry refs drive table and settings overlays', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop coverage audit');
    const { context, page, errors } = await openAdminContext(browser, { authState: auth.statePath });
    try {
        // A compact sidebar reference resolves the real table geometry from the
        // shared per-document registry without leaking fixture records.
        await gotoAdmin(page, '/admin');
        let held = heldNavigation(page, '/admin/cashback-orders');
        await held.start();
        await page.evaluate(() => window.Livewire.navigate('/admin/cashback-orders'));
        expect(await held.hit, 'authorized destination GET').toBe(200);
        const frame = page.locator('#admin-navigation-status');
        await expect(frame).toBeVisible();
        await expect(frame).toHaveAttribute('data-admin-skeleton-archetype', 'table');
        const shape = frame.locator('[data-admin-loading-shape="table"]');
        await expect(shape).toBeVisible();
        await expect(shape).toHaveAttribute('aria-hidden', 'true');
        await expect(shape.locator('.admin-loading-table-tabs .fi-tabs-item')).toHaveCount(4);
        const firstRow = shape.locator('.admin-loading-table tbody > .fi-ta-row').first();
        // Fourteen optional columns are hidden by default, leaving eight visible
        // data tracks plus the native row-action envelope.
        await expect(firstRow.locator('td[data-admin-loading-track]')).toHaveCount(8);
        await expect(firstRow.locator('td.admin-loading-table-action-cell')).toHaveCount(1);
        await expect(shape.locator('a,button,input,select,textarea,[tabindex]')).toHaveCount(0);
        await expect(frame.getByRole('status')).toHaveCount(1);
        const pendingHtml = await frame.innerHTML();
        for (const leaked of ['V2-MULTI', 'browser-desktop@example.test', '17335480149', 'https://s.shopee.vn', 'Tai nghe']) {
            expect(pendingHtml).not.toContain(leaked);
        }
        held.release();
        await held.completed;
        await expect(page).toHaveURL(new RegExp('/admin/cashback-orders$'));
        await waitRuntime(page);
        await expect(page.locator('main .fi-ta[data-admin-loading-ready="table"][data-admin-loading-owner="cashback-orders"]')).toBeVisible();
        await expect(frame).toHaveCount(0);
        expect(held.requests()).toBe(1);
        await held.cleanup();

        // The row URL owns the real edit/infolist schema projection.
        await gotoAdmin(page, '/admin/users');
        const editHref = await page.locator('main a[href*="/admin/users/"][href$="/edit"]').first().getAttribute('href');
        expect(editHref).toBeTruthy();
        const editPath = new URL(editHref, ORIGIN).pathname;
        held = heldNavigation(page, editPath);
        await held.start();
        await page.evaluate(href => window.Livewire.navigate(href), editHref);
        expect(await held.hit).toBe(200);
        const editShape = page.locator('#admin-navigation-status [data-admin-loading-shape="schema"]');
        await expect(editShape).toBeVisible();
        await expect(editShape).toHaveAttribute('data-admin-loading-schema-purpose', 'edit');
        await expect(editShape).toHaveClass(/admin-member-context-grid/);
        await expect(editShape.locator('input,button,select,textarea,a[href]')).toHaveCount(0);
        const editHtml = await editShape.innerHTML();
        expect(editHtml).not.toContain('123400001234');
        held.release();
        await held.completed;
        await expect(page).toHaveURL(new RegExp(editPath.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '$'));
        await waitRuntime(page);
        const readySchema = page.locator('[data-admin-loading-ready="schema"]');
        await expect(readySchema).toBeVisible();
        await expect(readySchema).toHaveClass(/admin-member-context-grid/);
        await expect(page.locator('#admin-navigation-status')).toHaveCount(0);
        expect(held.requests()).toBe(1);
        await held.cleanup();

        // Newly covered settings sections retain authored headings and native
        // structural slots while their real document is in flight.
        await gotoAdmin(page, '/admin/manage-settings/general');
        for (const section of ['shopee', 'referral']) {
            held = heldNavigation(page, '/admin/manage-settings/' + section);
            await held.start();
            await page.evaluate(path => window.Livewire.navigate(path), '/admin/manage-settings/' + section);
            expect(await held.hit).toBe(200);
            const settingsShape = page.locator('#admin-navigation-status [data-admin-loading-shape="settings"]');
            await expect(settingsShape).toBeVisible();
            await expect(page.locator('#admin-navigation-status')).toHaveAttribute('data-admin-skeleton-scope', 'settings-pane');
            await expect(settingsShape.locator('.shopee-admin-settings__status')).toHaveCount(1);
            const pendingHeadings = await settingsShape.locator('.fi-section-header-heading').allTextContents();
            expect(pendingHeadings.length).toBeGreaterThan(0);
            if (section === 'shopee') {
                await expect(settingsShape.locator('.admin-loading-repeater')).toHaveCount(1);
                await expect(settingsShape.locator('.fi-collapsed')).toHaveCount(1);
                expect(await settingsShape.innerHTML()).not.toContain('fixture-shopee-data-api-key');
            } else {
                await expect(settingsShape.locator('.admin-loading-fieldset')).toHaveCount(4);
            }
            held.release();
            await held.completed;
            await expect(page).toHaveURL(new RegExp('/admin/manage-settings/' + section + '$'));
            await waitRuntime(page);
            const ready = page.locator('form[data-admin-loading-ready="settings"]');
            await expect(ready).toBeVisible();
            const readyHeadings = await ready.locator('.fi-section-header-heading').allTextContents();
            expect(pendingHeadings.map(value => value.trim())).toEqual(readyHeadings.map(value => value.trim()));
            await expect(page.locator('#admin-navigation-status')).toHaveCount(0);
            await held.cleanup();
        }
        expect(errors.filter(error => error.startsWith('pageerror:'))).toEqual([]);
    } finally {
        await context.close();
    }
});
