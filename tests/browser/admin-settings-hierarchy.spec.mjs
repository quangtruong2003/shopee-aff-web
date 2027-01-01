import { expect, test } from '@playwright/test';
import { createV2AuthState, gotoAdmin, openAdminContext } from './admin-v2-helpers.mjs';

const navSelector = '.shopee-system-settings-page .fi-page-sub-navigation-sidebar';

test('desktop system settings reveal the active subsection locally without moving document or focus', async ({ browser, isMobile }, testInfo) => {
    test.skip(isMobile || testInfo.project.name === 'tablet', 'The native side navigation is checked at desktop sizes.');
    const existingState = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE;
    const auth = existingState ? { statePath: existingState, cleanup() {} } : await createV2AuthState(browser);
    try {
        for (const viewport of [{ width: 1440, height: 900 }, { width: 1280, height: 800 }]) {
            const { context, page } = await openAdminContext(browser, { authState: auth.statePath, viewport, reducedMotion: 'reduce' });
            try {
                const nav = page.locator(navSelector);
                const geometry = () => nav.evaluate(el => {
                    const active = el.querySelector('a[aria-current="page"]');
                    const a = active?.getBoundingClientRect(), n = el.getBoundingClientRect();
                    return {
                        inside: Boolean(a && a.height > 0 &&
                            a.top >= Math.max(n.top + el.clientTop, 0) - 1 &&
                            a.bottom <= Math.min(n.top + el.clientTop + el.clientHeight, window.innerHeight) + 1),
                        documentY: window.scrollY,
                        stolenFocus: el.contains(document.activeElement),
                        overflow: el.scrollHeight > el.clientHeight,
                        innerY: el.scrollTop,
                    };
                });
                await gotoAdmin(page, '/admin/manage-settings/referral');
                await expect.poll(geometry).toMatchObject({ inside: true, documentY: 0, stolenFocus: false, overflow: true });

                await nav.hover();
                await page.mouse.wheel(0, -2000);
                await expect.poll(async () => (await geometry()).innerY).toBe(0);
                const field = page.getByRole('spinbutton', { name: /Thời hạn lưu mã giới thiệu/ });
                const original = await field.inputValue();
                await field.fill(original === '45' ? '46' : '45');
                await field.fill(original);
                await expect(page.getByRole('button', { name: 'Lưu cài đặt', exact: true })).toBeDisabled();
                await expect(field).toBeFocused();
                expect(await geometry()).toMatchObject({ innerY: 0, stolenFocus: false });

                await nav.locator('a[href$="/admin/manage-settings/general"]').click();
                await expect(page).toHaveURL(/\/admin\/manage-settings\/general$/);
                await expect.poll(geometry).toMatchObject({ inside: true, documentY: 0 });
                await nav.locator('a[href$="/admin/manage-settings/referral"]').click();
                await expect(page).toHaveURL(/\/admin\/manage-settings\/referral$/);
                await expect.poll(geometry).toMatchObject({ inside: true, documentY: 0 });

                await page.reload();
                await expect.poll(geometry).toMatchObject({ inside: true, documentY: 0, stolenFocus: false });
            } finally {
                await context.close();
            }
        }
    } finally {
        auth.cleanup();
    }
});

test('narrow admin appearance settings present real controls and actions before the sample', async ({ browser, isMobile }, testInfo) => {
    test.skip(testInfo.project.name === 'tablet', 'Explicit desktop medium and narrow touch profiles.');
    const existingState = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE;
    const auth = existingState ? { statePath: existingState, cleanup() {} } : await createV2AuthState(browser);
    try {
        const profiles = isMobile ? [{ width: 390, height: 844 }, { width: 320, height: 640 }] : [{ width: 1024, height: 768 }];
        for (const viewport of profiles) {
            const { context, page } = await openAdminContext(browser, { authState: auth.statePath, viewport, isMobile, hasTouch: isMobile, reducedMotion: 'reduce' });
            try {
                await gotoAdmin(page, '/admin/admin-settings');
                const section = page.locator('#nhom-giao-dien');
                const controls = page.locator('[data-setting-row="mode"]');
                const preview = page.locator('.admin-preview');
                const save = page.locator('[data-admin-action="save-settings"]');
                const cancel = page.locator('[data-admin-action="cancel-settings"]');
                const order = () => section.evaluate(el => {
                    const mode = el.querySelector('[data-setting-row="mode"]').getBoundingClientRect();
                    const sample = document.querySelector('.admin-preview').getBoundingClientRect();
                    const saving = document.querySelector('#admin-save-bar').getBoundingClientRect();
                    return { controlsFirst: mode.bottom < sample.top, saveBeforePreview: saving.bottom <= sample.top + 1, fits: mode.bottom <= window.innerHeight, fitsViewport: document.documentElement.scrollWidth <= document.documentElement.clientWidth };
                });
                await expect.poll(order).toMatchObject({ controlsFirst: true, saveBeforePreview: true, fits: true, fitsViewport: true });
                await expect(preview).toBeVisible();
                await expect(controls).toBeInViewport();

                const before = await page.locator('[data-admin-setting="mode"][aria-pressed="true"]').getAttribute('data-value');
                await page.locator('[data-admin-setting="mode"][data-value="' + (before === 'light' ? 'dark' : 'light') + '"]').click();
                await expect(save).toBeEnabled();
                await cancel.click();
                await expect(page.locator('[data-admin-setting="mode"][data-value="' + before + '"]')).toHaveAttribute('aria-pressed', 'true');
                await expect(save).toBeDisabled();
                await page.locator('[data-admin-action="open-example-dialog"]').click();
                await expect(page.locator('#admin-example-dialog')).toBeVisible();
                await page.locator('#admin-example-dialog [data-admin-action="close-example-dialog"]').first().click();
                await expect(page.locator('#admin-example-dialog')).not.toBeVisible();
            } finally {
                await context.close();
            }
        }
    } finally {
        auth.cleanup();
    }
});
