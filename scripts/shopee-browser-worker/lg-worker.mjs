import { createServer } from 'node:http';
import { randomBytes, timingSafeEqual } from 'node:crypto';
import { readFile, writeFile, rename } from 'node:fs/promises';
import { join } from 'node:path';
import { createRequire } from 'node:module';
import { spawn, execFile } from 'node:child_process';
import { promisify } from 'node:util';
import { ACCOUNT, readCurrentAccount, verifyForm, generateAutoFast } from './auto-ui.mjs';
import { adaptPage } from './lg-page.mjs';
import { attachConsole } from './lg-console.mjs';
import { fetchConversionsFromPage, buildConversionsSuccessEnvelope, buildConversionsErrorEnvelope } from './lg-conversions.mjs';
import { fetchPortalSessionInPage, createPortalShortLinksInPage, fetchProductOffersInPage } from './lg-portal-api.mjs';

const exec = promisify(execFile);
const root = process.env.SHOPEE_LG_ROOT;
if (!root || process.platform !== 'android') throw new Error('LG Termux runtime required');
const token = (await readFile(join(root,'token'),'utf8')).trim();
if (!/^[0-9a-f]{64}$/.test(token)) throw new Error('invalid local token');
const require = createRequire(join(root,'runtime','package.json'));
const module = require('puppeteer-core');
const puppeteer = module.default || module;
const {WebSocketServer}=require('ws');
const prefix = process.env.PREFIX;
const display = ':84';
const authority = join(root,'xauth');
const rfbSocket = join(root,'rfb.sock');
const accountFile = join(root,'account-id');
const sleep = ms => new Promise(resolve => setTimeout(resolve,ms));
let accountId = (await readFile(accountFile,'utf8').catch(()=> '')).trim();
if (!/^[0-9]{5,20}$/.test(accountId)) accountId = '';
let status='idle', busy=false, connecting=false, stopping=false, browser, page, rawPage, readyForm, x11, timer;
// A single browser/page is shared by reads and link generation; never navigate concurrently.
let offerReadActive=false, pendingWriter, lastOfferOutcome;
const OFFER_SESSION_BARRIERS=new Set(['login_required','cookie_expired','account_mismatch','verification_required','rate_limited']);
const WRITER_WAIT_MS=10000;
function clientDisconnected(req,res){
    return Boolean(req.aborted||(res.destroyed&&!res.writableEnded));
}
function writerSessionCurrent(turn){
    return !turn.queued||(turn.affiliateId===accountId&&turn.page===rawPage&&status==='ready');
}
function takeWriterTurn(req,res){
    if(clientDisconnected(req,res))return {status:'disconnected'};
    if(!busy&&!connecting){
        busy=true;
        return {status:'claimed',queued:false};
    }
    if(!offerReadActive||pendingWriter)return {status:busy?'busy':'connecting'};
    if(status!=='ready'||!rawPage)return {status:status==='ready'?'operator_required':status};
    // One authenticated writer can wait for the existing reader, never run concurrently.
    return new Promise(resolve=>{
        const waiter={affiliateId:accountId,page:rawPage,deadline:performance.now()+WRITER_WAIT_MS};
        const onAborted=()=>waiter.finish('disconnected');
        const onResponseClose=()=>{
            if(!res.writableEnded)waiter.finish('disconnected');
        };
        let timeout;
        waiter.finish=(outcome)=>{
            if(pendingWriter!==waiter)return false;
            pendingWriter=undefined;
            clearTimeout(timeout);
            req.off('aborted',onAborted);
            res.off('close',onResponseClose);
            if(clientDisconnected(req,res))outcome='disconnected';
            else if(outcome==='claimed'){
                if(performance.now()>=waiter.deadline)outcome='busy';
                else if(waiter.affiliateId!==accountId||waiter.page!==rawPage||status!=='ready'){
                    outcome=OFFER_SESSION_BARRIERS.has(status)?status:'operator_required';
                }
            }
            if(outcome==='claimed'){
                // The reader's busy slot is reserved for this writer before resolving its promise.
                busy=true;
                resolve({status:outcome,queued:true,affiliateId:waiter.affiliateId,page:waiter.page});
                return true;
            }
            resolve({status:outcome});
            return false;
        };
        pendingWriter=waiter;
        req.once('aborted',onAborted);
        res.once('close',onResponseClose);
        timeout=setTimeout(()=>waiter.finish('busy'),WRITER_WAIT_MS);
        if(clientDisconnected(req,res))waiter.finish('disconnected');
    });
}
function finishOfferRead(barrier){
    offerReadActive=false;
    busy=pendingWriter?.finish(barrier||'claimed')===true;
}
function productOffersStatus(){
    return lastOfferOutcome?.affiliateId===accountId&&lastOfferOutcome.page===rawPage
        ? lastOfferOutcome.status:'not_checked';
}
const validAccount = v => typeof v==='string' && /^[0-9]{5,20}$/.test(v);
const validJob = job => job && validAccount(job.affiliate_id) && job.affiliate_id===accountId
    && typeof job.product_url==='string' && /^https:\/\/shopee\.vn\/product\/[0-9]+\/[0-9]+$/.test(job.product_url) && job.product_url.trim()===job.product_url
    && Array.isArray(job.sub_ids) && job.sub_ids.length===5
    && job.sub_ids.every(x=>typeof x==='string' && /^[A-Za-z0-9_]{0,50}$/.test(x) && x.trim()===x);
