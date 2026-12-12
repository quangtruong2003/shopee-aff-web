import { expect, test } from '@playwright/test';

test('analytics requires consent, deduplicates page views, and stops on private pages', async ({ page }) => {
    let tagRequests = 0;
    const views = [];
    const consentCalls = [];
    const clicks = [];
    let failRevocation = true;
    await page.route('**/analytics/consent', async route => {
        const payload = route.request().postDataJSON();
        consentCalls.push(payload);
        if (payload.granted === false && failRevocation) {
            failRevocation = false;
            await route.fulfill({ status: 503 });
            return;
        }
        await route.fulfill({ status: 204 });
    });
    await page.route('**/analytics/click', async route => {
        clicks.push(route.request().postDataJSON());
        await route.fulfill({ status: 204 });
    });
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
        await route.fulfill({ contentType: 'application/javascript', body: `
            function process(args) {
                if (args[0] === 'get' && args[2] === 'client_id') args[3]('123456.789012');
                if (args[0] === 'get' && args[2] === 'session_id') args[3]('1760000000');
            }
            for (const args of window.dataLayer) process(args);
            const push = window.dataLayer.push;
            window.dataLayer.push = function (...entries) {
                const result = push.apply(this, entries);
                entries.forEach(process);
                return result;
            };
        ` });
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
    expect(consentCalls).toHaveLength(0);
    await page.locator('[data-analytics-choice="granted"]').click();
    await expect.poll(() => tagRequests).toBe(1);
    await expect.poll(() => views.length).toBe(1);
    await expect.poll(() => consentCalls[0]).toEqual({ granted: true, client_id: '123456.789012', session_id: '1760000000' });
    await page.evaluate(() => {
        const link = document.createElement('a');
        link.dataset.analyticsLinkId = '123';
        link.href = '#';
        link.addEventListener('click', event => event.preventDefault());
        document.body.append(link);
        link.click();
        link.remove();
    });
    await expect.poll(() => clicks).toEqual([{ link_id: 123 }]);
    await page.evaluate(() => window.dispatchEvent(new window.PageTransitionEvent('pageshow')));
    expect(views.length).toBe(1);
    await page.evaluate(() => document.querySelector('a[href$="/ma-giam-gia-shopee"]').click());
    await expect(page.locator('meta[name="analytics-page"]')).toHaveAttribute('content', /\/ma-giam-gia-shopee$/);
    await expect.poll(() => views.length).toBe(2);
    await expect.poll(() => consentCalls.filter(call => call.granted).length).toBe(2);
    await page.evaluate(() => document.querySelector('a[href$="/login"]').click());
    await expect(page).toHaveURL(/\/login$/);
    await expect(page.locator('meta[name="analytics-page"]')).toHaveCount(0);
    await expect.poll(() => page.evaluate(() => typeof window.gtag)).toBe('undefined');
    await expect(page.locator('script[src*="googletagmanager.com"]')).toHaveCount(0);
    await page.goto('/');
    await page.locator('[data-analytics-preferences]').click();
    await page.locator('[data-analytics-choice="denied"]').click();
    await expect.poll(() => consentCalls.at(-1)).toEqual({ granted: false });
    const count = tagRequests;
    await page.reload();
    await expect.poll(() => consentCalls.filter(call => call.granted === false).length).toBe(2);
    await expect.poll(() => page.evaluate(() => localStorage.getItem('seo-analytics-revocation-pending'))).toBe(null);
    expect(tagRequests).toBe(count);
    await expect(page.locator('[data-analytics-consent]')).toBeHidden();
});
