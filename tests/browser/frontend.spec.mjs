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
    await expect(page.locator('#errorBox')).toBeHidden();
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
    await expect(page.locator('#resultMetadataNotice')).toHaveText('Chưa có giá và ảnh của sản phẩm.');
    await expect(page.getByRole('link', { name: 'Mở Shopee', exact: true })).toHaveAttribute('href', /^https:\/\/s\.shopee\.vn\//);
    await expect(page.getByRole('button', { name: 'Sao chép', exact: true })).toBeVisible();
});

test('pasting a Shopee link preserves the viewport and keeps the result below the sticky header', async ({ page }) => {
    await page.setViewportSize({ width: page.viewportSize().width, height: 480 });
    await page.goto('/');
    await page.route('**/convert', (route) => route.fulfill({
        json: {
            ...mockedResult,
            product_price_vnd: 404000,
            estimated_cashback_vnd: 39592,
            product_name: 'Sản phẩm kiểm tra vị trí cuộn',
        },
    }));

    const input = page.getByLabel('Link sản phẩm', { exact: true });
    await input.fill(inputUrl);
    const before = await page.evaluate(() => window.scrollY);
    const response = page.waitForResponse((res) => res.url().endsWith('/convert') && res.request().method() === 'POST');
    await input.dispatchEvent('paste');
    await response;
    await expect(page.locator('#resultBox')).toBeVisible();
    await expect(page.locator('#resultProductName')).toHaveText('Sản phẩm kiểm tra vị trí cuộn');
    await expect(page.locator('#convertForm')).toHaveAttribute('aria-busy', 'false');
    await expect(input).toBeFocused();
    expect(await page.evaluate(() => window.scrollY)).toBe(before);

    // The explicit second submit may navigate to an existing result, but its heading must stay clear of the header.
    await page.getByRole('button', { name: 'Tạo link hoàn tiền' }).click();
    await expect.poll(() => page.evaluate(() => {
        const heading = document.getElementById('result-heading').getBoundingClientRect();
        const header = document.querySelector('.site-header').getBoundingClientRect();
        const nav = document.querySelector('.mobile-nav');
        const bottom = nav.getClientRects().length ? nav.getBoundingClientRect().top : window.innerHeight;
        return heading.top >= header.bottom && heading.bottom <= bottom;
    })).toBe(true);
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
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(await page.evaluate(() => innerWidth));
    const panel = page.locator('[data-ajax-container=orders]');
    const tab = (status) => panel.locator('a[data-ajax-link][href*="status=' + status + '"]');
    await tab('pending').click();
    await expect(tab('pending')).toHaveAttribute('aria-current', 'page');
    await expect(panel.locator('[data-ajax-content]')).toContainText('Bình giữ nhiệt inox 600 ml');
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
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(await page.evaluate(() => innerWidth));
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
            await expect(page.locator('[data-bank-list] .bank-logo-box').first()).toBeVisible();
            await search.press('Enter');
            await expect(trigger).toBeFocused();
            await expect(trigger).toContainText(/Vietcombank/i);
            await expect(trigger.locator('[data-bank-trigger-logo]')).toBeVisible();
        }
    }
});

