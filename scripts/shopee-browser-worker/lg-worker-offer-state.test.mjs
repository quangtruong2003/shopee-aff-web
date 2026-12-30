import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { EventEmitter } from 'node:events';
import { createPortalShortLinksInPage } from './lg-portal-api.mjs';

// Exercise the actual worker request-handler/state with injected local fakes. The Android
// entrypoint cannot be imported on desktop because it immediately starts Chromium and Termux.
const workerSource=readFileSync(new URL('./lg-worker.mjs',import.meta.url),'utf8');
const find=(needle,from=0)=>{
    const at=workerSource.indexOf(needle,from);
    assert.notEqual(at,-1,'LG handler source contract changed: '+needle);
    return at;
};
const stateFrom=find("let status='idle'");
const stateTo=find('function reply(',stateFrom);
const routeMarker='const server=createServer(async(req,res)=>{';
const routeFrom=find(routeMarker)+routeMarker.length;
const routeTo=find('\n});\nconst closeConsole=',routeFrom);
const createHarness=new Function('deps',`
    let accountId='123456';
    const {auth,body,reply,fetchProductOffersInPage,verifyForm,generateAutoFast,performance,
        createPortalShortLinksInPage,ensureBrowser,writeFile,rename,join,accountFile,connect,setTimeout,clearTimeout}=deps;
    ${workerSource.slice(stateFrom,stateTo)}
    const route=async(req,res)=>{${workerSource.slice(routeFrom,routeTo)}};
    status='ready';page=rawPage={};readyForm={};
    return {
        route,
        setStatus: value=>{status=value;},
        disconnectPage:()=>{rawPage=undefined;status='connecting';},
        setAccount:value=>{accountId=value;},
        setReadyForm:value=>{readyForm=value;},
    };
`);

function deferred(){
    let resolve;
    const promise=new Promise(r=>{resolve=r;});
    return {promise,resolve};
}

const productJob={affiliate_id:'123456',item_ids:['123']};
const shortJob={affiliate_id:'123456',product_url:'https://shopee.vn/product/123/456',sub_ids:['','','','','']};

function harness(){
    let now=1, nextTimer=0;
    const timers=new Map();
    let offer=async()=>({ok:true,affiliate_id:'123456',offers:[{item_id:'123'}]});
    let writer=async()=> 'https://s.shopee.vn/Fixture';
    const counters={offers:0,writers:0,ensures:0,verifyForms:0}, portalCalls=[];
    const state=createHarness({
        auth:req=>req.approved===true,body:async req=>req.job,
        reply:(res,code,data)=>{res.writableEnded=true;return {code,data};},
        fetchProductOffersInPage:async()=>{counters.offers++;return offer();},
        verifyForm:async()=>{counters.verifyForms++;return {};},
        generateAutoFast:async()=>{counters.writers++;return writer();},
        createPortalShortLinksInPage:async(_browser,_page,job,options)=>{portalCalls.push({job,options});counters.writers++;await writer();return {ok:true,affiliate_id:'123456',items:[]};},
        ensureBrowser:async()=>{counters.ensures++;},
        performance:{now:()=>now},
        setTimeout:(fn,ms)=>{const id=++nextTimer;timers.set(id,{fn,at:now+ms});return id;},
        clearTimeout:id=>timers.delete(id),
        writeFile:async()=>{},rename:async()=>{},join:()=>'',accountFile:'fixture',connect:()=>{},
    });
    function start(url,job,approved=true){
        const req=Object.assign(new EventEmitter(),{method:url==='/health'?'GET':'POST',url,job,approved,aborted:false});
        const res=Object.assign(new EventEmitter(),{writableEnded:false,destroyed:false});
        return {req,res,promise:state.route(req,res)};
    }
    return {
        start,call:(...args)=>start(...args).promise,counters,portalCalls,
        setOffer:fn=>{offer=fn;},setWriter:fn=>{writer=fn;},
        advance:ms=>{
            now+=ms;
            for(const [id,timer] of [...timers]){
                if(timer.at<=now&&timers.delete(id))timer.fn();
            }
        },
        pendingTimers:()=>timers.size,
        ...state,
    };
}

