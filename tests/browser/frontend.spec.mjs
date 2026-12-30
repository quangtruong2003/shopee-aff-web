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

const bankEditButtonName = /^(Thêm tài khoản ngân hàng|Thay đổi tài khoản)$/;

async function authorizeBankSection(page, workspace, password = 'browser-fixture-123') {
    const edit = workspace.getByRole('button', { name: bankEditButtonName });
    if (await edit.count() && await edit.first().isVisible()) return;
    const field = workspace.locator('input[name="current_password"]').first();
    await expect(field).toBeVisible();
    await field.fill(password);
    await field.locator('xpath=ancestor::form').getByRole('button', { name: /Xác minh/ }).click();
    await expect(edit).toBeVisible();
}

function navigation(page) {
    return page.locator(page.viewportSize().width >= 1280 ? '.desktop-nav' : '#site-menu .site-menu-nav');
}

async function chooseNavigation(page, label) {
    if (label === 'Tài khoản') {
        await page.locator('[data-account-open]').click();
        await page.locator('#header-account-dialog').getByRole('link', { name: 'Hồ sơ cá nhân', exact: true }).click();
        return;
    }
    const toggle = page.locator('[data-site-menu-open]');
    if (await toggle.isVisible() && !(await page.locator('#site-menu').evaluate((menu) => menu.hasAttribute('data-open')))) {
        await toggle.click();
    }
    await navigation(page).getByRole('link', { name: label, exact: true, includeHidden: true }).click();
}

test('final quality audit captures customer pages and checks document integrity', async ({ page }, testInfo) => {
    const failures = [];
    const runtimeErrors = [];
    page.on('pageerror', error => runtimeErrors.push(error.message));
    const paths = ['/', '/san-deal', '/ma-giam-gia', '/login', '/register', '/forgot-password', '/orders', '/wallet', '/profile'];
    for (const [index, path] of paths.entries()) {
        if (path === '/orders') await signIn(page, testInfo.project.name);
        const response = await page.goto(path);
        expect(response.status(), path).toBe(200);
        await expect(page.locator('main h1')).toBeVisible();
        await page.evaluate(() => document.fonts.ready);
        const findings = await page.evaluate(() => {
            const visible = el => !!el.getClientRects().length && !el.closest('[inert],[aria-hidden="true"]') && window.window.getComputedStyle(el).visibility !== 'hidden';
            const controls = [...document.querySelectorAll('main button:not([disabled]),main a[href],main input:not([type="hidden"]):not([disabled]),main select:not([disabled]),main textarea:not([disabled])')].filter(visible);
            const unnamed = controls.filter(el => !(el.getAttribute('aria-label') || el.getAttribute('aria-labelledby') || el.labels?.length || el.textContent.trim() || el.getAttribute('title') || el.querySelector('img[alt]:not([alt=""])'))).map(el => ({tag:el.tagName, id:el.id, name:el.getAttribute('name'), class:el.className}));
            const ids = [...document.querySelectorAll('[id]')].map(el=>el.id);
            return {overflow:document.documentElement.scrollWidth>innerWidth, headings:document.querySelectorAll('main h1').length, duplicateIds:[...new Set(ids.filter((id,i)=>ids.indexOf(id)!==i))], unnamed};
        });
        console.log('AUDIT', testInfo.project.name, path, JSON.stringify(findings));
        if (findings.overflow || findings.headings!==1 || findings.duplicateIds.length || findings.unnamed.length) failures.push({path,...findings});
        await page.screenshot({path:testInfo.outputPath(String(index+1).padStart(2,'0')+'-page.jpg'),type:'jpeg',quality:70});
    }
    expect(runtimeErrors).toEqual([]);
    expect(failures).toEqual([]);
});

test('footer adapts to viewport and auth layout without hiding legal links', async ({ page }) => {
    const original = page.viewportSize();
    await page.goto('/');
    const footer = page.locator('footer.site-footer');
    await expect(footer).toHaveAttribute('data-footer-variant', 'full');
    const groups = footer.locator('.site-footer-group');
    await expect(groups).toHaveCount(4);
    for (const width of [320, 375, 390, 640, 820, 1024, 1440]) {
        await page.setViewportSize({ width, height: 800 });
        const boxes = await groups.evaluateAll(elements => elements.map(el => ({ x: el.getBoundingClientRect().x, y: el.getBoundingClientRect().y })));
        expect(new Set(boxes.map(box => Math.round(box.x))).size).toBe(width < 360 ? 1 : width < 640 ? 2 : 4);
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
        const targets = await footer.locator('a,button').evaluateAll(elements => elements.map(el => el.getBoundingClientRect().height));
        expect(Math.min(...targets)).toBeGreaterThanOrEqual(44);
        await expect(footer.getByRole('link', { name: 'Chính sách bảo mật' })).toBeVisible();
    }
    await page.setViewportSize({ width: 390, height: 650 });
    await page.goto('/login');
    await expect(footer).toHaveAttribute('data-footer-variant', 'compact');
    await expect(footer.locator('.site-footer-grid')).toHaveCount(0);
    const title = page.locator('main h1');
    expect((await title.boundingBox()).y).toBeGreaterThanOrEqual((await page.locator('.site-header').boundingBox()).height);
    await expect(page.locator('.site-header')).toHaveCSS('position', 'relative');
    await footer.scrollIntoViewIfNeeded();
    await expect(footer.getByRole('link', { name: 'Chính sách bảo mật' })).toBeVisible();
    await page.goto('/forgot-password');
    await expect(footer).toHaveAttribute('data-footer-variant', 'compact');
    expect(await footer.evaluate(el => el.getBoundingClientRect().bottom)).toBeGreaterThanOrEqual(649);
    await page.setViewportSize(original);
});

test('social login opens Telegram authorization with one stable button', async ({ page }, testInfo) => {
    let widgetRequests = 0;
    let failWidget = false;
    await page.route('https://telegram.org/js/telegram-widget.js*', async route => {
        widgetRequests++;
        if (failWidget) return route.abort();
        await route.fulfill({ contentType: 'application/javascript', body: `
            window.Telegram = { Login: { auth(options, callback) {
                window.telegramCalls = (window.telegramCalls || 0) + 1;
                window.telegramOptions = options;
                window.telegramCallback = callback;
            } } };
        ` });
    });
    await page.route('https://t.me/**', route => route.fulfill({ contentType: 'text/plain', body: 'Telegram app link' }));
    const mobile = testInfo.project.name !== 'desktop';
    for (const path of ['/login', '/register']) {
        failWidget = path === '/register';
        const before = widgetRequests;
        await page.goto(path);
        const main = page.locator('main');
        const google = main.locator('.auth-google');
        const telegram = main.locator('.auth-telegram-trigger');
        await expect(google).toBeVisible();
        await expect(telegram).toBeVisible();
        await expect(telegram).toHaveAttribute('href', 'https://t.me/BrowserFixtureBot?start=web');
        await expect(main.locator('[data-telegram-status]')).toBeHidden();
        await expect(main.locator('[data-telegram-panel], [data-telegram-widget], iframe')).toHaveCount(0);
        const first = await google.boundingBox();
        const second = await telegram.boundingBox();
        expect(Math.abs(first.width - second.width)).toBeLessThan(1);
        expect(Math.abs(first.height - second.height)).toBeLessThan(1);
        if (mobile) {
            expect(widgetRequests).toBe(before);
        } else {
            await expect.poll(() => widgetRequests).toBe(before + 1);
            if (failWidget) await expect(page.locator('[data-telegram-login-sdk]')).toHaveCount(0);
            else await page.waitForFunction(() => !!window.Telegram?.Login?.auth);
        }
        await telegram.click();
        if (mobile || failWidget) {
            await expect(page).toHaveURL('https://t.me/BrowserFixtureBot?start=web');
            continue;
        }
        expect(await page.evaluate(() => window.telegramCalls)).toBe(1);
        expect(await page.evaluate(() => window.telegramOptions)).toEqual({ bot_id: '123456', lang: 'vi' });
        await expect(telegram).toBeVisible();
        await expect(main.locator('iframe')).toHaveCount(0);
        await page.evaluate(() => window.telegramCallback(false));
        await expect(main.locator('[data-telegram-status]')).toBeVisible();
        await telegram.click();
        expect(await page.evaluate(() => window.telegramCalls)).toBe(2);
        await page.route('**/auth/telegram/callback?*', route => route.fulfill({ contentType: 'text/plain', body: 'Verified by server' }));
        await page.evaluate(() => window.telegramCallback({ id: 99, first_name: 'Example', auth_date: 123, hash: 'fixture', unexpected: 'ignored' }));
        await expect(page).toHaveURL(/\/auth\/telegram\/callback\?/);
        const callback = new URL(page.url());
        expect(callback.searchParams.get('id')).toBe('99');
        expect(callback.searchParams.get('hash')).toBe('fixture');
        expect(callback.searchParams.has('unexpected')).toBe(false);
    }
});

test('stone auth validates touched fields, strength, password matching and server errors', async ({ page }, testInfo) => {
    await page.goto('/register');
    const main=page.locator('#main-content');
    const email=main.getByLabel('Email',{exact:true});
    const name=main.getByLabel('Tên hiển thị',{exact:true});
    const password=main.getByLabel('Mật khẩu',{exact:true});
    const confirmation=main.getByLabel('Xác nhận mật khẩu',{exact:true});
    const submit=main.locator('[data-auth-form] button[type="submit"]');
    await expect(email).toHaveAttribute('aria-invalid','false');
    await expect(page.locator('.desktop-nav')).toBeHidden();
    await expect(page.locator('[data-site-menu-open]')).toBeHidden();
    const viewport=page.viewportSize();
    for(const width of [320,375,390,430,640,768,834,1024,1194,1280,1440,1920]){
        await page.setViewportSize({width,height:800});
        expect(await page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
        expect((await main.locator('.stone-auth').boundingBox()).width).toBeLessThanOrEqual(400);
    }
    await page.setViewportSize(viewport);
    await email.fill('invalid');
    await expect(email).toHaveAttribute('aria-invalid','false');
    await name.click();
    await expect(email).toHaveAttribute('aria-invalid','true');
    await expect(main.getByText('Địa chỉ email không đúng định dạng.',{exact:true})).toBeVisible();
    await email.fill('browser-'+testInfo.project.name+'@example.test');
    await expect(email).toHaveAttribute('aria-invalid','false');
    await submit.click();
    await expect(name).toBeFocused();
    await expect(name).toHaveAttribute('aria-invalid','true');
    await name.fill('Auth browser');
    await password.fill('123456789012345');
    await confirmation.click();
    await expect(password).toHaveAttribute('aria-invalid','true');
    await expect(main.locator('[data-auth-strength]')).toBeVisible();
    await password.fill('A long passphrase for browsers 42');
    await expect(password).toHaveAttribute('aria-invalid','false');
    await confirmation.fill('not matching');
    await expect(confirmation).toHaveAttribute('aria-invalid','true');
    await expect(main.getByText('Mật khẩu xác nhận không khớp.',{exact:true})).toBeVisible();
    await confirmation.fill('A long passphrase for browsers 42');
    await expect(confirmation).toHaveAttribute('aria-invalid','false');
    await expect(main.getByText('Mật khẩu xác nhận trùng khớp.',{exact:true})).toBeVisible();
    await password.fill('Another long passphrase 42');
    await expect(confirmation).toHaveAttribute('aria-invalid','true');
    await confirmation.fill('Another long passphrase 42');
    await main.getByRole('button',{name:'Hiện mật khẩu',exact:true}).click();
    await expect(password).toHaveAttribute('type','text');
    await main.getByRole('button',{name:'Ẩn mật khẩu',exact:true}).click();
    await expect(password).toHaveAttribute('type','password');
    await main.locator('input[name="accept_terms"]').check();
    let release;
    const gate=new Promise(resolve=>{release=resolve;});
    await page.route('**/register',async route=>{
        if(route.request().method()==='POST')await gate;
        await route.continue().catch(()=>{});
    });
    const sending=submit.click({noWaitAfter:true});
    try {
        await expect(submit).toBeDisabled();
        await expect(submit).toHaveText('Đang tạo tài khoản…');
    } finally { release(); }
    await sending;
    await expect(page.locator('#register_email')).toHaveAttribute('aria-invalid','true');
    await expect(main.getByText(/Email này đã được đăng ký/)).toBeVisible();
    await expect(password).toHaveValue('');
    await expect(confirmation).toHaveValue('');
    await page.unroute('**/register');
    await main.getByRole('link',{name:'Đăng nhập',exact:true}).click();
    await expect(page).toHaveURL(/\/login$/);
    await expect(main.getByLabel('Email',{exact:true})).toHaveValue('browser-'+testInfo.project.name+'@example.test');
    await expect(main.getByLabel('Mật khẩu',{exact:true})).toHaveValue('');
    await main.getByLabel('Mật khẩu',{exact:true}).fill('browser-fixture-123');
    await main.getByRole('button',{name:'Đăng nhập',exact:true}).click();
    await expect(page).toHaveURL(/\/$/);
    await expect(page.locator('[data-profile-root]')).toHaveCount(0);
    await expect(page.locator('.header-balance span')).toHaveText('90.000đ');
});

test('auth network failures retain editable form and never auto retry', async ({page},testInfo)=>{
    await page.goto('/login');
    const main=page.locator('#main-content');
    await main.getByLabel('Email',{exact:true}).fill('browser-'+testInfo.project.name+'@example.test');
    await main.getByLabel('Mật khẩu',{exact:true}).fill('browser-fixture-123');
    let requests=0;
    const fail=async route=>{if(route.request().method()==='POST'){requests++;await route.abort('failed');}else await route.continue();};
    await page.route('**/login',fail);
    await main.getByRole('button',{name:'Đăng nhập',exact:true}).click();
    await expect(main.getByRole('alert').filter({hasText:'Kết nối bị gián đoạn'})).toBeVisible();
    await expect(main.getByRole('button',{name:'Đăng nhập',exact:true})).toBeEnabled();
    expect(requests).toBe(1);
    await expect(main.getByLabel('Email',{exact:true})).toHaveValue('browser-'+testInfo.project.name+'@example.test');
    await page.unroute('**/login',fail);
    await main.getByRole('button',{name:'Đăng nhập',exact:true}).click();
    await expect(page).toHaveURL(/\/$/);
});

test('synchronizes SEO metadata on soft navigation and removes private canonicals', async ({ page }) => {
    await page.goto('/');
    await expect(page.locator('head link[rel="canonical"]')).toHaveAttribute('href', 'https://hoantienshopee.online/');
    await chooseNavigation(page, 'Voucher');
    await expect(page.locator('head link[rel="canonical"]')).toHaveAttribute('href', 'https://hoantienshopee.online/ma-giam-gia');
    await expect(page.locator('head meta[property="og:url"]')).toHaveAttribute('content', 'https://hoantienshopee.online/ma-giam-gia');
    await expect(page.locator('head meta[name="description"]')).toHaveAttribute('content', /Tổng hợp mã giảm giá/);
    await page.goBack();
    await expect(page.locator('head link[rel="canonical"]')).toHaveAttribute('href', 'https://hoantienshopee.online/');
    await page.goto('/login');
    await expect(page.locator('head link[rel="canonical"]')).toHaveCount(0);
    await expect(page.locator('head meta[name="robots"]')).toHaveAttribute('content', 'noindex, follow');
});

test('fullscreen navigation preserves scroll, traps focus and closes at the desktop breakpoint', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 480 });
    await page.goto('/');
    const menu = page.locator('#site-menu');
    const toggle = page.locator('[data-site-menu-open]');
    const close = page.locator('[data-site-menu-open]');
    const header = page.locator('.site-header');
    const brand = header.locator('.site-brand');
    await page.evaluate(() => window.scrollTo(0, 120));
    const scroll = await page.evaluate(() => window.scrollY);
    const headerBefore = await header.boundingBox();
    const brandBefore = await brand.boundingBox();
    const historyLength = await page.evaluate(() => window.history.length);
    const triggerBounds = await toggle.boundingBox();
    expect(triggerBounds.y).toBeGreaterThanOrEqual(0);
    expect(triggerBounds.y + triggerBounds.height).toBeLessThan(480);
    await page.mouse.click(triggerBounds.x + triggerBounds.width / 2, triggerBounds.y + triggerBounds.height / 2);
    await expect(menu).toBeVisible();
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
    await expect(close).toBeFocused();
    await expect(menu.getByRole('link', { name: 'Đổi link' })).toHaveAttribute('aria-current', 'page');
    await expect(menu.getByRole('link', { name: 'Đăng ký' })).toBeVisible();
    const bounds = await menu.boundingBox();
    expect(bounds.width).toBeCloseTo(await page.evaluate(() => innerWidth), 0);
    const headerAfter = await header.boundingBox();
    expect(headerAfter).toEqual(headerBefore);
    expect(await brand.boundingBox()).toEqual(brandBefore);
    expect(bounds.y).toBeCloseTo(headerAfter.y + headerAfter.height, 0);
    expect(bounds.y + bounds.height).toBeCloseTo(await page.evaluate(() => window.innerHeight), 0);
    await expect(page.locator('#main-content')).toHaveAttribute('inert', '');
    expect(await page.evaluate(() => window.getComputedStyle(document.documentElement).overflow)).toBe('hidden');
    await brand.focus();
    await page.keyboard.press('Shift+Tab');
    await expect(menu.locator('a[href], button').last()).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(brand).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(menu).toBeHidden();
    await expect(toggle).toBeFocused();
    await expect(page.locator('#main-content')).not.toHaveAttribute('inert', '');
    expect(await page.evaluate(() => window.scrollY)).toBe(scroll);
    expect(await page.evaluate(() => window.history.length)).toBe(historyLength);

    await toggle.click();
    await menu.getByRole('link', { name: 'Đổi link' }).click();
    await expect(menu).toBeHidden();
    await expect(page).toHaveURL(/\/$/);
    await toggle.click();
    await page.setViewportSize({ width: 1280, height: 800 });
    await expect(menu).toBeHidden();
    await expect(toggle).toBeHidden();
    await expect(page.locator('.desktop-nav')).toBeVisible();
    // CSS can hide the menu before the breakpoint listener finishes restoring state.
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    await expect(menu).not.toHaveAttribute('data-open', '');
    await expect(page.locator('#main-content')).not.toHaveAttribute('inert', '');
    await page.setViewportSize({ width: 1194, height: 834 });
    await expect(toggle).toBeVisible();
    await expect(page.locator('.desktop-nav')).toBeHidden();
    await toggle.click();
    await expect(menu).toBeVisible();
    await close.click();
    await expect(menu).toBeHidden();
});

