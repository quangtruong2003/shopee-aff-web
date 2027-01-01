import { expect, test } from '@playwright/test';
import {
    createV2AuthState,
    gotoAdmin,
    openAdminContext,
    ORIGIN,
} from './admin-v2-helpers.mjs';

let auth;

test.beforeAll(async ({ browser }) => {
    auth = await createV2AuthState(browser);
});

test.afterAll(() => auth?.cleanup());

const settingsControls = async (scope) => {
    const rects = selector => scope.locator(selector).evaluateAll(nodes => nodes.map(node => {
        const { x, y, width, height } = node.getBoundingClientRect();
        return { x, y, width, height };
    }).filter(rect => rect.width && rect.height));
    return {
        commands: await rects('.shopee-admin-settings__tools > .fi-btn'),
        credential: await rects('.admin-credential-field .fi-sc-action > .fi-btn'),
        nextSection: await scope.locator('.fi-section').nth(1).boundingBox(),
    };
};

const cases = [
    {
        name: 'Lệnh rút tiền',
        from: '/admin',
        to: '/admin/withdrawals',
        scope: 'main',
        shape: 'table',
        async open(page, mobile) {
            if (mobile) {
                await page.locator('.fi-topbar-open-sidebar-btn, .admin-topbar-menu-toggle, .fi-topbar .fi-icon-btn[aria-label*="điều hướng"]:visible').filter({ visible: true }).first().click();
            }
            const destination = page.locator('.fi-main-sidebar a[href$="/admin/withdrawals"]:visible').first();
            await destination.click();
        },
    },
    {
        name: 'Cài đặt hệ thống → Telegram',
        from: '/admin/manage-settings/general',
        to: '/admin/manage-settings/telegram',
        scope: 'settings-pane',
        shape: 'settings',
        async open(page, mobile) {
            if (mobile) {
                await page.locator('.fi-page-sub-navigation-dropdown .fi-btn:visible').first().click();
            }
            await page.locator('.fi-page-sub-navigation-dropdown a[href$="/telegram"]:visible, .fi-page-sub-navigation-sidebar a[href$="/telegram"]:visible').first().click();
        },
    },
];

