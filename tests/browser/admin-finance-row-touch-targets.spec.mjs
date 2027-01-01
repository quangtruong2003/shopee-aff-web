import { expect, test } from '@playwright/test';
import { ORIGIN, createV2AuthState, gotoAdmin, openAdminContext } from './admin-v2-helpers.mjs';

const profiles = [
    { viewport: { width: 1440, height: 900 }, fontSize: 15, mobile: false, height: 32 },
    { viewport: { width: 390, height: 844 }, fontSize: 15, mobile: true, height: 44 },
    { viewport: { width: 320, height: 844 }, fontSize: 20, mobile: true, height: 55 },
];
const rows = [
    ['/admin/withdrawals', 'WD-FIX-003', 'Thao tác', ['Từ chối & Hoàn tiền', 'Đóng băng hoa hồng / tài khoản', 'Xem chi tiết']],
    ['/admin/referrals', 'SHOPEEV2', 'Kiểm duyệt', ['Duyệt hợp lệ', 'Từ chối gian lận', 'Đóng băng người mời']],
];
const profileContext = async (browser, authState, profile) => {
    const { context, page } = await openAdminContext(browser, {
        authState, viewport: profile.viewport, isMobile: profile.mobile, hasTouch: profile.mobile,
        colorScheme: profile.mobile ? 'dark' : 'light', reducedMotion: 'reduce',
    });
    const blocked = [];
    await context.route('**/*', route => {
        const request = route.request();
        if (new URL(request.url()).origin !== ORIGIN) return route.abort();
        if (request.method() === 'POST' && request.url().includes('/livewire')) {
            const components = request.postDataJSON().components || [];
            if (components.some(component => Object.keys(component.updates || {}).length ||
                (component.calls || []).some(call => !['__lazyLoad', '$commit'].includes(call.method)))) {
                blocked.push(request.url());
                return route.abort();
            }
        } else if (!['GET', 'HEAD', 'OPTIONS'].includes(request.method())) {
            blocked.push(request.url());
            return route.abort();
        }
        return route.continue();
    });
    await gotoAdmin(page);
    await page.evaluate(({ fontSize, mobile }) => {
        const key = window.__ADMIN_PREFS_RUNTIME.config.storageKey;
        const saved = JSON.parse(window.localStorage.getItem(key) || '{}');
        window.localStorage.setItem(key, JSON.stringify({
            ...saved, version: 1,
            prefs: { ...saved.prefs, fontSize, density: 'standard', mode: mobile ? 'dark' : 'light' },
        }));
    }, profile);
    return { context, page, blocked };
};

test('finance grouped row triggers scale with touch text while preserving the native action menu', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'The exact desktop and mobile viewports are covered explicitly.');
    test.setTimeout(180_000);
    const existing = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE;
    const auth = existing ? { statePath: existing, cleanup() {} } : await createV2AuthState(browser);
    try {
        for (const profile of profiles) {
            const { context, page, blocked } = await profileContext(browser, auth.statePath, profile);
            try {
                for (const [route, record, name, actions] of rows) {
                    await gotoAdmin(page, route);
                    const row = page.locator('main tr.fi-ta-row').filter({ hasText: record }).first();
                    await expect(row).toBeVisible();
                    const trigger = row.getByRole('button', { name, exact: true });
                    await trigger.scrollIntoViewIfNeeded();
                    const native = await trigger.evaluate(el => {
                        const r = el.getBoundingClientRect();
                        const hits = [r.left + 8, r.left + r.width / 2, r.right - 8].every(x =>
                            [r.top + 8, r.top + r.height / 2, r.bottom - 8].every(y => el.contains(document.elementFromPoint(x, y))));
                        return {
                            native: el.matches('.fi-ta-row .fi-ta-actions > .fi-dropdown > .fi-dropdown-trigger > button.fi-ac-btn-group.fi-btn'),
                            width: r.width,
                            height: r.height,
                            rootFont: window.getComputedStyle(document.documentElement).fontSize,
                            hits,
                            overflow: document.documentElement.scrollWidth - window.innerWidth,
                        };
                    });
                    expect(native.native).toBe(true);
                    expect(native.rootFont).toBe(profile.fontSize + 'px');
                    expect.soft(native.height, route + ' at ' + profile.viewport.width + 'px').toBeCloseTo(profile.height, 0);
                    expect(native.hits).toBe(true);
                    expect(native.overflow).toBeLessThanOrEqual(1);
                    const menu = trigger.locator('xpath=../..').locator('.fi-dropdown-panel').first();
                    const original = await row.innerText();
                    const originalUrl = page.url();
                    if (profile.mobile) await trigger.tap({ position: { x: native.width / 2, y: native.height - 8 } });
                    else await trigger.click();
                    await expect(menu).toBeVisible();
                    await expect(menu.locator('.fi-dropdown-list-item:visible')).toHaveText(actions);
                    await page.screenshot({ path: testInfo.outputPath(profile.viewport.width + '-' + record + '-open.png') });
                    await page.keyboard.press('Escape');
                    await expect(menu).toBeHidden();

                    await expect(trigger).toBeFocused();

                    // WebKit's physical tap does not implicitly focus a button; reproduce that
                    // exact event path in Chromium CI without altering dropdown state.
                    const main = page.locator('main.fi-main');
                    await main.focus();
                    await expect(trigger).not.toBeFocused();
                    await trigger.dispatchEvent('mousedown', { button: 0, bubbles: true });
                    await trigger.dispatchEvent('click', { button: 0, bubbles: true, detail: 1 });
                    await expect(menu).toBeVisible();
                    await expect(trigger).toBeFocused();
                    await page.keyboard.press('Escape');
                    await expect(menu).toBeHidden();
                    await expect(trigger).toBeFocused();

                    // Native click-away must still close without stealing focus
                    // from an ordinary search field outside the group.
                    await trigger.scrollIntoViewIfNeeded();
                    if (profile.mobile) await trigger.tap();
                    else await trigger.click();
                    await expect(menu).toBeVisible();
                    const search = page.locator('main input[type=search]:visible').first();
                    await search.scrollIntoViewIfNeeded();
                    if (profile.mobile) await search.tap();
                    else await search.click();
                    await expect(menu).toBeHidden();
                    await expect(search).toBeFocused();
                    await expect(trigger).not.toBeFocused();

                    // Preserve the native keyboard focus path independently of pointer behavior.
                    await trigger.focus();
                    await trigger.press('Enter');
                    await expect(menu).toBeVisible();
                    await expect(menu.locator('.fi-dropdown-list-item:visible').first()).toBeFocused();
                    await page.keyboard.press('Escape');
                    await expect(menu).toBeHidden();
                    await expect(trigger).toBeFocused();
                    expect(await row.innerText()).toBe(original);
                    await expect(page).toHaveURL(originalUrl);
                }
                await gotoAdmin(page, '/admin/cashback-orders');
                const unrelated = page.locator('main .fi-ac-btn-group.fi-btn');
                expect(await unrelated.count()).toBeGreaterThan(0);
                expect(await unrelated.evaluateAll(elements => elements.every(el => !el.hasAttribute('x-on:click.capture')))).toBe(true);
                expect(blocked).toEqual([]);
            } finally {
                await context.close();
            }
        }
    } finally {
        auth.cleanup();
    }
});

