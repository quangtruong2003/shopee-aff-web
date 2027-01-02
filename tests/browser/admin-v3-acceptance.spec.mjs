import { expect, test } from '@playwright/test';
import { existsSync, copyFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import {
    ORIGIN,
    V2_PORT,
    assertNoOverflow,
    createV2AuthState,
    gotoAdmin,
    openAdminContext,
    waitRuntime,
} from './admin-v2-helpers.mjs';

const AUTH_CACHE_PATH = join(tmpdir(), `shopee-v3-auth-cache-${V2_PORT}.json`);
let auth = null;

test.beforeAll(async ({ browser }) => {
    if (existsSync(AUTH_CACHE_PATH)) {
        const probeCtx = await browser.newContext({ storageState: AUTH_CACHE_PATH });
        try {
            const resp = await probeCtx.request.get(`${ORIGIN}/admin`, { maxRedirects: 0 });
            if (resp.status() === 200) {
                auth = { statePath: AUTH_CACHE_PATH, cleanup: () => {} };
                return;
            }
        } finally {
            await probeCtx.close();
        }
    }
    const fresh = await createV2AuthState(browser);
    copyFileSync(fresh.statePath, AUTH_CACHE_PATH);
    fresh.cleanup();
    auth = { statePath: AUTH_CACHE_PATH, cleanup: () => {} };
});

test.afterAll(() => {
    auth?.cleanup();
});

function createGate() {
    let hitResolve;
    let releaseResolve;
    const hit = new Promise((resolve) => {
        hitResolve = resolve;
    });
    const gate = new Promise((resolve) => {
        releaseResolve = resolve;
    });
    return {
        hit,
        gate,
        markHit: (info) => hitResolve(info),
        release: () => releaseResolve(),
    };
}

function isSpaNavigateRequest(request) {
    const headers = request.headers();
    return request.method() === 'GET'
        && (headers['x-livewire-navigate'] === '1' || !request.isNavigationRequest());
}

async function measureContrast(locator) {
    return locator.evaluate((el) => {
        const parseColor = (raw) => {
            const canvas = document.createElement('canvas');
            canvas.width = 1;
            canvas.height = 1;
            const ctx = canvas.getContext('2d');
            ctx.clearRect(0, 0, 1, 1);
            ctx.fillStyle = raw;
            ctx.fillRect(0, 0, 1, 1);
            const [r, g, b, a] = ctx.getImageData(0, 0, 1, 1).data;
            return { r, g, b, a: a / 255 };
        };

        const composite = (fg, bg) => ({
            r: Math.round(fg.r * fg.a + bg.r * (1 - fg.a)),
            g: Math.round(fg.g * fg.a + bg.g * (1 - fg.a)),
            b: Math.round(fg.b * fg.a + bg.b * (1 - fg.a)),
            a: 1,
        });

        const resolveEffectiveBg = (node) => {
            const layers = [];
            let cur = node;
            while (cur && cur.nodeType === 1) {
                const bg = parseColor(window.getComputedStyle(cur).backgroundColor);
                if (bg.a > 0) layers.push(bg);
                if (bg.a >= 0.999) break;
                cur = cur.parentElement;
            }
            let base = { r: 255, g: 255, b: 255, a: 1 };
            if (document.documentElement.classList.contains('dark')) {
                base = { r: 0, g: 0, b: 0, a: 1 };
            }
            for (let i = layers.length - 1; i >= 0; i -= 1) {
                base = composite(layers[i], base);
            }
            return base;
        };

        const luminance = ({ r, g, b }) => {
            const channel = (v) => {
                const s = v / 255;
                return s <= 0.03928 ? s / 12.92 : Math.pow((s + 0.055) / 1.055, 2.4);
            };
            return 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b);
        };

        const style = window.getComputedStyle(el);
        const bg = resolveEffectiveBg(el);
        const rawFg = parseColor(style.color);
        const fg = rawFg.a < 0.999 ? composite(rawFg, bg) : rawFg;
        const l1 = luminance(fg);
        const l2 = luminance(bg);
        const ratio = (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05);
        return {
            text: (el.innerText || el.textContent || '').trim(),
            colorRaw: style.color,
            bgRaw: style.backgroundColor,
            fg,
            bg,
            ratio: Number(ratio.toFixed(2)),
        };
    });
}

test('A1 (R1) latest navigation intent wins across stale race, error after supersede, rapid A->B->C, Back, and dirty form guard', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    test.setTimeout(120_000);

    const { context, page, errors } = await openAdminContext(browser, { authState: auth.statePath });
    try {
        // 1. Stale slow A superseded by B: releasing A after B settles must NEVER revert URL, H1, nav, or DOM.
        await gotoAdmin(page, '/admin');
        const raceGate = createGate();
        let heldCount = 0;
        const holdWithdrawals = async (route) => {
            if (isSpaNavigateRequest(route.request()) && heldCount === 0) {
                heldCount += 1;
                raceGate.markHit(route.request().url());
                await raceGate.gate;
            }
            await route.continue().catch(() => {});
        };
        await page.route('**/admin/withdrawals*', holdWithdrawals);

        await page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).first().click();
        await raceGate.hit;

        await page.locator('a[href$="/admin/admin-settings"]:visible').first().click();
        await expect(page).toHaveURL(/\/admin\/admin-settings$/, { timeout: 15_000 });
        await expect(page.locator('h1')).toHaveText('Cài đặt admin');
        await expect(page.locator('#admin-navigation-status')).toHaveCount(0, { timeout: 8_000 });

        raceGate.release();
        await page.waitForTimeout(600);

        await expect(page).toHaveURL(/\/admin\/admin-settings$/);
        await expect(page.locator('h1')).toHaveText('Cài đặt admin');
        await expect(page.locator('#admin-font-size-value')).toBeVisible();
        await expect(page.locator('[data-admin-footer-settings]')).toHaveClass(/is-active/);
        await expect(page.locator('.fi-main-sidebar a[href*="/admin/withdrawals"][aria-current="page"]')).toHaveCount(0);
        await page.unroute('**/admin/withdrawals*', holdWithdrawals);

        // 2. Held A fails (500) after B succeeds: B stays intact with NO recovery error overlay.
        await gotoAdmin(page, '/admin');
        const failGate = createGate();
        let failedOnce = false;
        const failWithdrawalsAfterB = async (route) => {
            if (isSpaNavigateRequest(route.request()) && !failedOnce) {
                failedOnce = true;
                failGate.markHit(route.request().url());
                await failGate.gate;
                await route.fulfill({ status: 500, contentType: 'text/html', body: 'Server Error' }).catch(() => {});
                return;
            }
            await route.continue().catch(() => {});
        };
        await page.route('**/admin/withdrawals*', failWithdrawalsAfterB);

        await page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).first().click();
        await failGate.hit;
        await page.locator('a[href$="/admin/admin-settings"]:visible').first().click();
        await expect(page).toHaveURL(/\/admin\/admin-settings$/, { timeout: 15_000 });
        await expect(page.locator('h1')).toHaveText('Cài đặt admin');
        await expect(page.locator('#admin-navigation-status')).toHaveCount(0, { timeout: 8_000 });

        failGate.release();
        await page.waitForTimeout(600);

        await expect(page).toHaveURL(/\/admin\/admin-settings$/);
        await expect(page.locator('h1')).toHaveText('Cài đặt admin');
        await expect(page.locator('#admin-navigation-status')).toHaveCount(0);
        await page.unroute('**/admin/withdrawals*', failWithdrawalsAfterB);

        // 3. Rapid A -> B -> C switching: hold A and B, land on C, release B then A -> stays on C.
        await gotoAdmin(page, '/admin');
        const gateA = createGate();
        const gateB = createGate();
        let hitA = false;
        let hitB = false;
        const holdA = async (route) => {
            if (isSpaNavigateRequest(route.request()) && !hitA) {
                hitA = true;
                gateA.markHit(route.request().url());
                await gateA.gate;
            }
            await route.continue().catch(() => {});
        };
        const holdB = async (route) => {
            if (isSpaNavigateRequest(route.request()) && !hitB) {
                hitB = true;
                gateB.markHit(route.request().url());
                await gateB.gate;
            }
            await route.continue().catch(() => {});
        };
        await page.route('**/admin/withdrawals*', holdA);
        await page.route('**/admin/cashback-orders*', holdB);

        await page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).first().click();
        await gateA.hit;
        await page.locator('.admin-pinned-link').filter({ hasText: 'Đơn hoàn tiền' }).first().click();
        await gateB.hit;
        await page.locator('a[href$="/admin/admin-settings"]:visible').first().click();
        await expect(page).toHaveURL(/\/admin\/admin-settings$/, { timeout: 15_000 });
        await expect(page.locator('h1')).toHaveText('Cài đặt admin');
        await expect(page.locator('#admin-navigation-status')).toHaveCount(0, { timeout: 8_000 });

        gateB.release();
        await page.waitForTimeout(150);
        gateA.release();
        await page.waitForTimeout(600);

        await expect(page).toHaveURL(/\/admin\/admin-settings$/);
        await expect(page.locator('h1')).toHaveText('Cài đặt admin');
        await page.unroute('**/admin/withdrawals*', holdA);
        await page.unroute('**/admin/cashback-orders*', holdB);

        // 4. Back during in-flight navigation: start A from /admin/users, immediately go back to /admin, release A -> stays on /admin.
        await gotoAdmin(page, '/admin');
        await page.locator('a[href$="/admin/admin-settings"]:visible').first().click();
        await expect(page).toHaveURL(/\/admin\/admin-settings$/);
        await waitRuntime(page);

        const backRaceGate = createGate();
        let hitBackA = false;
        const holdBackA = async (route) => {
            if (isSpaNavigateRequest(route.request()) && !hitBackA) {
                hitBackA = true;
                backRaceGate.markHit(route.request().url());
                await backRaceGate.gate;
            }
            await route.continue().catch(() => {});
        };
        await page.route('**/admin/withdrawals*', holdBackA);

        await page.locator('.admin-pinned-link').filter({ hasText: 'Lệnh rút tiền' }).first().click();
        await backRaceGate.hit;
        await page.evaluate(() => window.history.back());
        await expect(page).toHaveURL(/\/admin\/?$/, { timeout: 15_000 });
        await expect(page.locator('h1')).toHaveText('Tổng quan vận hành');
        await expect(page.locator('#admin-navigation-status')).toHaveCount(0, { timeout: 8_000 });

        backRaceGate.release();
        await page.waitForTimeout(600);
        await expect(page).toHaveURL(/\/admin\/?$/);
        await expect(page.locator('h1')).toHaveText('Tổng quan vận hành');
        await page.unroute('**/admin/withdrawals*', holdBackA);

        // 5. Dirty form guard: prompts before optimistic nav switch or skeleton; Stay preserves draft, URL, and active nav.
        await gotoAdmin(page, '/admin/admin-settings');
        await page.locator('[data-admin-action="font-inc"]').click();
        await expect(page.locator('#admin-font-size-value')).toHaveText('16 px');

        await page.locator('.fi-main-sidebar a[href$="/admin"]:visible').first().click();
        const leaveDialog = page.locator('#admin-leave-dialog');
        await expect(leaveDialog).toBeVisible();
        await expect(page.locator('#admin-navigation-status')).toHaveCount(0);
        await expect(page.locator('[data-admin-footer-settings]')).toHaveClass(/is-active/);

        await leaveDialog.locator('[data-admin-action="leave-stay"]').click();
        await expect(leaveDialog).toBeHidden();
        await expect(page).toHaveURL(/\/admin\/admin-settings$/);
        await expect(page.locator('#admin-font-size-value')).toHaveText('16 px');
        await page.locator('[data-admin-action="cancel-settings"]').click();

        expect(errors).toEqual([]);
    } finally {
        await context.close();
    }
});

