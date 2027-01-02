import { expect, test } from '@playwright/test';
import { ORIGIN, createV2AuthState, gotoAdmin, openAdminContext, waitRuntime } from './admin-v2-helpers.mjs';

let auth;

test.beforeAll(async ({ browser }) => {
    auth = await createV2AuthState(browser);
});

test.afterAll(() => auth?.cleanup());

async function holdOverviewDestination(page) {
    const pattern = url => url.origin === ORIGIN && url.pathname === '/admin';
    let release;
    let observe;
    const hit = new Promise(resolve => { observe = resolve; });
    const gate = new Promise(resolve => { release = resolve; });
    let requests = 0;
    let held = false;
    const handler = async route => {
        const request = route.request();
        if (request.method() !== 'GET' || request.headers()['x-livewire-navigate'] !== '1') {
            return route.fallback();
        }
        requests += 1;
        if (held) return route.fallback();
        held = true;
        const response = await route.fetch({ maxRedirects: 0, timeout: 15_000 });
        observe(response.status());
        await gate;
        await route.fulfill({ response });
    };
    await page.route(pattern, handler);
    return {
        hit,
        release,
        requests: () => requests,
        unroute: () => page.unroute(pattern, handler).catch(() => {}),
    };
}

async function inspectOverviewSkeleton(page) {
    const frame = page.locator('#admin-navigation-status');
    await expect(frame).toBeVisible();
    await expect(frame).toHaveAttribute('data-admin-skeleton-scope', 'main');
    await expect(frame).toHaveAttribute('data-admin-skeleton-archetype', 'overview');

    const shape = frame.locator('[data-admin-loading-shape="overview"]');
    await expect(shape).toBeVisible();
    await expect(shape).toHaveAttribute('aria-hidden', 'true');
    expect(await shape.evaluate(node => node.inert)).toBe(true);
    await expect(shape.locator('a,button,input,select,textarea,[tabindex]')).toHaveCount(0);
    await expect(frame.locator('[role="status"]')).toHaveCount(1);
    await expect(frame.locator('.admin-nav-wait-dot')).toHaveCount(0);

    await expect(shape.locator('.admin-overview .admin-ov-cols')).toBeVisible();
    await expect(shape.locator('.admin-ov-main')).toBeVisible();
    await expect(shape.locator('aside.admin-rail')).toBeVisible();
    await expect(shape.locator('.admin-page-head .admin-page-title .admin-loading-bar')).toHaveCount(1);
    await expect(shape.locator('.admin-skel-notice-slot')).toHaveCount(1);
    await expect(shape.locator('.admin-work-section .admin-tasks .admin-task--hdr')).toHaveCount(1);
    await expect(shape.locator('.admin-work-section .admin-task.admin-loading-overview-task')).toHaveCount(7);
    await expect(shape.locator('.admin-work-section .admin-morelist')).toHaveCount(1);
    await expect(shape.locator('.admin-report .admin-period-segment .admin-seg-btn')).toHaveCount(4);
    await expect(shape.locator('.admin-report .admin-plotbox')).toHaveCount(2);
    await expect(shape.locator('.admin-report .admin-loading-overview-chart')).toHaveCount(2);
    await expect(shape.locator('.admin-report .admin-profitbox')).toHaveCount(1);
    await expect(shape.locator('aside.admin-rail > section')).toHaveCount(4);
    await expect(shape.locator('aside.admin-rail .admin-rail-stat')).toHaveCount(9);
    await expect(shape.locator('aside.admin-rail .admin-jump--quick')).toHaveCount(5);
    await expect.poll(() => shape.locator('.admin-shimmer').evaluateAll(nodes => nodes.filter(node => {
        const rect = node.getBoundingClientRect();
        return rect.width > 0 && rect.height > 0;
    }).length)).toBeGreaterThan(20);

    const pendingHtml = await frame.innerHTML();
    for (const leaked of ['WD-FIX-001', 'V2VIP001', '17335480149', 'browser-desktop@example.test', 'https://s.shopee.vn']) {
        expect(pendingHtml).not.toContain(leaked);
    }
    return shape;
}

async function landmarkBoxes(scope) {
    const box = async selector => {
        const locator = scope.locator(selector).first();
        const rect = await locator.boundingBox();
        expect(rect, `Missing landmark ${selector}`).toBeTruthy();
        return rect;
    };
    return {
        cols: await box('.admin-ov-cols'),
        main: await box('.admin-ov-main'),
        work: await box('.admin-work-section'),
        report: await box('.admin-report'),
        rail: await box('aside.admin-rail'),
    };
}

