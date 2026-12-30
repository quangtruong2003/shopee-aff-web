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
    parsePortalMoneyWithUnit,
    normalizePortalStatus,
    normalizeItemImageUrl,
    flattenConversionNodes,
    fetchConversionsFromPage,
    buildConversionsSuccessEnvelope,
    buildConversionsErrorEnvelope,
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

test('negative Vietnamese status phrases are not classified as cancelled or invalid',()=>{
    assert.notEqual(normalizePortalStatus('Không gian lận'),'Invalid');
    assert.notEqual(normalizePortalStatus('Chưa hủy'),'Cancelled');
    assert.notEqual(normalizePortalStatus('Không hoàn tiền'),'Cancelled');
    assert.equal(normalizePortalStatus('Không hợp lệ'),'Invalid');
    assert.equal(normalizePortalStatus('Đã hủy'),'Cancelled');
    assert.equal(normalizePortalStatus('Chưa thanh toán'),'Unpaid');
    assert.equal(normalizePortalStatus('Đã hoàn thành'),'Completed');
});

test('multi-word Vietnamese negations and underscored statuses are not misclassified',()=>{
    for (const phrase of [
        'Không có dấu hiệu gian lận',
        'Không phải gian lận',
        'Chưa bị hủy',
        'Chưa bị hủy đơn',
        'Không hoàn tiền',
    ]) {
        const result = normalizePortalStatus(phrase);
        assert.notEqual(result, 'Invalid', phrase);
        assert.notEqual(result, 'Cancelled', phrase);
    }
    for (const phrase of ['non_fraud', 'not_fraud', 'not_cancelled', 'non_cancelled']) {
        const result = normalizePortalStatus(phrase);
        assert.notEqual(result, 'Invalid', phrase);
        assert.notEqual(result, 'Cancelled', phrase);
    }
    assert.equal(normalizePortalStatus('Không hợp lệ'), 'Invalid');
    assert.equal(normalizePortalStatus('Đã hủy'), 'Cancelled');
    assert.equal(normalizePortalStatus('Đã hủy, không hoàn tiền'), 'Cancelled');
    assert.equal(normalizePortalStatus('Chưa thanh toán'), 'Unpaid');
    assert.equal(normalizePortalStatus('Không hoàn thành'), 'Pending');
});

test('truncated REST window persists a page cursor and resumes without refetching earlier pages',async()=>{
    const now=Math.floor(Date.now()/1000);
    const total=25;
    const pageSize=10;
    const seenPages=[];
    const rawPage={
        url:()=> 'https://affiliate.shopee.vn/report/conversion_report',
        on:()=>{},
        off:()=>{},
        goto:async()=>{},
        evaluate:async (fn,arg)=>{
            const url=new URL(arg.url);
            const pageNum=Number(url.searchParams.get('page_num')||1);
            seenPages.push(pageNum);
            const start=(pageNum-1)*pageSize;
            const count=Math.max(0, Math.min(pageSize, total-start));
            const list=Array.from({length:count},(_,index)=>{
                const n=start+index+1;
                return {
                    checkout_id:'CHK_CUR_'+n,
                    purchase_time:now-n,
                    utm_content:'guest',
                    orders:[{
                        order_sn:'CUR_'+String(n).padStart(2,'0'),
                        display_order_status:1,
                        items:[{
                            item_id:String(5000+n),
                            item_name:'Cursor item '+n,
                            qty:1,
                            actual_amount:1000000000,
                            item_commission:100000000,
                        }],
                    }],
                };
            });
            return {ok:true,status:200,redirected:false,url:arg.url,json:{code:0,data:{total_count:total,list}}};
        },
    };
    const baseJob={affiliate_id:'12345678901',all_time:true,from_ts:now-86400*10,to_ts:now,page_size:pageSize,max_pages:2};

    const first=await fetchConversionsFromPage(rawPage,baseJob,'12345678901');
    assert.equal(first.truncated,true);
    assert.equal(first.fetched_pages,2);
    assert.equal(first.items.length,20);
    assert.ok(first.cursor);
    assert.equal(first.cursor.from_ts,baseJob.from_ts);
    assert.equal(first.cursor.to_ts,baseJob.to_ts);
    assert.equal(first.cursor.windows[0].page,3);
    assert.deepEqual(seenPages,[1,2]);

    assert.throws(()=>validateConversionJob({...baseJob,cursor:{from_ts:baseJob.from_ts,to_ts:baseJob.to_ts,windows:[{start:baseJob.from_ts,end:baseJob.to_ts,page:0}]}},'12345678901'),/cursor/);

    const second=await fetchConversionsFromPage(rawPage,{...baseJob,cursor:first.cursor},'12345678901');
    assert.equal(second.truncated,false);
    assert.equal(second.cursor,null);
    assert.equal(second.fetched_pages,1);
    assert.equal(second.items.length,5);
    assert.deepEqual(seenPages,[1,2,3]);
    const ids=[...first.items,...second.items].map(item=>item.order_sn);
    assert.equal(new Set(ids).size,25);
});

test('cursor advances across time slices within the per-run page budget',async()=>{
    const now=Math.floor(Date.now()/1000);
    const requestedRanges=[];
    const rawPage={
        url:()=> 'https://affiliate.shopee.vn/report/conversion_report',
        on:()=>{},
        off:()=>{},
        goto:async()=>{},
        evaluate:async (fn,arg)=>{
            const url=new URL(arg.url);
            const from=Number(url.searchParams.get('purchase_time_s'));
            const to=Number(url.searchParams.get('purchase_time_e'));
            requestedRanges.push([from,to]);
            return {ok:true,status:200,redirected:false,url:arg.url,json:{code:0,data:{total_count:1,list:[{
                checkout_id:'BUDGET_'+from,
                purchase_time:to,
                utm_content:'guest',
                orders:[{order_sn:'BUDGET_'+from,display_order_status:1,items:[{item_id:'777',item_name:'Budget item',qty:1,actual_amount:1000000000,item_commission:100000000}]}],
            }]}}};
        },
    };
    const job={affiliate_id:'12345678901',all_time:true,from_ts:now-86400*40,to_ts:now,page_size:10,max_pages:5,max_total_pages:1};

    const first=await fetchConversionsFromPage(rawPage,job,'12345678901');
    assert.equal(first.truncated,true);
    assert.equal(first.items.length,1);
    assert.ok(first.cursor);
    assert.equal(first.cursor.windows.length,1);
    assert.equal(first.cursor.windows[0].page,1);
    assert.ok(first.cursor.windows[0].start <= first.cursor.windows[0].end);
    assert.ok(first.cursor.windows[0].end < requestedRanges[0][0]);

    const second=await fetchConversionsFromPage(rawPage,{...job,cursor:first.cursor},'12345678901');
    assert.equal(second.truncated,false);
    assert.equal(second.cursor,null);
    assert.equal(second.items.length,1);
    assert.notEqual(second.items[0].order_sn,first.items[0].order_sn);
});

test('GraphQL windows over the page cap split by time without duplicating partial rows',async()=>{
    const now=Math.floor(Date.now()/1000);
    const handlers=[];
    const gql = (start, end) => ({
        data:{conversionReport:{
            nodes:[{
                conversionId:'CONV_'+start,
                purchaseTime:start,
                utmContent:'guest',
                orders:[{
                    orderId:'GQL_'+start+'_'+end,
                    orderStatus:'COMPLETED',
                    actualAmount:'90000',
                    items:[{itemId:'333',itemName:'Split item',qty:1,itemPrice:'90000',itemTotalCommission:'9000'}],
                }],
            }],
            pageInfo:{hasNextPage:end-start > 20*86400, scrollId:end-start > 20*86400 ? 'SCROLL_NEXT' : ''},
        }},
    });
    const rawPage={
        url:()=> 'https://affiliate.shopee.vn/offer/custom_link',
        on:(event,handler)=>{ if(event==='response') handlers.push(handler); },
        off:(event,handler)=>{ const i=handlers.indexOf(handler); if(i>=0) handlers.splice(i,1); },
        goto:async url=>{
            for(const handler of [...handlers]){
                await handler({
                    url:()=> 'https://affiliate.shopee.vn/api/v3/gql?q=conversionReport',
                    status:()=>200,
                    headers:()=>({'content-type':'application/json'}),
                    json:async()=>({data:{conversionReport:{nodes:[],pageInfo:{hasNextPage:false,scrollId:''}}}}),
                    request:()=>({
                        method:()=> 'POST',
                        postData:()=>JSON.stringify({
                            query:'query { conversionReport { nodes { conversionId } } }',
                            variables:{purchaseTimeStart:0,purchaseTimeEnd:0,limit:50},
                        }),
                    }),
                });
            }
            return true;
        },
        evaluate:async (fn,arg)=>{
            const url=new URL(arg.url);
            if(url.pathname==='/api/v3/report/list'){
                return {ok:true,status:404,redirected:false,url:arg.url,json:{code:404}};
            }
            const body=JSON.parse(arg.init.body);
            const {purchaseTimeStart,purchaseTimeEnd}=body.variables;
            return {ok:true,status:200,redirected:false,url:arg.url,json:gql(purchaseTimeStart,purchaseTimeEnd)};
        },
    };
    const result=await fetchConversionsFromPage(
        rawPage,
        {affiliate_id:'12345678901',all_time:true,from_ts:now-86400*29,to_ts:now,page_size:50,max_pages:1},
        '12345678901',
    );
    assert.equal(result.truncated,false);
    assert.equal(result.cursor,null);
    assert.equal(result.items.length,2);
    assert.equal(new Set(result.items.map(item=>item.order_sn)).size,2);
    assert.equal(result.fetched_pages,3);
});