test('A2 (R1) timeout >15s Dismiss cancels late apply, Retry issues single clean request, and 5xx/abort recover', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    test.setTimeout(150_000);

    const { context, page } = await openAdminContext(browser, { authState: auth.statePath });
    try {
        // 2a. Hold past 15s -> click Đóng -> release late response -> must STAY on Overview.
        await gotoAdmin(page, '/admin');
        const dismissGate = createGate();
        let dismissHits = 0;
        const holdForDismiss = async (route) => {
            if (isSpaNavigateRequest(route.request()) && dismissHits === 0) {
                dismissHits += 1;
                dismissGate.markHit(route.request().url());
                await dismissGate.gate;
            }
            await route.continue().catch(() => {});
        };
        await page.route('**/admin/withdrawals*', holdForDismiss);

        await page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).first().click();
        await dismissGate.hit;

        const errorPortal = page.locator('#admin-navigation-status[data-admin-skeleton-archetype="error"]');
        await expect(errorPortal).toBeVisible({ timeout: 19_000 });

        const focusInRecovery = await page.evaluate(() => {
            const portal = document.getElementById('admin-navigation-status');
            return Boolean(portal && portal.contains(document.activeElement));
        });
        expect(focusInRecovery, 'Focus must move into recovery controls on timeout').toBe(true);

        await errorPortal.locator('[data-admin-skel-dismiss]').click();
        await expect(page.locator('#admin-navigation-status')).toHaveCount(0);
        await expect(page).toHaveURL(/\/admin\/?$/);
        await expect(page.locator('h1')).toHaveText('Tổng quan vận hành');
        expect(await page.evaluate(() => Boolean(document.querySelector('main.fi-main > .fi-page')?.inert))).toBe(false);

        dismissGate.release();
        await page.waitForTimeout(800);

        await expect(page).toHaveURL(/\/admin\/?$/);
        await expect(page.locator('h1')).toHaveText('Tổng quan vận hành');
        await expect(page.locator('#admin-navigation-status')).toHaveCount(0);
        await expect(page.locator('.fi-main-sidebar a[href*="/admin/withdrawals"][aria-current="page"]')).toHaveCount(0);
        await page.unroute('**/admin/withdrawals*', holdForDismiss);

        // 2b. Hold past 15s -> click Thử lại -> invalidates old attempt, issues exactly 1 fresh request, lands cleanly.
        await gotoAdmin(page, '/admin');
        const retryGate = createGate();
        let retryReqCount = 0;
        const holdFirstAllowSecond = async (route) => {
            if (isSpaNavigateRequest(route.request())) {
                retryReqCount += 1;
                if (retryReqCount === 1) {
                    retryGate.markHit(route.request().url());
                    await retryGate.gate;
                }
            }
            await route.continue().catch(() => {});
        };
        await page.route('**/admin/withdrawals*', holdFirstAllowSecond);

        await page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).first().click();
        await retryGate.hit;
        await expect(errorPortal).toBeVisible({ timeout: 19_000 });

        await errorPortal.locator('[data-admin-skel-retry]').click();
        await expect(page).toHaveURL(/\/admin\/withdrawals/, { timeout: 15_000 });
        await expect(page.locator('h1')).toHaveText('Lệnh rút tiền');
        await expect(page.locator('#admin-navigation-status')).toHaveCount(0, { timeout: 8_000 });
        expect(retryReqCount, 'Retry must issue exactly one fresh request').toBe(2);

        retryGate.release();
        await page.waitForTimeout(500);
        await expect(page).toHaveURL(/\/admin\/withdrawals/);
        await expect(page.locator('h1')).toHaveText('Lệnh rút tiền');
        await expect(page.locator('#admin-navigation-status')).toHaveCount(0);
        expect(await page.evaluate(() => Boolean(document.querySelector('main.fi-main > .fi-page')?.inert))).toBe(false);
        await page.unroute('**/admin/withdrawals*', holdFirstAllowSecond);

        // 2c. 500 error & network abort recovery without stuck overlay.
        await gotoAdmin(page, '/admin');
        const fail500Gate = createGate();
        let fail500Hits = 0;
        const return500Once = async (route) => {
            if (isSpaNavigateRequest(route.request())) {
                fail500Hits += 1;
                if (fail500Hits === 1) {
                    fail500Gate.markHit(route.request().url());
                    await fail500Gate.gate;
                    await route.fulfill({ status: 500, contentType: 'text/html', body: 'Internal Server Error' });
                    return;
                }
            }
            await route.continue().catch(() => {});
        };
        await page.route('**/admin/withdrawals*', return500Once);
        await page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).first().click();
        await fail500Gate.hit;
        // Wait until the mousedown prefetch belongs to an accepted intent,
        // so the server error exercises Livewire's whenFailed fallback path.
        await expect(page.locator('main.fi-main > .fi-page')).toHaveAttribute('inert', '');
        fail500Gate.release();
        await expect(errorPortal).toBeVisible({ timeout: 8_000 });
        await errorPortal.locator('[data-admin-skel-dismiss]').click();
        await expect(page.locator('#admin-navigation-status')).toHaveCount(0);
        await expect(page).toHaveURL(/\/admin\/?$/);
        expect(await page.evaluate(() => Boolean(document.querySelector('main.fi-main > .fi-page')?.inert))).toBe(false);
        // A rejected prefetch must NOT trigger any automatic second GET or
        // swap the dismissed destination. A new, deliberate click below still works.
        await page.waitForTimeout(600);
        expect(fail500Hits, 'abandoned prefetch launched a second GET').toBe(1);
        await expect(page).toHaveURL(/\/admin\/?$/);
        await expect(page.locator('h1')).toHaveText('Tổng quan vận hành');
        await expect(page.locator('#admin-navigation-status')).toHaveCount(0);
        await page.unroute('**/admin/withdrawals*', return500Once);

        let abortOnce = true;
        const abortNetworkOnce = async (route) => {
            if (isSpaNavigateRequest(route.request()) && abortOnce) {
                abortOnce = false;
                await route.abort('failed');
                return;
            }
            await route.continue().catch(() => {});
        };
        await page.route('**/admin/withdrawals*', abortNetworkOnce);
        await page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).first().click();
        await expect(errorPortal).toBeVisible({ timeout: 8_000 });
        await errorPortal.locator('[data-admin-skel-retry]').click();
        await expect(page).toHaveURL(/\/admin\/withdrawals/, { timeout: 15_000 });
        await expect(page.locator('h1')).toHaveText('Lệnh rút tiền');
        await expect(page.locator('#admin-navigation-status')).toHaveCount(0, { timeout: 8_000 });
        await page.unroute('**/admin/withdrawals*', abortNetworkOnce);
    } finally {
        await context.close();
    }
});

