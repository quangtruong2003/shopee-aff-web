import { expect, test } from '@playwright/test';
import { writeFileSync } from 'node:fs';
import {
    ORIGIN,
    assertNoOverflow,
    createV2AuthState,
    gotoAdmin,
    openAdminContext as openFixtureAdminContext,
    waitRuntime,
} from './admin-v2-helpers.mjs';

// No request from an admin test may leave the disposable fixture. External
// images render a local placeholder (the QR-failure case supplies invalid bytes).
async function openAdminContext(browser, options) {
    const session = await openFixtureAdminContext(browser, options);
    await session.context.route(/^https?:\/\//, async route => {
        const destination = new URL(route.request().url());
        if (['localhost', '127.0.0.1'].includes(destination.hostname)) return route.fallback();
        if (route.request().resourceType() === 'image') return route.fulfill({
            contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="8" height="8"></svg>',
        });
        await route.fulfill({status: 200, contentType: 'text/plain', body: ''});
    });
    return session;
}

let auth = null;

test.beforeAll(async ({ browser }) => {
    // Per-worker disposable fixture: never reuse or leave an admin session
    // on disk by a predictable port; cleanup belongs to this suite.
    auth = await createV2AuthState(browser);
});

test.afterAll(() => {
    auth?.cleanup();
});

function createGate() {
    let hitResolve;
    let releaseResolve;
    const hit = new Promise((resolve) => {
        hitResolve = resolve;
    });
    const gate = new Promise((resolve) => {
        releaseResolve = resolve;
    });
    return {
        hit,
        gate,
        markHit: (info) => hitResolve(info),
        release: () => releaseResolve(),
    };
}


for (const action of ['supersede', 'dismiss']) {
    test(`A1/A2 streamed prefetch: ${action} rejects late body after headers`, async ({ browser }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
        const { context, page } = await openAdminContext(browser, {
            authState: auth.statePath,
            init: () => {
                const nativeFetch = window.fetch.bind(window);
                let release;
                const gate = new Promise((resolve) => { release = resolve; });
                const observation = { pending: false, done: false, requests: 0, release };
                window.__testBody = observation;
                window.fetch = async (input, init) => {
                    const url = new URL(input instanceof Request ? input.url : input, window.location.href);
                    const response = await nativeFetch(input, init);
                    if (url.pathname !== '/admin/withdrawals' || ++observation.requests !== 1) return response;
                    const read = response.text.bind(response);
                    response.text = async () => {
                        const bytes = await read();
                        observation.pending = true;
                        await gate;
                        observation.done = true;
                        return bytes;
                    };
                    return response;
                };
            },
        });
        try {
            await gotoAdmin(page, '/admin');
            const link = page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).first();
            await link.hover();
            await page.mouse.down();
            await page.waitForFunction(() => window.__testBody.pending);
            await page.mouse.up();
            const overlay = page.locator('#admin-spa-skeleton-portal');
            await expect(overlay).toBeVisible();
            await page.screenshot({ path: testInfo.outputPath('01-withdrawals-loading.png') });
            if (action === 'supersede') {
                await page.locator('a[href$="/admin/admin-settings"]:visible').first().click();
                await expect(page.locator('h1')).toHaveText('Cài đặt admin');
            } else {
                const close = overlay.locator('[data-admin-skel-dismiss]');
                await expect(close).toBeVisible({ timeout: 19500 });
                await page.screenshot({ path: testInfo.outputPath('02-timeout.png') });
                await close.click();
            }
            await expect(overlay).toHaveCount(0);
            const snapshot = () => page.evaluate(() => ({
                path: window.location.pathname, history: window.history.length, title: document.title,
                heading: document.querySelector('h1')?.innerText, focus: document.activeElement?.outerHTML.slice(0, 130),
                selected: [...document.querySelectorAll('.fi-main-sidebar [aria-current="page"], [data-admin-footer-settings].is-active')].map((el) => el.href),
            }));
            const before = await snapshot();
            await page.screenshot({ path: testInfo.outputPath('03-before-late-body.png') });
            await page.evaluate(() => window.__testBody.release());
            await page.waitForFunction(() => window.__testBody.done);
            await page.evaluate(() => new Promise((done) => window.requestAnimationFrame(() => window.requestAnimationFrame(done))));
            const after = await snapshot();
            writeFileSync(testInfo.outputPath('late-body-state.json'), JSON.stringify({ action, before, after }, null, 2));
            expect(after, 'late streamed body must not commit DOM, URL/history, selection or focus').toEqual(before);
            await page.screenshot({ path: testInfo.outputPath('04-after-late-body.png') });
        } finally {
            await context.close();
        }
    });
}


for (const [group, start, next, menu] of [
    ['business', '/admin/withdrawals', '/admin/users', '.fi-main-sidebar .fi-sidebar-nav'],
    ['system settings', '/admin/manage-settings/general', '/admin/manage-settings/telegram', '.fi-page-sub-navigation-sidebar'],
]) {
    test(`A1 cached menu: native Back and Forward restore the committed ${group} selection and focus`, async ({ browser }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
        const { context, page } = await openAdminContext(browser, { authState: auth.statePath });
        try {
            await gotoAdmin(page, start);
            const headingA = await page.locator('main h1').innerText();
            const selection = () => page.locator(menu).evaluate(root => [...new Set(
                [...root.querySelectorAll('.fi-sidebar-item.fi-active > a[href], .fi-sidebar-item a[aria-current="page"]')]
                    .map(a => new URL(a.href).pathname)
            )]);
            await expect.poll(selection).toEqual([start]);
            await page.evaluate(url => window.Livewire.navigate(url), next);
            await expect(page).toHaveURL(ORIGIN + next);
            await expect.poll(selection).toEqual([next]);
            const headingB = await page.locator('main h1').innerText();
            const count = await page.evaluate(() => window.history.length);
            for (const [direction, target, title] of [['back', start, headingA], ['forward', next, headingB]]) {
                await page.evaluate(direction => {
                    window.__cachedMenu = false;
                    document.addEventListener('livewire:navigate', e => { window.__cachedMenu = e.detail.cached; }, { once: true });
                    window.history[direction]();
                }, direction);
                await expect(page).toHaveURL(ORIGIN + target);
                await expect(page.locator('main h1')).toHaveText(title);
                await expect.poll(() => page.evaluate(() => window.__cachedMenu)).toBe(true);
                await expect.poll(selection, { message: 'the restored menu must agree with the committed URL', timeout: 1800 }).toEqual([target]);
                expect(await page.evaluate(() => window.history.length)).toBe(count);
                expect(await page.locator('main h1, #fi-main-content').evaluateAll(nodes => nodes.includes(document.activeElement))).toBe(true);
                await expect(page.locator('#admin-spa-skeleton-portal')).toHaveCount(0);
            }
        } finally {
            await context.close();
        }
    });
}

test('A1 cached menu with hash: skip link then another page and native Back restores original committed menu', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    const {context,page}=await openAdminContext(browser,{authState:auth.statePath});
    try {
        await gotoAdmin(page,'/admin/withdrawals');
        await page.keyboard.press('Tab');
        await expect(page.locator('a.fi-skip-link')).toBeFocused();
        await page.keyboard.press('Enter');
        await expect(page).toHaveURL(ORIGIN+'/admin/withdrawals#fi-main-content');
        await expect(page.locator('#fi-main-content')).toBeFocused();
        await page.evaluate(()=>window.Livewire.navigate('/admin/users'));
        await expect(page).toHaveURL(ORIGIN+'/admin/users');
        const count=await page.evaluate(()=>window.history.length);
        const selection=()=>page.locator('.fi-main-sidebar [aria-current="page"]').evaluateAll(nodes=>[...new Set(nodes.map(node=>new URL(node.href).pathname))]);
        await expect.poll(selection).toEqual(['/admin/users']);
        await page.evaluate(()=>{
            window.__hashCached=null;
            document.addEventListener('livewire:navigate',e=>{window.__hashCached=e.detail.cached;},{once:true});
            window.history.back();
        });
        await expect(page).toHaveURL(ORIGIN+'/admin/withdrawals#fi-main-content');
        await expect(page.locator('h1')).toHaveText('Lệnh rút tiền');
        await expect.poll(()=>page.evaluate(()=>window.__hashCached)).toBe(true);
        await expect.poll(selection,{timeout:2000}).toEqual(['/admin/withdrawals']);
        await expect(page.locator('#admin-spa-skeleton-portal')).toHaveCount(0);
        expect(await page.evaluate(()=>window.history.length)).toBe(count);
        expect(await page.locator('main h1, #fi-main-content').evaluateAll(nodes=>nodes.includes(document.activeElement))).toBe(true);
        await page.evaluate(()=>window.history.forward());
        await expect(page).toHaveURL(ORIGIN+'/admin/users');
        await expect.poll(selection).toEqual(['/admin/users']);
        expect(await page.evaluate(()=>window.history.length)).toBe(count);
    } finally {await context.close();}
});

test('A3 superseding a covered main with a held settings-pane read releases the section navigation', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    const {context,page}=await openAdminContext(browser,{authState:auth.statePath});
    const withdrawals=createGate(),telegram=createGate(),general=createGate();
    try {
        await gotoAdmin(page,'/admin/manage-settings/general');
        await page.route('**/admin/withdrawals*',async r=>{withdrawals.markHit();await withdrawals.gate;await r.continue().catch(()=>{});});
        await page.route('**/admin/manage-settings/telegram*',async r=>{telegram.markHit();await telegram.gate;await r.continue().catch(()=>{});});
        await page.route('**/admin/manage-settings/general*',async r=>{general.markHit();await general.gate;await r.continue().catch(()=>{});});
        const portal=page.locator('#admin-spa-skeleton-portal'),main=page.locator('main.fi-main'),pane=page.locator('.fi-page-has-sub-navigation .fi-page-content');
        await page.evaluate(()=>window.Livewire.navigate('/admin/withdrawals'));
        await withdrawals.hit;
        await expect(portal).toBeVisible();
        await expect(main).toHaveAttribute('inert','');
        await page.evaluate(()=>window.Livewire.navigate('/admin/manage-settings/telegram'));
        await telegram.hit;
        await expect(portal).toHaveAttribute('data-admin-skeleton-scope','settings-pane');
        await expect(pane).toHaveAttribute('inert','');
        await expect(pane).toHaveAttribute('aria-busy','true');
        await expect(main).not.toHaveAttribute('inert','',{timeout:2000});
        await expect(main).not.toHaveAttribute('aria-busy','true');
        const section=page.locator('.fi-page-sub-navigation-sidebar a[href*="/admin/manage-settings/general"]');
        await section.focus();
        await expect(section).toBeFocused();
        const hit=await section.evaluate(a=>{const r=a.getBoundingClientRect();return a.contains(document.elementFromPoint(r.x+r.width/2,r.y+r.height/2));});
        expect(hit).toBe(true);
        // User can actually select another section while the narrower read is held.
        await section.press('Enter');
        await general.hit;
        await expect(portal).toHaveAttribute('data-admin-skeleton-scope','settings-pane');
        general.release();
        await expect(page).toHaveURL(ORIGIN+'/admin/manage-settings/general');
        await expect(portal).toHaveCount(0);
        withdrawals.release();telegram.release();
        await expect(main).not.toHaveAttribute('inert','');
    } finally {withdrawals.release();telegram.release();general.release();await context.close();}
});