test('all-time backfill reports truncated per-slice failure instead of ok with missing history',async()=>{
    const now=Math.floor(Date.now()/1000);
    let pageOneHits=0;
    const rawPage={
        url:()=> 'https://affiliate.shopee.vn/report/conversion_report',
        on:()=>{},
        off:()=>{},
        goto:async()=>{},
        evaluate:async (fn,arg)=>{
            const url=new URL(arg.url);
            const page=Number(url.searchParams.get('page_num')||1);
            if(page===1){
                pageOneHits++;
            }
            if(page===1 && pageOneHits===1){
                return {ok:true,status:200,redirected:false,url:arg.url,json:{code:0,data:{list:[],total:0}}};
            }
            return {ok:true,status:500,redirected:false,url:arg.url,json:null};
        },
    };
    const result=await fetchConversionsFromPage(
        rawPage,
        {affiliate_id:'12345678901',all_time:true,from_ts:now-86400*95,to_ts:now},
        '12345678901',
    );
    assert.equal(result.truncated,true);
    assert.equal(result.complete,false);
    assert.equal(result.session_lost,false);
    assert.match(String(result.partial_error||''),/chưa đầy đủ/);
});

test('live anonymized REST v3 shapes: Shopee + Xtra (14145 + 5658 = 19803), freebie confirmed zero, Xtra-only (0 + 896 = 896), Waiting for payment, and img_code',()=>{
    const rows=flattenConversionNodes([
        {
            conversion_id:'LIVE_CONV_3',
            checkout_id:'LIVE_CHK_3',
            conversion_status:2,
            checkout_status:'Waiting for payment',
            checkout_status_app:1,
            utm_content:'u111-cb-web-l222',
            click_time:1760900000,
            purchase_time:1760900600,
            complete_time:1761000000,
            gross_commission:1414500000,
            capped_commission:1414500000,
            checkout_cap:4000000000,
            is_shopee_capped:false,
            total_brand_commission:565800000,
            eligible_seller_commission:'565800000',
            estimated_total_commission:1980300000,
            estimated_total_commission_with_mcn:1980300000,
            affiliate_net_commission:'1980300000',
            mcn_management_fee_commission:'0',
            mcn_management_fee_seller_commission:'0',
            linked_mcn_commission_rate:'0',
            orders:[{
                order_sn:'ANON_ORD_3',
                order_status:'COMPLETED',
                display_order_status:2,
                fraud_complete_time:1761000500,
                items:[
                    {
                        item_id:'100001',
                        model_id:'200001',
                        shop_id:'300001',
                        item_name:'Main product with Xtra',
                        qty:1,
                        actual_amount:56580000000,
                        item_commission:1414500000,
                        capped_brand_commission:565800000,
                        campaign_mcn_brand_gross_commission:'0',
                        affiliate_item_status:2,
                        display_item_status:'Completed',
                        item_status:'UNRATED',
                        is_fraud:0,
                        fraud_status:2,
                        fraud_reason:'',
                        img_code:'a1b2c3d4e5f6g7h8i9j0k1l2m3n4o5p6',
                    },
                    {
                        item_id:'100002',
                        model_id:'200002',
                        shop_id:'300001',
                        item_name:'Freebie item',
                        qty:1,
                        actual_amount:0,
                        item_commission:0,
                        capped_brand_commission:0,
                        affiliate_item_status:2,
                        display_item_status:'Completed',
                        item_status:'UNRATED',
                        is_fraud:0,
                        fraud_status:2,
                        fraud_reason:'',
                        img_code:'vn-11134207-7r98o-freebie12345678',
                    },
                ],
            }],
        },
        {
            conversion_id:'LIVE_CONV_5',
            checkout_id:'LIVE_CHK_5',
            conversion_status:2,
            checkout_status:'Waiting for payment',
            checkout_status_app:1,
            purchase_time:1761100600,
            gross_commission:0,
            capped_commission:0,
            total_brand_commission:89600000,
            eligible_seller_commission:'89600000',
            estimated_total_commission:89600000,
            estimated_total_commission_with_mcn:89600000,
            affiliate_net_commission:'89600000',
            mcn_management_fee_commission:'0',
            mcn_management_fee_seller_commission:'0',
            linked_mcn_commission_rate:'0',
            orders:[{
                order_sn:'ANON_ORD_4',
                order_status:'COMPLETED',
                display_order_status:2,
                fraud_complete_time:1761200500,
                items:[{
                    item_id:'100003',
                    model_id:'200003',
                    item_name:'Xtra-only product',
                    qty:1,
                    actual_amount:8960000000,
                    item_commission:0,
                    capped_brand_commission:89600000,
                    affiliate_item_status:2,
                    display_item_status:'Completed',
                    is_fraud:0,
                    fraud_status:2,
                    fraud_reason:'',
                    img_code:'sg-11134201-7rd3x-xtraonly1234567',
                }],
            }],
        },
    ],'rest_v3');

    assert.equal(rows.length,3);

    // ROW_3: 14145 Shopee + 5658 Xtra = 19803, confirmed despite checkout_status="Waiting for payment".
    const r3=rows[0];
    assert.equal(r3.order_sn,'ANON_ORD_3');
    assert.equal(r3.status,'Completed');
    assert.equal(r3.item_status,'Completed');
    assert.equal(r3.fraud_status,'verified');
    assert.equal(r3.invalid_reason,null);
    assert.equal(r3.shopee_commission_vnd,14145);
    assert.equal(r3.xtra_commission_vnd,5658);
    assert.equal(r3.gross_commission_vnd,19803);
    assert.equal(r3.mcn_fee_vnd,0);
    assert.equal(r3.net_commission_vnd,19803);
    assert.equal(r3.commission,19803);
    assert.equal(r3.mcn_fee,0);
    assert.equal(r3.net_commission,19803);
    assert.equal(r3.commission_unit,'micro_1e5');
    assert.equal(r3.commission_scope,'item');
    assert.equal(r3.commission_source,'lg_worker_rest_v3');
    assert.equal(r3.commission_certainty,'confirmed');
    assert.equal(r3.commission_certainty_reason,null);
    assert.equal(r3.commission_confirmed_zero,false);
    assert.equal(r3.item_image_url,'https://cf.shopee.vn/file/a1b2c3d4e5f6g7h8i9j0k1l2m3n4o5p6');

    // ROW_4: freebie item explicitly confirmed as 0 VND.
    const r4=rows[1];
    assert.equal(r4.gross_commission_vnd,0);
    assert.equal(r4.net_commission_vnd,0);
    assert.equal(r4.commission_certainty,'confirmed');
    assert.equal(r4.commission_certainty_reason,null);
    assert.equal(r4.commission_confirmed_zero,true);
    assert.equal(r4.item_image_url,'https://cf.shopee.vn/file/vn-11134207-7r98o-freebie12345678');

    // ROW_5: Xtra-only (0 Shopee + 896 Xtra = 896), NEVER clamped down to capped_commission=0.
    const r5=rows[2];
    assert.equal(r5.order_sn,'ANON_ORD_4');
    assert.equal(r5.shopee_commission_vnd,0);
    assert.equal(r5.xtra_commission_vnd,896);
    assert.equal(r5.gross_commission_vnd,896);
    assert.equal(r5.mcn_fee_vnd,0);
    assert.equal(r5.net_commission_vnd,896);
    assert.equal(r5.commission,896);
    assert.equal(r5.net_commission,896);
    assert.equal(r5.commission_certainty,'confirmed');
    assert.equal(r5.commission_certainty_reason,null);
    assert.equal(r5.commission_confirmed_zero,false);
    assert.equal(r5.item_image_url,'https://cf.shopee.vn/file/sg-11134201-7rd3x-xtraonly1234567');
});