test('A3 (R2) no keyboard or pointer interaction leaks into hidden outgoing content; sidebar stays usable', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    test.setTimeout(120_000);

    const { context, page, errors } = await openAdminContext(browser, { authState: auth.statePath });
    try {
        await gotoAdmin(page, '/admin');

        const gate = createGate();
        let held = false;
        const holdWithdrawals = async (route) => {
            if (isSpaNavigateRequest(route.request()) && !held) {
                held = true;
                gate.markHit(route.request().url());
                await gate.gate;
            }
            await route.continue().catch(() => {});
        };
        await page.route('**/admin/withdrawals*', holdWithdrawals);

        // Initiate navigation from inside <main> so focus starts inside <main>.
        const taskLink = page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).first();
        await taskLink.focus();
        await page.keyboard.press('Enter');
        await gate.hit;

        const portal = page.locator('#admin-navigation-status');
        await expect(portal).toBeVisible({ timeout: 4_000 });

        // Immediately after overlay mounts: main is inert, sidebar is NOT inert, focus moved out of main, single status live region, decorative shimmers hidden from AT.
        const mountState = await page.evaluate(() => {
            const main = document.querySelector('main.fi-main > .fi-page');
            const sidebar = document.querySelector('.fi-main-sidebar');
            const active = document.activeElement;
            const portalEl = document.getElementById('admin-navigation-status');
            const statusNodes = portalEl ? Array.from(portalEl.querySelectorAll('[role="status"], [aria-live]')) : [];
            const shimmers = portalEl ? Array.from(portalEl.querySelectorAll('.admin-shimmer')) : [];
            const exposedShimmers = shimmers.filter((el) => !el.closest('[aria-hidden="true"]'));
            return {
                mainInert: Boolean(main?.inert),
                mainHidden: Boolean(main?.hidden),
                statusInMain: Boolean(portalEl?.closest('main#fi-main-content')),
                statusPosition: portalEl ? window.getComputedStyle(portalEl).position : '',
                mainBusy: main?.getAttribute('aria-busy') === 'true' || Boolean(portalEl?.querySelector('[aria-busy="true"]')),
                sidebarInert: Boolean(sidebar?.inert || sidebar?.closest('[inert]')),
                activeInsideMain: Boolean(active && main && main.contains(active)),
                statusCount: statusNodes.length,
                exposedShimmerCount: exposedShimmers.length,
            };
        });
        expect(mountState.mainInert, 'Outgoing page must be inert during loading').toBe(true);
        expect(mountState.mainHidden, 'Outgoing confidential content must be hidden').toBe(true);
        expect(mountState.statusInMain).toBe(true);
        expect(mountState.statusPosition).not.toMatch(/fixed|absolute/);
        await expect(page.locator('#admin-navigation-status .admin-skel-stack, #admin-spa-skeleton-portal')).toHaveCount(0);
        expect(mountState.mainBusy, 'Loading region must announce aria-busy="true"').toBe(true);
        expect(mountState.sidebarInert, 'Sidebar must remain interactive while <main> loads').toBe(false);
        expect(mountState.activeInsideMain, 'Focus must move out of <main> before locking it').toBe(false);
        expect(mountState.statusCount, 'Portal must expose exactly one status announcement').toBe(1);
        expect(mountState.exposedShimmerCount, 'Decorative shimmer bars must be aria-hidden').toBe(0);

        // Press Tab 6 times and Shift+Tab 3 times: activeElement must NEVER land inside covered <main>.
        const focusTrace = [];
        for (let i = 0; i < 6; i += 1) {
            await page.keyboard.press('Tab');
            focusTrace.push(await page.evaluate(() => {
                const el = document.activeElement;
                const main = document.querySelector('main.fi-main > .fi-page');
                const rect = el instanceof window.HTMLElement ? el.getBoundingClientRect() : null;
                const hit = rect && rect.width > 0 && rect.height > 0
                    ? document.elementFromPoint(rect.left + rect.width / 2, rect.top + rect.height / 2)
                    : null;
                return {
                    tag: el?.tagName,
                    text: (el?.textContent || '').trim().slice(0, 32),
                    insideMain: Boolean(el && main && main.contains(el)),
                    coveredByPortal: Boolean(
                        el && el !== document.body
                        && hit?.closest('#admin-navigation-status')
                        && !el.closest('#admin-navigation-status'),
                    ),
                };
            }));
        }
        for (let i = 0; i < 3; i += 1) {
            await page.keyboard.press('Shift+Tab');
            focusTrace.push(await page.evaluate(() => {
                const el = document.activeElement;
                const main = document.querySelector('main.fi-main > .fi-page');
                return {
                    tag: el?.tagName,
                    text: (el?.textContent || '').trim().slice(0, 32),
                    insideMain: Boolean(el && main && main.contains(el)),
                    coveredByPortal: false,
                };
            }));
        }
        expect(focusTrace.every((entry) => !entry.insideMain), `Focus leaked into covered <main>: ${JSON.stringify(focusTrace)}`).toBe(true);
        expect(focusTrace.every((entry) => !entry.coveredByPortal), `Focused element is covered by portal: ${JSON.stringify(focusTrace)}`).toBe(true);

        // Sidebar click still switches destination cleanly and unlocks main.
        await page.locator('a[href$="/admin/admin-settings"]:visible').first().click();
        await expect(page).toHaveURL(/\/admin\/admin-settings$/, { timeout: 15_000 });
        await expect(page.locator('#admin-navigation-status')).toHaveCount(0, { timeout: 8_000 });
        expect(await page.evaluate(() => Boolean(document.querySelector('main.fi-main > .fi-page')?.inert))).toBe(false);
        expect(await page.evaluate(() => document.querySelector('main.fi-main > .fi-page')?.getAttribute('aria-busy'))).not.toBe('true');

        gate.release();
        await page.unroute('**/admin/withdrawals*', holdWithdrawals);

        // Normal completion also restores interactivity and places focus sensibly.
        await gotoAdmin(page, '/admin');
        const gate2 = createGate();
        let held2 = false;
        const holdWithdrawals2 = async (route) => {
            if (isSpaNavigateRequest(route.request()) && !held2) {
                held2 = true;
                gate2.markHit(route.request().url());
                await gate2.gate;
            }
            await route.continue().catch(() => {});
        };
        await page.route('**/admin/withdrawals*', holdWithdrawals2);

        await page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).first().click();
        await gate2.hit;
        await expect(portal).toBeVisible({ timeout: 4_000 });
        expect(await page.evaluate(() => Boolean(document.querySelector('main.fi-main > .fi-page')?.inert))).toBe(true);

        gate2.release();
        await expect(page).toHaveURL(/\/admin\/withdrawals/, { timeout: 15_000 });
        await expect(page.locator('h1')).toHaveText('Lệnh rút tiền');
        await expect(portal).toHaveCount(0, { timeout: 8_000 });

        const afterState = await page.evaluate(() => {
            const main = document.querySelector('main.fi-main > .fi-page');
            return {
                mainInert: Boolean(main?.inert),
                mainBusy: main?.getAttribute('aria-busy'),
                activeConnected: Boolean(document.activeElement && document.activeElement.isConnected),
            };
        });
        expect(afterState.mainInert).toBe(false);
        expect(afterState.mainBusy).not.toBe('true');
        expect(afterState.activeConnected).toBe(true);

        await page.unroute('**/admin/withdrawals*', holdWithdrawals2);
        expect(errors).toEqual([]);
    } finally {
        await context.close();
    }
});