test('authenticated header keeps balance beside avatar and opens a responsive account dialog', async ({ page }, testInfo) => {
    await signIn(page, testInfo.project.name);
    const header = page.locator('.site-header-inner');
    const menu = page.locator('#site-menu');
    const toggle = header.locator('[data-site-menu-open]');
    const balance = header.locator('.header-balance');
    const account = header.locator('[data-account-open]');
    const dialog = page.locator('#header-account-dialog');
    for (const width of [320, 375, 390, 430, 768, 834, 1024, 1194, 1440]) {
        await page.setViewportSize({ width, height: 800 });
        await expect(balance).toBeVisible();
        await expect(balance).toContainText('90.000đ');
        await expect(account).toBeVisible();
        await expect(account.locator('.user-avatar-initial')).not.toBeEmpty();
        const before = await header.boundingBox();
        const balanceBounds = await balance.boundingBox();
        const accountBounds = await account.boundingBox();
        expect(balanceBounds.x + balanceBounds.width).toBeLessThanOrEqual(accountBounds.x);
        await account.click();
        await expect(dialog).toBeVisible();
        await expect(account).toHaveAttribute('aria-expanded', 'true');
        await expect(dialog.locator('[data-account-balance]')).toHaveText('90.000đ');
        await expect(dialog.getByRole('link', { name: /Tiền hoàn đang chờ/ })).toHaveAttribute('href', /\/wallet\?bucket=pending$/);
        await expect(dialog.getByRole('link', { name: 'Tài khoản liên kết' })).toBeVisible();
        await expect(dialog.getByRole('button', { name: 'Đăng xuất' })).toBeVisible();
        await expect(dialog.getByRole('link', { name: 'Trang quản trị' })).toHaveCount(0);
        const bounds = await dialog.boundingBox();
        if (width < 1280) expect(bounds.y + bounds.height).toBeCloseTo(800, 0);
        else expect(bounds.y).toBeGreaterThanOrEqual(accountBounds.y + accountBounds.height);
        expect(await header.boundingBox()).toEqual(before);
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
        await page.keyboard.press('Escape');
        await expect(dialog).toBeHidden();
        await expect(account).toHaveAttribute('aria-expanded', 'false');
        await expect(account).toBeFocused();
        if (width < 1280) {
            await toggle.click();
            await expect(menu).toBeVisible();
            await expect(menu.getByRole('link', { name: 'Tài khoản', exact: true })).toHaveCount(0);
            await account.click();
            await expect(menu).toBeHidden();
            await expect(dialog).toBeVisible();
            await dialog.getByRole('button', { name: 'Đóng tài khoản' }).click();
            await expect(dialog).toBeHidden();
        }
    }
    await account.click();
    await page.mouse.click(2, 2);
    await expect(dialog).toBeHidden();
    await account.click();
    await dialog.getByRole('link', { name: 'Tài khoản liên kết' }).click();
    await expect(page).toHaveURL(/\/profile\?section=connections$/);
    await expect(page.locator('#settings-section-heading')).toHaveText('Tài khoản liên kết');
    await expect(dialog).toBeHidden();
    await account.click();
    await expect(dialog).toBeVisible();
    await dialog.getByRole('button', { name: 'Đăng xuất' }).click();
    const logoutDialog = page.getByRole('dialog', { name: 'Đăng xuất khỏi tài khoản?' });
    await expect(logoutDialog).toBeVisible();
    await logoutDialog.getByRole('button', { name: 'Ở lại' }).click();
    await expect(logoutDialog).toBeHidden();
    await expect(account).toHaveCount(1);
    await account.click();
    await dialog.getByRole('button', { name: 'Đăng xuất' }).click();
    await logoutDialog.getByRole('button', { name: 'Đăng xuất' }).click();
    await expect(account).toHaveCount(0);
});

test('internal analytics sends the page token header with page views', async ({ page }) => {
    await page.setExtraHTTPHeaders({ 'User-Agent': 'Mozilla/5.0 Analytics browser fixture' });
    const events = [];
    await page.route('**/analytics/internal', async route => {
        events.push({ headers: route.request().headers(), body: route.request().postDataJSON() });
        await route.fulfill({ status: 204 });
    });
    await page.route(url => new URL(url).pathname === '/', async route => {
        const response = await route.fetch();
        const html = (await response.text())
            .replace(/<meta[^>]*name="internal-analytics-token"[^>]*>\s*/g, '')
            .replace('</head>', '<meta name="internal-analytics-token" content="fixture-hmac-token"></head>');
        await route.fulfill({ response, body: html });
    });
    await page.goto('/');
    await expect.poll(() => events.length).toBeGreaterThan(0);
    expect(events[0].body).toEqual({ metric: 'page_view', dimension: 'converter' });
    expect(events[0].headers['x-internal-analytics-token']).toBe('fixture-hmac-token');
});

test('switches pages and shows destination skeleton immediately while the server is pending', async ({ page }, testInfo) => {
    await signIn(page, testInfo.project.name);
    const nav = () => navigation(page);
    const main = page.locator('#main-content');
    await expect(page.locator('[data-account-open] .ui-icon')).toHaveCount(0);
    let release;
    const pending = new Promise((resolve) => { release = resolve; });
    await page.route('**/san-deal', async (route) => {
        await pending;
        await route.continue().catch(() => {});
    });

    const started = page.waitForRequest('**/san-deal');
    await chooseNavigation(page, 'Săn deal');
    await expect(page.locator('#site-menu')).toBeHidden();
    await started;
    await expect(page).toHaveURL(/\/san-deal$/);
    await expect(nav().getByRole('link', { name: 'Săn deal', exact: true, includeHidden: true })).toHaveAttribute('aria-current', 'page');
    await expect(main.locator('[data-page-skeleton="deals"]')).toBeVisible();
    await expect(main).toHaveAttribute('aria-busy', 'true');
    await expect(main.getByRole('heading', { level: 1 })).toHaveText('Săn deal hoàn tiền');
    await expect(main.getByText('Khám phá sản phẩm ưu đãi và nhận hoàn tiền khi mua sắm.')).toBeVisible();
    await expect(main.locator('.sp-sort-bar:visible')).toContainText('Sắp xếp');
    await expect(main.locator('[data-shell-deals-kind="products"] .sp-card--skel')).toHaveCount(10);
    await expect(main.locator('#convertForm')).toHaveCount(0);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);

    // A second click must win even if the first request responds later.
    const persistentHeader = await page.locator('.site-header').elementHandle();
    await chooseNavigation(page, 'Ví tiền');
    await expect(page).toHaveURL(/\/wallet$/);
    await expect(main.getByRole('link', { name: 'Rút tiền', exact: true })).toBeVisible();
    expect(await persistentHeader.evaluate(el => el === document.querySelector('.site-header'))).toBe(true);
    release();
    await expect(main.locator('[data-page-skeleton]')).toHaveCount(0);
    await expect(nav().getByRole('link', { name: 'Ví tiền', exact: true, includeHidden: true })).toHaveAttribute('aria-current', 'page');

    await page.goBack();
    await expect(page).toHaveURL(/\/san-deal$/);
    await expect(main.locator('[data-deals-root]')).toBeVisible();
    await page.goBack();
    await expect(main.locator('#convertForm')).toBeVisible();
    // Converter listeners must be reinitialized after soft navigation.
    await page.route('**/convert', (route) => route.fulfill({ json: mockedResult }));
    await page.getByLabel('Link sản phẩm', { exact: true }).fill(inputUrl);
    await page.getByRole('button', { name: 'Tạo link hoàn tiền' }).click();
    await expect(main.locator('#resultProductName')).toHaveText(mockedResult.product_name);
});

test('shows known text and correctly positioned section skeletons on every customer page', async ({ page }, testInfo) => {
    await signIn(page, testInfo.project.name);
    const main = page.locator('#main-content');
    const cases = [
        ['/ma-giam-gia', 'Voucher', 'vouchers', 'Tra cứu mã giảm giá, freeship và hoàn xu kèm điều kiện áp dụng trước khi đặt hàng.', '.voucher-board', '.voucher-board'],
        ['/orders', 'Đơn hàng', 'orders', 'Dự kiến', '.sp-orders-board', '.sp-orders-board'],
        ['/wallet', 'Ví tiền', 'wallet', 'Số dư khả dụng', '.wallet-workspace', '.wallet-workspace'],
        ['/profile', 'Tài khoản', 'profile', 'Hồ sơ cá nhân', '.profile-workspace', '.profile-workspace'],
    ];

    for (const [path, label, type, knownText, shellSelector, actualSelector] of cases) {
        let release;
        const pending = new Promise((resolve) => { release = resolve; });
        const url = new URL(path, page.url()).href;
        const handler = async (route) => {
            await pending;
            await route.continue().catch(() => {});
        };
        await page.route(url, handler);
        const started = page.waitForRequest(url);
        await chooseNavigation(page, label);
        await started;
        const shell = main.locator('[data-page-skeleton="' + type + '"]');
        await expect(shell).toBeVisible();
        await expect(shell.getByText(knownText, { exact: true }).filter({visible:true}).first()).toBeVisible();
        await expect(shell.locator(shellSelector)).toBeVisible();
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
        const before = await shell.locator(shellSelector).boundingBox();
        release();
        await expect(shell).toHaveCount(0);
        await expect(main.locator(actualSelector)).toBeVisible();
        const after = await main.locator(actualSelector).boundingBox();
        expect(Math.abs(before.x - after.x)).toBeLessThan(3);
        expect(Math.abs(before.width - after.width)).toBeLessThan(3);
        expect(Math.abs(before.y - after.y), 'Vertical shell alignment for ' + path).toBeLessThan(12);
        await page.unroute(url, handler);
    }
});

test('voucher filters, load more, copy and Back preserve state', async ({ page, context }) => {
    const cspErrors = [];
    page.on('console', message => {
        if (message.type() === 'error' && message.text().includes('Content Security Policy')) cspErrors.push(message.text());
    });
    await page.route('https://example.test/voucher-artwork-*.png', route => route.fulfill({
        contentType: 'image/png',
        body: 'invalid artwork',
    }));
    await page.goto('/ma-giam-gia');
    const root = page.locator('[data-voucher-root]');
    const cards = root.locator('[data-voucher-id]');
    await expect(cards).toHaveCount(24);
    await expect(root.locator('.voucher-result-meta')).toContainText('30');
    const first = cards.first();
    await expect(first.locator('[data-image-placeholder]')).toBeVisible();
    await expect(first.locator('[data-image-fallback]')).toBeHidden();
    const terms = first.getByRole('button', { name: 'Điều kiện', exact: true });
    await terms.scrollIntoViewIfNeeded();
    const initialCard = await first.boundingBox();
    await terms.click();
    const dialog = page.getByRole('dialog', { name: 'Điều kiện voucher' });
    await expect(dialog).toBeVisible();
    await expect(dialog.getByText('Điều kiện thử nghiệm', { exact: true })).toBeVisible();
    await expect(dialog.getByText(/Đơn tối thiểu 200.000đ/)).toHaveCount(0);
    await expect(dialog.getByText('200.000đ', { exact: true })).toBeVisible();
    expect(await first.boundingBox()).toEqual(initialCard);
    await context.grantPermissions(['clipboard-read', 'clipboard-write']);
    await dialog.getByRole('button', { name: 'Sao chép mã BROWSER01' }).click();
    await expect(dialog.locator('[data-copy-label]')).toHaveText('Đã sao chép');
    expect(await page.evaluate(() => navigator.clipboard.readText())).toBe('BROWSER01');
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(terms).toBeFocused();
    await terms.click();
    await dialog.getByRole('button', { name: 'Đóng điều kiện voucher' }).click();
    await expect(terms).toBeFocused();
    await first.locator('[data-voucher-copy]').click();
    await expect(first.locator('[data-copy-label]')).toHaveText('Đã sao chép');
    expect(await page.evaluate(() => navigator.clipboard.readText())).toBe('BROWSER01');
    await page.route(/ma-giam-gia\?page=2$/, route => route.fulfill({ status: 503 }));
    await root.locator('[data-voucher-more]').click();
    await expect(root.locator('.voucher-error')).toContainText('Thử lại');
    await expect(cards).toHaveCount(24);
    await page.unroute(/ma-giam-gia\?page=2$/);
    await root.locator('[data-voucher-more]').click();
    await expect(cards).toHaveCount(30);
    const appended = cards.filter({ hasText: 'BROWSER25' });
    await appended.scrollIntoViewIfNeeded();
    await expect(appended.locator('[data-image-placeholder]')).toBeVisible();
    await expect(appended.locator('[data-image-fallback]')).toBeHidden();
    expect(cspErrors).toEqual([]);
    expect(await cards.evaluateAll(nodes => new Set(nodes.map(n => n.dataset.voucherId)).size)).toBe(30);
    const originalViewport = page.viewportSize();
    for (const width of [320,360,375,390,430,640,768,834,1024,1194,1280,1440,1920]) {
        await page.setViewportSize({ width, height: 800 });
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
        expect(await root.locator('.voucher-grid').evaluate(n => window.getComputedStyle(n).gridTemplateColumns.split(' ').length)).toBe(width < 768 ? 1 : 2);
    }
    await page.setViewportSize(originalViewport);
    await root.locator('[data-voucher-category="shipping"]').click();
    await expect(root.locator('[data-voucher-category="shipping"]')).toHaveAttribute('aria-current', 'page');
    await expect(cards).toHaveCount(1);
    await expect(page).toHaveURL(/category=shipping/);
    await page.goBack();
    await expect(cards).toHaveCount(30);
    await root.locator('#voucher-search').fill('BROWSER03');
    await root.getByRole('button', { name: 'Tìm mã', exact: true }).click();
    await expect(cards).toHaveCount(1);
    await expect(cards.first()).toContainText('BROWSER03');
    await page.goBack();
    await expect(cards).toHaveCount(30);
    await chooseNavigation(page, 'Đổi link');
    await expect(page.locator('#convertForm')).toBeVisible();
    await page.goBack();
    await expect(cards).toHaveCount(30);
    await cards.first().locator('[data-voucher-copy]').evaluate(btn => {
        btn.closest('[data-voucher-id]').dataset.voucherRefreshAt = String(Math.floor(Date.now() / 1000) - 1);
    });
    await cards.first().locator('[data-voucher-copy]').click();
    await expect(page.getByText('Thông tin voucher đã thay đổi. Hãy cập nhật danh sách trước khi sao chép.')).toBeVisible();
});

