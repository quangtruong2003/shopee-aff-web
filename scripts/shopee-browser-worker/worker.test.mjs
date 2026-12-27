import test from 'node:test';
import assert from 'node:assert/strict';
import { chromium } from '@playwright/test';
import { detectAccount, verifyForm, generateAuto, generateAutoFast } from './auto-ui.mjs';
import { validateJob, extractShort, validateConfig, generate, chromeLaunchArgs } from './worker.mjs';
const job={product_url:'https://shopee.vn/product/123/456',affiliate_id:'12345678901',sub_ids:['user_1','','web','link123','']};
test('Chrome launches with a fixed loopback port and no Playwright automation flags',()=>{
    const args=chromeLaunchArgs('C:\\profile', 43123);
    assert.ok(args.includes('--remote-debugging-port=43123'));
    assert.ok(args.includes('--user-data-dir=C:\\profile'));
    assert.ok(!args.some(a=>a.startsWith('--remote-debugging-pipe')));
    assert.ok(!args.includes('--enable-automation'));
    assert.ok(!args.some(a=>a.includes('AutomationControlled')));
});
test('preserves all five slots including empty interior slot',()=>assert.deepEqual(validateJob(job,job.affiliate_id),job));
test('rejects wrong account, malformed URL and mutated tracking',()=>{
    assert.throws(()=>validateJob(job,'12345678902'));
    for (const product_url of ['https://evil.example/product/123/456','https://shopee.vn/product/123/456?x=1','https://shopee.vn/product/123/456\n']) {
        assert.throws(()=>validateJob({...job,product_url},job.affiliate_id));
    }
    assert.throws(()=>validateJob({...job,sub_ids:['a','b','c','d','bad-value']},job.affiliate_id));
    assert.throws(()=>validateJob({...job,sub_ids:['a','b']},job.affiliate_id));
});
test('only official short link shapes',()=>{
    assert.equal(extractShort('https://s.shopee.vn/Ab123'),'https://s.shopee.vn/Ab123');
    for(const url of ['https://s.shopee.vn/an_redir?origin_link=x','https://evil.example/abc','https://s.shopee.vn.evil.example/abc','https://s.shopee.vn/abc?x=1']) assert.throws(()=>extractShort(url));
});
test('account URL and unique selectors required',()=>{
    const c={affiliateId:job.affiliate_id,accountUrl:'https://affiliate.shopee.vn/account',selectors:{accountId:'#id',product:'#product',subIds:['#a','#b','#c','#d','#e'],submit:'#submit',result:'#result'}};
    assert.equal(validateConfig(c),c);
    assert.throws(()=>validateConfig({...c,accountUrl:'https://evil.example/account'}));
    assert.throws(()=>validateConfig({...c,selectors:{...c.selectors,subIds:['#a','#a','#c','#d','#e']}}));
});

test('real Chromium: fills exact slots, reads fresh result and rejects wrong account', async()=>{
    const browser=await chromium.launch({headless:true});
    try {
        const page=await browser.newPage();
        const c={affiliateId:job.affiliate_id,accountUrl:'https://affiliate.shopee.vn/account',selectors:{accountId:'#id',product:'#product',subIds:['#a','#b','#c','#d','#e'],submit:'#submit',result:'#result'}};
        let account=job.affiliate_id;
        let stale=false;
        await page.route('https://affiliate.shopee.vn/**', async route=>{
            const path=new URL(route.request().url()).pathname;
            const form='<textarea id="product"></textarea>'+['a','b','c','d','e'].map(id=>'<input id="'+id+'">').join('')+'<button id="submit">Generate</button><input id="result" value="'+(stale?'https://s.shopee.vn/Old123':'')+'"><script>document.querySelector("#submit").onclick=()=>document.querySelector("#result").value="https://s.shopee.vn/Ab123";</script>';
            await route.fulfill({contentType:'text/html',body:path==='/account'?'<span id="id">'+account+'</span>':form});
        });
        assert.equal(await generate(page,c,job),'https://s.shopee.vn/Ab123');
        assert.deepEqual(await Promise.all(c.selectors.subIds.map(s=>page.locator(s).inputValue())),job.sub_ids);
        stale=true;
        await assert.rejects(()=>generate(page,c,job),/stale_result/);
        account='99999999999';
        await assert.rejects(()=>generate(page,c,job),/account_mismatch/);
    } finally {await browser.close();}
});