for (const route of cases) {
    test(`R4 shows shared ${route.shape} structure while the authorized destination document is held (${route.name})`, async ({ browser }, testInfo) => {
        const mobile = testInfo.project.name === 'mobile' || testInfo.project.name === 'webkit390';
        const { context, page } = await openAdminContext(browser, {
            authState: auth.statePath,
            viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 900 },
            isMobile: mobile,
            hasTouch: mobile,
            colorScheme: 'dark',
        });
        const pattern = (url) => url.origin === ORIGIN && url.pathname === route.to;
        let markHit;
        let release;
        let finish;
        let intercepted = false;
        const hit = new Promise((resolve) => { markHit = resolve; });
        const held = new Promise((resolve) => { release = resolve; });
        const completed = new Promise((resolve) => { finish = resolve; });
        const handler = async (requestRoute) => {
            const request = requestRoute.request();
            if (intercepted || request.method() !== 'GET' || request.headers()['x-livewire-navigate'] !== '1') {
                return requestRoute.fallback();
            }
            intercepted = true;
            try {
                const response = await requestRoute.fetch({ maxRedirects: 0, timeout: 15_000 });
                markHit(response.status());
                await held;
                await requestRoute.fulfill({ response });
            } finally {
                finish();
            }
        };
        try {
            await gotoAdmin(page, route.from);
            await testInfo.attach('before-navigation', { body: await page.screenshot(), contentType: 'image/png' });
            if (route.scope === 'main') {
                // The dashboard's real task is available even when the sidebar is collapsed.
                const task = page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).first();
                if (await task.isVisible()) {
                    await page.route(pattern, handler);
                    await task.click();
                } else {
                    await page.route(pattern, handler);
                    await route.open(page, mobile);
                }
            } else {
                await page.route(pattern, handler);
                await route.open(page, mobile);
            }

            expect(await hit, 'fixture must authorize the real destination GET').toBe(200);
            const frame = page.locator('#admin-navigation-status');
            await expect(frame).toBeVisible({ timeout: 4_000 });
            await expect(frame).toHaveAttribute('data-admin-skeleton-scope', route.scope);
            await expect(frame).toHaveAttribute('data-admin-skeleton-archetype', route.shape, { timeout: 1_000 });
            const structure = frame.locator(`[data-admin-loading-shape="${route.shape}"]`);
            await expect(structure).toBeVisible();
            await expect(structure).toHaveAttribute('aria-hidden', 'true');
            await expect(structure.locator('a,button,input,select,textarea,[tabindex]')).toHaveCount(0);
            await expect(frame.locator('[role=status]')).toHaveCount(1);
            const announcement = frame.locator('[role=status]');
            await expect(announcement).toHaveClass(/fi-sr-only/);
            await expect(announcement).toHaveCSS('position', 'absolute');
            await expect(announcement).toHaveCSS('width', '1px');
            await expect(announcement).toHaveCSS('height', '1px');
            await expect(announcement).not.toHaveCSS('display', 'none');
            await expect(frame.locator('.admin-nav-wait-dot')).toHaveCount(0);
            if (mobile && route.shape === 'table') {
                const firstRow = structure.locator('.admin-loading-table tbody .fi-ta-row').first();
                const sortValue = structure.locator('.fi-ta-table-stacked-sorting .admin-loading-sort-value > .admin-loading-bar');
                await expect(sortValue).toBeVisible();
                const sortValueBox = await sortValue.boundingBox();
                expect(sortValueBox?.width, 'native sorter needs a visible passive value slot').toBeGreaterThan(32);
                const labelWidths = await firstRow.locator('.fi-ta-cell-label .admin-loading-bar').evaluateAll((bars) =>
                    bars.map((bar) => bar.getBoundingClientRect().width));
                expect(Math.max(...labelWidths) - Math.min(...labelWidths), 'bars follow intrinsic real label widths').toBeGreaterThan(12);
                await expect(firstRow.locator('.fi-ta-text-item-description')).toHaveCount(1);
            }
            await expect(page).toHaveURL((url) => url.origin === ORIGIN && url.pathname === route.from);
            const cancelRect = await frame.getByRole('button', { name: 'Dừng', exact: true }).boundingBox();
            expect(cancelRect?.height).toBeGreaterThanOrEqual(44);
            expect(cancelRect.y + cancelRect.height).toBeLessThan(mobile ? 844 : 900);
            const pending = await frame.boundingBox();
            const pendingCommands = route.shape === 'settings' ? await settingsControls(structure) : null;
            const firstPending = await structure.locator(route.shape === 'table'
                ? '.admin-loading-table' : '.admin-loading-field-section').first().boundingBox();
            const pendingNativeLandmarks = route.shape === 'table' ? {
                header: await structure.locator(mobile
                    ? 'thead > .fi-ta-table-stacked-header-row'
                    : 'thead > tr:not(.fi-ta-table-stacked-header-row)').first().boundingBox(),
                record: await structure.locator('tbody .fi-ta-row').first().boundingBox(),
                copyValue: await structure.locator('tbody .fi-ta-row').first().locator('[data-admin-loading-variant="copy"] .fi-ta-cell-content').boundingBox(),
            } : {
                header: await structure.locator('.fi-section-header').first().boundingBox(),
                content: await structure.locator('.fi-section-content-ctn').first().boundingBox(),
                input: await structure.locator('.fi-fo-field .fi-input-wrp').first().boundingBox(),
                secondInput: await structure.locator('.fi-fo-field .fi-input-wrp').nth(1).boundingBox(),
                control: await structure.locator('.shopee-admin-settings__tools > .fi-btn').first().boundingBox(),
            };
            await testInfo.attach('holding-real-document', { body: await page.screenshot(), contentType: 'image/png' });

            release();
            await expect(page).toHaveURL((url) => url.origin === ORIGIN && url.pathname === route.to);
            await expect(frame).toHaveCount(0);
            const ready = page.locator(route.scope === 'main' ? '.fi-main > .fi-page' : '.fi-page-has-sub-navigation .fi-page-content').first();
            await expect(ready.locator(`[data-admin-loading-ready="${route.shape}"]`).first()).toBeVisible();
            const readyRect = await ready.boundingBox();
            const readyCommands = route.shape === 'settings'
                ? await settingsControls(ready.locator('.shopee-admin-settings__form')) : null;
            const firstReady = await ready.locator(route.shape === 'table' ? '.fi-ta-table' : '.shopee-admin-settings__form .fi-section').first().boundingBox();
            const readyNativeLandmarks = route.shape === 'table' ? {
                header: await ready.locator(mobile
                    ? '.fi-ta-table thead > .fi-ta-table-stacked-header-row'
                    : '.fi-ta-table thead > tr:not(.fi-ta-table-stacked-header-row)').first().boundingBox(),
                record: await ready.locator('.fi-ta-table tbody .fi-ta-row').first().boundingBox(),
                copyValue: await ready.locator('.fi-ta-table tbody .fi-ta-row').first().locator('.fi-ta-cell-transfer-code .fi-ta-cell-content').boundingBox(),
            } : {
                header: await ready.locator('.shopee-admin-settings__form .fi-section-header').first().boundingBox(),
                content: await ready.locator('.shopee-admin-settings__form .fi-section-content-ctn').first().boundingBox(),
                input: await ready.locator('.shopee-admin-settings__form .fi-fo-field .fi-input-wrp').first().boundingBox(),
                secondInput: await ready.locator('.shopee-admin-settings__form .fi-fo-field .fi-input-wrp').nth(1).boundingBox(),
                control: await ready.locator('.shopee-admin-settings__form .shopee-admin-settings__tools > .fi-btn').first().boundingBox(),
            };
            await testInfo.attach('ready-destination', { body: await page.screenshot(), contentType: 'image/png' });
            await testInfo.attach('layout-metrics', {
                body: Buffer.from(JSON.stringify({
                    pending, firstPending, ready: readyRect, firstReady, pendingNativeLandmarks, readyNativeLandmarks,
                    pendingCommands, readyCommands,
                }, null, 2)),
                contentType: 'application/json',
            });
            expect(Math.abs(readyRect.x - pending.x), 'outer left edge').toBeLessThanOrEqual(2);
            expect(Math.abs(readyRect.width - pending.width), 'outer width').toBeLessThanOrEqual(2);
            expect(Math.abs(firstReady.y - firstPending.y), 'first data landmark top').toBeLessThanOrEqual(4);
            for (const key of Object.keys(pendingNativeLandmarks)) {
                expect.soft(pendingNativeLandmarks[key], 'pending native ' + key + ' must exist').not.toBeNull();
                expect.soft(readyNativeLandmarks[key], 'ready native ' + key + ' must exist').not.toBeNull();
            }
            const measuredDiff = (key, dimension) => {
                const from = pendingNativeLandmarks[key];
                const to = readyNativeLandmarks[key];
                return from && to ? Math.abs(from[dimension] - to[dimension]) : Number.POSITIVE_INFINITY;
            };
            expect.soft(measuredDiff('header', 'height'), 'same native header line box, not only the first outer edge').toBeLessThanOrEqual(4);
            if (route.shape === 'table') {
                expect.soft(measuredDiff('record', 'y'), 'first native record after sortable header must not jump').toBeLessThanOrEqual(4);
                if (mobile) {
                    expect.soft(measuredDiff('copyValue', 'x'), 'native stacked label/value track').toBeLessThanOrEqual(2);
                    expect.soft(measuredDiff('copyValue', 'height'), 'same native copy envelope').toBeLessThanOrEqual(4);
                }
            } else {
                expect.soft(measuredDiff('input', 'x'), 'input follows actual settings content grid').toBeLessThanOrEqual(2);
                expect.soft(measuredDiff('input', 'y'), 'label and first native input share line boxes').toBeLessThanOrEqual(4);
                expect.soft(measuredDiff('content', 'y'), 'native divider preserves the first content start').toBeLessThanOrEqual(0.5);
                expect.soft(measuredDiff('input', 'height'), 'same native input height').toBeLessThanOrEqual(1);
                expect.soft(measuredDiff('secondInput', 'height'), 'same second native input height').toBeLessThanOrEqual(1);
                expect.soft(measuredDiff('secondInput', 'y'), 'first input does not push downstream native fields').toBeLessThanOrEqual(1);
                expect(pendingCommands.commands).toHaveLength(5);
                expect(readyCommands.commands).toHaveLength(5);
                expect(pendingCommands.credential, 'only the unconditional native credential slot is projected').toHaveLength(1);
                expect(readyCommands.credential, 'the isolated fixture has the unconditional credential control').toHaveLength(1);
                for (const kind of ['commands', 'credential']) {
                    pendingCommands[kind].forEach((box, index) => {
                        const native = readyCommands[kind][index];
                        for (const axis of ['x', 'y', 'width', 'height']) {
                            expect.soft(Math.abs(box[axis] - native[axis]), kind + ' #' + index + ' ' + axis).toBeLessThanOrEqual(1);
                        }
                    });
                }
                expect.soft(Math.abs(pendingCommands.nextSection.height - readyCommands.nextSection.height),
                    'Webhook section keeps the native after-content row and all real command tracks').toBeLessThanOrEqual(1);
                if (mobile) {
                    expect.soft(measuredDiff('control', 'width'), 'native Telegram control fills same mobile grid').toBeLessThanOrEqual(2);
                    expect.soft(measuredDiff('control', 'y'), 'native control starts after the same real input and helper slots').toBeLessThanOrEqual(1);
                    expect.soft(Math.abs(firstReady.height - firstPending.height), 'the measured first Telegram section uses the same static layout').toBeLessThanOrEqual(1);
                }
            }
        } finally {
            release();
            if (intercepted) await completed;
            await page.unroute(pattern, handler);
            await context.close();
        }
    });
}

