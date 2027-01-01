import { expect, test } from '@playwright/test';
import { ORIGIN, createV2AuthState, waitRuntime } from './admin-v2-helpers.mjs';

// This regression only opens and dismisses a disposable fixture dialog. No registration,
// credential request, password submission or external Cloudflare action is performed.
test('passkey registration dialog restores its exact pointer and keyboard invoker', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Exact viewports are exercised explicitly.');
    const auth = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE
        ? { statePath: process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE, cleanup() {} }
        : await createV2AuthState(browser, 'browser-admin-tablet@example.test');
    try {
        for (const viewport of [{ width: 1440, height: 900 }, { width: 390, height: 844 }, { width: 320, height: 720 }]) {
            const context = await browser.newContext({ storageState: auth.statePath, viewport, hasTouch: viewport.width < 500 });
            const blocked = [];
            try {
                await context.route('**/*', async route => {
                    const request = route.request();
                    const url = new URL(request.url());
                    if (url.origin !== ORIGIN && url.origin !== ORIGIN.replace('localhost', '127.0.0.1')) return route.abort();
                    if (request.method() !== 'GET' && url.pathname.startsWith('/admin/passkeys')) {
                        blocked.push(url.pathname);
                        return route.abort();
                    }
                    return route.continue();
                });
                const page = await context.newPage();
                await page.goto(`${ORIGIN}/admin/passkeys`);
                await waitRuntime(page);
                const opener = page.getByRole('button', { name: 'Thêm passkey', exact: true });
                const dialog = page.getByRole('dialog', { name: 'Thêm passkey', exact: true });
                const main = page.locator('main.fi-main');
                for (const activation of ['unfocused-pointer', 'keyboard']) {
                    for (const dismissal of ['cancel', 'escape']) {
                        await expect(opener).toBeVisible();
                        if (activation === 'unfocused-pointer') {
                            // Native Safari pointer clicks may not focus the button.
                            // Reproduce that actual precondition without requiring WebKit in CI.
                            await main.focus();
                            await expect(opener).not.toBeFocused();
                            await opener.dispatchEvent('click');
                        } else {
                            await opener.focus();
                            await opener.press('Enter');
                        }
                        await expect(dialog).toBeVisible();
                        await expect(dialog.getByLabel('Tên passkey')).toBeFocused();
                        if (dismissal === 'cancel') {
                            await dialog.getByRole('button', { name: 'Hủy', exact: true }).click();
                        } else {
                            await page.keyboard.press('Escape');
                        }
                        await expect(dialog).toBeHidden();
                        await expect(opener).toBeFocused();
                        await page.waitForTimeout(1000);
                        await expect(opener).toBeFocused();
                        await expect(page).toHaveURL(`${ORIGIN}/admin/passkeys`);
                    }
                }
                expect(blocked).toEqual([]);
            } finally {
                await context.close();
            }
        }
    } finally {
        auth.cleanup();
    }
});
