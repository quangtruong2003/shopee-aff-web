import { expect, test } from '@playwright/test';

test('admin enters dashboard without MFA, registers a passkey, then signs in with the device', async ({ page, context, baseURL }, testInfo) => {
    const origin = new URL(baseURL);
    origin.hostname = 'localhost';
    const adminPage = (path = '') => new URL('/admin' + path, origin).href;
    const cdp = await context.newCDPSession(page);
    await cdp.send('WebAuthn.enable');
    await cdp.send('WebAuthn.addVirtualAuthenticator', {
        options: { protocol: 'ctap2', transport: 'internal', hasResidentKey: true, hasUserVerification: true, isUserVerified: true, automaticPresenceSimulation: true },
    });

    if (testInfo.project.name === 'tablet') {
        await page.addInitScript(() => {
            Object.defineProperty(globalThis.PublicKeyCredential, 'parseCreationOptionsFromJSON', { value: undefined, configurable: true });
            Object.defineProperty(globalThis.PublicKeyCredential, 'parseRequestOptionsFromJSON', { value: undefined, configurable: true });
            Object.defineProperty(globalThis.PublicKeyCredential.prototype, 'toJSON', { value: undefined, configurable: true });
        });
    }

    await page.goto(adminPage('/login'));
    const login = page.locator('form').filter({ has: page.locator('input[type=email]') });
    await login.locator('input[type=email]').fill(`browser-admin-${testInfo.project.name}@example.test`);
    await expect(login.locator('input[type=password]')).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Đăng nhập bằng passkey' })).toHaveCount(0);
    await login.getByRole('button', { name: 'Tiếp tục' }).click();
    await login.locator('input[type=password]').fill('browser-fixture-123');
    await login.locator('button[type=submit]').first().click();
    await expect(page).toHaveURL(/\/admin\/?$/);
    if (testInfo.project.name === 'tablet') {
        await expect(page.getByText('Đăng nhập an toàn hơn với passkey')).toHaveCount(0);
    } else {
        await expect(page.getByText('Đăng nhập an toàn hơn với passkey')).toBeVisible();
    }

    await page.goto(adminPage('/passkeys'));
    await page.getByRole('link', { name: 'Bật passkey' }).click();
    const registration = page.locator('[data-admin-passkey=register]');
    await expect(registration).toBeVisible();
    await registration.getByLabel('Tên passkey').fill('Browser passkey');
    await registration.getByLabel('Mật khẩu quản trị hiện tại').fill('browser-fixture-123');
    await registration.getByRole('button', { name: 'Đăng ký passkey' }).click();
    const manage = page.locator('[data-admin-passkey=manage]');
    await expect(manage.getByLabel('Tên passkey')).toHaveValue('Browser passkey');
    await expect(page.getByText('Đang bật', { exact: true }).first()).toBeVisible();
    await expect(manage.getByRole('button', { name: 'Thu hồi' })).toBeDisabled();
    const csrf = await page.locator('[data-admin-passkey=register] input[name=_token]').inputValue();
    const logout = await page.request.post(adminPage('/logout'), { headers: { 'X-CSRF-TOKEN': csrf }, maxRedirects: 0 });
    expect(logout.status()).toBe(302);
    await page.goto(adminPage('/login'));
    await expect(page.getByRole('button', { name: 'Đăng nhập bằng passkey' })).toHaveCount(0);
    await login.locator('input[type=email]').fill(`browser-admin-${testInfo.project.name}@example.test`);
    await login.getByRole('button', { name: 'Tiếp tục' }).click();
    // Exercise fallback once; all device projects share the server's IP login rate limit.
    if (testInfo.project.name === 'desktop') {
        await page.getByRole('button', { name: 'Thử cách khác (mật khẩu)' }).click();
        await login.locator('input[type=password]').fill('browser-fixture-123');
        await login.locator('button[type=submit]').first().click();
        await expect(page).toHaveURL(/\/admin\/?$/);
        await page.goto(adminPage('/passkeys'));
        const fallbackCsrf = await registration.locator('input[name=_token]').inputValue();
        expect((await page.request.post(adminPage('/logout'), { headers: { 'X-CSRF-TOKEN': fallbackCsrf }, maxRedirects: 0 })).status()).toBe(302);
        await page.goto(adminPage('/login'));
        await login.locator('input[type=email]').fill(`browser-admin-${testInfo.project.name}@example.test`);
        await login.getByRole('button', { name: 'Tiếp tục' }).click();
    }
    await page.getByRole('button', { name: 'Đăng nhập bằng passkey' }).click();
    await expect(page).toHaveURL(/\/admin\/?$/);
    await expect(page.getByRole('button', { name: 'Đăng nhập bằng passkey' })).toHaveCount(0);
    await expect(page.getByText('Tổng quan vận hành', { exact: true })).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(page.viewportSize().width);
    await page.screenshot({ path: testInfo.outputPath('dashboard.png') });

    await page.goto(adminPage('/analytics'));
    await expect(page.getByRole('heading', { name: 'Thống kê tăng trưởng' })).toBeVisible();
    const from = page.getByLabel('Từ ngày');
    const to = page.getByLabel('Đến ngày');
    await page.getByRole('button', { name: 'Hôm nay', exact: true }).click();
    await expect(from).toHaveValue(await to.inputValue());
    await page.getByText('Xem bảng số liệu theo ngày', { exact: true }).click();
    await expect(page.getByRole('columnheader', { name: 'Ngày', exact: true })).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(page.viewportSize().width);
});