for (const ending of ['arrive', 'stop']) {
    test('R2/R4 real old Livewire response keeps active settings skeleton (' + ending + ')', async ({ browser }, testInfo) => {
        const mobile = testInfo.project.name === 'mobile' || testInfo.project.name === 'webkit390';
        const { context, page } = await openAdminContext(browser, {
            authState: auth.statePath,
            viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 900 },
            isMobile: mobile,
            hasTouch: mobile,
        });
        const general = '/admin/manage-settings/general';
        const telegram = '/admin/manage-settings/telegram';
        const pattern = (url) => url.origin === ORIGIN && url.pathname === general;
        let release;
        let hit;
        let done;
        let intercepted = false;
        const holding = new Promise((resolve) => { release = resolve; });
        const requestHit = new Promise((resolve) => { hit = resolve; });
        const requestDone = new Promise((resolve) => { done = resolve; });
        let oldActionRequests = 0;
        let sawRefresh = false;
        let refreshComponentId = null;
        let refreshStatus = null;
        let releaseRefresh;
        let finishRefresh;
        const refreshGate = new Promise((resolve) => { releaseRefresh = resolve; });
        const refreshDone = new Promise((resolve) => { finishRefresh = resolve; });
        const writeGuard = async (r) => {
            const req = r.request();
            if (req.method() === 'POST' && /sendTestTelegram/.test(req.postData() || '')) {
                oldActionRequests += 1;
                return r.abort();
            }
            let isSettingsRead = false;
            if (refreshComponentId && req.method() === 'POST') {
                try {
                    isSettingsRead = req.postDataJSON().components.some((component) => {
                        const snapshot = JSON.parse(component.snapshot);
                        return snapshot.memo.id === refreshComponentId
                            && Object.keys(component.updates ?? {}).length === 0
                            && (component.calls ?? []).every((call) => ['$refresh', '$commit'].includes(call.method));
                    });
                } catch {
                    // Non-JSON does not opt into the held native read.
                }
            }
            if (!sawRefresh && isSettingsRead) {
                sawRefresh = true;
                try {
                    const actual = await r.fetch({ maxRedirects: 0, timeout: 15_000 });
                    refreshStatus = actual.status();
                    await refreshGate;
                    return await r.fulfill({ response: actual });
                } finally {
                    finishRefresh();
                }
            }
            return r.continue();
        };
        const hold = async (r) => {
            const req = r.request();
            if (intercepted || req.method() !== 'GET' || req.headers()['x-livewire-navigate'] !== '1') return r.fallback();
            intercepted = true;
            try {
                const actual = await r.fetch({ maxRedirects: 0, timeout: 15_000 });
                hit(actual.status());
                await holding;
                await r.fulfill({ response: actual });
            } finally {
                done();
            }
        };
        try {
            await page.route((url) => url.origin === ORIGIN && url.pathname.startsWith('/livewire'), writeGuard);
            await gotoAdmin(page, telegram);
            const oldAction = page.locator('.fi-page-header-main-ctn > .fi-header').getByRole('button', { name: 'Gửi tin nhắn test Bot' });
            const header = page.locator('.fi-page-header-main-ctn > .fi-header').first();
            await expect(oldAction).toBeVisible();
            const hitbox = await oldAction.boundingBox();
            // The native mobile dropdown trigger intentionally disables while its
            // component is busy. Open its real menu before starting the earlier read.
            if (mobile) await page.locator('.fi-page-sub-navigation-dropdown .fi-btn:visible').first().click();
            const targetLink = page.locator('.fi-page-sub-navigation-dropdown a[href$="/general"]:visible, .fi-page-sub-navigation-sidebar a[href$="/general"]:visible').first();
            await expect(targetLink).toBeVisible();
            refreshComponentId = await header.evaluate((element) => {
                const component = element.closest('[wire\\:id]');
                window.__r4PreviousSettingsHeader = element;
                return component?.getAttribute('wire:id') ?? null;
            });
            expect(refreshComponentId, 'the real header belongs to a Livewire Settings component').not.toBeNull();
            await page.evaluate((componentId) => {
                const live = window.Livewire.find(componentId);
                if (!live?.$refresh) throw new Error('Native Settings read is unavailable');
                window.__r4SettingsReadSettled = false;
                void live.$refresh().then(() => { window.__r4SettingsReadSettled = true; });
            }, refreshComponentId);
            await expect.poll(() => refreshStatus, { timeout: 12_000, message: 'authorized real Settings refresh was held' }).toBe(200);

            await page.route(pattern, hold);
            await expect(targetLink).toBeEnabled();
            await targetLink.click();
            expect(await requestHit).toBe(200);
            const portal = page.locator('#admin-navigation-status');
            const pane = page.locator('.fi-page-has-sub-navigation .fi-page-content:not(#admin-navigation-status)').first();
            const shape = portal.locator('[data-admin-loading-shape="settings"]');
            const nativeOwner = page.locator('main .fi-page-main > [data-admin-settings-pane-loading-slot]');
            await expect(nativeOwner).toHaveAttribute('wire:ignore', '');
            await expect(nativeOwner.locator('#admin-navigation-status')).toHaveCount(1);
            await expect(portal).toHaveAttribute('data-admin-skeleton-archetype', 'settings');
            await expect(shape).toBeVisible();
            const portalBefore = await portal.boundingBox();
            await portal.evaluate(node => { window.__r4PortalBeforeRealOldRead = node; });
            await pane.evaluate(node => { window.__r4PaneBeforeRealOldRead = node; });
            releaseRefresh();
            await refreshDone;
            await expect.poll(() => page.evaluate(() => window.__r4SettingsReadSettled === true)).toBe(true);
            await page.evaluate(() => new Promise(resolve => window.requestAnimationFrame(() => window.requestAnimationFrame(resolve))));
            await expect(portal, 'latest skeleton must remain after older actual Settings Livewire morph').toBeVisible();
            await expect(nativeOwner.locator('#admin-navigation-status')).toHaveCount(1);
            expect(await portal.evaluate(node => node === window.__r4PortalBeforeRealOldRead), 'keep the same active status owner').toBe(true);
            await expect(shape).toBeVisible();
            await expect(portal.locator('[role=status]')).toHaveCount(1);
            await expect(shape.locator('button,a,input,select,textarea,[tabindex]')).toHaveCount(0);
            const portalAfter = await portal.boundingBox();
            for (const dim of ['x', 'y', 'width']) {
                expect(Math.abs(portalBefore[dim] - portalAfter[dim]), 'settings portal geometry after old morph: '+dim).toBeLessThanOrEqual(1);
            }
            expect(await pane.evaluate(node => ({inert:node.inert,hidden:node.hidden,pointer:window.getComputedStyle(node).pointerEvents})))
                .toEqual({inert:true,hidden:true,pointer:'none'});
            await testInfo.attach('earlier-settings-read', {
                body: Buffer.from(JSON.stringify({
                    headerReplaced: await header.evaluate((node) => node !== window.__r4PreviousSettingsHeader),
                    paneReplaced: await pane.evaluate(node => node !== window.__r4PaneBeforeRealOldRead),
                    portalReplaced: await portal.evaluate(node => node !== window.__r4PortalBeforeRealOldRead),
                    portalBefore, portalAfter, loaded: true, ending,
                })),
                contentType: 'application/json',
            });
            expect(await header.evaluate((node) => ({
                inert: node.inert,
                hidden: node.hidden,
                opacity: window.getComputedStyle(node).opacity,
                pointer: window.getComputedStyle(node).pointerEvents,
            }))).toEqual({ inert: true, hidden: false, opacity: '1', pointer: 'none' });
            await page.mouse.click(hitbox.x + hitbox.width / 2, hitbox.y + hitbox.height / 2);
            for (let i = 0; i < 6; i += 1) {
                await page.keyboard.press('Tab');
                expect(await header.evaluate((node) => node.contains(document.activeElement))).toBe(false);
            }
            expect(oldActionRequests, 'old Telegram action must not call Livewire').toBe(0);
            await expect(page).toHaveURL((url) => url.pathname === telegram);

            if (ending === 'stop') {
                await portal.getByRole('button', {name:'Dừng',exact:true}).click();
                await expect(portal).toHaveCount(0);
                await expect(oldAction).toBeVisible();
                await expect(pane).toBeVisible();
                expect(await pane.evaluate(node => node.inert)).toBe(false);
                release();
                await requestDone;
                await page.evaluate(() => new Promise(resolve => window.requestAnimationFrame(() => window.requestAnimationFrame(resolve))));
                await expect(page).toHaveURL((url) => url.pathname === telegram);
                await expect(portal).toHaveCount(0);
                expect(await nativeOwner.evaluate(node => node.hidden === true && !node.firstElementChild)).toBe(true);
            } else {
                release();
                await expect(page).toHaveURL((url) => url.pathname === general);
                await expect(portal).toHaveCount(0);
                await expect(page.locator('form[data-admin-loading-ready="settings"]')).toBeVisible();
                expect(await nativeOwner.evaluate(node => node.hidden === true && !node.firstElementChild)).toBe(true);
            }
            expect(await page.evaluate(() => document.activeElement?.closest('#admin-navigation-status, [inert]') ?? null)).toBeNull();
            expect(oldActionRequests).toBe(0);
        } finally {
            releaseRefresh();
            release();
            if (sawRefresh) await refreshDone;
            if (intercepted) await requestDone;
            await page.unroute(pattern, hold);
            await context.close();
        }
    });

}