test('voucher requests ignore stale responses and keep the last valid list on failure', async ({ page }) => {
    await page.goto('/ma-giam-gia');
    const root = page.locator('[data-voucher-root]');
    const cards = root.locator('[data-voucher-id]');
    const shippingUrl = /ma-giam-gia\\?.*category=shipping/;
    const shopUrl = /ma-giam-gia\\?.*category=shop/;
    let release;
    const pending = new Promise(resolve => { release = resolve; });
    await page.route(shippingUrl, async route => { await pending; await route.continue().catch(() => {}); });
    await page.route(shopUrl, route => route.fulfill({ status: 503 }));
    const started = page.waitForRequest(shippingUrl);
    await root.locator('[data-voucher-category="shipping"]').click();
    await started;
    await expect(root.locator('[data-voucher-skeleton]')).toBeVisible();
    await root.locator('[data-voucher-category="shop"]').click();
    await expect(root.locator('.voucher-error')).toContainText('Thử lại');
    await expect(cards).toHaveCount(24);
    await expect(root.locator('[data-voucher-category="all"]')).toHaveAttribute('aria-current', 'page');
    release();
    await page.unroute(shippingUrl);
    await page.unroute(shopUrl);
    await root.locator('[data-voucher-category="shipping"]').click();
    await expect(cards).toHaveCount(1);
    await expect(cards.first()).toContainText('BROWSER30');
    await expect(page).toHaveURL(/category=shipping/);
});

test('guest home shell includes the complete readable guidance and preserves FAQ state', async ({ page }) => {
    await page.goto('/');
    const selectors = ['.sp-conv-hero', '.sp-conv-card', '.how-to', '.telegram-row', '.cashback-faq'];
    const snapshot = async (root) => {
        const result = [];
        for (const selector of selectors) {
            const node = root.locator(selector);
            await expect(node).toBeVisible();
            result.push({ text: await node.innerText(), box: await node.boundingBox() });
        }
        return result;
    };
    const originalViewport = page.viewportSize();
    for (const width of [320, 390, 768, 1024, 1440, 1920]) {
        await page.setViewportSize({ width, height: 800 });
        const sections = await snapshot(page.locator('main'));
        const formBox = sections[1].box;
        for (const section of sections) {
            expect(Math.abs(section.box.x - formBox.x)).toBeLessThan(3);
            expect(Math.abs(section.box.width - formBox.width)).toBeLessThan(3);
        }
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    }
    await page.setViewportSize(originalViewport);
    await expect(page.locator('main .sp-conv-hero-mark')).toHaveCount(0);
    const before = await snapshot(page.locator('main'));
    await chooseNavigation(page, 'Voucher');
    await expect(page.locator('[data-voucher-root]')).toBeVisible();
    const url = new URL('/', page.url()).href;
    let release;
    const gate = new Promise(resolve => { release = resolve; });
    const handler = async route => { await gate; await route.continue().catch(() => {}); };
    await page.route(url, handler);
    try {
        const started = page.waitForRequest(url);
        await chooseNavigation(page, 'Đổi link');
        await started;
        const shell = page.locator('[data-page-skeleton="converter"]');
        await expect(shell).toBeVisible();
        await expect(shell.locator('.how-to-steps > li')).toHaveCount(3);
        await expect(shell.locator('.faq-item')).toHaveCount(4);
        await expect(shell.locator('.telegram-row a')).toHaveAttribute('href', /^https:\/\/t\.me\//);
        await expect(shell.locator('.shimmer, .shimmer-soft')).toHaveCount(0);
        const during = await snapshot(shell);
        for (let i = 0; i < before.length; i++) {
            expect(during[i].text).toBe(before[i].text);
            expect(Math.abs(during[i].box.x - before[i].box.x)).toBeLessThan(3);
            expect(Math.abs(during[i].box.y - before[i].box.y)).toBeLessThan(3);
            expect(Math.abs(during[i].box.width - before[i].box.width)).toBeLessThan(3);
            expect(Math.abs(during[i].box.height - before[i].box.height)).toBeLessThan(3);
        }
        const faq = shell.locator('.faq-item').first();
        await faq.locator('summary').click();
        await expect(faq).toHaveAttribute('open', '');
        await faq.locator('summary').focus();
        const scrollBefore = await page.evaluate(() => window.scrollY);
        release();
        await expect(shell).toHaveCount(0);
        const actualFaq = page.locator('main .faq-item').first();
        await expect(actualFaq).toHaveAttribute('open', '');
        await expect(actualFaq.locator('summary')).toBeFocused();
        expect(Math.abs(await page.evaluate(() => window.scrollY) - scrollBefore)).toBeLessThan(3);
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    } finally { release(); await page.unroute(url, handler); }
});

test('converter page skeleton aligns with the utility form and recent links', async ({ page }, testInfo) => {
    await signIn(page, testInfo.project.name);
    await page.goto('/profile');
    const url = new URL('/', page.url()).href;
    let release;
    const pending = new Promise((resolve) => { release = resolve; });
    await page.route(url, async (route) => {
        await pending;
        await route.continue().catch(() => {});
    });
    const started = page.waitForRequest(url);
    await chooseNavigation(page, 'Đổi link');
    await started;
    const shell = page.locator('[data-page-skeleton]');
    await expect(shell.getByRole('heading', { level: 1 })).toHaveText('Tạo link Hoàn Tiền');
    const before = await shell.locator('.sp-conv-card').boundingBox();
    const recentBefore = await shell.locator('.member-links').boundingBox();
    release();
    await expect(shell).toHaveCount(0);
    const after = await page.locator('.sp-conv-card').boundingBox();
    const recentAfter = await page.locator('.member-links').boundingBox();
    expect(Math.abs(before.x - after.x)).toBeLessThan(3);
    expect(Math.abs(before.width - after.width)).toBeLessThan(3);
    expect(Math.abs(before.y - after.y)).toBeLessThan(3);
    expect(Math.abs(recentBefore.y - recentAfter.y)).toBeLessThan(3);
    for (const width of [320, 375, 390, 430, 768, 834, 1024, 1194, 1280, 1440, 1920]) {
        await page.setViewportSize({ width, height: 800 });
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
        const form = await page.locator('#convertForm').boundingBox();
        const workspace = await page.locator('.sp-conv-card').boundingBox();
        expect(Math.abs(form.width - workspace.width)).toBeLessThan(3);
    }
});

test('keeps the destination selected on navigation failure and supports retry', async ({ page }) => {
    await page.goto('/');
    const nav = navigation(page);
    const main = page.locator('#main-content');
    const fail = (route) => route.fulfill({ status: 503, body: 'Unavailable' });
    await page.route('**/ma-giam-gia', fail);
    await chooseNavigation(page, 'Voucher');
    await expect(page).toHaveURL(/\/ma-giam-gia$/);
    await expect(main.getByRole('alert')).toContainText('Chưa tải được trang');
    await expect(nav.getByRole('link', { name: 'Voucher', exact: true, includeHidden: true })).toHaveAttribute('aria-current', 'page');
    await page.unroute('**/ma-giam-gia', fail);
    await main.getByRole('button', { name: 'Thử lại' }).click();
    await expect(main.locator('.voucher-board')).toBeVisible();
    await expect(main.locator('[data-page-skeleton]')).toHaveCount(0);
    await page.goBack();
    await expect(main.locator('#convertForm')).toBeVisible();
});

test('converts a verified Shopee URL and prompts guests before leaving', async ({ page, isMobile }) => {
    await page.goto('/');
    if (isMobile) await page.setViewportSize({ width: 320, height: 720 });
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Tạo link Hoàn Tiền');
    await expect(page.getByRole('button', { name: 'Tạo link hoàn tiền' })).toHaveCSS('background-color', 'rgb(209, 61, 34)');
    await expect(page.locator('#errorBox')).toBeHidden();
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(await page.evaluate(() => innerWidth));

    await page.getByLabel('Link sản phẩm', { exact: true }).fill(inputUrl);
    const response = page.waitForResponse((request) => request.url().endsWith('/convert') && request.request().method() === 'POST');
    await page.getByRole('button', { name: 'Tạo link hoàn tiền' }).click();
    expect((await response).ok()).toBeTruthy();
    await expect(page.locator('#resultProductName')).toContainText(/Binh giu nhiet/i);
    await expect(page.locator('#resultMetadataNotice')).toHaveText('Chưa có giá và ảnh của sản phẩm.');
    const openShopee = page.getByRole('link', { name: 'Mở Shopee', exact: true });
    await expect(openShopee).toHaveAttribute('href', /\/go\/[a-z0-9]{10}$/);
    const shortHref = await openShopee.getAttribute('href');
    const shortRedirect = await page.request.get(shortHref, { maxRedirects: 0 });
    expect(shortRedirect.status()).toBe(302);
    expect(shortRedirect.headers().location).toMatch(/^https:\/\/s\.shopee\.vn\/an_redir\?/);
    await expect(page.getByRole('button', { name: 'Sao chép', exact: true })).toBeVisible();
    await openShopee.click();
    const cashback = page.getByRole('dialog', { name: 'Đăng nhập để nhận hoàn tiền' });
    await expect(cashback).toBeVisible();
    await expect(cashback.locator('#converterDialogEstimate')).toHaveText(await page.locator('#resultEstCashback').textContent());
    await expect(cashback.getByRole('link', { name: 'Đăng nhập ngay' })).toBeVisible();
    await cashback.getByRole('button', { name: 'Để sau' }).click();
    await expect(cashback).toBeHidden();
    await expect(openShopee).toBeFocused();
    await page.locator('#copyBtn').click();
    await expect(cashback.getByRole('button', { name: 'Sao chép không hoàn tiền' })).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(cashback).toBeHidden();
});

test('converter compares three offers at a time and converts the selected alternative', async ({ page }, testInfo) => {
    const selected = 'https://shopee.vn/product/789/403';
    const product = { ...mockedResult, country: 'vn', shop_id: '1806348695', estimated_cashback_vnd: 1000, metadata_source: 'lg_worker' };
    await page.route('**/convert', route => route.fulfill({ json: product }));
    await page.route('**/convert/compare', route => {
        const number = route.request().postDataJSON().page;
        const items = Array.from({ length: 3 }, (_, i) => ({
            name: 'Bình giữ nhiệt ' + ((number - 1) * 3 + i + 1),
            image: 'data:image/svg+xml,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="72" height="72"><path fill="#b7d7c8" d="M0 0h72v72H0z"/><rect x="25" y="12" width="22" height="48" rx="6" fill="#276052"/></svg>'),
            price_vnd: 120000, cashback_vnd: 12000, url: 'https://shopee.vn/product/789/' + (400 + (number - 1) * 3 + i),
        }));
        return route.fulfill({ json: { baseline_cashback_vnd: 1000, items, has_more: number === 1 } });
    });
    await page.goto('/');
    await page.locator('#shopeeInput').fill(inputUrl);
    await page.locator('#submitBtn').click();
    await page.getByRole('button', { name: 'Tìm sản phẩm hoàn cao hơn' }).click();
    const panel = page.locator('#offerComparison');
    await expect(panel.locator('article')).toHaveCount(3);
    await expect(panel.locator('article').first()).toContainText('Sau hoàn ~108.000đ');
    await expect(panel.locator('article img')).toHaveCount(3);
    const evidence = testInfo.outputPath('comparison-three-' + testInfo.project.name + '.png');
    await panel.screenshot({ path: evidence });
    await testInfo.attach('comparison-three', { path: evidence, contentType: 'image/png' });
    const more = panel.getByRole('button', { name: 'Xem thêm' });
    await more.focus();
    await page.keyboard.press('Enter');
    await expect(panel.locator('article')).toHaveCount(6);
    await expect(panel.getByRole('button', { name: 'Xem thêm' })).toHaveCount(0);
    await expect(panel.getByRole('button', { name: 'Tạo link cho Bình giữ nhiệt 4' })).toBeFocused();
    await expect(panel.locator('[data-offer-baseline]')).toContainText('1.000đ');
    const nextLink = page.waitForRequest(request => request.url().endsWith('/convert'));
    await panel.getByRole('button', { name: 'Tạo link cho Bình giữ nhiệt 4' }).click();
    expect((await nextLink).postDataJSON().input).toBe(selected);
    await expect(panel.locator('article')).toHaveCount(0);
});

test('comparison refuses an absent baseline or stale pagination and restarts at the verified amount', async ({ page }) => {
    const pages = [];
    const sample = name => ({ name, price_vnd: 90000, cashback_vnd: 15000, url: 'https://shopee.vn/product/23/45' });
    await page.route('**/convert', route => route.fulfill({ json: {
        ...mockedResult, country: 'vn', shop_id: '1806348695', estimated_cashback_vnd: 20000, metadata_source: 'data_api',
    } }));
    await page.route('**/convert/compare', route => {
        pages.push(route.request().postDataJSON().page);
        const body = [
            { items: [sample('Thiếu mốc')], has_more: true },
            { baseline_cashback_vnd: 5000, items: [sample('Lô cũ')], has_more: true },
            { baseline_cashback_vnd: 8000, items: [sample('Lô đã đổi mốc')], has_more: false },
            { baseline_cashback_vnd: 8000, items: [sample('Lô mới')], has_more: false },
        ][pages.length - 1];
        return route.fulfill({ json: body });
    });
    await page.goto('/');
    await page.locator('#shopeeInput').fill(inputUrl);
    await page.locator('#submitBtn').click();
    const panel = page.locator('#offerComparison');
    await panel.getByRole('button', { name: 'Tìm sản phẩm hoàn cao hơn' }).click();
    await expect(panel.locator('article')).toHaveCount(0);
    await panel.getByRole('button', { name: 'Thử lại' }).click();
    await expect(panel.locator('article')).toContainText('Lô cũ');
    await panel.getByRole('button', { name: 'Xem thêm' }).click();
    await expect(panel.locator('article')).toHaveCount(0);
    await expect(panel.getByRole('status')).toContainText('đã thay đổi');
    await panel.getByRole('button', { name: 'So sánh lại' }).click();
    await expect(panel.locator('article')).toContainText('Lô mới');
    await expect(panel.locator('[data-offer-baseline]')).toContainText('8.000đ');
    expect(pages).toEqual([1, 1, 2, 1]);
});

for (const first of ['preview', 'convert']) {
    test(`account preview preserves tracking and verified cashback when ${first} arrives first`, async ({ page }) => {
        const persisted = 'https://s.shopee.vn/an_redir?test=persisted';
        const base = { ...mockedResult, country: 'vn', shop_id: '1806348695', item_id: '45364504028', affiliate_id: '123456789' };
        let release;
        const gate = new Promise(resolve => { release = resolve; });
        await page.route('**/convert/preview', async route => {
            if (first === 'convert') await gate;
            await route.fulfill({ json: { ...base, metadata_source: 'portal_cookie', estimated_cashback_vnd: 15000,
                share_link: 'https://s.shopee.vn/preview-must-not-be-used', converted_link_id: 999 } });
        });
        await page.route('**/convert', async route => {
            if (first === 'preview') await gate;
            await route.fulfill({ json: { ...base, affiliate_link: persisted, share_link: persisted, converted_link_id: 17,
                metadata_source: 'data_api', estimated_cashback_vnd: 25000 } });
        });
        await page.route('**/convert/compare', route => route.fulfill({
            json: { baseline_cashback_vnd: 15000, items: [{ name: 'Bình kiểm thử', url: 'https://shopee.vn/product/12/34', price_vnd: 50000, cashback_vnd: 20000 }], has_more: false },
        }));
        await page.goto('/');
        await page.locator('#shopeeInput').fill(inputUrl);
        await page.locator('#submitBtn').click();
        if (first === 'convert') {
            await expect(page.locator('#outputUrl')).toHaveValue(persisted);
            await expect(page.locator('#resultEstCashback')).toHaveText('25.000đ');
            await page.locator('[data-offer-load]').click();
            await expect(page.locator('.offer-card')).toHaveCount(1);
            await expect(page.locator('[data-offer-baseline]')).toContainText('15.000đ');
        } else {
            await expect(page.locator('#resultEstCashback')).toHaveText('15.000đ');
            await expect(page.locator('#outputUrl')).toBeHidden();
        }
        release();
        await expect(page.locator('#outputUrl')).toHaveValue(persisted);
        await expect(page.locator('#resultEstCashback')).toHaveText('15.000đ');
        await expect(page.locator('#resultEstimateNote')).toContainText('Theo ưu đãi của tài khoản');
        await expect(page.locator('#openLink')).toHaveAttribute('data-analytics-link-id', '17');
        if (first === 'convert') await expect(page.locator('.offer-card')).toHaveCount(1);
    });
}

