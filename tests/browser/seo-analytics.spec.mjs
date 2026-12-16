import { expect, test } from '@playwright/test';

const escapeRegex = (value) => value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

test('analytics requires consent, deduplicates page views, and stops on private pages', async ({ page, baseURL }) => {
    const origin = new URL(baseURL).origin;
    const escapedOrigin = escapeRegex(origin);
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
    await page.route(new RegExp(`^${escapedOrigin}\\/(?:ma-giam-gia-shopee|login)?(?:\\?.*)?$`), async (route) => {
        const response = await route.fetch();
        const url = new URL(route.request().url());
        const privatePage = url.pathname === '/login' || url.search !== '';
        const html = (await response.text()).replace('</head>', `
            <meta data-seo name="analytics-id" content="G-SEO12345">
            ${privatePage ? '' : '<meta data-seo name="analytics-page" content="' + url.origin + url.pathname + '">'}
            </head>`).replace('</footer>', `
            <button type="button" data-analytics-preferences>Analytics preferences</button>
            </footer>`);
        await route.fulfill({ response, body: html });
    });
    await page.goto('/');
    await expect(page.locator('[data-analytics-consent]')).toBeVisible();
    expect(tagRequests).toBe(0);
    expect(consentCalls).toHaveLength(0);
    await page.locator('[data-analytics-choice="granted"]').click();
    await expect.poll(() => tagRequests).toBe(1);
    await expect.poll(() => views.length).toBe(1);
    await expect.poll(() => consentCalls[0]).toMatchObject({ granted: true, client_id: '123456.789012', session_id: '1760000000', expires_at: expect.any(Number) });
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
    await expect(page.locator('[data-analytics-settings]')).toBeVisible();
    await page.locator('[data-analytics-toggle]').uncheck();
    await page.locator('[data-analytics-save]').click();
    await expect.poll(() => consentCalls.at(-1)).toEqual({ granted: false });
    const count = tagRequests;
    await page.reload();
    await expect.poll(() => consentCalls.filter(call => call.granted === false).length).toBe(2);
    await expect.poll(() => page.evaluate(() => localStorage.getItem('seo-analytics-revocation-pending'))).toBe(null);
    expect(tagRequests).toBe(count);
    await expect(page.locator('[data-analytics-consent]')).toBeHidden();
});

test('privacy card is responsive, dismissible and preserves explicit rejection', async ({ page, baseURL }, testInfo) => {
    const origin = new URL(baseURL).origin;
    const escapedOrigin = escapeRegex(origin);
    let requests=0;
    await page.route('https://www.googletagmanager.com/**',async route=>{requests++;await route.abort();});
    await page.route('**/analytics/consent',route=>route.fulfill({status:204}));
    await page.route(new RegExp(`^${escapedOrigin}\\/(?:\\?.*)?$`),async route=>{
        const response=await route.fetch();
        const url=new URL(route.request().url());
        const html=(await response.text()).replace('</head>','<meta data-seo name="analytics-id" content="G-SEO12345"><meta data-seo name="analytics-page" content="'+url.origin+'/"></head>').replace('</footer>','<button type="button" data-analytics-preferences>Privacy settings</button></footer>');
        await route.fulfill({response,body:html});
    });
    await page.goto('/');
    const panel=page.locator('[data-analytics-consent]');
    await expect(panel).toBeVisible();
    const original=page.viewportSize();
    for(const width of [320,390,768,1024,1440,1920]){
        await page.setViewportSize({width,height:800});
        const bounds=await panel.boundingBox();
        expect(bounds.x).toBeGreaterThanOrEqual(0);
        expect(bounds.x+bounds.width).toBeLessThanOrEqual(width);
        expect(bounds.y+bounds.height).toBeLessThanOrEqual(800);
        expect((await panel.locator('[data-analytics-choice="granted"]').boundingBox()).width).toBeCloseTo((await panel.locator('[data-analytics-choice="denied"]').boundingBox()).width,0);
    }
    await page.setViewportSize(original);
    await page.screenshot({path:testInfo.outputPath('privacy-card.png')});
    if(original.width<768){
        const trigger=page.locator('[data-site-menu-open]');
        if(await trigger.isVisible()){
            await trigger.click();
            await expect(panel).toBeHidden();
            await trigger.click();
            await expect(panel).toBeVisible();
        }
    }
    await panel.getByRole('button',{name:'Tạm ẩn thông báo'}).click();
    await expect(panel).toBeHidden();
    expect(requests).toBe(0);
    await page.locator('[data-analytics-preferences]').click();
    const dialog=page.locator('[data-analytics-settings]');
    await expect(dialog).toBeVisible();
    await expect(dialog.locator('[data-analytics-toggle]')).not.toBeChecked();
    await page.screenshot({path:testInfo.outputPath('privacy-settings.png')});
    await dialog.getByRole('button',{name:'Lưu lựa chọn'}).click();
    await expect(dialog).toBeHidden();
    await page.reload();
    await expect(panel).toBeHidden();
    expect(requests).toBe(0);
    expect(await page.evaluate(()=>JSON.parse(localStorage.getItem('seo-analytics-consent-v3')).choice)).toBe('denied');
});