test('A1 delayed head script from A cannot finish a newer pending read B', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    const { context, page } = await openAdminContext(browser, { authState: auth.statePath });
    const head = createGate();
    const settings = createGate();
    try {
        await gotoAdmin(page, '/admin');
        await page.route('**/fixture-admin-v3-delayed-head.js', async route => {
            head.markHit(true); await head.gate;
            await route.fulfill({ contentType: 'application/javascript', body: 'window.__aAssetReady = true;' });
        });
        await page.route('**/admin/withdrawals*', async (route) => {
            const response = await route.fetch();
            const body = (await response.text()).replace('</head>', '<script src="/fixture-admin-v3-delayed-head.js"></script></head>');
            await route.fulfill({ response, body });
        });
        await page.route('**/admin/admin-settings', async (route) => {
            settings.markHit(true); await settings.gate; await route.continue();
        });
        await page.evaluate(() => window.Livewire.navigate('/admin/withdrawals'));
        await head.hit;
        await expect(page.locator('h1')).toHaveText('Lệnh rút tiền');
        await page.evaluate(() => {
            document.addEventListener('livewire:navigated', () => { window.__aFinished = true; }, { once: true });
            window.Livewire.navigate('/admin/admin-settings');
        });
        await settings.hit;
        const portal = page.locator('#admin-spa-skeleton-portal');
        await expect(portal).toBeVisible();
        head.release();
        await page.waitForFunction(() => window.__aFinished && window.__aAssetReady);
        await expect(page.locator('main.fi-main')).toHaveAttribute('inert', '');
        await expect(page.locator('main.fi-main')).toHaveAttribute('aria-busy', 'true');
        await expect(portal).toBeVisible();
        settings.release();
        await expect(page.locator('h1')).toHaveText('Cài đặt admin');
        await expect(portal).toHaveCount(0);
        await expect(page.locator('h1')).toBeFocused();
    } finally {
        head.release();
        settings.release();
        await context.close();
    }
});


for (const status of [500, 401, 419]) {
    test(`A2 accepted prefetch ${status}: no implicit retry or later commit`, async ({browser}, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
        const {context, page} = await openAdminContext(browser, {authState: auth.statePath});
        const first = createGate();
        const second = createGate();
        let hits = 0;
        try {
            await gotoAdmin(page, '/admin');
            await page.route('**/admin/withdrawals*', async route => {
                hits++;
                if (hits === 1) {
                    first.markHit(true);
                    await first.gate;
                    await route.fulfill({status, contentType: 'text/html', body: 'Fixture response'});
                } else {
                    second.markHit(true); await second.gate; await route.continue().catch(() => {});
                }
            });
            await page.locator('.admin-task').filter({hasText:'Lệnh rút chờ duyệt'}).first().click();
            await first.hit;
            const portal = page.locator('#admin-spa-skeleton-portal');
            await expect(portal).toBeVisible();
            first.release();
            await expect(portal.locator('[data-admin-skel-dismiss]')).toBeVisible();
            await portal.locator('[data-admin-skel-dismiss]').click();
            await expect(portal).toHaveCount(0);
            // A second navigation GET (if any) crosses the browser process before this
            // same-origin sentinel roundtrip; release it so a stale successful commit is observable.
            await page.evaluate(() => fetch('/up').then(r => r.text()));
            second.release();
            await page.evaluate(() => new Promise(done => window.requestAnimationFrame(() => window.requestAnimationFrame(done))));
            expect(hits, 'Livewire must not retry a failed accepted read without user intent').toBe(1);
            await expect(page).toHaveURL(/\/admin\/?$/);
            await expect(page.locator('h1')).toHaveText('Tổng quan vận hành');
        } finally {
            first.release(); second.release();
            await context.close();
        }
    });
}


test('A2 expired fixture session: a GET redirected to login never falls back or leaves a cover', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    const { context, page } = await openAdminContext(browser, { authState: auth.statePath });
    const hold = createGate();
    let requests = 0;
    try {
        await gotoAdmin(page, '/admin');
        await page.route('**/admin/withdrawals*', async route => {
            requests++;
            hold.markHit();
            await hold.gate;
            await route.fulfill({ status: 302, headers: { location: ORIGIN + '/admin/login' }, body: '' });
        });
        const link = page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).first();
        await link.hover();
        await page.mouse.down();
        await expect.poll(() => requests, { timeout: 5000 }).toBe(1);
        await page.mouse.up();
        await expect(page.locator('#admin-spa-skeleton-portal')).toBeVisible();
        // This context is private to this case. The real login endpoint now
        // serves the signed-out form; the reusable fixture auth stays on disk.
        await context.clearCookies();
        hold.release();
        await expect(page).toHaveURL(ORIGIN + '/admin/login');
        await expect(page.getByRole('heading', { name: 'Đăng nhập' })).toBeVisible();
        await expect(page.getByRole('textbox', { name: 'Email quản trị' })).toBeVisible();
        await expect(page.locator('#admin-spa-skeleton-portal')).toHaveCount(0);
        expect(requests).toBe(1);
    } finally {
        hold.release();
        await context.close();
    }
});

test('A1 same URI again: A → B → A selects only the latest response', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    const { context, page } = await openAdminContext(browser, { authState: auth.statePath });
    const firstA = createGate();
    const supersededB = createGate();
    let countA = 0;
    try {
        await gotoAdmin(page, '/admin');
        await page.route('**/admin/withdrawals*', async route => {
            const ordinal = ++countA;
            const response = await route.fetch();
            const source = await response.text();
            expect(source).toMatch(/<body\b/i);
            const body = source.replace(/<body\b/i, `<body data-test-attempt="${ordinal}"`);
            if (ordinal === 1) { firstA.markHit(true); await firstA.gate; }
            await route.fulfill({ response, body }).catch(() => {});
        });
        await page.route('**/admin/admin-settings', async route => {
            supersededB.markHit(true); await supersededB.gate;
            await route.continue().catch(() => {});
        });
        const task = page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).first();
        const a = await task.getAttribute('href');
        await task.click();
        await firstA.hit;
        // One task deliberately leaves no event-loop delay between the two user intents.
        await page.evaluate((path) => {
            window.Livewire.navigate('/admin/admin-settings');
            window.Livewire.navigate(path);
        }, a);
        await expect(page.locator('body')).toHaveAttribute('data-test-attempt', '2');
        const committedHistory = await page.evaluate(() => window.history.length);
        firstA.release(); supersededB.release();
        await page.evaluate(() => fetch('/up').then(r => r.text()));
        await page.evaluate(() => new Promise(done => window.requestAnimationFrame(() => window.requestAnimationFrame(done))));
        await expect(page.locator('body')).toHaveAttribute('data-test-attempt', '2');
        await expect(page.locator('h1')).toHaveText('Lệnh rút tiền');
        expect(countA).toBe(2);
        expect(await page.evaluate(() => window.history.length)).toBe(committedHistory);
    } finally {
        firstA.release(); supersededB.release();
        await context.close();
    }
});


test('A4 held read follows live theme, sidebar width and viewport rotation', async ({browser}, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    const {context, page} = await openAdminContext(browser, {authState:auth.statePath, viewport:{width:1440,height:900}, colorScheme:'light'});
    const hold=createGate();
    try {
        await gotoAdmin(page,'/admin');
        await page.route('**/admin/withdrawals*',async route=>{hold.markHit();await hold.gate;await route.continue();});
        await page.evaluate(()=>window.Livewire.navigate('/admin/withdrawals'));
        const portal=page.locator('#admin-spa-skeleton-portal');
        await expect(portal).toBeVisible();
        const sample=()=>page.evaluate(()=>{
            const layer=document.getElementById('admin-spa-skeleton-portal'),frame=layer.querySelector('.admin-skel-frame'),real=document.querySelector('main.fi-main .fi-page');
            const f=frame.getBoundingClientRect(),r=real.getBoundingClientRect();
            return {width:window.innerWidth,layerColor:window.getComputedStyle(layer).backgroundColor,left:f.left,right:f.right,realLeft:r.left,realRight:r.right,covered:document.querySelector('main.fi-main').inert};
        });
        const aligned=async()=>{
            await expect.poll(async()=>{const s=await sample();return Math.max(Math.abs(s.left-s.realLeft),Math.abs(s.right-s.realRight));},{timeout:3000}).toBeLessThanOrEqual(2);
            const s=await sample();expect(s.covered).toBe(true);return s;
        };
        const rows=[await aligned()];
        await page.locator('[data-admin-action="theme-menu"]:visible').first().click();
        await page.locator('[data-admin-action="theme-set"][data-admin-theme-option="dark"]:visible').first().click();
        await expect.poll(async()=>(await sample()).layerColor).toBe('rgb(0, 0, 0)');
        rows.push(await aligned());
        await page.locator('[data-admin-action="toggle-sidebar"]:visible').first().click();
        await expect.poll(async()=>(await sample()).left).toBeLessThan(rows[0].left-80);
        rows.push(await aligned());
        for(const viewport of [{width:390,height:844},{width:844,height:390}]){
            await page.setViewportSize(viewport);
            rows.push(await aligned());
        }
        writeFileSync(testInfo.outputPath('live-theme-sidebar-rotation.json'),JSON.stringify(rows,null,2));
        hold.release();
        await expect(page.locator('h1')).toHaveText('Lệnh rút tiền');
        await expect(portal).toHaveCount(0);
    } finally {hold.release();await context.close();}
});

test('A4 controlled 60, 300 and 1000 ms response / cached Back have real timings', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    const { context, page } = await openAdminContext(browser, { authState: auth.statePath });
    const rows = [];
    try {
        for (const latency of [60, 300, 1000]) {
            await gotoAdmin(page, '/admin');
            const url = ORIGIN + '/admin/admin-settings';
            const response = await page.request.get(url);
            expect(response.status()).toBe(200);
            const html = await response.text();
            const intercept = async route => {
                await new Promise(done => setTimeout(done, latency));
                await route.fulfill({ status: 200, contentType: 'text/html', body: html });
            };
            await page.route(url, intercept);
            await page.evaluate(() => {
                const now = () => window.performance.now();
                const id = 'admin-spa-skeleton-portal';
                const record = { start: null, shown: null, ready: null, coveredAtReady: null, swaps: 0 };
                window.__timedVisit = record;
                document.addEventListener('livewire:navigate', () => { record.start = now(); }, { once: true });
                document.addEventListener('livewire:navigating', event => {
                    event.detail.onSwap(() => {
                        record.ready = now();
                        record.swaps++;
                        record.coveredAtReady = Boolean(document.getElementById(id));
                    });
                }, { once: true });
                window.__timedMutations?.disconnect();
                const observer = new window.MutationObserver(() => {
                    if (record.shown === null && document.getElementById(id)) record.shown = now();
                });
                window.__timedMutations = observer;
                observer.observe(document.documentElement, {childList:true, subtree:true});
                window.Livewire.navigate('/admin/admin-settings');
            });
            await expect(page.locator('h1')).toHaveText('Cài đặt admin');
            const result = await page.evaluate(() => window.__timedVisit);
            expect(result.swaps).toBe(1);
            expect(result.coveredAtReady).toBe(false);
            if (latency >= 300) expect(result.shown - result.start).toBeGreaterThanOrEqual(150);
            if (latency === 60) expect(result.shown, 'a response supplied before threshold must not flash').toBeNull();
            rows.push({latency,...result});
            await page.unroute(url, intercept);
            await page.evaluate(() => {
                window.__backObserved = { cached:false, portal:false };
                const o = new window.MutationObserver(() => {
                    if(document.getElementById('admin-spa-skeleton-portal')) window.__backObserved.portal = true;
                });
                o.observe(document.documentElement, {childList:true,subtree:true});
                document.addEventListener('livewire:navigate', e => {window.__backObserved.cached=e.detail.cached;}, {once:true});
                document.addEventListener('livewire:navigated', () => o.disconnect(), {once:true});
                window.history.back();
            });
            await expect(page.locator('h1')).toHaveText('Tổng quan vận hành');
            expect(await page.evaluate(() => window.__backObserved)).toEqual({ cached: true, portal:false });
        }
    } finally {
        writeFileSync(testInfo.outputPath('controlled-timing-samples.json'), JSON.stringify(rows, null, 2));
        await context.close();
    }
});