async function heldReader(h){
    const started=deferred(),finish=deferred();
    h.setOffer(async()=>{started.resolve();return finish.promise;});
    const read=h.call('/v1/product-offers',productJob);
    await started.promise;
    return {read,finish};
}
const sampleOffer=()=>({ok:true,affiliate_id:'123456',offers:[{item_id:'123'}]});
const routes=['/v1/short-links','/v1/portal-short-links'];

test('LG worker health records authorization denial for offers without modifying shortlink readiness',async()=>{
    const h=harness();
    const health=async()=> (await h.call('/health')).data;
    assert.equal((await health()).product_offers_status,'not_checked');
    for(const code of ['login_required','cookie_expired','verification_required','account_mismatch','rate_limited']){
        h.setOffer(async()=>{throw Object.assign(new Error('private fixture'),{code});});
        const result=await h.call('/v1/product-offers',productJob);
        assert.equal(result.code,502);
        assert.deepEqual(result.data,{ok:false,error_code:code,status:code});
        const snapshot=await health();
        assert.equal(snapshot.product_offers_status,code);
        assert.equal(snapshot.status,'ready');
    }
    h.setOffer(async()=>{throw Object.assign(new Error('invalid'),{code:'invalid_job'});});
    assert.equal((await h.call('/v1/product-offers',{})).code,400);
    assert.equal((await health()).product_offers_status,'rate_limited');
    assert.equal(h.counters.offers,6);
    assert.equal(h.counters.writers,0);
    h.setOffer(async()=>({ok:true,affiliate_id:'123456',offers:[{item_id:'123'}]}));
    assert.equal((await h.call('/v1/product-offers',productJob)).code,200);
    assert.equal((await health()).product_offers_status,'ready');
    await h.call('/v1/connect',{affiliate_id:'999999'});
    assert.equal((await health()).product_offers_status,'not_checked');
    await h.call('/v1/connect',{affiliate_id:'123456'});
    assert.equal((await health()).product_offers_status,'not_checked');
});

for(const route of routes){
    test(route+' waits for an offer read longer than the PHP retry window, then writes exactly once',async()=>{
        const h=harness(),{read,finish}=await heldReader(h);
        assert.equal((await h.call(route,shortJob,false)).code,401);
        let settled=false;
        const waiting=h.start(route,shortJob);
        waiting.promise.then(()=>{settled=true;});
        await Promise.resolve();
        h.advance(1500);
        await Promise.resolve();
        assert.equal(settled,false);
        assert.equal(h.counters.writers,0);
        // Normal request close/end is not premature disconnect of the response.
        waiting.req.emit('close');
        assert.equal((await h.call(routes.find(r=>r!==route),shortJob)).data.status,'busy');
        assert.equal((await h.call('/v1/product-offers',productJob)).data.status,'busy');
        h.advance(7500);
        const writeStarted=deferred(),finishWrite=deferred();
        h.setWriter(async()=>{writeStarted.resolve();await finishWrite.promise;return 'https://s.shopee.vn/Fixture';});
        finish.resolve(sampleOffer());
        assert.equal((await read).code,200);
        await writeStarted.promise;
        assert.equal(h.counters.writers,1);
        assert.equal((await h.call('/v1/product-offers',productJob)).data.status,'busy');
        finishWrite.resolve();
        assert.equal((await waiting.promise).code,200);
        assert.equal(h.counters.writers,1);
        assert.equal(h.counters.ensures,0);
        assert.equal(h.pendingTimers(),0);
        assert.equal((await h.call('/v1/product-offers',productJob)).code,200);
    });

    for(const mode of ['aborted','res_close','timeout']){
        test(route+' releases queued writer on '+mode+' without performing it',async()=>{
            const h=harness(),{read,finish}=await heldReader(h);
            const waiting=h.start(route,shortJob);
            if(mode==='aborted'){
                waiting.req.aborted=true;
                waiting.req.emit('aborted');
            }else if(mode==='res_close'){
                waiting.res.destroyed=true;
                waiting.res.emit('close');
            }else h.advance(10001);
            const result=await waiting.promise;
            if(mode==='timeout')assert.equal(result.data.status,'busy');
            else assert.equal(result,undefined);
            assert.equal(h.pendingTimers(),0);
            finish.resolve(sampleOffer());
            assert.equal((await read).code,200);
            assert.equal(h.counters.writers,0);
            assert.equal(h.counters.ensures,0);
            assert.equal((await h.call('/v1/product-offers',productJob)).code,200);
        });
    }

    for(const code of ['login_required','cookie_expired','verification_required','account_mismatch','rate_limited']){
        test(route+' queued writer is not run after offer returns '+code,async()=>{
            const h=harness(),started=deferred(),finish=deferred();
            h.setOffer(async()=>{started.resolve();await finish.promise;throw Object.assign(new Error('private fixture'),{code});});
            const read=h.call('/v1/product-offers',productJob);
            await started.promise;
            const waiting=h.call(route,shortJob);
            finish.resolve();
            assert.equal((await read).data.error_code,code);
            const denied=await waiting;
            assert.equal(denied.code,503);
            assert.equal(denied.data.status,code);
            assert.equal(h.counters.writers,0);
            assert.equal(h.counters.ensures,0);
            assert.equal(h.pendingTimers(),0);
        });
    }

    for(const change of ['page','account']){
        test(route+' refuses a queued writer if its '+change+' changed before handoff',async()=>{
            const h=harness(),{read,finish}=await heldReader(h);
            const waiting=h.call(route,shortJob);
            if(change==='page')h.disconnectPage();
            else h.setAccount('999999');
            finish.resolve(sampleOffer());
            assert.equal((await read).code,503);
            assert.equal((await waiting).data.status,'operator_required');
            assert.equal(h.counters.writers,0);
            assert.equal(h.counters.ensures,0);
            assert.equal(h.pendingTimers(),0);
        });
    }
}

