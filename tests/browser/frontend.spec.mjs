import { expect, test } from '@playwright/test';

const inputUrl = 'https://shopee.vn/Binh-giu-nhiet-i.1806348695.45364504028';
const mockedResult = {
    ok: true,
    affiliate_link: 'https://s.shopee.vn/an_redir',
    product_name: 'Kết quả từ yêu cầu cũ',
    cashback_rate_percent: 70,
    item_id: 45364504028,
};

async function signIn(page, project) {
    await page.goto('/login');
    await page.locator('[name=email]').fill('browser-' + project + '@example.test');
    await page.locator('[name=password]').fill('browser-fixture-123');
    await Promise.all([
        page.waitForURL('**/'),
        page.getByRole('main').getByRole('button', { name: 'Đăng nhập', exact: true }).click(),
    ]);
}

test('converts a verified Shopee URL and opens an accessible help dialog', async ({ page, isMobile }) => {
    await page.goto('/');
    if (isMobile) await page.setViewportSize({ width: 320, height: 720 });
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(/Tạo link\s+hoàn tiền/);
    await expect(page.getByRole('button', { name: 'Tạo link hoàn tiền' })).toHaveCSS('background-color', 'rgb(209, 61, 34)');
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(await page.evaluate(() => innerWidth));

    const guide = page.getByRole('link', { name: 'Cách nhận hoàn tiền' });
    await guide.click();
    const dialog = page.getByRole('dialog', { name: 'Cách nhận hoàn tiền' });
    await expect(dialog).toBeVisible();
    await expect(dialog.getByRole('listitem')).toHaveCount(3);
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(guide).toBeFocused();

    await page.getByLabel('Link sản phẩm', { exact: true }).fill(inputUrl);
    const response = page.waitForResponse((request) => request.url().endsWith('/convert') && request.request().method() === 'POST');
    await page.getByRole('button', { name: 'Tạo link hoàn tiền' }).click();
    expect((await response).ok()).toBeTruthy();
    await expect(page.locator('#resultProductName')).toContainText(/Binh giu nhiet/i);
    await expect(page.getByRole('link', { name: 'Mở Shopee', exact: true })).toHaveAttribute('href', /^https:\/\/s\.shopee\.vn\//);
    await expect(page.getByRole('button', { name: 'Sao chép', exact: true })).toBeVisible();
});

test('clearing a pending conversion prevents a late response from restoring the result', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'no-preference' });
    await page.goto('/');
    let release;
    const pending = new Promise((resolve) => { release = resolve; });
    await page.route('**/convert', async (route) => {
        await pending;
        await route.fulfill({ json: mockedResult }).catch(() => {});
    });

    const field = page.getByLabel('Link sản phẩm', { exact: true });
    const started = page.waitForRequest('**/convert');
    await field.fill(inputUrl);
    await page.getByRole('button', { name: 'Tạo link hoàn tiền' }).click();
    await started;
    await expect(page.locator('#convertForm')).toHaveAttribute('aria-busy', 'true');
    const skeleton = page.locator('#converterShimmer');
    await expect(skeleton).toBeVisible();
    const light = () => skeleton.locator('.shimmer').first().evaluate((element) => window.getComputedStyle(element, '::after').animationName);
    await expect.poll(light).toBe('shimmer-sweep');
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await expect.poll(light).toBe('none');
    await expect(skeleton).toBeVisible();
    await page.getByRole('button', { name: 'Xóa link đã nhập' }).click();
    release();
    await expect(field).toHaveValue('');
    await expect(skeleton).toBeHidden();
    await expect(page.locator('#resultBox')).toBeHidden();
    await expect(page.getByRole('button', { name: 'Tạo link hoàn tiền' })).toBeEnabled();
});

