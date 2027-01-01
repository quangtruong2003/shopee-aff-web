import { expect, test } from '@playwright/test';
import { ORIGIN, createV2AuthState, gotoAdmin, openAdminContext } from './admin-v2-helpers.mjs';

const profiles = [
    { viewport: { width: 1440, height: 900 }, fontSize: 15, mode: 'light' },
    { viewport: { width: 390, height: 844 }, fontSize: 15, mode: 'dark' },
    { viewport: { width: 320, height: 844 }, fontSize: 20, mode: 'dark' },
];

test('finance examples and currency amounts fit without sacrificing stored values at exact viewports', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Exact desktop and mobile widths are covered explicitly.');
    test.setTimeout(180_000);
    const existing = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE;
    const auth = existing ? { statePath: existing, cleanup() {} } : await createV2AuthState(browser);
    try {
        for (const profile of profiles) {
            const mobile = profile.viewport.width < 768;
            const { context, page } = await openAdminContext(browser, {
                authState: auth.statePath,
                viewport: profile.viewport,
                colorScheme: profile.mode,
                isMobile: mobile,
                hasTouch: mobile,
            });
            const blockedWrites = [];
            try {
                await context.route('**/*', route => {
                    const request = route.request();
                    const url = new URL(request.url());
                    if (url.origin !== ORIGIN) return route.abort();
                    if (request.method() === 'POST' && url.pathname.includes('livewire')) {
                        const components = request.postDataJSON().components || [];
                        const invalid = components.some(component =>
                            Object.keys(component.updates || {}).length > 0 ||
                            (component.calls || []).some(call => !['$commit', '__lazyLoad'].includes(call.method)));
                        if (invalid) {
                            blockedWrites.push(url.pathname);
                            return route.abort();
                        }
                    } else if (!['GET', 'HEAD', 'OPTIONS'].includes(request.method())) {
                        blockedWrites.push(url.pathname);
                        return route.abort();
                    }
                    return route.continue();
                });
                await gotoAdmin(page);
                // Seed the saved browser preferences, not temporary root CSS.
                await page.evaluate(({ fontSize, mode }) => {
                    const key = window.__ADMIN_PREFS_RUNTIME.config.storageKey;
                    const existing = JSON.parse(localStorage.getItem(key) || '{}');
                    localStorage.setItem(key, JSON.stringify({
                        ...existing,
                        version: 1,
                        prefs: { ...existing.prefs, fontSize, mode, density: 'standard' },
                    }));
                }, profile);

                await gotoAdmin(page, '/admin/vip-plans/create');
                const tagline = page.getByRole('textbox', { name: 'Mô tả ngắn (tagline)', exact: true });
                await expect(tagline).toBeVisible();
                await expect(tagline).toHaveValue('');
                await expect(tagline).toHaveAttribute('maxlength', '180');
                await tagline.scrollIntoViewIfNeeded();
                await page.evaluate(() => document.fonts.ready);
                const placeholder = await tagline.evaluate(el => {
                    const font = window.getComputedStyle(el, '::placeholder');
                    const style = window.getComputedStyle(el);
                    const canvas = document.createElement('canvas').getContext('2d');
                    canvas.font = [font.fontStyle, font.fontWeight, font.fontSize, font.fontFamily].join(' ');
                    const value = el.getAttribute('placeholder') || '';
                    const spacing = parseFloat(font.letterSpacing) || 0;
                    const width = text => canvas.measureText(text).width + Math.max(0, [...text].length - 1) * spacing;
                    return {
                        rootFont: window.getComputedStyle(document.documentElement).fontSize,
                        ink: width(value),
                        available: el.clientWidth - (parseFloat(style.paddingLeft) || 0) - (parseFloat(style.paddingRight) || 0),
                        placeholder: value,
                        candidates: ['Ví dụ: Hoàn tiền cao', 'Hoàn tiền cao hơn', 'Ví dụ: Tiết kiệm hơn'].map(text => ({ text, width: width(text) })),
                        noOverflow: document.documentElement.scrollWidth <= window.innerWidth,
                    };
                });
                console.log('finance-placeholder', profile.viewport.width, JSON.stringify(placeholder));
                await page.screenshot({ path: testInfo.outputPath(profile.viewport.width + '-tagline.png') });
                expect(placeholder.rootFont).toBe(profile.fontSize + 'px');
                expect.soft(placeholder.placeholder.length, 'a meaningful visible example').toBeGreaterThan(0);
                expect.soft(placeholder.ink, 'whole placeholder at ' + profile.viewport.width + 'px').toBeLessThanOrEqual(placeholder.available + 1);
                expect(placeholder.noOverflow).toBe(true);

                await gotoAdmin(page, '/admin/vip-plans/1/edit');
                await expect(page.getByRole('textbox', { name: 'Mô tả ngắn (tagline)', exact: true })).toHaveValue('Hoàn tiền cao hơn');
                await expect(page.getByRole('textbox', { name: 'Mô tả ngắn (tagline)', exact: true })).toHaveAttribute('maxlength', '180');

                await gotoAdmin(page, '/admin/wallet-transactions/34');
                const subheading = page.locator('main .fi-header-subheading');
                await expect(subheading).toBeVisible();
                await page.evaluate(() => document.fonts.ready);
                const amount = await subheading.evaluate(el => {
                    const walker = document.createTreeWalker(el, window.NodeFilter.SHOW_TEXT);
                    let node;
                    while ((node = walker.nextNode())) {
                        const match = node.textContent.match(/[-+]?\d[\d.]*[\u00a0 ]₫/u);
                        if (!match) continue;
                        const range = document.createRange();
                        range.setStart(node, match.index);
                        range.setEnd(node, match.index + match[0].length);
                        const rects = [...range.getClientRects()].filter(rect => rect.width > 0 && rect.height > 0);
                        const box = el.getBoundingClientRect();
                        return {
                            text: match[0].replace(/\u00a0/g, ' '),
                            lines: new Set(rects.map(rect => Math.round(rect.top))).size,
                            rects: rects.map(rect => [rect.x, rect.y, rect.width, rect.height]),
                            inside: rects.every(rect => rect.left >= box.left - 1 && rect.right <= box.right + 1),
                            rootFont: window.getComputedStyle(document.documentElement).fontSize,
                            noOverflow: document.documentElement.scrollWidth <= window.innerWidth,
                        };
                    }
                    return { text: null, lines: 0 };
                });
                console.log('finance-currency', profile.viewport.width, JSON.stringify(amount));
                await page.screenshot({ path: testInfo.outputPath(profile.viewport.width + '-amount.png') });
                expect(amount.rootFont).toBe(profile.fontSize + 'px');
                expect(amount.text).toBe('255.000 ₫');
                expect.soft(amount.lines, 'same-line amount and currency at ' + profile.viewport.width + 'px').toBe(1);
                expect(amount.inside && amount.noOverflow).toBe(true);
                expect(blockedWrites).toEqual([]);
            } finally {
                await context.close();
            }
        }
    } finally {
        auth.cleanup();
    }
});
