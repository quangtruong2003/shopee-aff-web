import { chromium, expect } from '@playwright/test';
import { randomBytes } from 'node:crypto';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

export const V2_PORT = Number(process.env.BROWSER_TEST_V2_PORT || 8099);
export const ORIGIN = `http://localhost:${V2_PORT}`;
export const FIXTURE_PASSWORD = 'browser-fixture-123';

export function expectNear(actual, target, tolerance, label) {
    expect(Math.abs(actual - target), `${label}: expected ${target} ± ${tolerance}, got ${actual}`).toBeLessThanOrEqual(tolerance);
}

export function trackErrors(page) {
    const errors = [];
    page.on('pageerror', (error) => errors.push(`pageerror: ${error.message}`));
    page.on('console', (message) => {
        if (message.type() === 'error') errors.push(`console: ${message.text()}`);
    });
    return errors;
}

export async function waitRuntime(page) {
    await page.waitForFunction(() => Boolean(window.__ADMIN_PREFS_RUNTIME) && typeof window.__adminPrefsBeforeNavigate === 'function', null, { timeout: 20_000 });
    await page.waitForTimeout(120);
}

export async function closePasskeyNudge(page) {
    const nudge = page.locator('.fi-no-notification', { hasText: 'Đăng nhập an toàn hơn với passkey' });
    if (!(await nudge.isVisible().catch(() => false))) {
        await nudge.waitFor({ state: 'visible', timeout: 800 }).catch(() => {});
    }
    if (await nudge.isVisible().catch(() => false)) {
        await nudge.getByRole('button', { name: 'Đóng thông báo' }).click().catch(() => {});
        await nudge.waitFor({ state: 'hidden', timeout: 2000 }).catch(() => {});
    }
}

export async function loginAdmin(page, email, password = FIXTURE_PASSWORD) {
    await page.goto(`${ORIGIN}/admin/login`);
    await page.getByLabel('Email quản trị').fill(email);
    await page.getByRole('button', { name: 'Tiếp tục' }).click();
    const passwordInput = page.locator('input[autocomplete=current-password]');
    await expect(passwordInput).toBeVisible({ timeout: 10_000 });
    await passwordInput.fill(password);
    const submit = page.getByRole('button', { name: 'Đăng nhập', exact: true });
    await submit.click();

    const rateLimitAlert = page.locator('.fi-no-notification', { hasText: 'Quá nhiều lần đăng nhập' });
    const outcome = await Promise.race([
        page.waitForURL((url) => !url.pathname.endsWith('/login'), { timeout: 15_000 }).then(() => 'ok'),
        rateLimitAlert.waitFor({ state: 'visible', timeout: 15_000 }).then(() => 'throttled'),
    ]);
    if (outcome === 'throttled') {
        const text = (await rateLimitAlert.textContent()) || '';
        const seconds = Number(text.match(/(\d+)\s*giây/i)?.[1] || 10);
        await page.waitForTimeout((Math.min(Math.max(seconds, 1), 65) + 1) * 1000);
        await submit.click();
        await page.waitForURL((url) => !url.pathname.endsWith('/login'), { timeout: 20_000 });
    }
    await page.waitForTimeout(450);
    await closePasskeyNudge(page);
}

export async function logoutAdmin(page) {
    await closePasskeyNudge(page);
    await page.locator('.fi-user-menu-trigger').click();
    const logout = page.locator('.fi-dropdown-panel button:visible', { hasText: 'Đăng xuất' }).last();
    await expect(logout).toBeVisible();
    await logout.click();
    await page.waitForURL(/\/admin\/login/, { timeout: 15_000 });
}

export async function openAdminContext(browser, { authState = null, viewport = { width: 1440, height: 900 }, colorScheme = 'light', reducedMotion = 'no-preference', isMobile = false, hasTouch = false, init = null, storage = null } = {}) {
    const options = {
        viewport,
        colorScheme,
        reducedMotion,
        deviceScaleFactor: 1,
        isMobile,
        hasTouch,
        locale: 'vi-VN',
    };
    if (authState) options.storageState = authState;
    const context = await browser.newContext(options);
    context.setDefaultTimeout(15_000);
    context.setDefaultNavigationTimeout(45_000);
    if (init) await context.addInitScript(init);
    if (storage) await context.addInitScript(storage);
    const page = await context.newPage();
    const errors = trackErrors(page);
    return { context, page, errors };
}

export async function createV2LoginContext(browser) {
    const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'vi-VN' });
    context.setDefaultTimeout(15_000);
    context.setDefaultNavigationTimeout(45_000);

    // Independent fixture logins represent separate clients, not repeated attempts from one IP.
    const client = '2001:db8:0:0:' + randomBytes(8).toString('hex').match(/.{4}/g).join(':');
    await context.route(url => url.origin === ORIGIN && url.pathname.startsWith('/livewire'), async route => {
        if (route.request().method() !== 'POST') return route.continue();
        return route.continue({
            headers: { ...await route.request().allHeaders(), 'x-browser-fixture-client': client },
        });
    });
    return context;
}

export async function createV2AuthState(browser, email = 'browser-admin-desktop@example.test') {
    const context = await createV2LoginContext(browser);
    const dir = mkdtempSync(join(tmpdir(), 'shopee-v2-auth-'));
    const statePath = join(dir, 'state.json');
    const cleanup = () => rmSync(dir, { recursive: true, force: true });
    try {
        const page = await context.newPage();
        await loginAdmin(page, email);
        await waitRuntime(page);
        await page.goto(`${ORIGIN}/admin`);
        await waitRuntime(page);
        await context.storageState({ path: statePath });
        return { statePath, cleanup };
    } catch (error) {
        cleanup();
        throw error;
    } finally {
        await context.close();
    }
}

export async function assertNoOverflow(page, label) {
    const metrics = await page.evaluate(() => ({
        scrollWidth: document.documentElement.scrollWidth,
        innerWidth: window.innerWidth,
    }));
    expect(metrics.scrollWidth, `${label} overflow (${metrics.scrollWidth} > ${metrics.innerWidth})`).toBeLessThanOrEqual(metrics.innerWidth);
}

export async function gotoAdmin(page, path = '/admin') {
    await page.goto(`${ORIGIN}${path}`);
    await waitRuntime(page);
}

export async function clickSidebarGroup(page, label) {
    const group = page.locator(`.fi-sidebar-group[data-group-label="${label}"]`);
    await group.locator('.fi-sidebar-group-btn').click();
    return group;
}

export async function groupExpanded(page, label) {
    return page.locator(`.fi-sidebar-group[data-group-label="${label}"] .fi-sidebar-group-collapse-btn`).getAttribute('aria-expanded');
}

export { chromium };