function isSpaNavigateRequest(request) {
    const headers = request.headers();
    return request.method() === 'GET'
        && (headers['x-livewire-navigate'] === '1' || !request.isNavigationRequest());
}

async function measureContrast(locator) {
    return locator.evaluate((el) => {
        const parseColor = (raw) => {
            const canvas = document.createElement('canvas');
            canvas.width = 1;
            canvas.height = 1;
            const ctx = canvas.getContext('2d');
            ctx.clearRect(0, 0, 1, 1);
            ctx.fillStyle = raw;
            ctx.fillRect(0, 0, 1, 1);
            const [r, g, b, a] = ctx.getImageData(0, 0, 1, 1).data;
            return { r, g, b, a: a / 255 };
        };

        const composite = (fg, bg) => ({
            r: Math.round(fg.r * fg.a + bg.r * (1 - fg.a)),
            g: Math.round(fg.g * fg.a + bg.g * (1 - fg.a)),
            b: Math.round(fg.b * fg.a + bg.b * (1 - fg.a)),
            a: 1,
        });

        const resolveEffectiveBg = (node) => {
            const layers = [];
            let cur = node;
            while (cur && cur.nodeType === 1) {
                const bg = parseColor(window.getComputedStyle(cur).backgroundColor);
                if (bg.a > 0) layers.push(bg);
                if (bg.a >= 0.999) break;
                cur = cur.parentElement;
            }
            let base = { r: 255, g: 255, b: 255, a: 1 };
            if (document.documentElement.classList.contains('dark')) {
                base = { r: 0, g: 0, b: 0, a: 1 };
            }
            for (let i = layers.length - 1; i >= 0; i -= 1) {
                base = composite(layers[i], base);
            }
            return base;
        };

        const luminance = ({ r, g, b }) => {
            const channel = (v) => {
                const s = v / 255;
                return s <= 0.03928 ? s / 12.92 : Math.pow((s + 0.055) / 1.055, 2.4);
            };
            return 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b);
        };

        const style = window.getComputedStyle(el);
        const bg = resolveEffectiveBg(el);
        const rawFg = parseColor(style.color);
        const fg = rawFg.a < 0.999 ? composite(rawFg, bg) : rawFg;
        const l1 = luminance(fg);
        const l2 = luminance(bg);
        const ratio = (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05);
        return {
            text: (el.innerText || el.textContent || '').trim(),
            colorRaw: style.color,
            bgRaw: style.backgroundColor,
            fg,
            bg,
            ratio: Number(ratio.toFixed(2)),
        };
    });
}

test('A1 (R1) latest navigation intent wins across stale race, error after supersede, rapid A->B->C, Back, and dirty form guard', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    test.setTimeout(120_000);

    const { context, page, errors } = await openAdminContext(browser, { authState: auth.statePath });
    try {
        // 1. Stale slow A superseded by B: releasing A after B settles must NEVER revert URL, H1, nav, or DOM.
        await gotoAdmin(page, '/admin');
        const raceGate = createGate();
        let heldCount = 0;
        const holdWithdrawals = async (route) => {
            if (isSpaNavigateRequest(route.request()) && heldCount === 0) {
                heldCount += 1;
                raceGate.markHit(route.request().url());
                await raceGate.gate;
            }
            await route.continue().catch(() => {});
        };
        await page.route('**/admin/withdrawals*', holdWithdrawals);

        await page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).first().click();
        await raceGate.hit;

        await page.locator('a[href$="/admin/admin-settings"]:visible').first().click();
        await expect(page).toHaveURL(/\/admin\/admin-settings$/, { timeout: 15_000 });
        await expect(page.locator('h1')).toHaveText('Cài đặt admin');
        await expect(page.locator('#admin-spa-skeleton-portal')).toHaveCount(0, { timeout: 8_000 });

        raceGate.release();
        await page.waitForTimeout(600);

        await expect(page).toHaveURL(/\/admin\/admin-settings$/);
        await expect(page.locator('h1')).toHaveText('Cài đặt admin');
        await expect(page.locator('#admin-font-size-value')).toBeVisible();
        await expect(page.locator('[data-admin-footer-settings]')).toHaveClass(/is-active/);
        await expect(page.locator('.fi-main-sidebar a[href*="/admin/withdrawals"][aria-current="page"]')).toHaveCount(0);
        await page.unroute('**/admin/withdrawals*', holdWithdrawals);

        // 2. Held A fails (500) after B succeeds: B stays intact with NO recovery error overlay.
        await gotoAdmin(page, '/admin');
        const failGate = createGate();
        let failedOnce = false;
        const failWithdrawalsAfterB = async (route) => {
            if (isSpaNavigateRequest(route.request()) && !failedOnce) {
                failedOnce = true;
                failGate.markHit(route.request().url());
                await failGate.gate;
                await route.fulfill({ status: 500, contentType: 'text/html', body: 'Server Error' }).catch(() => {});
                return;
            }
            await route.continue().catch(() => {});
        };
        await page.route('**/admin/withdrawals*', failWithdrawalsAfterB);

        await page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).first().click();
        await failGate.hit;
        await page.locator('a[href$="/admin/admin-settings"]:visible').first().click();
        await expect(page).toHaveURL(/\/admin\/admin-settings$/, { timeout: 15_000 });
        await expect(page.locator('h1')).toHaveText('Cài đặt admin');
        await expect(page.locator('#admin-spa-skeleton-portal')).toHaveCount(0, { timeout: 8_000 });

        failGate.release();
        await page.waitForTimeout(600);

        await expect(page).toHaveURL(/\/admin\/admin-settings$/);
        await expect(page.locator('h1')).toHaveText('Cài đặt admin');
        await expect(page.locator('#admin-spa-skeleton-portal')).toHaveCount(0);
        await page.unroute('**/admin/withdrawals*', failWithdrawalsAfterB);

        // 3. Rapid A -> B -> C switching: hold A and B, land on C, release B then A -> stays on C.
        await gotoAdmin(page, '/admin');
        const gateA = createGate();
        const gateB = createGate();
        let hitA = false;
        let hitB = false;
        const holdA = async (route) => {
            if (isSpaNavigateRequest(route.request()) && !hitA) {
                hitA = true;
                gateA.markHit(route.request().url());
                await gateA.gate;
            }
            await route.continue().catch(() => {});
        };
        const holdB = async (route) => {
            if (isSpaNavigateRequest(route.request()) && !hitB) {
                hitB = true;
                gateB.markHit(route.request().url());
                await gateB.gate;
            }
            await route.continue().catch(() => {});
        };
        await page.route('**/admin/withdrawals*', holdA);
        await page.route('**/admin/cashback-orders*', holdB);

        await page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).first().click();
        await gateA.hit;
        await page.locator('.admin-pinned-link').filter({ hasText: 'Đơn hoàn tiền' }).first().click();
        await gateB.hit;
        await page.locator('a[href$="/admin/admin-settings"]:visible').first().click();
        await expect(page).toHaveURL(/\/admin\/admin-settings$/, { timeout: 15_000 });
        await expect(page.locator('h1')).toHaveText('Cài đặt admin');
        await expect(page.locator('#admin-spa-skeleton-portal')).toHaveCount(0, { timeout: 8_000 });

        gateB.release();
        await page.waitForTimeout(150);
        gateA.release();
        await page.waitForTimeout(600);

        await expect(page).toHaveURL(/\/admin\/admin-settings$/);
        await expect(page.locator('h1')).toHaveText('Cài đặt admin');
        await page.unroute('**/admin/withdrawals*', holdA);
        await page.unroute('**/admin/cashback-orders*', holdB);

        // 4. Back during in-flight navigation: start A from /admin/users, immediately go back to /admin, release A -> stays on /admin.
        await gotoAdmin(page, '/admin');
        await page.locator('a[href$="/admin/admin-settings"]:visible').first().click();
        await expect(page).toHaveURL(/\/admin\/admin-settings$/);
        await waitRuntime(page);

        const backRaceGate = createGate();
        let hitBackA = false;
        const holdBackA = async (route) => {
            if (isSpaNavigateRequest(route.request()) && !hitBackA) {
                hitBackA = true;
                backRaceGate.markHit(route.request().url());
                await backRaceGate.gate;
            }
            await route.continue().catch(() => {});
        };
        await page.route('**/admin/withdrawals*', holdBackA);

        await page.locator('.admin-pinned-link').filter({ hasText: 'Lệnh rút tiền' }).first().click();
        await backRaceGate.hit;
        await page.evaluate(() => window.history.back());
        await expect(page).toHaveURL(/\/admin\/?$/, { timeout: 15_000 });
        await expect(page.locator('h1')).toHaveText('Tổng quan vận hành');
        await expect(page.locator('#admin-spa-skeleton-portal')).toHaveCount(0, { timeout: 8_000 });

        backRaceGate.release();
        await page.waitForTimeout(600);
        await expect(page).toHaveURL(/\/admin\/?$/);
        await expect(page.locator('h1')).toHaveText('Tổng quan vận hành');
        await page.unroute('**/admin/withdrawals*', holdBackA);

        await page.evaluate(() => window.history.forward());
        await expect(page).toHaveURL(/\/admin\/admin-settings$/);
        await expect(page.locator('h1')).toHaveText('Cài đặt admin');
        await expect(page.locator('[data-admin-footer-settings]')).toHaveClass(/is-active/);
        await expect(page.locator('#admin-spa-skeleton-portal')).toHaveCount(0);

        // 5. Dirty form guard: prompts before optimistic nav switch or skeleton; Stay preserves draft, URL, and active nav.
        await gotoAdmin(page, '/admin/admin-settings');
        await page.locator('[data-admin-action="font-inc"]').click();
        await expect(page.locator('#admin-font-size-value')).toHaveText('16 px');

        await page.locator('.fi-main-sidebar a[href$="/admin"]:visible').first().click();
        const leaveDialog = page.locator('#admin-leave-dialog');
        await expect(leaveDialog).toBeVisible();
        await expect(page.locator('#admin-spa-skeleton-portal')).toHaveCount(0);
        await expect(page.locator('[data-admin-footer-settings]')).toHaveClass(/is-active/);

        await leaveDialog.locator('[data-admin-action="leave-stay"]').click();
        await expect(leaveDialog).toBeHidden();
        await expect(page).toHaveURL(/\/admin\/admin-settings$/);
        await expect(page.locator('#admin-font-size-value')).toHaveText('16 px');
        await page.locator('[data-admin-action="cancel-settings"]').click();

        expect(errors).toEqual([]);
    } finally {
        await context.close();
    }
});