test('fraud-rejected REST v3 rows use true affiliate status and fraud_reason instead of marketplace Completed',()=>{
    const rows=flattenConversionNodes([
        {
            conversion_id:'FRAUD_CONV_1',
            conversion_status:3,
            checkout_status:'Waiting for payment',
            gross_commission:0,
            capped_commission:0,
            total_brand_commission:0,
            affiliate_net_commission:'0',
            orders:[{
                order_sn:'ANON_FRAUD_1',
                order_status:'COMPLETED',
                display_order_status:3,
                fraud_complete_time:1761300000,
                items:[{
                    item_id:'200001',
                    item_name:'Fraud rejected item',
                    qty:1,
                    actual_amount:52553100000,
                    item_commission:0,
                    capped_brand_commission:0,
                    affiliate_item_status:3,
                    display_item_status:'Completed',
                    item_status:'UNRATED',
                    is_fraud:1,
                    fraud_status:3,
                    fraud_reason:'Rejected due to fraudulent activity detected',
                    img_code:'fraudhash1234567890abcdef123456',
                }],
            }],
        },
        {
            // Even when affiliate_item_status is absent, is_fraud=1 + fraud_status=3 overrides marketplace Completed.
            conversion_id:'FRAUD_CONV_2',
            orders:[{
                order_sn:'ANON_FRAUD_2',
                order_status:'COMPLETED',
                items:[{
                    item_id:'200002',
                    item_name:'Fraud without affiliate status',
                    qty:1,
                    actual_amount:10808000000,
                    item_commission:0,
                    capped_brand_commission:0,
                    display_item_status:'Completed',
                    is_fraud:1,
                    fraud_status:3,
                    fraud_reason:'Self-purchase fraud',
                }],
            }],
        },
    ],'rest_v3');

    assert.equal(rows.length,2);
    assert.equal(rows[0].status,'Cancelled');
    assert.equal(rows[0].item_status,'Cancelled');
    assert.equal(rows[0].fraud_status,'fraud');
    assert.equal(rows[0].invalid_reason,'Rejected due to fraudulent activity detected');
    assert.equal(rows[0].commission_certainty,'unconfirmed');
    assert.equal(rows[0].commission_certainty_reason,'fraud_or_invalid');
    assert.equal(rows[0].commission_confirmed_zero,false);

    assert.equal(rows[1].status,'Invalid');
    assert.equal(rows[1].item_status,'Invalid');
    assert.equal(rows[1].fraud_status,'fraud');
    assert.equal(rows[1].invalid_reason,'Self-purchase fraud');
    assert.equal(rows[1].commission_certainty,'unconfirmed');
    assert.equal(rows[1].commission_certainty_reason,'fraud_or_invalid');
    assert.equal(rows[1].commission_confirmed_zero,false);
});

test('Issue #111 repro: 8000 + 11873 = 19873 across generic item_commission, pre-summed item_total_commission, and fractional precision',()=>{
    const rows=flattenConversionNodes([
        // Case A: generic item_commission=8000 + capped_brand_commission=11873 (live REST v3 bug repro)
        {
            conversion_id:'REPRO_A',
            conversion_status:2,
            checkout_status:'Waiting for payment',
            capped_commission:800000000,
            total_brand_commission:1187300000,
            estimated_total_commission:1987300000,
            affiliate_net_commission:'1987300000',
            mcn_management_fee_commission:'0',
            mcn_management_fee_seller_commission:'0',
            orders:[{
                order_sn:'ORD_REPRO_A',
                display_order_status:2,
                fraud_complete_time:1762000000,
                items:[{
                    item_id:'111A',
                    item_name:'Repro A',
                    qty:1,
                    actual_amount:20000000000,
                    item_commission:800000000,
                    capped_brand_commission:1187300000,
                    affiliate_item_status:2,
                    is_fraud:0,
                    fraud_status:2,
                }],
            }],
        },
        // Case B: generic item_commission=8000 + explicit Shopee=8000 + seller Xtra=11873
        {
            conversion_id:'REPRO_B',
            conversion_status:2,
            orders:[{
                order_sn:'ORD_REPRO_B',
                display_order_status:2,
                fraud_complete_time:1762000000,
                items:[{
                    item_id:'111B',
                    item_name:'Repro B',
                    qty:1,
                    actual_amount:20000000000,
                    item_commission:800000000,
                    item_shopee_commission_capped:800000000,
                    item_seller_commission:1187300000,
                    affiliate_item_status:2,
                    is_fraud:0,
                    fraud_status:2,
                }],
            }],
        },
        // Case C: pre-summed item_total_commission=19873 + Shopee=8000 + Xtra=11873 -> single count 19873 (never 31746)
        {
            conversion_id:'REPRO_C',
            conversion_status:2,
            orders:[{
                order_sn:'ORD_REPRO_C',
                display_order_status:2,
                fraud_complete_time:1762000000,
                items:[{
                    item_id:'111C',
                    item_name:'Repro C',
                    qty:1,
                    actual_amount:20000000000,
                    item_total_commission:1987300000,
                    item_shopee_commission_capped:800000000,
                    item_seller_commission:1187300000,
                    affiliate_item_status:2,
                    is_fraud:0,
                    fraud_status:2,
                }],
            }],
        },
        // Case D: fractional micro-unit precision preserved (no premature flooring)
        {
            conversion_id:'REPRO_D',
            conversion_status:2,
            orders:[{
                order_sn:'ORD_REPRO_D',
                display_order_status:2,
                fraud_complete_time:1762000000,
                items:[{
                    item_id:'111D',
                    item_name:'Repro D precision',
                    qty:1,
                    actual_amount:20000000000,
                    item_commission:800050000,
                    capped_brand_commission:1187325000,
                    affiliate_item_status:2,
                    is_fraud:0,
                    fraud_status:2,
                }],
            }],
        },
    ],'rest_v3');

    assert.equal(rows.length,4);
    for (const row of rows.slice(0,3)) {
        assert.equal(row.shopee_commission_vnd,8000,row.order_sn);
        assert.equal(row.xtra_commission_vnd,11873,row.order_sn);
        assert.equal(row.gross_commission_vnd,19873,row.order_sn);
        assert.equal(row.net_commission_vnd,19873,row.order_sn);
        assert.equal(row.commission,19873,row.order_sn);
        assert.equal(row.net_commission,19873,row.order_sn);
        assert.equal(row.commission_certainty,'confirmed',row.order_sn);
    }
    assert.equal(rows[3].shopee_commission_vnd,8000.5);
    assert.equal(rows[3].xtra_commission_vnd,11873.25);
    assert.equal(rows[3].gross_commission_vnd,19873.75);
    assert.equal(rows[3].net_commission_vnd,19873.75);
});