test('internal page and click counters are independent of consent and use fixed dimensions',async ({page})=>{
    await page.setExtraHTTPHeaders({'User-Agent':'Mozilla/5.0 Analytics browser fixture'});
    const events=[];
    await page.route('**/analytics/internal',async route=>{events.push(route.request().postDataJSON());await route.fulfill({status:204});});
    await page.addInitScript(()=>localStorage.setItem('seo-analytics-consent-v3',JSON.stringify({choice:'denied',expiresAt:0})));
    await page.goto('/');
    await expect.poll(()=>events.length).toBe(1);
    expect(events[0]).toEqual({metric:'page_view',dimension:'converter'});
    await page.evaluate(()=>document.querySelector('a[href$="/ma-giam-gia-shopee"]').click());
    await expect(page).toHaveURL(/\/ma-giam-gia-shopee$/);
    await expect.poll(()=>events.length).toBe(2);
    expect(events[1]).toEqual({metric:'page_view',dimension:'vouchers'});
    await page.goBack();
    await expect(page).toHaveURL(/\/$/);
    await expect.poll(()=>events.length).toBe(3);
    expect(events[2]).toEqual({metric:'page_view',dimension:'converter'});
    await page.evaluate(()=>{
        const link=document.createElement('a');link.dataset.analyticsLinkId='123';link.href='https://shopee.vn/product/123/456';link.target='_blank';link.textContent='Test outbound';link.id='test-outbound';document.querySelector('main').prepend(link);
    });
    await page.context().route('https://shopee.vn/**',route=>route.fulfill({status:200,body:'fixture'}));
    await page.locator('#test-outbound').click();
    await expect.poll(()=>events.length).toBe(4);
    expect(events[3]).toEqual({metric:'affiliate_click',dimension:'converter'});
    await page.goto('/login');
    await expect(page).toHaveURL(/\/login$/);
    await expect(page.locator('meta[name="internal-analytics-page"]')).toHaveCount(0);
    expect(events.length).toBe(4);
});

test('expired consent never loads GA4 and revocation is requested',async ({page, baseURL})=>{
    const origin = new URL(baseURL).origin;
    const escapedOrigin = escapeRegex(origin);
    let tags=0;
    const revoked=[];
    await page.addInitScript(()=>{if(!sessionStorage.getItem('expired-fixture')){localStorage.setItem('seo-analytics-consent-v3',JSON.stringify({choice:'granted',expiresAt:Math.floor(Date.now()/1000)-60}));sessionStorage.setItem('expired-fixture','1');}});
    await page.route('https://www.googletagmanager.com/**',async route=>{tags++;await route.abort();});
    await page.route('**/analytics/consent',async route=>{revoked.push(route.request().postDataJSON());await route.fulfill({status:204});});
    await page.route(new RegExp(`^${escapedOrigin}\\/$`),async route=>{
        const response=await route.fetch();
        const html=(await response.text()).replace('</head>',`<meta data-seo name="analytics-id" content="G-SEO12345"><meta data-seo name="analytics-page" content="${origin}/"></head>`);
        await route.fulfill({response,body:html});
    });
    await page.goto('/');
    await expect(page.locator('[data-analytics-consent]')).toBeVisible();
    await expect.poll(()=>revoked.length).toBe(1);
    expect(revoked[0]).toEqual({granted:false});
    expect(tags).toBe(0);
    expect((await page.context().cookies()).find(c=>c.name==='seo_analytics_optout')?.value).toBe('1');
});