test('A2 (R1) timeout >15s Dismiss cancels late apply, Retry issues single clean request, and 5xx/abort recover', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    test.setTimeout(150_000);

    const { context, page } = await openAdminContext(browser, { authState: auth.statePath });
    try {
        // 2a. Hold past 15s -> click Đóng -> release late response -> must STAY on Overview.
        await gotoAdmin(page, '/admin');
        const dismissGate = createGate();
        let dismissHits = 0;
        const holdForDismiss = async (route) => {
            if (isSpaNavigateRequest(route.request()) && dismissHits === 0) {
                dismissHits += 1;
                dismissGate.markHit(route.request().url());
                await dismissGate.gate;
            }
            await route.continue().catch(() => {});
        };
        await page.route('**/admin/withdrawals*', holdForDismiss);

        await page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).first().click();
        await dismissGate.hit;

        const errorPortal = page.locator('#admin-spa-skeleton-portal[data-admin-skeleton-archetype="error"]');
        await expect(errorPortal).toBeVisible({ timeout: 19_000 });

        const focusInRecovery = await page.evaluate(() => {
            const portal = document.getElementById('admin-spa-skeleton-portal');
            return Boolean(portal && portal.contains(document.activeElement));
        });
        expect(focusInRecovery, 'Focus must move into recovery controls on timeout').toBe(true);

        await errorPortal.locator('[data-admin-skel-dismiss]').click();
        await expect(page.locator('#admin-spa-skeleton-portal')).toHaveCount(0);
        await expect(page).toHaveURL(/\/admin\/?$/);
        await expect(page.locator('h1')).toHaveText('Tổng quan vận hành');
        expect(await page.evaluate(() => Boolean(document.querySelector('main.fi-main')?.inert))).toBe(false);

        dismissGate.release();
        await page.waitForTimeout(800);

        await expect(page).toHaveURL(/\/admin\/?$/);
        await expect(page.locator('h1')).toHaveText('Tổng quan vận hành');
        await expect(page.locator('#admin-spa-skeleton-portal')).toHaveCount(0);
        await expect(page.locator('.fi-main-sidebar a[href*="/admin/withdrawals"][aria-current="page"]')).toHaveCount(0);
        await page.unroute('**/admin/withdrawals*', holdForDismiss);

        // 2b. Hold past 15s -> click Thử lại -> invalidates old attempt, issues exactly 1 fresh request, lands cleanly.
        await gotoAdmin(page, '/admin');
        const retryGate = createGate();
        let retryReqCount = 0;
        const holdFirstAllowSecond = async (route) => {
            if (isSpaNavigateRequest(route.request())) {
                retryReqCount += 1;
                if (retryReqCount === 1) {
                    retryGate.markHit(route.request().url());
                    await retryGate.gate;
                }
            }
            await route.continue().catch(() => {});
        };
        await page.route('**/admin/withdrawals*', holdFirstAllowSecond);

        await page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).first().click();
        await retryGate.hit;
        await expect(errorPortal).toBeVisible({ timeout: 19_000 });

        await errorPortal.locator('[data-admin-skel-retry]').click();
        await expect(page).toHaveURL(/\/admin\/withdrawals/, { timeout: 15_000 });
        await expect(page.locator('h1')).toHaveText('Lệnh rút tiền');
        await expect(page.locator('#admin-spa-skeleton-portal')).toHaveCount(0, { timeout: 8_000 });
        expect(retryReqCount, 'Retry must issue exactly one fresh request').toBe(2);

        retryGate.release();
        await page.waitForTimeout(500);
        await expect(page).toHaveURL(/\/admin\/withdrawals/);
        await expect(page.locator('h1')).toHaveText('Lệnh rút tiền');
        await expect(page.locator('#admin-spa-skeleton-portal')).toHaveCount(0);
        expect(await page.evaluate(() => Boolean(document.querySelector('main.fi-main')?.inert))).toBe(false);
        await page.unroute('**/admin/withdrawals*', holdFirstAllowSecond);

        // 2c. 500 error & network abort recovery without stuck overlay.
        await gotoAdmin(page, '/admin');
        let fail500Once = true;
        const return500Once = async (route) => {
            if (isSpaNavigateRequest(route.request()) && fail500Once) {
                fail500Once = false;
                await route.fulfill({ status: 500, contentType: 'text/html', body: 'Internal Server Error' });
                return;
            }
            await route.continue().catch(() => {});
        };
        await page.route('**/admin/withdrawals*', return500Once);
        await page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).first().click();
        await expect(errorPortal).toBeVisible({ timeout: 8_000 });
        await errorPortal.locator('[data-admin-skel-dismiss]').click();
        await expect(page.locator('#admin-spa-skeleton-portal')).toHaveCount(0);
        await expect(page).toHaveURL(/\/admin\/?$/);
        expect(await page.evaluate(() => Boolean(document.querySelector('main.fi-main')?.inert))).toBe(false);
        await page.unroute('**/admin/withdrawals*', return500Once);

        let abortOnce = true;
        const abortNetworkOnce = async (route) => {
            if (isSpaNavigateRequest(route.request()) && abortOnce) {
                abortOnce = false;
                await route.abort('failed');
                return;
            }
            await route.continue().catch(() => {});
        };
        await page.route('**/admin/withdrawals*', abortNetworkOnce);
        await page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).first().click();
        await expect(errorPortal).toBeVisible({ timeout: 8_000 });
        await errorPortal.locator('[data-admin-skel-retry]').click();
        await expect(page).toHaveURL(/\/admin\/withdrawals/, { timeout: 15_000 });
        await expect(page.locator('h1')).toHaveText('Lệnh rút tiền');
        await expect(page.locator('#admin-spa-skeleton-portal')).toHaveCount(0, { timeout: 8_000 });
        await page.unroute('**/admin/withdrawals*', abortNetworkOnce);

        for (const status of [401, 419]) {
            await gotoAdmin(page, '/admin');
            await page.route('**/admin/withdrawals*', (route) => route.fulfill({ status, contentType: 'text/html', body: 'Expired fixture session' }));
            await page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).first().click();
            await expect(errorPortal).toContainText('Phiên đăng nhập quản trị đã hết hạn');
            await expect(errorPortal.locator('[data-admin-skel-login]')).toBeFocused();
            await errorPortal.locator('[data-admin-skel-dismiss]').click();
            await expect(errorPortal).toHaveCount(0);
            await expect(page.locator('h1')).toHaveText('Tổng quan vận hành');
            expect(await page.locator('main.fi-main').evaluate(el => el.inert)).toBe(false);
            await page.unroute('**/admin/withdrawals*');
        }
    } finally {
        await context.close();
    }
});

test('A3 (R2) no keyboard or pointer interaction leaks through loading overlay; main is inert while sidebar stays usable', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    test.setTimeout(120_000);

    const { context, page, errors } = await openAdminContext(browser, { authState: auth.statePath });
    try {
        await gotoAdmin(page, '/admin');

        const gate = createGate();
        let held = false;
        const holdWithdrawals = async (route) => {
            if (isSpaNavigateRequest(route.request()) && !held) {
                held = true;
                gate.markHit(route.request().url());
                await gate.gate;
            }
            await route.continue().catch(() => {});
        };
        await page.route('**/admin/withdrawals*', holdWithdrawals);

        // Initiate navigation from inside <main> so focus starts inside <main>.
        const taskLink = page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).first();
        await taskLink.focus();
        await page.keyboard.press('Enter');
        await gate.hit;

        const portal = page.locator('#admin-spa-skeleton-portal');
        await expect(portal).toBeVisible({ timeout: 4_000 });

        // Immediately after overlay mounts: main is inert, sidebar is NOT inert, focus moved out of main, single status live region, decorative shimmers hidden from AT.
        const mountState = await page.evaluate(() => {
            const main = document.querySelector('main.fi-main');
            const sidebar = document.querySelector('.fi-main-sidebar');
            const active = document.activeElement;
            const portalEl = document.getElementById('admin-spa-skeleton-portal');
            const statusNodes = portalEl ? Array.from(portalEl.querySelectorAll('[role="status"], [aria-live]')) : [];
            const shimmers = portalEl ? Array.from(portalEl.querySelectorAll('.admin-shimmer')) : [];
            const exposedShimmers = shimmers.filter((el) => !el.closest('[aria-hidden="true"]'));
            return {
                mainInert: Boolean(main?.inert),
                mainBusy: main?.getAttribute('aria-busy') === 'true' || Boolean(portalEl?.querySelector('[aria-busy="true"]')),
                sidebarInert: Boolean(sidebar?.inert || sidebar?.closest('[inert]')),
                activeInsideMain: Boolean(active && main && main.contains(active)),
                statusCount: statusNodes.length,
                exposedShimmerCount: exposedShimmers.length,
            };
        });
        expect(mountState.mainInert, 'Covered <main> must be inert during loading').toBe(true);
        expect(mountState.mainBusy, 'Loading region must announce aria-busy="true"').toBe(true);
        expect(mountState.sidebarInert, 'Sidebar must remain interactive while <main> loads').toBe(false);
        expect(mountState.activeInsideMain, 'Focus must move out of <main> before locking it').toBe(false);
        expect(mountState.statusCount, 'Portal must expose exactly one status announcement').toBe(1);
        expect(mountState.exposedShimmerCount, 'Decorative shimmer bars must be aria-hidden').toBe(0);

        // Press Tab 6 times and Shift+Tab 3 times: activeElement must NEVER land inside covered <main>.
        const focusTrace = [];
        for (const key of ['Tab', 'Tab', 'Tab', 'Tab', 'Tab', 'Tab', 'Shift+Tab', 'Shift+Tab', 'Shift+Tab']) {
            await page.keyboard.press(key);
            focusTrace.push(await page.evaluate(() => {
                const el = document.activeElement;
                const r = el?.getBoundingClientRect();
                const hit = r?.width && r.height ? document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2) : null;
                return {
                    keyTarget: el?.tagName, insideMain: Boolean(el?.closest('main.fi-main')),
                    coveredByPortal: Boolean(el && el !== document.body && hit?.closest('#admin-spa-skeleton-portal') && !el.closest('#admin-spa-skeleton-portal')),
                };
            }));
        }
        expect(focusTrace.every((entry) => !entry.insideMain), `Focus leaked into covered <main>: ${JSON.stringify(focusTrace)}`).toBe(true);
        expect(focusTrace.every((entry) => !entry.coveredByPortal), `Focused element is covered by portal: ${JSON.stringify(focusTrace)}`).toBe(true);

        const oldBounds = await taskLink.boundingBox();
        await page.evaluate(() => {
            window.__oldClicks = 0;
            document.querySelectorAll('main a, main button').forEach(el => el.addEventListener('click', () => window.__oldClicks++));
        });
        await portal.focus();
        await page.keyboard.press('Enter');
        await page.keyboard.press('Space');
        await page.mouse.click(oldBounds.x + oldBounds.width / 2, oldBounds.y + oldBounds.height / 2);
        expect(await page.evaluate(() => window.__oldClicks)).toBe(0);
        await expect(portal).toBeVisible();

        // Sidebar click still switches destination cleanly and unlocks main.
        await page.locator('a[href$="/admin/admin-settings"]:visible').first().click();
        await expect(page).toHaveURL(/\/admin\/admin-settings$/, { timeout: 15_000 });
        await expect(page.locator('#admin-spa-skeleton-portal')).toHaveCount(0, { timeout: 8_000 });
        expect(await page.evaluate(() => Boolean(document.querySelector('main.fi-main')?.inert))).toBe(false);
        expect(await page.evaluate(() => document.querySelector('main.fi-main')?.getAttribute('aria-busy'))).not.toBe('true');

        gate.release();
        await page.unroute('**/admin/withdrawals*', holdWithdrawals);

        // Normal completion also restores interactivity and places focus sensibly.
        await gotoAdmin(page, '/admin');
        const gate2 = createGate();
        let held2 = false;
        const holdWithdrawals2 = async (route) => {
            if (isSpaNavigateRequest(route.request()) && !held2) {
                held2 = true;
                gate2.markHit(route.request().url());
                await gate2.gate;
            }
            await route.continue().catch(() => {});
        };
        await page.route('**/admin/withdrawals*', holdWithdrawals2);

        await page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).first().click();
        await gate2.hit;
        await expect(portal).toBeVisible({ timeout: 4_000 });
        expect(await page.evaluate(() => Boolean(document.querySelector('main.fi-main')?.inert))).toBe(true);

        gate2.release();
        await expect(page).toHaveURL(/\/admin\/withdrawals/, { timeout: 15_000 });
        await expect(page.locator('h1')).toHaveText('Lệnh rút tiền');
        await expect(portal).toHaveCount(0, { timeout: 8_000 });

        const afterState = await page.evaluate(() => {
            const main = document.querySelector('main.fi-main');
            return {
                mainInert: Boolean(main?.inert),
                mainBusy: main?.getAttribute('aria-busy'),
                activeConnected: Boolean(document.activeElement && document.activeElement.isConnected),
            };
        });
        expect(afterState.mainInert).toBe(false);
        expect(afterState.mainBusy).not.toBe('true');
        expect(afterState.activeConnected).toBe(true);

        await page.unroute('**/admin/withdrawals*', holdWithdrawals2);
        expect(errors).toEqual([]);
    } finally {
        await context.close();
    }
});

