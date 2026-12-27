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

import {
    validateConversionJob,
    sliceUnixRange,
    parsePortalMoney,
    normalizePortalStatus,
    flattenConversionNodes,
    fetchConversionsFromPage,
} from './lg-conversions.mjs';

test('LG conversion job validation and date slicing enforce account lock and bounds',()=>{
    const now=Math.floor(Date.now()/1000);
    const parsed=validateConversionJob({affiliate_id:'12345678901',all_time:true,from_ts:now-86400*90,to_ts:now},'12345678901');
    assert.equal(parsed.all_time,true);
    assert.equal(parsed.page_size,50);
    assert.throws(()=>validateConversionJob({affiliate_id:'99999999999'},'12345678901'),/match/);
    assert.throws(()=>validateConversionJob({affiliate_id:'12345678901',from_ts:now,to_ts:now-10},'12345678901'),/from_ts/);
    assert.throws(()=>validateConversionJob({affiliate_id:'12345678901',from_ts:now-86400*450,to_ts:now},'12345678901'),/maximum/);

    const slices=sliceUnixRange(1700000000,1700000000+86400*65,30);
    assert.equal(slices.length,3);
    assert.equal(slices[0][1],1700000000+86400*65);
    assert.equal(slices[slices.length-1][0],1700000000);
});

test('LG conversion parser handles 10^5 micro-units, caps, MCN fee, and numeric statuses',()=>{
    assert.equal(parsePortalMoney(7000000000,'rest_v3'),70000);
    assert.equal(parsePortalMoney('4050.50','rest_v3'),4050.5);
    assert.equal(parsePortalMoney('45000','graphql'),45000);
    assert.equal(normalizePortalStatus(1),'Pending');
    assert.equal(normalizePortalStatus(2),'Completed');
    assert.equal(normalizePortalStatus(3),'Cancelled');
    assert.equal(normalizePortalStatus(4),'Unpaid');

    const rows=flattenConversionNodes([{
        conversion_id:'CONV1',
        checkout_id:'CHK1',
        utm_content:'a11111111111111111111111111111111-cb-web-l22222222222222222222222222222222',
        click_time:1766000000,
        purchase_time:1766000600,
        buyer_type:'NEW',
        summary:{gross_commission:500000000,capped_commission:400000000,mcn_management_fee:40000000},
        orders:[{
            order_sn:'261227ORD01',
            display_order_status:2,
            complete_time:1766100000,
            items:[
                {item_id:'1001',model_id:'M1',item_name:'Item A',qty:1,actual_amount:10000000000,item_commission:250000000,display_item_status:2},
                {item_id:'1002',model_id:'M2',item_name:'Item B',qty:2,actual_amount:10000000000,item_commission:250000000,display_item_status:2},
            ],
        }],
    }],'rest_v3');

    assert.equal(rows.length,2);
    assert.equal(rows[0].order_sn,'261227ORD01');
    assert.equal(rows[0].status,'Completed');
    assert.equal(rows[0].order_value,100000);
    assert.equal(rows[0].commission,2000);
    assert.equal(rows[0].mcn_fee,200);
    assert.equal(rows[0].net_commission,1800);
    assert.equal(rows[1].qty,2);
    assert.equal(rows[1].net_commission,1800);
});

test('real Chromium: LG conversions fetches REST v3 in-page across pages and falls back to live SPA GraphQL discovery', async()=>{
    const browser=await chromium.launch({headless:true});
    try {
        const page=await browser.newPage();
        const now=Math.floor(Date.now()/1000);
        let restMode=true;
        await page.route('https://affiliate.shopee.vn/**', async route=>{
            const u=new URL(route.request().url());
            if(u.pathname==='/offer/custom_link'){
                return route.fulfill({contentType:'text/html',body:'<html><body>Custom Link</body></html>'});
            }
            if(u.pathname==='/api/v3/report/list'){
                if(!restMode) return route.fulfill({status:404,contentType:'application/json',body:'{"code":404}'});
                const pageNum=Number(u.searchParams.get('page_num')||'1');
                const items=pageNum===1
                    ? [{checkout_id:'C1',purchase_time:now-3600,utm_content:'guest',orders:[{order_sn:'ORD_LG_1',display_order_status:1,items:[{item_id:'111',item_name:'Order 1',qty:1,actual_amount:5000000000,item_commission:500000000}]}]}]
                    : [{checkout_id:'C2',purchase_time:now-7200,utm_content:'guest',orders:[{order_sn:'ORD_LG_2',display_order_status:2,items:[{item_id:'222',item_name:'Order 2',qty:1,actual_amount:8000000000,item_commission:800000000}]}]}];
                return route.fulfill({contentType:'application/json',body:JSON.stringify({code:0,data:{total_count:12,list:pageNum<=2?items:[]}})});
            }
            if(u.pathname==='/report/conversion_report'){
                return route.fulfill({contentType:'text/html',body:`<html><body><script>
                    fetch('/api/v3/gql?q=conversionReport',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({query:'query { conversionReport { nodes { conversionId } } }',variables:{purchaseTimeStart:${now-86400},purchaseTimeEnd:${now},limit:50}})});
                </script></body></html>`});
            }
            if(u.pathname==='/api/v3/gql'){
                return route.fulfill({contentType:'application/json',body:JSON.stringify({
                    data:{conversionReport:{nodes:[{conversionId:'G1',purchaseTime:now-1800,utmContent:'guest',orders:[{orderId:'ORD_GQL_3',orderStatus:'COMPLETED',actualAmount:'90000',items:[{itemId:'333',itemName:'Order 3',qty:1,itemPrice:'90000',itemTotalCommission:'9000'}]}]}],pageInfo:{hasNextPage:false,scrollId:''}}},
                })});
            }
            return route.fulfill({status:404,body:'not found'});
        });

        await page.goto('https://affiliate.shopee.vn/offer/custom_link');
        const res1=await fetchConversionsFromPage(page,{affiliate_id:'12345678901',from_ts:now-86400*5,to_ts:now,page_size:10},'12345678901');
        assert.equal(res1.ok,true);
        assert.equal(res1.navigated,false);
        assert.equal(res1.mode,'rest_v3');
        assert.equal(res1.fetched_pages,2);
        assert.equal(res1.items.length,2);
        assert.equal(res1.items[0].order_sn,'ORD_LG_1');
        assert.equal(res1.items[1].order_sn,'ORD_LG_2');
        assert.equal(res1.items[0].order_value,50000);
        assert.equal(res1.items[0].net_commission,5000);

        restMode=false;
        const res2=await fetchConversionsFromPage(page,{affiliate_id:'12345678901',from_ts:now-86400*5,to_ts:now,page_size:50},'12345678901');
        assert.equal(res2.ok,true);
        assert.equal(res2.navigated,true);
        assert.equal(res2.mode,'graphql');
        assert.equal(res2.items.length,1);
        assert.equal(res2.items[0].order_sn,'ORD_GQL_3');
        assert.equal(res2.items[0].net_commission,9000);
    } finally {await browser.close();}
});
