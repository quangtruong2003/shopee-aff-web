import { expect, test } from '@playwright/test';
import { ORIGIN, createV2AuthState, waitRuntime } from './admin-v2-helpers.mjs';

// Read-only test of the compact member-edit context. No form or wallet action
// is submitted and all possible application writes are blocked by the route.
test('mobile member edit exposes read-only context and three stacked identity fields in the first fold', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Exercise the exact 390px viewport explicitly.');
    const auth = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE
        ? { statePath: process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE, cleanup() {} }
        : await createV2AuthState(browser);
    const context = await browser.newContext({
        storageState: auth.statePath,
        viewport: { width: 390, height: 844 },
        isMobile: true,
        hasTouch: true,
        locale: 'vi-VN',
        colorScheme: 'dark',
    });
    const blocked = [];
    try {
        await context.route('**/*', async route => {
            const request = route.request();
            const url = new URL(request.url());
            if (url.origin !== ORIGIN && url.origin !== ORIGIN.replace('localhost', '127.0.0.1')) return route.abort();
            if (request.method() === 'POST') {
                if (!url.pathname.includes('livewire')) return route.abort();
                const payload = request.postDataJSON();
                const methods = (payload.components || []).flatMap(component => (component.calls || []).map(call => call.method));
                const updates = (payload.components || []).flatMap(component => Object.keys(component.updates || {}));
                if (updates.length || methods.some(method => !['__lazyLoad', '$commit'].includes(method))) {
                    blocked.push({ methods, updates });
                    return route.abort();
                }
            } else if (!['GET', 'HEAD', 'OPTIONS'].includes(request.method())) {
                return route.abort();
            }
            return route.continue();
        });
        const page = await context.newPage();
        await page.goto(`${ORIGIN}/admin/users/3/edit`, { waitUntil: 'domcontentloaded' });
        await waitRuntime(page);
        await page.evaluate(() => document.fonts.ready);
        await expect(page.getByLabel(/Họ tên/)).toBeVisible();
        const form = page.locator('main form.fi-sc-form');
        const fields = form.locator('input:not([type=hidden]), select, textarea, [role=switch]').filter({ visible: true });
        await expect(fields).toHaveCount(11);

        const firstThree = await page.evaluate(() => ['name', 'email', 'telegram_id'].map(key => {
            const input = document.getElementById('form.' + key);
            const label = input?.labels?.[0];
            const wrapper = input?.closest('.fi-input-wrp');
            if (!input || !label || !wrapper) return null;
            const visible = element => {
                const r = element.getBoundingClientRect();
                return element.checkVisibility() && r.top >= 0 && r.bottom <= window.innerHeight;
            };
            return {
                firstFold: visible(label) && visible(wrapper),
                stacked: label.getBoundingClientRect().bottom <= wrapper.getBoundingClientRect().top + 1,
                font: window.getComputedStyle(input).fontSize,
                touch: wrapper.getBoundingClientRect().height >= 44 - .1,
            };
        }));
        expect(firstThree).toEqual(Array.from({ length: 3 }, () => ({ firstFold: true, stacked: true, font: '14px', touch: true })));

        const wallet = form.locator('section.fi-section').filter({ has: page.getByRole('heading', { name: 'Số dư ví hiện tại', exact: true }) });
        const bank = form.locator('section.fi-section').filter({ has: page.getByRole('heading', { name: 'Thông tin ngân hàng thụ hưởng (VietQR)', exact: true }) });
        await expect(wallet.locator('.fi-in-entry')).toHaveCount(2);
        await expect(bank.locator('.fi-in-entry')).toHaveCount(3);
        await expect(wallet).toContainText('Ví Chờ duyệt');
        await expect(wallet).toContainText('Ví Khả dụng');
        await expect(bank).toContainText('Vietcombank (VCB)');
        await expect(bank).toContainText('123400001234');
        await expect(bank).toContainText('NGUYEN VAN AN');
        await expect(wallet).toContainText('Điều chỉnh phải kèm lý do');
        await expect(bank).toContainText('chỉ xem để đối soát chuyển khoản');
        const walletValues = wallet.locator('.fi-in-entry');
        const adjust = wallet.getByRole('button', { name: 'Điều chỉnh ví', exact: true });
        const [lastValue, adjustBox, bankBox] = await Promise.all([walletValues.last().boundingBox(), adjust.boundingBox(), bank.boundingBox()]);
        expect(adjustBox.height).toBeGreaterThanOrEqual(44 - .1);
        expect(adjustBox.y).toBeGreaterThanOrEqual(lastValue.y + lastValue.height - 1);
        expect(adjustBox.y + adjustBox.height).toBeLessThanOrEqual(bankBox.y + 1);
        expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);
        expect(blocked).toEqual([]);
    } finally {
        await context.close();
        auth.cleanup();
    }
});