test('preserves the order filter on failure, supports retry and restores it on Back', async ({ page }, testInfo) => {
    await signIn(page, testInfo.project.name);
    await page.goto('/orders');
    const panel = page.locator('[data-ajax-container=orders]');
    const tab = (status) => panel.locator('a[data-ajax-link][href*="status=' + status + '"]');
    await tab('pending').click();
    await expect(tab('pending')).toHaveAttribute('aria-current', 'page');
    const before = await panel.locator('[data-ajax-content]').textContent();

    let release;
    const pending = new Promise((resolve) => { release = resolve; });
    const fail = async (route) => {
        await pending;
        await route.fulfill({ status: 503, body: 'Unavailable' });
    };
    await page.route(/\/orders\?.*status=unlocked.*partial=1/, fail);
    const stage = panel.locator('[data-ajax-stage]');
    const bounds = await stage.boundingBox();
    const skeleton = stage.locator('[data-ajax-skeleton]');
    await tab('unlocked').click();
    await expect(skeleton).toBeVisible();
    expect((await stage.boundingBox()).height).toBe(bounds.height);
    release();
    await expect(panel.getByText('Chưa tải được dữ liệu.', { exact: false })).toBeVisible();
    await expect(skeleton).toBeHidden();
    await expect(tab('pending')).toHaveAttribute('aria-current', 'page');
    expect(await panel.locator('[data-ajax-content]').textContent()).toBe(before);
    await page.unroute(/\/orders\?.*status=unlocked.*partial=1/, fail);

    await panel.getByRole('button', { name: 'Thử lại' }).click();
    await expect(tab('unlocked')).toHaveAttribute('aria-current', 'page');
    await expect(page).toHaveURL(/status=unlocked/);
    await page.goBack();
    await expect(tab('pending')).toHaveAttribute('aria-current', 'page');
});

test('reviews a withdrawal before submission and restores focus on cancel', async ({ page }, testInfo) => {
    await signIn(page, testInfo.project.name);
    await page.goto('/wallet');
    await page.locator('#withdrawAmount').fill('50000');
    const review = page.locator('#openWithdrawConfirmBtn');
    await review.click();
    const dialog = page.locator('#withdrawConfirmModal');
    await expect(dialog).toBeVisible();
    await expect(dialog.locator('#modalNetAmount')).toContainText(/\d/);
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(review).toBeFocused();
    await review.click();
    await dialog.locator('#confirmWithdrawSubmitBtn').click();
    await expect(page).toHaveURL(/\/wallet\?tab=withdrawals/);
    await expect(page.locator('[data-ajax-content]')).toContainText('NGUYEN VAN AN');
});

test('profile and wallet fit the viewport before a bank account is saved', async ({ page, isMobile }, testInfo) => {
    if (isMobile) await page.setViewportSize({ width: 320, height: 720 });
    await page.goto('/register');
    await page.locator('[name=name]').fill('Tài khoản thử');
    await page.locator('[name=email]').fill('new-' + testInfo.project.name + '@example.test');
    await page.locator('[name=password]').fill('browser-fixture-123');
    await page.locator('[name=password_confirmation]').fill('browser-fixture-123');
    await Promise.all([
        page.waitForURL('**/'),
        page.getByRole('main').getByRole('button', { name: /Đăng ký|Tạo tài khoản/i }).click(),
    ]);

    for (const route of ['/profile', '/wallet']) {
        await page.goto(route);
        await expect(page.locator('[data-bank-trigger]')).toBeVisible();
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(await page.evaluate(() => innerWidth));
        if (route === '/profile') {
            const trigger = page.locator('[data-bank-trigger]');
            await trigger.click();
            const search = page.getByRole('combobox', { name: 'Tìm ngân hàng theo tên, mã hoặc BIN' });
            await search.fill('Vietcombank');
            await expect(search).toHaveAttribute('aria-activedescendant', /-option-0$/);
            await search.press('Enter');
            await expect(trigger).toBeFocused();
            await expect(trigger).toContainText(/Vietcombank/i);
        }
    }
});