test('A4 (R4/R5) skeleton timing, V2 tokens, 1920px alignment, archetype accuracy, table filter focus, and reduced motion', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    test.setTimeout(150_000);

    // 1. Dark mode V2 tokens, >=150ms delay threshold, 1920px alignment <=2px, and reveal <=150ms.
    const dark1920 = await openAdminContext(browser, {
        authState: auth.statePath,
        viewport: { width: 1920, height: 1080 },
        colorScheme: 'dark',
    });
    try {
        const { page } = dark1920;
        await gotoAdmin(page, '/admin');

        const gate = createGate();
        let held = false;
        const holdWithdrawals = async (route) => {
            if (isSpaNavigateRequest(route.request()) && !held) {
                held = true;
                gate.markHit(route.request().url());
                await gate.gate;
            }
            await route.continue().catch(() => {});
        };
        await page.route('**/admin/withdrawals*', holdWithdrawals);

        await page.screenshot({ path: testInfo.outputPath('01-overview-before.png') });
        // Install timing observer before click.
        await page.evaluate(() => {
            const t0 = window.performance.now();
            window.__v3Timings = { t0, navigateAt: null, shownAt: null, navigatedAt: null, goneAt: null, shownCount: 0 };
            document.addEventListener('livewire:navigate', () => {
                window.__v3Timings.navigateAt = window.performance.now();
            }, { once: true });
            document.addEventListener('livewire:navigating', (event) => {
                event.detail.onSwap(() => {
                    const t = window.__v3Timings;
                    t.readyAt = performance.now();
                    if (!document.getElementById('admin-spa-skeleton-portal') && t.shownAt !== null) t.goneAt = t.readyAt;
                });
            }, { once: true });
            document.addEventListener('livewire:navigated', () => {
                window.__v3Timings.navigatedAt = window.performance.now();
            }, { once: true });
            const obs = new window.MutationObserver(() => {
                const el = document.getElementById('admin-spa-skeleton-portal');
                if (el && window.__v3Timings.shownAt === null) {
                    window.__v3Timings.shownAt = window.performance.now();
                    window.__v3Timings.shownCount += 1;
                } else if (!el && window.__v3Timings.shownAt !== null && window.__v3Timings.goneAt === null) {
                    window.__v3Timings.goneAt = window.performance.now();
                    obs.disconnect();
                }
            });
            obs.observe(document.documentElement, { childList: true, subtree: true });
            window.__v3Obs = obs;
        });

        await page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).first().click();
        await gate.hit;

        const portal = page.locator('#admin-spa-skeleton-portal');
        await expect(portal).toBeVisible({ timeout: 4_000 });

        await page.screenshot({ path: testInfo.outputPath('02-withdrawals-loading.png') });
        const skelMetrics = await page.evaluate(() => {
            const portalEl = document.getElementById('admin-spa-skeleton-portal');
            const inner = portalEl?.querySelector('.admin-skel-frame')
                || portalEl?.querySelector('[data-archetype]:not([data-archetype="status"])')
                || portalEl?.firstElementChild;
            const card = portalEl?.querySelector('.admin-shimmer--card, .admin-skel-table-card');
            const innerRect = inner ? inner.getBoundingClientRect() : null;
            return {
                portalBg: portalEl ? window.getComputedStyle(portalEl).backgroundColor : '',
                cardBg: card ? window.getComputedStyle(card).backgroundColor : '',
                innerLeft: innerRect ? Math.round(innerRect.left) : -1,
                innerWidth: innerRect ? Math.round(innerRect.width) : -1,
                archetype: portalEl?.dataset.adminSkeletonArchetype || '',
            };
        });

        // V2 dark tokens: #000000 / #101010 (NOT old Stone brown #181716 rgb(24,23,22) or #232220 rgb(35,34,32)).
        expect(skelMetrics.portalBg, 'Portal must use V2 dark canvas (#000000), not Stone #181716').toBe('rgb(0, 0, 0)');
        expect(skelMetrics.cardBg, 'Skeleton card must NOT use legacy Stone #232220').not.toBe('rgb(35, 34, 32)');
        expect(skelMetrics.cardBg, 'Skeleton card must use V2 dark surface (#101010)').toBe('rgb(16, 16, 16)');

        gate.release();
        await expect(page).toHaveURL(/\/admin\/withdrawals/, { timeout: 15_000 });
        await expect(portal).toHaveCount(0, { timeout: 8_000 });
        await page.waitForTimeout(150);

        const destMetrics = await page.evaluate(() => {
            window.__v3Obs?.disconnect();
            const fiPage = document.querySelector('.fi-page');
            const rect = fiPage ? fiPage.getBoundingClientRect() : null;
            return {
                destLeft: rect ? Math.round(rect.left) : -1,
                destWidth: rect ? Math.round(rect.width) : -1,
                timings: window.__v3Timings,
            };
        });

        // Alignment within <= 2px of destination .fi-page (fixes x=280 w=1614 vs x=331 w=1512).
        expect(Math.abs(skelMetrics.innerLeft - destMetrics.destLeft), `Skeleton x=${skelMetrics.innerLeft} vs dest x=${destMetrics.destLeft}`).toBeLessThanOrEqual(2);
        expect(Math.abs(skelMetrics.innerWidth - destMetrics.destWidth), `Skeleton w=${skelMetrics.innerWidth} vs dest w=${destMetrics.destWidth}`).toBeLessThanOrEqual(2);

        // Measure from the actual destination swap, not the later unscoped navigated event.
        const showDelay = destMetrics.timings.shownAt - destMetrics.timings.navigateAt;
        expect(destMetrics.timings.readyAt).toBeGreaterThan(0);
        const revealDuration = destMetrics.timings.goneAt - destMetrics.timings.readyAt;
        const measurements = { skelMetrics, destMetrics, showDelay, revealDuration };
        writeFileSync(testInfo.outputPath('timing-and-geometry.json'), JSON.stringify(measurements, null, 2));
        await page.screenshot({ path: testInfo.outputPath('03-withdrawals-ready.png') });
        expect(showDelay, `Expected >=150ms delay before mounting skeleton, got ${Math.round(showDelay)}ms`).toBeGreaterThanOrEqual(150);
        expect(revealDuration).toBeGreaterThanOrEqual(0);
        expect(revealDuration, `Reveal ${Math.round(revealDuration)}ms after content ready`).toBeLessThanOrEqual(150);

        await page.unroute('**/admin/withdrawals*', holdWithdrawals);

        // 2. Fast (<100ms) navigation MUST NOT flash skeleton portal.
        const settingsHtmlResp = await page.request.get(`${ORIGIN}/admin/admin-settings`);
        const settingsHtml = await settingsHtmlResp.text();
        const instantSettings = async (route) => {
            if (isSpaNavigateRequest(route.request())) {
                await route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: settingsHtml });
                return;
            }
            await route.continue().catch(() => {});
        };
        await page.route('**/admin/admin-settings', instantSettings);

        await page.evaluate(() => {
            window.__fastFlashCount = 0;
            window.__fastObs = new window.MutationObserver(() => {
                if (document.getElementById('admin-spa-skeleton-portal')) {
                    window.__fastFlashCount += 1;
                }
            });
            window.__fastObs.observe(document.documentElement, { childList: true, subtree: true });
        });
        await page.locator('a[href$="/admin/admin-settings"]:visible').first().click();
        await expect(page).toHaveURL(/\/admin\/admin-settings$/, { timeout: 10_000 });
        await page.waitForTimeout(250);
        const fastFlashCount = await page.evaluate(() => {
            window.__fastObs?.disconnect();
            return window.__fastFlashCount;
        });
        expect(fastFlashCount, 'Fast (<100ms) navigation must NOT flash skeleton portal').toBe(0);
        await page.unroute('**/admin/admin-settings', instantSettings);

        // 3. Archetype accuracy: admin-settings, shopee-api-data, dashboard, manage-settings inner switch.
        const checkHeldArchetype = async (fromPath, targetPattern, triggerClick) => {
            await gotoAdmin(page, fromPath);
            const g = createGate();
            let hit = false;
            const handler = async (route) => {
                if (isSpaNavigateRequest(route.request()) && !hit) {
                    hit = true;
                    g.markHit(route.request().url());
                    await g.gate;
                }
                await route.continue().catch(() => {});
            };
            await page.route(targetPattern, handler);
            await triggerClick();
            await g.hit;
            await expect(portal).toBeVisible({ timeout: 4_000 });
            const info = await page.evaluate(() => {
                const p = document.getElementById('admin-spa-skeleton-portal');
                const subnav = document.querySelector('.fi-page-sub-navigation-sidebar');
                return {
                    archetype: p?.dataset.adminSkeletonArchetype || '',
                    scope: p?.dataset.adminSkeletonScope || '',
                    hasSubnavSkel: Boolean(p?.querySelector('.admin-skel-subnav')),
                    hasKpiGrid: Boolean(p?.querySelector('.admin-skel-kpi-grid')),
                    hasChartBars: Boolean(p?.querySelector('.admin-skel-chart-bars')),
                    portalLeft: p ? Math.round(p.getBoundingClientRect().left) : -1,
                    subnavRight: subnav ? Math.round(subnav.getBoundingClientRect().right) : -1,
                    html: p?.innerHTML.slice(0, 600) || '',
                };
            });
            g.release();
            await expect(portal).toHaveCount(0, { timeout: 10_000 });
            await page.unroute(targetPattern, handler);
            return info;
        };

        const adminSettingsInfo = await checkHeldArchetype('/admin', '**/admin/admin-settings*', () =>
            page.locator('a[href$="/admin/admin-settings"]:visible').first().click(),
        );
        expect(adminSettingsInfo.archetype).toBe('admin-settings');
        expect(adminSettingsInfo.hasSubnavSkel, 'admin-settings must NOT render system settings subnav skeleton').toBe(false);

        const dashboardInfo = await checkHeldArchetype('/admin/admin-settings', '**/admin', () =>
            page.locator('.fi-main-sidebar a[href$="/admin"]:visible').first().click(),
        );
        expect(dashboardInfo.archetype).toBe('dashboard');
        expect(dashboardInfo.hasKpiGrid, 'V2 dashboard skeleton must NOT show 4 fake KPI cards').toBe(false);
        expect(dashboardInfo.hasChartBars, 'V2 dashboard skeleton must NOT show fake bar chart').toBe(false);

        const apiDataInfo = await checkHeldArchetype('/admin', '**/admin/shopee-api-data*', async () => {
            await page.evaluate(() => window.Livewire?.navigate(`${window.location.origin}/admin/shopee-api-data`));
        });
        expect(apiDataInfo.archetype).toBe('shopee-api');

        const settingsPaneInfo = await checkHeldArchetype('/admin/manage-settings/general', '**/admin/manage-settings/telegram*', () =>
            page.locator('.fi-page-sub-navigation-sidebar a[href*="/admin/manage-settings/telegram"]:visible').first().click(),
        );
        expect(settingsPaneInfo.archetype).toBe('settings-pane');
        expect(settingsPaneInfo.scope).toBe('settings-pane');
        if (settingsPaneInfo.subnavRight > 0) {
            expect(settingsPaneInfo.portalLeft, 'settings-pane portal must NOT cover subnav sidebar').toBeGreaterThanOrEqual(settingsPaneInfo.subnavRight - 2);
        }

        // 4. In-page table filter keeps search focus & caret and avoids competing Filament double-loading layer.
        await gotoAdmin(page, '/admin/cashback-orders');
        const searchInput = page.locator('.fi-ta-search-field input[type="search"]').first();
        await expect(searchInput).toBeVisible();

        const tableGate = createGate();
        let tableHit = false;
        const holdTableUpdate = async (route) => {
            if (route.request().method() === 'POST' && !tableHit) {
                tableHit = true;
                tableGate.markHit(route.request().url());
                await tableGate.gate;
            }
            await route.continue().catch(() => {});
        };
        await page.route('**/livewire*/update', holdTableUpdate);

        await searchInput.click();
        await searchInput.fill('V2-MULTI');
        await tableGate.hit;

        const taOverlay = page.locator('.admin-ta-skeleton-overlay');
        await expect(taOverlay).toBeVisible({ timeout: 4_000 });
        const filterState = await page.evaluate(() => {
            const input = document.querySelector('.fi-ta-search-field input[type="search"]');
            const ctn = document.querySelector('.fi-ta-content-ctn');
            const loadingOverlayCount = document.querySelectorAll('.admin-ta-skeleton-overlay').length;
            const tableEl = ctn?.querySelector('.fi-ta-table');
            const tableOpacity = tableEl ? Number.parseFloat(window.getComputedStyle(tableEl).opacity) : 1;
            const pillCols = Array.from(document.querySelectorAll('.admin-ta-skeleton-row')).map((row) =>
                Array.from(row.children).findIndex((cell) => cell.classList.contains('admin-shimmer--pill')),
            );
            return {
                focused: document.activeElement === input,
                caret: input?.selectionStart ?? -1,
                loadingOverlayCount,
                tableOpacity,
                hasCompetingSpinner: Boolean(ctn?.querySelector('.fi-ta-content-loading-indicator:not([hidden])')),
                pillCols,
            };
        });
        expect(filterState.focused, 'Search input must keep focus during table load').toBe(true);
        expect(filterState.caret, 'Search input must keep caret position').toBe(8);
        expect(filterState.loadingOverlayCount).toBe(1);
        expect(filterState.hasCompetingSpinner).toBe(false);

        tableGate.release();
        await expect(taOverlay).toHaveCount(0, { timeout: 6_000 });
        await page.unroute('**/livewire*/update', holdTableUpdate);
        expect(await page.evaluate(() => document.activeElement === document.querySelector('.fi-ta-search-field input[type="search"]'))).toBe(true);
    } finally {
        await dark1920.context.close();
    }

    // 5. Mobile table skeleton uses stacked label-value cards instead of horizontal desktop table header.
    const mobile = await openAdminContext(browser, {
        authState: auth.statePath,
        viewport: { width: 390, height: 844 },
        isMobile: true,
        hasTouch: true,
    });
    try {
        const { page } = mobile;
        await gotoAdmin(page, '/admin');
        const g = createGate();
        let hit = false;
        const holdMobileTable = async (route) => {
            if (isSpaNavigateRequest(route.request()) && !hit) {
                hit = true;
                g.markHit(route.request().url());
                await g.gate;
            }
            await route.continue().catch(() => {});
        };
        await page.route('**/admin/withdrawals*', holdMobileTable);
        await page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).first().click();
        await g.hit;
        const portal = page.locator('#admin-spa-skeleton-portal');
        await expect(portal).toBeVisible({ timeout: 4_000 });
        const mobileSkel = await page.evaluate(() => {
            const p = document.getElementById('admin-spa-skeleton-portal');
            const head = p?.querySelector('.admin-skel-table-head');
            const headVisible = Boolean(head && window.getComputedStyle(head).display !== 'none' && head.getBoundingClientRect().height > 0);
            const mobileCards = p ? p.querySelectorAll('.admin-skel-mobile-card, [data-admin-skel-mobile-card]').length : 0;
            const rows = p ? Array.from(p.querySelectorAll('.admin-skel-table-row')).filter((r) => r.getBoundingClientRect().height > 0) : [];
            const rowIsStacked = rows.length > 0 && rows.every((r) => {
                const cols = window.getComputedStyle(r).gridTemplateColumns.split(' ').filter(Boolean);
                return cols.length <= 2;
            });
            return { headVisible, mobileCards, rowIsStacked };
        });
        expect(mobileSkel.headVisible, 'Mobile table skeleton must hide desktop column header bar').toBe(false);
        expect(mobileSkel.mobileCards > 0 || mobileSkel.rowIsStacked, 'Mobile table skeleton must render stacked label-value cards').toBe(true);
        g.release();
        await expect(portal).toHaveCount(0, { timeout: 10_000 });
        await page.unroute('**/admin/withdrawals*', holdMobileTable);
    } finally {
        await mobile.context.close();
    }

    // 6. Reduced motion disables shimmer animation and portal fade transition.
    const reduced = await openAdminContext(browser, {
        authState: auth.statePath,
        reducedMotion: 'reduce',
    });
    try {
        const { page } = reduced;
        await gotoAdmin(page, '/admin');
        const g = createGate();
        let hit = false;
        const holdReduced = async (route) => {
            if (isSpaNavigateRequest(route.request()) && !hit) {
                hit = true;
                g.markHit(route.request().url());
                await g.gate;
            }
            await route.continue().catch(() => {});
        };
        await page.route('**/admin/withdrawals*', holdReduced);
        await page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).first().click();
        await g.hit;
        const portal = page.locator('#admin-spa-skeleton-portal');
        await expect(portal).toBeVisible({ timeout: 4_000 });
        const reducedStyle = await page.evaluate(() => {
            const p = document.getElementById('admin-spa-skeleton-portal');
            const shimmer = p?.querySelector('.admin-shimmer');
            return {
                afterAnim: shimmer ? window.getComputedStyle(shimmer, '::after').animationName : 'none',
                portalTransition: p ? Number.parseFloat(window.getComputedStyle(p).transitionDuration) : 0,
            };
        });
        expect(reducedStyle.afterAnim).toBe('none');
        expect(reducedStyle.portalTransition).toBeLessThanOrEqual(0.001);
        g.release();
        await expect(portal).toHaveCount(0, { timeout: 10_000 });
        await page.unroute('**/admin/withdrawals*', holdReduced);
    } finally {
        await reduced.context.close();
    }
});

