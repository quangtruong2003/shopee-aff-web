import { expect, test } from '@playwright/test';
import { createV2AuthState, gotoAdmin, openAdminContext } from './admin-v2-helpers.mjs';

test('jumping between settings groups moves focus without changing the URL or losing a draft', async ({ browser, isMobile }) => {
    test.skip(!isMobile, 'This control is mobile-only.');
    const existingState = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE;
    const auth = existingState ? { statePath: existingState, cleanup() {} } : await createV2AuthState(browser);
    const { context, page } = await openAdminContext(browser, {
        authState: auth.statePath,
        viewport: { width: 390, height: 844 },
        isMobile: true,
        hasTouch: true,
        reducedMotion: 'reduce',
    });
    try {
        await gotoAdmin(page, '/admin/manage-settings/referral');
        const initialUrl = page.url();
        const field = page.getByRole('spinbutton', { name: /Thời hạn lưu mã giới thiệu/ });
        const save = page.getByRole('button', { name: 'Lưu cài đặt', exact: true });
        const jump = page.getByRole('combobox', { name: 'Tới nhóm trường', exact: true });
        const originalValue = await field.inputValue();
        const draftValue = originalValue === '45' ? '46' : '45';
        await expect(save).toBeDisabled();
        await field.fill(draftValue);
        await expect(save).toBeEnabled();

        for (const label of ['Kiểm soát gian lận tự động', 'Cơ chế ghi nhận & Chu kỳ trả thưởng giới thiệu']) {
            await jump.selectOption({ label });
            const heading = page.getByRole('heading', { name: label, exact: true });
            await expect(heading).toBeFocused();
            await expect(heading).toBeInViewport();
            const [headingBox, jumpBox] = await Promise.all([heading.boundingBox(), jump.boundingBox()]);
            expect(headingBox.y).toBeGreaterThanOrEqual(jumpBox.y + jumpBox.height);
            await expect(page).toHaveURL(initialUrl);
            await expect(field).toHaveValue(draftValue);
            await expect(save).toBeEnabled();
        }

        await field.fill(originalValue);
        await expect(save).toBeDisabled();
        await page.getByRole('button', { name: 'Đổi mục cài đặt', exact: true }).click();
        await expect(page.getByRole('menuitem', { name: 'Giới thiệu & CTV', exact: true })).toHaveAttribute('aria-current', 'page');
        await page.getByRole('menuitem', { name: 'Thương hiệu', exact: true }).click();
        const siteName = page.getByRole('textbox', { name: /Tên (website|thương hiệu)/i }).first();
        const originalName = await siteName.inputValue();
        await siteName.fill('0012');
        await expect(save).toBeEnabled();
        await siteName.fill(originalName);
        await expect(save).toBeDisabled();
    } finally {
        await context.close();
        auth.cleanup();
    }
});

test('restoring an optional empty setting after cancelling reset returns to pristine state', async ({ browser, isMobile }, testInfo) => {
    test.skip(testInfo.project.name === 'tablet', 'Desktop and mobile are covered explicitly.');
    const existingState = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE;
    const auth = existingState ? { statePath: existingState, cleanup() {} } : await createV2AuthState(browser);
    const { context, page } = await openAdminContext(browser, {
        authState: auth.statePath,
        viewport: isMobile ? { width: 390, height: 844 } : { width: 1440, height: 900 },
        isMobile,
        hasTouch: isMobile,
        reducedMotion: 'reduce',
    });
    try {
        await gotoAdmin(page, '/admin/manage-settings/google');
        const form = page.locator('.shopee-admin-settings__form');
        const save = page.getByRole('button', { name: 'Lưu cài đặt', exact: true });
        const clientId = page.getByRole('textbox', { name: 'Google Client ID', exact: true });
        const redirectUri = page.getByRole('textbox', { name: 'Authorized Redirect URI (tùy chọn)', exact: true });
        await expect(clientId).toHaveValue('');
        await expect(redirectUri).toHaveValue('');
        await expect(save).toBeDisabled();

        await clientId.fill('0');
        await expect(save).toBeEnabled();
        await clientId.fill('temporary-fixture-client');
        await redirectUri.fill('https://example.test/google/callback');
        await page.getByRole('button', { name: 'Khôi phục mặc định mục này', exact: true }).click();
        const dialog = page.getByRole('alertdialog', { name: 'Khôi phục mặc định mục này?' });
        const dialogHeading = dialog.getByRole('heading', { name: 'Khôi phục mặc định mục này?', exact: true });
        await expect(dialogHeading).toBeVisible();
        await dialog.getByRole('button', { name: 'Huỷ thao tác', exact: true }).click();
        await expect(dialogHeading).toBeHidden();
        await expect(clientId).toHaveValue('temporary-fixture-client');
        await expect(redirectUri).toHaveValue('https://example.test/google/callback');
        await expect(form).toHaveAttribute('data-unsaved', 'true');

        await clientId.fill('');
        await expect(save).toBeEnabled();
        await redirectUri.fill('');
        await expect(form).toHaveAttribute('data-unsaved', 'false');
        await expect(save).toBeDisabled();
    } finally {
        await context.close();
        auth.cleanup();
    }
});

