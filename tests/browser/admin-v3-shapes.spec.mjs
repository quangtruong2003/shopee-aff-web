import { test, expect } from '@playwright/test';
import { readFileSync, writeFileSync } from 'node:fs';
import { ORIGIN, createV2AuthState, openAdminContext, gotoAdmin } from './admin-v2-helpers.mjs';

// Read-only UI cases get one genuine fixture login per worker, then
// independent browser contexts from the immutable saved storage state.
// This does not bypass or reset the real authentication rate limit.
let shapesAuth = null;
async function getShapesAuth(browser) {
    if (!shapesAuth) shapesAuth = await createV2AuthState(browser);
    return shapesAuth;
}
test.afterAll(() => shapesAuth?.cleanup());

const blade = readFileSync(new URL('../../resources/views/filament/partials/admin-skeleton.blade.php', import.meta.url), 'utf8');
const runtime = blade.match(/<script\b[^\n]*>\s*([\s\S]*?)<\/script>/)[1];
const css = readFileSync(new URL('../../public/filament-admin.css', import.meta.url), 'utf8');

async function recordFrame(page, info, name) {
    const path = info.outputPath(name + '.png');
    await page.screenshot({ path });
    await info.attach(name, { path, contentType: 'image/png' });
}

async function recordGeometry(info, name, metrics) {
    const path = info.outputPath(name + '.json');
    writeFileSync(path, JSON.stringify(metrics, null, 2));
    await info.attach(name, { path, contentType: 'application/json' });
}

test('R5 picking up an already busy Filament table only loads its own area', async ({ page }, info) => {
    await page.setContent('<body class="fi-panel-admin"><button id="outside">Giữ focus</button><div class="fi-ta-content-ctn fi-ta-content-loading" aria-busy="true"><table class="fi-ta-table"><thead><tr><th>A</th><th>B</th></tr></thead><tbody><tr><td>1</td><td>2</td></tr></tbody></table></div></body>');
    await page.addStyleTag({ content: css });
    await page.locator('#outside').focus();
    await page.addScriptTag({ content: runtime });
    const overlay = page.locator('.admin-ta-skeleton-overlay');
    await expect(overlay).toBeVisible({timeout:1200});
    await expect(page.locator('#admin-spa-skeleton-portal')).toHaveCount(0);
    await expect(page.locator('#outside')).toBeFocused();
    await recordFrame(page, info, 'attached-already-busy');
    await page.locator('.fi-ta-content-ctn').evaluate(el => {el.removeAttribute('aria-busy');el.classList.remove('fi-ta-content-loading');});
    await expect(overlay).toHaveCount(0);
});