test('A5 (R6/R7) zero toolbar/header/tab overlap across 8 widths, single-line transfer code, compact mobile cards, and Worker 390px containment', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    test.setTimeout(180_000);

    const { context, page, errors } = await openAdminContext(browser, { authState: auth.statePath });
    try {
        const measureListOverlaps = async () => page.evaluate(() => {
            const visible = (el) => {
                const r = el.getBoundingClientRect();
                return r.width > 1 && r.height > 1 && window.getComputedStyle(el).visibility !== 'hidden';
            };
            const overlap = (a, b) => {
                const dx = Math.min(a.right, b.right) - Math.max(a.left, b.left);
                const dy = Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top);
                return dx > 2 && dy > 2 ? { dx: Math.round(dx), dy: Math.round(dy) } : null;
            };
            const controls = Array.from(document.querySelectorAll(
                'main .fi-ta-header-toolbar button, main .fi-ta-header-toolbar input, main .fi-ta-header-toolbar .fi-input-wrp, main .fi-ta-header-toolbar .fi-dropdown-trigger',
            )).filter(visible);
            const heads = Array.from(document.querySelectorAll('main thead th')).filter(visible);
            const tabs = Array.from(document.querySelectorAll('main .fi-tabs-item')).filter(visible);
            const issues = [];
            for (const ctrl of controls) {
                const cr = ctrl.getBoundingClientRect();
                const cLabel = (ctrl.getAttribute('aria-label') || ctrl.textContent || ctrl.className || '').trim().slice(0, 32);
                for (const th of heads) {
                    const hit = overlap(cr, th.getBoundingClientRect());
                    if (hit) issues.push({ type: 'toolbar-vs-th', ctrl: cLabel, target: th.textContent.trim().slice(0, 28), ...hit });
                }
                for (const tab of tabs) {
                    const hit = overlap(cr, tab.getBoundingClientRect());
                    if (hit) issues.push({ type: 'toolbar-vs-tab', ctrl: cLabel, target: tab.textContent.trim().slice(0, 28), ...hit });
                }
            }
            return {
                issues,
                overflow: document.documentElement.scrollWidth - window.innerWidth,
            };
        });

        // 1. Withdrawals across all 8 widths.
        for (const width of [1920, 1440, 1366, 1280, 1024, 820, 390, 320]) {
            await page.setViewportSize({ width, height: width < 500 ? 844 : 900 });
            await gotoAdmin(page, '/admin/withdrawals?tab=pending');
            await expect(page.locator('.fi-ta-row').first()).toBeVisible({ timeout: 15_000 });
            const res = await measureListOverlaps();
            expect(res.issues, `Withdrawals overlap at ${width}px: ${JSON.stringify(res.issues)}`).toEqual([]);
            expect(res.overflow, `Withdrawals overflow at ${width}px`).toBeLessThanOrEqual(1);

            if (width === 1440 || width === 1280) {
                const codeMetrics = await page.evaluate(() => {
                    const cell = Array.from(document.querySelectorAll('.fi-ta-row .fi-ta-cell')).find((el) =>
                        (el.textContent || '').includes('WD-FIX-003'),
                    );
                    if (!cell) return null;
                    const walker = document.createTreeWalker(cell, 4);
                    let node = walker.nextNode();
                    while (node) {
                        if ((node.textContent || '').includes('WD-FIX-003')) {
                            const range = document.createRange();
                            range.selectNodeContents(node);
                            const rects = range.getClientRects();
                            return { lineCount: rects.length, height: Math.round(range.getBoundingClientRect().height) };
                        }
                        node = walker.nextNode();
                    }
                    return null;
                });
                expect(codeMetrics, `WD-FIX-003 cell missing at ${width}px`).toBeTruthy();
                expect(codeMetrics.lineCount, `WD-FIX-003 wrapped into ${codeMetrics.lineCount} lines at ${width}px`).toBe(1);
            }

            if (width === 390) {
                const rowHeights = await page.evaluate(() =>
                    Array.from(document.querySelectorAll('.fi-ta-row')).map((r) => Math.round(r.getBoundingClientRect().height)),
                );
                for (const h of rowHeights) {
                    expect(h, `Mobile withdrawal card too tall (${h}px, expected <=420px)`).toBeLessThanOrEqual(420);
                }
            }
        }

        // 2. Other tabbed lists: VIP Subscriptions, Referrals, Privacy Requests across critical desktop/tablet/mobile widths.
        for (const path of ['/admin/vip-subscriptions', '/admin/referrals', '/admin/privacy-requests']) {
            for (const width of [1440, 1280, 1024, 390]) {
                await page.setViewportSize({ width, height: width < 500 ? 844 : 900 });
                await gotoAdmin(page, path);
                const res = await measureListOverlaps();
                expect(res.issues, `${path} overlap at ${width}px: ${JSON.stringify(res.issues)}`).toEqual([]);
                expect(res.overflow, `${path} overflow at ${width}px`).toBeLessThanOrEqual(1);
            }
        }

        // 3. Worker page at 390x844: NO child clipped past viewport; all buttons clickable inside viewport.
        await page.setViewportSize({ width: 390, height: 844 });
        await gotoAdmin(page, '/admin/shopee-browser-worker');
        const workerAudit = await page.evaluate(() => {
            const innerW = window.innerWidth;
            const heading = Array.from(document.querySelectorAll('main p, main h2, main h3')).find((el) =>
                (el.textContent || '').trim() === 'Phiên Cookie Shopee Affiliate',
            );
            const card = heading?.closest('.rounded-xl, .fi-section, section') || heading?.parentElement;
            const cardRect = card ? card.getBoundingClientRect() : null;
            const clippedChildren = [];
            if (card) {
                for (const el of [card, ...card.querySelectorAll('*')]) {
                    const r = el.getBoundingClientRect();
                    if (r.width <= 0 || r.height <= 0) continue;
                    const inScrollable = Boolean(el.closest('[data-admin-scroll], .overflow-x-auto'));
                    if (!inScrollable && r.right > innerW + 1) {
                        clippedChildren.push({
                            tag: el.tagName,
                            cls: String(el.className || '').slice(0, 60),
                            right: Math.round(r.right),
                            innerW,
                        });
                    }
                }
            }
            const mainButtons = Array.from(document.querySelectorAll('main button, main a.fi-btn'))
                .filter((el) => el.getBoundingClientRect().width > 0 && el.getBoundingClientRect().height > 0)
                .map((el) => {
                    const r = el.getBoundingClientRect();
                    return {
                        label: (el.innerText || el.getAttribute('aria-label') || '').trim().slice(0, 40),
                        left: Math.round(r.left),
                        right: Math.round(r.right),
                    };
                });
            const offscreenButtons = mainButtons.filter((b) => b.left < 0 || b.right > innerW + 1);
            return {
                docOverflow: document.documentElement.scrollWidth - innerW,
                cardRight: cardRect ? Math.round(cardRect.right) : -1,
                clippedChildren: clippedChildren.slice(0, 10),
                offscreenButtons,
            };
        });
        expect(workerAudit.docOverflow).toBeLessThanOrEqual(1);
        expect(workerAudit.cardRight, `Worker Cookie card bleeds to x=${workerAudit.cardRight} > 391`).toBeLessThanOrEqual(391);
        expect(workerAudit.clippedChildren, `Clipped Worker children: ${JSON.stringify(workerAudit.clippedChildren)}`).toEqual([]);
        expect(workerAudit.offscreenButtons, `Offscreen Worker buttons: ${JSON.stringify(workerAudit.offscreenButtons)}`).toEqual([]);

        // 4. Financial & Analytics tables have keyboard-focusable horizontal scroll container on mobile without page overflow.
        for (const reportPath of ['/admin/executive-profit', '/admin/analytics']) {
            await gotoAdmin(page, reportPath);
            await assertNoOverflow(page, `mobile ${reportPath}`);
            const summary = page.locator('details.shopee-admin-analytics__details summary').first();
            if (await summary.isVisible().catch(() => false)) {
                await summary.click();
            }
            const scrollMeta = await page.evaluate(() => {
                const wraps = Array.from(document.querySelectorAll('.shopee-admin-analytics__table-wrap'));
                return wraps.map((w) => ({
                    tabindex: w.getAttribute('tabindex'),
                    overflowX: window.getComputedStyle(w).overflowX,
                    role: w.getAttribute('role'),
                }));
            });
            expect(scrollMeta.length, `${reportPath} should have table-wrap`).toBeGreaterThan(0);
            expect(scrollMeta.every((m) => m.tabindex === '0'), `${reportPath} scroll table wraps must be keyboard-focusable (tabindex="0"): ${JSON.stringify(scrollMeta)}`).toBe(true);
        }

        expect(errors).toEqual([]);
    } finally {
        await context.close();
    }
});

