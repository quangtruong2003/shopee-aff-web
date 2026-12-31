import { test, expect } from '@playwright/test';
import { writeFileSync } from 'node:fs';
import { ORIGIN, createV2AuthState, openAdminContext, gotoAdmin } from './admin-v2-helpers.mjs';

// Only the V2 fixture server is used; the gate controls a page GET, never an action or payment.
const routes = [
  ['dashboard', '/admin'], ['table', '/admin/withdrawals'], ['withdrawal-detail', '/admin/withdrawals/3'],
  ['detail', '/admin/cashback-orders/21'], ['form', '/admin/articles/create'],
  ['admin-settings', '/admin/admin-settings'], ['settings', '/admin/manage-settings/general'],
  ['settings-pane', '/admin/manage-settings/telegram'], ['analytics', '/admin/analytics'],
  ['profit', '/admin/executive-profit'], ['import-report', '/admin/import-shopee-report'],
  ['worker', '/admin/shopee-browser-worker'], ['commission-check', '/admin/shopee-commission-check'],
  ['shopee-api', '/admin/shopee-api-data'], ['seo-center', '/admin/seo-center'],
  ['passkeys', '/admin/passkeys'], ['compact-card', '/admin/gmail-smtp'], ['addlivetag', '/admin/addlivetag-tools'],
];

