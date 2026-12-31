import { chromium, expect, test } from '@playwright/test';
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { ORIGIN, loginAdmin } from './admin-v2-helpers.mjs';

test('A7 real Chromium tab zoom at 200% reflows the shell and keeps navigation usable', async ({ browserName }, info) => {
    void browserName; // This case launches its own persistent fixture Chromium.
    test.skip(info.project.name !== 'desktop', 'This test starts its own disposable desktop Chromium.');
    test.setTimeout(120_000);
    expect(new URL(ORIGIN).hostname).toBe('localhost');
    const scratch = mkdtempSync(join(tmpdir(), 'admin-v3-fixture-zoom-'));
    const extension = join(scratch, 'zoom-probe');
    mkdirSync(extension);
    // No user profile, content script, external request or access to non-localhost websites.
    writeFileSync(join(extension, 'manifest.json'), JSON.stringify({
        manifest_version: 3,
        name: 'Disposable localhost zoom probe',
        version: '1.0',
        host_permissions: ['http://localhost/*'],
        background: { service_worker: 'zoom.js' },
    }));
    writeFileSync(join(extension, 'zoom.js'), '// Test controls Chrome tab zoom via this isolated worker.\n');
    let context;
    try {
        context = await chromium.launchPersistentContext(join(scratch, 'profile'), {
            channel: 'chromium',
            headless: true,
            viewport: null,
            // Native page zoom needs a real viewport; do not inherit desktop device emulation.
            deviceScaleFactor: undefined,
            locale: 'vi-VN',
            args: ['--window-size=1440,900', '--disable-extensions-except=' + extension, '--load-extension=' + extension],
        });
        const worker = context.serviceWorkers()[0] || await context.waitForEvent('serviceworker', { timeout: 15_000 });
        await context.route('**/*', route => {
            const url = new URL(route.request().url());
            return url.origin === ORIGIN || ['data:', 'blob:', 'chrome-extension:'].includes(url.protocol) ? route.continue() : route.abort();
        });
        const page = context.pages()[0] || await context.newPage();
        await loginAdmin(page, 'browser-admin-desktop@example.test');
        const snapshot = () => page.evaluate(() => ({
            width: window.innerWidth, dpr: window.devicePixelRatio,
            scroll: document.documentElement.scrollWidth, client: document.documentElement.clientWidth,
        }));
        const baseline = await snapshot();
        await page.screenshot({ path: info.outputPath('dashboard-100.png') });
        const applied = await worker.evaluate(async (origin) => {
            const tabs = await globalThis.chrome.tabs.query({ url: origin + '/*' });
            if (tabs.length !== 1) throw new Error('Expected exactly one authenticated localhost test tab.');
            const tabId = tabs[0].id;
            await globalThis.chrome.tabs.setZoom(tabId, 2);
            return globalThis.chrome.tabs.getZoom(tabId);
        }, ORIGIN);
        expect(applied).toBe(2);
        await expect.poll(async () => (await snapshot()).dpr / baseline.dpr).toBe(2);
        const zoomed = await snapshot();
        expect(Math.abs(zoomed.width - baseline.width / 2)).toBeLessThanOrEqual(1);
        expect(zoomed.scroll).toBeLessThanOrEqual(zoomed.client);
        await page.screenshot({ path: info.outputPath('dashboard-200.png') });
        const menu = page.locator('[data-admin-action="open-sidebar"]:visible').first();
        await expect(menu).toBeVisible();
        await menu.focus(); await page.keyboard.press('Enter');
        const settings = page.locator('.admin-sidebar-footer__btn').filter({ hasText: 'Cài đặt admin' });
        await expect(settings).toBeVisible();
        await settings.focus(); await page.keyboard.press('Enter');
        await expect(page).toHaveURL(/\/admin\/admin-settings$/);
        await expect(page.locator('h1').first()).toContainText('Cài đặt admin');
        await page.screenshot({ path: info.outputPath('settings-200.png') });
        await info.attach('zoom-evidence', { contentType: 'application/json', body: JSON.stringify({baseline,applied,zoomed,afterNavigate:await snapshot()}) });
    } finally {
        if (context) await context.close();
        rmSync(scratch, { recursive: true, force: true, maxRetries: 4, retryDelay: 200 });
    }
});