test('A6 (R3) mobile withdrawal approval places member, recipient/bank/account, amounts, and risk/status STRICTLY before decision buttons', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    test.setTimeout(90_000);

    const { context, page, errors } = await openAdminContext(browser, {
        authState: auth.statePath,
        viewport: { width: 390, height: 844 },
        isMobile: true,
        hasTouch: true,
    });
    try {
        // WD-FIX-003 intentionally has a reference format unsupported by VietQR.
        // This verifies manual fallback, not image decoding; the valid QR fixture
        // separately covers failure of an actual image before Alpine initializes.
        await gotoAdmin(page, '/admin/withdrawals/3');
        await expect(page.locator('h1')).toHaveText('Lệnh rút tiền · WD-FIX-003');

        const steps = page.locator('main [data-withdrawal-step]');
        expect(await steps.evaluateAll(nodes => nodes.map(el => el.dataset.withdrawalStep))).toEqual(['identity', 'beneficiary', 'amounts', 'risk-status', 'vietqr', 'decision']);
        const risk = page.locator('[data-withdrawal-step="risk-status"]');
        await expect(risk).toContainText('Cảnh báo rủi ro');
        await expect(risk).toContainText('Chờ duyệt');
        await expect(page.locator('.shopee-vietqr [role="alert"]:visible')).toContainText('Không thể tạo ảnh mã VietQR tự động');
        await expect(page.locator('[data-withdrawal-step="vietqr"]')).toContainText('123400001234');
        await page.screenshot({ path: testInfo.outputPath('mobile-detail-390.png'), fullPage: true });
        const order = await page.evaluate(() => {
            const findByText = (pattern) => {
                const candidates = Array.from(document.querySelectorAll('main *')).filter((el) => {
                    if (el.children.length > 2) return false;
                    const r = el.getBoundingClientRect();
                    return r.width > 0 && r.height > 0 && pattern.test((el.textContent || '').trim());
                });
                return candidates[0] || null;
            };
            const findBtn = (label) => Array.from(document.querySelectorAll('main button')).find((el) =>
                (el.innerText || '').trim() === label && el.getBoundingClientRect().height > 0,
            ) || null;

            const nodes = {
                code: findByText(/^WD-FIX-003$/),
                member: findByText(/\(u\d+\)/),
                recipient: findByText(/NGUYEN VAN AN/),
                bank: findByText(/Vietcombank/),
                account: findByText(/123400001234/),
                gross: findByText(/500\.000/),
                fee: findByText(/4\.000/),
                net: findByText(/496\.000/),
                status: findByText(/Chờ duyệt/),
                approve: findBtn('Đã chuyển khoản'),
                reject: findBtn('Từ chối & Hoàn tiền'),
            };

            const yOf = (el) => (el ? Math.round(el.getBoundingClientRect().top + window.scrollY) : null);
            const precedesInDom = (a, b) => Boolean(a && b && (a.compareDocumentPosition(b) & 4));

            const focusables = Array.from(document.querySelectorAll('main a[href], main button:not([disabled]), main input:not([disabled]), main summary, main [tabindex]:not([tabindex="-1"])'))
                .filter((el) => el.getBoundingClientRect().width > 0 && el.getBoundingClientRect().height > 0);
            const approveTabIdx = nodes.approve ? focusables.indexOf(nodes.approve) : -1;
            const rejectTabIdx = nodes.reject ? focusables.indexOf(nodes.reject) : -1;
            const copyBtns = focusables.filter((el) => /Sao chép/i.test(el.getAttribute('aria-label') || el.innerText || ''));
            const lastCopyTabIdx = copyBtns.length ? Math.max(...copyBtns.map((b) => focusables.indexOf(b))) : -1;

            return {
                y: Object.fromEntries(Object.entries(nodes).map(([k, el]) => [k, yOf(el)])),
                domPrecedesApprove: {
                    code: precedesInDom(nodes.code, nodes.approve),
                    member: precedesInDom(nodes.member, nodes.approve),
                    recipient: precedesInDom(nodes.recipient, nodes.approve),
                    bank: precedesInDom(nodes.bank, nodes.approve),
                    account: precedesInDom(nodes.account, nodes.approve),
                    gross: precedesInDom(nodes.gross, nodes.approve),
                    fee: precedesInDom(nodes.fee, nodes.approve),
                    net: precedesInDom(nodes.net, nodes.approve),
                    status: precedesInDom(nodes.status, nodes.approve),
                },
                domPrecedesReject: {
                    recipient: precedesInDom(nodes.recipient, nodes.reject),
                    net: precedesInDom(nodes.net, nodes.reject),
                },
                tabOrder: { approveTabIdx, rejectTabIdx, lastCopyTabIdx },
            };
        });

        // Visual Y coordinates: ALL critical details MUST appear strictly ABOVE decision buttons.
        for (const key of ['code', 'member', 'recipient', 'bank', 'account', 'gross', 'fee', 'net', 'status']) {
            expect(order.y[key], `Missing element ${key}`).not.toBeNull();
            expect(order.y.approve, 'Missing Đã chuyển khoản button').not.toBeNull();
            expect(order.y[key], `${key} (y=${order.y[key]}) must appear above Đã chuyển khoản (y=${order.y.approve})`).toBeLessThan(order.y.approve);
            expect(order.y[key], `${key} (y=${order.y[key]}) must appear above Từ chối & Hoàn tiền (y=${order.y.reject})`).toBeLessThan(order.y.reject);
            expect(order.domPrecedesApprove[key], `${key} must precede Đã chuyển khoản in DOM order`).toBe(true);
        }
        expect(order.domPrecedesReject.recipient).toBe(true);
        expect(order.domPrecedesReject.net).toBe(true);

        // Exercise native tab stops, not just querySelector/DOM order.
        const copyAccount = page.getByRole('button', { name: 'Sao chép số tài khoản' });
        await copyAccount.focus();
        const walked = [];
        for (let i = 0; i < 10; i++) {
            walked.push(await page.evaluate(() => document.activeElement?.getAttribute('aria-label') || document.activeElement?.innerText?.trim()));
            if (walked.at(-1) === 'Từ chối & Hoàn tiền') break;
            await page.keyboard.press('Tab');
        }
        expect(walked.filter(x => ['Sao chép số tài khoản','Sao chép số tiền thực chuyển','Sao chép nội dung chuyển khoản','Đã chuyển khoản','Từ chối & Hoàn tiền'].includes(x))).toEqual(['Sao chép số tài khoản','Sao chép số tiền thực chuyển','Sao chép nội dung chuyển khoản','Đã chuyển khoản','Từ chối & Hoàn tiền']);
        expect(order.tabOrder.lastCopyTabIdx).toBeGreaterThanOrEqual(0);
        expect(order.tabOrder.approveTabIdx).toBeGreaterThan(order.tabOrder.lastCopyTabIdx);
        expect(order.tabOrder.rejectTabIdx).toBeGreaterThan(order.tabOrder.lastCopyTabIdx);

        // Open confirmation modal, verify details, cancel without mutating financial data.
        const approveBtn = page.getByRole('button', { name: 'Đã chuyển khoản', exact: true });
        await approveBtn.scrollIntoViewIfNeeded();
        await approveBtn.click();
        const modal = page.locator('.fi-modal-window-ctn:visible');
        await expect(modal).toBeVisible();
        await expect(modal).toContainText('WD-FIX-003');
        await expect(modal).toContainText('496.000đ');
        await expect(modal).toContainText('123400001234');
        await expect(modal).toContainText('NGUYEN VAN AN');
        await page.keyboard.press('Escape');
        await expect(modal).toHaveCount(0);
        await expect(approveBtn).toBeFocused();
        await expect(page.locator('.fi-header-subheading')).toContainText('Chờ duyệt');

        await assertNoOverflow(page, 'A6 mobile withdrawal detail');
        expect(errors).toEqual([]);
    } finally {
        await context.close();
    }
});