test('Shopee platform cap applies ONLY to Shopee portion and NEVER truncates Xtra',()=>{
    const rows=flattenConversionNodes([
        // Single-item: Shopee pre-cap 50000 capped to 40000; Xtra 11873 stays 11873 -> 51873.
        {
            conversion_id:'CAP_SINGLE',
            conversion_status:2,
            gross_commission:5000000000,
            capped_commission:4000000000,
            total_brand_commission:1187300000,
            estimated_total_commission:5187300000,
            affiliate_net_commission:'5187300000',
            mcn_management_fee_commission:'0',
            mcn_management_fee_seller_commission:'0',
            orders:[{
                order_sn:'ORD_CAP_1',
                display_order_status:2,
                fraud_complete_time:1762000000,
                items:[{
                    item_id:'CAP1',
                    item_name:'Capped single item',
                    qty:1,
                    actual_amount:100000000000,
                    item_commission:5000000000,
                    capped_brand_commission:1187300000,
                    affiliate_item_status:2,
                    is_fraud:0,
                    fraud_status:2,
                }],
            }],
        },
        // Single-item with Shopee-only capped_commission on conversion (no total_brand_commission on conv)
        {
            conversion_id:'CAP_ONLY_CONV',
            conversion_status:2,
            capped_commission:800000000,
            orders:[{
                order_sn:'ORD_CAP_2',
                display_order_status:2,
                fraud_complete_time:1762000000,
                items:[{
                    item_id:'CAP2',
                    item_name:'Capped conv shopee only',
                    qty:1,
                    actual_amount:50000000000,
                    item_commission:1000000000,
                    capped_brand_commission:1187300000,
                    affiliate_item_status:2,
                    is_fraud:0,
                    fraud_status:2,
                }],
            }],
        },
        // Multi-item: Shopee 30000 + 20000 capped proportionally to 40000 (24000 + 16000); Xtra 10000 + 5000 untouched!
        {
            conversion_id:'CAP_MULTI',
            conversion_status:2,
            gross_commission:5000000000,
            capped_commission:4000000000,
            total_brand_commission:1500000000,
            estimated_total_commission:5500000000,
            affiliate_net_commission:'5500000000',
            mcn_management_fee_commission:'0',
            mcn_management_fee_seller_commission:'0',
            orders:[{
                order_sn:'ORD_CAP_3',
                display_order_status:2,
                fraud_complete_time:1762000000,
                items:[
                    {
                        item_id:'CAP3A',
                        item_name:'Multi capped A',
                        qty:1,
                        actual_amount:60000000000,
                        item_commission:3000000000,
                        capped_brand_commission:1000000000,
                        affiliate_item_status:2,
                        is_fraud:0,
                        fraud_status:2,
                    },
                    {
                        item_id:'CAP3B',
                        item_name:'Multi capped B',
                        qty:1,
                        actual_amount:40000000000,
                        item_commission:2000000000,
                        capped_brand_commission:500000000,
                        affiliate_item_status:2,
                        is_fraud:0,
                        fraud_status:2,
                    },
                ],
            }],
        },
    ],'rest_v3');

    assert.equal(rows.length,4);
    assert.equal(rows[0].shopee_commission_vnd,40000);
    assert.equal(rows[0].xtra_commission_vnd,11873);
    assert.equal(rows[0].gross_commission_vnd,51873);
    assert.equal(rows[0].net_commission_vnd,51873);
    assert.equal(rows[0].commission_certainty,'confirmed');

    assert.equal(rows[1].shopee_commission_vnd,8000);
    assert.equal(rows[1].xtra_commission_vnd,11873);
    assert.equal(rows[1].gross_commission_vnd,19873);
    assert.equal(rows[1].commission_certainty,'confirmed');

    assert.equal(rows[2].shopee_commission_vnd,24000);
    assert.equal(rows[2].xtra_commission_vnd,10000);
    assert.equal(rows[2].gross_commission_vnd,34000);
    assert.equal(rows[2].commission_certainty,'confirmed');

    assert.equal(rows[3].shopee_commission_vnd,16000);
    assert.equal(rows[3].xtra_commission_vnd,5000);
    assert.equal(rows[3].gross_commission_vnd,21000);
    assert.equal(rows[3].commission_certainty,'confirmed');
});

test('MCN split fees apply once, explicit net is never double-deducted, and absent vs zero MCN fee is distinguished',()=>{
    const rows=flattenConversionNodes([
        // Split MCN fees (400 + 600 = 1000), NO explicit net -> 19873 - 1000 = 18873
        {
            conversion_id:'MCN_1',
            conversion_status:2,
            capped_commission:800000000,
            total_brand_commission:1187300000,
            estimated_total_commission:1987300000,
            mcn_management_fee_commission:'40000000',
            mcn_management_fee_seller_commission:'60000000',
            orders:[{
                order_sn:'ORD_MCN_1',
                display_order_status:2,
                fraud_complete_time:1762000000,
                items:[{
                    item_id:'M1',
                    item_name:'Split MCN no explicit net',
                    qty:1,
                    actual_amount:20000000000,
                    item_commission:800000000,
                    capped_brand_commission:1187300000,
                    affiliate_item_status:2,
                    is_fraud:0,
                    fraud_status:2,
                }],
            }],
        },
        // Explicit affiliate_net_commission=18873 + split MCN=1000 -> net stays 18873 (NEVER 17873!)
        {
            conversion_id:'MCN_2',
            conversion_status:2,
            capped_commission:800000000,
            total_brand_commission:1187300000,
            estimated_total_commission:1987300000,
            mcn_management_fee_commission:'40000000',
            mcn_management_fee_seller_commission:'60000000',
            affiliate_net_commission:'1887300000',
            orders:[{
                order_sn:'ORD_MCN_2',
                display_order_status:2,
                fraud_complete_time:1762000000,
                items:[{
                    item_id:'M2',
                    item_name:'Explicit net with split MCN',
                    qty:1,
                    actual_amount:20000000000,
                    item_commission:800000000,
                    capped_brand_commission:1187300000,
                    affiliate_item_status:2,
                    is_fraud:0,
                    fraud_status:2,
                }],
            }],
        },
        // Absent MCN fee fields -> mcn_fee_vnd is null (not 0)
        {
            conversion_id:'MCN_3',
            conversion_status:2,
            orders:[{
                order_sn:'ORD_MCN_3',
                display_order_status:2,
                fraud_complete_time:1762000000,
                items:[{
                    item_id:'M3',
                    item_name:'No MCN field',
                    qty:1,
                    actual_amount:20000000000,
                    item_commission:800000000,
                    capped_brand_commission:1187300000,
                    affiliate_item_status:2,
                    is_fraud:0,
                    fraud_status:2,
                }],
            }],
        },
    ],'rest_v3');

    assert.equal(rows.length,3);
    assert.equal(rows[0].gross_commission_vnd,19873);
    assert.equal(rows[0].mcn_fee_vnd,1000);
    assert.equal(rows[0].net_commission_vnd,18873);
    assert.equal(rows[0].commission_certainty,'confirmed');

    assert.equal(rows[1].gross_commission_vnd,19873);
    assert.equal(rows[1].mcn_fee_vnd,1000);
    assert.equal(rows[1].net_commission_vnd,18873);
    assert.equal(rows[1].commission_certainty,'confirmed');

    assert.equal(rows[2].gross_commission_vnd,19873);
    assert.equal(rows[2].mcn_fee_vnd,null);
    assert.equal(rows[2].mcn_fee,0);
    assert.equal(rows[2].net_commission_vnd,19873);
    assert.equal(rows[2].commission_certainty,'confirmed');
});