test('large text grows the wallet action without shrinking or stacking the editable inputs differently', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Exercise the exact 320px large-text viewport explicitly.');
    const auth = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE
        ? { statePath: process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE, cleanup() {} }
        : await createV2AuthState(browser);
    const context = await browser.newContext({
        storageState: auth.statePath,
        viewport: { width: 320, height: 844 },
        isMobile: true,
        hasTouch: true,
        locale: 'vi-VN',
        colorScheme: 'dark',
    });
    const blocked = [];
    try {
        await context.addInitScript(() => {
            const prefix = 'shopeeAdminPrefs:v1:admin:';
            const key = Object.keys(localStorage).find(item => item.startsWith(prefix)) ?? prefix + '1';
            const settings = JSON.parse(localStorage.getItem(key) || '{}');
            settings.prefs = { ...(settings.prefs || {}), fontSize: 20, density: 'loose', mode: 'dark' };
            localStorage.setItem(key, JSON.stringify(settings));
        });
        await context.route('**/*', async route => {
            const request = route.request();
            const url = new URL(request.url());
            if (url.origin !== ORIGIN && url.origin !== ORIGIN.replace('localhost', '127.0.0.1')) return route.abort();
            if (request.method() === 'POST') {
                if (!url.pathname.includes('livewire')) return route.abort();
                const payload = request.postDataJSON();
                const methods = (payload.components || []).flatMap(component => (component.calls || []).map(call => call.method));
                const updates = (payload.components || []).flatMap(component => Object.keys(component.updates || {}));
                if (updates.length || methods.some(method => !['__lazyLoad', '$commit'].includes(method))) {
                    blocked.push({ methods, updates });
                    return route.abort();
                }
            } else if (!['GET', 'HEAD', 'OPTIONS'].includes(request.method())) {
                return route.abort();
            }
            return route.continue();
        });
        const page = await context.newPage();
        await page.goto(ORIGIN + '/admin/users/3/edit', { waitUntil: 'domcontentloaded' });
        await waitRuntime(page);
        await page.evaluate(() => document.fonts.ready);
        const form = page.locator('main form.fi-sc-form');
        const wallet = form.locator('section.fi-section').filter({ has: page.getByRole('heading', { name: 'Số dư ví hiện tại', exact: true }) });
        const bank = form.locator('section.fi-section').filter({ has: page.getByRole('heading', { name: 'Thông tin ngân hàng thụ hưởng (VietQR)', exact: true }) });
        const adjust = wallet.getByRole('button', { name: 'Điều chỉnh ví', exact: true });
        await expect(adjust).toBeVisible();
        await expect(page.locator('html')).toHaveCSS('font-size', '20px');
        await expect(page.locator('html')).toHaveAttribute('data-density', 'loose');

        const { height, width, hits } = await adjust.evaluate(button => {
            const rect = button.getBoundingClientRect();
            const positions = [.1, .5, .9];
            const hits = positions.flatMap(x => positions.map(y => button.contains(document.elementFromPoint(rect.left + x * rect.width, rect.top + y * rect.height))));
            return { height: rect.height, width: rect.width, hits };
        });
        expect(height, 'wallet action height follows the 20px text preference').toBeGreaterThanOrEqual(55 - .1);
        expect(width).toBeGreaterThanOrEqual(55 - .1);
        expect(hits).toEqual(Array(9).fill(true));

        await expect(form.locator('input:not([type=hidden]), select, textarea, [role=switch]').filter({ visible: true })).toHaveCount(11);
        const identity = await page.evaluate(() => ['name', 'email', 'telegram_id'].map(key => {
            const input = document.getElementById('form.' + key);
            const label = input?.labels?.[0];
            const wrapper = input?.closest('.fi-input-wrp');
            if (!input || !label || !wrapper) return null;
            return {
                font: window.getComputedStyle(input).fontSize,
                touch: wrapper.getBoundingClientRect().height >= 55 - .1,
                stacked: label.getBoundingClientRect().bottom <= wrapper.getBoundingClientRect().top + 1,
            };
        }));
        expect(identity).toEqual(Array.from({ length: 3 }, () => ({ font: '20px', touch: true, stacked: true })));
        await expect(wallet.locator('.fi-in-entry')).toHaveCount(2);
        await expect(bank.locator('.fi-in-entry')).toHaveCount(3);
        await expect(wallet).toContainText('Điều chỉnh phải kèm lý do');
        await expect(bank).toContainText('chỉ xem để đối soát chuyển khoản');
        await expect(bank).toContainText('Vietcombank (VCB)');
        await expect(bank).toContainText('123400001234');
        await expect(bank).toContainText('NGUYEN VAN AN');
        expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);
        expect(blocked).toEqual([]);
    } finally {
        await context.close();
        auth.cleanup();
    }
});