test('R4 family gallery records before/loading/ready and the outer edges plus top landmarks', async ({ browser }, info) => {
    test.setTimeout(240000);
    const auth = await createV2AuthState(browser);
    const viewport = info.project.name === 'desktop' ? {width:1920, height:1080} :
        info.project.name === 'mobile' ? {width:390,height:844} : {width:820,height:1024};
    const { page, context } = await openAdminContext(browser, { authState: auth.statePath, viewport, colorScheme:'dark' });
    // Only the local seeded server can be contacted; external media are isolated placeholders.
    await context.route(/^https?:\/\//, async route=>{
        const url=new URL(route.request().url());
        if (['localhost','127.0.0.1'].includes(url.hostname)) return route.fallback();
        return route.fulfill({status:200,contentType:route.request().resourceType()==='image'?'image/svg+xml':'text/plain',
            body:route.request().resourceType()==='image'?'<svg xmlns="http://www.w3.org/2000/svg" width="8" height="8"></svg>':''});
    });
    const results = [], navigation=[];
    page.on('response',response=>{
        const url=new URL(response.url());
        if (url.origin===ORIGIN && url.pathname.startsWith('/admin')) navigation.push({t:Date.now(),event:'response',path:url.pathname,status:response.status()});
    });
    page.on('requestfailed',request=>{
        const url=new URL(request.url());
        if (url.origin===ORIGIN && url.pathname.startsWith('/admin')) navigation.push({t:Date.now(),event:'requestfailed',path:url.pathname,error:request.failure()?.errorText});
    });
    const capture = async (family, state) => {
        const path = info.outputPath(family+'-'+state+'.png');
        await page.screenshot({ path });
        await info.attach(family+'-'+state, {path,contentType:'image/png'});
    };
    const measure = async (family, loading) => page.evaluate(({family, loading}) => {
        const mobileSection = family === 'settings-pane' && window.matchMedia('(max-width:767px)').matches;
        const region = loading ? document.querySelector('#admin-spa-skeleton-portal .admin-skel-frame') :
            document.querySelector(family === 'settings-pane' && !mobileSection ? '.fi-page-has-sub-navigation .fi-page-content' : '.fi-page');
        if (!region) return null;
        const firstVisible = (selector) => [...region.querySelectorAll(selector)].find(el => {
            const r = el.getBoundingClientRect(); return r.width > 2 && r.height > 2 && window.getComputedStyle(el).visibility !== 'hidden';
        });
        const rect = el => {if(!el)return null;const r=el.getBoundingClientRect();return {x:r.x,y:r.y,right:r.right,w:r.width,h:r.height};};
        const title = loading ? firstVisible('.admin-skel-head, .admin-skel-head-copy') : firstVisible('h1');
        // Compare homologous landmarks, never an arbitrary card against an unrelated form.
        const landmarks = {
            dashboard: ['.admin-skel-ov-cols','.admin-ov-cols'],
            table: ['.admin-skel-tabs','.fi-tabs'],
            'admin-settings': ['.admin-skel-admin-settings-grid','.admin-formgrid'],
            settings: ['.admin-skel-subnav,.admin-skel-settings-picker','.fi-page-sub-navigation-sidebar,.fi-page-sub-navigation-select,.fi-page-sub-navigation-dropdown'],
            'settings-pane': ['.admin-skel-status-banner,.admin-skel-sheet','.shopee-admin-settings__status,.shopee-admin-settings__form'],
            analytics: ['.admin-skel-report-range','.shopee-admin-analytics > .fi-section'],
            profit: ['[data-admin-skel-margin]','.shopee-admin-analytics > .shopee-admin-settings__status'],
            'import-report': ['.admin-skel-sheet','.admin-sync-telemetry'],
            'seo-center': ['.admin-skel-tabs','[role="tablist"]'],
            addlivetag: ['.admin-skel-tabs','[role="tablist"]'],
        };
        const pair = landmarks[family] || ['.admin-skel-sheet','.fi-section'];
        const content = firstVisible(pair[loading ? 0 : 1]);
        const bounds=rect(region);
        if (!loading && mobileSection) {
            const hdr=rect(firstVisible('.fi-header')); bounds.h -= hdr.y-bounds.y; bounds.y=hdr.y;
        }
        return { region:bounds, heading:rect(title), content:rect(content),
            blocks:[...region.querySelectorAll(loading?'[class*=admin-skel-]': 'h1,h2,h3,section,form,[data-admin-page],.fi-ta-ctn,.fi-header,.fi-page-header-main-ctn')]
                .filter(e=>e.getBoundingClientRect().width>8&&e.getBoundingClientRect().height>3)
                .slice(0,36).map(e=>({tag:e.tagName,c:e.className?.baseVal??String(e.className),r:rect(e)}))
        };
    }, { family,loading });
    try {
        await gotoAdmin(page, '/admin/withdrawals');
        for (const [family,path] of routes) {
            await capture(family,'before');
            navigation.push({t:Date.now(),event:'start',family,from:new URL(page.url()).pathname,path});
            let release;
            const gate = new Promise(resolve=>{release=resolve;});
            const uri=ORIGIN+path;
            const handler = async route => {await gate; await route.continue().catch(()=>{});};
            try {
                await page.route(uri,handler);
                await page.evaluate(url=>window.Livewire.navigate(url),uri);
                const portal=page.locator('#admin-spa-skeleton-portal');
                await expect(portal).toHaveAttribute('data-admin-skeleton-archetype',family);
                await capture(family,'loading');
                expect(await portal.locator('.admin-skel-frame [data-archetype]').count(),
                    'a visual template must not contain other destination frames').toBe(1);
                if (family === 'settings-pane' && viewport.width < 768) {
                    const picker=page.locator('.fi-page-sub-navigation-dropdown .fi-dropdown-trigger button:visible').first();
                    await expect(picker).toBeVisible();
                    await picker.focus();await expect(picker).toBeFocused();
                    const state=await picker.evaluate(el=>{
                        const r=el.getBoundingClientRect(),top=document.elementFromPoint(r.x+r.width/2,r.y+r.height/2);
                        return {pickerLocked:!!el.closest('[inert]'),pickerHit:el.contains(top),
                            headerLocked:!!document.querySelector('.fi-page-has-sub-navigation .fi-header')?.inert,
                            paneLocked:!!document.querySelector('.fi-page-has-sub-navigation .fi-page-content')?.inert};
                    });
                    expect(state).toEqual({pickerLocked:false,pickerHit:true,headerLocked:true,paneLocked:true});
                    await page.keyboard.press('Tab');
                    expect(await page.evaluate(()=>!!document.activeElement.closest('.fi-header,.fi-page-content'))).toBe(false);
                }
                const busy=await measure(family,true);
                release();
                await expect(page).toHaveURL(uri);
                await expect(portal).toHaveCount(0);
                await capture(family,'ready');
                const ready=await measure(family,false);
                navigation.push({t:Date.now(),event:'complete',family,path:new URL(page.url()).pathname});
                expect(busy?.region,'measurable pending region: '+family).toBeTruthy();
                expect(ready?.region,'measurable ready region: '+family).toBeTruthy();
                const left=busy.region.x-ready.region.x, right=busy.region.right-ready.region.right, top=busy.region.y-ready.region.y;
                const landmark = busy.content && ready.content ? {x:busy.content.x-ready.content.x,y:busy.content.y-ready.content.y} : null;
                results.push({family,path,busy,ready,delta:{left,right,top,landmark}});
            } finally {release();await page.unroute(uri,handler);}
        }
        const failures=results.map(r=>({family:r.family,...r.delta,heading:r.busy.heading && r.ready.heading ? r.busy.heading.y-r.ready.heading.y : null}))
            .filter(r=>Math.abs(r.left)>2 || Math.abs(r.right)>2 || Math.abs(r.top)>4 || (r.heading!==null && Math.abs(r.heading)>4)
                || !r.landmark || Math.abs(r.landmark.y)>4 || Math.abs(r.landmark.x)>2);
        expect(failures, 'R4 outer edges <=2px and top <=4px (full measured landmarks attached)').toEqual([]);
    } finally {
        const nav=info.outputPath('navigation.json');writeFileSync(nav,JSON.stringify(navigation,null,2));
        await info.attach('navigation', {path:nav,contentType:'application/json'});
        const path=info.outputPath('geometry.json');writeFileSync(path,JSON.stringify(results,null,2));
        await info.attach('geometry', {path,contentType:'application/json'});
        await context.close();auth.cleanup();
    }
});