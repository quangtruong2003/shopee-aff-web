import { expect, test } from '@playwright/test';

const validProduct = 'https://shopee.vn/product/123456789/45364504028';
const lgProduct = 'https://shopee.vn/product/123456789/45364504031';
const refProduct = 'https://shopee.vn/product/123456789/45364504029';
const cachedRefProduct = 'https://shopee.vn/product/123456789/45364504032';
const failedProduct = 'https://shopee.vn/product/123456789/45364504030';

async function signInAdmin(page, origin, email) {
    await page.goto(new URL('/admin/login', origin).href);
    await page.getByLabel('Email quản trị').fill(email);
    await page.getByRole('button', { name: 'Tiếp tục' }).click();
    const password = page.locator('input[autocomplete=current-password]');
    await expect(password).toBeVisible();
    await password.fill('browser-fixture-123');
    const submit = page.getByRole('button', { name: 'Đăng nhập', exact: true });
    await submit.click();
    const cooldown = page.locator('.fi-no-notification', { hasText: 'Quá nhiều lần đăng nhập' });
    const outcome = await Promise.race([
        page.waitForURL(new URL('/admin', origin).href, { timeout: 10_000 }).then(() => 'ok'),
        cooldown.waitFor({ state: 'visible', timeout: 10_000 }).then(() => 'throttled'),
    ]);
    if (outcome === 'throttled') {
        const seconds = Number((await cooldown.textContent()).match(/(\d+)\s*giây/i)?.[1] || 10);
        await page.waitForTimeout((Math.min(Math.max(seconds, 1), 65) + 1) * 1000);
        await submit.click();
    }
    await expect(page).toHaveURL(/\/admin\/?$/);
    const nudge = page.locator('.fi-no-notification', { hasText: 'Đăng nhập an toàn hơn với passkey' });
    if (await nudge.isVisible().catch(() => false)) await nudge.getByRole('button', { name: 'Đóng thông báo' }).click();
}