test('cashback lookup compares in dark mode and creates a fresh tracked link only on selection', async ({ page }, testInfo) => {
    await page.emulateMedia({ colorScheme: 'dark' });
    if (testInfo.project.name === 'mobile') await page.setViewportSize({ width: 320, height: 720 });
    await signIn(page, testInfo.project.name);
    const selected = 'https://shopee.vn/product/789/401';
    let attempts = 0;
    const conversions = [];
    page.on('request', request => {
        if (new URL(request.url()).pathname === '/convert' && request.method() === 'POST') {
            conversions.push(new URLSearchParams(request.postData()).get('input'));
        }
    });
    await page.route('**/convert/compare', route => {
        expect(route.request().postDataJSON()).toEqual({ shop_id: '1806348695', item_id: '45364504028', page: 1 });
        if (++attempts === 1) return route.fulfill({ status: 503, json: { ok: false } });
        return route.fulfill({ json: { baseline_cashback_vnd: 5000, items: [{ url: selected, name: 'Bình màu xanh', price_vnd: 90000, cashback_vnd: 10000 }],
            has_more: false, partial: true } });
    });
    await page.goto('/check-hoan-tien');
    await page.getByLabel('Link sản phẩm', { exact: true }).fill(inputUrl);
    await page.getByRole('button', { name: 'Check hoàn tiền', exact: true }).click();
    const panel = page.getByRole('region', { name: 'So sánh tiền hoàn' });
    await expect(panel).toBeVisible();
    await panel.getByRole('button', { name: 'Tìm sản phẩm hoàn cao hơn' }).click();
    await panel.getByRole('button', { name: 'Thử lại' }).click();
    await expect(panel.getByRole('status')).toContainText('chưa xác minh');
    await expect(panel.locator('[data-offer-baseline]')).toContainText('5.000đ');
    await expect(panel.locator('article')).toContainText('Sau hoàn ~80.000đ');
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBeTruthy();
    expect(conversions).toEqual([]);
    const evidence = testInfo.outputPath('comparison-dark-' + testInfo.project.name + '.png');
    await panel.screenshot({ path: evidence });
    await testInfo.attach('comparison-dark', { path: evidence, contentType: 'image/png' });
    await panel.getByRole('button', { name: 'Tạo link cho Bình màu xanh' }).click();
    await expect(page.locator('#resultBox')).toBeVisible();
    expect(conversions).toEqual([selected]);
    await expect(page.locator('#shopeeInput')).toHaveValue(selected);
    const short = new URL(await page.locator('#outputUrl').inputValue());
    expect(short.origin).toBe(new URL(page.url()).origin);
    expect(short.pathname).toMatch(/^\/go\/[a-z0-9]{10}$/);
    const redirect = await page.request.get(short.href, { maxRedirects: 0 });
    expect(redirect.status()).toBe(302);
    const tracked = new URL(redirect.headers().location);
    expect(tracked.searchParams.get('affiliate_id')).toBe('17335480149');
    expect(tracked.searchParams.get('origin_link')).toMatch(/(?:[./-])789[./-]401$/);
    const sub = tracked.searchParams.get('sub_id');
    expect(sub?.split('-')[0]).toBeTruthy();
    expect(sub.split('-')[0]).not.toBe('guest');
    expect(sub.split('-')[3]).toBeTruthy();
});

test('lookup shows uncertainty for empty partial results and never compares on price-only pages', async ({ page }) => {
    let lookups = 0;
    await page.clock.install();
    await page.route('**/convert/compare', route => {
        expect(route.request().postDataJSON().page).toBe(1);
        lookups++;
        return route.fulfill({ json: { baseline_cashback_vnd: 0, items: [], has_more: false, partial: true } });
    });
    await page.goto('/check-hoan-tien');
    await page.locator('#lookup-input').fill(inputUrl);
    await page.getByRole('button', { name: 'Check hoàn tiền', exact: true }).click();
    const panel = page.locator('#offerComparison');
    await panel.getByRole('button', { name: 'Tìm sản phẩm hoàn cao hơn' }).click();
    await expect(panel.locator('article')).toHaveCount(0);
    await expect(panel.getByRole('status')).toContainText('chưa xác minh');
    await expect(panel.locator('[data-offer-load]')).toBeHidden();
    await expect(panel.locator('[data-offer-baseline]')).toContainText('0đ');
    await expect(panel.locator('[data-offer-retry]')).toBeHidden();
    await page.clock.fastForward(46000);
    expect(lookups).toBe(1); // no background polling
    await panel.getByRole('button', { name: 'Kiểm tra lại ưu đãi' }).click();
    await expect(panel.getByRole('status')).toContainText('chưa xác minh');
    expect(lookups).toBe(2);
    await page.clock.fastForward(46000);
    await expect(panel.locator('[data-offer-retry]')).toBeHidden();
    await page.getByRole('button', { name: 'Xóa liên kết' }).click();
    await expect(panel).toBeHidden();

    await page.goto('/check-gia');
    await page.locator('#lookup-input').fill(inputUrl);
    await page.getByRole('button', { name: 'Check giá', exact: true }).click();
    await expect(page.locator('#lookup-result')).toBeVisible();
    await expect(page.locator('#offerComparison')).toHaveCount(0);
});

test('guest cashback dialog restores the original URL and creates a fresh member link after login', async ({ page }, testInfo) => {
    await page.goto('/');
    const input = page.locator('#shopeeInput');
    await input.fill(inputUrl);
    await page.locator('#submitBtn').click();
    await expect(page.locator('#resultBox')).toBeVisible();
    const guestUrl = await page.locator('#outputUrl').inputValue();
    await page.locator('#openLink').click();
    await page.getByRole('link', { name: 'Đăng nhập ngay' }).click();
    await expect(page).toHaveURL(/\/login$/);
    await page.locator('[name=email]').fill('browser-' + testInfo.project.name + '@example.test');
    await page.locator('[name=password]').fill('browser-fixture-123');
    const converted = page.waitForResponse(response => response.url().endsWith('/convert') && response.request().method() === 'POST');
    await page.getByRole('main').getByRole('button', { name: 'Đăng nhập', exact: true }).click();
    await expect(page).toHaveURL(/\/$/);
    expect((await converted).ok()).toBeTruthy();
    await expect(page.locator('#resultBox')).toBeVisible();
    await expect(page.locator('#shopeeInput')).toHaveValue(inputUrl);
    await expect(page.locator('#outputUrl')).not.toHaveValue(guestUrl);
    await expect(page.locator('#converterCashbackDialog')).toHaveCount(0);
    await page.locator('#clearBtn').click();
    await expect(page.locator('#shopeeInput')).toHaveValue('');
    await expect(page.locator('#resultBox')).toBeHidden();
});

test('signed-in customers see a focused home with recent links and no guest onboarding sections', async ({ page }, testInfo) => {
    await signIn(page, testInfo.project.name);
    await page.goto('/');

    await expect(page.locator('#convertForm')).toBeVisible();
    await expect(page.locator('.member-links')).toBeVisible();
    await expect(page.locator('.how-to')).toHaveCount(0);
    await expect(page.locator('.telegram-row')).toHaveCount(0);
    await expect(page.locator('.cashback-faq')).toHaveCount(0);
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
    await page.getByRole('button', { name: 'Xem kết quả' }).click();
    await expect.poll(() => page.evaluate(() => {
        const heading = document.getElementById('result-heading').getBoundingClientRect();
        const header = document.querySelector('.site-header').getBoundingClientRect();
        const bottom = window.innerHeight;
        return heading.top >= header.bottom && heading.bottom <= bottom;
    })).toBe(true);
});

test('validates shared links, requires a choice for multiple products and reuses a completed conversion', async ({ page }) => {
    await page.setViewportSize({ width: page.viewportSize().width, height: 640 });
    await page.goto('/');
    let conversions = 0;
    await page.route('**/convert', (route) => {
        conversions++;
        return route.fulfill({ json: { ...mockedResult, estimated_cashback_vnd: 0 } });
    });
    const input = page.getByLabel('Link sản phẩm', { exact: true });
    const submit = page.locator('#submitBtn');
    await expect(page.locator('#clearBtn')).toBeHidden();
    await input.fill('https://example.com/product');
    await submit.click();
    await expect(input).toHaveAttribute('aria-invalid', 'true');
    expect(conversions).toBe(0);
    await input.fill('Xem sản phẩm ' + inputUrl + ' và https://shopee.vn/product/100/200');
    await input.dispatchEvent('paste');
    const picker = page.locator('#converterLinkPicker');
    await expect(picker).toBeVisible();
    expect(conversions).toBe(0);
    await picker.getByRole('button', { name: inputUrl, exact: true }).click();
    await expect(input).toHaveValue(inputUrl);
    await expect(page.locator('#resultEstCashback')).toHaveText('0đ');
    await expect(page.locator('#outputUrl')).toBeVisible();
    await expect(page.locator('#outputUrl')).toHaveValue(mockedResult.affiliate_link);
    await expect(submit).toHaveText('Xem kết quả');
    await submit.click();
    await expect(page.locator('#openLink')).toBeInViewport({ ratio: 1 });
    await expect(page.locator('#copyBtn')).toBeInViewport({ ratio: 1 });
    expect(conversions).toBe(1);
    await input.fill('https://shopee.vn/product/100/200');
    await expect(submit).toHaveText('Tạo link hoàn tiền');
    await expect(page.locator('#resultBox')).toBeHidden();
});

test('clearing a pending conversion prevents a late response from restoring the result', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'no-preference' });
    await page.goto('/');
    let release;
    const pending = new Promise((resolve) => { release = resolve; });
    await page.route('**/convert/preview', (route) => route.fulfill({ status: 503, body: '' }));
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

test('converter paints product and cashback before the short link resolves', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.goto('/');
    let release;
    const pending = new Promise((resolve) => { release = resolve; });
    const product = {
        ...mockedResult,
        affiliate_link: null,
        short_link: null,
        share_link: null,
        converted_link_id: null,
        is_short_affiliate_link: false,
        product_name: 'Sản phẩm xem trước',
        product_price_vnd: 129000,
        estimated_cashback_vnd: 14000,
    };
    await page.route('**/convert/preview', (route) => route.fulfill({ json: product }));
    await page.route('**/convert', async (route) => {
        await pending;
        await route.fulfill({ json: { ...product, affiliate_link: mockedResult.affiliate_link, converted_link_id: 9 } });
    });

    await page.getByLabel('Link sản phẩm', { exact: true }).fill(inputUrl);
    await page.getByRole('button', { name: 'Tạo link hoàn tiền' }).click();

    await expect(page.locator('#resultProductName')).toHaveText('Sản phẩm xem trước');
    await expect(page.locator('#resultEstCashback')).toHaveText('14.000đ');
    await expect(page.locator('#resultLinkPending')).toBeVisible();
    await expect(page.locator('#resultLinkPending')).toHaveText('Đang tạo link rút gọn...');
    await expect(page.locator('#resultBox .result-actions')).toBeHidden();
    await expect(page.locator('#outputUrl')).toBeHidden();

    release();
    await expect(page.locator('#outputUrl')).toHaveValue(mockedResult.affiliate_link);
    await expect(page.locator('#resultLinkPending')).toBeHidden();
    await expect(page.locator('#resultBox .result-actions')).toBeVisible();
    await expect(page.locator('#convertForm')).toHaveAttribute('aria-busy', 'false');
});

test('preserves the order filter on failure, supports retry and restores it on Back', async ({ page }, testInfo) => {
    await signIn(page, testInfo.project.name);
    await page.goto('/orders');
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(await page.evaluate(() => innerWidth));
    const panel = page.locator('[data-ajax-container=orders]');
    const tab = (status) => panel.locator('a[data-ajax-link][href*="status=' + status + '"]');
    await tab('pending').click();
    await expect(page).toHaveURL(/status=pending/);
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
    await expect(panel.locator('[data-order-results]')).toContainText('Bình giữ nhiệt inox 600 ml');
});

test('order history groups items, supports detail, filters, export and responsive layout', async ({ page }, testInfo) => {
    await signIn(page, testInfo.project.name);
    await page.goto('/orders');
    const root = page.locator('[data-order-root]');
    const rows = root.locator('[data-order-id]');
    await expect(rows).toHaveCount(1);
    await expect(rows.first()).toContainText('Nhiều trạng thái');
    const trigger = rows.first().locator('[data-order-detail]');
    await trigger.click();
    const panel = root.getByRole('dialog', { name: 'Chi tiết đơn hàng' });
    await expect(panel).toBeVisible();
    await expect(panel.locator('.order-detail-item')).toHaveCount(2);
    await expect(panel).toContainText('Cáp sạc thử nghiệm');
    await expect(panel).toContainText('Chờ xác nhận hoa hồng');
    await page.keyboard.press('Escape');
    await expect(panel).toBeHidden();
    await expect(trigger).toBeFocused();

    const supportButton = root.getByRole('button', { name: 'Báo thiếu đơn' });
    await supportButton.click();
    const support = root.getByRole('dialog', { name: 'Báo thiếu đơn' });
    await expect(support).toBeVisible();
    await expect(support).toContainText('Không cung cấp mật khẩu');
    await page.keyboard.press('Escape');
    await expect(support).toBeHidden();

    const viewport = page.viewportSize();
    for (const width of [320,360,375,390,430,640,768,834,1024,1194,1280,1440,1920]) {
        await page.setViewportSize({ width, height: 800 });
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
        const visible = await root.locator('[data-order-results] .order-table-head').isVisible();
        expect(visible).toBe(width >= 1024);
    }
    await page.setViewportSize(viewport);
    const search = root.getByRole('searchbox', { name: 'Tìm mã đơn hoặc tên sản phẩm' });
    await search.fill('cap sac');
    await root.getByRole('button', { name: 'Tìm', exact: true }).click();
    await expect(page).toHaveURL(/q=cap\+sac/);
    await expect(rows).toHaveCount(1);
    await expect(rows.first()).toContainText('Nhiều trạng thái');
    await search.fill('not-found');
    await root.getByRole('button', { name: 'Tìm', exact: true }).click();
    await expect(root.getByText('Không có đơn hàng phù hợp')).toBeVisible();
    await page.goBack();
    await expect(rows).toHaveCount(1);
    await root.getByRole('combobox', { name: 'Khoảng thời gian' }).selectOption('custom');
    await expect(root.locator('input[name="from"]')).toBeVisible();
    await expect(root.locator('input[name="to"]')).toBeEnabled();
    await root.getByRole('combobox', { name: 'Khoảng thời gian' }).selectOption('all');
    await expect(root.locator('input[name="from"]')).toBeHidden();
    const download = page.waitForEvent('download');
    await root.getByRole('link', { name: 'Xuất CSV' }).click();
    expect((await download).suggestedFilename()).toBe('don-hang-hoan-tien.csv');
});

test('order cards show product thumbnail with safe fallback, two-line title and touch-friendly responsive details', async ({ page }, testInfo) => {
    const pixel = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', 'base64');
    await page.route('**/file/browserimage123', route => route.fulfill({ status: 200, contentType: 'image/png', body: pixel }));
    await signIn(page, testInfo.project.name);
    await page.goto('/orders');
    const root = page.locator('[data-order-root]');
    const card = root.locator('[data-order-id="ORD-001"]');
    await expect(card).toHaveCount(1);
    await expect(card.locator('.order-row-thumb img')).toBeVisible();
    await expect(card.locator('.order-row-thumb img')).toHaveAttribute('loading', 'lazy');
    await expect(card.locator('.order-row-thumb img')).toHaveAttribute('alt', 'Bình giữ nhiệt inox 600 ml');
    await expect(card.locator('.order-thumb-placeholder')).toBeHidden();
    await expect(card).toContainText('+1 sản phẩm');
    await expect(card).toContainText('Số lượng: 2');
    await expect(card).toContainText('23.000đ');
    await expect(card).toContainText('Đã cộng: 0đ');
    await expect(card).toContainText('Còn chờ: 23.000đ');
    const clamp = await card.locator('.order-item-name').evaluate(el => window.getComputedStyle(el).webkitLineClamp);
    expect(clamp).toBe('2');

    await page.setViewportSize({ width: 1440, height: 900 });
    const deskAlign = await card.locator('.order-row-cashback').evaluate(el => window.getComputedStyle(el).textAlign);
    expect(deskAlign).toBe('right');

    for (const width of [360, 390, 768]) {
        await page.setViewportSize({ width, height: 800 });
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
        await expect(card.locator('[data-order-detail]')).toBeVisible();
    }

    await card.locator('.order-row-thumb img').evaluate(img => img.dispatchEvent(new Event('error')));
    await expect(card.locator('.order-row-thumb img')).toBeHidden();
    await expect(card.locator('.order-thumb-placeholder')).toBeVisible();

    await page.unroute('**/file/browserimage123');
    await page.route('**/file/browserimage123', route => route.abort());
    await page.reload();
    await expect(page.locator('[data-order-id="ORD-001"] .order-row-thumb img')).toBeHidden();
    await expect(page.locator('[data-order-id="ORD-001"] .order-thumb-placeholder')).toBeVisible();

    await page.locator('[data-order-id="ORD-001"] [data-order-detail]').click();
    const panel = root.getByRole('dialog', { name: 'Chi tiết đơn hàng' });
    await expect(panel.locator('.order-detail-thumb img')).toHaveCount(1);
    await expect(panel.locator('.order-detail-thumb .order-thumb-placeholder')).toHaveCount(2);
    await expect(panel.locator('.order-detail-thumb .order-thumb-placeholder').first()).toBeVisible();
    await expect(panel).toContainText('Dự kiến');
    await expect(panel).toContainText('Chờ xác nhận hoa hồng');
});