test('R2/R4 held real filter locks stale rows but leaves search, header and prior inert state intact', async ({browser}, info) => {
    const auth = await getShapesAuth(browser);
    const {page,context} = await openAdminContext(browser,{authState:auth.statePath,viewport:{width:1440,height:960}});
    let release, hit;
    const gate = new Promise(resolve=>release=resolve), requested = new Promise(resolve=>hit=resolve);
    try {
        await gotoAdmin(page,'/admin/cashback-orders');
        const search=page.locator('.fi-ta-search-field input[type=search]').first();
        const result=page.locator('.fi-ta-content-ctn tbody').first();
        const stale=result.locator('a[href]:visible,button:visible,input:not([disabled]):visible').first();
        await expect(stale).toBeVisible();
        await stale.evaluate(el=>{el.setAttribute('data-v3-witness','');window.__staleHits=0;
            document.addEventListener('click',e=>{if(e.target.closest('[data-v3-witness]')){window.__staleHits++;e.preventDefault();e.stopImmediatePropagation();}},true);
        });
        await result.evaluate(body=>{
            const ctn=body.closest('.fi-ta-content-ctn');
            const observer=new window.MutationObserver(()=>{
                if (ctn.hasAttribute('aria-busy') && window.__firstBusyLocked===undefined)
                    window.__firstBusyLocked=!!body.querySelector('[data-v3-witness]')?.closest('[inert]');
                if (ctn.querySelector('.admin-ta-skeleton-overlay') && window.__firstPaintLocked===undefined)
                    window.__firstPaintLocked=!!body.querySelector('[data-v3-witness]')?.closest('[inert]');
            });
            observer.observe(ctn,{attributes:true,childList:true,subtree:true});
        });
        let once=false;
        await page.route('**/livewire*/update',async route=>{
            if(!once && route.request().method()==='POST'){once=true;hit();await gate;}
            await route.continue().catch(()=>{});
        });
        await search.fill('V2-MULTI');
        await requested;
        await expect(page.locator('.admin-ta-skeleton-overlay')).toBeVisible();
        await expect(search).toBeFocused();
        expect(await search.evaluate(el=>el.selectionStart)).toBe(8);
        const checks=await page.evaluate(()=>{
            const old=document.querySelector('[data-v3-witness]'), ctn=old.closest('.fi-ta-content-ctn'), r=old.getBoundingClientRect();
            const header=ctn.querySelector('thead'), input=document.querySelector('.fi-ta-search-field input[type=search]');
            const at=document.elementFromPoint(Math.max(0,r.x+r.width/2),Math.max(0,r.y+r.height/2));
            return {firstBusyLocked:window.__firstBusyLocked, firstPaintLocked:window.__firstPaintLocked, locked:!!old.closest('[inert]'), headerLocked:!!header?.closest('[inert]'), inputLocked:!!input.closest('[inert]'),pointer:old.contains(at),x:r.x+r.width/2,y:r.y+r.height/2};
        });
        await recordGeometry(info,'local-pending-interaction',checks);
        expect(checks.firstBusyLocked,'stale rows must be locked from the first semantic busy state').toBe(true);
        expect(checks.firstPaintLocked,'the first painted skeleton must not cover a live row').toBe(true);
        expect(checks.locked,'stale row actions must be natively inert').toBe(true);
        expect(checks.headerLocked||checks.inputLocked||checks.pointer).toBe(false);
        await page.mouse.click(checks.x,checks.y);
        await stale.evaluate(el=>el.focus());
        expect(await stale.evaluate(el=>el===document.activeElement)).toBe(false);
        await search.focus();
        for(const key of ['Tab','Tab','Tab','Shift+Tab','Shift+Tab','Shift+Tab']) {
            await page.keyboard.press(key);
            expect(await page.evaluate(()=>!!document.activeElement.closest('.fi-ta-content-ctn tbody'))).toBe(false);
        }
        await search.focus();
        await page.keyboard.press('Enter');await page.keyboard.press('Space');
        expect(await page.evaluate(()=>window.__staleHits)).toBe(0);
        await search.fill('V2-MULTI');
        release();
        await expect(page.locator('.admin-ta-skeleton-overlay')).toHaveCount(0);
        await expect(result).not.toHaveAttribute('inert','');
        await expect(search).toBeFocused();
    } finally {release();await context.close();}
});

test('R2 a real filter error removes only owned row locks and keeps the search usable', async ({browser})=>{
    const auth=await getShapesAuth(browser), {page,context}=await openAdminContext(browser,{authState:auth.statePath});
    let release;
    const gate=new Promise(resolve=>{release=resolve;});
    try {
        await gotoAdmin(page,'/admin/cashback-orders');
        const search=page.locator('.fi-ta-search-field input[type=search]').first();
        await page.route('**/livewire*/update',async route=>{
            if(route.request().method()==='POST'){await gate;return route.fulfill({status:500,contentType:'application/json',body:'{"message":"Isolated fixture error"}'});}
            return route.continue();
        });
        await search.fill('V2-MULTI');
        await expect(page.locator('.admin-ta-skeleton-overlay')).toBeVisible();
        const row=page.locator('.fi-ta-content-ctn tbody tr').first();
        expect(await row.evaluate(el=>el.inert)).toBe(true);
        release();
        await expect(page.locator('.admin-ta-skeleton-overlay')).toHaveCount(0);
        await expect(row).not.toHaveAttribute('inert','');await expect(search).toBeEnabled();
        await search.focus();await expect(search).toBeFocused();
    } finally {release();await context.close();}
});

