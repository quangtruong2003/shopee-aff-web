import { expect, test } from '@playwright/test';
import { ORIGIN, createV2AuthState, gotoAdmin } from './admin-v2-helpers.mjs';

const profiles = [
    { name: 'desktop', width: 1440, height: 900, fontSize: 15, mobile: false },
    { name: 'mobile', width: 390, height: 844, fontSize: 15, mobile: true },
    { name: 'stress', width: 320, height: 720, fontSize: 20, mobile: true },
];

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
        const settings = JSON.parse(localStorage.getItem(key) || '{}');
        settings.prefs = { ...settings.prefs, fontSize, density: fontSize === 20 ? 'loose' : 'standard', mode: mobile ? 'dark' : 'light' };
        localStorage.setItem(key, JSON.stringify(settings));
    }, profile);
    await context.route('**/*', async route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.origin !== ORIGIN) return route.abort();
        if (request.method() === 'POST' && url.pathname.includes('livewire')) {
            const components = request.postDataJSON().components || [];
            const writes = components.some(component => Object.keys(component.updates || {}).length ||
                (component.calls || []).some(call => !['__lazyLoad', '$commit', 'mountAction', 'unmountAction'].includes(call.method)));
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

async function touchGeometry(control) {
    await control.scrollIntoViewIfNeeded();
    return control.evaluate(button => {
        const r = button.getBoundingClientRect();
        const hits = [.1, .5, .9].flatMap(x => [.1, .5, .9].map(y =>
            button.contains(document.elementFromPoint(r.x + x * r.width, r.y + y * r.height))));
        return { width: r.width, height: r.height, hits };
    });
}

async function auditTouch(control, target, message) {
    const actual = await touchGeometry(control);
    expect.soft(actual.width, message).toBeGreaterThanOrEqual(target - .1);
    expect.soft(actual.height, message).toBeGreaterThanOrEqual(target - .1);
    expect.soft(actual.hits, message).toEqual(Array(9).fill(true));
}

async function fieldGeometry(modal) {
    return modal.locator('input:not([type=hidden]):visible,select:visible,textarea:visible').evaluateAll(fields => fields.map(field => {
        const label = field.labels?.[0];
        const wrapper = field.closest('.fi-input-wrp') || field;
        const rect = wrapper.getBoundingClientRect();
        const style = window.getComputedStyle(field);
        const placeholder = window.getComputedStyle(field, '::placeholder');
        const canvas = document.createElement('canvas').getContext('2d');
        canvas.font = placeholder.font;
        const ink = canvas.measureText(field.placeholder || '').width + Math.max((field.placeholder || '').length - 1, 0) * (parseFloat(placeholder.letterSpacing) || 0);
        const available = field.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
        return { label: label?.innerText.trim(), required: field.required, font: style.fontSize,
            height: rect.height, tag: field.tagName, stacked: label?.getBoundingClientRect().bottom <= rect.top + 2, placeholderFits: ink <= available + .5 };
    }));
}

test('legal documents prioritize title and publication status, preserve native content and keep draft editor controls reachable', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Exact three viewports are exercised explicitly.');
    test.setTimeout(150_000);
    const auth = await createV2AuthState(browser);
    try {
        for (const profile of profiles) {
            const { context, page, blocked } = await isolatedContext(browser, auth.statePath, profile);
            try {
                await gotoAdmin(page, '/admin/legal-documents');
                await page.evaluate(() => document.fonts.ready);
                await expect(page.locator('html')).toHaveCSS('font-size', profile.fontSize + 'px');
                const row = page.locator('main .fi-ta-row').filter({ hasText: 'Điều khoản sử dụng' }).first();
                await expect(row).toBeVisible();
                expect.soft(await row.locator(':scope > .fi-ta-cell').first().getAttribute('class'), profile.name).toContain('fi-ta-cell-title');
                await expect.soft(row, profile.name).toContainText('Đã xuất bản');
                await expect(row.getByRole('button', { name: 'Chỉnh sửa', exact: true })).toHaveCount(0);
                await expect(row.getByRole('button', { name: /Xuất bản/ })).toHaveCount(0);
                const view = row.getByRole('button', { name: 'Xem nội dung', exact: true });
                await view.click();
                const modal = page.locator('.fi-modal-window:visible').last();
                await expect(modal).toBeVisible();
                await expect.soft(modal.locator('h2'), profile.name).toHaveText('Xem tài liệu');
                await expect(modal).toContainText('Điều khoản sử dụng');
                await expect(modal).toContainText('1. Đơn vị vận hành và phạm vi');
                const body = modal.locator('.fi-in-entry').filter({ hasText: 'Dịch vụ Mua Sắm Hoàn Tiền tại' }).last();
                await expect(body).toBeVisible();
                if (profile.mobile) {
                    const box = await body.boundingBox();
                    const footer = await modal.locator('.fi-modal-footer').boundingBox();
                    expect.soft(box.y, profile.name + ' first paragraph not hidden by sticky footer').toBeLessThan(footer.y - 15);
                    await auditTouch(modal.locator('.fi-modal-footer').getByRole('button', { name: 'Đóng', exact: true }), profile.fontSize === 20 ? 55 : 44, profile.name + ' close view');
                }
                await page.keyboard.press('Escape');
                await expect(modal).toBeHidden();
                await expect(view).toBeFocused({ timeout: 5_000 });

                const create = page.getByRole('button', { name: /Tạo (?:bản nháp|mới Tài liệu pháp lý)/i });
                await expect(create).toBeVisible();
                await create.click();
                await expect(modal).toBeVisible();
                await expect.soft(modal.locator('h2')).toHaveText('Tạo bản nháp');
                await expect(modal).toContainText('Định dạng số phiên bản (VD: 1.0, 1.2.1).');
                await expect(modal).toContainText('Chia văn bản thành từng mục rõ ràng để hiển thị mục lục tự động trên trang công khai.');
                await page.evaluate(() => document.activeElement?.blur());
                const fields = await fieldGeometry(modal);
                expect(fields).toHaveLength(5);
                expect(fields.every(field => field.required)).toBe(true);
                expect.soft(fields.every(field => field.placeholderFits), profile.name + ' placeholder ink').toBe(true);
                expect(fields.every(field => field.stacked)).toBe(true);
                if (profile.mobile) {
                    const target = profile.fontSize === 20 ? 55 : 44;
                    expect(fields.filter(field => field.tag !== 'TEXTAREA').every(field => field.font === (profile.fontSize === 20 ? '20px' : '14px') && field.height >= target - .1)).toBe(true);
                    const footer = modal.locator('.fi-modal-footer');
                    const submit = footer.getByRole('button', { name: 'Tạo', exact: true });
                    const box = await submit.boundingBox();
                    expect.soft(box.y + box.height, profile.name + ' create footer visible').toBeLessThanOrEqual(profile.height);
                    await auditTouch(modal.getByRole('button', { name: 'Thêm mục nội dung', exact: true }), target, profile.name + ' add section');
                    await auditTouch(modal.locator('.fi-modal-close-btn'), target, profile.name + ' close editor');
                    await auditTouch(footer.getByRole('button', { name: /Hủy|Huỷ/ }), target, profile.name + ' cancel editor');
                }
                await page.keyboard.press('Escape');
                await expect(modal).toBeHidden();
                await expect(create).toBeFocused({ timeout: 5_000 });
                expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);
                expect(blocked).toEqual([]);
            } finally {
                await context.close();
            }
        }
    } finally {
        auth.cleanup();
    }
});