test('admin commission inspector displays verified account breakdown and separates uncertain sources', async ({ page, baseURL }, testInfo) => {
    test.setTimeout(120_000);
    const origin = new URL(baseURL);
    origin.hostname = 'localhost';
    if (testInfo.project.name === 'mobile') await page.setViewportSize({ width: 320, height: 720 });
    await page.emulateMedia({ colorScheme: testInfo.project.name === 'mobile' ? 'dark' : 'light' });
    let checks = 0;
    let release;
    const waitForLoad = new Promise(resolve => { release = resolve; });
    let delayNext = true;
    await page.route('**/livewire*/update', async route => {
        const req = route.request();
        if (req.method() === 'POST' && req.postDataJSON()?.components?.some(component => component.calls?.some(call => call.method === 'testCommission'))) {
            checks++;
            if (delayNext) {
                delayNext = false;
                await waitForLoad;
            }
        }
        await route.continue();
    });

    await signInAdmin(page, origin, `browser-admin-${testInfo.project.name}@example.test`);
    await page.goto(new URL('/admin/shopee-browser-worker', origin).href);
    await expect(page.locator('[data-worker-primary-task]').getByRole('button', { name: 'Quét mã QR để đăng nhập Shopee', exact: true })).toBeVisible();
    const cta = page.locator('[data-worker-commission-task]').getByRole('link', { name: 'Kiểm tra hoa hồng', exact: true });
    await expect(cta).toBeVisible();
    await cta.click();
    await expect(page).toHaveURL(/\/admin\/shopee-commission-check$/);

    const panel = page.locator('[data-commission-inspector]');
    const result = panel.locator('[data-commission-result]');
    const input = panel.getByRole('textbox', { name: 'Link sản phẩm Shopee' });
    const submit = panel.getByRole('button', { name: 'Kiểm tra hoa hồng', exact: true });
    await expect(panel.getByText('Chưa kiểm tra sản phẩm nào.', { exact: false })).toBeVisible();
    await expect(input).toBeVisible();
    expect(checks).toBe(0);

    const fromLg = testInfo.project.name === 'tablet';
    await input.fill(fromLg ? lgProduct : validProduct);
    expect(checks).toBe(0);
    await submit.click();
    try {
        await expect(panel.getByText('Đang kiểm tra ưu đãi của tài khoản.', { exact: false })).toBeVisible();
        await expect(submit).toBeDisabled();
        await expect(input).not.toBeEditable();
        expect(checks).toBe(1);
    } finally {
        release();
    }

    await expect(result.getByText('Đã đối chiếu với tài khoản')).toBeVisible();
    await expect(result.getByText('Tài khoản của kết quả: ••••0149')).toBeVisible();
    if (fromLg) await expect(result.getByText('Sử dụng kết quả tài khoản đã xác minh trong bộ nhớ đệm', { exact: false })).toBeVisible();
    else await expect(result.getByText('Sử dụng kết quả tài khoản đã xác minh trong bộ nhớ đệm', { exact: false })).toHaveCount(0);
    const accountSource = fromLg ? 'LG Browser Worker' : 'Portal Cookie';
    await expect(result.getByText('Nguồn: Shopee Affiliate · ' + accountSource + '.', { exact: false })).toBeVisible();
    const v = key => result.locator('[data-commission-value="' + key + '"]');
    for (const [key, amount] of Object.entries(fromLg ? {
        price: '335.000 đ', platform: '8.375 đ', 'platform-rate': '2,5%',
        seller: '0 đ', 'seller-rate': '0%', cap: '40.000 đ',
        total: '8.375 đ', cashback: '5.862 đ', retained: '2.513 đ',
    } : {
        price: '2.000.000 đ', platform: '40.000 đ', 'platform-rate': '2,5%',
        seller: '100.000 đ', 'seller-rate': '5%', cap: '40.000 đ',
        total: '140.000 đ', cashback: '98.000 đ', retained: '42.000 đ',
    })) {
        await expect(v(key)).toHaveText(amount);
    }
    if (fromLg) await expect(result.getByText('Đã áp dụng giới hạn trần sàn.')).toHaveCount(0);
    else await expect(result.getByText('Đã áp dụng giới hạn trần sàn.')).toBeVisible();
    await expect(result.getByText('Phần XTRA không áp trần hoa hồng sàn.')).toBeVisible();
    await expect(result.getByText('Tổng tỷ lệ: ' + (fromLg ? '2,5%' : '7,5%') + ' trước giới hạn trần')).toBeVisible();
    expect(await panel.evaluate(el => el.scrollWidth <= el.clientWidth)).toBeTruthy();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBeTruthy();
    const verifiedShot = testInfo.outputPath('commission-verified-' + testInfo.project.name + '.png');
    await page.evaluate(() => window.scrollTo(0, 0));
    await page.screenshot({ path: verifiedShot, fullPage: true });
    await testInfo.attach('verified-account', { path: verifiedShot, contentType: 'image/png' });

    await input.fill(refProduct);
    await expect(result).toBeHidden();
    await expect(panel.getByText('Liên kết đã thay đổi.', { exact: false })).toBeVisible();
    expect(checks).toBe(1);
    await input.press('Enter');
    await expect(result.getByText('Dữ liệu tham khảo')).toBeVisible();
    await expect(result.getByText('Shopee yêu cầu xác minh phiên.', { exact: false })).toBeVisible();
    await expect(result.getByText('Giai đoạn: Portal Cookie.')).toBeVisible();
    await expect(result.getByText('Sử dụng kết quả tra cứu tài khoản gần nhất từ bộ nhớ đệm', { exact: false })).toHaveCount(0);
    await expect(result.getByText('Nguồn tham khảo: AddLiveTag.', { exact: false })).toBeVisible();
    await expect(v('total')).toHaveText('8.375 đ');
    await expect(result.locator('[data-commission-breakdown]')).toHaveCount(0);
    await expect(result.getByText('Đã đối chiếu với tài khoản')).toHaveCount(0);
    expect(checks).toBe(2);
    const referenceShot = testInfo.outputPath('commission-reference-' + testInfo.project.name + '.png');
    await page.evaluate(() => window.scrollTo(0, 0));
    await page.screenshot({ path: referenceShot, fullPage: true });
    await testInfo.attach('reference-only', { path: referenceShot, contentType: 'image/png' });

    await input.fill(cachedRefProduct);
    await submit.click();
    await expect(result.getByText('Dữ liệu tham khảo')).toBeVisible();
    await expect(result.getByText('Dữ liệu chưa khả dụng ở lần kiểm tra gần đây.')).toBeVisible();
    await expect(result.getByText('Giai đoạn: Nhận diện hoặc đối chiếu sản phẩm.')).toBeVisible();
    await expect(result.getByText('Sử dụng kết quả tra cứu tài khoản gần nhất từ bộ nhớ đệm', { exact: false })).toBeVisible();
    await expect(result.getByText('Shopee yêu cầu xác minh phiên.', { exact: false })).toHaveCount(0);
    await expect(v('total')).toHaveText('8.475 đ');
    await expect(result.locator('[data-commission-breakdown]')).toHaveCount(0);
    expect(checks).toBe(3);

    await input.fill(failedProduct);
    await submit.click();
    await expect(result.getByText('Chưa lấy được dữ liệu tài khoản')).toBeVisible();
    await expect(result.getByText('Shopee từ chối truy cập dữ liệu tài khoản.', { exact: false })).toBeVisible();
    await expect(result.getByText('Shopee yêu cầu xác minh phiên.', { exact: false })).toHaveCount(0);
    await expect(v('total')).toHaveText('Chưa xác định');
    await expect(result.locator('[data-commission-breakdown]')).toHaveCount(0);
    expect(checks).toBe(4);

    await page.goto(new URL('/admin/shopee-commission-check', origin).href);
    await expect(panel.getByText('Chưa kiểm tra sản phẩm nào.', { exact: false })).toBeVisible();
    expect(checks).toBe(4);
});