test('A4 (R4/R5) in-flow navigation timing, actual content alignment, static labels, table filter focus, and reduced motion', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    test.setTimeout(150_000);

    // 1. Dark mode V2 tokens, >=150ms delay threshold, 1920px alignment <=2px, and reveal <=150ms.
    const dark1920 = await openAdminContext(browser, {
        authState: auth.statePath,
        viewport: { width: 1920, height: 1080 },
        colorScheme: 'dark',
    });
    try {
        const { page } = dark1920;
        await gotoAdmin(page, '/admin');

        const gate = createGate();
        let held = false;
        const holdWithdrawals = async (route) => {
            if (isSpaNavigateRequest(route.request()) && !held) {
                held = true;
                gate.markHit(route.request().url());
                await gate.gate;
            }
            await route.continue().catch(() => {});
        };
        await page.route('**/admin/withdrawals*', holdWithdrawals);

        // Install timing observer before click.
        await page.evaluate(() => {
            const t0 = window.performance.now();
            window.__v3Timings = { t0, navigateAt: null, shownAt: null, navigatedAt: null, goneAt: null, shownCount: 0 };
            document.addEventListener('livewire:navigate', () => {
                window.__v3Timings.navigateAt = window.performance.now();
            }, { once: true });
            document.addEventListener('livewire:navigated', () => {
                window.__v3Timings.navigatedAt = window.performance.now();
            }, { once: true });
            const obs = new window.MutationObserver(() => {
                const el = document.getElementById('admin-navigation-status');
                if (el && window.__v3Timings.shownAt === null) {
                    window.__v3Timings.shownAt = window.performance.now();
                    window.__v3Timings.shownCount += 1;
                } else if (!el && window.__v3Timings.shownAt !== null && window.__v3Timings.goneAt === null) {
                    window.__v3Timings.goneAt = window.performance.now();
                    obs.disconnect();
                }
            });
            obs.observe(document.documentElement, { childList: true, subtree: true });
            window.__v3Obs = obs;
        });

        await page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).first().click();
        await gate.hit;

        const portal = page.locator('#admin-navigation-status');
        await expect(portal).toBeVisible({ timeout: 4_000 });

        const skelMetrics = await page.evaluate(() => {
            const status = document.getElementById('admin-navigation-status');
            const rect = status?.getBoundingClientRect();
            const announcement = status?.querySelector('.admin-skel-status');
            const shape = status?.querySelector('[data-admin-loading-shape="table"]');
            return {
                canvas: window.getComputedStyle(document.body).backgroundColor,
                text: announcement ? window.getComputedStyle(announcement).color : null,
                statusIsSrOnly: Boolean(announcement?.classList.contains('fi-sr-only')),
                shapeColumns: shape?.querySelectorAll('thead th').length ?? 0,
                shapeInteractive: shape?.querySelectorAll('a,button,input,select,textarea,[tabindex]').length ?? -1,
                innerLeft: rect ? Math.round(rect.left) : -1,
                innerWidth: rect ? Math.round(rect.width) : -1,
                position: status ? window.getComputedStyle(status).position : '',
                inMain: Boolean(status?.closest('main#fi-main-content')),
                legacyMockup: status?.querySelectorAll('.admin-skel-stack,.admin-skel-table-card,#admin-spa-skeleton-portal').length ?? -1,
            };
        });
        expect(skelMetrics.canvas, 'Actual page canvas must use V2 dark #000').toBe('rgb(0, 0, 0)');
        expect(skelMetrics.text).not.toBe('rgb(35, 34, 32)');
        expect(skelMetrics.inMain).toBe(true);
        expect(skelMetrics.position).not.toMatch(/fixed|absolute/);
        expect(skelMetrics.legacyMockup).toBe(0);
        expect(skelMetrics.shapeColumns, 'Withdrawal occupies its declared column tracks').toBeGreaterThan(1);
        expect(skelMetrics.shapeInteractive, 'A pre-response table cannot offer fake real actions').toBe(0);
        expect(skelMetrics.statusIsSrOnly).toBe(true);

        gate.release();
        await expect(page).toHaveURL(/\/admin\/withdrawals/, { timeout: 15_000 });
        await expect(portal).toHaveCount(0, { timeout: 8_000 });
        await page.waitForTimeout(150);

        const destMetrics = await page.evaluate(() => {
            window.__v3Obs?.disconnect();
            const fiPage = document.querySelector('.fi-page');
            const rect = fiPage ? fiPage.getBoundingClientRect() : null;
            return {
                destLeft: rect ? Math.round(rect.left) : -1,
                destWidth: rect ? Math.round(rect.width) : -1,
                timings: window.__v3Timings,
            };
        });

        // Alignment within <= 2px of destination .fi-page (fixes x=280 w=1614 vs x=331 w=1512).
        expect(Math.abs(skelMetrics.innerLeft - destMetrics.destLeft), `Skeleton x=${skelMetrics.innerLeft} vs dest x=${destMetrics.destLeft}`).toBeLessThanOrEqual(2);
        expect(Math.abs(skelMetrics.innerWidth - destMetrics.destWidth), `Skeleton w=${skelMetrics.innerWidth} vs dest w=${destMetrics.destWidth}`).toBeLessThanOrEqual(2);

        // R5: do not flash early or prolong the animation after data is ready.
        const showDelay = destMetrics.timings.shownAt - destMetrics.timings.navigateAt;
        const revealDuration = Math.max(0, destMetrics.timings.goneAt - destMetrics.timings.navigatedAt);
        expect(showDelay, `Expected >=100ms delay before mounting status, got ${Math.round(showDelay)}ms`).toBeGreaterThanOrEqual(100);
        expect(revealDuration, `Expected <=150ms reveal after navigated, got ${Math.round(revealDuration)}ms`).toBeLessThanOrEqual(150);

        await page.unroute('**/admin/withdrawals*', holdWithdrawals);

        // 2. Fast (<100ms) navigation MUST NOT flash skeleton portal.
        const settingsHtmlResp = await page.request.get(`${ORIGIN}/admin/admin-settings`);
        const settingsHtml = await settingsHtmlResp.text();
        const instantSettings = async (route) => {
            if (isSpaNavigateRequest(route.request())) {
                await route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: settingsHtml });
                return;
            }
            await route.continue().catch(() => {});
        };
        await page.route('**/admin/admin-settings', instantSettings);

        await page.evaluate(() => {
            const source = document.querySelector('.fi-main > .fi-page');
            window.__fastFlashCount = 0;
            window.__fastBlankFrames = 0;
            window.__fastObs = new window.MutationObserver(() => {
                if (document.getElementById('admin-navigation-status')) {
                    window.__fastFlashCount += 1;
                } else if (source?.isConnected && (source.hidden || window.getComputedStyle(source).opacity === '0')) {
                    window.__fastBlankFrames += 1;
                }
            });
            window.__fastObs.observe(document.documentElement, {
                childList: true, subtree: true, attributes: true,
                attributeFilter: ['hidden', 'data-admin-skel-locked', 'data-admin-skel-staging'],
            });
        });
        await page.locator('a[href$="/admin/admin-settings"]:visible').first().click();
        await expect(page).toHaveURL(/\/admin\/admin-settings$/, { timeout: 10_000 });
        await page.waitForTimeout(250);
        const fastVisuals = await page.evaluate(() => {
            window.__fastObs?.disconnect();
            return { flashes: window.__fastFlashCount, blanks: window.__fastBlankFrames };
        });
        expect(fastVisuals.flashes, 'Fast (<100ms) navigation must NOT flash skeleton portal').toBe(0);
        expect(fastVisuals.blanks, 'Busy is immediate, but fast navigation must not blank the outgoing page').toBe(0);
        await page.unroute('**/admin/admin-settings', instantSettings);

        // 3. Known regions get inert geometry, not fabricated route values or controls.
        const checkHeldArchetype = async (fromPath, targetPattern, triggerClick) => {
            await gotoAdmin(page, fromPath);
            const g = createGate();
            let hit = false;
            const handler = async (route) => {
                if (isSpaNavigateRequest(route.request()) && !hit) {
                    hit = true;
                    g.markHit(route.request().url());
                    await g.gate;
                }
                await route.continue().catch(() => {});
            };
            await page.route(targetPattern, handler);
            await triggerClick();
            await g.hit;
            await expect(portal).toBeVisible({ timeout: 4_000 });
            const info = await page.evaluate(() => {
                const p = document.getElementById('admin-navigation-status');
                const subnav = document.querySelector('.fi-page-sub-navigation-sidebar');
                return {
                    archetype: p?.dataset.adminSkeletonArchetype || '',
                    scope: p?.dataset.adminSkeletonScope || '',
                    hasSubnavSkel: Boolean(p?.querySelector('.admin-skel-subnav')),
                    hasKpiGrid: Boolean(p?.querySelector('.admin-skel-kpi-grid')),
                    hasChartBars: Boolean(p?.querySelector('.admin-skel-chart-bars')),
                    portalLeft: p ? Math.round(p.getBoundingClientRect().left) : -1,
                    subnavRight: subnav ? Math.round(subnav.getBoundingClientRect().right) : -1,
                    inMain: Boolean(p?.closest('main#fi-main-content')),
                    status: p?.querySelector('[role="status"]')?.textContent || '',
                    statusIsSrOnly: Boolean(p?.querySelector('[role="status"]')?.classList.contains('fi-sr-only')),
                    shapeSections: p?.querySelectorAll('[data-admin-loading-shape="settings"] .admin-loading-field-section').length ?? 0,
                    overviewShapes: p?.querySelectorAll('[data-admin-loading-shape="overview"]').length ?? 0,
                    legacyPlaceholders: p?.querySelectorAll('.admin-skel-stack,.admin-skel-table-card,.admin-skel-kpi-grid,.admin-skel-chart-bars').length ?? 0,
                    shapeControls: p?.querySelectorAll('[data-admin-loading-shape] :is(button,input,select,textarea,a)').length ?? -1,
                    fakeContent: p?.querySelectorAll('.admin-skel-stack,.admin-shimmer,.admin-skel-table-card').length ?? -1,
                };
            });
            g.release();
            await expect(portal).toHaveCount(0, { timeout: 10_000 });
            await page.unroute(targetPattern, handler);
            return info;
        };

        const adminSettingsInfo = await checkHeldArchetype('/admin', '**/admin/admin-settings*', () =>
            page.locator('a[href$="/admin/admin-settings"]:visible').first().click(),
        );
        expect(adminSettingsInfo.archetype).toBe('status');
        expect(adminSettingsInfo.inMain).toBe(true);
        expect(adminSettingsInfo.fakeContent).toBe(0);
        expect(adminSettingsInfo.status).toContain('Đang mở');
        expect(adminSettingsInfo.hasSubnavSkel, 'admin-settings must NOT render system settings subnav skeleton').toBe(false);

        const dashboardInfo = await checkHeldArchetype('/admin/admin-settings', '**/admin', () =>
            page.locator('.fi-main-sidebar a[href$="/admin"]:visible').first().click(),
        );
        expect(dashboardInfo.archetype).toBe('overview');
        expect(dashboardInfo.overviewShapes).toBe(1);
        expect(dashboardInfo.legacyPlaceholders).toBe(0);
        expect(dashboardInfo.shapeControls).toBe(0);
        expect(dashboardInfo.hasKpiGrid, 'V2 dashboard skeleton must NOT show 4 fake KPI cards').toBe(false);
        expect(dashboardInfo.hasChartBars, 'V2 dashboard skeleton must NOT show fake bar chart').toBe(false);

        const apiDataInfo = await checkHeldArchetype('/admin', '**/admin/shopee-api-data*', async () => {
            await page.evaluate(() => window.Livewire?.navigate(`${window.location.origin}/admin/shopee-api-data`));
        });
        expect(apiDataInfo.archetype).toBe('status');
        expect(apiDataInfo.fakeContent).toBe(0);

        const settingsPaneInfo = await checkHeldArchetype('/admin/manage-settings/general', '**/admin/manage-settings/telegram*', () =>
            page.locator('.fi-page-sub-navigation-sidebar a[href*="/admin/manage-settings/telegram"]:visible').first().click(),
        );
        expect(settingsPaneInfo.archetype).toBe('settings');
        expect(settingsPaneInfo.shapeSections).toBeGreaterThan(0);
        expect(settingsPaneInfo.shapeControls).toBe(0);
        expect(settingsPaneInfo.statusIsSrOnly).toBe(true);
        expect(settingsPaneInfo.scope).toBe('settings-pane');
        if (settingsPaneInfo.subnavRight > 0) {
            expect(settingsPaneInfo.portalLeft, 'settings-pane portal must NOT cover subnav sidebar').toBeGreaterThanOrEqual(settingsPaneInfo.subnavRight - 2);
        }

        // 4. In-page table filter keeps search focus & caret and avoids competing Filament double-loading layer.
        await gotoAdmin(page, '/admin/cashback-orders');
        const searchInput = page.locator('.fi-ta-search-field input[type="search"]').first();
        await expect(searchInput).toBeVisible();

        const headersBefore = await page.locator('.fi-ta-table thead').innerText();
        const tableGate = createGate();
        let tableHit = false;
        const holdTableUpdate = async (route) => {
            if (route.request().method() === 'POST' && !tableHit) {
                tableHit = true;
                tableGate.markHit(route.request().url());
                await tableGate.gate;
            }
            await route.continue().catch(() => {});
        };
        await page.route('**/livewire*/update', holdTableUpdate);

        await searchInput.click();
        await searchInput.fill('V2-MULTI');
        await tableGate.hit;

        const tableMask = page.locator('.fi-ta-content-ctn[data-admin-ta-skel="visible"]');
        await expect(tableMask).toBeVisible({ timeout: 4_000 });
        const filterState = await page.evaluate(() => {
            const input = document.querySelector('.fi-ta-search-field input[type="search"]');
            const ctn = document.querySelector('.fi-ta-content-ctn[data-admin-ta-skel="visible"]');
            const value = ctn?.querySelector('.fi-ta-row .fi-ta-text');
            const spinner = ctn?.querySelector('.fi-ta-content-loading-indicator');
            return {
                focused: document.activeElement === input,
                caret: input?.selectionStart ?? -1,
                overlayCount: document.querySelectorAll('.admin-ta-skeleton-overlay').length,
                headers: ctn?.querySelector('thead')?.innerText,
                recordInert: Boolean(ctn?.querySelector('tbody')?.inert),
                valueColor: value ? window.getComputedStyle(value).color : '',
                hasCompetingSpinner: Boolean(spinner && window.getComputedStyle(spinner).display !== 'none' && spinner.getBoundingClientRect().height > 0),
            };
        });
        expect(filterState.focused, 'Search input must keep focus during table load').toBe(true);
        expect(filterState.caret, 'Search input must keep caret position').toBe(8);
        expect(filterState.overlayCount).toBe(0);
        expect(filterState.headers).toBe(headersBefore);
        expect(filterState.recordInert).toBe(true);
        expect(filterState.valueColor).toBe('rgba(0, 0, 0, 0)');
        expect(filterState.hasCompetingSpinner).toBe(false);

        tableGate.release();
        await expect(tableMask).toHaveCount(0, { timeout: 6_000 });
        await page.unroute('**/livewire*/update', holdTableUpdate);
        expect(await page.evaluate(() => document.activeElement === document.querySelector('.fi-ta-search-field input[type="search"]'))).toBe(true);
    } finally {
        await dark1920.context.close();
    }

    // 5. Mobile table skeleton uses stacked label-value cards instead of horizontal desktop table header.
    const mobile = await openAdminContext(browser, {
        authState: auth.statePath,
        viewport: { width: 390, height: 844 },
        isMobile: true,
        hasTouch: true,
    });
    try {
        const { page } = mobile;
        await gotoAdmin(page, '/admin');
        const g = createGate();
        let hit = false;
        const holdMobileTable = async (route) => {
            if (isSpaNavigateRequest(route.request()) && !hit) {
                hit = true;
                g.markHit(route.request().url());
                await g.gate;
            }
            await route.continue().catch(() => {});
        };
        await page.route('**/admin/withdrawals*', holdMobileTable);
        await page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).first().click();
        await g.hit;
        const portal = page.locator('#admin-navigation-status');
        await expect(portal).toBeVisible({ timeout: 4_000 });
        await expect(portal.locator('[role="status"]')).toContainText('Đang mở');
        const pendingTable = portal.locator('[data-admin-loading-shape="table"] .admin-loading-table');
        await expect(pendingTable.locator('thead > .fi-ta-table-stacked-header-row')).toBeVisible();
        await expect(pendingTable.locator('thead > tr:not(.fi-ta-table-stacked-header-row)')).toBeHidden();
        await expect(pendingTable.locator('tbody .admin-loading-table-mobile-label').first()).toBeVisible();
        await expect(pendingTable.locator('tbody .fi-ta-cell-content .admin-loading-bar').first()).toBeVisible();
        await expect(pendingTable.locator('thead :is(select, input, button, [role="button"], [tabindex])')).toHaveCount(0);
        await expect(portal.locator('.admin-skel-table-head,.admin-skel-mobile-card,.admin-skel-table-row')).toHaveCount(0);
        await expect(page.locator('main > .fi-page')).toBeHidden();
        g.release();
        await expect(page).toHaveURL(/\/admin\/withdrawals/);
        await expect(portal).toHaveCount(0, { timeout: 10_000 });
        await expect(page.locator('.fi-ta-row .fi-ta-cell-label').first()).toBeVisible();
        expect(await page.locator('.fi-ta-row').first().locator('.fi-ta-cell-label').allTextContents()).toContain('Mã CK');
        await page.unroute('**/admin/withdrawals*', holdMobileTable);
    } finally {
        await mobile.context.close();
    }

    // 6. Reduced motion disables shimmer animation and portal fade transition.
    const reduced = await openAdminContext(browser, {
        authState: auth.statePath,
        reducedMotion: 'reduce',
    });
    try {
        const { page } = reduced;
        await gotoAdmin(page, '/admin');
        const g = createGate();
        let hit = false;
        const holdReduced = async (route) => {
            if (isSpaNavigateRequest(route.request()) && !hit) {
                hit = true;
                g.markHit(route.request().url());
                await g.gate;
            }
            await route.continue().catch(() => {});
        };
        await page.route('**/admin/withdrawals*', holdReduced);
        await page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).first().click();
        await g.hit;
        const portal = page.locator('#admin-navigation-status');
        await expect(portal).toBeVisible({ timeout: 4_000 });
        const reducedStyle = await page.evaluate(() => {
            const p = document.getElementById('admin-navigation-status');
            const shape = p?.querySelector('[data-admin-loading-shape="table"]');
            const bar = shape?.querySelector('.admin-shimmer');
            return {
                shapeAnimation: shape ? window.getComputedStyle(shape).animationName : 'missing',
                shimmerAnimation: bar ? window.getComputedStyle(bar, '::after').animationName : 'missing',
                spinnerCount: p?.querySelectorAll('.admin-nav-wait-dot').length ?? -1,
                portalTransition: p ? Number.parseFloat(window.getComputedStyle(p).transitionDuration) : 0,
            };
        });
        expect(reducedStyle.shapeAnimation).toBe('none');
        expect(reducedStyle.shimmerAnimation).toBe('none');
        expect(reducedStyle.spinnerCount).toBe(0);
        expect(reducedStyle.portalTransition).toBeLessThanOrEqual(0.001);
        g.release();
        await expect(portal).toHaveCount(0, { timeout: 10_000 });
        await page.unroute('**/admin/withdrawals*', holdReduced);
    } finally {
        await reduced.context.close();
    }
});

