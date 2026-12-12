import { createHash, createHmac } from 'node:crypto';
import { expect, test } from '@playwright/test';

function fixtureTotp(device) {
    const counter = Buffer.alloc(8);
    counter.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30000)));
    const key = createHash('sha256').update(`browser-passkey-${device}`).digest().subarray(0, 20);
    const signature = createHmac('sha1', key).update(counter).digest();
    const offset = signature[signature.length - 1] & 15;
    return ((signature.readUInt32BE(offset) & 0x7fffffff) % 1000000).toString().padStart(6, '0');
}

test('admin registers a passkey after TOTP, then signs in with the device', async ({ page, context, baseURL }, testInfo) => {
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
    const totp = page.locator('input[autocomplete=one-time-code]');
    await expect(totp).toBeVisible();
    await totp.fill(fixtureTotp(testInfo.project.name));
    await expect(page).toHaveURL(/\/admin\/?$/);
    await expect(page.getByText('Đăng nhập an toàn hơn với passkey')).toBeVisible();

    await page.goto(adminPage('/passkeys'));
    const registration = page.locator('[data-admin-passkey=register]');
    await registration.getByLabel('Tên passkey').fill('Browser passkey');
    await registration.getByLabel('Mật khẩu quản trị hiện tại').fill('browser-fixture-123');
    await registration.getByRole('button', { name: 'Đăng ký passkey' }).click();
    const manage = page.locator('[data-admin-passkey=manage]');
    await expect(manage.getByLabel('Tên passkey')).toHaveValue('Browser passkey');
    await expect(manage.getByRole('button', { name: 'Thu hồi' })).toBeDisabled();
    await page.goto(adminPage());
    await expect(page).toHaveURL(/\/admin\/passkeys$/);

    const csrf = await page.locator('[data-admin-passkey=register] input[name=_token]').inputValue();
    const logout = await page.request.post(adminPage('/logout'), { headers: { 'X-CSRF-TOKEN': csrf }, maxRedirects: 0 });
    expect(logout.status()).toBe(302);
    await page.goto(adminPage('/login'));
    await expect(page.getByRole('button', { name: 'Đăng nhập bằng passkey' })).toHaveCount(0);
    await login.locator('input[type=email]').fill(`browser-admin-${testInfo.project.name}@example.test`);
    await login.getByRole('button', { name: 'Tiếp tục' }).click();
    await page.getByRole('button', { name: 'Đăng nhập bằng passkey' }).click();
    await expect(page).toHaveURL(/\/admin\/?$/);
    await expect(page.getByRole('button', { name: 'Đăng nhập bằng passkey' })).toHaveCount(0);
});
