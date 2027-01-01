import { expect, test } from '@playwright/test';
import { ORIGIN, createV2AuthState, gotoAdmin } from './admin-v2-helpers.mjs';

const edit = '/admin/affiliate-accounts/1/edit';
const create = '/admin/affiliate-accounts/create';
const profiles = [
    { name: 'desktop', width: 1440, height: 900, fontSize: 15, mobile: false },
    { name: 'mobile', width: 390, height: 844, fontSize: 15, mobile: true },
    { name: 'stress', width: 320, height: 720, fontSize: 20, mobile: true },
];
const fields = ['name', 'affiliate_id', 'default_sub1', 'default_sub2', 'default_sub3'];

async function isolatedContext(browser, statePath, profile) {
    const context = await browser.newContext({
        storageState: statePath,
        viewport: { width: profile.width, height: profile.height },
        isMobile: profile.mobile,
        hasTouch: profile.mobile,
        deviceScaleFactor: 1,
        locale: 'vi-VN',
        colorScheme: profile.mobile ? 'dark' : 'light',
    });
    const blocked = [];
    await context.addInitScript(({ fontSize, mobile }) => {
        const prefix = 'shopeeAdminPrefs:v1:admin:';
        const key = Object.keys(localStorage).find(item => item.startsWith(prefix)) ?? prefix + '1';
        const saved = JSON.parse(localStorage.getItem(key) || '{}');
        saved.prefs = { ...saved.prefs, fontSize, density: fontSize === 20 ? 'loose' : 'standard', mode: mobile ? 'dark' : 'light' };
        localStorage.setItem(key, JSON.stringify(saved));
    }, profile);
    await context.route('**/*', async route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.origin !== ORIGIN) return route.abort();
        if (request.method() === 'POST' && url.pathname.includes('livewire')) {
            const components = request.postDataJSON().components || [];
            const writes = components.some(component => Object.keys(component.updates || {}).length ||
                (component.calls || []).some(call => !['__lazyLoad', '$commit'].includes(call.method)));
            if (writes) {
                blocked.push(url.pathname);
                return route.abort();
            }
        } else if (!['GET', 'HEAD', 'OPTIONS'].includes(request.method())) {
            blocked.push(url.pathname);
            return route.abort();
        }
        return route.continue();
    });
    return { context, page: await context.newPage(), blocked };
}

async function fieldGeometry(page) {
    return page.evaluate(ids => ids.map(id => {
        const field = document.getElementById('form.' + id);
        const label = field?.labels?.[0];
        const wrapper = field?.closest('.fi-input-wrp');
        if (!field || !label || !wrapper) return null;
        const r = wrapper.getBoundingClientRect();
        const l = label.getBoundingClientRect();
        const style = window.getComputedStyle(field);
        const placeholder = window.getComputedStyle(field, '::placeholder');
        const canvas = document.createElement('canvas').getContext('2d');
        canvas.font = placeholder.font;
        const ink = canvas.measureText(field.placeholder).width + Math.max(field.placeholder.length - 1, 0) * (parseFloat(placeholder.letterSpacing) || 0);
        const available = field.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
        return {
            id, label: label.innerText.trim(), required: field.required, value: field.value,
            rect: { x: r.x, y: r.y, width: r.width, height: r.height },
            font: style.fontSize, stacked: l.bottom <= r.top + 1,
            firstFold: l.top >= 0 && r.bottom <= window.innerHeight,
            placeholder: field.placeholder, placeholderFits: ink <= available + .5,
        };
    }), fields);
}

async function touchGeometry(element) {
    await element.scrollIntoViewIfNeeded();
    return element.evaluate(el => {
        const r = el.getBoundingClientRect();
        const hits = [.1, .5, .9].flatMap(x => [.1, .5, .9].map(y =>
            el.contains(document.elementFromPoint(r.x + x * r.width, r.y + y * r.height))));
        return { width: r.width, height: r.height, hits };
    });
}