test('A5 (R6/R7) zero toolbar/header/tab overlap across 8 widths, single-line transfer code, compact mobile cards, and Worker 390px containment', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    test.setTimeout(180_000);

    const { context, page, errors } = await openAdminContext(browser, { authState: auth.statePath });
    try {
        const measureListOverlaps = async () => page.evaluate(() => {
            const visible = (el) => {
                const r = el.getBoundingClientRect();
                return r.width > 1 && r.height > 1 && window.getComputedStyle(el).visibility !== 'hidden';
            };
            const overlap = (a, b) => {
                const dx = Math.min(a.right, b.right) - Math.max(a.left, b.left);
                const dy = Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top);
                return dx > 2 && dy > 2 ? { dx: Math.round(dx), dy: Math.round(dy) } : null;
            };
            const controls = Array.from(document.querySelectorAll(
                'main .fi-ta-header-toolbar button, main .fi-ta-header-toolbar input, main .fi-ta-header-toolbar .fi-input-wrp, main .fi-ta-header-toolbar .fi-dropdown-trigger',
            )).filter(visible);
            const heads = Array.from(document.querySelectorAll('main thead th')).filter(visible);
            const tabs = Array.from(document.querySelectorAll('main .fi-tabs-item')).filter(visible);
            const issues = [];
            for (const ctrl of controls) {
                const cr = ctrl.getBoundingClientRect();
                const cLabel = (ctrl.getAttribute('aria-label') || ctrl.textContent || ctrl.className || '').trim().slice(0, 32);
                for (const th of heads) {
                    const hit = overlap(cr, th.getBoundingClientRect());
                    if (hit) issues.push({ type: 'toolbar-vs-th', ctrl: cLabel, target: th.textContent.trim().slice(0, 28), ...hit });
                }
                for (const tab of tabs) {
                    const hit = overlap(cr, tab.getBoundingClientRect());
                    if (hit) issues.push({ type: 'toolbar-vs-tab', ctrl: cLabel, target: tab.textContent.trim().slice(0, 28), ...hit });
                }
            }
            return {
                issues,
                overflow: document.documentElement.scrollWidth - window.innerWidth,
            };
        });

        // 1. Withdrawals across all 8 widths.
        for (const width of [1920, 1440, 1366, 1280, 1024, 820, 390, 320]) {
            await page.setViewportSize({ width, height: width < 500 ? 844 : 900 });
            await gotoAdmin(page, '/admin/withdrawals?tab=pending');
            await expect(page.locator('.fi-ta-row').first()).toBeVisible({ timeout: 15_000 });
            const res = await measureListOverlaps();
            expect(res.issues, `Withdrawals overlap at ${width}px: ${JSON.stringify(res.issues)}`).toEqual([]);
            expect(res.overflow, `Withdrawals overflow at ${width}px`).toBeLessThanOrEqual(1);

            if (width === 1440 || width === 1280) {
                const codeMetrics = await page.evaluate(() => {
                    const cell = Array.from(document.querySelectorAll('.fi-ta-row .fi-ta-cell')).find((el) =>
                        (el.textContent || '').includes('WD-FIX-003'),
                    );
                    if (!cell) return null;
                    const walker = document.createTreeWalker(cell, 4);
                    let node = walker.nextNode();
                    while (node) {
                        if ((node.textContent || '').includes('WD-FIX-003')) {
                            const range = document.createRange();
                            range.selectNodeContents(node);
                            const rects = range.getClientRects();
                            return { lineCount: rects.length, height: Math.round(range.getBoundingClientRect().height) };
                        }
                        node = walker.nextNode();
                    }
                    return null;
                });
                expect(codeMetrics, `WD-FIX-003 cell missing at ${width}px`).toBeTruthy();
                expect(codeMetrics.lineCount, `WD-FIX-003 wrapped into ${codeMetrics.lineCount} lines at ${width}px`).toBe(1);
            }

            if (width === 390) {
                const rowHeights = await page.evaluate(() =>
                    Array.from(document.querySelectorAll('.fi-ta-row')).map((r) => Math.round(r.getBoundingClientRect().height)),
                );
                for (const h of rowHeights) {
                    expect(h, `Mobile withdrawal card too tall (${h}px, expected <=420px)`).toBeLessThanOrEqual(420);
                }
            }
        }

        // 2. Other tabbed lists: VIP Subscriptions, Referrals, Privacy Requests across critical desktop/tablet/mobile widths.
        for (const path of ['/admin/vip-subscriptions', '/admin/referrals', '/admin/privacy-requests']) {
            for (const width of [1440, 1280, 1024, 390]) {
                await page.setViewportSize({ width, height: width < 500 ? 844 : 900 });
                await gotoAdmin(page, path);
                const res = await measureListOverlaps();
                expect(res.issues, `${path} overlap at ${width}px: ${JSON.stringify(res.issues)}`).toEqual([]);
                expect(res.overflow, `${path} overflow at ${width}px`).toBeLessThanOrEqual(1);
            }
        }

        // 3. Worker page at 390x844: NO child clipped past viewport; all buttons clickable inside viewport.
        await page.setViewportSize({ width: 390, height: 844 });
        await gotoAdmin(page, '/admin/shopee-browser-worker');
        const workerAudit = await page.evaluate(() => {
            const innerW = window.innerWidth;
            const heading = Array.from(document.querySelectorAll('main p, main h2, main h3')).find((el) =>
                (el.textContent || '').trim() === 'Phiên Cookie Shopee Affiliate',
            );
            const card = heading?.closest('.rounded-xl, .fi-section, section') || heading?.parentElement;
            const cardRect = card ? card.getBoundingClientRect() : null;
            const clippedChildren = [];
            if (card) {
                for (const el of [card, ...card.querySelectorAll('*')]) {
                    const r = el.getBoundingClientRect();
                    if (r.width <= 0 || r.height <= 0) continue;
                    const inScrollable = Boolean(el.closest('[data-admin-scroll], .overflow-x-auto'));
                    if (!inScrollable && r.right > innerW + 1) {
                        clippedChildren.push({
                            tag: el.tagName,
                            cls: String(el.className || '').slice(0, 60),
                            right: Math.round(r.right),
                            innerW,
                        });
                    }
                }
            }
            const mainButtons = Array.from(document.querySelectorAll('main button, main a.fi-btn'))
                .filter((el) => el.getBoundingClientRect().width > 0 && el.getBoundingClientRect().height > 0)
                .map((el) => {
                    const r = el.getBoundingClientRect();
                    return {
                        label: (el.innerText || el.getAttribute('aria-label') || '').trim().slice(0, 40),
                        left: Math.round(r.left),
                        right: Math.round(r.right),
                    };
                });
            const offscreenButtons = mainButtons.filter((b) => b.left < 0 || b.right > innerW + 1);
            return {
                docOverflow: document.documentElement.scrollWidth - innerW,
                cardRight: cardRect ? Math.round(cardRect.right) : -1,
                clippedChildren: clippedChildren.slice(0, 10),
                offscreenButtons,
            };
        });
        expect(workerAudit.docOverflow).toBeLessThanOrEqual(1);
        expect(workerAudit.cardRight, `Worker Cookie card bleeds to x=${workerAudit.cardRight} > 391`).toBeLessThanOrEqual(391);
        expect(workerAudit.clippedChildren, `Clipped Worker children: ${JSON.stringify(workerAudit.clippedChildren)}`).toEqual([]);
        expect(workerAudit.offscreenButtons, `Offscreen Worker buttons: ${JSON.stringify(workerAudit.offscreenButtons)}`).toEqual([]);

        // 4. Financial & Analytics tables have keyboard-focusable horizontal scroll container on mobile without page overflow.
        for (const reportPath of ['/admin/executive-profit', '/admin/analytics']) {
            await gotoAdmin(page, reportPath);
            // Analytics loads its real report in a separate wire:init request. Measure the report, not its placeholder.
            await expect(page.locator('[data-analytics-skeleton="initial"]')).toHaveCount(0, { timeout: 15_000 });
            await expect(page.locator('.shopee-admin-analytics__table-wrap').first()).toBeAttached({ timeout: 15_000 });
            await assertNoOverflow(page, `mobile ${reportPath}`);
            const summary = page.locator('details.shopee-admin-analytics__details summary').first();
            if (await summary.isVisible().catch(() => false)) {
                await summary.click();
            }
            const scrollMeta = await page.evaluate(() => {
                const wraps = Array.from(document.querySelectorAll('.shopee-admin-analytics__table-wrap'));
                return wraps.map((w) => ({
                    tabindex: w.getAttribute('tabindex'),
                    overflowX: window.getComputedStyle(w).overflowX,
                    role: w.getAttribute('role'),
                }));
            });
            expect(scrollMeta.length, `${reportPath} should have table-wrap`).toBeGreaterThan(0);
            expect(scrollMeta.every((m) => m.tabindex === '0'), `${reportPath} scroll table wraps must be keyboard-focusable (tabindex="0"): ${JSON.stringify(scrollMeta)}`).toBe(true);
        }

        expect(errors).toEqual([]);
    } finally {
        await context.close();
    }
});