test('conflicting components, multi-item unallocatable checkouts, confirmed zero vs missing, and estimated-only states',()=>{
    const rows=flattenConversionNodes([
        // 1. Conflicting item_total_commission (25000) vs Shopee (8000) + Xtra (11873) = 19873
        {
            conversion_id:'CONFLICT_1',
            conversion_status:2,
            orders:[{
                order_sn:'ORD_CONFLICT',
                display_order_status:2,
                fraud_complete_time:1762000000,
                items:[{
                    item_id:'C1',
                    item_name:'Conflicting item',
                    qty:1,
                    actual_amount:20000000000,
                    item_total_commission:2500000000,
                    item_shopee_commission_capped:800000000,
                    item_seller_commission:1187300000,
                    affiliate_item_status:2,
                    is_fraud:0,
                    fraud_status:2,
                }],
            }],
        },
        // 2. Multi-item checkout with missing item-level commissions -> NEVER evenly divided
        {
            conversion_id:'UNALLOC_MULTI',
            conversion_status:2,
            estimated_total_commission:2000000000,
            affiliate_net_commission:'2000000000',
            orders:[{
                order_sn:'ORD_UNALLOC',
                display_order_status:2,
                fraud_complete_time:1762000000,
                items:[
                    {item_id:'U1',item_name:'Unalloc item 1',qty:1,actual_amount:10000000000,affiliate_item_status:2,is_fraud:0,fraud_status:2},
                    {item_id:'U2',item_name:'Unalloc item 2',qty:1,actual_amount:10000000000,affiliate_item_status:2,is_fraud:0,fraud_status:2},
                ],
            }],
        },
        // 3. Single-item checkout with missing item-level commission -> order_allocated
        {
            conversion_id:'ALLOC_SINGLE',
            conversion_status:2,
            capped_commission:800000000,
            total_brand_commission:1187300000,
            estimated_total_commission:1987300000,
            affiliate_net_commission:'1987300000',
            mcn_management_fee_commission:'0',
            mcn_management_fee_seller_commission:'0',
            orders:[{
                order_sn:'ORD_ALLOC_1',
                display_order_status:2,
                fraud_complete_time:1762000000,
                items:[{
                    item_id:'A1',
                    item_name:'Single item allocated',
                    qty:1,
                    actual_amount:20000000000,
                    affiliate_item_status:2,
                    is_fraud:0,
                    fraud_status:2,
                }],
            }],
        },
        // 4. Completed verified item with NO commission fields at all -> missing_commission (NOT confirmed zero!)
        {
            conversion_id:'MISSING_1',
            conversion_status:2,
            orders:[{
                order_sn:'ORD_MISSING',
                display_order_status:2,
                fraud_complete_time:1762000000,
                items:[{
                    item_id:'MS1',
                    item_name:'Missing commission item',
                    qty:1,
                    actual_amount:10000000000,
                    affiliate_item_status:2,
                    is_fraud:0,
                    fraud_status:2,
                }],
            }],
        },
        // 5. Completed order with pending fraud check (fraud_status=1) -> estimated_only (never confirmed)
        {
            conversion_id:'EST_ONLY_1',
            conversion_status:2,
            orders:[{
                order_sn:'ORD_EST_ONLY',
                display_order_status:2,
                items:[{
                    item_id:'E1',
                    item_name:'Pending fraud check',
                    qty:1,
                    actual_amount:10000000000,
                    item_commission:800000000,
                    capped_brand_commission:1187300000,
                    affiliate_item_status:2,
                    is_fraud:0,
                    fraud_status:1,
                }],
            }],
        },
        // 6. Marketplace-only Completed (no affiliate status, no fraud verification) -> estimated_only
        {
            conversion_id:'MKT_ONLY_1',
            orders:[{
                order_sn:'ORD_MKT_ONLY',
                order_status:'COMPLETED',
                items:[{
                    item_id:'MK1',
                    item_name:'Marketplace completed only',
                    qty:1,
                    actual_amount:10000000000,
                    item_commission:500000000,
                    display_item_status:'Completed',
                }],
            }],
        },
    ],'rest_v3');

    assert.equal(rows.length,7);

    // 1. Conflicting
    assert.equal(rows[0].commission_certainty,'conflicting');
    assert.equal(rows[0].commission_certainty_reason,'component_mismatch');
    assert.equal(rows[0].gross_commission_vnd,null);
    assert.equal(rows[0].net_commission_vnd,null);
    assert.equal(rows[0].shopee_commission_vnd,8000);
    assert.equal(rows[0].xtra_commission_vnd,11873);
    assert.equal(rows[0].commission_confirmed_zero,false);

    // 2. Multi-item unallocatable
    for (const row of [rows[1],rows[2]]) {
        assert.equal(row.commission_scope,'ambiguous');
        assert.equal(row.commission_certainty,'unconfirmed');
        assert.equal(row.commission_certainty_reason,'order_level_unallocatable');
        assert.equal(row.gross_commission_vnd,null);
        assert.equal(row.net_commission_vnd,null);
        assert.equal(row.commission,0);
        assert.equal(row.net_commission,0);
        assert.equal(row.commission_confirmed_zero,false);
    }

    // 3. Single-item order_allocated
    assert.equal(rows[3].commission_scope,'order_allocated');
    assert.equal(rows[3].shopee_commission_vnd,8000);
    assert.equal(rows[3].xtra_commission_vnd,11873);
    assert.equal(rows[3].gross_commission_vnd,19873);
    assert.equal(rows[3].net_commission_vnd,19873);
    assert.equal(rows[3].commission_certainty,'confirmed');
    assert.equal(rows[3].commission_certainty_reason,null);

    // 4. Missing commission (distinct from confirmed zero)
    assert.equal(rows[4].gross_commission_vnd,null);
    assert.equal(rows[4].net_commission_vnd,null);
    assert.equal(rows[4].commission_unit,'unknown');
    assert.equal(rows[4].commission_certainty,'unconfirmed');
    assert.equal(rows[4].commission_certainty_reason,'missing_commission');
    assert.equal(rows[4].commission_confirmed_zero,false);

    // 5. Pending fraud verification -> estimated_only
    assert.equal(rows[5].gross_commission_vnd,19873);
    assert.equal(rows[5].commission_certainty,'estimated');
    assert.equal(rows[5].commission_certainty_reason,'estimated_only');
    assert.equal(rows[5].commission_confirmed_zero,false);

    // 6. Marketplace-only Completed -> estimated_only
    assert.equal(rows[6].commission_certainty,'estimated');
    assert.equal(rows[6].commission_certainty_reason,'estimated_only');
});

test('GraphQL conversion parsing aligns VND units, Shopee + Xtra, caps, fees, net, image URLs, and certainty',()=>{
    assert.deepEqual(parsePortalMoneyWithUnit('19873','graphql'),{value:19873,unit:'vnd'});
    assert.deepEqual(parsePortalMoneyWithUnit('1987300000','rest_v3'),{value:19873,unit:'micro_1e5'});
    assert.deepEqual(parsePortalMoneyWithUnit('4050.50','rest_v3'),{value:4050.5,unit:'vnd'});

    const rows=flattenConversionNodes([
        {
            conversionId:'GQL_1',
            conversionStatus:'COMPLETED',
            purchaseTime:1762000000,
            shopeeCommissionCapped:'8000',
            sellerCommission:'11873',
            totalCommission:'19873',
            mcnManagementFee:'1000',
            netCommission:'18873',
            orders:[{
                orderId:'GQL_ORD_1',
                orderStatus:'COMPLETED',
                completeTime:1762100000,
                actualAmount:'250000',
                items:[{
                    itemId:'G1',
                    modelId:'GM1',
                    itemName:'GraphQL verified Xtra item',
                    qty:1,
                    itemPrice:'250000',
                    itemStatus:'COMPLETED',
                    fraudStatus:'VERIFIED',
                    itemShopeeCommissionCapped:'8000',
                    itemSellerCommission:'11873',
                    itemTotalCommission:'19873',
                    itemNetCommission:'18873',
                    imageUrl:'https://down-vn.img.susercontent.com/file/vn-11134207-7r98o-gqltest123',
                }],
            }],
        },
        {
            conversionId:'GQL_2',
            conversionStatus:'COMPLETED',
            purchaseTime:1762000100,
            orders:[{
                orderId:'GQL_ORD_2',
                orderStatus:'COMPLETED',
                actualAmount:'120000',
                items:[{
                    itemId:'G2',
                    itemName:'GraphQL unverified item',
                    qty:1,
                    itemPrice:'120000',
                    itemStatus:'COMPLETED',
                    fraudStatus:'UNVERIFIED',
                    itemShopeeCommissionCapped:'3000',
                    itemSellerCommission:'4500',
                    imageUrl:'http://cf.shopee.vn/file/insecure123456',
                }],
            }],
        },
    ],'graphql');

    assert.equal(rows.length,2);
    assert.equal(rows[0].shopee_commission_vnd,8000);
    assert.equal(rows[0].xtra_commission_vnd,11873);
    assert.equal(rows[0].gross_commission_vnd,19873);
    assert.equal(rows[0].mcn_fee_vnd,1000);
    assert.equal(rows[0].net_commission_vnd,18873);
    assert.equal(rows[0].commission_unit,'vnd');
    assert.equal(rows[0].commission_scope,'item');
    assert.equal(rows[0].commission_source,'lg_worker_graphql');
    assert.equal(rows[0].commission_certainty,'confirmed');
    assert.equal(rows[0].commission_certainty_reason,null);
    assert.equal(rows[0].commission_confirmed_zero,false);
    assert.equal(rows[0].item_image_url,'https://down-vn.img.susercontent.com/file/vn-11134207-7r98o-gqltest123');

    assert.equal(rows[1].shopee_commission_vnd,3000);
    assert.equal(rows[1].xtra_commission_vnd,4500);
    assert.equal(rows[1].gross_commission_vnd,7500);
    assert.equal(rows[1].net_commission_vnd,7500);
    assert.equal(rows[1].commission_unit,'vnd');
    assert.equal(rows[1].commission_source,'lg_worker_graphql');
    assert.equal(rows[1].commission_certainty,'estimated');
    assert.equal(rows[1].commission_certainty_reason,'estimated_only');
    assert.equal(rows[1].item_image_url,null);
});

test('normalizeItemImageUrl validates Shopee hashes and HTTPS CDN allowlist strictly',()=>{
    assert.equal(normalizeItemImageUrl('vn-11134207-7r98o-m1234567890abcdef'),'https://cf.shopee.vn/file/vn-11134207-7r98o-m1234567890abcdef');
    assert.equal(normalizeItemImageUrl('a1b2c3d4e5f6g7h8i9j0k1l2m3n4o5p6'),'https://cf.shopee.vn/file/a1b2c3d4e5f6g7h8i9j0k1l2m3n4o5p6');
    assert.equal(normalizeItemImageUrl('https://cf.shopee.vn/file/abc12345678'),'https://cf.shopee.vn/file/abc12345678');
    assert.equal(normalizeItemImageUrl('https://down-vn.img.susercontent.com/file/vn-11134207-abc'),'https://down-vn.img.susercontent.com/file/vn-11134207-abc');
    for (const bad of [
        '',
        'short',
        '../../etc/passwd',
        'http://cf.shopee.vn/file/abc12345',
        'https://evil.example/file/abc12345',
        'https://cf.shopee.vn.evil.com/file/abc12345',
        'https://susercontent.com.evil.example/file/abc12345',
        'https://127.0.0.1/file/abc12345',
        'https://cf.shopee.vn:8443/file/abc12345',
        'javascript:alert(1)',
        'data:image/png;base64,AAAA',
    ]) {
        assert.equal(normalizeItemImageUrl(bad),null,bad);
    }
});