test('LG worker rejects an offer result if the original page disappears during the read',async()=>{
    const h=harness(), started=deferred(), finish=deferred();
    h.setOffer(async()=>{started.resolve();await finish.promise;return {ok:true,affiliate_id:'123456',offers:[{item_id:'123'}]};});
    const read=h.call('/v1/product-offers',productJob);
    await started.promise;
    h.disconnectPage();
    finish.resolve();
    assert.equal((await read).code,503);
    assert.equal((await h.call('/health')).data.product_offers_status,'not_checked');
});

test('LG worker uses ordinary Puppeteer launch defaults with no browser concealment flags',()=>{
    const at=find('browser=await puppeteer.launch(');
    const end=find("browser.once('disconnected'",at);
    const launch=workerSource.slice(at,end);
    assert.doesNotMatch(launch,/ignoreDefaultArgs\s*:/);
    assert.doesNotMatch(launch,/AutomationControlled|webdriver|--user-agent|--enable-automation/);
    assert.match(launch,/pipe:true,headless:false/);
});

test('LG queued portal writer cannot switch affiliate identity after waiting',async()=>{
    const h=harness(),{read,finish}=await heldReader(h);
    const waiting=h.call('/v1/portal-short-links',{...shortJob,affiliate_id:'999999'});
    finish.resolve(sampleOffer());
    await read;
    assert.equal((await waiting).data.status,'account_mismatch');
    assert.equal(h.counters.writers,0);
    assert.equal(h.counters.ensures,0);
    assert.equal(h.pendingTimers(),0);
});

test('LG queued portal writer passes strict mode without cookie or UI fallback',async()=>{
    const h=harness(),{read,finish}=await heldReader(h);
    const waiting=h.call('/v1/portal-short-links',{...shortJob,cookie_header:'SPC_EC=fixture'});
    finish.resolve(sampleOffer());
    await read;
    assert.equal((await waiting).code,200);
    assert.equal(h.portalCalls.length,1);
    assert.equal(h.portalCalls[0].job.cookie_header,'');
    assert.equal(h.portalCalls[0].options.strictCurrentSession,true);
    assert.equal(h.portalCalls[0].options.fallbackAutoUi,null);
});

test('LG queued UI writer without prepared form performs no navigation',async()=>{
    const h=harness(),{read,finish}=await heldReader(h);
    h.setReadyForm(null);
    const waiting=h.call('/v1/short-links',shortJob);
    finish.resolve(sampleOffer());
    await read;
    assert.equal((await waiting).data.status,'operator_required');
    assert.equal(h.counters.verifyForms,0);
    assert.equal(h.counters.writers,0);
});

