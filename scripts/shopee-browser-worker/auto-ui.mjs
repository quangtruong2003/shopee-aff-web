const ORIGIN = 'https://affiliate.shopee.vn';
export const ACCOUNT = ORIGIN + '/account_setting';
export const CUSTOM = ORIGIN + '/offer/custom_link';
const SHORT = /^https:\/\/(?:s\.shopee\.vn|shope\.ee|shopee\.ee|vn\.shp\.ee)\/[A-Za-z0-9]+$/;
const fail = code => { throw new Error(code); };
function check(page, path) {
    const url = new URL(page.url());
    if (url.origin !== ORIGIN || url.pathname.replace(/\/$/,'') !== path) fail('login_required');
}
async function go(page, url) {
    await page.goto(url, {waitUntil:'domcontentloaded', timeout:8000});
    check(page, new URL(url).pathname);
}
async function discover(page, mode) {
    return page.evaluate(mode => {
        const visible = e => !!e.getClientRects().length && getComputedStyle(e).visibility !== 'hidden';
        const norm = s => String(s || '').normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLowerCase().replace(/đ/g,'d').replace(/[_-]/g,' ').replace(/\s+/g,' ').trim();
        const label = e => {
            const ids=(e.getAttribute('aria-labelledby') || '').split(/\s+/).filter(Boolean);
            const refs=ids.map(id=>document.getElementById(id)?.textContent || '');
            const direct=[e.getAttribute('aria-label'),e.getAttribute('placeholder'),e.getAttribute('name'),e.id,...refs,...Array.from(e.labels || [],x=>x.textContent)];
            return direct.map(norm).filter(Boolean);
        };
        const controls=Array.from(document.querySelectorAll('input:not([type=hidden]):not([type=password]),textarea')).filter(visible);
        // Inspect only an individual label's nearby row, never whole account/profile text.
        const labels=Array.from(document.querySelectorAll('label,span,div,p,td,th')).filter(e=>visible(e)&&e.children.length===0);
        function near(e, re) {
            for(let p=e.parentElement,i=0;p&&i<3;p=p.parentElement,i++){
                const fields=Array.from(p.querySelectorAll('input:not([type=hidden]):not([type=password]),textarea')).filter(visible);
                if(fields.length!==1||fields[0]!==e) continue;
                if(labels.some(l=>p.contains(l)&&re.test(norm(l.textContent)))) return true;
            }
            return false;
        }
        const css=e=>{
            const path=[];
            for(let n=e;n&&n.nodeType===1;n=n.parentElement){
                if(n.id&&document.querySelectorAll('#'+CSS.escape(n.id)).length===1){path.unshift('#'+CSS.escape(n.id));break;}
                let i=1;for(let p=n.previousElementSibling;p;p=p.previousElementSibling)if(p.localName===n.localName)i++;
                path.unshift(n.localName+':nth-of-type('+i+')');
            }
            return path.join(' > ');
        };
        const matching=(re, elements=controls)=>elements.filter(e=>label(e).some(s=>re.test(s))||near(e,re));
        const accountRe=/^(?:affiliate id|ma affiliate|ma tiep thi|ma doi tac)\s*:?$/;
        if(mode==='account'){
            const found=matching(accountRe).filter(e=>/^[0-9]{5,20}$/.test(e.value.trim()));
            if(found.length!==1) return null;
            return {id:found[0].value.trim()};
        }
        const writable=controls.filter(e=>!e.disabled&&!e.readOnly);
        const product=matching(/(?:product|shopee|san pham).*(?:url|link|lien ket)|(?:url|link|lien ket).*(?:product|shopee|san pham)|^(?:url|link|origin url|original link|duong dan)$/,writable);
        const subIds=Array.from({length:5},(_,i)=>matching(new RegExp('(?:^|\\b)sub\\s*id\\s*'+(i+1)+'(?:\\b|$)'),writable));
        const buttons=Array.from(document.querySelectorAll('button,[role=button],input[type=submit]')).filter(e=>visible(e)&&!e.disabled);
        const buttonText=e=>norm(e.getAttribute('aria-label')||e.value||e.textContent);
        const submit=buttons.filter(e=>/^(?:generate(?: link)?|get link|convert(?: link)?|create link|tao(?: link| lien ket)|lay link|chuyen doi(?: link)?)$/.test(buttonText(e)));
        const expand=buttons.filter(e=>/^(?:add sub ?id(?:s)?|sub ?id(?:s)?|advanced(?: settings)?|them sub ?id|cai dat nang cao)$/.test(buttonText(e)));
        return {product:product.map(css),subIds:subIds.map(xs=>xs.map(css)),submit:submit.map(css),expand:expand.map(css)};
    },mode);
}
async function waitAccount(page) {
    for(let i=0;i<20;i++){
        check(page,'/account_setting');
        const data=await discover(page,'account');
        if(data) return data.id;
        await page.waitForTimeout(250);
    }
    fail('account_not_detected');
}
export async function readCurrentAccount(page) {
    check(page, '/account_setting');
    const data = await discover(page, 'account');
    return data?.id || null;
}
export async function detectAccount(page) {
    await go(page, ACCOUNT);
    return waitAccount(page);
}
async function form(page) {
    let expanded=false;
    for(let i=0;i<16;i++){
        check(page,'/offer/custom_link');
        const f=await discover(page,'form');
        if(f.product.length===1&&f.submit.length===1&&f.subIds.every(x=>x.length===1)){
            const fields=[f.product[0],...f.subIds.map(x=>x[0])];
            if(new Set(fields).size===6) return {product:fields[0],subIds:fields.slice(1),submit:f.submit[0]};
        }
        if(!expanded&&f.expand.length===1&&f.subIds.some(x=>x.length===0)){
            expanded=true;
            await page.locator(f.expand[0]).click({timeout:1500});
        }
        await page.waitForTimeout(200);
    }
    fail('unsupported_form');
}
export async function verifyForm(page) {
    await go(page,CUSTOM);
    return form(page);
}
async function shortValues(page) {
    return page.evaluate(() => {
        const re=/^https:\/\/(?:s\.shopee\.vn|shope\.ee|shopee\.ee|vn\.shp\.ee)\/[A-Za-z0-9]+$/;
        const visible=e=>!!e.getClientRects().length&&getComputedStyle(e).visibility!=='hidden';
        const result=[];
        for(const e of document.querySelectorAll('input:not([type=password]),textarea,a,span,p,div')){
            if(!visible(e)) continue;
            const v=(['INPUT','TEXTAREA'].includes(e.tagName)?e.value:e.tagName==='A'?e.getAttribute('href'):e.children.length===0?e.textContent:'')?.trim();
            if(v&&re.test(v)) result.push(v);
        }
        return [...new Set(result)];
    });
}
async function shortValuesFast(page) {
    return page.evaluate(() => {
        const re=/^https:\/\/(?:s\.shopee\.vn|shope\.ee|shopee\.ee|vn\.shp\.ee)\/[A-Za-z0-9]+$/;
        const visible=e=>{const r=e.getBoundingClientRect();return r.width>0&&r.height>0&&getComputedStyle(e).visibility!=='hidden';};
        const result=[];
        for(const e of document.querySelectorAll('input:not([type=password]),textarea,a')){
            if(!visible(e)) continue;
            const v=(['INPUT','TEXTAREA'].includes(e.tagName)?e.value:e.getAttribute('href'))?.trim();
            if(v&&re.test(v)) result.push(v);
        }
        if(!result.length){
            for(const e of document.querySelectorAll('span,p,div')){
                if(e.children.length||!visible(e)) continue;
                const v=e.textContent?.trim();
                if(v&&re.test(v)) result.push(v);
            }
        }
        return [...new Set(result)];
    });
}
export async function generateAutoFast(page, job, form) {
    check(page,'/offer/custom_link');
    if(!form||typeof form.product!=='string'||typeof form.submit!=='string'||!Array.isArray(form.subIds)||form.subIds.length!==5) fail('unsupported_form');
    const selectors=[form.product,...form.subIds];
    const values=[job.product_url,...job.sub_ids];
    const filled=await page.evaluate(({selectors,values})=>{
        for(let i=0;i<selectors.length;i++){
            const el=document.querySelector(selectors[i]);
            if(!el) return {ok:false,missing:i};
            const proto=el.tagName==='TEXTAREA'?HTMLTextAreaElement.prototype:HTMLInputElement.prototype;
            Object.getOwnPropertyDescriptor(proto,'value').set.call(el,values[i]);
            el.dispatchEvent(new Event('input',{bubbles:true}));
            el.dispatchEvent(new Event('change',{bubbles:true}));
        }
        return {ok:true};
    },{selectors,values});
    if(!filled.ok) fail('field_missing');
    await page.waitForTimeout(60);
    const actual=await page.evaluate(selectors=>selectors.map(selector=>document.querySelector(selector)?.value??null),selectors);
    for(let i=0;i<actual.length;i++) if(actual[i]!==values[i]) fail(i===0?'product_changed':'tracking_changed');
    const before=await shortValuesFast(page);
    check(page,'/offer/custom_link');
    const clicked=await page.evaluate(selector=>{
        const el=document.querySelector(selector);
        if(!el) return false;
        el.click();
        return true;
    },form.submit);
    if(!clicked) fail('unsupported_form');
    for(let i=0;i<40;i++){
        check(page,'/offer/custom_link');
        const fresh=(await shortValuesFast(page)).filter(x=>!before.includes(x));
        if(fresh.length>1) fail('ambiguous_result');
        if(fresh.length===1&&SHORT.test(fresh[0])) return fresh[0];
        await page.waitForTimeout(100);
    }
    fail('no_fresh_result');
}
export async function generateAuto(page, job) {
    const id=await detectAccount(page);
    if(id!==job.affiliate_id) fail('account_mismatch');
    const f=await verifyForm(page);
    const inputs=[f.product,...f.subIds], values=[job.product_url,...job.sub_ids];
    for(let i=0;i<inputs.length;i++) await page.locator(inputs[i]).fill(values[i],{timeout:2000});
    for(let i=0;i<inputs.length;i++) if(await page.locator(inputs[i]).inputValue()!==values[i]) fail('tracking_changed');
    const before=await shortValues(page);
    check(page,'/offer/custom_link');
    await page.locator(f.submit).click({timeout:2000});
    for(let i=0;i<25;i++){
        check(page,'/offer/custom_link');
        const fresh=(await shortValues(page)).filter(x=>!before.includes(x));
        if(fresh.length>1) fail('ambiguous_result');
        if(fresh.length===1&&SHORT.test(fresh[0])) return fresh[0];
        await page.waitForTimeout(200);
    }
    fail('no_fresh_result');
}