test('navigating to overview shows the native dashboard skeleton before the real page', async ({ browser }, info) => {
    const mobile = info.project.name === 'mobile';
    const tablet = info.project.name === 'tablet';
    const { context, page, errors } = await openAdminContext(browser, {
        authState: auth.statePath,
        viewport: mobile ? { width: 390, height: 844 } : tablet ? { width: 820, height: 1024 } : { width: 1440, height: 900 },
        isMobile: mobile,
        hasTouch: mobile || tablet,
        colorScheme: mobile ? 'dark' : 'light',
    });
    const held = await holdOverviewDestination(page);
    try {
        await gotoAdmin(page, '/admin/users');
        await expect(page.locator('.fi-ta-row').first()).toBeVisible({ timeout: 15_000 });

        const navReference = page.locator('.fi-main-sidebar [data-admin-loading-region-ref="/admin"]');
        await expect(navReference).toHaveCount(1);
        await expect(navReference.locator('a[href$="/admin"]')).toHaveCount(1);
        const overviewLink = navReference.locator('a[href$="/admin"]').first();
        if (info.project.name !== 'desktop') {
            const toggle = page.locator('button[data-admin-action="open-sidebar"]:visible').first();
            if (await toggle.count()) {
                await toggle.click();
                await expect(page.locator('.admin-drawer-backdrop')).toBeVisible();
            }
        }
        await expect(overviewLink).toBeVisible();
        await overviewLink.click();
        expect(await held.hit, 'authorized overview destination GET').toBe(200);

        const shape = await inspectOverviewSkeleton(page);
        const pending = await landmarkBoxes(shape);
        const pendingShot = info.outputPath('overview-skeleton-pending-' + info.project.name + '.png');
        await page.screenshot({ path: pendingShot, fullPage: true });
        await info.attach('overview-skeleton-pending', { path: pendingShot, contentType: 'image/png' });
        await expect(page).toHaveURL(/\/admin\/users$/);

        held.release();
        await expect(page).toHaveURL(/\/admin$/);
        await waitRuntime(page);
        await expect(page.locator('#admin-navigation-status')).toHaveCount(0);
        const ready = page.locator('[data-admin-page="overview"]');
        await expect(ready).toBeVisible();
        await expect(ready.locator('.admin-page-title')).toHaveText('Tổng quan vận hành');
        const readyShot = info.outputPath('overview-ready-' + info.project.name + '.png');
        await page.screenshot({ path: readyShot, fullPage: true });
        await info.attach('overview-ready', { path: readyShot, contentType: 'image/png' });
        const actual = await landmarkBoxes(ready);

        expect(Math.abs(pending.main.x - actual.main.x)).toBeLessThanOrEqual(4);
        expect(Math.abs(pending.main.width - actual.main.width)).toBeLessThanOrEqual(4);
        expect(Math.abs(pending.rail.x - actual.rail.x)).toBeLessThanOrEqual(4);
        expect(Math.abs(pending.rail.width - actual.rail.width)).toBeLessThanOrEqual(4);
        expect(Math.abs(pending.cols.width - actual.cols.width)).toBeLessThanOrEqual(4);
        expect(Math.abs(pending.work.width - actual.work.width)).toBeLessThanOrEqual(4);
        expect(Math.abs(pending.report.width - actual.report.width)).toBeLessThanOrEqual(4);
        expect(pending.work.height).toBeGreaterThan(220);
        expect(pending.report.height).toBeGreaterThan(320);

        // The dynamic back link owns the overview skeleton reference; returning with
        // a period query still resolves the same overview region.
        await page.goto(`${ORIGIN}/admin?days=14`);
        await waitRuntime(page);
        await expect(page.locator('[data-admin-page="overview"]')).toBeVisible();
        await expect(page.locator('.admin-period-segment button', { hasText: '14 ngày' })).toHaveAttribute('aria-pressed', 'true');
        await page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).first().click();
        await expect(page).toHaveURL(/\/admin\/withdrawals\?tab=pending&from=overview$/);
        await waitRuntime(page);
        const back = page.locator('.admin-back-slot a');
        await expect(back).toBeVisible();
        await expect(back).toHaveAttribute('href', /\/admin\?days=14$/);
        await expect(back).toHaveAttribute('data-admin-loading-region-ref', '/admin');

        const returnHold = await holdOverviewDestination(page);
        try {
            await back.click();
            expect(await returnHold.hit, 'authorized overview return GET').toBe(200);
            await inspectOverviewSkeleton(page);
            await expect(page).toHaveURL(/\/admin\/withdrawals\?tab=pending&from=overview$/);
            returnHold.release();
            await expect(page).toHaveURL(/\/admin\?days=14$/);
            await waitRuntime(page);
        } finally {
            returnHold.release();
            await returnHold.unroute();
        }
        await expect(page.locator('#admin-navigation-status')).toHaveCount(0);
        await expect(page.locator('[data-admin-page="overview"]')).toBeVisible();
        await expect(page.locator('.admin-period-segment button', { hasText: '14 ngày' })).toHaveAttribute('aria-pressed', 'true');
        expect(held.requests()).toBe(1);
        expect(errors.filter(error => error.startsWith('pageerror:'))).toEqual([]);
    } finally {
        held.release();
        await held.unroute();
        await context.close();
    }
});