for(const code of ['field_missing','login_required','verification_required']){
    test('LG queued UI writer stops after '+code+' without retry/recovery',async()=>{
        const h=harness(),{read,finish}=await heldReader(h);
        h.setWriter(async()=>{throw new Error(code);});
        const waiting=h.call('/v1/short-links',shortJob);
        finish.resolve(sampleOffer());
        await read;
        assert.equal((await waiting).data.status,code==='field_missing'?'operator_required':code);
        assert.equal(h.counters.verifyForms,0);
        assert.equal(h.counters.writers,1);
        assert.equal((await h.call('/health')).data.status,'operator_required');
    });
}

test('LG unknown offer failure cannot certify current account for queued writer',async()=>{
    const h=harness(),started=deferred(),finish=deferred();
    h.setOffer(async()=>{started.resolve();await finish.promise;throw new Error('unknown fixture');});
    const read=h.call('/v1/product-offers',productJob);
    await started.promise;
    const waiting=h.call('/v1/portal-short-links',shortJob);
    finish.resolve();
    await read;
    assert.equal((await waiting).data.status,'operator_required');
    assert.equal(h.counters.writers,0);
});

function fakePortalPage(response,url='https://affiliate.shopee.vn/offer/custom_link'){
    const reads=[];
    const page={
        url:()=>url,
        evaluate:async(_fn,args)=>{
            assert.ok(args?.path,'strict mode must not wait on hooks or inspect login');
            reads.push(args);
            return response;
        },
        goto:async()=>{throw new Error('strict mode must not navigate');},
    };
    const browser=new Proxy({},{get:()=>{throw new Error('strict mode must not touch browser credentials');}});
    return {page,browser,reads};
}

for(const [status,json,expected] of [
    [401,null,'cookie_expired'],
    [403,null,'verification_required'],
    [429,null,'rate_limited'],
    [200,{error:90309999},'verification_required'],
]){
    test('real strict LG portal helper stops after a single provider denial '+status+'/'+expected,async()=>{
        const {page,browser,reads}=fakePortalPage({status,ok:status===200,json,csrfToken:'fixture-not-for-output'});
        let fallback=0;
        const result=await createPortalShortLinksInPage(browser,page,{...shortJob,cookie_header:'SPC_EC=fixture'},{
            strictCurrentSession:true,
            fallbackAutoUi:async()=>{fallback++;throw new Error('strict mode must not fallback');},
        });
        assert.equal(result.ok,false);
        assert.equal(result.status,expected);
        assert.equal(reads.length,1);
        assert.equal(reads[0].method,'POST');
        assert.ok(reads[0].timeoutMs>0);
        assert.equal(fallback,0);
        assert.ok(!JSON.stringify(result).includes('fixture-not-for-output'));
        assert.ok(!Object.hasOwn(result,'cookie_header'));
    });
}

test('real strict LG portal helper returns successful first result without returning session material',async()=>{
    const json={data:{batchCustomLink:[{shortLink:'https://s.shopee.vn/Fixture',failCode:0}]}};
    const {page,browser,reads}=fakePortalPage({status:200,ok:true,json,csrfToken:'fixture-not-for-output'});
    const result=await createPortalShortLinksInPage(browser,page,{...shortJob,cookie_header:'SPC_EC=fixture'},{strictCurrentSession:true});
    assert.equal(result.ok,true);
    assert.equal(result.items[0].shortLink,'https://s.shopee.vn/Fixture');
    assert.equal(reads.length,1);
    assert.equal(result.cookie_header,'');
    assert.equal(result.csrf_token,'');
});

test('real strict LG portal helper refuses verification redirect before any browser work',async()=>{
    const {page,browser,reads}=fakePortalPage(null,'https://affiliate.shopee.vn/verify/traffic');
    await assert.rejects(
        createPortalShortLinksInPage(browser,page,{...shortJob,cookie_header:'SPC_EC=fixture'},{strictCurrentSession:true}),
        {code:'verification_required'},
    );
    assert.equal(reads.length,0);
});