test('R2 local table moves focus before locking rows, preserves prior inert rows and unlocks on cancellation', async ({page}) => {
    await page.setContent('<body class="fi-panel-admin"><div class="fi-ta"><div class="fi-ta-search-field"><input type="search"></div><div class="fi-ta-content-ctn"><table class="fi-ta-table"><thead><tr><th><button>Sort</button></th></tr></thead><tbody><tr><td><button id="old">Old</button></td></tr><tr inert><td id="disabled">Disabled</td></tr></tbody></table></div></div></body>');
    await page.addStyleTag({content:css});await page.addScriptTag({content:runtime});
    await page.locator('#old').focus();
    await page.locator('.fi-ta-content-ctn').evaluate(el=>el.setAttribute('aria-busy','true'));
    await expect(page.locator('input[type=search]')).toBeFocused();
    expect(await page.locator('#old').evaluate(el=>!!el.closest('[inert]'))).toBe(true);
    await page.locator('.fi-ta-content-ctn').evaluate(el=>el.removeAttribute('aria-busy'));
    await expect(page.locator('.admin-ta-skeleton-overlay')).toHaveCount(0);
    await expect(page.locator('#old')).toBeEnabled();
    await page.locator('#old').focus();await expect(page.locator('#old')).toBeFocused();
    expect(await page.locator('#disabled').evaluate(el=>!!el.closest('[inert]'))).toBe(true);
});

test('R4 remounting a page must not animate the unchanged desktop sidebar margin', async ({browser},info)=>{
    const auth=await getShapesAuth(browser),{page,context}=await openAdminContext(browser,{authState:auth.statePath,viewport:{width:1920,height:1080}});
    try {
        await gotoAdmin(page,'/admin');
        await page.evaluate(()=>{
            window.__railFrames=[];
            document.addEventListener('livewire:navigated',()=>{
                let frames=0;
                const sample=()=>{
                    const node=document.querySelector('.fi-main-ctn'), region=node.querySelector('.fi-page');
                    window.__railFrames.push({x:region.getBoundingClientRect().x,margin:window.getComputedStyle(node).marginLeft,
                        mode:document.documentElement.dataset.adminSidebar,animations:node.getAnimations().map(a=>a.transitionProperty||a.constructor.name)});
                    if(++frames<18)window.requestAnimationFrame(sample);
                };window.requestAnimationFrame(sample);
            },{once:true});
        });
        await page.evaluate(origin=>window.Livewire.navigate(origin+'/admin/withdrawals'),ORIGIN);
        await page.waitForFunction(()=>window.__railFrames.length>=18);
        const frames=await page.evaluate(()=>window.__railFrames);await recordGeometry(info,'sidebar-frames',frames);
        const left=frames.map(f=>f.x);
        expect(Math.max(...left)-Math.min(...left),'unchanged sidebar cannot drift across the first visible frames').toBeLessThanOrEqual(2);
    } finally {await context.close();}
});

