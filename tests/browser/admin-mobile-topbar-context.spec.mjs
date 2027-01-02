import { expect, test } from '@playwright/test';
import { createV2AuthState, ORIGIN, waitRuntime } from './admin-v2-helpers.mjs';

async function openProfile(browser, authState, width, fontSize, fontFamily = 'vn') {
    const context = await browser.newContext({
        storageState: authState,
        viewport: { width, height: width === 320 ? 720 : width === 390 ? 844 : 900 },
        isMobile: width < 500,
        hasTouch: width < 500,
        locale: 'vi-VN',
        reducedMotion: 'reduce',
        colorScheme: 'dark',
    });
    await context.addInitScript(({ fontSize, fontFamily }) => {
        for (const key of Object.keys(localStorage).filter(key => key.startsWith('shopeeAdminPrefs:v1:'))) {
            const state = JSON.parse(localStorage.getItem(key) || '{}');
            state.prefs = { ...state.prefs, fontSize, fontFamily, density: 'standard', mode: 'dark', startPage: 'overview' };
            localStorage.setItem(key, JSON.stringify(state));
        }
    }, { fontSize, fontFamily });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    return { context, page, errors };
}

async function ready(page, path, heading) {
    await page.goto(ORIGIN + path);
    await waitRuntime(page);
    await expect(page.locator('main.fi-main h1').first()).toHaveText(heading);
    await page.waitForFunction(() => Boolean(document.querySelector('.fi-topbar-end .fi-no-database .fi-topbar-database-notifications-btn')));
    await page.evaluate(() => document.fonts.ready);
}

async function topbarMetrics(page) {
    return page.evaluate(() => {
        const bar = document.querySelector('.fi-topbar');
        const crumb = document.querySelector('[data-admin-breadcrumb]');
        const current = crumb.querySelector('.admin-crumb-current');
        const visible = [...current.querySelectorAll('[data-admin-crumb-visual]')].find(node => node.getClientRects().length && window.getComputedStyle(node).display !== 'none') || current;
        const box = element => element.getBoundingClientRect();
        const range = document.createRange();
        range.selectNodeContents(visible);
        const textRects = [...range.getClientRects()].filter(rect => rect.width > 0 && rect.height > 0);
        const currentBox = box(current);
        const barBox = box(bar);
        const controls = [...bar.querySelectorAll('.admin-mobile-menu,.admin-pin-btn,.admin-theme-trigger,.fi-topbar-database-notifications-btn,.fi-user-menu-trigger')]
            .filter(element => element.getClientRects().length && window.getComputedStyle(element).visibility === 'visible')
            .map(element => {
                const rect = box(element);
                const xs = [rect.left + 2, rect.left + rect.width / 2, rect.right - 2];
                const ys = [rect.top + 2, rect.top + rect.height / 2, rect.bottom - 2];
                return {
                    name: element.getAttribute('aria-label'),
                    width: rect.width,
                    height: rect.height,
                    x: rect.x,
                    y: rect.y,
                    hits: xs.flatMap(x => ys.map(y => element.contains(document.elementFromPoint(x, y)))).filter(Boolean).length,
                };
            });
        const overlaps = controls.flatMap((control, index) => controls.slice(index + 1)
            .filter(other => Math.min(control.x + control.width, other.x + other.width) - Math.max(control.x, other.x) > .5
                && Math.min(control.y + control.height, other.y + other.height) - Math.max(control.y, other.y) > .5)
            .map(other => [control.name, other.name]));
        const textFits = textRects.length > 0 && textRects.every(rect => rect.left >= currentBox.left - 1
            && rect.right <= currentBox.right + 1 && rect.top >= barBox.top - 1 && rect.bottom <= barBox.bottom + 1);
        return {
            visibleTitle: visible.textContent.trim().replace(/\s+/g, ' '),
            fullTitle: current.title,
            ariaCurrent: current.getAttribute('aria-current'),
            lines: new Set(textRects.map(rect => Math.round(rect.top))).size,
            textFits,
            controls,
            overlaps,
            barHeight: barBox.height,
            viewport: innerWidth,
            documentWidth: document.documentElement.scrollWidth,
            documentTitle: document.title,
            pinLabel: bar.querySelector('.admin-pin-btn:not([hidden])')?.getAttribute('aria-label') ?? null,
        };
    });
}

async function expectPhoneContext(page, heading) {
    const metrics = await topbarMetrics(page);
    expect(metrics.overlaps, 'native topbar hit targets must not overlap').toEqual([]);
    expect(metrics.controls.every(control => control.width >= 44 && control.height >= 44 && control.hits === 9), JSON.stringify(metrics.controls)).toBe(true);
    expect(metrics.textFits, JSON.stringify(metrics)).toBe(true);
    expect(metrics.lines).toBeGreaterThan(0);
    expect(metrics.lines).toBeLessThanOrEqual(2);
    expect(metrics.barHeight).toBe(52);
    expect(metrics.documentWidth).toBeLessThanOrEqual(metrics.viewport);
    expect(metrics.fullTitle).toBe(heading);
    expect(metrics.ariaCurrent).toBe('page');
    expect(metrics.documentTitle.startsWith(heading)).toBe(true);
    if (metrics.pinLabel) expect(metrics.pinLabel).toContain(heading);
    const snapshot = await page.locator('[data-admin-breadcrumb]').ariaSnapshot();
    expect(snapshot).toContain(heading);
    expect(snapshot.split(heading).length - 1, 'full current title appears once in the accessible name').toBe(1);
    return metrics;
}

