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

async function waitForNotificationHydration(page) {
    // A deliberate fixture navigation must not abort the panel's unrelated lazy component.
    await page.waitForFunction(() => window.Livewire?.all().some(component =>
        component.snapshot.memo.name === 'Filament\\Livewire\\DatabaseNotifications' && component.snapshot.memo.lazyLoaded !== false));
}

test('admin commission inspector displays verified account breakdown and separates uncertain sources', async ({ page, baseURL }, testInfo) => {
    test.setTimeout(120_000);
    const origin = new URL(baseURL);
    origin.hostname = 'localhost';
    if (testInfo.project.name === 'mobile' && testInfo.project.use.browserName !== 'webkit') await page.setViewportSize({ width: 320, height: 720 });
    await page.emulateMedia({ colorScheme: testInfo.project.name === 'mobile' ? 'dark' : 'light' });
    let checks = 0;
    const pageErrors = [];
    page.on('pageerror', (error) => pageErrors.push(error.message));
    let release;
    const waitForLoad = new Promise(resolve => { release = resolve; });
    let delayNext = true;
    let abortNext = false;
    let releaseAbortedRequest;
    const waitForAbort = new Promise(resolve => { releaseAbortedRequest = resolve; });
    await page.route('**/livewire*/update', async route => {
        const req = route.request();
        if (req.method() === 'POST' && req.postDataJSON()?.components?.some(component => component.calls?.some(call => call.method === 'testCommission'))) {
            checks++;
            if (delayNext) {
                delayNext = false;
                await waitForLoad;
            } else if (abortNext) {
                abortNext = false;
                await waitForAbort;
                await route.abort('failed');
                return;
            }
        }
        await route.continue();
    });

    await signInAdmin(page, origin, `browser-admin-${testInfo.project.name}@example.test`);
    await waitForNotificationHydration(page);
    await page.goto(new URL('/admin/shopee-browser-worker', origin).href);
    await waitForNotificationHydration(page);
    await expect(page.locator('[data-worker-primary-task]').getByRole('button', { name: 'Quét mã QR để đăng nhập Shopee', exact: true })).toBeVisible();
    const cta = page.locator('[data-worker-commission-task]').getByRole('link', { name: 'Kiểm tra hoa hồng', exact: true });
    await expect(cta).toBeVisible();
    await cta.click();
    await expect(page).toHaveURL(/\/admin\/shopee-commission-check$/);

    const panel = page.locator('[data-commission-inspector]');
    const result = panel.locator('[data-commission-result]');
    const input = panel.getByRole('textbox', { name: 'Link sản phẩm Shopee' });
    const submit = panel.getByRole('button', { name: 'Kiểm tra hoa hồng', exact: true });
    const controlGeometry = () => Promise.all([input, submit].map((control) => control.evaluate((el) => {
        const rect = el.getBoundingClientRect();
        return [rect.x, rect.y + window.scrollY, rect.width, rect.height];
    })));
    const assertStableTask = async (baseline) => {
        const current = await controlGeometry();
        current.forEach((box, index) => box.forEach((value, coordinate) => {
            expect.soft(Math.abs(value - baseline[index][coordinate]), 'Only the result region changes during inspection').toBeLessThanOrEqual(1);
        }));
    };
    await expect(panel.getByText('Chưa kiểm tra sản phẩm nào.', { exact: false })).toBeVisible();
    await expect(input).toBeVisible();
    expect(checks).toBe(0);

    const fromLg = testInfo.project.name === 'tablet';
    await input.fill(fromLg ? lgProduct : validProduct);
    expect(checks).toBe(0);
    const initialTaskGeometry = await controlGeometry();
    for (const [, , width, height] of initialTaskGeometry) {
        expect(width).toBeGreaterThanOrEqual(44);
        expect(height).toBeGreaterThanOrEqual(44);
    }
    const beforeShot = testInfo.outputPath('commission-before-' + testInfo.project.name + '.png');
    await page.screenshot({ path: beforeShot });
    await testInfo.attach('inspection-before', { path: beforeShot, contentType: 'image/png' });
    await submit.click();
    const resultSlot = panel.locator('[data-commission-result-slot]');
    const summary = resultSlot.locator('.admin-commission-result-summary');
    let pendingSummary;
    const measureSummary = () => summary.evaluate(el => {
        const rect = el.getBoundingClientRect();
        const task = el.closest('[data-commission-inspector]');
        const form = task.querySelector('form').getBoundingClientRect();
        const status = task.querySelector('[data-commission-loading-announcement]');
        const product = el.parentElement.querySelector('.admin-commission-product-summary').getBoundingClientRect();
        return { x: rect.x, y: rect.y, width: rect.width, height: rect.height, relativeY: rect.y - form.bottom, scrollY: window.scrollY, productY: product.y, productX: product.x, productWidth: product.width,
            statusDisplay: window.getComputedStyle(status).display, statusPosition: window.getComputedStyle(status).position,
            statusWidth: status.getBoundingClientRect().width, statusHeight: status.getBoundingClientRect().height,
            slotY: el.closest('[data-commission-result-slot]').getBoundingClientRect().y };
    });
    let pendingSummaryBox;
    try {
        await expect(submit).toBeDisabled();
        await expect(input).not.toBeEditable();
        await expect(panel.getByText('Đang kiểm tra ưu đãi của tài khoản.', { exact: false })).toBeHidden();
        await expect(resultSlot).toHaveAttribute('aria-busy', 'true');
        await expect(summary).toBeVisible();
        const mask = summary.locator('[data-admin-pending-value] > .admin-shimmer[aria-hidden="true"]:visible');
        await expect(mask).toHaveCount(3);
        expect(await mask.first().evaluate(el => window.getComputedStyle(el, '::after').animationName), 'Reduced-motion skeleton is static').toBe('none');
        await expect(panel.getByRole('status')).toHaveCount(1);
        await expect(panel.locator('[data-commission-loading-announcement]')).toHaveText('Đang tra cứu kết quả hoa hồng.');
        await expect(submit).toHaveCount(1);
        expect(await mask.evaluateAll(nodes => nodes.every(node => node.getBoundingClientRect().width <= node.parentElement.clientWidth + 1))).toBe(true);
        await expect(result).toBeHidden();
        pendingSummary = await summary.elementHandle();
        pendingSummaryBox = await measureSummary();
        expect(pendingSummaryBox.statusPosition, 'The single live status never adds a visible row').toBe('absolute');
        expect(pendingSummaryBox.statusWidth).toBeLessThanOrEqual(1);
        expect(pendingSummaryBox.statusHeight).toBeLessThanOrEqual(1);
        await assertStableTask(initialTaskGeometry);
        expect(checks).toBe(1);
        const loadingShot = testInfo.outputPath('commission-loading-' + testInfo.project.name + '.png');
        await page.screenshot({ path: loadingShot });
        await testInfo.attach('inspection-loading', { path: loadingShot, contentType: 'image/png' });
    } finally {
        const response = page.waitForResponse(res => res.url().includes('/update') &&
            res.request().postDataJSON()?.components?.some(component => component.calls?.some(call => call.method === 'testCommission')));
        release();
        const received = await response;
        expect(received.ok(), 'The authorized fixture lookup completed successfully').toBeTruthy();
    }

    await expect(result.getByText('Đã đối chiếu với tài khoản')).toBeVisible();
    await expect(resultSlot).not.toHaveAttribute('aria-busy', 'true');
    await expect(summary.locator('[data-admin-pending-value] > .admin-shimmer[aria-hidden="true"]:visible')).toHaveCount(0);
    expect(await summary.evaluate((current, pending) => current === pending, pendingSummary), 'The pending summary must be the actual result card').toBe(true);
    const readySummaryBox = await measureSummary();
    await testInfo.attach('commission-summary-geometry', {
        body: JSON.stringify({ pending: pendingSummaryBox, ready: readySummaryBox }, null, 2),
        contentType: 'application/json',
    });
    await expect(panel.locator('[data-commission-loading-announcement]')).toBeEmpty();
    for (const dim of ['x', 'y', 'width', 'relativeY', 'productX', 'productWidth']) {
        expect(Math.abs(readySummaryBox[dim] - pendingSummaryBox[dim]), `Summary ${dim} stays aligned on reveal`).toBeLessThanOrEqual(1);
    }
    await assertStableTask(initialTaskGeometry);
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

    // A failed refresh cannot expose another product's prior result or replay the lookup.
    await input.fill(failedProduct);
    abortNext = true;
    await input.press('Enter');
    try {
        await expect(resultSlot).toHaveAttribute('aria-busy', 'true');
        await expect(summary).toBeVisible();
        await expect.poll(() => result.evaluate(el => el.inert)).toBe(true);
        await expect(result).toHaveAttribute('aria-hidden', 'true');
        await expect(input).toBeFocused();
        await input.press('Enter');
        expect(checks).toBe(2);
    } finally {
        releaseAbortedRequest();
    }
    await expect(resultSlot.getByText('Không nhận được kết quả mới.', { exact: false })).toBeVisible();
    await expect(result).toBeHidden();
    await expect(resultSlot).not.toHaveAttribute('aria-busy', 'true');
    await expect(input).toBeEditable();
    await expect(input).toBeFocused();
    expect(checks).toBe(2);

    await input.fill(refProduct);
    await expect(result).toBeHidden();
    await expect(panel.getByText('Liên kết đã thay đổi.', { exact: false })).toBeVisible();
    expect(checks).toBe(2);
    await input.press('Enter');
    await expect(result.getByText('Dữ liệu tham khảo')).toBeVisible();
    await expect(result.getByText('Shopee yêu cầu xác minh phiên.', { exact: false })).toBeVisible();
    await expect(result.getByText('Giai đoạn: Portal Cookie.')).toBeVisible();
    await expect(result.getByText('Sử dụng kết quả tra cứu tài khoản gần nhất từ bộ nhớ đệm', { exact: false })).toHaveCount(0);
    await expect(result.getByText('Nguồn tham khảo: AddLiveTag.', { exact: false })).toBeVisible();
    await expect(v('total')).toHaveText('8.375 đ');
    await expect(result.locator('[data-commission-breakdown]')).toHaveCount(0);
    await expect(result.getByText('Đã đối chiếu với tài khoản')).toHaveCount(0);
    expect(checks).toBe(3);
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
    expect(checks).toBe(4);

    await input.fill(failedProduct);
    await submit.click();
    await expect(result.getByText('Chưa lấy được dữ liệu tài khoản')).toBeVisible();
    await expect(result.getByText('Shopee từ chối truy cập dữ liệu tài khoản.', { exact: false })).toBeVisible();
    await expect(result.getByText('Shopee yêu cầu xác minh phiên.', { exact: false })).toHaveCount(0);
    await expect(v('total')).toHaveText('Chưa xác định');
    await expect(result.locator('[data-commission-breakdown]')).toHaveCount(0);
    expect(checks).toBe(5);

    await waitForNotificationHydration(page);
    await page.goto(new URL('/admin/shopee-commission-check', origin).href);
    await waitForNotificationHydration(page);
    await expect(panel.getByText('Chưa kiểm tra sản phẩm nào.', { exact: false })).toBeVisible();
    expect(checks).toBe(5);

    // An empty local request must be rejected by validation, before the mock lookup.
    await submit.click();
    await expect(panel.getByText('Vui lòng nhập link sản phẩm Shopee.', { exact: true })).toBeVisible();
    await expect(input).toHaveAttribute('aria-invalid', 'true');
    await expect(input).toHaveAttribute('aria-describedby', /commission-input-hint.*commission-input-error/);
    await expect(panel.locator('#commission-input-error')).toHaveAttribute('role', 'alert');
    await expect(result).toHaveCount(0);
    expect(checks).toBe(6);
    expect(pageErrors, 'Unexpected inspector page errors').toEqual([]);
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

test('commission inspector keeps the stacked product controls reachable without scrolling at large mobile text', async ({ page, baseURL }, testInfo) => {
    test.skip(testInfo.project.name !== 'mobile', 'Narrow mobile first-fold and touch geometry');
    const origin = new URL(baseURL);
    origin.hostname = 'localhost';
    await page.setViewportSize({ width: 390, height: 844 });
    await page.emulateMedia({ colorScheme: 'dark' });
    let checks = 0;
    await page.route('**/livewire*/update', async (route) => {
        if (route.request().postDataJSON()?.components?.some((component) => component.calls?.some((call) => call.method === 'testCommission'))) checks++;
        await route.continue();
    });
    await signInAdmin(page, origin, 'browser-ux-10@example.test');
    await page.waitForFunction(() => Boolean(window.__ADMIN_PREFS_RUNTIME?.config?.storageKey));

    const profiles = [
        { width: 390, height: 844, fontSize: 15, fontFamily: 'inter', touch: 44, density: 'standard' },
        { width: 320, height: 720, fontSize: 20, fontFamily: 'inter', touch: 55, density: 'loose' },
        { width: 320, height: 720, fontSize: 20, fontFamily: 'vn', touch: 55, density: 'loose' },
    ];
    for (const profile of profiles) {
        await page.setViewportSize({ width: profile.width, height: profile.height });
        await page.evaluate((prefs) => {
            const key = window.__ADMIN_PREFS_RUNTIME.config.storageKey;
            const state = JSON.parse(window.localStorage.getItem(key) || '{}');
            state.prefs = { ...(state.prefs || {}), fontSize: prefs.fontSize, fontFamily: prefs.fontFamily, density: prefs.density, mode: 'dark', accent: 'clay' };
            window.localStorage.setItem(key, JSON.stringify(state));
        }, profile);
        await page.goto(new URL('/admin/shopee-commission-check', origin).href);
        await page.waitForFunction((prefs) => document.documentElement.dataset.font === prefs.fontFamily
            && window.getComputedStyle(document.documentElement).fontSize === prefs.fontSize + 'px', profile);
        await page.evaluate(() => document.fonts.ready);
        await page.evaluate(() => window.scrollTo(0, 0));

        const panel = page.locator('[data-commission-inspector]');
        const input = panel.getByRole('textbox', { name: 'Link sản phẩm Shopee' });
        const submit = panel.getByRole('button', { name: 'Kiểm tra hoa hồng', exact: true });
        const connect = panel.getByRole('link', { name: 'Quản lý kết nối Shopee' });
        const account = panel.getByText('••••0149', { exact: true });
        const caution = panel.getByText(/không xác nhận.*ưu đãi/i);
        await expect(account).toBeVisible();
        await expect(panel.getByText('Phiên đã hết hạn', { exact: true })).toBeVisible();
        await expect(caution).toBeVisible();
        await expect(input).toBeVisible();
        await expect(submit).toBeVisible();
        await expect(connect).toHaveAttribute('href', /\/admin\/shopee-browser-worker$/);
        await expect(panel.getByText('Chưa kiểm tra sản phẩm nào.', { exact: false })).toBeVisible();

        const metrics = await input.evaluate((el) => {
            const rect = el.getBoundingClientRect();
            const style = window.getComputedStyle(el);
            const placeholder = window.getComputedStyle(el, '::placeholder');
            const canvas = document.createElement('canvas');
            const ctx = canvas.getContext('2d');
            ctx.font = placeholder.font;
            const text = el.placeholder;
            const width = ctx.measureText(text).width
                + Math.max(text.length - 1, 0) * (Number.parseFloat(placeholder.letterSpacing) || 0);
            const available = el.clientWidth - Number.parseFloat(style.paddingLeft) - Number.parseFloat(style.paddingRight);
            return { y: rect.y, height: rect.height, bottom: rect.bottom, font: Number.parseFloat(style.fontSize), over: width - available, viewport: window.innerHeight };
        });
        const button = await submit.boundingBox();
        const connection = await connect.boundingBox();
        const accountBox = await account.boundingBox();
        const cautionBox = await caution.boundingBox();
        const profileName = profile.width + 'px ' + profile.fontFamily + ' @' + profile.fontSize;
        expect.soft(metrics.height, profileName + ' input hit target').toBeGreaterThanOrEqual(profile.touch);
        expect.soft(metrics.bottom, profileName + ' input in first fold').toBeLessThanOrEqual(metrics.viewport);
        expect.soft(button?.height, profileName + ' submit hit target').toBeGreaterThanOrEqual(profile.touch);
        expect.soft((button?.y ?? Infinity) + (button?.height ?? Infinity), profileName + ' submit in first fold').toBeLessThanOrEqual(metrics.viewport);
        expect.soft(button?.y, profileName + ' stacked controls').toBeGreaterThanOrEqual(metrics.bottom);
        expect.soft(connection?.height, profileName + ' connection link touch target').toBeGreaterThanOrEqual(profile.touch);
        expect.soft(metrics.over, profileName + ' placeholder is not clipped').toBeLessThanOrEqual(1);
        expect.soft(metrics.font, profileName + ' consistent editable text').toBe(profile.fontSize === 15 ? 14 : 20);
        expect.soft((accountBox?.y ?? Infinity) + (accountBox?.height ?? Infinity), profileName + ' masked account above submit').toBeLessThan(button?.y ?? 0);
        expect.soft((cautionBox?.y ?? Infinity) + (cautionBox?.height ?? Infinity), profileName + ' warning above submit').toBeLessThan(button?.y ?? 0);
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBeTruthy();
        expect(checks).toBe(0);
        const shot = testInfo.outputPath('commission-first-fold-' + profile.width + '-' + profile.fontFamily + '.png');
        await page.screenshot({ path: shot });
        await testInfo.attach(profileName, { path: shot, contentType: 'image/png' });
    }
});

test('commission inspector keeps the real result and complete status beside the submitted task', async ({ page, baseURL }, testInfo) => {
    test.skip(testInfo.project.name !== 'mobile', 'Result-first 320px large Vietnamese text');
    test.setTimeout(120_000);
    const origin = new URL(baseURL);
    origin.hostname = 'localhost';
    await page.setViewportSize({ width: 320, height: 720 });
    await page.emulateMedia({ colorScheme: 'dark' });
    let checks = 0;
    let release;
    const heldResponse = new Promise(resolve => { release = resolve; });
    let holdFirst = true;
    const pageErrors = [];
    page.on('pageerror', error => pageErrors.push(error.message));
    await page.route('**/livewire*/update', async (route) => {
        const request = route.request();
        if (request.method() === 'POST' && request.postDataJSON()?.components?.some(component => component.calls?.some(call => call.method === 'testCommission'))) {
            checks++;
            if (holdFirst) {
                holdFirst = false;
                await heldResponse;
            }
        }
        await route.continue();
    });
    // The prior full inspector flow spends four attempts on its own admin.
    // Use a distinct seeded fixture principal; the real per-admin limiter stays enabled.
    await signInAdmin(page, origin, 'browser-ux-9@example.test');
    await page.waitForFunction(() => Boolean(window.__ADMIN_PREFS_RUNTIME?.config?.storageKey));
    await page.waitForLoadState('networkidle');
    await page.evaluate(() => {
        const key = window.__ADMIN_PREFS_RUNTIME.config.storageKey;
        const state = JSON.parse(localStorage.getItem(key) || '{}');
        state.prefs = { ...(state.prefs || {}), fontSize: 20, fontFamily: 'vn', density: 'loose', mode: 'dark', accent: 'clay' };
        localStorage.setItem(key, JSON.stringify(state));
    });
    await page.goto(new URL('/admin/shopee-commission-check', origin).href);
    await page.waitForFunction(() => document.documentElement.dataset.font === 'vn'
        && window.getComputedStyle(document.documentElement).fontSize === '20px');
    await page.evaluate(() => document.fonts.ready);
    await page.evaluate(() => window.scrollTo(0, 0));

    const panel = page.locator('[data-commission-inspector]');
    const input = panel.getByRole('textbox', { name: 'Link sản phẩm Shopee' });
    const submit = panel.getByRole('button', { name: 'Kiểm tra hoa hồng', exact: true });
    const result = panel.locator('[data-commission-result]');
    const hint = panel.locator('#commission-input-hint');
    const connect = panel.getByRole('link', { name: 'Quản lý kết nối Shopee' });
    const getBox = control => control.evaluate(el => {
        const r = el.getBoundingClientRect();
        return { x: r.x, y: r.y + window.scrollY, width: r.width, height: r.height, bottom: r.bottom + window.scrollY };
    });
    const primary = () => Promise.all([input, submit].map(getBox));
    const scrollState = () => page.evaluate(() => ({ y: window.scrollY, href: window.location.href, length: window.history.length, height: window.innerHeight }));
    const assertNoIntentChange = async (baseline, before, label) => {
        const cur = await primary();
        cur.forEach((box, i) => ['x', 'y', 'width', 'height'].forEach(key =>
            expect.soft(Math.abs(box[key] - baseline[i][key]), label + ' primary control ' + key).toBeLessThanOrEqual(1)));
        const after = await scrollState();
        expect.soft(Math.abs(after.y - before.y), label + ' no automatic scroll').toBeLessThanOrEqual(1);
        expect(after.href).toBe(before.href);
        expect(after.length).toBe(before.length);
        expect(await panel.evaluate(el => !el.querySelector('[data-commission-result]')?.contains(document.activeElement))).toBeTruthy();
    };
    const assertNext = async (region, label) => {
        await expect(region).toBeVisible();
        const task = await getBox(submit);
        const area = await getBox(region);
        const helper = await getBox(hint);
        const connection = await getBox(connect);
        expect.soft(area.y - task.bottom, label + ' directly below submit').toBeLessThanOrEqual(16);
        expect.soft(area.y, label + ' never overlaps the submit control').toBeGreaterThanOrEqual(task.bottom);
        expect.soft(helper.y, label + ' precedes secondary full-link guidance').toBeGreaterThanOrEqual(area.bottom);
        expect.soft(connection.y, label + ' precedes secondary connection action').toBeGreaterThanOrEqual(area.bottom);
    };
    const assertStatusUnclipped = async (badge, label) => {
        const m = await badge.evaluate(el => {
            const box = el.getBoundingClientRect(), range = document.createRange();
            range.selectNodeContents(el);
            return {
                horizontal: el.scrollWidth - el.clientWidth,
                vertical: el.scrollHeight - el.clientHeight,
                outside: [...range.getClientRects()].some(r => r.width > 0 && r.height > 0 &&
                    (r.left < box.left - 1 || r.right > box.right + 1 || r.top < box.top - 1 || r.bottom > box.bottom + 1)),
            };
        });
        expect.soft(m.horizontal, label + ' full status label width').toBeLessThanOrEqual(1);
        expect.soft(m.vertical, label + ' full status label height').toBeLessThanOrEqual(1);
        expect.soft(m.outside, label + ' text ink within its box').toBeFalsy();
    };
    const shot = async (name, fullPage = false) => {
        const path = testInfo.outputPath('commission-result-first-' + name + '.png');
        await page.screenshot({ path, fullPage });
        await testInfo.attach(name, { path, contentType: 'image/png' });
    };

    await expect(input).toHaveAttribute('aria-describedby', 'commission-input-hint');
    await expect(hint).toContainText('Dán link đầy đủ của sản phẩm Shopee Việt Nam.');
    await expect(connect).toHaveAttribute('href', /\/admin\/shopee-browser-worker$/);
    await assertNext(panel.getByText('Chưa kiểm tra sản phẩm nào.', { exact: false }), 'empty result');
    expect(checks).toBe(0);
    const cases = [
        { url: validProduct, status: 'Đã đối chiếu với tài khoản', label: 'Tổng hoa hồng dự kiến', qualifier: ', chưa đối soát', amount: '140.000 đ', breakdown: 1 },
        { url: refProduct, status: 'Dữ liệu tham khảo', label: 'Hoa hồng tham khảo', qualifier: ', chưa đối chiếu tài khoản', amount: '8.375 đ', breakdown: 0 },
        { url: failedProduct, status: 'Chưa lấy được dữ liệu tài khoản', label: 'Tổng hoa hồng chưa xác minh', qualifier: null, amount: 'Chưa xác định', breakdown: 0 },
    ];
    for (const [i, state] of cases.entries()) {
        await input.fill(state.url);
        if (i > 0) {
            await expect(result).toBeHidden();
            await assertNext(panel.getByText('Liên kết đã thay đổi.', { exact: false }), 'dirty result');
        }
        await page.evaluate(() => window.scrollTo(0, 0));
        const baseline = await primary(), before = await scrollState();
        expect(baseline[1].bottom).toBeLessThanOrEqual(before.height);
        await submit.click();
        if (i === 0) {
            try {
                const loading = panel.locator('[data-commission-result-slot]');
                const summary = loading.locator('.admin-commission-result-summary');
                await assertNext(loading, 'real held result');
                await expect(loading).toHaveAttribute('aria-busy', 'true');
                await expect(summary).toBeVisible();
                await expect(summary.locator('[data-admin-pending-value] > .admin-shimmer[aria-hidden="true"]:visible')).toHaveCount(3);
                const display = loading.locator('.admin-commission-result');
                await expect(display).toHaveAttribute('aria-hidden', 'true');
                await expect.poll(() => display.evaluate(el => el.inert)).toBe(true);
                await expect(panel.getByRole('status').filter({ hasText: 'Đang tra cứu kết quả hoa hồng.' })).toHaveCount(1);
                await expect(panel.getByText('Đang kiểm tra ưu đãi của tài khoản.', { exact: false })).toBeHidden();
                await expect(submit).toBeDisabled();
                await expect(input).not.toBeEditable();
                await expect(result).toBeHidden();
                await assertNoIntentChange(baseline, before, 'held result');
                expect(checks).toBe(1);
                await shot('held');
            } finally {
                release();
            }
        }
        const badge = result.getByText(state.status, { exact: true });
        const total = result.locator('[data-commission-value="total"]');
        await expect(badge).toBeVisible();
        await assertNext(result, state.status);
        await assertNoIntentChange(baseline, before, state.status);
        await assertStatusUnclipped(badge, state.status);
        await expect(total).toHaveCount(1);
        await expect(total).toHaveText(state.amount);
        const lead = result.locator('.admin-commission-result-lead');
        const headline = lead.locator('.admin-commission-result-label');
        await expect(headline.getByText(state.label, { exact: true })).toBeVisible();
        if (state.qualifier) {
            await expect(headline.getByText(state.qualifier, { exact: true })).toBeVisible();
        } else {
            await expect(headline.locator('.admin-commission-result-qualifier')).toHaveCount(0);
        }
        const order = await lead.evaluate(el => {
            const label = el.querySelector('.admin-commission-result-label');
            const amount = el.querySelector('[data-commission-value="total"]');
            const status = el.querySelector('.admin-commission-result-status');
            const box = label.getBoundingClientRect(), range = document.createRange();
            range.selectNodeContents(label);
            return {
                sameDescription: label.parentElement === amount.parentElement,
                labelBeforeAmount: Boolean(label.compareDocumentPosition(amount) & window.Node.DOCUMENT_POSITION_FOLLOWING),
                labelBottom: box.bottom + window.scrollY,
                amountTop: amount.getBoundingClientRect().top + window.scrollY,
                labelFits: [...range.getClientRects()].filter(r => r.width > 0 && r.height > 0)
                    .every(r => r.left >= box.left - 1 && r.right <= box.right + 1 && r.top >= box.top - 1 && r.bottom <= box.bottom + 1),
                statusInLead: status.contains(el.querySelector('.fi-badge-label')),
            };
        });
        expect(order.sameDescription).toBeTruthy();
        expect(order.labelBeforeAmount).toBeTruthy();
        expect.soft(order.labelBottom, state.status + ' qualification before amount').toBeLessThanOrEqual(order.amountTop + 1);
        expect.soft(order.labelFits, state.status + ' full qualification visible before amount').toBeTruthy();
        expect(order.statusInLead).toBeTruthy();
        const moneyBox = await getBox(total);
        expect.soft(moneyBox.bottom, state.status + ' amount in first fold').toBeLessThanOrEqual(before.height);
        expect.soft(moneyBox.y, state.status + ' amount after submit').toBeGreaterThanOrEqual(baseline[1].bottom);
        await expect(result.locator('[data-commission-breakdown]')).toHaveCount(state.breakdown);
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBeTruthy();
        expect(checks).toBe(i + 1);
        await shot('state-' + i, true);
    }
    await connect.scrollIntoViewIfNeeded();
    const reach = await connect.evaluate(el => {
        const r = el.getBoundingClientRect(); let hits = 0;
        for (const fx of [.1, .5, .9]) for (const fy of [.1, .5, .9]) {
            const target = document.elementFromPoint(r.left + r.width * fx, r.top + r.height * fy);
            if (target && (target === el || el.contains(target))) hits++;
        }
        return { hits, height: r.height };
    });
    expect(reach.height).toBeGreaterThanOrEqual(55);
    expect(reach.hits).toBe(9);
    expect(checks).toBe(3);
    expect(pageErrors, 'Unexpected inspector page errors').toEqual([]);
});