test('conversions response envelopes expose complete, truncated, and session_lost flags accurately',()=>{
    const okComplete=buildConversionsSuccessEnvelope('12345678901',{
        mode:'rest_v3',
        fetched_pages:2,
        total_available:2,
        truncated:false,
        partial_error:null,
        cursor:null,
        summary:{orders:2,gmv:100000,estimated_total_commission:19873},
        items:[],
    });
    assert.equal(okComplete.ok,true);
    assert.equal(okComplete.complete,true);
    assert.equal(okComplete.truncated,false);
    assert.equal(okComplete.session_lost,false);

    const okTruncated=buildConversionsSuccessEnvelope('12345678901',{
        mode:'rest_v3',
        fetched_pages:20,
        total_available:1200,
        truncated:true,
        partial_error:'Chạm giới hạn số trang.',
        cursor:{from_ts:1700000000,to_ts:1700086400,windows:[{start:1700000000,end:1700086400,page:21}]},
        summary:{orders:50,gmv:500000,estimated_total_commission:50000},
        items:[],
    });
    assert.equal(okTruncated.ok,true);
    assert.equal(okTruncated.complete,false);
    assert.equal(okTruncated.truncated,true);
    assert.equal(okTruncated.session_lost,false);

    const loginLost=buildConversionsErrorEnvelope('login_required','LG session expired.',{statusField:'login_required'});
    assert.deepEqual(loginLost,{
        ok:false,
        status:'login_required',
        error_code:'login_required',
        complete:false,
        truncated:true,
        session_lost:true,
        error:'LG session expired.',
    });

    const mismatchLost=buildConversionsErrorEnvelope('account_mismatch','Wrong affiliate account.',{statusField:'account_mismatch'});
    assert.deepEqual(mismatchLost,{
        ok:false,
        status:'account_mismatch',
        error_code:'account_mismatch',
        complete:false,
        truncated:true,
        session_lost:true,
        error:'Wrong affiliate account.',
    });

    const transientBusy=buildConversionsErrorEnvelope('busy',null,{statusField:'busy'});
    assert.deepEqual(transientBusy,{
        ok:false,
        status:'busy',
        error_code:'busy',
        complete:false,
        truncated:true,
        session_lost:false,
    });
});

test('mixed-status multi-item orders, conversion-only Xtra unallocatable guard, and split MCN fee allocation',()=>{
    const rows=flattenConversionNodes([
        // 1. Mixed-status order: Item A completed & verified (20000), Item B cancelled (0), conv total = 20000 -> Item A confirmed!
        {
            conversion_id:'MIXED_1',
            conversion_status:2,
            capped_commission:1200000000,
            total_brand_commission:800000000,
            estimated_total_commission:2000000000,
            affiliate_net_commission:'2000000000',
            mcn_management_fee_commission:'0',
            mcn_management_fee_seller_commission:'0',
            orders:[{
                order_sn:'ORD_MIXED_1',
                display_order_status:2,
                fraud_complete_time:1762000000,
                items:[
                    {
                        item_id:'MX1',
                        item_name:'Completed item A',
                        qty:1,
                        actual_amount:20000000000,
                        item_commission:1200000000,
                        capped_brand_commission:800000000,
                        affiliate_item_status:2,
                        is_fraud:0,
                        fraud_status:2,
                    },
                    {
                        item_id:'MX2',
                        item_name:'Cancelled item B',
                        qty:1,
                        actual_amount:10000000000,
                        item_commission:500000000,
                        capped_brand_commission:0,
                        affiliate_item_status:3,
                        is_fraud:0,
                        fraud_status:2,
                    },
                ],
            }],
        },
        // 2. Multi-item where conv has total_brand_commission > 0 but items lack item-level Xtra -> unallocatable
        {
            conversion_id:'CONV_XTRA_MULTI',
            conversion_status:2,
            capped_commission:1000000000,
            total_brand_commission:500000000,
            estimated_total_commission:1500000000,
            orders:[{
                order_sn:'ORD_XTRA_UNALLOC',
                display_order_status:2,
                fraud_complete_time:1762000000,
                items:[
                    {item_id:'XU1',item_name:'Item 1',qty:1,actual_amount:10000000000,item_commission:600000000,affiliate_item_status:2,is_fraud:0,fraud_status:2},
                    {item_id:'XU2',item_name:'Item 2',qty:1,actual_amount:10000000000,item_commission:400000000,affiliate_item_status:2,is_fraud:0,fraud_status:2},
                ],
            }],
        },
        // 3. Multi-item split MCN fees allocated proportionally to Shopee vs Xtra components and reconciled to affiliate_net_commission
        {
            conversion_id:'SPLIT_MCN_MULTI',
            conversion_status:2,
            gross_commission:5000000000,
            capped_commission:4000000000,
            total_brand_commission:1500000000,
            estimated_total_commission:5500000000,
            mcn_management_fee_commission:'400000000',
            mcn_management_fee_seller_commission:'150000000',
            affiliate_net_commission:'4950000000',
            orders:[{
                order_sn:'ORD_SPLIT_MCN',
                display_order_status:2,
                fraud_complete_time:1762000000,
                items:[
                    {
                        item_id:'SM1',
                        item_name:'Item A',
                        qty:1,
                        actual_amount:60000000000,
                        item_commission:3000000000,
                        capped_brand_commission:1000000000,
                        affiliate_item_status:2,
                        is_fraud:0,
                        fraud_status:2,
                    },
                    {
                        item_id:'SM2',
                        item_name:'Item B',
                        qty:1,
                        actual_amount:40000000000,
                        item_commission:2000000000,
                        capped_brand_commission:500000000,
                        affiliate_item_status:2,
                        is_fraud:0,
                        fraud_status:2,
                    },
                ],
            }],
        },
    ],'rest_v3');

    assert.equal(rows.length,6);

    // 1. Mixed-status order
    assert.equal(rows[0].gross_commission_vnd,20000);
    assert.equal(rows[0].net_commission_vnd,20000);
    assert.equal(rows[0].commission_certainty,'confirmed');
    assert.equal(rows[1].item_status,'Cancelled');
    assert.equal(rows[1].commission_certainty,'unconfirmed');
    assert.equal(rows[1].commission_certainty_reason,'item_not_completed');

    // 2. Multi-item conversion-level Xtra without per-item Xtra -> unallocatable
    for (const row of [rows[2],rows[3]]) {
        assert.equal(row.commission_scope,'ambiguous');
        assert.equal(row.commission_certainty,'unconfirmed');
        assert.equal(row.commission_certainty_reason,'order_level_unallocatable');
        assert.equal(row.gross_commission_vnd,null);
        assert.equal(row.net_commission_vnd,null);
    }

    // 3. Multi-item Shopee cap + split MCN fee allocation
    // Item A: Shopee 24000 + Xtra 10000 = 34000; MCN = 2400 + 1000 = 3400; Net = 30600
    assert.equal(rows[4].shopee_commission_vnd,24000);
    assert.equal(rows[4].xtra_commission_vnd,10000);
    assert.equal(rows[4].gross_commission_vnd,34000);
    assert.equal(rows[4].mcn_fee_vnd,3400);
    assert.equal(rows[4].net_commission_vnd,30600);
    assert.equal(rows[4].commission_certainty,'confirmed');

    // Item B: Shopee 16000 + Xtra 5000 = 21000; MCN = 1600 + 500 = 2100; Net = 18900
    assert.equal(rows[5].shopee_commission_vnd,16000);
    assert.equal(rows[5].xtra_commission_vnd,5000);
    assert.equal(rows[5].gross_commission_vnd,21000);
    assert.equal(rows[5].mcn_fee_vnd,2100);
    assert.equal(rows[5].net_commission_vnd,18900);
    assert.equal(rows[5].commission_certainty,'confirmed');
});