test('required referral attribution select keeps its accessible Vietnamese name, help and exact choices', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Exact mobile widths are covered explicitly.');
    test.setTimeout(120_000);
    const existing = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE;
    const auth = existing ? { statePath: existing, cleanup() {} } : await createV2AuthState(browser);
    const expected = [
        { text: 'Lần nhấn đầu tiên (ghi nhận người mời đầu tiên)', value: 'first_touch', selected: 'true' },
        { text: 'Lần nhấn gần nhất (ghi nhận người mời cuối cùng)', value: 'last_touch', selected: 'false' },
    ];
    try {
        for (const profile of profiles.filter(profile => profile.mobile)) {
            const { context, page, blocked } = await profileContext(browser, auth.statePath, profile);
            try {
                const route = '/admin/manage-settings/referral';
                await gotoAdmin(page, route);
                const combo = page.getByRole('combobox', { name: 'Chế độ ghi nhận người giới thiệu', exact: true });
                await expect(combo).toBeVisible();
                await expect(combo).toHaveAttribute('aria-required', 'true');
                const described = await combo.evaluate(el => el.getAttribute('aria-describedby').split(/\s+/).map(id =>
                    ({ id, text: document.getElementById(id)?.textContent.trim() })));
                expect(described).toEqual(expect.arrayContaining([
                    { id: 'form.referral_attribution_mode-required', text: 'Chọn một tùy chọn.' },
                    { id: 'form.referral_attribution_mode-helper-text', text: 'Quyết định người mời nào được ghi nhận khi khách bấm nhiều link mời khác nhau trước khi đăng ký.' },
                    expect.objectContaining({ text: expected[0].text }),
                ]));
                await expect(combo).toHaveText(expected[0].text);
                await combo.scrollIntoViewIfNeeded();
                await combo.tap();
                const options = page.locator('[role=option]').filter({ visible: true });
                await expect(options).toHaveCount(2);
                expect(await options.evaluateAll(elements => elements.map(el => ({
                    text: el.innerText.trim(),
                    value: el.getAttribute('data-value'),
                    selected: el.getAttribute('aria-selected'),
                })))).toEqual(expected);
                await page.keyboard.press('Escape');
                await expect(combo).toHaveAttribute('aria-expanded', 'false');
                await expect(combo).toHaveText(expected[0].text);
                await expect(page.getByRole('button', { name: 'Lưu cài đặt', exact: true })).toBeDisabled();
                await expect(page).toHaveURL(ORIGIN + route);
                expect(blocked).toEqual([]);
            } finally {
                await context.close();
            }
        }
    } finally {
        auth.cleanup();
    }
});
