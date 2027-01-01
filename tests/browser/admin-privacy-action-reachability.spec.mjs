import { expect, test } from '@playwright/test';
import { ORIGIN, createV2AuthState, gotoAdmin, openAdminContext } from './admin-v2-helpers.mjs';

const hitCount = element => {
    const rect = element.getBoundingClientRect();
    return [rect.left + 1, rect.left + rect.width / 2, rect.right - 1]
        .flatMap(x => [rect.top + 1, rect.top + rect.height / 2, rect.bottom - 1]
            .map(y => element.contains(document.elementFromPoint(x, y))))
        .filter(Boolean).length;
};

test('privacy actions are wholly reachable at the initial desktop table position', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'The initial 1440px desktop table is examined explicitly.');
    const existingState = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE;
    const auth = existingState ? { statePath: existingState, cleanup() {} } : await createV2AuthState(browser);
    const { context, page } = await openAdminContext(browser, {
        authState: auth.statePath, viewport: { width: 1440, height: 900 },
        reducedMotion: 'reduce',
    });
    try {
        await context.route('**/*', route => new URL(route.request().url()).origin === ORIGIN ? route.continue() : route.abort());
        await gotoAdmin(page, '/admin/privacy-requests');
        await page.evaluate(() => document.fonts.ready);
        const actions = page.locator('main .fi-ta-row .fi-ta-actions > :is(button,a):visible');
        await expect(actions).toHaveCount(5);
        // No click, focus or scrollIntoView before measuring: these could pan a
        // clipped table and falsely certify the initial desktop layout.
        await expect.poll(() => actions.evaluateAll(elements => elements.map(element => {
            const r = element.getBoundingClientRect();
            return [r.left + 1, r.left + r.width / 2, r.right - 1]
                .flatMap(x => [r.top + 1, r.top + r.height / 2, r.bottom - 1]
                    .map(y => element.contains(document.elementFromPoint(x, y))))
                .filter(Boolean).length;
        }))).toEqual([9, 9, 9, 9, 9]);
        const rail = page.locator('main .fi-ta-content-ctn');
        expect(await rail.evaluate(element => element.scrollLeft)).toBe(0);
        expect(await rail.evaluate(element => element.scrollWidth - element.clientWidth)).toBeLessThanOrEqual(2);
        const respond = page.getByRole('button', { name: 'Xem và phản hồi', exact: true }).first();
        const reference = await respond.locator('xpath=ancestor::tr[1]').locator('.fi-ta-cell-reference .fi-copyable').getAttribute('x-tooltip');
        const requestId = reference?.match(/00000000-0000-4000-8000-00000000000[12]/)?.[0];
        expect(requestId).toBeTruthy();
        await respond.focus();
        await page.keyboard.press('Enter');
        await expect(page.getByRole('heading', { name: 'Phản hồi', exact: true })).toBeVisible();
        await expect(page.locator('.fi-modal-open')).toContainText('Mã yêu cầu: ' + requestId);
        await expect(page.getByLabel('Phản hồi cho người dùng')).toBeVisible();
        // Deliberately do not submit a reply or mutate the privacy request.
        await page.locator('.fi-modal-open .fi-modal-close-btn').click();
        await expect(page.getByRole('heading', { name: 'Phản hồi', exact: true })).toBeHidden();

        // Smaller desktops may require the native pan. Never hide optional
        // columns or the affordance just to make the overflow metric green.
        await page.setViewportSize({ width: 1280, height: 900 });
        await gotoAdmin(page, '/admin/privacy-requests');
        await page.evaluate(() => document.fonts.ready);
        if (await rail.evaluate(element => element.scrollWidth > element.clientWidth + 2)) {
            const end = page.getByRole('button', { name: /Cột cuối/ });
            await expect(end).toBeVisible();
            await end.click();
            await expect.poll(() => rail.evaluate(element => element.scrollWidth - element.clientWidth - element.scrollLeft)).toBeLessThanOrEqual(2);
        }
        for (const action of await actions.all()) {
            await expect.poll(() => action.evaluate(hitCount)).toBe(9);
        }
        expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(1);
    } finally {
        await context.close();
        auth.cleanup();
    }
});
