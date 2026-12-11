import { expect, test } from '@playwright/test';

test('analytics requires consent, deduplicates page views, and stops on private pages', async ({ page }) => {
    let tagRequests = 0;
    const views = [];
    await page.exposeFunction('recordSeoView', (event) => views.push(event));
    await page.addInitScript(() => {
        window.dataLayer = [];
        window.dataLayer.push = function (...entries) {
            for (const entry of entries) {
                if (entry[0] === 'event' && entry[1] === 'page_view') window.recordSeoView(entry[2]);
            }
            return Array.prototype.push.apply(this, entries);
        };
    });
    await page.route('https://www.googletagmanager.com/**', async (route) => {
        tagRequests++;
        await route.fulfill({ contentType: 'application/javascript', body: '' });
    });
    // The local test environment intentionally has analytics disabled. Inject the
    // production metadata contract, without connecting to a real GA4 property.
    await page.route(/http:\/\/127\.0\.0\.1:8098\/(?:ma-giam-gia-shopee|login)?(?:\?.*)?$/, async (route) => {
        const response = await route.fetch();
        const url = new URL(route.request().url());
        const privatePage = url.pathname === '/login' || url.search !== '';
        const html = (await response.text()).replace('</head>', `
            <meta data-seo name="analytics-id" content="G-SEO12345">
            ${privatePage ? '' : '<meta data-seo name="analytics-page" content="' + url.origin + url.pathname + '">'}
            </head>`).replace('</footer>', `
            <button type="button" data-analytics-preferences>Analytics preferences</button>
            <section data-analytics-consent hidden>
              <button type="button" data-analytics-choice="granted">Accept analytics</button>
              <button type="button" data-analytics-choice="denied">Decline analytics</button>
            </section></footer>`);
        await route.fulfill({ response, body: html });
    });
    await page.goto('/');
    await expect(page.locator('[data-analytics-consent]')).toBeVisible();
    expect(tagRequests).toBe(0);
    await page.locator('[data-analytics-choice="granted"]').click();
    await expect.poll(() => tagRequests).toBe(1);
    await expect.poll(() => views.length).toBe(1);
    await page.evaluate(() => window.dispatchEvent(new window.PageTransitionEvent('pageshow')));
    expect(views.length).toBe(1);
    await page.evaluate(() => document.querySelector('a[href$="/ma-giam-gia-shopee"]').click());
    await expect(page.locator('meta[name="analytics-page"]')).toHaveAttribute('content', /\/ma-giam-gia-shopee$/);
    await expect.poll(() => views.length).toBe(2);
    await page.evaluate(() => document.querySelector('a[href$="/login"]').click());
    await expect(page).toHaveURL(/\/login$/);
    await expect(page.locator('meta[name="analytics-page"]')).toHaveCount(0);
    expect(await page.evaluate(() => !window.gtag || window['ga-disable-G-SEO12345'] === true)).toBe(true);
    await page.goto('/');
    await page.locator('[data-analytics-preferences]').click();
    await page.locator('[data-analytics-choice="denied"]').click();
    const count = tagRequests;
    await page.reload();
    expect(tagRequests).toBe(count);
    await expect(page.locator('[data-analytics-consent]')).toBeHidden();
});