import {
    parseCookieHeaderPairs,
    validatePortalShortLinkJob,
    fetchPortalSessionInPage,
    createPortalShortLinksInPage,
    fetchProductOffersInPage,
} from './lg-portal-api.mjs';

function offerPage(responses = {}) {
    let currentUrl = 'https://affiliate.shopee.vn/offer/custom_link';
    const calls = [];
    const gotos = [];
    const page = {
        url: () => currentUrl,
        goto: async url => {
            gotos.push(url);
            currentUrl = url;
            return null;
        },
        evaluate: async (_, args) => {
            if (!args || !args.path) {
                return { hooked: true, hasShopeeScripts: true, readyState: 'complete', fu: true, sap: true };
            }
            calls.push(args.path);
            if (Object.hasOwn(responses, args.path)) {
                return responses[args.path];
            }
            const data = args.path.endsWith('/status')
                ? { affiliate_id: 123456 }
                : args.path.includes('/offer/product/list') ? { list: [] } : { item_id: 123 };
            return { status: 200, ok: true, csrfToken: 'private', json: { code: 0, data } };
        },
    };
    return { page, calls, gotos, currentUrl: () => currentUrl };
}

test('LG offers read from the product-offer page route, restore the portal page, and keep session data private', async () => {
    const fake = offerPage();
    const job = { affiliate_id: '123456', item_ids: ['123'] };
    for (const invalid of [{ item_ids: ['x'] }, { item_ids: Array(7).fill('1') }, { keyword: '    ' }]) {
        await assert.rejects(fetchProductOffersInPage(fake.page, { ...invalid, affiliate_id: '123456' }, '123456'), { code: 'invalid_job' });
    }
    assert.equal(fake.calls.length, 0);
    assert.equal(fake.gotos.length, 0);
    await assert.rejects(fetchProductOffersInPage(fake.page, { ...job, affiliate_id: '999999' }, '999999'), { code: 'account_mismatch' });
    assert.deepEqual(fake.calls, ['/api/v3/user/status']);
    assert.equal(fake.gotos.length, 0);

    const result = await fetchProductOffersInPage(fake.page, job, '123456');
    assert.deepEqual(result, { ok: true, affiliate_id: '123456', offers: [{ item_id: 123 }] });
    assert.deepEqual(fake.gotos, [
        'https://affiliate.shopee.vn/offer/product_offer/123',
        'https://affiliate.shopee.vn/offer/custom_link',
    ]);
    assert.equal(fake.currentUrl(), 'https://affiliate.shopee.vn/offer/custom_link');
    assert.equal(fake.calls.at(-1), '/api/v3/offer/product?item_id=123');

    await fetchProductOffersInPage(fake.page, { affiliate_id: '123456', keyword: 'sách & vở' }, '123456');
    assert.deepEqual(fake.gotos.slice(-2), [
        'https://affiliate.shopee.vn/offer/product_offer',
        'https://affiliate.shopee.vn/offer/custom_link',
    ]);
    const url = new URL(fake.calls.at(-1), fake.page.url());
    assert.equal(url.pathname, '/api/v3/offer/product/list');
    assert.equal(url.searchParams.get('keyword'), 'sách & vở');
});

test('LG product offer search forwards numeric list filters to the official product offer list API', async () => {
    const fake = offerPage();
    await fetchProductOffersInPage(fake.page, {
        affiliate_id: '123456',
        list_type: 5,
        match_type: 1,
        match_id: '789',
        sort_type: 5,
        page_offset: 10,
        page_limit: 20,
    }, '123456');
    const listed = fake.calls.find(path => path.startsWith('/api/v3/offer/product/list?'));
    assert.ok(listed);
    const params = new URL(listed, 'https://affiliate.shopee.vn').searchParams;
    assert.equal(params.get('list_type'), '5');
    assert.equal(params.get('match_type'), '1');
    assert.equal(params.get('match_id'), '789');
    assert.equal(params.get('sort_type'), '5');
    assert.equal(params.get('page_offset'), '10');
    assert.equal(params.get('page_limit'), '20');
    assert.equal(params.get('client_type'), '1');
});

test('LG offer detail prefers the official product-offer page response and avoids a duplicate request', async () => {
    const fake = offerPage();
    const capturedUrl = 'https://affiliate.shopee.vn/api/v3/offer/product?item_id=123';
    fake.page.waitForResponse = async predicate => {
        assert.equal(predicate({ url: () => capturedUrl }), true);
        return {
            url: () => capturedUrl,
            status: () => 200,
            json: async () => ({ code: 0, data: { item_id: '123', commission_rate_detail: [] } }),
        };
    };
    const result = await fetchProductOffersInPage(fake.page, { affiliate_id: '123456', item_ids: ['123'] }, '123456');
    assert.deepEqual(result, { ok: true, affiliate_id: '123456', offers: [{ item_id: '123', commission_rate_detail: [] }] });
    assert.deepEqual(fake.calls, ['/api/v3/user/status']);
    assert.deepEqual(fake.gotos, [
        'https://affiliate.shopee.vn/offer/product_offer/123',
        'https://affiliate.shopee.vn/offer/custom_link',
    ]);
});

test('LG offer errors distinguish verification challenges, CSRF, session loss, and generic HTTP 403', async () => {
    const job = { affiliate_id: '123456', item_ids: ['123'] };
    const offerPath = '/api/v3/offer/product?item_id=123';
    const cases = [
        [{ status: 403, ok: false, json: { error: 90309999, is_login: true } }, 'verification_required'],
        [{ status: 200, ok: true, json: { 3: 90309999, 2: true } }, 'verification_required'],
        [{ status: 403, ok: false, json: { code: 9, msg: 'csrf token invalid' } }, 'csrf_invalid'],
        [{ status: 401, ok: false, json: null }, 'cookie_expired'],
        [{ status: 200, ok: true, json: { is_login: false } }, 'cookie_expired'],
        [{ status: 403, ok: false, json: {} }, 'forbidden'],
    ];
    for (const [response, expected] of cases) {
        const fake = offerPage({ [offerPath]: response });
        await assert.rejects(fetchProductOffersInPage(fake.page, job, '123456'), { code: expected });
        assert.equal(fake.currentUrl(), 'https://affiliate.shopee.vn/offer/custom_link');
    }
});

test('LG portal API cookie parser and job validator enforce strict Shopee contracts', () => {
    const pairs = parseCookieHeaderPairs('SPC_EC=abc123; Path=/; HttpOnly; SPC_ST=def456; bad name=x; SPC_U=999');
    assert.deepEqual(pairs, [
        { name: 'SPC_EC', value: 'abc123' },
        { name: 'SPC_ST', value: 'def456' },
        { name: 'SPC_U', value: '999' },
    ]);
    assert.deepEqual(parseCookieHeaderPairs(''), []);

    const valid = validatePortalShortLinkJob({
        affiliate_id: '12345678901',
        product_urls: ['https://shopee.vn/product/123/456'],
        sub_ids: ['u1', '', 'web'],
        cookie_header: 'SPC_EC=abc',
    });
    assert.deepEqual(valid.sub_ids, ['u1', '', 'web', '', '']);

    assert.throws(() => validatePortalShortLinkJob({ affiliate_id: 'bad', product_urls: ['https://shopee.vn/product/1/2'], sub_ids: [] }), /Affiliate ID/);
    assert.throws(() => validatePortalShortLinkJob({ affiliate_id: '12345678901', product_urls: ['https://evil.example/p/1/2'], sub_ids: [] }), /canonical/);
    assert.throws(() => validatePortalShortLinkJob({ affiliate_id: '12345678901', product_urls: ['https://shopee.vn/product/1/2'], sub_ids: ['bad-slot'] }), /Sub ID/);
});

