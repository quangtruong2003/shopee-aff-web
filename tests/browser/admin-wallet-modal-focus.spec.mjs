import { expect, test } from '@playwright/test';
import { ORIGIN, createV2AuthState, waitRuntime } from './admin-v2-helpers.mjs';

// Disposable fixture; no financial action is ever submitted.
for (const viewport of [{ width: 1440, height: 900 }, { width: 390, height: 844 }]) {
    test(`wallet modal restores its exact unfocused pointer trigger at ${viewport.width}`, async ({ browser }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'Exact viewports are exercised explicitly.');
        const auth = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE
            ? { statePath: process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE, cleanup() {} }
            : await createV2AuthState(browser);
        const context = await browser.newContext({ storageState: auth.statePath, viewport });
        const blocked = [];
        const calls = [];
        try {
            await context.route('**/*', async (route) => {
                const request = route.request();
                const url = new URL(request.url());
                if (url.origin !== ORIGIN && url.origin !== ORIGIN.replace('localhost', '127.0.0.1')) return route.abort();
                if (request.method() === 'POST') {
                    if (!url.pathname.includes('livewire')) return route.abort();
                    const data = request.postDataJSON();
                    const methods = (data.components || []).flatMap(component => (component.calls || []).map(call => call.method));
                    const updates = (data.components || []).flatMap(component => Object.keys(component.updates || {}));
                    calls.push(...methods);
                    if (updates.length || methods.some(method => !['__lazyLoad', 'mountAction', 'unmountAction', '$commit'].includes(method))) {
                        blocked.push({ methods, updates });
                        return route.abort();
                    }
                }
                return route.continue();
            });
            const page = await context.newPage();
            await page.goto(`${ORIGIN}/admin/users/39/edit`, { waitUntil: 'domcontentloaded' });
            await waitRuntime(page);
            const trigger = page.getByRole('button', { name: 'Điều chỉnh ví', exact: true }).first();
            const main = page.locator('main.fi-main');
            const modal = page.locator('.fi-modal-window:visible').last();
            for (const dismiss of ['cancel', 'escape']) {
                await expect(trigger).toBeVisible();
                // WebKit can deliver a pointer click without focusing the button first.
                // dispatchEvent preserves that focus state in the Chromium-only CI engine.
                await main.focus();
                await expect(trigger).not.toBeFocused();
                await trigger.dispatchEvent('click');
                await expect(modal).toBeVisible();
                await expect.poll(() => modal.evaluate(element => element.contains(document.activeElement))).toBe(true);
                if (dismiss === 'cancel') {
                    await modal.getByRole('button', { name: /Huỷ|Hủy|Cancel/ }).first().click();
                } else {
                    await page.keyboard.press('Escape');
                }
                await expect(modal).toBeHidden();
                await expect(trigger).toBeFocused();
                await expect(page).toHaveURL(`${ORIGIN}/admin/users/39/edit`);
            }
            expect(calls.filter(method => method === 'mountAction')).toHaveLength(2);
            await expect.poll(() => calls.filter(method => method === 'unmountAction')).toHaveLength(2);
            expect(blocked).toEqual([]);
        } finally {
            await context.close();
            auth.cleanup();
        }
    });
}