const routes = [
    ['/admin/affiliate-accounts/1/edit', 'Chỉnh sửa Tài Khoản Affiliate'],
    ['/admin/shopee-commission-check', 'Kiểm tra hoa hồng'],
    ['/admin/privacy-requests', 'Yêu cầu & Khiếu nại'],
    ['/admin/manage-settings/margin_guardrails', 'Biên lợi nhuận & Ngân sách'],
    ['/admin/manage-settings/promotions_missions', 'Khuyến mãi & Nhiệm vụ'],
];

test('mobile topbar keeps native targets separated and exposes the meaningful current title at 390 and 320', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Exact phone profiles are exercised explicitly.');
    const auth = await createV2AuthState(browser);
    try {
        for (const [width, fontSize] of [[390, 15], [320, 20]]) {
            const profile = await openProfile(browser, auth.statePath, width, fontSize);
            try {
                for (const [path, heading] of routes) {
                    await ready(profile.page, path, heading);
                    const metrics = await expectPhoneContext(profile.page, heading);
                    if (width === 390) expect(metrics.visibleTitle).toBe(heading);
                    if (width === 320 && path.endsWith('commission-check')) expect(metrics.visibleTitle).toMatch(/^(Kiểm tra|Tra) hoa hồng$/);
                    if (width === 320 && path.endsWith('privacy-requests')) expect(metrics.visibleTitle.toLowerCase()).toMatch(/yêu cầu.*khiếu nại/);
                }
                expect(profile.errors).toEqual([]);
            } finally {
                await profile.context.close();
            }
        }
    } finally {
        auth.cleanup();
    }
});

test('mobile breadcrumb follows native SPA navigation, back/forward and resize without changing keyboard order or focus', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Exact mobile navigation and resize exercised explicitly.');
    const auth = await createV2AuthState(browser);
    const profile = await openProfile(browser, auth.statePath, 320, 20);
    const { page } = profile;
    try {
        const inspector = routes[1];
        const privacy = routes[2];
        await ready(page, inspector[0], inspector[1]);
        const initial = await expectPhoneContext(page, inspector[1]);
        const menu = page.locator('.admin-mobile-menu');
        const pin = page.locator('.admin-pin-btn:not([hidden])');
        const theme = page.locator('.admin-theme-trigger');
        const notifications = page.locator('.fi-topbar-database-notifications-btn');
        const user = page.locator('.fi-topbar .fi-user-menu-trigger');
        await menu.focus();
        for (const next of [pin, theme, notifications, user]) {
            await page.keyboard.press('Tab');
            await expect(next).toBeFocused();
        }
        await theme.focus();
        await theme.press('Enter');
        await expect(page.locator('#admin-theme-menu')).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(page.locator('#admin-theme-menu')).not.toBeVisible();
        await expect(theme).toBeFocused();

        await menu.focus();
        await menu.press('Enter');
        const drawer = page.locator('.fi-main-sidebar');
        await expect(drawer).toHaveClass(/fi-sidebar-open/);
        await page.keyboard.press('Escape');
        await expect(drawer).not.toHaveClass(/fi-sidebar-open/);
        await expect(menu).toBeFocused();

        await page.setViewportSize({ width: 390, height: 844 });
        await expect.poll(async () => (await topbarMetrics(page)).visibleTitle).toBe(inspector[1]);
        await expectPhoneContext(page, inspector[1]);
        await page.setViewportSize({ width: 320, height: 720 });
        await expect.poll(async () => (await topbarMetrics(page)).visibleTitle).toBe(initial.visibleTitle);

        const documentMarker = await page.evaluate(() => {
            window.__topbarTestDocument = String(Math.random());
            return window.__topbarTestDocument;
        });
        await menu.focus();
        await menu.press('Enter');
        const privacyLink = drawer.locator('a.fi-sidebar-item-btn[href$="/privacy-requests"]');
        await expect(privacyLink).toHaveCount(1);
        if (!await privacyLink.isVisible()) {
            const group = privacyLink.locator('xpath=ancestor::*[contains(concat(" ", normalize-space(@class), " "), " fi-sidebar-group ")][1]');
            await group.locator('.fi-sidebar-group-btn').click();
        }
        await expect(privacyLink).toBeVisible();
        await expect(drawer.locator('a.fi-sidebar-item-btn[href$="/privacy-requests"]:visible')).toHaveCount(1);
        await privacyLink.click();
        await page.waitForURL(url => url.pathname === privacy[0]);
        await expect(page.locator('main.fi-main h1').first()).toHaveText(privacy[1]);
        await expect.poll(async () => (await topbarMetrics(page)).fullTitle).toBe(privacy[1]);
        await expectPhoneContext(page, privacy[1]);
        expect(await page.evaluate(() => window.__topbarTestDocument)).toBe(documentMarker);

        await page.goBack();
        await expect(page.locator('main.fi-main h1').first()).toHaveText(inspector[1]);
        await expect.poll(async () => (await topbarMetrics(page)).fullTitle).toBe(inspector[1]);
        await expectPhoneContext(page, inspector[1]);
        await page.goForward();
        await expect(page.locator('main.fi-main h1').first()).toHaveText(privacy[1]);
        await expect.poll(async () => (await topbarMetrics(page)).fullTitle).toBe(privacy[1]);
        await expectPhoneContext(page, privacy[1]);
        expect(profile.errors).toEqual([]);
    } finally {
        await profile.context.close();
        auth.cleanup();
    }
});