test('real Chromium: LG portal API syncs cookies, recovers from 90309999 after reload, and executes batchCustomLink in-page', async () => {
    const browser = await chromium.launch({ headless: true });
    try {
        const page = await browser.newPage();
        let gqlCalls = 0;
        let profileCalls = 0;
        let lastCsrfHeader = '';
        let lastBody = null;

        await page.route('https://affiliate.shopee.vn/**', async route => {
            const req = route.request();
            const u = new URL(req.url());
            if (u.pathname === '/offer/custom_link') {
                return route.fulfill({
                    contentType: 'text/html',
                    body: '<html><body><script>window.__fu_hook = true;</script>Custom Link</body></html>',
                });
            }
            if (u.pathname === '/api/v3/config/website') {
                return route.fulfill({
                    status: 200,
                    contentType: 'application/json',
                    headers: { 'csrf-token': 'csrf-browser-1' },
                    body: JSON.stringify({ code: 0, msg: 'success', data: {} }),
                });
            }
            if (u.pathname === '/api/v3/user/profile') {
                profileCalls++;
                if (profileCalls === 1) {
                    return route.fulfill({
                        status: 403,
                        contentType: 'application/json',
                        body: JSON.stringify({ error: 90309999, action_type: 2, tracking_id: 'trk-1', redirect_to_error_page: true }),
                    });
                }
                return route.fulfill({
                    status: 200,
                    contentType: 'application/json',
                    headers: { 'csrf-token': 'csrf-browser-2' },
                    body: JSON.stringify({ code: 0, data: { shopee_user_name: 'lg_aff_user' } }),
                });
            }
            if (u.pathname === '/api/v3/user/status') {
                return route.fulfill({
                    status: 200,
                    contentType: 'application/json',
                    body: JSON.stringify({ code: 0, data: { affiliate_id: '12345678901' } }),
                });
            }
            if (u.pathname === '/api/v3/gql' && u.searchParams.get('q') === 'batchCustomLink') {
                gqlCalls++;
                lastCsrfHeader = req.headers()['csrf-token'] || '';
                lastBody = JSON.parse(req.postData() || '{}');
                if (gqlCalls === 1) {
                    return route.fulfill({
                        status: 403,
                        contentType: 'application/json',
                        body: JSON.stringify({ error: 90309999, action_type: 2, tracking_id: 'trk-gql-1', redirect_to_error_page: true }),
                    });
                }
                return route.fulfill({
                    status: 200,
                    contentType: 'application/json',
                    body: JSON.stringify({
                        data: {
                            batchCustomLink: [{
                                shortLink: 'https://s.shopee.vn/LgGqlOk9',
                                longLink: 'https://shopee.vn/product/123/456?utm_source=an_12345678901',
                                failCode: 0,
                            }],
                        },
                    }),
                });
            }
            return route.fulfill({ status: 404, body: '{}' });
        });

        const session = await fetchPortalSessionInPage(null, page, {
            cookieHeader: 'SPC_EC=qr_cookie_val; SPC_ST=qr_st_val',
            waitHookMs: 200,
        });
        assert.equal(session.ok, true);
        assert.equal(session.affiliate_id, '12345678901');
        assert.equal(session.user_name, 'lg_aff_user');
        assert.equal(session.csrf_token, 'csrf-browser-2');
        assert.ok(session.cookie_header.includes('SPC_EC=qr_cookie_val'));
        assert.equal(profileCalls, 2);

        const created = await createPortalShortLinksInPage(null, page, {
            affiliate_id: '12345678901',
            product_urls: ['https://shopee.vn/product/123/456'],
            sub_ids: ['u1', 'camp', 'zalo', 'l9', ''],
            cookie_header: 'SPC_EC=qr_cookie_val; SPC_ST=qr_st_val',
        }, { waitHookMs: 200 });
        assert.equal(created.ok, true);
        assert.equal(created.endpoint_used, 'lg_chromium:/api/v3/gql?q=batchCustomLink');
        assert.equal(created.items[0].shortLink, 'https://s.shopee.vn/LgGqlOk9');
        assert.equal(lastCsrfHeader, 'csrf-browser-1');
        assert.equal(lastBody.variables.sourceCaller, 'CUSTOM_LINK_CALLER');
        assert.equal(lastBody.variables.linkParams[0].advancedLinkParams.subId3, 'zalo');
        assert.equal(gqlCalls, 2);
    } finally {
        await browser.close();
    }
});

test('real Chromium: LG portal API falls back to in-page gen_by_item and auto-UI when batchCustomLink fails', async () => {
    const browser = await chromium.launch({ headless: true });
    try {
        const page = await browser.newPage();
        let genByItemShouldWork = true;

        await page.route('https://affiliate.shopee.vn/**', async route => {
            const u = new URL(route.request().url());
            if (u.pathname === '/offer/custom_link') {
                return route.fulfill({ contentType: 'text/html', body: '<html><body>Custom Link</body></html>' });
            }
            if (u.pathname === '/api/v3/config/website') {
                return route.fulfill({ status: 200, contentType: 'application/json', headers: { 'csrf-token': 'c1' }, body: '{"code":0,"data":{}}' });
            }
            if (u.pathname === '/api/v3/gql') {
                return route.fulfill({ status: 403, contentType: 'application/json', body: '{"error":90309999,"action_type":2,"redirect_to_error_page":true}' });
            }
            if (u.pathname === '/api/v1/link/gen_by_item') {
                if (!genByItemShouldWork) {
                    return route.fulfill({ status: 200, contentType: 'application/json', body: '{"code":10001,"msg":"disabled"}' });
                }
                return route.fulfill({ status: 200, contentType: 'application/json', body: '{"code":0,"data":{"short_link":"https://s.shopee.vn/ItemOk88","long_link":"https://shopee.vn/product/123/456"}}' });
            }
            if (u.pathname === '/api/v3/link/conversion') {
                return route.fulfill({ status: 200, contentType: 'application/json', body: '{"code":10001,"msg":"disabled"}' });
            }
            return route.fulfill({ status: 404, body: '{}' });
        });

        await page.goto('https://affiliate.shopee.vn/offer/custom_link');
        const viaItem = await createPortalShortLinksInPage(null, page, {
            affiliate_id: '12345678901',
            product_urls: ['https://shopee.vn/product/123/456'],
            sub_ids: ['u1', '', '', '', ''],
        }, { waitHookMs: 100 });
        assert.equal(viaItem.ok, true);
        assert.equal(viaItem.endpoint_used, 'lg_chromium:/api/v1/link/gen_by_item');
        assert.equal(viaItem.items[0].shortLink, 'https://s.shopee.vn/ItemOk88');

        genByItemShouldWork = false;
        const viaUi = await createPortalShortLinksInPage(null, page, {
            affiliate_id: '12345678901',
            product_urls: ['https://shopee.vn/product/123/456'],
            sub_ids: ['u1', '', '', '', ''],
        }, {
            waitHookMs: 100,
            fallbackAutoUi: async () => 'https://s.shopee.vn/UiFallback7',
        });
        assert.equal(viaUi.ok, true);
        assert.equal(viaUi.endpoint_used, 'lg_chromium:custom_link_ui');
        assert.equal(viaUi.items[0].shortLink, 'https://s.shopee.vn/UiFallback7');
    } finally {
        await browser.close();
    }
});

test('real Chromium: LG portal API caches CSRF token across consecutive calls and skips hot-path cookie reads', async () => {
    const browser = await chromium.launch({ headless: true });
    try {
        const page = await browser.newPage();
        let configCalls = 0;
        let gqlCalls = 0;

        await page.route('https://affiliate.shopee.vn/**', async route => {
            const u = new URL(route.request().url());
            if (u.pathname === '/offer/custom_link') {
                return route.fulfill({ contentType: 'text/html', body: '<html><body>Custom Link</body></html>' });
            }
            if (u.pathname === '/api/v3/config/website') {
                configCalls++;
                return route.fulfill({
                    status: 200,
                    contentType: 'application/json',
                    headers: { 'csrf-token': 'csrf-cached-1' },
                    body: '{"code":0,"data":{}}',
                });
            }
            if (u.pathname === '/api/v3/gql') {
                gqlCalls++;
                assert.equal(route.request().headers()['csrf-token'], 'csrf-cached-1');
                return route.fulfill({
                    status: 200,
                    contentType: 'application/json',
                    body: JSON.stringify({
                        data: {
                            batchCustomLink: [{
                                shortLink: `https://s.shopee.vn/Fast${gqlCalls}`,
                                longLink: 'https://shopee.vn/product/123/456',
                                failCode: 0,
                            }],
                        },
                    }),
                });
            }
            return route.fulfill({ status: 404, body: '{}' });
        });

        await page.goto('https://affiliate.shopee.vn/offer/custom_link');
        const first = await createPortalShortLinksInPage(null, page, {
            affiliate_id: '12345678901',
            product_urls: ['https://shopee.vn/product/123/456'],
            sub_ids: ['u1', '', '', '', ''],
        }, { waitHookMs: 100 });
        const second = await createPortalShortLinksInPage(null, page, {
            affiliate_id: '12345678901',
            product_urls: ['https://shopee.vn/product/123/456'],
            sub_ids: ['u2', '', '', '', ''],
        }, { waitHookMs: 100 });

        assert.equal(first.ok, true);
        assert.equal(second.ok, true);
        assert.equal(configCalls, 1);
        assert.equal(gqlCalls, 2);
        assert.equal(second.cookie_header, '');
    } finally {
        await browser.close();
    }
});
