import { expect, test } from '@playwright/test';
import { ORIGIN, createV2AuthState, waitRuntime } from './admin-v2-helpers.mjs';

const financeActions = [
    { route: 'withdrawals/3', label: 'Đã chuyển khoản' },
    { route: 'vip-subscriptions/1', label: 'Duyệt VietQR' },
    { route: 'referral-commissions/1', label: 'Thu hồi hoa hồng' },
];

// Synthetic read-only modal lifecycle: never submit a financial operation.
for (const viewport of [{ width: 1440, height: 900 }, { width: 390, height: 844 }]) {
    test(`financial dialogs restore the exact unfocused pointer trigger at ${viewport.width}`, async ({ browser }, testInfo) => {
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
            for (const action of financeActions) {
                const location = `${ORIGIN}/admin/${action.route}`;
                await page.goto(location, { waitUntil: 'domcontentloaded' });
                await waitRuntime(page);
                const trigger = page.getByRole('button', { name: action.label, exact: true }).first();
                const main = page.locator('main.fi-main');
                const modal = page.locator('.fi-modal-window:visible').last();
                for (const dismiss of ['cancel', 'escape']) {
                    await expect(trigger).toBeVisible();
                    // Reproduce WebKit's pointer behavior without implicit focus in Chromium CI.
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
                    await expect(page).toHaveURL(location);
                }
            }
            expect(calls.filter(method => method === 'mountAction')).toHaveLength(6);
            await expect.poll(() => calls.filter(method => method === 'unmountAction')).toHaveLength(6);
            expect(blocked).toEqual([]);
        } finally {
            await context.close();
            auth.cleanup();
        }
    });
}
