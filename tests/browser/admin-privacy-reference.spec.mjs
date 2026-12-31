import { expect, test } from '@playwright/test';
import { ORIGIN, createV2AuthState, gotoAdmin, openAdminContext } from './admin-v2-helpers.mjs';

const fixtureReferences = [
    '00000000-0000-4000-8000-000000000001',
    '00000000-0000-4000-8000-000000000002',
    '00000000-0000-4000-8000-000000000003',
];

for (const viewport of [{ width: 1440, height: 900 }, { width: 390, height: 844 }, { width: 320, height: 800 }]) {
    test(`privacy reference copies the complete distinct UUID at ${viewport.width}px without opening View`, async ({ browser }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'Exact viewports and input types are exercised explicitly.');
        const existingState = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE;
        const auth = existingState ? { statePath: existingState, cleanup() {} } : await createV2AuthState(browser);
        const isMobile = viewport.width < 1000;
        const { context, page } = await openAdminContext(browser, {
            authState: auth.statePath,
            viewport,
            isMobile,
            hasTouch: isMobile,
            reducedMotion: 'reduce',
            init: () => {
                window.__qaPrivacyClipboard = [];
                Object.defineProperty(navigator, 'clipboard', {
                    configurable: true,
                    value: {
                        writeText: async value => window.__qaPrivacyClipboard.push(String(value)),
                        readText: async () => window.__qaPrivacyClipboard.at(-1) || '',
                    },
                });
            },
        });
        try {
            // This exercises a disposable fixture only, with no OS clipboard or outside request.
            await context.route('**/*', route => new URL(route.request().url()).origin === ORIGIN ? route.continue() : route.abort());
            if (viewport.width === 320) {
                await gotoAdmin(page);
                await page.evaluate(() => {
                    const key = window.__ADMIN_PREFS_RUNTIME.config.storageKey;
                    const state = JSON.parse(localStorage.getItem(key) || '{}');
                    localStorage.setItem(key, JSON.stringify({ ...state, version: 1, prefs: { ...state.prefs, fontSize: 20 } }));
                });
            }
            await gotoAdmin(page, '/admin/privacy-requests');
            const references = page.locator('main .fi-ta-row .fi-ta-cell-reference .fi-copyable');
            const viewHeading = page.getByRole('heading', { name: 'Chi tiết yêu cầu', exact: true });
            await expect(references).toHaveCount(3);
            if (viewport.width === 320) expect(await page.evaluate(() => window.getComputedStyle(document.documentElement).fontSize)).toBe('20px');

            let copyCount = 0;
            const assertCopy = async (reference, gesture) => {
                await gesture();
                copyCount++;
                await expect.poll(() => page.evaluate(() => window.__qaPrivacyClipboard.length)).toBe(copyCount);
                expect(await page.evaluate(() => window.__qaPrivacyClipboard.at(-1))).toBe(reference);
                await expect(viewHeading).toBeHidden();
            };
            for (const reference of fixtureReferences) {
                const copy = references.locator(`xpath=self::*[contains(@x-tooltip, '${reference}')]`);
                await expect(copy).toHaveCount(1);
                await assertCopy(reference, () => copy.click());
                await expect(copy).toHaveText(`00000000…${reference.slice(-4)}`);
                await expect(copy).toHaveAttribute('role', 'button');
                await expect(copy).toHaveAttribute('tabindex', '0');
                expect(await copy.evaluate(el => Boolean(el.parentElement.closest('button, a[href]')))).toBe(false);
                if (isMobile) await assertCopy(reference, () => copy.tap());
                await copy.focus();
                await assertCopy(reference, () => page.keyboard.press('Enter'));
                await assertCopy(reference, () => page.keyboard.press('Space'));
            }

            // Other cells and the explicit native View action still open the authorized detail dialog.
            const first = references.locator(`xpath=self::*[contains(@x-tooltip, '${fixtureReferences[0]}')]`);
            const row = first.locator('xpath=ancestor::tr[1]');
            await row.getByRole('button', { name: 'Xem chi tiết', exact: true }).click();
            await expect(viewHeading).toBeVisible();
            await page.locator('.fi-modal-open .fi-modal-close-btn').click();
            await expect(viewHeading).toBeHidden();
            await row.locator('.fi-ta-cell-kind').getByRole('button').click();
            await expect(viewHeading).toBeVisible();
            await page.locator('.fi-modal-open .fi-modal-close-btn').click();
            await expect(viewHeading).toBeHidden();

            await page.locator('.fi-ta-search-field input[type=search]').first().fill(fixtureReferences[1]);
            await expect(references).toHaveCount(1);
            await expect(references.first()).toHaveAttribute('x-tooltip', new RegExp(fixtureReferences[1]));
            await assertCopy(fixtureReferences[1], () => references.first().click());
        } finally {
            await context.close();
            auth.cleanup();
        }
    });
}
