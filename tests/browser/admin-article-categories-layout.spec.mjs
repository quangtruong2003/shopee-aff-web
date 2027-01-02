import { expect, test } from '@playwright/test';
import { ORIGIN, createV2AuthState, waitRuntime } from './admin-v2-helpers.mjs';

const profiles = [
    { width: 390, height: 844, font: 15, density: 'standard', minimumTarget: 44 },
    { width: 320, height: 720, font: 20, density: 'loose', minimumTarget: 55 },
];

for (const profile of profiles) {
    test('article categories keep useful actions beside counts at ' + profile.width + 'px and preserve native edit/create', async ({ browser }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'Exercise these exact mobile viewports explicitly.');
        const auth = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE
            ? { statePath: process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE, cleanup() {} }
            : await createV2AuthState(browser);
        const context = await browser.newContext({
            storageState: auth.statePath,
            viewport: { width: profile.width, height: profile.height },
            isMobile: true,
            hasTouch: true,
            locale: 'vi-VN',
            colorScheme: 'dark',
        });
        const blocked = [];
        try {
            await context.addInitScript(({ font, density }) => {
                const prefix = 'shopeeAdminPrefs:v1:admin:';
                const key = Object.keys(localStorage).find(item => item.startsWith(prefix)) ?? prefix + '1';
                const state = JSON.parse(localStorage.getItem(key) || '{}');
                state.prefs = { ...(state.prefs || {}), fontSize: font, density, mode: 'dark' };
                localStorage.setItem(key, JSON.stringify(state));
                Object.defineProperty(navigator, 'clipboard', {
                    configurable: true,
                    value: { writeText: async text => { window.__categoryCopyPayload = text; } },
                });
            }, profile);
            await context.route('**/*', async route => {
                const request = route.request();
                const url = new URL(request.url());
                if (url.origin !== ORIGIN && url.origin !== ORIGIN.replace('localhost', '127.0.0.1')) return route.abort();
                if (request.method() === 'POST') {
                    if (!url.pathname.includes('livewire')) return route.abort();
                    const payload = request.postDataJSON();
                    // Livewire can bundle native $set sort and model.live search.
                    // Accept exactly those read-only fields or temporary fixture
                    // name input, and never permit a submit or update action.
                    const safeSearch = ['', 'browser-topic', 'wave20-no-matching-category'];
                    const safeSort = value => /^(name|articles_count):(asc|desc)$/.test(value);
                    const unsafeCalls = (payload.components || []).flatMap(component => {
                        const updates = Object.entries(component.updates || {});
                        const allowedUpdate = ([key, value]) => (
                            (key === 'tableSort' && safeSort(value))
                            || (key === 'tableSearch' && safeSearch.includes(value))
                            || (key === 'mountedActions.0.data.name' && value === 'Mẫu danh mục sóng')
                        );
                        if (!updates.every(allowedUpdate)) return [{ unexpectedUpdates: updates.map(([key]) => key) }];
                        return (component.calls || []).filter(call => {
                            if (call.method === '$set') {
                                return call.params?.length !== 0
                                    || !updates.some(([key]) => key === 'tableSort')
                                    || updates.some(([key]) => !['tableSort', 'tableSearch'].includes(key));
                            }
                            if (call.method === '$commit') return call.params?.length !== 0 || call.metadata?.type !== 'model.live';
                            return !['__lazyLoad', 'mountAction', 'unmountAction', 'sortTable'].includes(call.method);
                        });
                    });
                    if (unsafeCalls.length) {
                        blocked.push(unsafeCalls);
                        return route.abort();
                    }
                } else if (!['GET', 'HEAD', 'OPTIONS'].includes(request.method())) {
                    return route.abort();
                }
                return route.continue();
            });
            const page = await context.newPage();
            await page.goto(ORIGIN + '/admin/article-categories', { waitUntil: 'domcontentloaded' });
            await waitRuntime(page);
            await page.evaluate(() => document.fonts.ready);
            const resource = page.locator('.fi-resource-article-categories');
            const row = resource.locator('tr.fi-ta-row').filter({ hasText: 'Chủ đề thử nghiệm' });
            await expect(row).toHaveCount(1);
            const title = resource.getByRole('heading', { name: 'Danh mục bài viết', exact: true });
            const create = resource.locator('.fi-header-actions-ctn').getByRole('button').first();
            const edit = row.getByRole('button', { name: 'Chỉnh sửa', exact: true });
            const count = row.locator('.fi-ta-cell-articles-count');
            const copy = row.getByRole('button', { name: 'Sao chép browser-topic', exact: true });
            await expect(count).toContainText('Số bài viết');
            await expect(row.locator('.fi-ta-cell-name')).toContainText('Tên danh mục');
            await expect(row.locator('.fi-ta-cell-slug')).toContainText('Đường dẫn');
            const [countBox, editBox] = await Promise.all([count.boundingBox(), edit.boundingBox()]);
            expect(Math.min(countBox.y + countBox.height, editBox.y + editBox.height) - Math.max(countBox.y, editBox.y), 'count and edit share a readable horizontal footer').toBeGreaterThan(0);
            if (profile.width === 390) {
                const [headingBox, createBox] = await Promise.all([title.boundingBox(), create.boundingBox()]);
                expect(Math.min(headingBox.y + headingBox.height, createBox.y + createBox.height) - Math.max(headingBox.y, createBox.y), 'title and create share the first row').toBeGreaterThan(0);
            }
            await expect(create).toHaveText('Tạo danh mục');
            for (const target of [create, copy, edit]) {
                await target.scrollIntoViewIfNeeded();
                const hit = await target.evaluate(element => {
                    const box = element.getBoundingClientRect();
                    const positions = [.1, .5, .9];
                    return {
                        height: box.height,
                        width: box.width,
                        hits: positions.flatMap(x => positions.map(y => element.contains(document.elementFromPoint(box.left + x * box.width, box.top + y * box.height)))),
                    };
                });
                expect(hit.height).toBeGreaterThanOrEqual(profile.minimumTarget - .1);
                expect(hit.width).toBeGreaterThanOrEqual(profile.minimumTarget - .1);
                expect(hit.hits).toEqual(Array(9).fill(true));
            }
            await copy.tap();
            await expect.poll(() => page.evaluate(() => window.__categoryCopyPayload)).toBe('browser-topic');

            // Native keyboard entry and pointer cancel on the existing record.
            await edit.focus();
            await edit.press('Enter');
            let modal = page.locator('.fi-modal-window:visible').last();
            await expect(modal).toBeVisible();
            await expect(modal.getByLabel(/Tên danh mục/)).toHaveValue('Chủ đề thử nghiệm');
            await expect(modal.getByLabel(/Đường dẫn/)).toHaveValue('browser-topic');
            await expect(modal.getByLabel('Mô tả danh mục')).toHaveValue('Hướng dẫn thử nghiệm');
            const modalButtons = modal.locator('.fi-modal-footer-actions > :is(.fi-btn,.fi-link,.fi-icon-btn), .fi-modal-header > .fi-modal-close-btn').filter({ visible: true });
            for (const target of await modalButtons.all()) {
                await target.scrollIntoViewIfNeeded();
                await expect.poll(async () => (await target.boundingBox()).height).toBeGreaterThanOrEqual(profile.minimumTarget - .1);
            }
            await modal.getByRole('button', { name: /Hủy thao tác|Huỷ thao tác/ }).tap();
            await expect(modal).toBeHidden();
            await expect(edit).toBeFocused();

            // Native pointer entry, auto-generated slug and keyboard cancel, with no save.
            await create.scrollIntoViewIfNeeded();
            await create.tap();
            modal = page.locator('.fi-modal-window:visible').last();
            await expect(modal).toBeVisible();
            const name = modal.getByLabel(/Tên danh mục/);
            const slug = modal.getByLabel(/Đường dẫn/);
            await expect(name).toHaveValue('');
            await expect(slug).toHaveValue('');
            const geometry = await modal.evaluate(element => [...element.querySelectorAll('input:not([type=hidden]),textarea')].filter(field => field.checkVisibility()).map(field => {
                const label = field.labels?.[0];
                const wrapper = field.closest('.fi-input-wrp') || field;
                const style = window.getComputedStyle(field);
                const canvas = document.createElement('canvas').getContext('2d');
                canvas.font = style.font;
                const available = field.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
                return {
                    stacked: label && label.getBoundingClientRect().bottom <= wrapper.getBoundingClientRect().top + 1,
                    placeholderFits: canvas.measureText(field.placeholder || '').width <= available + 1,
                };
            }));
            expect(geometry).toEqual(Array.from({ length: 3 }, () => ({ stacked: true, placeholderFits: true })));
            await name.fill('Mẫu danh mục sóng');
            await slug.focus();
            await expect(slug).toHaveValue('mau-danh-muc-song');
            await page.keyboard.press('Escape');
            await expect(modal).toBeHidden();
            await expect(create).toBeFocused();
            await expect(row).toBeVisible();
            const search = resource.locator('input[type=search]');
            const sort = resource.locator('select').filter({ has: page.locator('option', { hasText: 'Số bài viết' }) }).first();
            const waitForUpdate = (key, value) => page.waitForResponse(response => {
                if (!response.ok() || !new URL(response.url()).pathname.includes('livewire') || response.request().method() !== 'POST') return false;
                try {
                    const payload = response.request().postDataJSON();
                    return (payload.components || []).some(component => component.updates?.[key] === value);
                } catch {
                    return false;
                }
            });
            const sorted = waitForUpdate('tableSort', 'articles_count:asc');
            await sort.selectOption('articles_count');
            await sorted;
            await expect(sort).toHaveValue('articles_count');
            const found = waitForUpdate('tableSearch', 'browser-topic');
            await search.fill('browser-topic');
            await found;
            await expect(resource.locator('tr.fi-ta-row')).toHaveCount(1);
            await expect(row).toBeVisible();
            const empty = waitForUpdate('tableSearch', 'wave20-no-matching-category');
            await search.fill('wave20-no-matching-category');
            await empty;
            await expect(resource.getByText('Không tìm thấy kết quả phù hợp', { exact: true })).toBeVisible();
            const restored = waitForUpdate('tableSearch', '');
            await search.fill('');
            await restored;
            await expect(row).toBeVisible();
            expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);
            expect(blocked).toEqual([]);
        } finally {
            await context.close();
            auth.cleanup();
        }
    });
}