test('auto UI recognizes disabled account field, exact named slots and new short link', async()=>{
    const browser=await chromium.launch({headless:true});
    try{
        const page=await browser.newPage();
        let account=job.affiliate_id, duplicate=false, stale=false;
        await page.route('https://affiliate.shopee.vn/**',async route=>{
            const path=new URL(route.request().url()).pathname;
            const form='<label>Product link<textarea id="p"></textarea></label><button id="expand">Add Sub ID</button><section id="slots" hidden>'+
                [1,2,3,4,5].map(i=>'<label>Sub ID '+i+'<input id="slot'+i+'"></label>').join('')+
                '</section><button id="submit">Get Link</button><input id="result" readonly value="'+(stale?'https://s.shopee.vn/Old123':'')+'">'+
                (duplicate?'<input placeholder="Sub ID 1">':'')+
                '<script>document.querySelector("#expand").onclick=()=>document.querySelector("#slots").hidden=false;document.querySelector("#submit").onclick=()=>{if(!'+stale+')document.querySelector("#result").value="https://s.shopee.vn/Ab123"};</script>';
            await route.fulfill({contentType:'text/html',body:path==='/account_setting'?'<div><label>Affiliate ID</label><div><input disabled value="'+account+'"></div></div>':form});
        });
        assert.equal(await detectAccount(page),job.affiliate_id);
        assert.equal((await verifyForm(page)).subIds.length,5);
        assert.equal(await generateAuto(page,job),'https://s.shopee.vn/Ab123');
        assert.deepEqual(await Promise.all([1,2,3,4,5].map(i=>page.locator('#slot'+i).inputValue())),job.sub_ids);
        account='99999999999'; await assert.rejects(()=>generateAuto(page,job),/account_mismatch/);
        account=job.affiliate_id; duplicate=true; await assert.rejects(()=>verifyForm(page),/unsupported_form/);
        duplicate=false; stale=true; await assert.rejects(()=>generateAuto(page,job),/no_fresh_result/);
    }finally{await browser.close();}
});

test('auto UI fast path fills cached form and reads fresh short link', async()=>{
    const browser=await chromium.launch({headless:true});
    try{
        const page=await browser.newPage();
        await page.route('https://affiliate.shopee.vn/**',async route=>{
            const body='<label>Product link<textarea id="p"></textarea></label>'+
                [1,2,3,4,5].map(i=>'<label>Sub ID '+i+'<input id="slot'+i+'"></label>').join('')+
                '<button id="submit">Get Link</button><input id="result" readonly value="https://s.shopee.vn/Old123">'+
                '<script>document.querySelector("#submit").onclick=()=>document.querySelector("#result").value="https://s.shopee.vn/Ab123";</script>';
            await route.fulfill({contentType:'text/html',body});
        });
        const form=await verifyForm(page);
        assert.equal(await generateAutoFast(page,job,form),'https://s.shopee.vn/Ab123');
        assert.deepEqual(await Promise.all([1,2,3,4,5].map(i=>page.locator('#slot'+i).inputValue())),job.sub_ids);
        assert.equal(await page.locator('#p').inputValue(),job.product_url);
    }finally{await browser.close();}
});

import { adaptPage } from './lg-page.mjs';
test('LG adapter preserves exact field values and timeout semantics', async()=>{
    const recorded=[];
    const raw={
        url:()=> 'https://affiliate.shopee.vn/account_setting',
        goto:async(url,options)=>recorded.push(['goto',url,options]),
        evaluate:async(fn,arg)=>recorded.push(['evaluate',arg]),
        locator:selector=>({setTimeout:timeout=>({click:async()=>recorded.push(['click',selector,timeout])})}),
        $eval:async(selector,fn)=>fn({value:'exact_1'}),
    };
    const page=adaptPage(raw);
    await page.locator('#sub1').fill('exact_1',{timeout:1500});
    await page.locator('#submit').click({timeout:2000});
    assert.equal(await page.locator('#sub1').inputValue(),'exact_1');
    assert.deepEqual(recorded,[['evaluate',{selector:'#sub1',value:'exact_1',timeout:1500}],['click','#submit',2000]]);
});

import {grantVerifier} from './lg-console.mjs';
import {createHmac} from 'node:crypto';
test('LG console grants are short lived, signed and single use',()=>{
    const token='test-only-token', now=1800000000;
    const verify=grantVerifier(token,()=>now);
    const grant=(expires,nonce)=>expires+'.'+nonce+'.'+createHmac('sha256',token).update('lg-console:'+expires+'.'+nonce).digest('hex');
    const valid=grant(now+20,'a'.repeat(32));
    assert.equal(verify(valid.slice(0,-1)+'z'),false);
    assert.equal(verify(grant(now-1,'b'.repeat(32))),false);
    assert.equal(verify(grant(now+60,'c'.repeat(32))),false);
    assert.equal(verify(valid),true);
    assert.equal(verify(valid),false);
});