test('erasing a replacement singleton secret restores pristine state without clearing the saved key', async ({ browser, isMobile }, testInfo) => {
    test.skip(testInfo.project.name === 'tablet', 'Desktop and mobile are covered explicitly.');
    const existingState = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE;
    const auth = existingState ? { statePath: existingState, cleanup() {} } : await createV2AuthState(browser);
    const { context, page } = await openAdminContext(browser, {
        authState: auth.statePath,
        viewport: isMobile ? { width: 390, height: 844 } : { width: 1440, height: 900 },
        isMobile,
        hasTouch: isMobile,
        reducedMotion: 'reduce',
    });
    try {
        for (const [section, label] of [
            ['google', 'Google Client Secret'],
            ['shopee', 'Key AddLiveTag chính'],
        ]) {
            await gotoAdmin(page, `/admin/manage-settings/${section}`);
            const form = page.locator('.shopee-admin-settings__form');
            const save = form.getByRole('button', { name: 'Lưu cài đặt', exact: true });
            const secret = form.getByLabel(label, { exact: true });
            await expect(secret).toHaveValue('');
            await expect(save).toBeDisabled();
            await secret.fill('temporary-fixture-replacement');
            await expect(save).toBeEnabled();
            await expect(form).toHaveAttribute('data-unsaved', 'true');
            await secret.fill('');
            await expect(form).toHaveAttribute('data-unsaved', 'false');
            await expect(save).toBeDisabled();

            const field = form.locator('.fi-fo-field').filter({ has: page.getByLabel(label, { exact: true }) });
            await field.getByRole('button', { name: 'Xoá key đã lưu', exact: true }).click();
            const dialog = page.getByRole('alertdialog', { name: 'Xoá key đã lưu khỏi admin?' });
            const dialogHeading = dialog.getByRole('heading', { name: 'Xoá key đã lưu khỏi admin?', exact: true });
            await expect(dialogHeading).toBeVisible();
            await dialog.getByRole('button', { name: 'Huỷ thao tác', exact: true }).click();
            await expect(dialogHeading).toBeHidden();
            await expect(secret).toHaveValue('');
            await expect(save).toBeDisabled();
        }
    } finally {
        await context.close();
        auth.cleanup();
    }
});