test('OTP expiry allows resend while confirmation is alive and maps 419 to Vietnamese', async ({ page }, testInfo) => {
    await signIn(page, 'google-' + testInfo.project.name);
    await page.goto('/wallet/withdraw');
    const withdrawal = page.locator('[data-withdrawal]');
    let otpCalls = 0;
    await page.route('**/wallet/withdraw/preview', route => route.fulfill({
        json: {
            token: 'preview-token',
            key: 'preview-key',
            expires: Math.floor(Date.now() / 1000) + 300,
            expires_in: 300,
            amount: 70000,
            fee: 0,
            net: 70000,
            balance_after: 20000,
            bank: 'VCB',
            number: '•••• 1234',
            name: 'NGUYEN VAN AN',
            methods: ['telegram'],
        },
    }));
    await page.route('**/wallet/withdraw/otp', route => {
        otpCalls += 1;
        const now = Math.floor(Date.now() / 1000);
        if (otpCalls === 1) {
            return route.fulfill({
                json: {
                    sent: true,
                    channel: 'telegram',
                    masked_destination: '@•••01',
                    resend_after: 0,
                    expires_at: now + 4,
                    expires_in: 4,
                    server_time: now,
                },
            });
        }
        if (otpCalls === 2) {
            return route.fulfill({
                json: {
                    sent: true,
                    channel: 'telegram',
                    masked_destination: '@•••01',
                    resend_after: 0,
                    expires_at: now + 120,
                    expires_in: 120,
                    server_time: now,
                },
            });
        }
        return route.fulfill({
            status: 419,
            contentType: 'application/json',
            body: JSON.stringify({ message: 'CSRF token mismatch.' }),
        });
    });
    await withdrawal.getByRole('textbox', { name: 'Số tiền rút' }).fill('70000');
    await withdrawal.getByRole('button', { name: 'Kiểm tra lệnh rút' }).click();
    await withdrawal.getByRole('radio', { name: 'Telegram' }).check();
    const sendCode = withdrawal.getByRole('button', { name: 'Gửi mã', exact: true });
    const firstOtp = page.waitForResponse(response => response.url().endsWith('/wallet/withdraw/otp'));
    await sendCode.click();
    await firstOtp;
    await withdrawal.getByRole('textbox', { name: 'Mã xác minh' }).fill('123456');
    await expect(withdrawal.getByRole('button', { name: 'Xác nhận rút' })).toBeEnabled();
    const countdown = withdrawal.locator('[data-withdraw-countdown]');
    await expect(countdown).toContainText('Mã xác thực đã hết hạn', { timeout: 8000 });
    await expect(withdrawal.locator('#withdrawOtp')).toBeDisabled();
    await expect(sendCode).toBeEnabled();
    await expect(withdrawal.getByRole('button', { name: 'Xác nhận rút' })).toBeDisabled();
    await expect(withdrawal.getByRole('button', { name: 'Chỉnh sửa' })).toBeEnabled();
    const secondOtp = page.waitForResponse(response => response.url().endsWith('/wallet/withdraw/otp'));
    await sendCode.click();
    await secondOtp;
    await expect(withdrawal.locator('#withdrawOtp')).toBeEnabled();
    await withdrawal.getByRole('textbox', { name: 'Mã xác minh' }).fill('123456');
    await expect(withdrawal.getByRole('button', { name: 'Xác nhận rút' })).toBeEnabled();
    await expect(countdown).not.toContainText('hết hạn');
    await withdrawal.getByRole('button', { name: 'Chỉnh sửa' }).click();
    await withdrawal.getByRole('button', { name: 'Kiểm tra lệnh rút' }).click();
    await expect(withdrawal.getByRole('heading', { name: 'Xác minh lệnh rút' })).toBeVisible();
    await sendCode.click();
    const error = withdrawal.locator('[data-confirm-error]');
    await expect(error).toContainText('Phiên đăng nhập đã hết hạn');
    await expect(error).not.toContainText('CSRF token mismatch.');
    await expect(error.getByRole('link', { name: 'Tải lại trang' })).toBeVisible();
});

test('withdrawal deadlines stay accurate when the client clock is skewed', async ({ page }, testInfo) => {
    await signIn(page, 'google-' + testInfo.project.name);
    const serverNow = Math.floor(Date.now() / 1000);
    const serverDate = new Date(serverNow * 1000).toUTCString();
    await page.clock.install({ time: new Date(serverNow * 1000 + 15 * 60 * 1000) });
    await page.goto('/wallet/withdraw');
    const withdrawal = page.locator('[data-withdrawal]');
    await page.route('**/wallet/withdraw/preview', route => route.fulfill({
        headers: { Date: serverDate },
        json: {
            token: 'skew-token',
            key: 'skew-key',
            expires: serverNow + 120,
            server_time: serverNow,
            amount: 70000,
            fee: 0,
            net: 70000,
            balance_after: 20000,
            bank: 'VCB',
            number: '•••• 1234',
            name: 'NGUYEN VAN AN',
            methods: ['telegram'],
        },
    }));
    await page.route('**/wallet/withdraw/otp', route => route.fulfill({
        headers: { Date: serverDate },
        json: {
            sent: true,
            channel: 'telegram',
            masked_destination: '@•••01',
            resend_after: 0,
            expires_at: serverNow + 4,
            server_time: serverNow,
        },
    }));
    await withdrawal.getByRole('textbox', { name: 'Số tiền rút' }).fill('70000');
    await withdrawal.getByRole('button', { name: 'Kiểm tra lệnh rút' }).click();
    const countdown = withdrawal.locator('[data-withdraw-countdown]');
    await expect(countdown).toContainText('Phiên xác nhận còn hiệu lực');
    await expect(countdown).not.toContainText('hết hạn');
    const sendCode = withdrawal.getByRole('button', { name: 'Gửi mã', exact: true });
    const otpSent = page.waitForResponse(response => response.url().endsWith('/wallet/withdraw/otp'));
    await sendCode.click();
    await otpSent;
    await expect(withdrawal.locator('#withdrawOtp')).toBeEnabled();
    await page.clock.fastForward(5000);
    await expect(countdown).toContainText('Mã xác thực đã hết hạn');
    await expect(withdrawal.locator('#withdrawOtp')).toBeDisabled();
    await expect(sendCode).toBeEnabled();
    await page.clock.fastForward(120000);
    await expect(countdown).toContainText('Phiên xác nhận đã hết hạn');
    await expect(withdrawal.locator('#withdrawOtp')).toBeDisabled();
    await expect(sendCode).toBeDisabled();
    await expect(withdrawal.getByRole('button', { name: 'Xác nhận rút' })).toBeDisabled();
    await expect(withdrawal.getByRole('button', { name: 'Chỉnh sửa' })).toBeEnabled();
});

test('verifies Google in a new tab and keeps the amount after the OAuth callback', async ({ page, context }, testInfo) => {
    const project = testInfo.project.name;
    await signIn(page, 'google-' + project);
    await page.goto('/wallet/withdraw');
    const withdrawal = page.locator('[data-withdrawal]');
    await withdrawal.getByRole('textbox', { name: 'Số tiền rút' }).fill('70000');
    await withdrawal.getByRole('button', { name: 'Kiểm tra lệnh rút' }).click();
    await withdrawal.getByRole('radio', { name: 'Google' }).check();
    let state;
    await context.route('**/auth/google/redirect', async route => {
        const response = await route.fetch({ maxRedirects: 0 });
        expect(response.status()).toBe(302);
        const google = new URL(response.headers().location);
        expect(google.origin).toBe('https://accounts.google.com');
        expect(google.searchParams.get('prompt')).toBe('select_account');
        state = google.searchParams.get('state');
        const callback = new URL(google.searchParams.get('redirect_uri'));
        callback.searchParams.set('state', state);
        callback.searchParams.set('code', project);
        return route.fulfill({ status: 302, headers: { location: callback.href } });
    });
    const opened = context.waitForEvent('page');
    await withdrawal.getByRole('button', { name: 'Xác minh Google trong tab mới' }).click();
    const popup = await opened;
    await expect(popup.getByRole('heading', { name: 'Đã xác minh Google' })).toBeVisible();
    expect(state).toBeTruthy();
    await expect(page).toHaveURL(/\/wallet\/withdraw$/);
    await expect(withdrawal.locator('[data-review="amount"]')).toHaveText('70.000đ');
    await expect(withdrawal.locator('#withdrawAmount')).toHaveValue('70.000');
    await expect(withdrawal.getByRole('button', { name: 'Xác nhận rút' })).toBeEnabled();
    await popup.close();
    await withdrawal.getByRole('button', { name: 'Xác nhận rút' }).click();
    await expect(page.getByRole('heading', { name: 'Đã gửi yêu cầu rút tiền' })).toBeVisible();
    await expect(page.locator('[data-wallet-content]')).toHaveAttribute('data-wallet-balance', '20000');
});

test('selects linked Telegram and submits its OTP on the withdrawal page', async ({ page }, testInfo) => {
    await signIn(page, 'telegram-' + testInfo.project.name);
    await page.goto('/wallet/withdraw');
    const withdrawal = page.locator('[data-withdrawal]');
    await withdrawal.getByRole('textbox', { name: 'Số tiền rút' }).fill('55000');
    await withdrawal.getByRole('button', { name: 'Kiểm tra lệnh rút' }).click();
    await withdrawal.getByRole('radio', { name: 'Telegram' }).check();
    const sent = page.waitForResponse(response => response.url().endsWith('/wallet/withdraw/otp'));
    await withdrawal.getByRole('button', { name: 'Gửi mã', exact: true }).click();
    expect(await (await sent).json()).toMatchObject({ channel: 'telegram' });
    await withdrawal.getByRole('textbox', { name: 'Mã xác minh' }).fill('123456');
    await withdrawal.getByRole('button', { name: 'Xác nhận rút' }).click();
    await expect(page.getByRole('heading', { name: 'Đã gửi yêu cầu rút tiền' })).toBeVisible();
    await expect(page.locator('[data-wallet-content]')).toHaveAttribute('data-wallet-balance', '35000');
});

test('reviews a formatted withdrawal and recovers an uncertain double submit', async ({ page }, testInfo) => {
    await signIn(page, 'recovery-' + testInfo.project.name);
    await page.goto('/wallet');
    const root = page.locator('[data-wallet-root]');
    await root.getByRole('link', { name: 'Rút tiền', exact: true }).click();
    await expect(page).toHaveURL(/\/wallet\/withdraw$/);
    await expect(page.locator('#withdrawConfirmModal')).toHaveCount(0);
    const withdrawal = page.locator('[data-withdrawal]');
    const amount = withdrawal.getByRole('textbox', { name: 'Số tiền rút' });
    await amount.fill('50001');
    await expect(amount).toHaveValue('50.001');
    await expect(withdrawal.locator('[data-summary="net"]')).toHaveText('50.001đ');
    await withdrawal.getByRole('button', { name: 'Kiểm tra lệnh rút' }).click();
    await expect(withdrawal.getByRole('heading', { name: 'Xác minh lệnh rút' })).toBeFocused();
    await withdrawal.getByRole('button', { name: 'Chỉnh sửa' }).click();
    await expect(amount).toBeFocused();
    await expect(amount).toHaveValue('50.001');
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(await page.evaluate(() => innerWidth));
    await withdrawal.getByRole('button', { name: 'Kiểm tra lệnh rút' }).click();
    await withdrawal.getByRole('button', { name: 'Gửi mã', exact: true }).click();
    await expect(withdrawal.getByRole('button', { name: /Gửi lại sau/ })).toBeDisabled();
    await withdrawal.getByRole('textbox', { name: 'Mã xác minh' }).fill('123456');
    const confirm = withdrawal.getByRole('button', { name: 'Xác nhận rút' });
    await expect(confirm).toBeEnabled();
    const submittedTokens = [];
    await page.route('**/wallet/withdraw', async route => {
        if (route.request().method() !== 'POST') return route.continue();
        submittedTokens.push(route.request().postDataJSON().confirmation);
        if (submittedTokens.length === 1) return route.abort('failed');
        const responses = await Promise.all([route.fetch(), route.fetch()]);
        expect(responses.every(response => response.ok())).toBe(true);
        const [first, second] = await Promise.all(responses.map(response => response.json()));
        expect(first.id).toBe(second.id);
        await route.abort('failed');
    });
    await confirm.click();
    await expect(withdrawal.getByText('Chưa xác định được kết quả.', { exact: false })).toBeVisible();
    await withdrawal.getByRole('button', { name: 'Kiểm tra trạng thái' }).click();
    await withdrawal.getByRole('button', { name: 'Gửi lại lệnh này' }).click();
    await expect(withdrawal.getByText('Chưa xác định được kết quả.', { exact: false })).toBeVisible();
    expect(submittedTokens).toHaveLength(2);
    expect(submittedTokens[0]).toBe(submittedTokens[1]);
    await withdrawal.getByRole('button', { name: 'Kiểm tra trạng thái' }).click();
    await expect(page).toHaveURL(/\/wallet\?tab=withdrawals/);
    await expect(root.getByText('Đã gửi yêu cầu rút tiền',{exact:true})).toBeVisible();
    await expect(root.locator('[data-wallet-content]')).toHaveAttribute('data-wallet-balance','39999');
    await expect(root.locator('[data-wallet-results] .finance-table')).toContainText('•••• 1234');
    await expect(root.locator('[data-wallet-results] .finance-table')).not.toContainText('123400001234');
    await root.getByRole('button',{name:'Xem lệnh rút'}).click();
    await expect(root.locator('[data-wallet-detail-dialog]')).toContainText('NGUYEN VAN AN');
    const dialogBounds = await root.locator('[data-wallet-detail-dialog]').boundingBox();
    const viewportWidth = await page.evaluate(() => innerWidth);
    expect(Math.abs((dialogBounds.x + dialogBounds.width / 2) - viewportWidth / 2)).toBeLessThan(2);
    await page.keyboard.press('Escape');
    await expect(root.locator('[data-wallet-detail-dialog]')).toBeHidden();
    await expect(page.locator('.header-balance span')).toHaveText('39.999đ');
    const viewport = page.viewportSize();
    for (const width of [320,360,375,390,430,640,768,834,1024,1194,1280,1440,1920]) {
        await page.setViewportSize({width,height:800});
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
        expect(await root.locator('[data-wallet-results] .finance-table-head').isVisible()).toBe(width>=1024);
    }
    await page.setViewportSize(viewport);
    await root.getByRole('link',{name:'Giao dịch',exact:true}).click();
    await expect(page).toHaveURL(/tab=ledger/);
    await expect(root.locator('[data-wallet-results]')).toContainText('-50.001đ');
    await root.getByRole('combobox',{name:'Loại giao dịch'}).selectOption('withdrawal_hold');
    await expect(page).toHaveURL(/type=withdrawal_hold/);
    const download = page.waitForEvent('download');
    await root.getByRole('link',{name:'Xuất CSV'}).click();
    expect((await download).suggestedFilename()).toBe('giao-dich-vi.csv');
    await page.goBack();
    await expect(root.getByRole('combobox',{name:'Loại giao dịch'})).toHaveValue('all');
});