test('A6 (R3) mobile withdrawal approval places member, recipient/bank/account, amounts, and risk/status STRICTLY before decision buttons', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    test.setTimeout(90_000);

    const { context, page, errors } = await openAdminContext(browser, {
        authState: auth.statePath,
        viewport: { width: 390, height: 844 },
        isMobile: true,
        hasTouch: true,
    });
    try {
        await gotoAdmin(page, '/admin/withdrawals/3');
        await expect(page.locator('h1')).toHaveText('Lệnh rút tiền · WD-FIX-003');

        const order = await page.evaluate(() => {
            const findByText = (pattern) => {
                const candidates = Array.from(document.querySelectorAll('main *')).filter((el) => {
                    if (el.children.length > 2) return false;
                    const r = el.getBoundingClientRect();
                    return r.width > 0 && r.height > 0 && pattern.test((el.textContent || '').trim());
                });
                return candidates[0] || null;
            };
            const findBtn = (label) => Array.from(document.querySelectorAll('main button')).find((el) =>
                (el.innerText || '').trim() === label && el.getBoundingClientRect().height > 0,
            ) || null;

            const nodes = {
                code: findByText(/^WD-FIX-003$/),
                member: findByText(/\(u\d+\)/),
                recipient: findByText(/NGUYEN VAN AN/),
                bank: findByText(/Vietcombank/),
                account: findByText(/123400001234/),
                gross: findByText(/500\.000/),
                fee: findByText(/4\.000/),
                net: findByText(/496\.000/),
                status: findByText(/Chờ duyệt/),
                approve: findBtn('Đã chuyển khoản'),
                reject: findBtn('Từ chối & Hoàn tiền'),
            };

            const yOf = (el) => (el ? Math.round(el.getBoundingClientRect().top + window.scrollY) : null);
            const precedesInDom = (a, b) => Boolean(a && b && (a.compareDocumentPosition(b) & 4));

            const focusables = Array.from(document.querySelectorAll('main a[href], main button:not([disabled]), main input:not([disabled]), main summary, main [tabindex]:not([tabindex="-1"])'))
                .filter((el) => el.getBoundingClientRect().width > 0 && el.getBoundingClientRect().height > 0);
            const approveTabIdx = nodes.approve ? focusables.indexOf(nodes.approve) : -1;
            const rejectTabIdx = nodes.reject ? focusables.indexOf(nodes.reject) : -1;
            const copyBtns = focusables.filter((el) => /Sao chép/i.test(el.getAttribute('aria-label') || el.innerText || ''));
            const lastCopyTabIdx = copyBtns.length ? Math.max(...copyBtns.map((b) => focusables.indexOf(b))) : -1;

            return {
                y: Object.fromEntries(Object.entries(nodes).map(([k, el]) => [k, yOf(el)])),
                domPrecedesApprove: {
                    code: precedesInDom(nodes.code, nodes.approve),
                    member: precedesInDom(nodes.member, nodes.approve),
                    recipient: precedesInDom(nodes.recipient, nodes.approve),
                    bank: precedesInDom(nodes.bank, nodes.approve),
                    account: precedesInDom(nodes.account, nodes.approve),
                    gross: precedesInDom(nodes.gross, nodes.approve),
                    fee: precedesInDom(nodes.fee, nodes.approve),
                    net: precedesInDom(nodes.net, nodes.approve),
                    status: precedesInDom(nodes.status, nodes.approve),
                },
                domPrecedesReject: {
                    recipient: precedesInDom(nodes.recipient, nodes.reject),
                    net: precedesInDom(nodes.net, nodes.reject),
                },
                tabOrder: { approveTabIdx, rejectTabIdx, lastCopyTabIdx },
            };
        });

        // Visual Y coordinates: ALL critical details MUST appear strictly ABOVE decision buttons.
        for (const key of ['code', 'member', 'recipient', 'bank', 'account', 'gross', 'fee', 'net', 'status']) {
            expect(order.y[key], `Missing element ${key}`).not.toBeNull();
            expect(order.y.approve, 'Missing Đã chuyển khoản button').not.toBeNull();
            expect(order.y[key], `${key} (y=${order.y[key]}) must appear above Đã chuyển khoản (y=${order.y.approve})`).toBeLessThan(order.y.approve);
            expect(order.y[key], `${key} (y=${order.y[key]}) must appear above Từ chối & Hoàn tiền (y=${order.y.reject})`).toBeLessThan(order.y.reject);
            expect(order.domPrecedesApprove[key], `${key} must precede Đã chuyển khoản in DOM order`).toBe(true);
        }
        expect(order.domPrecedesReject.recipient).toBe(true);
        expect(order.domPrecedesReject.net).toBe(true);

        // Tab order: copy/info controls come BEFORE decision buttons.
        expect(order.tabOrder.approveTabIdx).toBeGreaterThan(order.tabOrder.lastCopyTabIdx);
        expect(order.tabOrder.rejectTabIdx).toBeGreaterThan(order.tabOrder.lastCopyTabIdx);

        // Open confirmation modal, verify details, cancel without mutating financial data.
        const approveBtn = page.getByRole('button', { name: 'Đã chuyển khoản', exact: true });
        await approveBtn.scrollIntoViewIfNeeded();
        await approveBtn.click();
        const modal = page.locator('.fi-modal-window-ctn:visible');
        await expect(modal).toBeVisible();
        await expect(modal).toContainText('WD-FIX-003');
        await expect(modal).toContainText('496.000đ');
        await expect(modal).toContainText('123400001234');
        await expect(modal).toContainText('NGUYEN VAN AN');
        await page.keyboard.press('Escape');
        await expect(modal).toHaveCount(0);
        await expect(page.locator('.fi-header-subheading')).toContainText('Chờ duyệt');

        await assertNoOverflow(page, 'A6 mobile withdrawal detail');
        expect(errors).toEqual([]);
    } finally {
        await context.close();
    }
});

