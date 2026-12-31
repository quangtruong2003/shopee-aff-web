import { expect, test } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { mkdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { ORIGIN, createV2AuthState } from './admin-v2-helpers.mjs';

// M01..M36 from the V2 handoff. The 16 settings sections replace one optional route.
// Count named UI *types*, never repeated records, redirects, authorizers or tabs.
const families = [
    '', 'admin-settings', 'cashback-orders', 'import-shopee-report', 'import-batches', 'withdrawals',
    'wallet-transactions', 'users', 'executive-profit', 'vip-subscriptions', 'referrals', 'referral-commissions',
    'vip-plans', 'promo-codes', 'flash-campaigns', 'missions', 'affiliate-accounts', 'converted-links',
    'shopee-browser-worker', 'shopee-worker-console', 'shopee-commission-check', 'addlivetag-tools',
    'shopee-api-data', 'articles', 'article-categories', 'analytics', 'seo-center', 'seo-metadata', 'seo-redirects',
    'legal-documents', 'privacy-requests', 'manage-settings', 'gmail-smtp', 'passkeys', 'admin-audit-logs', 'login',
];
const expectedCounts = [1,1,2,1,2,2,2,2,1,2,2,2,3,3,3,3,3,2,1,1,1,1,1,3,1,1,1,1,1,1,1,16,1,1,2,1];
const sections = ['general','storefront','cashback','withdrawals','shopee','telegram','google','vouchers','seo','analytics','ai','security','margin_guardrails','referral','vip_membership','promotions_missions'];
const ordinal = (index) => String(index + 1).padStart(2,'0');
const shoots = [{ width: 1440, height: 900, scheme:'light' }, { width: 390, height: 844, scheme:'dark' }];
const safeOrigin = new URL(ORIGIN);

function targets() {
    if (safeOrigin.hostname !== 'localhost') throw new Error('Fixture must be loopback.');
    const rows = JSON.parse(execFileSync('php', ['artisan','route:list','--path=admin','--method=GET','--json'], {
        encoding:'utf8', env:{ ...process.env, APP_ENV:'testing', DB_CONNECTION:'sqlite', DB_DATABASE:':memory:', MAIL_MAILER:'array', QUEUE_CONNECTION:'sync' },
    }));
    const cases = [];
    for (const route of rows.filter((r)=>r.uri === 'admin' || r.uri.startsWith('admin/'))) {
        if (route.uri === 'admin/shopee-worker-console/authorize') continue;
        const family = route.uri.split('/')[1] || '', i = families.indexOf(family);
        const id = i<0 ? 'NEW-'+family : 'M'+ordinal(i);
        if (family === 'manage-settings') {
            for (const [j,slug] of sections.entries()) cases.push({id:id+'-S'+ordinal(j), family, url:'/admin/manage-settings/'+slug});
        } else {
            const suffix = route.uri.includes('{record}') ? (route.uri.endsWith('/edit') ? 'edit' : 'view') : route.uri.endsWith('/create') ? 'create' : 'index';
            cases.push({id:id+'-'+suffix,family,url:'/'+route.uri});
        }
    }
    for (const [i,f] of families.entries()) expect(cases.filter((r)=>r.family===f).length,'V2 family '+f).toBeGreaterThanOrEqual(expectedCounts[i]);
    expect(new Set(cases.map((r)=>r.id)).size,'every acceptance row must have a unique ID').toBe(cases.length);
    return cases;
}

async function confine(context) {
    await context.route('**/*', (route) => {
        const url = new URL(route.request().url());
        return ['data:','blob:','about:'].includes(url.protocol) || url.origin===safeOrigin.origin ? route.continue() : route.abort();
    });
}
async function measured(page) {
    return await page.evaluate(async () => {
        await document.fonts.ready;
        await new Promise((done)=>window.requestAnimationFrame(()=>window.requestAnimationFrame(done)));
        const controls=[...document.querySelectorAll('main .fi-ta-header-toolbar button,main .fi-ta-header-toolbar input,main .fi-ta-header-toolbar .fi-input-wrp')];
        const headers=[...document.querySelectorAll('main thead th')], intersections=[];
        for(const c of controls) for(const th of headers) {
            const a=c.getBoundingClientRect(),b=th.getBoundingClientRect();
            const overlapX=Math.min(a.right,b.right,innerWidth)-Math.max(a.left,b.left,0),overlapY=Math.min(a.bottom,b.bottom)-Math.max(a.top,b.top);
            if(overlapX>0 && overlapY>0) intersections.push({control:c.getAttribute('aria-label')||c.tagName,header:th.innerText.trim(),overlapX,overlapY});
        }
        return {url:window.location.pathname,h1:(document.querySelector('h1')?.innerText||'').trim(),viewport:innerWidth,
            // A native vertical scrollbar may reserve 15px. Keep raw geometry and assert strictly zero positive spill.
            clientWidth:document.documentElement.clientWidth,scrollWidth:document.documentElement.scrollWidth,
            overflow:Math.max(0,document.documentElement.scrollWidth-document.documentElement.clientWidth),scheme:document.documentElement.dataset.theme || null,
            title:document.title,intersections,visibleBusy:document.querySelectorAll('main[inert]').length};
    });
}

for (const {width,height,scheme} of shoots) {
    test('A8 matrix: all V2 and new admin screen types, '+width+'px '+scheme,async ({browser}, testInfo)=>{
        test.skip(testInfo.project.name!=='desktop','Own desktop and mobile contexts.');
        test.setTimeout(500_000);
        const cases=targets(), root=testInfo.outputPath('matrix'), records=[];
        mkdirSync(root,{recursive:true});
        const auth=await createV2AuthState(browser);
        const viewport={width,height}, options={viewport,colorScheme:scheme,isMobile:width<500,hasTouch:width<500,locale:'vi-VN',deviceScaleFactor:1};
        const context=await browser.newContext({...options,storageState:auth.statePath}), guest=await browser.newContext(options);
        try {
            await confine(context);await confine(guest);
            const signed=await context.newPage(), login=await guest.newPage();
            for (const row of cases) {
                const page=row.family==='login'?login:signed;
                const r={...row,width,scheme};records.push(r);
                const errors=[];const onError=e=>errors.push(e.message);page.on('pageerror',onError);
                try {
                    let path=row.url;
                    if(path.includes('{record}')) {
                        const base='/admin/'+row.family;
                        await page.goto(ORIGIN+base,{waitUntil:'domcontentloaded'});
                        const re=new RegExp('^'+path.replace('{record}','[0-9]+')+'$');
                        const links=await page.locator('main a[href]').evaluateAll(as=>as.map(a=>new URL(a.href).pathname));
                        path=links.find(h=>re.test(h));
                        if(!path)throw new Error('No fixture detail for '+row.url);
                    }
                    const res=await page.goto(ORIGIN+(row.family==='shopee-worker-console'?'/__fixture/console-grant':path),{waitUntil:'domcontentloaded'});
                    await page.locator('h1:visible').first().waitFor({timeout:6000});
                    if(row.family==='seo-center') await expect(page.getByRole('tabpanel')).toBeVisible();
                    Object.assign(r,{status:res?.status(),...await measured(page),errors});
                    await page.screenshot({path:join(root,row.id+'.jpg'),type:'jpeg',quality:83,timeout:10000});
                    expect(r.status).toBe(200);expect(r.url).toBe(path);expect(r.h1).not.toBe('');
                    expect(r.h1).not.toMatch(/Chưa triển khai|Đang phát triển/i);
                    expect(r.overflow).toBe(0);expect(r.intersections).toEqual([]);expect(r.visibleBusy).toBe(0);
                    expect(r.viewport).toBe(width);expect(errors).toEqual([]);
                    if (!['login','shopee-worker-console'].includes(row.family)) expect(r.scheme).toBe(scheme);
                } catch(e) { r.failure=String(e.message).slice(0,1800); }
                finally {page.off('pageerror',onError);writeFileSync(join(root,'inventory.json'),JSON.stringify(records,null,2));}
            }
            await testInfo.attach('matrix-'+width+'px',{path:join(root,'inventory.json'),contentType:'application/json'});
            expect(records.filter(r=>r.failure).map(r=>[r.id,r.url,r.failure])).toEqual([]);
        } finally {await guest.close();await context.close();auth.cleanup();}
    });
}

const tabCases=[
    ['addlivetag-tools','alt-tab-market','Phân tích thị trường Shopee theo từ khóa','field','marketQuery','bình giữ nhiệt'],
    ['addlivetag-tools','alt-tab-live','Gợi ý sản phẩm gắn giỏ Shopee Live','field','liveQuery','bút thử'],
    ['addlivetag-tools','alt-tab-batch','Tra cứu & tạo link affiliate hàng loạt','field','batchInput','45364504028'],
    ['shopee-api-data','api-tab-offers','Truy vấn offer','field','offerKeyword','áo dài'],
    ['shopee-api-data','api-tab-reports','Báo cáo chuyển đổi','field','reportFrom','2026-12-01'],
    ['shopee-api-data','api-tab-feeds','Danh sách Product Feed','field','datafeedId','FIXTURE_FEED'],
    ['shopee-api-data','api-tab-shortlinks','Tạo shortlink','field','shortUrl','https://shopee.vn/product/123456789/45364504028'],
    ['seo-center','seo-tab-overview','Trạng thái SEO tổng quan','follow','/admin/manage-settings/ai'],
    ['seo-center','seo-tab-google','Google Search Console & GA4','follow','/admin/manage-settings/analytics'],
    ['seo-center','seo-tab-audit','Kiểm toán SEO định kỳ','follow','/admin/manage-settings/seo'],
    ['seo-center','seo-tab-content','Kế hoạch kiểm duyệt & làm mới nội dung','follow','/admin/articles'],
];

for (const {width,height,scheme} of shoots) {
    test('A8 content and local interactions in 11 Shopee/SEO tabs, '+width+'px',async({browser},testInfo)=>{
        test.skip(testInfo.project.name!=='desktop','Own desktop and mobile contexts.');test.setTimeout(200_000);
        const auth=await createV2AuthState(browser),context=await browser.newContext({viewport:{width,height},isMobile:width<500,hasTouch:width<500,colorScheme:scheme,storageState:auth.statePath,locale:'vi-VN'});
        const root=testInfo.outputPath('tabs'),out=[];mkdirSync(root,{recursive:true});
        try{
            await confine(context); const page=await context.newPage();
            for(const [route,id,heading,action,target,value] of tabCases){
                const row={route,id,heading,action,target};out.push(row);
                try{
                    await page.goto(ORIGIN+'/admin/'+route,{waitUntil:'domcontentloaded'});
                    const tab=page.locator('#'+id);await tab.click();await expect(tab).toHaveAttribute('aria-selected','true');
                    const panel=page.getByRole('tabpanel').filter({visible:true}).first();
                    await expect(panel).toHaveAttribute('aria-labelledby',id);
                    await expect(panel.getByRole('heading',{name:heading,exact:false}).first()).toBeVisible();
                    if(action==='field'){
                        const field=panel.locator('[wire\\:model="'+target+'"]');
                        await field.fill(value);await expect(field).toHaveValue(value);
                        // Livewire must keep the edited draft through a server round trip. Do not submit a provider request.
                        const other=page.locator('[role="tab"]').filter({visible:true}).and(page.locator(':not(#'+id+')')).first();
                        await other.click();await expect(other).toHaveAttribute('aria-selected','true');
                        await expect(field).toHaveCount(0);
                        await tab.click();await expect(tab).toHaveAttribute('aria-selected','true');
                        await expect(field).toHaveValue(value);
                        row.observed=await field.inputValue(); row.roundTrip=true;
                    }
                    await page.screenshot({path:join(root,id+'.jpg'),type:'jpeg',quality:83});
                    if(action==='follow'){
                        const link=panel.locator('a').filter({visible:true});const href=await link.evaluateAll(as=>as.map(a=>a.href));
                        const match=href.findIndex(s=>new URL(s).pathname===target);
                        expect(match,'working in-panel link to '+target).toBeGreaterThanOrEqual(0);
                        await link.nth(match).click();await expect.poll(()=>new URL(page.url()).pathname).toBe(target);
                        const h1=page.locator('h1:visible').first();await expect(h1).toBeVisible();row.observed=await h1.innerText();
                    }
                    expect((await measured(page)).overflow).toBe(0);
                }catch(e){row.failure=String(e.message).slice(0,1800);}
                writeFileSync(join(root,'tabs.json'),JSON.stringify(out,null,2));
            }
            await testInfo.attach('tab-actions-'+width,{path:join(root,'tabs.json'),contentType:'application/json'});
            expect(out.filter(r=>r.failure)).toEqual([]);
        }finally{await context.close();auth.cleanup();}
    });
}