test('mobile settings expose the single native Save while dirty, without covering focused controls', async ({ browser, isMobile }) => {
    test.skip(!isMobile, 'The compact settings save dock is mobile-only.');
    const existingState = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE;
    const auth = existingState ? { statePath: existingState, cleanup() {} } : await createV2AuthState(browser);

    try {
        for (const { width, height, fontSize, density } of [
            { width: 390, height: 844, fontSize: 15, density: 'standard' },
            { width: 320, height: 640, fontSize: 20, density: 'loose' },
        ]) {
            const { context, page, errors } = await openAdminContext(browser, {
                authState: auth.statePath,
                viewport: { width, height },
                isMobile: true,
                hasTouch: true,
                colorScheme: fontSize === 20 ? 'dark' : 'light',
                reducedMotion: 'reduce',
            });
            try {
                await gotoAdmin(page);
                await page.evaluate(({ fontSize, density }) => {
                    const key = Object.keys(localStorage).find((name) => name.startsWith('shopeeAdminPrefs:v1:'));
                    if (!key) throw new Error('Admin preference storage is unavailable.');
                    const current = JSON.parse(localStorage.getItem(key) || '{}');
                    localStorage.setItem(key, JSON.stringify({
                        ...current,
                        version: 1,
                        prefs: { ...current.prefs, fontSize, density, mode: fontSize === 20 ? 'dark' : 'light' },
                    }));
                }, { fontSize, density });
                await gotoAdmin(page, '/admin/manage-settings/referral');

                const form = page.locator('.shopee-admin-settings__form');
                const command = form.locator('.shopee-admin-settings__actions-right');
                const save = form.getByRole('button', { name: 'Lưu cài đặt', exact: true });
                const reset = form.getByRole('button', { name: 'Khôi phục mặc định mục này', exact: true });
                const field = form.getByRole('spinbutton', { name: /Thời hạn lưu mã giới thiệu/ });
                const original = await field.inputValue();
                const draft = original === '31' ? '32' : '31';

                await expect(save).toHaveCount(1);
                await expect(save).toBeDisabled();
                await expect(command).toHaveCSS('position', 'static');
                await expect(save).not.toBeInViewport();

                await field.fill(draft);
                await expect(form).toHaveAttribute('data-save-dock', 'true');
                await expect(save).toBeEnabled();
                await expect(command).toHaveCSS('position', 'sticky');
                await expect(save).toBeInViewport({ ratio: 1 });
                expect(await save.evaluate((button) => {
                    const rect = button.getBoundingClientRect();
                    return rect.height >= 44
                        && document.elementFromPoint(rect.x + rect.width / 2, rect.y + rect.height / 2)?.closest('button') === button;
                })).toBe(true);
                expect(await reset.evaluate((button) => button.getBoundingClientRect().top)).toBeGreaterThan(height);
                expect((await command.boundingBox()).height).toBeLessThanOrEqual(90);

                const lowerField = form.getByRole('spinbutton', { name: /Giới hạn đăng ký nghi ngờ/ });
                await lowerField.evaluate((input) => {
                    window.scrollBy(0, input.getBoundingClientRect().top - window.innerHeight + 48);
                    input.focus({ preventScroll: true });
                });
                await expect.poll(async () => {
                    const [inputRect, dockRect] = await Promise.all([lowerField.boundingBox(), command.boundingBox()]);
                    return dockRect.y - inputRect.y - inputRect.height;
                }).toBeGreaterThanOrEqual(8);

                // A short visual viewport (e.g. a software keyboard) must not be crowded by the dock.
                // This tests the short viewport guard, not a real device keyboard.
                await page.setViewportSize({ width, height: 400 });
                await expect(form).toHaveAttribute('data-save-dock', 'false');
                await expect(command).toHaveCSS('position', 'static');
                await page.setViewportSize({ width, height });
                await expect(form).toHaveAttribute('data-save-dock', 'true');

                await save.click();
                const confirm = page.getByRole('alertdialog', { name: 'Xác nhận thao tác quản trị' });
                const heading = confirm.getByRole('heading', { name: 'Xác nhận thao tác quản trị' });
                await expect(heading).toBeVisible();
                await page.keyboard.press('Escape');
                await expect(heading).toBeHidden();
                await expect(field).toHaveValue(draft);
                await expect(save).toBeEnabled();

                await reset.click();
                const resetDialog = page.getByRole('alertdialog', { name: 'Khôi phục mặc định mục này?' });
                const resetHeading = resetDialog.getByRole('heading', { name: 'Khôi phục mặc định mục này?' });
                await expect(resetHeading).toBeVisible();
                await resetDialog.getByRole('button', { name: 'Huỷ thao tác', exact: true }).click();
                await expect(resetHeading).toBeHidden();
                await expect(field).toHaveValue(draft);

                await field.fill(original);
                await expect(save).toBeDisabled();
                await expect(form).toHaveAttribute('data-save-dock', 'false');
                await expect(command).toHaveCSS('position', 'static');
                expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
                expect(errors).toEqual([]);
            } finally {
                await context.close();
            }
        }
    } finally {
        auth.cleanup();
    }
});
