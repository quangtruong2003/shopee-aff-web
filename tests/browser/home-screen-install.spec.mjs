import { devices, expect, test } from '@playwright/test';

const title = 'Thêm vào màn hình chính';

test('home screen launch uses the public home page and both app icons', async ({ page }) => {
    await page.goto('/');
    const url = await page.locator('link[rel="manifest"]').getAttribute('href');
    const manifest = await (await page.request.get(url)).json();
    expect(manifest).toMatchObject({ id: '/', start_url: '/', display: 'standalone', name: 'Mua Sắm Hoàn Tiền' });
    const sizes = await page.evaluate(async icons => Promise.all(icons.map(async icon => {
        const image = new window.Image();
        image.src = icon.src;
        await image.decode();
        return [icon.sizes, image.naturalWidth, image.naturalHeight];
    })), manifest.icons);
    expect(sizes).toEqual([['192x192', 192, 192], ['512x512', 512, 512]]);
});

test('installation is only offered on supported mobile browsers and runs directly on tap', async ({ page, isMobile }, testInfo) => {
    await page.clock.install();
    await page.addInitScript(() => {
        Object.defineProperty(window.navigator, 'install', { value: undefined });
    });
    await page.goto('/');
    const invite = page.getByRole('region', { name: title });
    await page.clock.fastForward(6000);
    await expect(invite).toBeHidden();
    await page.evaluate(() => {
        window.promptCalls = 0;
        const event = new window.Event('beforeinstallprompt', { cancelable: true });
        event.prompt = () => { window.promptCalls++; };
        event.userChoice = Promise.resolve({ outcome: 'accepted' });
        window.dispatchEvent(event);
    });
    if (!isMobile) {
        await expect(invite).toBeHidden();
        return;
    }
    await expect(invite).toBeVisible();
    await page.locator('#shopeeInput').focus();
    await expect(invite).toBeHidden();
    await page.locator('#shopeeInput').blur();
    await page.locator('[data-analytics-consent]').evaluate(panel => { panel.hidden = false; });
    await expect(invite).toBeHidden();
    await page.getByRole('button', { name: 'Tạm ẩn thông báo' }).click();
    await expect(invite).toBeVisible();
    await page.screenshot({ path: testInfo.outputPath('invite.png'), scale: 'css' });
    expect(await page.evaluate(() => window.promptCalls)).toBe(0);
    await invite.getByRole('button', { name: 'Cài đặt' }).click();
    expect(await page.evaluate(() => window.promptCalls)).toBe(1);
    await expect(invite).toBeHidden();
    await page.getByRole('button', { name: 'Mở menu' }).click();
    await expect(page.getByRole('button', { name: title })).toBeHidden();
});

test.describe('mobile Web Install API', () => {
    test.use({ userAgent: devices['Pixel 7'].userAgent });

    test('dismissal and cancellation keep the menu action until installation succeeds', async ({ page }) => {
        await page.setViewportSize({ width: 320, height: 640 });
        await page.clock.install();
        await page.addInitScript(() => {
            window.installCalls = 0;
            Object.defineProperty(window.navigator, 'install', {
                value: async () => {
                    window.installCalls++;
                    if (window.installCalls === 1) throw new window.DOMException('Canceled', 'AbortError');
                },
            });
        });
        await page.goto('/');
        const invite = page.getByRole('region', { name: title });
        await page.clock.fastForward(6000);
        await invite.getByRole('button', { name: 'Để sau' }).click();
        expect(await page.evaluate(() => window.installCalls)).toBe(0);
        await page.reload();
        await page.clock.fastForward(6000);
        await expect(invite).toBeHidden();
        const menu = page.getByRole('button', { name: 'Mở menu' });
        const install = page.getByRole('button', { name: title });
        await menu.click();
        await install.click();
        await menu.click();
        await install.click();
        expect(await page.evaluate(() => window.installCalls)).toBe(2);
        await page.clock.fastForward(8 * 24 * 60 * 60 * 1000);
        await page.reload();
        await page.clock.fastForward(6000);
        await expect(invite).toBeHidden();
        await menu.click();
        await expect(install).toBeHidden();
    });
});