test('profile and wallet fit the viewport before a bank account is saved', async ({ page, isMobile }, testInfo) => {
    if (isMobile) await page.setViewportSize({ width: 320, height: 720 });
    await page.goto('/register');
    await page.locator('[name=name]').fill('Tài khoản thử');
    await page.locator('[name=email]').fill('new-' + testInfo.project.name + '@example.test');
    await page.locator('[name=password]').fill('browser-fixture-123');
    await page.locator('[name=password_confirmation]').fill('browser-fixture-123');
    await page.locator('input[name="accept_terms"]').check();
    await Promise.all([
        page.waitForURL('**/'),
        page.getByRole('main').getByRole('button', { name: /Đăng ký|Tạo tài khoản/i }).click(),
    ]);

    for (const route of ['/profile', '/wallet']) {
        await page.goto(route);
        if (route === '/profile') {
            await page.goto('/profile?section=bank');
            await authorizeBankSection(page, page.locator('[data-profile-region]'));
            await page.getByRole('button',{name:'Thêm tài khoản ngân hàng'}).click();
            await expect(page.locator('[data-bank-trigger]')).toBeVisible();
        } else {
            await page.getByRole('link', { name: 'Rút tiền', exact: true }).click();
            await expect(page.getByRole('heading', { name: 'Điều kiện rút tiền' })).toBeVisible();
        }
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

test('linked Telegram shows its status and confirms unlink in a dialog', async ({ page }, testInfo) => {
    await page.goto('/login');
    await page.locator('[name=email]').fill('browser-telegram-' + testInfo.project.name + '@example.test');
    await page.locator('[name=password]').fill('browser-fixture-123');
    await page.getByRole('main').getByRole('button', { name: 'Đăng nhập', exact: true }).click();
    await page.waitForURL('**/');
    await page.goto('/profile?section=connections');
    const workspace = page.locator('[data-profile-region]');
    const reauthField = workspace.locator('input[name="current_password"]').first();
    if (await reauthField.count()) {
        await reauthField.fill('browser-fixture-123');
        await reauthField.locator('xpath=ancestor::form').getByRole('button', { name: /Xác minh/ }).click();
    }
    const section = page.locator('.settings-connections');
    const telegram = section.locator('.settings-connection').filter({ hasText: 'Telegram' });
    await expect(telegram.getByText('Đã liên kết', { exact: true })).toBeVisible();
    await expect(section.locator('[data-profile-telegram-link]')).toHaveCount(0);
    const trigger = telegram.getByRole('button', { name: 'Hủy liên kết', exact: true });
    await trigger.click();
    const dialog = telegram.getByRole('dialog', { name: 'Hủy liên kết Telegram?' });
    await expect(dialog).toBeVisible();
    await expect(dialog.getByRole('button', { name: 'Quay lại' })).toBeFocused();
    await page.screenshot({ path: testInfo.outputPath('connection-unlink-dialog.png') });
    await dialog.getByRole('button', { name: 'Quay lại' }).click();
    await expect(dialog).not.toBeVisible();
    await expect(trigger).toBeFocused();
    await expect(telegram.getByText('Đã liên kết', { exact: true })).toBeVisible();
    await page.screenshot({ path: testInfo.outputPath('linked-telegram.png') });
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(page.viewportSize().width);
});

test('account settings responsive navigation, dirty forms and protected bank details', async ({page},testInfo) => {
    await signIn(page,testInfo.project.name);
    await page.goto('/profile');
    const root=page.locator('[data-profile-root]');
    const workspace=root.locator('[data-profile-region]');
    const viewport=page.viewportSize();
    for(const width of [320,375,390,430,640,768,834,1024,1194,1280,1440,1920]){
        await page.setViewportSize({width,height:800});
        expect(await page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
        expect(await workspace.locator('.settings-content').isVisible()).toBe(width>=1024);
    }
    await page.setViewportSize(viewport);
    await workspace.getByRole('link',{name:/Hồ sơ cá nhân/}).click();
    await expect(page).toHaveURL(/section=personal/);
    const name=workspace.getByLabel('Tên hiển thị',{exact:true});
    const save=workspace.getByRole('button',{name:'Lưu thay đổi',exact:true});
    await expect(save).toBeDisabled();
    const original=await name.inputValue();
    await name.fill(original+' Test');
    await expect(save).toBeEnabled();
    const exit=viewport.width<1024?workspace.getByRole('link',{name:/Tất cả cài đặt/}):workspace.getByRole('link',{name:/Bảo mật/});
    page.once('dialog',dialog=>dialog.dismiss());
    await exit.click();
    await expect(name).toHaveValue(original+' Test');
    await workspace.getByRole('button',{name:'Hủy thay đổi'}).click();
    await expect(name).toHaveValue(original);
    await name.fill(original+' Test');
    await save.click();
    await expect(root.getByText('Đã cập nhật tên hiển thị.',{exact:true})).toBeVisible();
    await expect(name).toHaveValue(original+' Test');
    if(viewport.width<1024)await workspace.getByRole('link',{name:/Tất cả cài đặt/}).click();
    await workspace.getByRole('link',{name:/Tài khoản ngân hàng/}).click();
    await expect(page).toHaveURL(/section=bank/);
    await expect(workspace.locator('.settings-bank-preview')).toContainText('•••• 1234');
    await authorizeBankSection(page, workspace);
    await workspace.getByRole('button',{name:'Thay đổi tài khoản'}).click();
    await expect(workspace.getByLabel('Số tài khoản',{exact:true})).toBeVisible();
    await workspace.getByLabel('Số tài khoản',{exact:true}).fill('9876543210');
    await workspace.getByRole('checkbox',{name:/Tôi đã kiểm tra ngân hàng/}).check();
    await workspace.getByRole('button',{name:'Lưu thông tin ngân hàng'}).click();
    await expect(workspace.locator('.settings-bank-preview')).toContainText('•••• 3210');
    await expect(workspace.locator('[name="bank_account_number"]')).toHaveCount(0);
    if(viewport.width<1024)await workspace.getByRole('link',{name:/Tất cả cài đặt/}).click();
    await workspace.getByRole('link',{name:/Bảo mật/}).click();
    await expect(workspace.getByRole('heading',{name:'Đổi mật khẩu'})).toBeVisible();
    await page.goBack();
    await expect(page).toHaveURL(/\/profile/);
});

test('catalog keeps search and filter controls accessible while browsing a long result list', async ({ page }, testInfo) => {
    await page.goto('/san-deal');
    const root = page.locator('[data-deals-root]');
    const cards = Array.from({ length: 50 }, (_, i) => `<article class="sp-card" data-deal-card><div class="sp-card-media"></div><div class="sp-card-body"><h3>Sản phẩm ${i + 1}</h3><p>200.000đ</p></div></article>`).join('');
    const filters = Array.from({ length: 14 }, (_, i) => `<label class="sp-filter-radio"><input type="radio" name="rating_min" value="${i}"> Mức ${i + 1}</label>`).join('');
    await page.route(/\/san-deal\?.*partial=1/, route => route.fulfill({
        contentType: 'text/html; charset=utf-8',
        body: `<form class="sp-search-bar" action="/san-deal" role="search"><input class="sp-search-input" name="q" aria-label="Tìm kiếm ưu đãi mua sắm"><button class="sp-search-btn">Tìm</button></form>
            <div class="sp-storefront"><aside class="sp-sidebar"><details class="sp-filter-disclosure" open><summary>Bộ lọc</summary><div data-deals-filter-home><form class="sp-price-form sp-deals-filter-form" action="/san-deal"><fieldset>${filters}</fieldset><div class="sp-filter-actions"><button class="btn btn-primary" type="submit">Áp dụng</button></div></form></div></details></aside>
            <div class="sp-main"><div class="sp-sort-bar"><label for="sticky-sort">Sắp xếp</label><select id="sticky-sort" class="sp-sort-select"><option>Phổ biến</option></select><button type="button" class="sp-filter-trigger btn btn-secondary" data-deals-filter-open hidden>Bộ lọc</button></div>
            <div class="deals-result-region" data-deals-results><div class="sp-grid">${cards}</div></div></div></div>`,
    }));
    await root.locator('[data-ajax-tabs] a[data-deals-tab="products"]').click();
    await expect(root.locator('[data-deal-card]')).toHaveCount(50);
    const desktop = testInfo.project.name === 'desktop';
    await page.setViewportSize({ width: desktop ? 1440 : testInfo.project.name === 'tablet' ? 820 : 390, height: 720 });
    const search = root.locator('.sp-search-bar');
    const sort = root.locator('.sp-sort-bar');
    const sidebar = root.locator('.sp-sidebar');
    const results = root.locator('[data-deals-results]');

    // Full document flow: results grid must never clip inside a fixed-height nested scroll pane.
    expect(await results.evaluate(el => window.window.getComputedStyle(el).overflowY)).toBe('visible');

    const scrollDoc = (top) => page.evaluate(y => window.scrollTo(0, y), top);
    const docScroll = () => page.evaluate(() => window.scrollY);
    await scrollDoc(450);
    await expect.poll(docScroll).toBe(450);
    const before = await search.boundingBox();
    expect(await search.evaluate(el => [window.window.getComputedStyle(el).borderTopWidth, window.window.getComputedStyle(el).borderBottomWidth, window.getComputedStyle(el, '::before').content])).toEqual(['1px', '1px', 'none']);
    const sortBefore = await sort.boundingBox();
    const cardBefore = await root.locator('.sp-card').nth(10).boundingBox();
    const headerBottom = await page.locator('.site-header').evaluate(el => el.getBoundingClientRect().bottom);
    expect(before.y).toBeGreaterThanOrEqual(headerBottom - 1);
    expect(sortBefore.y).toBeGreaterThanOrEqual(before.y + before.height - 1);
    const sidebarScroll = desktop ? await sidebar.evaluate(el => el.scrollTop) : 0;
    await scrollDoc(750);
    await expect.poll(docScroll).toBe(750);
    if (desktop) {
        expect(await sidebar.evaluate(el => el.scrollTop)).toBe(sidebarScroll);
    }
    expect((await search.boundingBox()).y).toBeCloseTo(before.y, 0);
    expect((await sort.boundingBox()).y).toBeCloseTo(sortBefore.y, 0);
    expect((await root.locator('.sp-card').nth(10).boundingBox()).y).toBeLessThan(cardBefore.y - 250);
    if (desktop) {
        const bounds = await sidebar.boundingBox();
        expect(bounds.y).toBeCloseTo(sortBefore.y, 0);
        expect(bounds.y + bounds.height).toBeLessThanOrEqual(720);
        await sidebar.evaluate(el => { el.scrollTop = el.scrollHeight; });
        await expect(sidebar.getByRole('button', { name: 'Áp dụng' })).toBeInViewport();
        await expect(sidebar.getByText('Mức 14')).toBeInViewport();

        for (const [width, height] of [[1440, 720], [1194, 768], [1024, 768], [700, 650]]) {
            await page.setViewportSize({ width, height });
            await scrollDoc(0);
            expect(await results.evaluate(el => window.window.getComputedStyle(el).overflowY)).toBe('visible');
            if (width < 1280) {
                await root.locator('[data-deals-filter-open]').click();
                await expect(root.getByRole('dialog', { name: 'Bộ lọc' })).toBeVisible();
                await page.keyboard.press('Escape');
                await expect(root.getByRole('dialog', { name: 'Bộ lọc' })).toBeHidden();
            }
        }
        await page.setViewportSize({ width: 1440, height: 720 });
    } else {
        await root.locator('[data-deals-filter-open]').click();
        await expect(root.getByRole('dialog', { name: 'Bộ lọc' })).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(root.getByRole('dialog', { name: 'Bộ lọc' })).toBeHidden();
    }
    await search.getByRole('searchbox').count().then(async count => {
        const field = count ? search.getByRole('searchbox') : search.getByRole('textbox');
        await field.fill('áo dài');
        await expect(field).toHaveValue('áo dài');
    });
});

test('product catalog automatically loads subsequent pages near the end and retries failures', async ({ page }) => {
    await page.goto('/san-deal');
    const root = page.locator('[data-deals-root]');
    const makeCards = (start, count) => Array.from({ length: count }, (_, i) => `<article class="sp-card" data-deal-card data-deal-key="1:${start+i}"><div class="sp-card-media"></div><div class="sp-card-body"><h3>Sản phẩm ${start+i}</h3></div></article>`).join('');
    let page2Requests = 0;
    let page3Requests = 0;
    let fail = true;
    await page.route(/\/san-deal\?.*partial=1/, route => {
        const p = Number(new URL(route.request().url()).searchParams.get('page') || 1);
        if (p === 2) { page2Requests++; if (fail) return route.fulfill({ status: 503 }); }
        if (p === 3) page3Requests++;
        const next = p < 3 ? `<a class="btn btn-secondary" data-deals-more data-deals-auto href="/san-deal?tab=products&amp;page=${p+1}">Xem thêm sản phẩm</a>` : '<span>Đã đến cuối danh sách</span>';
        return route.fulfill({ contentType: 'text/html; charset=utf-8', body: `<form class="sp-search-bar"><input class="sp-search-input"><button class="sp-search-btn">Tìm</button></form><div class="sp-storefront"><aside class="sp-sidebar">Bộ lọc</aside><div class="sp-main"><div class="sp-sort-bar">Sắp xếp</div><div class="deals-result-region" data-deals-results><div class="sp-grid">${makeCards(p === 1 ? 1 : p === 2 ? 50 : 99, 50)}</div><nav class="deals-pagination" data-ajax-pagination>${next}</nav></div></div></div>` });
    });
    await root.locator('[data-ajax-tabs] a[data-deals-tab="products"]').click();
    const cards = root.locator('[data-deal-card]');
    await expect(cards).toHaveCount(50);
    await expect(root.getByText('Xem thêm sản phẩm', { exact: true })).toBeHidden();
    expect(page2Requests).toBe(0);
    const nearEnd = async () => {
        await root.locator('[data-ajax-pagination]').evaluate(el => window.scrollTo(0, el.getBoundingClientRect().top + window.scrollY - window.innerHeight - 180));
    };
    await nearEnd();
    await expect(root.getByRole('link', { name: 'Thử lại', exact: true })).toBeVisible();
    expect(page2Requests).toBe(1);
    await expect(cards).toHaveCount(50);
    fail = false;
    await root.getByRole('link', { name: 'Thử lại', exact: true }).click();
    await expect(cards).toHaveCount(99);
    expect(page2Requests).toBe(2);
    await expect(root.locator('[data-deal-key="1:50"]')).toHaveCount(1);
    await nearEnd();
    await expect(cards).toHaveCount(148);
    await expect(root.getByText('Đã đến cuối danh sách')).toBeVisible();
    expect(page3Requests).toBe(1);
    await expect(root.locator('[data-deals-more]')).toHaveCount(0);
});

test('page entrance shows instant 0ms skeleton on click, holds >=180ms with 150ms cross-fade and respects reduced motion', async ({ page }) => {
    await page.goto('/');
    await page.emulateMedia({ reducedMotion: 'no-preference' });

    // 1. Instant 0ms skeleton on click + >=180ms minimum hold even for fast (<20ms) server response + 150ms cross-fade.
    const fastBody = await (await page.request.get('/gioi-thieu')).text();
    const fastUrl = new URL('/gioi-thieu', page.url()).href;
    await page.route(fastUrl, (route) => route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: fastBody }));
    try {
        await page.evaluate(() => {
            const main = document.getElementById('main-content');
            window.__instantNavTrace = {
                immediateBusy: null,
                immediateVariant: null,
                entrance: null,
                shownAt: null,
                clearedAt: null,
                reveal: null,
            };
            window.__instantNavObserver = new window.MutationObserver(() => {
                if (main.getAttribute('aria-busy') === null && !main.querySelector('[data-page-skeleton]') && window.__instantNavTrace.clearedAt === null) {
                    window.__instantNavTrace.clearedAt = performance.now();
                    const anim = main.getAnimations()[0];
                    if (anim) {
                        window.__instantNavTrace.reveal = {
                            keyframes: anim.effect.getKeyframes().map((frame) => Number(frame.opacity)),
                            duration: anim.effect.getTiming().duration,
                        };
                    }
                }
            });
            window.__instantNavObserver.observe(main, { childList: true, subtree: true, attributes: true, attributeFilter: ['aria-busy'] });
            document.querySelector('.site-footer a[href$="/gioi-thieu"]').click();
            window.__instantNavTrace.shownAt = performance.now();
            window.__instantNavTrace.immediateBusy = main.getAttribute('aria-busy');
            window.__instantNavTrace.immediateVariant = main.querySelector('[data-page-skeleton]')?.dataset.pageSkeleton ?? null;
            const entranceAnim = main.getAnimations()[0];
            if (entranceAnim) {
                window.__instantNavTrace.entrance = {
                    keyframes: entranceAnim.effect.getKeyframes().map((frame) => Number(frame.opacity)),
                    duration: entranceAnim.effect.getTiming().duration,
                };
            }
        });
        await expect(page).toHaveURL(/\/gioi-thieu$/);
        await expect(page.locator('#hoat-dong')).toBeVisible();
        await expect(page.locator('main [data-page-skeleton]')).toHaveCount(0);
        const fastTrace = await page.evaluate(() => {
            window.__instantNavObserver?.disconnect();
            return window.__instantNavTrace;
        });
        expect(fastTrace.immediateBusy).toBe('true');
        expect(fastTrace.immediateVariant).toBe('about');
        expect(fastTrace.entrance).toEqual({ keyframes: [0, 1], duration: 150 });
        expect(fastTrace.clearedAt - fastTrace.shownAt).toBeGreaterThanOrEqual(165);
        expect(fastTrace.reveal).toEqual({ keyframes: [0, 1], duration: 150 });
    } finally {
        await page.unroute(fastUrl);
    }

    // 2. Slow (>250ms) navigation: displays destination skeleton immediately at 0ms and swaps cleanly on response.
    const slowUrl = new URL('/san-deal', page.url()).href;
    let releaseSlow;
    const slowGate = new Promise((resolve) => { releaseSlow = resolve; });
    const slowHandler = async (route) => {
        await slowGate;
        await route.continue().catch(() => {});
    };
    await page.route(slowUrl, slowHandler);
    try {
        await chooseNavigation(page, 'Săn deal');
        await expect(page.locator('main [data-page-skeleton="deals"]')).toBeVisible();
        await expect(page.locator('#main-content')).toHaveAttribute('aria-busy', 'true');
        releaseSlow();
        await expect(page.locator('[data-deals-root]')).toBeVisible();
        await expect(page.locator('main [data-page-skeleton]')).toHaveCount(0);
    } finally {
        releaseSlow();
        await page.unroute(slowUrl, slowHandler);
    }

    // 3. Reduced motion: shows instant 0ms skeleton with aria-busy="true" and zero animations.
    await page.emulateMedia({ reducedMotion: 'reduce' });
    const reduced = await page.evaluate(() => {
        const main = document.getElementById('main-content');
        window.__reducedAnimations = 0;
        window.__reducedObserver = new window.MutationObserver(() => {
            window.__reducedAnimations = Math.max(window.__reducedAnimations, main.getAnimations().length);
        });
        window.__reducedObserver.observe(main, { childList: true, subtree: true, attributes: true, attributeFilter: ['aria-busy'] });
        document.querySelector('.desktop-nav a[href*="ma-giam-gia"], #site-menu a[href*="ma-giam-gia"]').click();
        return {
            busy: main.getAttribute('aria-busy'),
            variant: main.querySelector('[data-page-skeleton]')?.dataset.pageSkeleton ?? null,
            animations: main.getAnimations().length,
        };
    });
    expect(reduced).toEqual({ busy: 'true', variant: 'vouchers', animations: 0 });
    await expect(page.locator('[data-voucher-root]')).toBeVisible();
    const peakReducedAnimations = await page.evaluate(() => {
        window.__reducedObserver?.disconnect();
        return window.__reducedAnimations;
    });
    expect(peakReducedAnimations).toBe(0);
});

test('deal preview, load more and restoration preserve product state', async ({ page }) => {
    await page.goto('/san-deal');
    const root = page.locator('[data-deals-root]');
    const card = (id) => '<article class="sp-card" data-deal-card data-deal-key="123:' + id + '"><button type="button" data-deal-preview data-item-id="' + id + '" data-name="Sản phẩm ' + id + '" data-price="200000" data-cashback="21000" data-cashback-rate="10.5" data-image="" data-go="">Sản phẩm ' + id + '</button></article>';
    let fail = true;
    let historyRequests = 0;
    await page.route('**/product-history/**', (route) => {
        historyRequests++;
        return route.fulfill({ json: { ok: true, price: { chart: { labels: ['2026-12-01','2026-12-10'], price: [210000,200000] } } } });
    });
    await page.route(/\/san-deal\?.*partial=1/, (route) => {
        const next = new URL(route.request().url()).searchParams.get('page') === '2';
        if (next && fail) return route.fulfill({ status: 503 });
        const items = (next ? [123457,123458] : [123456,123457]).map(card).join('');
        const pager = next ? '<span>Đã đến cuối danh sách</span>' : '<a data-deals-more href="/san-deal?tab=products&amp;page=2">Xem thêm sản phẩm</a>';
        return route.fulfill({ contentType: 'text/html; charset=utf-8', body: '<div class="sp-storefront"><aside class="sp-sidebar"><details class="sp-filter-disclosure" open><summary>Bộ lọc</summary><div data-deals-filter-home><form class="sp-price-form" action="/san-deal"><input type="hidden" name="tab" value="products"><label>Giá tối thiểu<input name="price_min" type="number"></label><button type="submit">Áp dụng</button></form></div></details></aside><div class="sp-main"><div class="sp-sort-bar"><button data-deals-filter-open hidden>Bộ lọc</button></div><div data-deals-results><div class="sp-grid">' + items + '</div><nav data-ajax-pagination>' + pager + '</nav></div></div></div>' });
    });
    await root.locator('[data-ajax-tabs] a[data-deals-tab="products"]').click();
    const cards = root.locator('[data-deal-card]');
    await expect(cards).toHaveCount(2);
    expect(historyRequests).toBe(0);
    await cards.first().locator('button').click();
    const dialog = root.getByRole('dialog', { name: 'Thông tin sản phẩm' });
    await expect(dialog).toBeVisible();
    await expect(dialog.locator('[data-preview-name]')).toHaveText('Sản phẩm 123456');
    await expect(dialog.locator('[data-preview-cashback]')).toContainText('21.000đ');
    await expect(dialog.locator('[data-preview-chart] svg')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await root.locator('[data-deals-more]').click();
    await expect(root.locator('.sp-deals-more-status')).toContainText('thử lại');
    await expect(cards).toHaveCount(2);
    fail = false;
    await root.locator('[data-deals-more]').click();
    await expect(cards).toHaveCount(3);
    await expect(root.locator('[data-deal-key="123:123457"]')).toHaveCount(1);
    const originalViewport = page.viewportSize();
    for (const width of [320,375,390,430,768,834,1024,1194,1280,1440,1920]) {
        await page.setViewportSize({ width, height: 800 });
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
        const columns = await root.locator('.sp-grid').evaluate((grid) => window.getComputedStyle(grid).gridTemplateColumns.split(' ').length);
        expect(columns).toBe(width < 560 ? 2 : width < 840 ? 3 : width < 1280 ? 4 : 5);
    }
    await page.setViewportSize({ width: 390, height: 720 });
    await root.locator('[data-deals-filter-open]').click();
    const filter = root.getByRole('dialog', { name: 'Bộ lọc' });
    await expect(filter).toBeVisible();
    await filter.getByLabel('Giá tối thiểu').fill('50000');
    await filter.getByRole('button', { name: 'Áp dụng' }).click();
    await expect(filter).toBeHidden();
    await expect(page).toHaveURL(/price_min=50000/);
    await expect(cards).toHaveCount(2);
    await page.goBack();
    await expect(cards).toHaveCount(3);
    await page.setViewportSize(originalViewport);
    await chooseNavigation(page, 'Đổi link');
    await expect(page.locator('#convertForm')).toBeVisible();
    await page.goBack();
    await expect(page.locator('[data-deals-root] [data-deal-card]')).toHaveCount(3);
});

test('renders rich AddLiveTag badges, breakdown, interactive price history chart, and Deals page without overflow', async ({ page, isMobile }) => {
    await page.goto('/san-deal');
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
    await page.route(/\/san-deal\?.*tab=campaigns.*partial=1/, async (route) => {
        if (new URL(route.request().url()).searchParams.has('shell')) {
            return route.fulfill({
                contentType: 'text/html; charset=utf-8',
                body: `<form class="sp-search-bar"><input class="sp-search-input" aria-label="Tìm kiếm ưu đãi mua sắm"><button class="sp-search-btn">Tìm</button></form>
                    <div class="sp-sort-bar"><span class="sp-sort-label">Sắp xếp theo</span><span>Phổ Biến</span></div>
                    <div class="deals-result-region" data-deals-results><div data-deals-pending data-skeleton-variant="campaigns"><div class="sp-campaign-grid"><div class="sp-ticket"><div class="shimmer" style="height:100px"></div></div></div></div></div>`,
            });
        }
        await pendingDeals;
        await route.fulfill({
            contentType: 'text/html; charset=utf-8',
            body: `
                <div class="sp-storefront">
                    <aside class="sp-sidebar"><div class="sp-side-block"><h2 class="sp-side-heading">BỘ LỌC TÌM KIẾM</h2></div></aside>
                    <div class="sp-main">
                        <div class="sp-sort-bar"><span class="sp-sort-label">Sắp xếp theo</span><div class="sp-sort-buttons"><a href="/san-deal" class="sp-sort-btn" data-active="true">Phổ Biến</a><a href="/san-deal?sort=2" class="sp-sort-btn">Hoa Hồng Cao</a></div></div>
                        <div class="sp-grid">${sampleCards}</div>
                    </div>
                </div>`,
        });
    });

    await page.locator('[data-ajax-tabs] a[href*="tab=campaigns"]').click();
    await expect(page.locator('[data-skeleton-variant="campaigns"]')).toBeVisible();
    await expect(page.locator('[data-skeleton-variant="products"]')).toBeHidden();
    await expect(page.locator('[data-ajax-content] .sp-search-input')).toBeVisible();
    await expect(page.locator('[data-ajax-content] .sp-sort-bar')).toContainText('Sắp xếp theo');
    await expect(page.locator('[data-ajax-content] .sp-search-input')).toBeEnabled();
    releaseDeals();
    await expect(page.locator('[data-ajax-content] .sp-card[data-deal-card]')).toHaveCount(5);
    await expect(page.locator('[data-ajax-content] .sp-open-btn').first()).toContainText('Mở Shopee');
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(await page.evaluate(() => innerWidth));
    if (!isMobile && (await page.evaluate(() => innerWidth)) >= 1280) {
        const colCount = await page.locator('[data-ajax-content] .sp-grid').evaluate((el) => window.window.getComputedStyle(el).gridTemplateColumns.split(' ').length);
        expect(colCount).toBe(5);
    }
    if (isMobile) {
        const colCount = await page.locator('[data-ajax-content] .sp-grid').evaluate((el) => window.window.getComputedStyle(el).gridTemplateColumns.split(' ').length);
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
    let releaseHistory;
    const pendingHistory = new Promise((resolve) => { releaseHistory = resolve; });
    await page.route('**/product-history/45364504028*', async (route) => {
        await pendingHistory;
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
    await expect(page.locator('#resultCategoryBadge')).toHaveCount(0);
    await expect(page.locator('#resultShortLinkBadge')).toHaveCount(0);
    await expect(page.locator('#resultEstCashback')).toContainText('18.900đ');
    await expect(page.locator('#resultCashbackRate')).not.toContainText('70%');
    await expect(page.locator('#resultCommissionBreakdown')).toHaveCount(0);
    await expect(page.locator('#resultMetadataNotice')).toBeHidden();
    await expect(page.locator('[data-history-metric="commission"]')).toHaveCount(0);

    // Price history opens and loads automatically without extra click
    await expect(page.locator('#resultHistoryPanel')).toBeVisible();
    await expect(page.locator('#historyLoading')).toBeVisible();
    await expect(page.locator('#historyLoading')).toContainText('Giá thấp nhất');
    await expect(page.locator('.history-ranges button').first()).toBeVisible();
    const chartSkeleton = await page.locator('#historyLoading .history-skel-chart').boundingBox();
    releaseHistory();
    await expect(page.locator('#historyKpis')).toContainText('Đang thấp nhất');
    await expect(page.locator('#historyChartHost svg')).toBeVisible();
    const chart = await page.locator('#historyChartHost svg').boundingBox();
    expect(Math.abs(chartSkeleton.width - chart.width)).toBeLessThan(3);
    expect(Math.abs(chartSkeleton.height - chart.height)).toBeLessThan(3);
    await expect(page.locator('#historyReadout')).toContainText('01/12/2026');
    await expect(page.locator('#historyReadout')).toContainText('−15.000đ');
    await expect(page.locator('.history-price-assessment')).toHaveText('Giá rất tốt');
    await expect(page.locator('.history-area')).toHaveCount(1);
    await expect(page.locator('.history-extreme-min')).toHaveCount(1);
    await expect(page.locator('.history-extreme-max')).toHaveCount(1);
    const line = await page.locator('.history-line').getAttribute('d');
    expect(line).not.toMatch(/[HV]/);
    const x = [...line.matchAll(/[ML] ([\d.]+) [\d.]+/g)].map(match => Number(match[1]));
    expect(x).toHaveLength(3);
    // The second sample occurs 25 days into a 72-day observation span.
    expect((x[1] - x[0]) / (x[2] - x[0])).toBeCloseTo(25 / 72, 3);
    await page.locator('#historyChartHost').focus();
    await page.keyboard.press('ArrowLeft');
    await expect(page.locator('#historyReadout')).toContainText('15/10/2026');
    await expect(page.locator('#historyReadout')).toContainText('−24.000đ');
    await page.keyboard.press('Home');
    await expect(page.locator('#historyReadout')).toContainText('20/09/2026');
    await page.keyboard.press('End');
    await expect(page.locator('#historyReadout')).toContainText('01/12/2026');
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(await page.evaluate(() => innerWidth));

    let attempted = false;
    await page.route(/\/product-history\/45364504028\?days=30$/, async (route) => {
        if (attempted) return route.fallback();
        attempted = true;
        await route.fulfill({ status: 503, json: { ok: false, error: 'Dịch vụ tạm thời gián đoạn.' } });
    });
    await page.getByRole('button', { name: '30 ngày', exact: true }).click();
    const feedback = page.locator('#historyFeedback');
    await expect(feedback.getByRole('status')).toHaveText('Dịch vụ tạm thời gián đoạn.');
    await feedback.getByRole('button', { name: 'Thử lại' }).click();
    await expect(page.locator('#historyChartHost svg')).toBeVisible();
    await expect(feedback).toBeHidden();
});

test('guest protected navigation shows login immediately and preserves the email login destination', async ({ page }, testInfo) => {
    await page.goto('/');
    const template = page.locator('#page-navigation-template');
    const templateSizes = await template.evaluate(node => ({
        privatePages: node.content.querySelectorAll('[data-page-variant="orders"], [data-page-variant="wallet"], [data-page-variant="profile"]').length,
        sampleProducts: node.content.querySelectorAll('[data-shell-deals-kind="products"] .sp-card--skel').length,
    }));
    expect(templateSizes).toEqual({ privatePages: 0, sampleProducts: 1 });
    const url = new URL('/orders', page.url()).href;
    let release;
    const gate = new Promise(resolve => { release = resolve; });
    const handler = async route => { await gate; await route.continue().catch(() => {}); };
    await page.route(url, handler);
    try {
        const started = page.waitForRequest(url);
        const navigating = chooseNavigation(page, 'Đơn hàng');
        await started;
        const shell = page.locator('main [data-page-skeleton="login"]');
        await expect(shell).toBeVisible();
        await expect(shell.locator('h1')).toHaveText('Đăng nhập');
        await expect(page.locator('main [data-page-skeleton="orders"]')).toHaveCount(0);
        release();
        await navigating;
        await expect(page).toHaveURL(/\/login$/);
        await expect(page.locator('main [data-auth-form]')).toBeVisible();
        await page.locator('[name=email]').fill('browser-' + testInfo.project.name + '@example.test');
        await page.locator('[name=password]').fill('browser-fixture-123');
        await page.locator('main button[type=submit]').click();
        await expect(page).toHaveURL(/\/orders$/);
        await expect(page.locator('.sp-orders-board')).toBeVisible();
    } finally { release(); await page.unroute(url, handler); }
});

test('customer navigation audit follows actual links and captures stable destination screens', async ({ page }, testInfo) => {
    test.setTimeout(90000);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    let step = 0;
    async function verify(path, selector) {
        await expect(page).toHaveURL(url => url.pathname === path);
        await expect(page.locator('main [data-page-skeleton]')).toHaveCount(0);
        await expect(page.locator(selector).first()).toBeVisible();
        await expect(page.locator('main h1')).toHaveCount(1);
        await expect(page.locator('main [data-page-retry]')).toHaveCount(0);
        await page.evaluate(() => document.fonts.ready);
        const findings = await page.evaluate(() => {
            const visible = el => !!el.getClientRects().length && !el.closest('[inert],[aria-hidden="true"]') && window.window.getComputedStyle(el).visibility !== 'hidden';
            const controls = [...document.querySelectorAll('main button:not([disabled]),main a[href],main input:not([type="hidden"]):not([disabled]),main select:not([disabled]),main textarea:not([disabled])')].filter(visible);
            const ids = [...document.querySelectorAll('[id]')].map(el => el.id);
            return { overflow: document.documentElement.scrollWidth > innerWidth, busy: document.querySelector('main').getAttribute('aria-busy'), duplicateIds: ids.filter((id,i)=>ids.indexOf(id)!==i), unnamed: controls.filter(el=>!(el.getAttribute('aria-label')||el.getAttribute('aria-labelledby')||el.labels?.length||el.textContent.trim()||el.getAttribute('title')||el.querySelector('img[alt]:not([alt=""])'))).map(el=>el.className) };
        });
        expect(findings, path).toEqual({ overflow: false, busy: null, duplicateIds: [], unnamed: [] });
        await page.screenshot({path:testInfo.outputPath(String(++step).padStart(2,'0')+'-'+(path.replaceAll('/','-').replace(/^-/,'')||'home')+'.jpg'),type:'jpeg',quality:65});
    }
    await page.goto('/');
    await verify('/', '#convertForm');
    for (const [label,path,selector] of [['Săn deal','/san-deal','[data-deals-root]'],['Voucher','/ma-giam-gia','[data-voucher-root]']]) {
        await chooseNavigation(page,label);
        await verify(path,selector);
    }
    for (const [label,path,selector] of [
        ['Hướng dẫn sử dụng','/huong-dan','main h1'],
        ['Lịch sử giá','/lich-su-gia-san-pham','main h1'],
        ['Giới thiệu','/gioi-thieu','main h1'],
        ['Điều kiện hoàn tiền','/chinh-sach-hoan-tien','main h1'],
        ['Liên hệ hỗ trợ','/lien-he','main h1'],
        ['Chính sách bảo mật','/chinh-sach-bao-mat','.legal-toc'],
        ['Điều khoản sử dụng','/dieu-khoan-su-dung','.legal-toc'],
        ['Cài đặt quyền riêng tư','/cai-dat-quyen-rieng-tu','.legal-panel'],
    ]) {
        await page.locator('.site-footer').getByRole('link',{name:label,exact:true}).click();
        await verify(path,selector);
    }
    await page.locator('main').getByRole('link',{name:'Đăng nhập',exact:true}).click();
    await verify('/login','main [data-auth-form]');
    await page.locator('main').getByRole('link',{name:'Đăng ký miễn phí',exact:true}).click();
    await verify('/register','main [data-auth-form]');
    await page.locator('main').getByRole('link',{name:'Đăng nhập',exact:true}).click();
    await verify('/login','main [data-auth-form]');
    await page.locator('main').getByRole('link',{name:'Quên mật khẩu?',exact:true}).click();
    await verify('/forgot-password','main h1');
    await page.locator('main').getByRole('link',{name:/đăng nhập/i}).first().click();
    await verify('/login','main [data-auth-form]');
    await page.locator('[name=email]').fill('browser-'+testInfo.project.name+'@example.test');
    await page.locator('[name=password]').fill('browser-fixture-123');
    await page.locator('main button[type=submit]').click();
    await verify('/','#convertForm');
    for (const [label,path,selector] of [
        ['Đơn hàng','/orders','.sp-orders-board'],
        ['Ví tiền','/wallet','.wallet-workspace'],
        ['Tài khoản','/profile','[data-profile-root]'],
        ['Đổi link','/','#convertForm'],
    ]) {
        await chooseNavigation(page,label);
        await verify(path,selector);
    }
    expect(errors).toEqual([]);
});

test('supports SPA navigation and bespoke skeletons on all 4 customer account sub-routes', async ({ page }, testInfo) => {
    // Guests navigating to protected sub-routes must see the login shell, never private skeletons.
    await page.goto('/');
    const guestWithdrawUrl = new URL('/wallet/withdraw', page.url()).href;
    let releaseGuest;
    const guestGate = new Promise((resolve) => { releaseGuest = resolve; });
    const guestHandler = async (route) => { await guestGate; await route.continue().catch(() => {}); };
    await page.route(guestWithdrawUrl, guestHandler);
    try {
        const started = page.waitForRequest(guestWithdrawUrl);
        await page.evaluate(() => {
            const link = document.createElement('a');
            link.href = '/wallet/withdraw';
            link.textContent = 'Rút tiền';
            document.getElementById('main-content').append(link);
            link.click();
        });
        await started;
        await expect(page.locator('main [data-page-skeleton="login"]')).toBeVisible();
        await expect(page.locator('main [data-page-skeleton="wallet-withdraw"]')).toHaveCount(0);
        releaseGuest();
        await expect(page).toHaveURL(/\/login$/);
    } finally {
        releaseGuest();
        await page.unroute(guestWithdrawUrl, guestHandler);
    }

    // Authenticated member: test all 4 customer account sub-routes via SPA (order-independent).
    await page.context().clearCookies();
    await signIn(page, testInfo.project.name);
    await page.goto('/wallet');
    await page.evaluate(() => { window.subRouteMarker = true; });
    const withdrawUrl = new URL('/wallet/withdraw', page.url()).href;
    let releaseWithdraw;
    const withdrawGate = new Promise((resolve) => { releaseWithdraw = resolve; });
    const withdrawHandler = async (route) => { await withdrawGate; await route.continue().catch(() => {}); };
    await page.route(withdrawUrl, withdrawHandler);
    try {
        const started = page.waitForRequest(withdrawUrl);
        await page.locator('[data-wallet-root]').getByRole('link', { name: 'Rút tiền', exact: true }).click();
        await started;
        const shell = page.locator('main [data-page-skeleton="wallet-withdraw"]');
        await expect(shell).toBeVisible();
        await expect(page.locator('#main-content')).toHaveAttribute('aria-busy', 'true');
        releaseWithdraw();
        await expect(shell).toHaveCount(0);
        await expect(page).toHaveURL(/\/wallet\/withdraw$/);
        await expect(page.locator('[data-withdrawal]')).toBeVisible();
        await expect(page.getByRole('heading', { name: 'Tóm tắt lệnh rút' })).toBeVisible();
        expect(await page.evaluate(() => window.subRouteMarker)).toBe(true);
    } finally {
        releaseWithdraw();
        await page.unroute(withdrawUrl, withdrawHandler);
    }

    await chooseNavigation(page, 'Đơn hàng');
    await expect(page.locator('.sp-orders-board')).toBeVisible();
    expect(await page.evaluate(() => window.subRouteMarker)).toBe(true);

    const orderDetailUrl = new URL('/orders/detail?order_id=ORD-001', page.url()).href;
    let releaseOrder;
    const orderGate = new Promise((resolve) => { releaseOrder = resolve; });
    const orderHandler = async (route) => { await orderGate; await route.continue().catch(() => {}); };
    await page.route(orderDetailUrl, orderHandler);
    try {
        const started = page.waitForRequest(orderDetailUrl);
        await page.evaluate((href) => {
            const link = document.createElement('a');
            link.href = href;
            link.textContent = 'Chi tiết đơn ORD-001';
            document.getElementById('main-content').append(link);
            link.click();
        }, orderDetailUrl);
        await started;
        const shell = page.locator('main [data-page-skeleton="order-detail"]');
        await expect(shell).toBeVisible();
        await expect(page.locator('#main-content')).toHaveAttribute('aria-busy', 'true');
        releaseOrder();
        await expect(shell).toHaveCount(0);
        await expect(page).toHaveURL(/\/orders\/detail\?order_id=ORD-001$/);
        await expect(page.locator('main .order-detail-content')).toContainText('#ORD-001');
        await expect(page.locator('main .order-detail-item')).toHaveCount(2);
        expect(await page.evaluate(() => window.subRouteMarker)).toBe(true);
    } finally {
        releaseOrder();
        await page.unroute(orderDetailUrl, orderHandler);
    }

    // Test /wallet/withdrawals/{id} and /wallet/transactions/{id} bespoke skeletons & partial-fragment SPA shell.
    const detailCases = [
        {
            path: '/wallet/withdrawals/991',
            variant: 'wallet-withdrawal-detail',
            body: '<div class="wallet-detail-content order-detail-content" data-detail-heading="Chi tiết yêu cầu rút tiền"><div class="order-detail-id"><div><p class="field-hint">Mã lệnh rút</p><strong>WD-TEST-991</strong></div></div><dl class="order-detail-values"><div><dt>Số tài khoản</dt><dd><span class="wallet-account-reveal"><span data-wallet-masked>•••• 1234</span><span data-wallet-unmasked hidden>123400001234</span><button type="button" class="btn btn-ghost btn-sm" data-wallet-reveal aria-expanded="false">Hiện</button></span></dd></div></dl></div>',
            expectedText: 'WD-TEST-991',
            checkReveal: true,
        },
        {
            path: '/wallet/transactions/992',
            variant: 'wallet-transaction-detail',
            body: '<div class="wallet-detail-content order-detail-content" data-detail-heading="Chi tiết giao dịch"><div><h3 class="section-title">Cộng tiền hoàn</h3><p class="field-hint">ORD-001</p></div><section class="order-detail-item"><h3>Ví khả dụng</h3><dl class="order-detail-values"><div><dt>Số tiền</dt><dd class="order-positive">+14.000đ</dd></div></dl></section></div>',
            expectedText: 'Cộng tiền hoàn',
            checkReveal: false,
        },
    ];

    for (const item of detailCases) {
        const url = new URL(item.path, page.url()).href;
        let release;
        const gate = new Promise((resolve) => { release = resolve; });
        const handler = async (route) => {
            await gate;
            await route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: item.body });
        };
        await page.route(url, handler);
        try {
            const started = page.waitForRequest(url);
            await page.evaluate((href) => {
                const link = document.createElement('a');
                link.href = href;
                link.textContent = 'Mở chi tiết';
                document.getElementById('main-content').append(link);
                link.click();
            }, item.path);
            await started;
            const shell = page.locator('main [data-page-skeleton="' + item.variant + '"]');
            await expect(shell).toBeVisible();
            await expect(page.locator('#main-content')).toHaveAttribute('aria-busy', 'true');
            release();
            await expect(shell).toHaveCount(0);
            await expect(page).toHaveURL(new RegExp(item.path.replaceAll('/', '\\/') + '$'));
            await expect(page.locator('main [data-wallet-detail-page]')).toContainText(item.expectedText);
            await expect(page.locator('main h1')).toBeVisible();
            expect(await page.evaluate(() => window.subRouteMarker)).toBe(true);
            if (item.checkReveal) {
                const revealBtn = page.locator('main [data-wallet-reveal]');
                await revealBtn.click();
                await expect(page.locator('main [data-wallet-unmasked]')).toBeVisible();
                await expect(revealBtn).toHaveAttribute('aria-expanded', 'true');
            }
        } finally {
            release();
            await page.unroute(url, handler);
        }
    }
});

test('registration accepts an empty optional referral code', async ({ page }, testInfo) => {
    let posted = '';
    await page.route('**/register', async route => {
        if (route.request().method() === 'POST') {
            posted = route.request().postData() || '';
            return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ url: '/' }) });
        }
        const response = await route.fetch();
        const body = await response.text();
        const referral = '<div class="form-field auth-field" data-auth-field="referral_code">'
            + '<label for="register_referral_code">Mã mời từ bạn bè</label>'
            + '<input id="register_referral_code" name="referral_code" type="text" maxlength="16" autocomplete="off" class="field-input" aria-describedby="register_referral_code_error register_referral_code_hint">'
            + '<p id="register_referral_code_error" data-auth-error class="auth-field-error" role="alert" hidden></p>'
            + '<p id="register_referral_code_hint" class="field-hint">Để trống nếu bạn đăng ký trực tiếp.</p></div>';
        await route.fulfill({
            status: response.status(),
            headers: response.headers(),
            body: body.replace('<div class="auth-field auth-terms-box"', referral + '<div class="auth-field auth-terms-box"'),
        });
    });
    await page.goto('/register');
    const main = page.locator('#main-content');
    const referral = main.getByLabel('Mã mời từ bạn bè', { exact: true });
    await referral.focus();
    await main.getByLabel('Tên hiển thị', { exact: true }).focus();
    await expect(referral).toHaveAttribute('aria-invalid', 'false');
    await expect(page.locator('#register_referral_code_error')).toBeHidden();
    await main.getByLabel('Tên hiển thị', { exact: true }).fill('Referral optional');
    await main.getByLabel('Email', { exact: true }).fill(`browser-ref-${testInfo.project.name}@example.test`);
    await main.getByLabel('Mật khẩu', { exact: true }).fill('A long passphrase for browsers 42');
    await main.getByLabel('Xác nhận mật khẩu', { exact: true }).fill('A long passphrase for browsers 42');
    await main.locator('input[name="accept_terms"]').check();
    const postedRequest = page.waitForRequest(request => request.method() === 'POST' && request.url().endsWith('/register'));
    await main.locator('[data-auth-form] button[type="submit"]').click();
    await postedRequest;
    expect(posted).toContain('referral_code');
    await expect(page).toHaveURL(/\/$/);
});