test('renders rich AddLiveTag badges, breakdown, interactive price history chart, and Deals page without overflow', async ({ page, isMobile }) => {
    await page.goto('/san-deal-shopee');
    if (isMobile) await page.setViewportSize({ width: 320, height: 720 });
    await expect(page.getByRole('heading', { level: 1 })).toContainText(/Săn deal/i);
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(await page.evaluate(() => innerWidth));

    // Verify /deals/go direct redirect endpoint works end-to-end on the live app server
    const goRes = await page.request.get('/deals/go?shop_id=1806348695&item_id=45364504028', {
        headers: { Accept: 'application/json' },
    });
    expect(goRes.ok()).toBeTruthy();
    const goJson = await goRes.json();
    expect(goJson.ok).toBe(true);
    expect(goJson.affiliate_link).toMatch(/^https:\/\/s\.shopee\.vn\//);

    // Inject Shopee-style category + sidebar + 5-col grid via mocked partial to verify layout density & zero overflow at 320px/820px/1440px
    const sampleCards = Array.from({ length: 5 }, (_, idx) => `
        <article class="sp-card" data-deal-card>
            <a href="/deals/go?shop_id=1806348695&amp;item_id=${45364504020 + idx}" target="_blank" rel="noopener noreferrer nofollow" class="sp-card-link" data-deal-go>
                <div class="sp-card-media">
                    <div class="sp-card-fallback">SP</div>
                    <span class="sp-card-flag">Hoàn cao</span>
                    <span class="sp-card-rate num-tabular">HH 13,5%</span>
                </div>
                <div class="sp-card-body">
                    <h3 class="sp-card-title"><span class="sp-inline-badge">Xtra</span>Áo Hoodie Zip Unisex Form Rộng Nỉ Chân Cua Dày Dặn #${idx + 1}</h3>
                    <div class="sp-card-tags"><span class="sp-cashback-tag num-tabular">Hoàn ~13.702đ</span></div>
                    <div class="sp-card-meta">
                        <strong class="sp-price num-tabular"><span class="sp-currency">₫</span>145.000</strong>
                        <span class="sp-sold num-tabular">Đã bán 1,2k</span>
                    </div>
                </div>
            </a>
            <div class="sp-card-foot">
                <a href="/deals/go?shop_id=1806348695&amp;item_id=${45364504020 + idx}" target="_blank" rel="noopener noreferrer nofollow" class="sp-open-btn" data-deal-go>
                    <span data-deal-go-label>Mở Shopee</span>
                </a>
                <button type="button" class="sp-copy-btn" data-deal-copy-go="/deals/go?shop_id=1806348695&amp;item_id=${45364504020 + idx}" aria-label="Sao chép link hoàn tiền">C</button>
            </div>
        </article>`).join('');

    let releaseDeals;
    const pendingDeals = new Promise((resolve) => { releaseDeals = resolve; });
    await page.route(/\/san-deal-shopee\?.*tab=campaigns.*partial=1/, async (route) => {
        await pendingDeals;
        await route.fulfill({
            contentType: 'text/html; charset=utf-8',
            body: `
                <div class="sp-storefront">
                    <aside class="sp-sidebar"><div class="sp-side-block"><h2 class="sp-side-heading">BỘ LỌC TÌM KIẾM</h2></div></aside>
                    <div class="sp-main">
                        <div class="sp-sort-bar"><span class="sp-sort-label">Sắp xếp theo</span><div class="sp-sort-buttons"><a href="/san-deal-shopee" class="sp-sort-btn" data-active="true">Phổ Biến</a><a href="/san-deal-shopee?sort=2" class="sp-sort-btn">Hoa Hồng Cao</a></div></div>
                        <div class="sp-grid">${sampleCards}</div>
                    </div>
                </div>`,
        });
    });

    await page.locator('[data-ajax-tabs] a[href*="tab=campaigns"]').click();
    await expect(page.locator('[data-skeleton-variant="campaigns"]')).toBeVisible();
    await expect(page.locator('[data-skeleton-variant="products"]')).toBeHidden();
    releaseDeals();
    await expect(page.locator('[data-ajax-content] .sp-card[data-deal-card]')).toHaveCount(5);
    await expect(page.locator('[data-ajax-content] .sp-open-btn').first()).toContainText('Mở Shopee');
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(await page.evaluate(() => innerWidth));
    if (!isMobile && (await page.evaluate(() => innerWidth)) >= 1140) {
        const colCount = await page.locator('[data-ajax-content] .sp-grid').evaluate((el) => window.getComputedStyle(el).gridTemplateColumns.split(' ').length);
        expect(colCount).toBe(5);
    }
    if (isMobile) {
        const colCount = await page.locator('[data-ajax-content] .sp-grid').evaluate((el) => window.getComputedStyle(el).gridTemplateColumns.split(' ').length);
        expect(colCount).toBe(2);
    }

    await page.goto('/');
    if (isMobile) await page.setViewportSize({ width: 320, height: 720 });
    await page.route('**/convert', async (route) => {
        await route.fulfill({
            json: {
                ok: true,
                country: 'vn',
                shop_id: '1806348695',
                item_id: '45364504028',
                product_name: 'Tai Nghe Bluetooth Chống Ồn ANC',
                product_image: 'data:image/svg+xml,<svg xmlns="http://www.w3.org/2000/svg" width="80" height="80"><rect width="80" height="80" fill="%23eee"/></svg>',
                product_price_vnd: 150000,
                product_rating: 4.9,
                product_sales: 1200,
                shop_name: 'Audio Mall',
                category_name: 'Thiết bị âm thanh',
                is_xtra: true,
                is_capped: false,
                is_short_affiliate_link: true,
                estimated_commission_rate: 18,
                seller_rate_percent: 13.5,
                shopee_rate_percent: 4.5,
                seller_com_vnd: 20250,
                shopee_com_vnd: 6750,
                estimated_cashback_vnd: 18900,
                cashback_rate_percent: 70,
                affiliate_link: 'https://s.shopee.vn/MockShort99',
            },
        });
    });
    await page.route('**/product-history/45364504028*', async (route) => {
        await route.fulfill({
            json: {
                ok: true,
                item_id: '45364504028',
                status: 'success',
                range: { from: '2026-09-12', to: '2026-12-10', days: 90 },
                price: {
                    count: 3,
                    chart: {
                        labels: ['2026-09-20', '2026-10-15', '2026-12-01'],
                        price: [189000, 165000, 150000],
                        originalPrice: [210000, 210000, 210000],
                        discountPercent: [10, 21, 28],
                    },
                    stats: { min: 150000, max: 189000, avg: 168000, minDate: '2026-12-01', maxDate: '2026-09-20', isLowest: true, changeCount: 2 },
                    allTime: { minPrice: 145000 },
                },
                commission: null,
            },
        });
    });

    await page.evaluate(() => {
        document.getElementById('resultBox').dataset.historyEnabled = '1';
    });
    await page.getByLabel('Link sản phẩm', { exact: true }).fill(inputUrl);
    await page.getByRole('button', { name: 'Tạo link hoàn tiền' }).click();

    await expect(page.locator('#resultXtraBadge')).toBeVisible();
    await expect(page.locator('#resultCategoryBadge')).toHaveText('Thiết bị âm thanh');
    await expect(page.locator('#resultShortLinkBadge')).toBeVisible();
    await expect(page.locator('#resultEstCashback')).toContainText('18.900đ');
    await expect(page.locator('#resultCashbackRate')).not.toContainText('70%');
    await expect(page.locator('#resultCommissionBreakdown')).toHaveCount(0);
    await expect(page.locator('#resultMetadataNotice')).toBeHidden();
    await expect(page.locator('[data-history-metric="commission"]')).toHaveCount(0);

    // Price history opens and loads automatically without extra click
    await expect(page.locator('#resultHistoryPanel')).toBeVisible();
    await expect(page.locator('#historyKpis')).toContainText('Đang thấp nhất');
    await expect(page.locator('#historyChartHost svg')).toBeVisible();
    await expect(page.locator('#historyReadout')).toContainText('01/12/2026');
    await page.locator('#historyChartHost').focus();
    await page.keyboard.press('ArrowLeft');
    await expect(page.locator('#historyReadout')).toContainText('15/10/2026');
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(await page.evaluate(() => innerWidth));
});