test('A7 (R8) centered native dialogs, WCAG >=4.5:1 button contrast across themes, visible Vietnamese skip link, and V2 login palette', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Desktop acceptance');
    test.setTimeout(150_000);

    // 1. Native <dialog> centering on desktop (1440x900) and mobile (390x844), plus WCAG contrast on settings & withdrawal buttons in light & dark modes.
    for (const colorScheme of ['light', 'dark']) {
        const session = await openAdminContext(browser, {
            authState: auth.statePath,
            viewport: { width: 1440, height: 900 },
            colorScheme,
        });
        try {
            const { page } = session;

            // Skip link check (first Tab on /admin).
            if (colorScheme === 'light') {
                await gotoAdmin(page, '/admin');
                await page.keyboard.press('Tab');
                const skip = await page.evaluate(() => {
                    const el = document.activeElement;
                    const s = el ? window.getComputedStyle(el) : null;
                    const r = el ? el.getBoundingClientRect() : null;
                    return {
                        tag: el?.tagName,
                        label: (el?.textContent || '').trim(),
                        clip: s?.clip,
                        width: r ? Math.round(r.width) : 0,
                        height: r ? Math.round(r.height) : 0,
                        left: r ? Math.round(r.left) : -1,
                        top: r ? Math.round(r.top) : -1,
                    };
                });
                expect(skip.tag).toBe('A');
                expect(skip.label, 'Skip link must be localized in Vietnamese').not.toMatch(/^Skip to content$/i);
                expect(skip.label).toMatch(/bỏ qua|chuyển tới nội dung|đi tới nội dung/i);
                expect(skip.clip, 'Focused skip link must not be clip: rect(0px, 0px, 0px, 0px)').not.toBe('rect(0px, 0px, 0px, 0px)');
                expect(skip.width, `Focused skip link width too small (${skip.width}px)`).toBeGreaterThanOrEqual(80);
                expect(skip.height, `Focused skip link height too small (${skip.height}px)`).toBeGreaterThanOrEqual(28);
                expect(skip.left).toBeGreaterThanOrEqual(0);
                expect(skip.top).toBeGreaterThanOrEqual(0);

                await page.keyboard.press('Enter');
                await page.waitForTimeout(150);
                const afterSkip = await page.evaluate(() => ({
                    tag: document.activeElement?.tagName,
                    id: document.activeElement?.id,
                    inMain: Boolean(document.activeElement?.closest('main')),
                }));
                expect(afterSkip.tag === 'MAIN' || afterSkip.inMain, `Skip link Enter must focus main content: ${JSON.stringify(afterSkip)}`).toBe(true);
            }

            // Admin Settings: contrast across blue/indigo/clay accents + centered dialogs on desktop & 390px.
            await gotoAdmin(page, '/admin/admin-settings');
            await page.locator('[data-admin-action="font-inc"]').click();

            for (const accent of ['blue', 'indigo', 'clay']) {
                await page.locator(`[data-admin-setting="accent"][data-value="${accent}"]`).click();
                await page.waitForTimeout(80);
                for (const sel of ['[data-admin-action="save-settings"]', '[data-admin-action="open-example-dialog"]']) {
                    const c = await measureContrast(page.locator(sel).first());
                    expect(c.ratio, `${colorScheme}/${accent} ${c.text} contrast ${c.ratio} < 4.5 (${c.colorRaw} on ${c.bgRaw})`).toBeGreaterThanOrEqual(4.5);
                }
                if (accent === 'blue' && colorScheme === 'light') {
                    const saveC = await measureContrast(page.locator('[data-admin-action="save-settings"]').first());
                    expect(saveC.fg.r, 'Blue primary button text must be white (#ffffff)').toBeGreaterThanOrEqual(245);
                    expect(saveC.fg.g).toBeGreaterThanOrEqual(245);
                    expect(saveC.fg.b).toBeGreaterThanOrEqual(245);
                }
            }
            await page.locator('[data-admin-setting="accent"][data-value="blue"]').click();

            // Check #admin-restore-dialog contrast and centering (desktop).
            const assertDialogCentered = async (dialogLocator, label) => {
                await expect(dialogLocator).toBeVisible();
                const box = await dialogLocator.evaluate((el) => {
                    const r = el.getBoundingClientRect();
                    return {
                        left: r.left,
                        top: r.top,
                        right: r.right,
                        bottom: r.bottom,
                        width: r.width,
                        height: r.height,
                        vw: window.innerWidth,
                        vh: window.innerHeight,
                    };
                });
                expect(box.left, `${label} left margin < 12px`).toBeGreaterThanOrEqual(12);
                expect(box.top, `${label} top margin < 12px`).toBeGreaterThanOrEqual(12);
                expect(box.vw - box.right, `${label} right margin < 12px`).toBeGreaterThanOrEqual(12);
                expect(box.vh - box.bottom, `${label} bottom margin < 12px`).toBeGreaterThanOrEqual(12);
                expect(Math.abs((box.left + box.width / 2) - box.vw / 2), `${label} not horizontally centered`).toBeLessThanOrEqual(24);
                expect(Math.abs((box.top + box.height / 2) - box.vh / 2), `${label} not vertically centered`).toBeLessThanOrEqual(48);
            };

            await page.locator('[data-admin-action="open-restore"]').click();
            const restoreDialog = page.locator('#admin-restore-dialog');
            await assertDialogCentered(restoreDialog, `${colorScheme} desktop restore-dialog`);
            const restorePrimary = await measureContrast(restoreDialog.locator('[data-admin-action="confirm-restore"]'));
            expect(restorePrimary.ratio, `${colorScheme} restore primary contrast ${restorePrimary.ratio} < 4.5`).toBeGreaterThanOrEqual(4.5);
            await restoreDialog.locator('[data-admin-action="cancel-restore"]').click();

            // Check #admin-leave-dialog centering (desktop).
            await page.locator('.admin-settings-head .admin-back-link').click();
            const leaveDialog = page.locator('#admin-leave-dialog');
            await assertDialogCentered(leaveDialog, `${colorScheme} desktop leave-dialog`);
            await leaveDialog.locator('[data-admin-action="leave-stay"]').click();

            // Check dialog centering at 390x844 mobile.
            if (colorScheme === 'light') {
                await page.setViewportSize({ width: 390, height: 844 });
                await page.waitForTimeout(120);
                await page.locator('[data-admin-action="open-restore"]').click();
                await assertDialogCentered(restoreDialog, 'mobile-390 restore-dialog');
                await restoreDialog.locator('[data-admin-action="cancel-restore"]').click();
                await page.setViewportSize({ width: 1440, height: 900 });
            }

            await page.locator('[data-admin-action="cancel-settings"]').click();

            // Withdrawal detail: success & danger button contrast >= 4.5 in light and dark modes.
            await gotoAdmin(page, '/admin/withdrawals/3');
            const approveContrast = await measureContrast(page.getByRole('button', { name: 'Đã chuyển khoản', exact: true }));
            const rejectContrast = await measureContrast(page.getByRole('button', { name: 'Từ chối & Hoàn tiền', exact: true }));
            expect(approveContrast.ratio, `${colorScheme} Đã chuyển khoản contrast ${approveContrast.ratio} < 4.5 (${approveContrast.colorRaw} on ${approveContrast.bgRaw})`).toBeGreaterThanOrEqual(4.5);
            expect(rejectContrast.ratio, `${colorScheme} Từ chối & Hoàn tiền contrast ${rejectContrast.ratio} < 4.5 (${rejectContrast.colorRaw} on ${rejectContrast.bgRaw})`).toBeGreaterThanOrEqual(4.5);

            await page.getByRole('button', { name: 'Đã chuyển khoản', exact: true }).click();
            const confirmBtn = page.getByRole('button', { name: 'Xác nhận đã chuyển khoản', exact: true });
            await expect(confirmBtn).toBeVisible();
            const confirmContrast = await measureContrast(confirmBtn);
            expect(confirmContrast.ratio, `${colorScheme} Xác nhận đã chuyển khoản contrast ${confirmContrast.ratio} < 4.5`).toBeGreaterThanOrEqual(4.5);
            await page.keyboard.press('Escape');

            expect(session.errors).toEqual([]);
        } finally {
            await session.context.close();
        }
    }

    // 2. /admin/login uses V2 neutral/blue palette instead of legacy Stone brown / orange in light & dark modes.
    for (const colorScheme of ['light', 'dark']) {
        const guest = await browser.newContext({
            viewport: { width: 1440, height: 900 },
            colorScheme,
            locale: 'vi-VN',
        });
        const page = await guest.newPage();
        try {
            await page.goto(`${ORIGIN}/admin/login`);
            const submit = page.getByRole('button', { name: 'Tiếp tục' });
            await expect(submit).toBeVisible();
            const submitContrast = await measureContrast(submit);
            expect(submitContrast.ratio, `${colorScheme} login button contrast ${submitContrast.ratio} < 4.5`).toBeGreaterThanOrEqual(4.5);

            // Must NOT use legacy Shopee red-orange (#ee4d2d / #d13d22) on login primary button.
            const isLegacyOrange = submitContrast.bg.r >= 180 && submitContrast.bg.g <= 115 && submitContrast.bg.b <= 90;
            expect(isLegacyOrange, `${colorScheme} /admin/login submit button still uses legacy orange (${submitContrast.bgRaw})`).toBe(false);

            if (colorScheme === 'dark') {
                const darkPalette = await page.evaluate(() => {
                    const bodyBg = window.getComputedStyle(document.body).backgroundColor;
                    const mainEl = document.querySelector('.fi-simple-main');
                    const mainBg = mainEl ? window.getComputedStyle(mainEl).backgroundColor : '';
                    return { bodyBg, mainBg };
                });
                expect(darkPalette.bodyBg, 'Dark login body must not use legacy Stone #181716').not.toBe('rgb(24, 23, 22)');
                expect(darkPalette.mainBg, 'Dark login card must not use legacy Stone #232220').not.toBe('rgb(35, 34, 32)');
            }
        } finally {
            await guest.close();
        }
    }
});
