import test from 'node:test';
import assert from 'node:assert/strict';
import { chromium } from '@playwright/test';
import { validateJob, extractShort, validateConfig, generate } from './worker.mjs';
const job={product_url:'https://shopee.vn/product/123/456',affiliate_id:'12345678901',sub_ids:['user_1','','web','link123','']};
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