test('soft navigation to a missing page shows a Vietnamese not-found state', async ({ page }) => {
    await page.goto('/');
    await page.evaluate(() => {
        const link = document.createElement('a');
        link.href = '/huong-dan/khong-ton-tai';
        link.id = 'missing-page-link';
        link.textContent = 'Trang không tồn tại';
        document.body.append(link);
        link.click();
    });
    await expect(page).toHaveURL(/\/huong-dan\/khong-ton-tai$/);
    const main = page.locator('#main-content');
    await expect(main.getByRole('heading', { name: 'Không tìm thấy trang' })).toBeVisible();
    await expect(main.getByRole('link', { name: 'Về trang chủ' })).toBeVisible();
    await expect(main.getByRole('link', { name: 'Tìm voucher' })).toBeVisible();
    await expect(main).not.toContainText('Kiểm tra kết nối mạng');
});

test('password-only member reauthenticates with current password to manage bank details', async ({ page }, testInfo) => {
    await signIn(page, testInfo.project.name);
    await page.goto('/profile?section=bank');
    const workspace = page.locator('[data-profile-region]');
    await expect(workspace.locator('.settings-bank-preview')).toContainText('Vietcombank (VCB)');
    await expect(workspace.getByRole('button', { name: bankEditButtonName })).toHaveCount(0);
    const field = workspace.locator('input[name="current_password"]').first();
    await expect(field).toBeVisible();
    await field.fill('wrong-password');
    await field.locator('xpath=ancestor::form').getByRole('button', { name: /Xác minh/ }).click();
    await expect(workspace.getByText('Mật khẩu hiện tại không chính xác.')).toBeVisible();
    await field.fill('browser-fixture-123');
    await field.locator('xpath=ancestor::form').getByRole('button', { name: /Xác minh/ }).click();
    await expect(workspace.getByRole('button', { name: 'Thay đổi tài khoản' })).toBeVisible();
    await workspace.getByRole('button', { name: 'Thay đổi tài khoản' }).click();
    await expect(workspace.getByLabel('Số tài khoản', { exact: true })).toBeVisible();
});