for (const columns of [2, 10]) {
    test(`R4 local overlay mirrors all ${columns} visible columns without moving the surrounding table`, async ({ page }, testInfo) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.setContent('<body class="fi-panel-admin"><button id="outside">Lọc</button><div class="fi-ta-content-ctn"><table class="fi-ta-table"></table></div></body>');
        await page.addStyleTag({ content: css });
        await page.addStyleTag({ content: '.fi-ta-content-ctn { width: 1000px; } .fi-ta-table { width: 100%; table-layout: fixed; border-collapse: collapse; } th, td { border: 0; text-align: left; padding: 3px 5px; } td { height: 42px; }'});
        await page.evaluate((n) => {
            const table = document.querySelector('.fi-ta-table');
            const group = table.appendChild(document.createElement('colgroup'));
            const head = table.createTHead().insertRow();
            const body = table.createTBody();
            for (let i = 0; i < n; i++) {
                const col = group.appendChild(document.createElement('col'));
                col.style.width = i === 0 ? '32px' : ((1000 - 32) / (n - 1)) + 'px';
                head.appendChild(document.createElement('th')).textContent = 'C' + i;
            }
            for (let i = 0; i < 5; i++) {
                const row = body.insertRow();
                for (let j = 0; j < n; j++) row.insertCell().textContent = 'X';
            }
        }, columns);
        await page.addScriptTag({ content: runtime });
        await page.locator('#outside').focus();
        await recordFrame(page, testInfo, 'before-filter');
        await page.locator('.fi-ta-content-ctn').evaluate((el) => el.setAttribute('aria-busy', 'true'));
        const row = page.locator('.admin-ta-skeleton-row').first();
        await expect(row).toBeVisible();
        await recordFrame(page, testInfo, 'during-filter');
        const measurements = await page.evaluate(() => {
            const row = document.querySelector('.admin-ta-skeleton-row');
            const trackWidths = window.getComputedStyle(row).gridTemplateColumns.split(' ').map(parseFloat);
            const actualColumns = Array.from(document.querySelectorAll('th'), h => h.getBoundingClientRect().width);
            const occupied = trackWidths.reduce((sum, width) => sum + width, 0)
                + (trackWidths.length - 1) * parseFloat(window.getComputedStyle(row).columnGap || 0);
            return { actualColumns, trackWidths, occupied, tableWidth: document.querySelector('table').getBoundingClientRect().width };
        });
        await recordGeometry(testInfo, 'column-geometry', measurements);
        expect(measurements.trackWidths).toHaveLength(columns);
        measurements.trackWidths.forEach((v,i) => expect(Math.abs(v - measurements.actualColumns[i])).toBeLessThanOrEqual(2));
        expect(Math.abs(measurements.occupied - measurements.tableWidth)).toBeLessThanOrEqual(2);
        await expect(page.locator('#outside')).toBeFocused();
        await page.locator('.fi-ta-content-ctn').evaluate((el) => el.removeAttribute('aria-busy'));
        await expect(page.locator('.admin-ta-skeleton-overlay')).toHaveCount(0);
        await recordFrame(page, testInfo, 'after-filter');
    });
}

test('R4 revisiting a table uses the visible columns of that destination, not the last page', async ({ browser }, testInfo) => {
    const auth = await getShapesAuth(browser);
    const { page, context } = await openAdminContext(browser, { authState: auth.statePath, viewport: { width: 1920, height: 1080 } });
    let release;
    const gate = new Promise(resolve => { release = resolve; });
    try {
        await gotoAdmin(page, '/admin/withdrawals');
        const colWidths = await page.locator('.fi-ta-table:visible').first().locator('thead tr').last().locator('th:visible').evaluateAll(cols => cols.map(c => c.getBoundingClientRect().width));
        expect(colWidths.length).toBeGreaterThan(0);
        await page.evaluate(origin => window.Livewire.navigate(origin + '/admin'), ORIGIN);
        await expect(page.locator('.admin-overview')).toBeVisible();
        await recordFrame(page, testInfo, 'before-dashboard');
        await page.route('**/admin/withdrawals*', async route => { await gate; await route.continue().catch(() => {}); });
        await page.evaluate(origin => window.Livewire.navigate(origin + '/admin/withdrawals'), ORIGIN);
        const row = page.locator('#admin-spa-skeleton-portal .admin-skel-table-row').first();
        await expect(row).toBeVisible();
        await recordFrame(page, testInfo, 'during-withdrawals');
        const tracks = await row.evaluate(el => window.getComputedStyle(el).gridTemplateColumns.split(' ').map(parseFloat));
        await recordGeometry(testInfo, 'incoming-table-geometry', { colWidths, tracks });
        expect(tracks).toHaveLength(colWidths.length);
        const realTotal = colWidths.reduce((t,n) => t+n, 0);
        const skelTotal = tracks.reduce((t,n) => t+n, 0);
        expect(Math.abs(skelTotal - realTotal), 'whole rendered table').toBeLessThanOrEqual(2);
        colWidths.forEach((width, i) => expect(Math.abs(tracks[i] - width)).toBeLessThanOrEqual(2));
        release();
        await expect(page.locator('.fi-ta-table').first()).toBeVisible();
        await expect(page.locator('#admin-spa-skeleton-portal')).toHaveCount(0);
        await recordFrame(page, testInfo, 'after-withdrawals');
    } finally { release(); await context.close(); }
});
