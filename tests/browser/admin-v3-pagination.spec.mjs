import { test, expect } from '@playwright/test';
import { writeFileSync } from 'node:fs';
import { createV2AuthState, openAdminContext, gotoAdmin } from './admin-v2-helpers.mjs';

let auth;
test.beforeAll(async ({ browser }, info) => {
    if (info.project.name === 'desktop') auth = await createV2AuthState(browser);
});
test.afterAll(() => auth?.cleanup());

test('R6 pagination: exactly one accessible records-per-page selector at 1440, 390 and 320px', async ({ browser }, info) => {
    test.skip(info.project.name !== 'desktop', 'Owns its viewport matrix');
    const { context, page, errors } = await openAdminContext(browser, { authState: auth.statePath });
    try {
        for (const width of [1440, 390, 320]) {
            await page.setViewportSize({ width, height: 900 });
            await gotoAdmin(page, '/admin/converted-links');
            const table = page.locator('.fi-ta').first();
            const pagination = table.locator('.fi-pagination').first();
            await expect(pagination).toBeVisible();
            await pagination.scrollIntoViewIfNeeded();
            const all = pagination.locator('select');
            await expect(all).toHaveCount(2);
            const geometry = await pagination.evaluate(el => {
                const box = node => {
                    if (!node || !node.getClientRects().length) return null;
                    const b = node.getBoundingClientRect();
                    return { x: b.x, y: b.y, width: b.width, height: b.height, right: b.right, bottom: b.bottom };
                };
                const table = el.closest('.fi-ta');
                const toolbar = box(table.querySelector('.fi-ta-header-toolbar'));
                const headers = box(table.querySelector('thead'));
                const overlap = toolbar && headers
                    ? Math.max(0, Math.min(toolbar.right, headers.right) - Math.max(toolbar.x, headers.x)) *
                      Math.max(0, Math.min(toolbar.bottom, headers.bottom) - Math.max(toolbar.y, headers.y))
                    : 0;
                return {
                    width: innerWidth, pageWidth: document.documentElement.scrollWidth, toolbar, headers, overlap,
                    numbered: box(el.querySelector('.fi-pagination-items')),
                    previous: box(el.querySelector('.fi-pagination-previous-btn')),
                    next: box(el.querySelector('.fi-pagination-next-btn')),
                    overview: el.querySelector('.fi-pagination-overview')?.textContent.trim(),
                    selects: [...el.querySelectorAll('select')].map(select => ({
                        compact: select.classList.contains('fi-compact') || Boolean(select.closest('.fi-compact')),
                        box: box(select), display: window.getComputedStyle(select).display,
                        wrapperDisplay: window.getComputedStyle(select.closest('.fi-pagination-records-per-page-select')).display,
                        options: [...select.options].map(option => option.value), value: select.value,
                    })),
                };
            });
            const metrics = info.outputPath('pagination-' + width + '.json');
            writeFileSync(metrics, JSON.stringify(geometry, null, 2));
            await info.attach('pagination-' + width, { path: metrics, contentType: 'application/json' });
            const shot = info.outputPath('pagination-' + width + '.png');
            await page.screenshot({ path: shot, animations: 'disabled' });
            await info.attach('pagination-' + width, { path: shot, contentType: 'image/png' });

            const visible = pagination.locator('select:visible');
            await expect(visible, JSON.stringify(geometry)).toHaveCount(1);
            await expect(pagination.getByRole('combobox')).toHaveCount(1);
            const hit = await visible.evaluate(select => {
                const box = select.getBoundingClientRect();
                const target = document.elementFromPoint(box.x + box.width / 2, box.y + box.height / 2);
                return { inside: target === select || select.contains(target), x: box.x, right: box.right };
            });
            expect(hit.inside).toBe(true);
            expect(hit.x).toBeGreaterThanOrEqual(0);
            expect(hit.right).toBeLessThanOrEqual(width);
            expect(geometry.pageWidth).toBeLessThanOrEqual(width);
            expect(geometry.overlap).toBeLessThanOrEqual(1);
            const numbered = pagination.locator('.fi-pagination-items');
            const compactNext = pagination.locator('.fi-pagination-next-btn');
            const compactPrevious = pagination.locator('.fi-pagination-previous-btn');
            if (width === 1440) {
                await expect(numbered).toBeVisible();
                await expect(compactNext).toBeHidden();
            } else {
                await expect(numbered, 'Mobile must not duplicate desktop page-number controls').toBeHidden();
                await expect(compactNext).toBeVisible();
            }

            const rows = table.locator('.fi-ta-row');
            const before = await rows.count();
            const current = await visible.inputValue();
            const values = await visible.locator('option').evaluateAll(options => options.map(option => option.value));
            const next = values.filter(value => /^\d+$/.test(value) && Number(value) <= 26 && value !== current)
                .sort((a, b) => Number(a) - Number(b))[0];
            expect(next).toBeTruthy();
            await visible.focus();
            await expect(visible).toBeFocused();
            await visible.selectOption(next);
            await expect(visible).toHaveValue(next);
            await expect(rows).toHaveCount(Number(next));
            expect(await rows.count()).not.toBe(before);

            const overview = pagination.locator('.fi-pagination-overview');
            // Filament uses "of … results" in English and "của … kết quả"
            // in Vietnamese. Parse the total itself, not just a final word.
            const readTotal = async () => (await overview.textContent()).trim().match(/(?:of|của)\s+([\d,.\u00a0]+)\s+(?:results?|kết quả)\s*$/iu)?.[1];
            const total = await readTotal();
            expect(total).toBeTruthy();
            const firstRow = await rows.first().innerText();
            const numberedPage = number => numbered.locator('.fi-pagination-item-btn').filter({ hasText: new RegExp('^\\s*' + number + '\\s*$') });
            if (width === 1440) {
                await expect(numberedPage(2)).toBeVisible();
                await expect(numberedPage(2)).toHaveAttribute('aria-label', /.+/);
                await numberedPage(2).click();
            } else {
                await compactNext.click();
                await expect(compactPrevious).toBeVisible();
                await expect(compactNext).toBeVisible();
                await expect(numbered).toBeHidden();
            }
            await expect(numbered.locator('.fi-active')).toContainText('2');
            await expect.poll(() => rows.first().innerText()).not.toBe(firstRow);
            expect(await readTotal()).toBe(total);
            const secondShot = info.outputPath('pagination-page2-' + width + '.png');
            await pagination.screenshot({ path: secondShot });
            await info.attach('pagination-page2-' + width, { path: secondShot, contentType: 'image/png' });
            if (width === 1440) await numberedPage(1).click();
            else await compactPrevious.click();
            await expect(numbered.locator('.fi-active')).toContainText('1');
            await expect.poll(() => rows.first().innerText()).toBe(firstRow);
            expect(await readTotal()).toBe(total);
        }
        expect(errors).toEqual([]);
    } finally { await context.close(); }
});