function reply(res, code, data) {
    res.writeHead(code,{'Content-Type':'application/json','Cache-Control':'no-store'});
    res.end(JSON.stringify(data));
}
function auth(req) {
    const a=Buffer.from(req.headers.authorization||''), b=Buffer.from('Bearer '+token);
    return a.length===b.length&&timingSafeEqual(a,b);
}
async function body(req, maxBytes = 4096) {
    let size=0; const chunks=[];
    for await (const chunk of req) { size+=chunk.length; if(size>maxBytes) throw new Error('too_large');chunks.push(chunk); }
    return JSON.parse(Buffer.concat(chunks).toString('utf8'));
}
async function ensureDisplay() {
    if (x11 && x11.exitCode===null && x11.signalCode===null) return;
    await writeFile(authority,'',{mode:0o600});
    await exec(join(prefix,'bin','xauth'),['-f',authority,'add',display,'.',randomBytes(16).toString('hex')],{timeout:5000});
    x11=spawn(join(prefix,'bin','Xvnc'),[display,'-geometry','1100x800','-depth','24','-nolisten','tcp','-auth',authority,'-rfbport','-1','-rfbunixpath',rfbSocket,'-rfbunixmode','0600','-SecurityTypes','None'],{stdio:'ignore'});
    x11.on('error',()=>{status='display_required';});
    x11.on('exit',()=>{if(!stopping){status='display_required';browser?.close().catch(()=>{});}});
    await sleep(1500);
    if(x11.exitCode!==null||x11.signalCode!==null) throw new Error('display_required');
}
async function ensureBrowser() {
    await ensureDisplay();
    if (browser?.connected && page) return;
    browser=await puppeteer.launch({
        executablePath:join(prefix,'bin','chromium-browser'),
        pipe:true,headless:false,defaultViewport:null,
        // Keep ordinary Puppeteer launch defaults; provider verification remains manual.
        env:{...process.env,DISPLAY:display,XAUTHORITY:authority},
        args:[
            `--user-data-dir=${join(root,'profile')}`,
            '--no-sandbox',
            '--disable-gpu',
            '--disable-dev-shm-usage',
            '--window-size=1100,800',
            '--window-position=0,0',
            '--kiosk',
            '--no-first-run',
            '--password-store=basic',
        ],
        timeout:25000,
    });
    browser.once('disconnected',()=>{browser=undefined;page=undefined;rawPage=undefined;readyForm=undefined;if(!stopping&&status!=='display_required')status='connecting';});
    const pages=await browser.pages();
    const raw=pages.find(p=>{try{return new URL(p.url()).origin==='https://affiliate.shopee.vn';}catch{return false;}})
        ||pages.find(p=>/^https?:/.test(p.url()))||pages[0]||await browser.newPage();
    for(const extra of pages){if(extra!==raw)await extra.close().catch(()=>{});}
    rawPage=raw;
    page=adaptPage(raw);
    browser.on('targetcreated',target=>{
        if(target.type()!=='page')return;
        void (async()=>{const created=await target.page().catch(()=>null);if(created&&created!==rawPage)await created.close().catch(()=>{});})();
    });
    await page.goto(ACCOUNT,{waitUntil:'domcontentloaded',timeout:12000}).catch(()=>{});
}
async function checkLogin() {
    if(!page||busy||stopping)return;
    const url=new URL(page.url());
    const loginFlow=/\/buyer\/login|\/verify\/|\/login(?:\/|\?|$)/.test(url.pathname+url.search)||url.hostname==='accounts.google.com';
    if(!loginFlow && !(url.origin==='https://affiliate.shopee.vn' && url.pathname==='/account_setting')){
        await page.goto(ACCOUNT,{waitUntil:'domcontentloaded',timeout:10000}).catch(()=>{});
    }
    const current=new URL(page.url());
    if(current.origin==='https://affiliate.shopee.vn'&&current.pathname==='/account_setting'){
        const actual=await readCurrentAccount(page);
        if(actual){
            if(actual!==accountId){readyForm=undefined;status='account_mismatch';return;}
            readyForm=await verifyForm(page);
            status='ready';return;
        }
    }
    readyForm=undefined;
    status='login_required';
}
async function connect() {
    if(connecting||busy||stopping||!accountId)return;
    connecting=true;status='connecting';
    try{
        await ensureBrowser();
        await checkLogin();
    }catch(e){
        status=['display_required','unsupported_form','account_mismatch','login_required'].includes(e.message)?e.message:'operator_required';
    }finally{connecting=false;}
}
async function tick(){
    if(stopping||busy||connecting||!accountId)return;
    if(['display_required','connecting'].includes(status)){await connect();return;}
    if(status==='login_required'){
        connecting=true;
        try{await checkLogin();}catch(e){status=e.message==='unsupported_form'?'unsupported_form':'login_required';}
        finally{connecting=false;}
    }
}
const server=createServer(async(req,res)=>{
    if(!auth(req))return reply(res,401,{ok:false});
    if(req.method==='GET'&&req.url==='/health')return reply(res,status==='ready'&&!busy&&!connecting?200:503,{
        ok:status==='ready'&&!busy&&!connecting,busy:busy||connecting,status:busy?'busy':status,affiliate_id:accountId,location:'lg',
        // The existing readiness contract is for shortlinks. Report last completed offer status independently.
        product_offers_status:productOffersStatus(),
    });
    if(req.method==='POST'&&req.url==='/v1/connect'){
        let data;try{data=await body(req);}catch{return reply(res,400,{ok:false});}
        if(!validAccount(data.affiliate_id))return reply(res,400,{ok:false});
        if(busy||connecting)return reply(res,accountId===data.affiliate_id?202:409,{ok:accountId===data.affiliate_id,status:'connecting'});
        if(accountId!==data.affiliate_id||status!=='ready'){
            if(accountId!==data.affiliate_id)lastOfferOutcome=undefined;
            accountId=data.affiliate_id;
            try {
                await writeFile(accountFile+'.tmp',accountId+'\n',{mode:0o600});
                await rename(accountFile+'.tmp',accountFile);
            } catch {return reply(res,500,{ok:false});}
            // Never overwrite or import an existing Windows profile. The owner logs in directly.
            void connect();
        }
        return reply(res,202,{ok:true,status});
    }
    if(req.method==='POST'&&req.url==='/v1/short-links'){
        if(status!=='ready')return reply(res,503,{ok:false,status});
        if(!page)return reply(res,503,{ok:false,status:'operator_required'});
        const turn=await takeWriterTurn(req,res);
        if(turn.status==='disconnected')return;
        if(turn.status!=='claimed')return reply(res,503,{ok:false,status:turn.status});
        try{
            if(clientDisconnected(req,res))return;
            const job=await body(req);
            if(clientDisconnected(req,res))return;
            if(!writerSessionCurrent(turn))return reply(res,503,{ok:false,status:'operator_required'});
            if(!validJob(job))return reply(res,400,{ok:false});
            if(turn.queued&&!readyForm)return reply(res,503,{ok:false,status:'operator_required'});
            if(!readyForm) readyForm=await verifyForm(page);
            if(clientDisconnected(req,res))return;
            if(!writerSessionCurrent(turn))return reply(res,503,{ok:false,status:'operator_required'});
            let short_link;
            try {
                short_link=await generateAutoFast(page,job,readyForm);
            } catch (firstError) {
                if(turn.queued||firstError.message!=='field_missing') throw firstError;
                if(clientDisconnected(req,res))return;
                if(!writerSessionCurrent(turn))return reply(res,503,{ok:false,status:'operator_required'});
                readyForm=await verifyForm(page);
                if(clientDisconnected(req,res))return;
                if(!writerSessionCurrent(turn))return reply(res,503,{ok:false,status:'operator_required'});
                short_link=await generateAutoFast(page,job,readyForm);
            }
            if(clientDisconnected(req,res))return;
            if(!writerSessionCurrent(turn))return reply(res,503,{ok:false,status:'operator_required'});
            return reply(res,200,{ok:true,product_url:job.product_url,affiliate_id:job.affiliate_id,sub_ids:job.sub_ids,short_link});
        }catch(e){
            const code=e?.code||e?.message;
            if(turn.queued&&OFFER_SESSION_BARRIERS.has(code)){
                // Keep recovery manual rather than activating the existing login polling loop.
                readyForm=undefined;status=code==='account_mismatch'?'account_mismatch':'operator_required';
                return reply(res,503,{ok:false,status:code});
            }
            status=['login_required','account_mismatch','unsupported_form'].includes(e.message)?e.message:'operator_required';
            return reply(res,503,{ok:false,status});
        }finally{busy=false;}
    }
    if(req.method==='POST'&&req.url==='/v1/product-offers'){
        if(status!=='ready')return reply(res,503,{ok:false,status});
        if(busy||connecting||pendingWriter)return reply(res,503,{ok:false,status:busy||pendingWriter?'busy':'connecting'});
        if(!rawPage)return reply(res,503,{ok:false,status:'operator_required'});
        busy=true;offerReadActive=true;
        const offerAffiliateId=accountId, offerPage=rawPage;
        let offerBarrier='operator_required';
        try{
            const job=await body(req).catch(()=>null);
            const result=await fetchProductOffersInPage(offerPage,job,offerAffiliateId);
            if(rawPage!==offerPage||accountId!==offerAffiliateId){
                return reply(res,503,{ok:false,status:'operator_required',error_code:'offer_session_changed'});
            }
            if(result?.ok!==true||result.affiliate_id!==offerAffiliateId){
                offerBarrier='account_mismatch';
                return reply(res,502,{ok:false,status:'account_mismatch',error_code:'account_mismatch'});
            }
            offerBarrier=undefined;
            lastOfferOutcome={affiliateId:offerAffiliateId,page:offerPage,status:'ready'};
            return reply(res,200,result);
        }catch(e){
            const known=['invalid_job','login_required','cookie_expired','verification_required','csrf_invalid','forbidden','account_mismatch','rate_limited','error','no_offer'];
            const code=known.includes(e?.code)?e.code:'offer_error';
            if(OFFER_SESSION_BARRIERS.has(code))offerBarrier=code;
            else if(code==='no_offer')offerBarrier=undefined;
            if(code!=='invalid_job'){
                lastOfferOutcome={affiliateId:offerAffiliateId,page:offerPage,status:code};
            }
            return reply(res,code==='invalid_job'?400:502,{ok:false,error_code:code,status:code});
        }finally{finishOfferRead(offerBarrier);}
    }
    if(req.method==='POST'&&req.url==='/v1/conversions'){
        if(busy||connecting||status!=='ready'||!rawPage){
            const currentStatus=busy?'busy':status;
            return reply(res,503,buildConversionsErrorEnvelope(currentStatus,null,{statusField:currentStatus}));
        }
        busy=true;
        try{
            let job;
            try{job=await body(req);}catch{return reply(res,400,{ok:false,error_code:'invalid_job',complete:false,truncated:false,session_lost:false,error:'Invalid JSON body.'});}
            const result=await fetchConversionsFromPage(rawPage,job,accountId);
            if(result.navigated) readyForm=undefined;
            return reply(res,200,buildConversionsSuccessEnvelope(accountId,result));
        }catch(e){
            const code=e?.code||e?.message||'api_error';
            if(code==='invalid_job')return reply(res,400,{ok:false,error_code:'invalid_job',complete:false,truncated:false,session_lost:false,error:e.message});
            if(['login_required','account_mismatch'].includes(code)){
                readyForm=undefined;
                status=code;
                return reply(res,503,buildConversionsErrorEnvelope(code,e.message,{statusField:code}));
            }
            return reply(res,502,buildConversionsErrorEnvelope(code,e?.message||'Failed to fetch conversions from Shopee Affiliate.'));
        }finally{busy=false;}
    }
    if(req.method==='POST'&&req.url==='/v1/portal-session'){
        if(busy||connecting)return reply(res,503,{ok:false,status:busy?'busy':'connecting'});
        busy=true;
        try{
            let payload;
            try{payload=await body(req,24576);}catch{return reply(res,400,{ok:false,error_code:'invalid_payload'});}
            await ensureBrowser();
            const result=await fetchPortalSessionInPage(browser,rawPage,{
                cookieHeader:typeof payload?.cookie_header==='string'?payload.cookie_header:'',
                forceReload:Boolean(payload?.force_reload),
            });
            if(result.ok&&validAccount(result.affiliate_id)){
                const expected=typeof payload?.expected_affiliate_id==='string'?payload.expected_affiliate_id.trim():'';
                if(!expected||expected===result.affiliate_id){
                    if(accountId!==result.affiliate_id){
                        lastOfferOutcome=undefined;
                        accountId=result.affiliate_id;
                        await writeFile(accountFile+'.tmp',accountId+'\n',{mode:0o600}).catch(()=>{});
                        await rename(accountFile+'.tmp',accountFile).catch(()=>{});
                    }
                    readyForm=undefined;
                    status='ready';
                }
            }
            return reply(res,result.ok?200:502,result);
        }catch(e){
            const code=e?.code||e?.message||'portal_session_error';
            const errStatus=e?.status||(['cookie_expired','verification_required'].includes(code)?code:'error');
            return reply(res,502,{ok:false,status:errStatus,error_code:code,message:e?.message||'Failed to verify Shopee session in LG Chromium.'});
        }finally{busy=false;}
    }
    if(req.method==='POST'&&req.url==='/v1/portal-short-links'){
        const turn=await takeWriterTurn(req,res);
        if(turn.status==='disconnected')return;
        if(turn.status!=='claimed')return reply(res,503,{ok:false,status:turn.status,error_code:turn.status});
        try{
            if(clientDisconnected(req,res))return;
            let job;
            try{job=await body(req,24576);}catch{
                if(clientDisconnected(req,res))return;
                return reply(res,400,{ok:false,error_code:'invalid_payload'});
            }
            if(clientDisconnected(req,res))return;
            if(!writerSessionCurrent(turn))return reply(res,503,{ok:false,status:'operator_required',error_code:'operator_required'});
            if(turn.queued&&job?.affiliate_id!==turn.affiliateId){
                return reply(res,503,{ok:false,status:'account_mismatch',error_code:'account_mismatch'});
            }
            // A queued writer must remain on the exact page it waited for, not recover another session.
            if(!turn.queued)await ensureBrowser();
            if(clientDisconnected(req,res))return;
            if(!writerSessionCurrent(turn))return reply(res,503,{ok:false,status:'operator_required',error_code:'operator_required'});
            const portalJob=turn.queued?{...job,cookie_header:''}:job;
            const result=await createPortalShortLinksInPage(browser,rawPage,portalJob,{
                strictCurrentSession:turn.queued,
                fallbackAutoUi:turn.queued?null:async singleJob=>{
                    if(!page) throw new Error('page_unavailable');
                    if(!readyForm) readyForm=await verifyForm(page);
                    try{
                        return await generateAutoFast(page,singleJob,readyForm);
                    }catch(firstError){
                        if(firstError.message!=='field_missing') throw firstError;
                        readyForm=await verifyForm(page);
                        return await generateAutoFast(page,singleJob,readyForm);
                    }
                },
            });
            if(clientDisconnected(req,res))return;
            if(!writerSessionCurrent(turn))return reply(res,503,{ok:false,status:'operator_required',error_code:'operator_required'});
            if(turn.queued&&!result.ok&&OFFER_SESSION_BARRIERS.has(result.status)){
                readyForm=undefined;status=result.status==='account_mismatch'?'account_mismatch':'operator_required';
            }
            if(result.ok&&validAccount(result.affiliate_id)){
                if(!accountId){
                    lastOfferOutcome=undefined;
                    accountId=result.affiliate_id;
                    await writeFile(accountFile+'.tmp',accountId+'\n',{mode:0o600}).catch(()=>{});
                    await rename(accountFile+'.tmp',accountFile).catch(()=>{});
                }
                status='ready';
            }
            return reply(res,result.ok?200:502,result);
        }catch(e){
            const code=e?.code||e?.message||'portal_shortlink_error';
            const errStatus=e?.status||(['cookie_expired','verification_required','invalid_input'].includes(code)?code:'error');
            if(turn.queued&&OFFER_SESSION_BARRIERS.has(errStatus)){
                readyForm=undefined;status=errStatus==='account_mismatch'?'account_mismatch':'operator_required';
            }
            return reply(res,errStatus==='invalid_input'?400:502,{
                ok:false,
                status:errStatus,
                error_code:code,
                error:turn.queued?'Không tạo được short link từ phiên trình duyệt hiện tại.':(e?.message||'Failed to generate short links in LG Chromium.'),
                items:[],
            });
        }finally{busy=false;}
    }
    return reply(res,404,{ok:false});
});
const closeConsole=attachConsole({server,WebSocketServer,token,socketPath:rfbSocket,
    allowed:()=>Boolean(page&&browser?.connected&&!busy&&!stopping&&['connecting','login_required','account_mismatch','operator_required','unsupported_form'].includes(status))});
server.requestTimeout=120000;
server.listen(8767,'127.0.0.1',()=>console.log('LG browser worker listening locally'));
timer=setInterval(()=>void tick(),4000);
if(accountId)void connect();
async function stop(){
    if(stopping)return;stopping=true;clearInterval(timer);closeConsole();server.close();
    await browser?.close().catch(()=>{});x11?.kill();process.exit(0);
}
process.once('SIGTERM',stop);process.once('SIGINT',stop);