test('worker keeps QR and connection controls operable with large Vietnamese text on mobile', async ({ page, baseURL }, testInfo) => {
    test.skip(testInfo.project.name !== 'mobile', 'Narrow large-text mobile geometry');
    const origin = new URL(baseURL);
    origin.hostname = 'localhost';
    await page.setViewportSize({ width: 320, height: 844 });
    await page.emulateMedia({ colorScheme: 'dark' });
    await signInAdmin(page, origin, 'browser-admin-mobile@example.test');
    await page.waitForFunction(() => Boolean(window.__ADMIN_PREFS_RUNTIME?.config?.storageKey));
    await page.evaluate(() => {
        const key = window.__ADMIN_PREFS_RUNTIME.config.storageKey;
        const state = JSON.parse(localStorage.getItem(key) || '{}');
        state.prefs = { ...(state.prefs || {}), fontSize: 20, fontFamily: 'vn', density: 'loose', mode: 'dark', accent: 'clay' };
        localStorage.setItem(key, JSON.stringify(state));
    });
    await page.goto(new URL('/admin/shopee-browser-worker', origin).href);
    await page.waitForFunction(() => document.documentElement.dataset.font === 'vn'
        && window.getComputedStyle(document.documentElement).fontSize === '20px');
    await page.evaluate(() => document.fonts.ready);

    const qr = page.locator('[data-worker-primary-task]').getByRole('button', { name: /QR/i });
    const commission = page.locator('[data-worker-commission-task]').getByRole('link', { name: /Kiểm tra hoa hồng/i });
    const connect = page.locator('.fi-header-actions-ctn').getByRole('button', { name: /Kết nối worker (Windows|LG)/i });
    await expect(qr).toBeVisible();
    await expect(commission).toBeVisible();
    await expect(connect).toBeVisible();
    await expect(commission).toHaveAttribute('href', /\/admin\/shopee-commission-check$/);
    const metrics = await qr.evaluate(el => {
        const text = el.querySelector('.fi-btn-label') || el;
        const walker = document.createTreeWalker(text, window.NodeFilter.SHOW_TEXT);
        const boxes = [];
        for (let node = walker.nextNode(); node; node = walker.nextNode()) {
            if (!node.textContent.trim() || node.parentElement.closest('svg,.sr-only,.fi-sr-only')) continue;
            const range = document.createRange();
            range.selectNodeContents(node);
            boxes.push(...[...range.getClientRects()].filter(rect => rect.width > 0 && rect.height > 0));
        }
        const rows = [];
        for (const y of boxes.map(rect => rect.top).sort((a, b) => a - b)) {
            if (!rows.length || y - rows.at(-1) > 8) rows.push(y);
        }
        return { height: el.getBoundingClientRect().height, lineCount: rows.length };
    });
    const secondary = await commission.evaluate(el => ({
        height: el.getBoundingClientRect().height,
        borderWidth: Number.parseFloat(window.getComputedStyle(el).borderTopWidth),
        borderStyle: window.getComputedStyle(el).borderTopStyle,
    }));
    expect.soft(metrics.height, 'QR touch target at 20px').toBeGreaterThanOrEqual(55);
    expect.soft(metrics.lineCount, 'QR caption stays on a single visual line').toBe(1);
    expect.soft((await connect.boundingBox())?.height, 'Worker connection touch target at 20px').toBeGreaterThanOrEqual(55);
    expect.soft(secondary.height, 'Commission touch target at 20px').toBeGreaterThanOrEqual(55);
    expect.soft(secondary.borderWidth, 'Visible secondary action boundary').toBeGreaterThanOrEqual(1);
    expect.soft(secondary.borderStyle, 'Secondary action border style').not.toBe('none');
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBeTruthy();
});