test('affiliate edit shows the real required account first and preserves the detached optional tracking controls', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Exact three viewports are exercised explicitly.');
    test.setTimeout(150_000);
    const auth = await createV2AuthState(browser);
    try {
        for (const profile of profiles) {
            const { context, page, blocked } = await isolatedContext(browser, auth.statePath, profile);
            try {
                await gotoAdmin(page, edit);
                await page.evaluate(() => document.fonts.ready);
                await expect(page.locator('html')).toHaveCSS('font-size', profile.fontSize + 'px');
                const form = page.locator('main form.fi-sc-form');
                const credentials = form.locator('section.fi-section').filter({ hasText: 'Thông tin tài khoản Shopee Affiliate' });
                const tracking = form.locator('section.fi-section').filter({ hasText: 'Nhãn theo dõi mặc định (Sub ID)' });
                await expect(credentials).toContainText('Sai hoặc thiếu ID sẽ không ghi nhận hoa hồng.');
                await expect(credentials).toContainText('Bật tài khoản này sẽ tự tắt các tài khoản Affiliate khác.');
                await expect(tracking).toContainText('không dùng dấu -.');
                await expect(tracking).toContainText('messenger, threads, facebook, instagram, zalo, tiktok hoặc youtube.');
                await expect(form.locator('input[autocomplete=current-password]:visible')).toHaveCount(0);
                const geometry = await fieldGeometry(page);
                expect(geometry.map(field => field?.id)).toEqual(fields);
                expect(geometry.map(field => field.required)).toEqual([true, true, false, false, false]);
                expect(geometry[0].value).toBe('Browser fixture');
                expect(geometry[1].value).toBe('17335480149');
                expect.soft(geometry[2].placeholder, profile.name).toBe('Tự động');
                expect.soft(geometry[2].placeholderFits, profile.name).toBe(true);
                expect(geometry.every(field => field.stacked)).toBe(true);

                const primaryBox = await credentials.boundingBox();
                const trackingBox = await tracking.boundingBox();
                if (!profile.mobile) {
                    expect.soft(trackingBox.x, 'optional tracking starts in the same full-width column').toBeCloseTo(primaryBox.x, 0);
                    expect.soft(trackingBox.width).toBeCloseTo(primaryBox.width, 0);
                    expect.soft(trackingBox.y).toBeGreaterThanOrEqual(primaryBox.y + primaryBox.height - .1);
                    const toggle = form.getByRole('switch');
                    const toggleBox = await toggle.boundingBox();
                    expect.soft(toggleBox.y, 'native default-account switch shares the identity control row').toBeCloseTo(geometry[0].rect.y, 0);
                    expect.soft(geometry.every(field => field.firstFold)).toBe(true);
                } else {
                    const target = profile.fontSize === 20 ? 55 : 44;
                    expect(geometry.every(field => field.font === (profile.fontSize === 20 ? '20px' : '14px') && field.rect.height >= target - .1)).toBe(true);
                    if (profile.name === 'mobile') expect.soft(geometry.slice(0, 3).every(field => field.firstFold)).toBe(true);
                    for (const control of [
                        form.getByRole('switch'),
                        page.getByRole('button', { name: 'Tùy chọn tài khoản', exact: true }),
                        page.getByRole('button', { name: 'Lưu thay đổi', exact: true }),
                        page.getByRole('button', { name: 'Hủy thao tác', exact: true }),
                    ]) {
                        const touch = await touchGeometry(control);
                        expect.soft(touch.height).toBeGreaterThanOrEqual(target - .1);
                        expect(touch.width).toBeGreaterThanOrEqual(target - .1);
                        expect(touch.hits).toEqual(Array(9).fill(true));
                    }
                }
                const menu = page.getByRole('button', { name: 'Tùy chọn tài khoản', exact: true });
                await menu.scrollIntoViewIfNeeded();
                await menu.click();
                const panel = page.locator('.fi-dropdown-panel:visible').first();
                await expect(panel.getByText('Xóa', { exact: true })).toBeVisible();
                await page.keyboard.press('Escape');
                await expect(panel).toBeHidden();
                expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);
                expect(blocked).toEqual([]);

                if (!profile.mobile) {
                    await gotoAdmin(page, create);
                    const form = page.locator('main form.fi-sc-form');
                    const credential = form.locator('section.fi-section').filter({ hasText: 'Thông tin tài khoản Shopee Affiliate' });
                    const optional = form.locator('section.fi-section').filter({ hasText: 'Nhãn theo dõi mặc định (Sub ID)' });
                    const [credentialBox, optionalBox] = await Promise.all([credential.boundingBox(), optional.boundingBox()]);
                    expect(optionalBox.x).toBeGreaterThan(credentialBox.x);
                    expect(optionalBox.y).toBeCloseTo(credentialBox.y, 0);
                    await expect(form.locator('.admin-affiliate-edit-grid')).toHaveCount(0);
                    const sub1 = form.locator('input[id="form.default_sub1"]');
                    await expect(sub1).toBeHidden();
                    await optional.locator('.fi-section-collapse-btn').click();
                    await expect(sub1).toBeVisible();
                    await expect(sub1).toHaveAttribute('placeholder', 'Để trống: mã thành viên');
                    expect(blocked).toEqual([]);
                }
            } finally {
                await context.close();
            }
        }
    } finally {
        auth.cleanup();
    }
});
