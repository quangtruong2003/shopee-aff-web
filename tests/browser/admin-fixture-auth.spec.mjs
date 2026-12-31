import { expect, test } from '@playwright/test';
import { ORIGIN, createV2AuthState, createV2LoginContext } from './admin-v2-helpers.mjs';

test('independent V2 auth setups do not consume each other’s login allowance', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'The V2 authentication harness is shared by all viewports.');

    for (let i = 0; i < 6; i++) {
        const auth = await createV2AuthState(browser);
        auth.cleanup();
    }
});

test('the same V2 fixture client still reaches the real email and IP rate limits', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'The V2 authentication harness is shared by all viewports.');
    const context = await createV2LoginContext(browser);

    try {
        const page = await context.newPage();
        const attempt = async (email, allowed) => {
            await page.goto(ORIGIN + '/admin/login');
            await page.getByLabel('Email quản trị').fill(email);
            await page.getByRole('button', { name: 'Tiếp tục' }).click();
            if (allowed) {
                await expect(page.locator('input[autocomplete=current-password]')).toBeVisible();
            } else {
                await expect(page.getByText('Bạn đã thử quá nhiều lần. Vui lòng thử lại sau.')).toBeVisible();
                await expect(page.locator('input[autocomplete=current-password]')).toHaveCount(0);
            }
        };

        for (let i = 0; i < 5; i++) await attempt('browser-admin-desktop@example.test', true);
        await attempt('browser-admin-desktop@example.test', false);

        for (let i = 0; i < 4; i++) await attempt('browser-admin-tablet@example.test', true);
        await attempt('browser-admin-mobile@example.test', false);
    } finally {
        await context.close();
    }
});