test('bank edit form closes from its close and cancel controls', async ({ page }, testInfo) => {
    await signIn(page, testInfo.project.name);
    await page.goto('/profile?section=bank');
    const workspace = page.locator('[data-profile-region]');
    await authorizeBankSection(page, workspace);
    await workspace.getByRole('button', { name: 'Thay đổi tài khoản' }).click();
    await expect(workspace.getByLabel('Số tài khoản', { exact: true })).toBeVisible();
    await workspace.getByRole('link', { name: 'Đóng', exact: true }).click();
    await expect(workspace.getByLabel('Số tài khoản', { exact: true })).toHaveCount(0);
    await expect(workspace.getByRole('button', { name: 'Thay đổi tài khoản' })).toBeVisible();
    await workspace.getByRole('button', { name: 'Thay đổi tài khoản' }).click();
    await workspace.getByLabel('Số tài khoản', { exact: true }).fill('999988887777');
    await workspace.getByRole('button', { name: 'Hủy thay đổi' }).click();
    await expect(workspace.getByLabel('Số tài khoản', { exact: true })).toHaveCount(0);
    await expect(workspace.getByRole('button', { name: 'Thay đổi tài khoản' })).toBeVisible();
});

test('order detail follows login redirect when the session expires', async ({ page, context }, testInfo) => {
    await signIn(page, testInfo.project.name);
    await page.goto('/orders');
    await context.clearCookies();
    await page.locator('[data-order-root] [data-order-id]').first().locator('[data-order-detail]').click();
    await expect(page).toHaveURL(/\/login$/);
});

test('growth chunk failure shows reload fallback, QR link and VIP feedback', async ({ page }) => {
    const extra = '<div data-growth-page="referrals">'
        + '<button type="button" data-vip-checkout-open>Chọn gói VIP</button>'
        + '<div data-qr-value="https://example.test/r/ABCD"><span>Đang tạo QR...</span></div>'
        + '<button type="button" data-web-share data-share-url="https://example.test/r/ABCD" data-share-text="Mời bạn">Chia sẻ</button>'
        + '</div>';
    await page.route(url => new URL(url).pathname === '/', async route => {
        const response = await route.fetch();
        const body = await response.text();
        await route.fulfill({ response, body: body.replace('</main>', extra + '</main>') });
    });
    await page.route(/\/assets\/growth-[^/]+\.js$/, route => route.abort());
    await page.goto('/');
    const growth = page.locator('[data-growth-page]');
    await expect(growth.locator('[data-growth-load-error]')).toContainText('Không tải được tính năng ưu đãi');
    await expect(growth.locator('[data-growth-load-error] a')).toHaveText('Tải lại trang');
    await expect(growth.locator('[data-qr-value]')).toContainText('Không tạo được mã QR');
    await expect(growth.locator('[data-qr-value] a')).toHaveAttribute('href', 'https://example.test/r/ABCD');
    await growth.getByRole('button', { name: 'Chọn gói VIP' }).click();
    await expect(page.locator('#toast-root')).toContainText('Không tải được bảng thanh toán VIP');
});