test('A7 (R8) centered native dialogs, WCAG >=4.5:1 button contrast across themes, visible Vietnamese skip link, and V2 login palette', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    test.setTimeout(150_000);

    // 1. Native <dialog> centering on desktop (1440x900) and mobile (390x844), plus WCAG contrast on settings & withdrawal buttons in light & dark modes.
    for (const colorScheme of ['light', 'dark']) {
        const session = await openAdminContext(browser, {
            authState: auth.statePath,
            viewport: { width: 1440, height: 900 },
            colorScheme,
        });
        try {
            const { page } = session;

            // Skip link check (first Tab on /admin).
            if (colorScheme === 'light') {
                await gotoAdmin(page, '/admin');
                await page.keyboard.press('Tab');
                const skip = await page.evaluate(() => {
                    const el = document.activeElement;
                    const s = el ? window.getComputedStyle(el) : null;
                    const r = el ? el.getBoundingClientRect() : null;
                    return {
                        tag: el?.tagName,
                        label: (el?.textContent || '').trim(),
                        clip: s?.clip,
                        width: r ? Math.round(r.width) : 0,
                        height: r ? Math.round(r.height) : 0,
                        left: r ? Math.round(r.left) : -1,
                        top: r ? Math.round(r.top) : -1,
                    };
                });
                expect(skip.tag).toBe('A');
                expect(skip.label, 'Skip link must be localized in Vietnamese').not.toMatch(/^Skip to content$/i);
                expect(skip.label).toMatch(/bỏ qua|chuyển tới nội dung|đi tới nội dung/i);
                expect(skip.clip, 'Focused skip link must not be clip: rect(0px, 0px, 0px, 0px)').not.toBe('rect(0px, 0px, 0px, 0px)');
                expect(skip.width, `Focused skip link width too small (${skip.width}px)`).toBeGreaterThanOrEqual(80);
                expect(skip.height, `Focused skip link height too small (${skip.height}px)`).toBeGreaterThanOrEqual(28);
                expect(skip.left).toBeGreaterThanOrEqual(0);
                expect(skip.top).toBeGreaterThanOrEqual(0);

                await page.keyboard.press('Enter');
                await page.waitForTimeout(150);
                const afterSkip = await page.evaluate(() => ({
                    tag: document.activeElement?.tagName,
                    id: document.activeElement?.id,
                    inMain: Boolean(document.activeElement?.closest('main')),
                }));
                expect(afterSkip.tag === 'MAIN' || afterSkip.inMain, `Skip link Enter must focus main content: ${JSON.stringify(afterSkip)}`).toBe(true);
            }

            // Admin Settings: contrast across blue/indigo/clay accents + centered dialogs on desktop & 390px.
            await gotoAdmin(page, '/admin/admin-settings');
            await page.locator('[data-admin-action="font-inc"]').click();

            for (const accent of ['blue', 'indigo', 'clay']) {
                await page.locator(`[data-admin-setting="accent"][data-value="${accent}"]`).click();
                await page.waitForTimeout(80);
                for (const sel of ['[data-admin-action="save-settings"]', '[data-admin-action="open-example-dialog"]']) {
                    const c = await measureContrast(page.locator(sel).first());
                    expect(c.ratio, `${colorScheme}/${accent} ${c.text} contrast ${c.ratio} < 4.5 (${c.colorRaw} on ${c.bgRaw})`).toBeGreaterThanOrEqual(4.5);
                }
                if (accent === 'blue' && colorScheme === 'light') {
                    const saveC = await measureContrast(page.locator('[data-admin-action="save-settings"]').first());
                    expect(saveC.fg.r, 'Blue primary button text must be white (#ffffff)').toBeGreaterThanOrEqual(245);
                    expect(saveC.fg.g).toBeGreaterThanOrEqual(245);
                    expect(saveC.fg.b).toBeGreaterThanOrEqual(245);
                }
            }
            await page.locator('[data-admin-setting="accent"][data-value="blue"]').click();

            // Check #admin-restore-dialog contrast and centering (desktop).
            const assertDialogCentered = async (dialogLocator, label) => {
                await expect(dialogLocator).toBeVisible();
                const box = await dialogLocator.evaluate((el) => {
                    const r = el.getBoundingClientRect();
                    return {
                        left: r.left,
                        top: r.top,
                        right: r.right,
                        bottom: r.bottom,
                        width: r.width,
                        height: r.height,
                        vw: window.innerWidth,
                        vh: window.innerHeight,
                    };
                });
                expect(box.left, `${label} left margin < 12px`).toBeGreaterThanOrEqual(12);
                expect(box.top, `${label} top margin < 12px`).toBeGreaterThanOrEqual(12);
                expect(box.vw - box.right, `${label} right margin < 12px`).toBeGreaterThanOrEqual(12);
                expect(box.vh - box.bottom, `${label} bottom margin < 12px`).toBeGreaterThanOrEqual(12);
                expect(Math.abs((box.left + box.width / 2) - box.vw / 2), `${label} not horizontally centered`).toBeLessThanOrEqual(24);
                expect(Math.abs((box.top + box.height / 2) - box.vh / 2), `${label} not vertically centered`).toBeLessThanOrEqual(48);
            };

            await page.locator('[data-admin-action="open-restore"]').click();
            const restoreDialog = page.locator('#admin-restore-dialog');
            await assertDialogCentered(restoreDialog, `${colorScheme} desktop restore-dialog`);
            const restorePrimary = await measureContrast(restoreDialog.locator('[data-admin-action="confirm-restore"]'));
            expect(restorePrimary.ratio, `${colorScheme} restore primary contrast ${restorePrimary.ratio} < 4.5`).toBeGreaterThanOrEqual(4.5);
            await restoreDialog.locator('[data-admin-action="cancel-restore"]').click();

            // Check #admin-leave-dialog centering (desktop).
            await page.locator('.admin-settings-head .admin-back-link').click();
            const leaveDialog = page.locator('#admin-leave-dialog');
            await assertDialogCentered(leaveDialog, `${colorScheme} desktop leave-dialog`);
            await leaveDialog.locator('[data-admin-action="leave-stay"]').click();

            // Check dialog centering at 390x844 mobile.
            if (colorScheme === 'light') {
                await page.setViewportSize({ width: 390, height: 844 });
                await page.waitForTimeout(120);
                await page.locator('[data-admin-action="open-restore"]').click();
                await assertDialogCentered(restoreDialog, 'mobile-390 restore-dialog');
                await restoreDialog.locator('[data-admin-action="cancel-restore"]').click();
                await page.setViewportSize({ width: 1440, height: 900 });
            }

            await page.locator('[data-admin-action="cancel-settings"]').click();

            // Withdrawal detail: success & danger button contrast >= 4.5 in light and dark modes.
            await gotoAdmin(page, '/admin/withdrawals/3');
            const approveContrast = await measureContrast(page.getByRole('button', { name: 'Đã chuyển khoản', exact: true }));
            const rejectContrast = await measureContrast(page.getByRole('button', { name: 'Từ chối & Hoàn tiền', exact: true }));
            expect(approveContrast.ratio, `${colorScheme} Đã chuyển khoản contrast ${approveContrast.ratio} < 4.5 (${approveContrast.colorRaw} on ${approveContrast.bgRaw})`).toBeGreaterThanOrEqual(4.5);
            expect(rejectContrast.ratio, `${colorScheme} Từ chối & Hoàn tiền contrast ${rejectContrast.ratio} < 4.5 (${rejectContrast.colorRaw} on ${rejectContrast.bgRaw})`).toBeGreaterThanOrEqual(4.5);

            await page.getByRole('button', { name: 'Đã chuyển khoản', exact: true }).click();
            const confirmBtn = page.getByRole('button', { name: 'Xác nhận đã chuyển khoản', exact: true });
            await expect(confirmBtn).toBeVisible();
            const confirmContrast = await measureContrast(confirmBtn);
            expect(confirmContrast.ratio, `${colorScheme} Xác nhận đã chuyển khoản contrast ${confirmContrast.ratio} < 4.5`).toBeGreaterThanOrEqual(4.5);
            await page.keyboard.press('Escape');

            expect(session.errors).toEqual([]);
        } finally {
            await session.context.close();
        }
    }

    // 2. /admin/login uses V2 neutral/blue palette instead of legacy Stone brown / orange in light & dark modes.
    for (const colorScheme of ['light', 'dark']) {
        const guest = await browser.newContext({
            viewport: { width: 1440, height: 900 },
            colorScheme,
            locale: 'vi-VN',
        });
        const page = await guest.newPage();
        try {
            await page.goto(`${ORIGIN}/admin/login`);
            const submit = page.getByRole('button', { name: 'Tiếp tục' });
            await expect(submit).toBeVisible();
            const submitContrast = await measureContrast(submit);
            expect(submitContrast.ratio, `${colorScheme} login button contrast ${submitContrast.ratio} < 4.5`).toBeGreaterThanOrEqual(4.5);

            // Must NOT use legacy Shopee red-orange (#ee4d2d / #d13d22) on login primary button.
            const isLegacyOrange = submitContrast.bg.r >= 180 && submitContrast.bg.g <= 115 && submitContrast.bg.b <= 90;
            expect(isLegacyOrange, `${colorScheme} /admin/login submit button still uses legacy orange (${submitContrast.bgRaw})`).toBe(false);

            if (colorScheme === 'dark') {
                const darkPalette = await page.evaluate(() => {
                    const bodyBg = window.getComputedStyle(document.body).backgroundColor;
                    const mainEl = document.querySelector('.fi-simple-main');
                    const mainBg = mainEl ? window.getComputedStyle(mainEl).backgroundColor : '';
                    return { bodyBg, mainBg };
                });
                expect(darkPalette.bodyBg, 'Dark login body must not use legacy Stone #181716').not.toBe('rgb(24, 23, 22)');
                expect(darkPalette.mainBg, 'Dark login card must not use legacy Stone #232220').not.toBe('rgb(35, 34, 32)');
            }
        } finally {
            await guest.close();
        }
    }
});
