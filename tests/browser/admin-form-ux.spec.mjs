import { expect, test } from '@playwright/test';

const FIXTURE_PASSWORD = 'browser-fixture-123';

async function signInAdmin(page, origin, email) {
    const adminUrl = (path = '') => new URL('/admin' + path, origin).href;
    await page.goto(adminUrl('/login'));
    await page.getByLabel('Email quản trị').fill(email);
    await page.getByRole('button', { name: 'Tiếp tục' }).click();
    const passwordInput = page.locator('input[autocomplete=current-password]');
    await expect(passwordInput).toBeVisible();
    await passwordInput.fill(FIXTURE_PASSWORD);
    const submitLogin = page.getByRole('button', { name: 'Đăng nhập', exact: true });
    await submitLogin.click();
    const rateLimitAlert = page.locator('.fi-no-notification', { hasText: 'Quá nhiều lần đăng nhập' });
    const loginOutcome = await Promise.race([
        page.waitForURL(/\/admin\/?$/, { timeout: 15_000 }).then(() => 'ok'),
        rateLimitAlert.waitFor({ state: 'visible', timeout: 15_000 }).then(() => 'throttled'),
    ]);
    if (loginOutcome === 'throttled') {
        const alertText = (await rateLimitAlert.textContent()) || '';
        const seconds = Number(alertText.match(/(\d+)\s*giây/i)?.[1] || 10);
        await page.waitForTimeout((Math.min(Math.max(seconds, 1), 65) + 1) * 1000);
        await submitLogin.click();
    }
    await expect(page).toHaveURL(/\/admin\/?$/);

    const nudge = page.locator('.fi-no-notification', { hasText: 'Đăng nhập an toàn hơn với passkey' });
    if (await nudge.isVisible().catch(() => false)) {
        await nudge.getByRole('button', { name: 'Đóng thông báo' }).click();
        await expect(nudge).toHaveCount(0);
    }
}

test('admin forms validate before opening confirmation and format VND inputs', async ({ page, baseURL }, testInfo) => {
    test.setTimeout(150_000);
    const origin = new URL(baseURL);
    origin.hostname = 'localhost';
    const adminUrl = (path = '') => new URL('/admin' + path, origin).href;

    await signInAdmin(page, origin, `browser-admin-${testInfo.project.name}@example.test`);

    // Invalid settings field must show validation error, not the confirmation modal.
    const cashbackUrl = adminUrl('/manage-settings/cashback');
    await page.goto(cashbackUrl);
    const rateInput = page.getByRole('spinbutton', { name: /Tỷ lệ hoàn tiền mặc định/ });
    await expect(rateInput).toBeVisible();
    await rateInput.fill('');
    await expect(page.getByRole('button', { name: 'Lưu cài đặt' })).toBeEnabled();
    await page.getByRole('button', { name: 'Lưu cài đặt' }).click();
    await expect(page.locator('[data-validation-error]').first()).toBeVisible();
    await expect(page.getByRole('alertdialog', { name: 'Xác nhận thao tác quản trị' })).toHaveCount(0);
    await expect(page.getByRole('heading', { name: 'Xác nhận thao tác quản trị' })).toHaveCount(0);

    // Money inputs show thousands dots as the user types and save the raw integer.
    await page.goto(adminUrl('/manage-settings/shopee'));
    const capInput = page.getByLabel('Trần Hoa hồng Sàn mỗi đơn (tùy chọn)', { exact: true });
    await expect(capInput).toBeVisible();
    const settingsForm = page.locator('.shopee-admin-settings__form');
    const saveSettings = page.getByRole('button', { name: 'Lưu cài đặt' });
    const dialog = page.getByRole('alertdialog', { name: 'Xác nhận thao tác quản trị' });
    await expect(settingsForm).toHaveAttribute('data-unsaved', 'false');
    await expect(saveSettings).toBeDisabled();

    const saveCapAndVerify = async (raw, formatted) => {
        await capInput.fill(raw);
        await expect(capInput).toHaveValue(formatted);
        await expect(saveSettings).toBeEnabled();
        await saveSettings.click();
        await expect(dialog.getByRole('heading', { name: 'Xác nhận thao tác quản trị' })).toBeVisible();
        await dialog.getByLabel('Mật khẩu quản trị hiện tại').fill(FIXTURE_PASSWORD);
        await dialog.getByRole('button', { name: 'Xác nhận', exact: true }).click();
        await expect(page.getByText('Đã lưu API Shopee', { exact: true })).toBeVisible();

        await page.reload();
        await expect(capInput).toHaveValue(formatted);
        await expect(settingsForm).toHaveAttribute('data-unsaved', 'false');
        await expect(saveSettings).toBeDisabled();
        await capInput.fill(raw);
        await expect(capInput).toHaveValue(formatted);
        await expect(saveSettings).toBeDisabled();
    };

    // The three browser projects share one disposable singleton setting. If
    // another project already saved 40,000, test a genuine change first,
    // then restore 40,000 so subsequent scenarios see the same fixture.
    if ((await capInput.inputValue()) === '40.000') {
        await saveCapAndVerify('41000', '41.000');
    }
    await saveCapAndVerify('40000', '40.000');

    // Edit-member form must also validate before opening its confirmation dialog.
    await page.goto(adminUrl('/users'));
    const memberEmail = `browser-${testInfo.project.name}@example.test`;
    await page.getByRole('searchbox', { name: 'Tìm kiếm' }).fill(memberEmail);
    const memberRow = page.locator('tr', { hasText: memberEmail }).first();
    await expect(memberRow).toBeVisible();
    await memberRow.locator('a[href*="/edit"]').first().click();
    await expect(page).toHaveURL(/\/admin\/users\/\d+\/edit$/);
    const nameInput = page.getByLabel('Họ tên');
    const originalName = await nameInput.inputValue();
    await nameInput.fill('');
    await page.getByRole('button', { name: 'Lưu thay đổi', exact: true }).click();
    await expect(page.locator('[data-validation-error]').first()).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Lưu thay đổi thành viên?' })).toHaveCount(0);
    await nameInput.fill(originalName);
    await page.getByLabel('Mật khẩu quản trị hiện tại').fill(FIXTURE_PASSWORD);
    await page.getByRole('button', { name: 'Lưu thay đổi', exact: true }).click();
    const userDialog = page.getByRole('alertdialog', { name: 'Lưu thay đổi thành viên?' });
    await expect(userDialog.getByRole('heading', { name: 'Lưu thay đổi thành viên?' })).toBeVisible();
    await page.keyboard.press('Escape');
});
