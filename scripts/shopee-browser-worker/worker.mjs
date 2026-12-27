import { createServer } from 'node:http';
import { createServer as createNetServer } from 'node:net';
import { spawn } from 'node:child_process';
import { existsSync } from 'node:fs';
import { timingSafeEqual } from 'node:crypto';
import { readFile, writeFile, mkdir } from 'node:fs/promises';
import { createInterface } from 'node:readline/promises';
import { resolve, dirname } from 'node:path';
import { homedir } from 'node:os';
import { pathToFileURL } from 'node:url';
import { chromium } from '@playwright/test';
import { ACCOUNT, readCurrentAccount, verifyForm, generateAuto } from './auto-ui.mjs';

const ORIGIN = 'https://affiliate.shopee.vn';
const CUSTOM = ORIGIN + '/offer/custom_link';
const SHORT = /^https:\/\/(?:s\.shopee\.vn|shope\.ee|shopee\.ee|vn\.shp\.ee)\/[A-Za-z0-9]+$/;
const fail = (code) => { throw new Error(code); };

export function validateJob(job, accountId) {
    if (!job || typeof job !== 'object'
        || typeof job.product_url !== 'string' || job.product_url.trim() !== job.product_url || !/^https:\/\/shopee\.vn\/product\/[0-9]+\/[0-9]+$/.test(job.product_url)
        || typeof job.affiliate_id !== 'string' || !/^[0-9]{5,20}$/.test(job.affiliate_id)
        || job.affiliate_id !== accountId
        || !Array.isArray(job.sub_ids) || job.sub_ids.length !== 5
        || job.sub_ids.some(s => typeof s !== 'string' || s.trim() !== s || !/^[A-Za-z0-9_]{0,50}$/.test(s))) {
        fail('invalid_job');
    }
    return { product_url: job.product_url, affiliate_id: job.affiliate_id, sub_ids: [...job.sub_ids] };
}

export function validateConfig(c) {
    if (!c || typeof c.affiliateId !== 'string' || !/^[0-9]{5,20}$/.test(c.affiliateId)) fail('invalid_account');
    const account = new URL(c.accountUrl);
    if (account.origin !== ORIGIN || account.username || account.password || account.hash) fail('invalid_account_url');
    const s = c.selectors;
    if (!s || !Array.isArray(s.subIds) || s.subIds.length !== 5
        || [s.accountId, s.product, s.submit, s.result, ...s.subIds].some(v => typeof v !== 'string' || !v.trim())
        || new Set([s.product, s.submit, s.result, ...s.subIds]).size !== 8) fail('invalid_selectors');
    return c;
}

function assertOrigin(page) {
    if (new URL(page.url()).origin !== ORIGIN) fail('login_or_verification_required');
}
async function visible(page, selector) {
    const locator = page.locator(selector);
    await locator.waitFor({state:'visible', timeout: 2500});
    if (await locator.count() !== 1) fail('ambiguous_selector');
    return locator;
}
async function value(locator) {
    return locator.evaluate(el => ['INPUT','TEXTAREA'].includes(el.tagName) ? el.value : (el.getAttribute('href') || el.textContent || '').trim());
}
export function extractShort(value) {
    const str = String(value).trim();
    if (!SHORT.test(str)) fail('invalid_short_link');
    return str;
}
export async function generate(page, c, job) {
    const s = c.selectors;
    await page.goto(c.accountUrl, {waitUntil:'domcontentloaded', timeout:5000});
    assertOrigin(page);
    const account = await visible(page, s.accountId);
    const accountText = (await value(account)).trim();
    if (accountText !== job.affiliate_id) fail('account_mismatch');
    await page.goto(CUSTOM, {waitUntil:'domcontentloaded', timeout:5000});
    assertOrigin(page);
    if (new URL(page.url()).pathname.replace(/\/$/, '') !== '/offer/custom_link') fail('login_or_verification_required');
    const product = await visible(page, s.product);
    await product.fill(job.product_url, {timeout:2500});
    if (await product.inputValue() !== job.product_url) fail('product_changed');
    // All five slots are required, including empty interior slots. Never sanitize or shift them.
    for (let i=0; i<5; i++) {
        const slot = await visible(page, s.subIds[i]);
        await slot.fill(job.sub_ids[i], {timeout:2500});
        if (await slot.inputValue() !== job.sub_ids[i]) fail('tracking_changed');
    }
    for (let i=0; i<5; i++) {
        if (await page.locator(s.subIds[i]).inputValue() !== job.sub_ids[i]) fail('tracking_changed');
    }
    if (await product.inputValue() !== job.product_url) fail('product_changed');
    const result = page.locator(s.result);
    if (await result.count() > 1) fail('ambiguous_result');
    if (await result.count() === 1 && (await value(result)).trim() !== '') fail('stale_result');
    const submit = await visible(page, s.submit);
    await submit.click({timeout:2500});
    // Only a new value in the specifically configured result element is accepted.
    await page.waitForFunction(selector => {
        const nodes = document.querySelectorAll(selector);
        if (nodes.length !== 1) return false;
        const el = nodes[0];
        return Boolean((['INPUT','TEXTAREA'].includes(el.tagName) ? el.value : el.getAttribute('href') || el.textContent || '').trim());
    }, s.result, {timeout:5000});
    assertOrigin(page);
    return extractShort(await value(await visible(page, s.result)));
}

const defaultRoot = resolve(process.env.LOCALAPPDATA || homedir(), 'shopee-affiliate-worker');
const channel = (process.env.SHOPEE_WORKER_CHANNEL ?? 'chrome').trim();
const profile = resolve(process.env.SHOPEE_WORKER_PROFILE || resolve(defaultRoot, channel === 'chrome' ? 'profile-chrome' : 'profile'));
const configPath = resolve(process.env.SHOPEE_WORKER_CONFIG || resolve(defaultRoot,'config.json'));
const chromePath = process.env.SHOPEE_WORKER_CHROME_PATH?.trim()
    || [process.env.PROGRAMFILES, process.env['PROGRAMFILES(X86)'], process.env.LOCALAPPDATA]
        .filter(Boolean)
        .map(root => resolve(root, 'Google', 'Chrome', 'Application', 'chrome.exe'))
        .find(candidate => existsSync(candidate));

function reserveLoopbackPort() {
    return new Promise((resolvePort, reject) => {
        const server = createNetServer();
        server.once('error', reject);
        server.listen(0, '127.0.0.1', () => {
            const { port } = server.address();
            server.close(error => error ? reject(error) : resolvePort(port));
        });
    });
}

export function chromeLaunchArgs(profileDir, port, initialUrl = 'about:blank') {
    return [
        `--user-data-dir=${profileDir}`,
        `--remote-debugging-port=${port}`,
        '--no-first-run',
        '--no-default-browser-check',
        initialUrl,
    ];
}

export async function openChrome(profileDir, { attach = true, initialUrl = 'about:blank' } = {}) {
    if (channel !== 'chrome' || !chromePath) fail('chrome_not_found');
    await mkdir(profileDir, { recursive: true, mode: 0o700 });
    const port = await reserveLoopbackPort();
    // Launch normal Chrome with a fixed loopback debugging port. Playwright's own
    // persistent launcher adds --remote-debugging-pipe, which makes navigator.webdriver
    // true; Shopee then redirects the logged-in session to /verify/traffic/error.
    const env = { ...process.env };
    for (const key of ['SHOPEE_WORKER_TOKEN', 'SHOPEE_WORKER_PAIR_TICKET', 'SHOPEE_WORKER_AUTHORIZED']) delete env[key];
    const child = spawn(chromePath, chromeLaunchArgs(profileDir, port, initialUrl), { stdio: 'ignore', env });
    let exited = false;
    const closeCallbacks = [];
    let closeNotified = false;
    const notifyClose = () => {
        if (closeNotified) return;
        closeNotified = true;
        for (const callback of closeCallbacks) callback();
    };
    child.once('error', () => { exited = true; notifyClose(); });
    child.once('exit', () => { exited = true; notifyClose(); });
    const endpoint = `http://127.0.0.1:${port}`;
    let ready = false;
    const deadline = Date.now() + 20000;
    while (!ready && !exited && Date.now() < deadline) {
        try {
            const response = await fetch(`${endpoint}/json/version`, { signal: AbortSignal.timeout(1000) });
            ready = response.ok;
        } catch {}
        if (!ready) await new Promise(resolveWait => setTimeout(resolveWait, 200));
    }
    if (!ready) {
        try { child.kill(); } catch {}
        fail(exited ? 'chrome_launch_failed' : 'chrome_launch_timeout');
    }
    const launched = {
        browser: null,
        page: null,
        port,
        endpoint,
        isExited: () => exited,
        onClose: callback => {
            closeCallbacks.push(callback);
            if (exited) notifyClose();
        },
        urls: async () => {
            try {
                const response = await fetch(`${endpoint}/json/list`, { signal: AbortSignal.timeout(1000) });
                if (!response.ok) return [];
                const targets = await response.json();
                return Array.isArray(targets)
                    ? targets.filter(target => target && target.type === 'page' && typeof target.url === 'string').map(target => target.url)
                    : [];
            } catch {
                return [];
            }
        },
        async attach() {
            if (launched.browser && launched.page) return launched.page;
            let browser;
            try {
                browser = await chromium.connectOverCDP(endpoint);
            } catch {
                try { child.kill(); } catch {}
                fail('chrome_connect_failed');
            }
            const context = browser.contexts()[0];
            if (!context) {
                await browser.close().catch(() => {});
                try { child.kill(); } catch {}
                fail('browser_context_missing');
            }
            const pages = context.pages();
            const page = pages.find(candidate => {
                try { return new URL(candidate.url()).origin === ORIGIN; } catch { return false; }
            }) || pages.find(candidate => /^https?:/.test(candidate.url())) || pages[0] || await context.newPage();
            if (await page.evaluate(() => navigator.webdriver !== false).catch(() => true)) {
                await browser.close().catch(() => {});
                try { child.kill(); } catch {}
                fail('automation_detected');
            }
            for (const extra of pages) {
                if (extra !== page) await extra.close().catch(() => {});
            }
            context.on('page', extra => {
                if (extra !== page) extra.close().catch(() => {});
            });
            browser.once('disconnected', notifyClose);
            launched.browser = browser;
            launched.page = page;
            return page;
        },
        async close() {
            if (!launched.browser && !exited) {
                await chromium.connectOverCDP(endpoint).then(existing => existing.close()).catch(() => {});
            }
            await launched.browser?.close().catch(() => {});
            if (!exited) {
                await Promise.race([
                    new Promise(resolveExit => child.once('exit', resolveExit)),
                    new Promise(resolveWait => setTimeout(resolveWait, 1500)),
                ]);
                if (!exited) { try { child.kill(); } catch {} }
            }
        },
    };
    if (attach) {
        try {
            await launched.attach();
        } catch (error) {
            try { child.kill(); } catch {}
            throw error;
        }
    }
    return launched;
}
function equalToken(a,b) {
    const aa=Buffer.from(a || ''), bb=Buffer.from(b);
    return aa.length===bb.length && timingSafeEqual(aa,bb);
}
async function readJson(req) {
    const chunks=[]; let size=0;
    for await (const chunk of req) {
        size+=chunk.length;
        if(size>4096) fail('request_too_large');
        chunks.push(chunk);
    }
    return JSON.parse(Buffer.concat(chunks).toString('utf8'));
}
function reply(res,status,payload) {
    res.writeHead(status, {'Content-Type':'application/json','Cache-Control':'no-store'});
    res.end(JSON.stringify(payload));
}

// Operator-guided calibration against the actual authenticated UI. No account secrets are read.
async function pickSelector(page, label) {
    console.log('Click the exact visible element for: '+label);
    const selector=await page.evaluate(() => new Promise(resolve => {
        const pick=event=>{
            event.preventDefault();
            event.stopImmediatePropagation();
            const el=event.target.closest('input,textarea,button,a,[role="button"]') || event.target;
            const path=[];
            for(let node=el;node && node.nodeType===1;node=node.parentElement){
                if(node.id && document.querySelectorAll('#'+CSS.escape(node.id)).length===1){
                    path.unshift('#'+CSS.escape(node.id)); break;
                }
                const tag=node.localName;
                let nth=1;for(let prev=node.previousElementSibling;prev;prev=prev.previousElementSibling)if(prev.localName===tag)nth++;
                path.unshift(tag+':nth-of-type('+nth+')');
            }
            window.removeEventListener('click',pick,true);
            resolve(path.join(' > '));
        };
        window.addEventListener('click',pick,true);
    }));
    assertOrigin(page);
    return selector;
}
async function calibrate(page) {
    const rl=createInterface({input:process.stdin,output:process.stdout});
    try {
        await rl.question('Sign in manually and navigate to Account Settings. Press Enter here when Affiliate ID is visible. ');
        assertOrigin(page);
        const accountUrl=page.url();
        const accountId=await pickSelector(page,'Affiliate ID (numeric value only)');
        const affiliateId=(await value(await visible(page,accountId))).trim();
        if(!/^[0-9]{5,20}$/.test(affiliateId)) fail('invalid_account');
        await page.goto(CUSTOM,{waitUntil:'domcontentloaded'});
        await rl.question('Open the Custom Link form with all five Sub ID fields visible. Press Enter here. ');
        assertOrigin(page);
        const product=await pickSelector(page,'product URL field');
        const subIds=[];
        for(let i=1;i<=5;i++) subIds.push(await pickSelector(page,'Sub ID '+i));
        const submit=await pickSelector(page,'Generate/Get Link button');
        await rl.question('Manually create one diagnostic link using a product of your choice, then press Enter here. ');
        assertOrigin(page);
        const result=await pickSelector(page,'generated short-link field only');
        extractShort(await value(await visible(page,result)));
        const c=validateConfig({affiliateId,accountUrl,selectors:{accountId,product,subIds,submit,result}});
        await mkdir(dirname(configPath),{recursive:true,mode:0o700});
        await writeFile(configPath,JSON.stringify(c,null,2)+'\n',{mode:0o600,flag:'wx'});
        console.log('Calibration saved outside the repository. Close browser; run worker only after authorization.');
    } finally {rl.close();}
}

const sleep = ms => new Promise(resolveSleep => setTimeout(resolveSleep, ms));
const loginUrl = next => 'https://shopee.vn/buyer/login?next=' + encodeURIComponent(next);

async function waitForAffiliatePage(launched, timeoutMs, onPoll) {
    const deadline = Date.now() + timeoutMs;
    let stableOrigin = false;
    while (Date.now() < deadline) {
        if (launched.isExited()) return false;
        const urls = await launched.urls();
        if (onPoll) onPoll(urls);
        const onAffiliate = urls.some(url => {
            try { return new URL(url).origin === ORIGIN; } catch { return false; }
        });
        if (onAffiliate && stableOrigin) return true;
        stableOrigin = onAffiliate;
        await sleep(1000);
    }
    return false;
}

async function main() {
    // Persistent profiles may contain login credentials. Use a dedicated profile outside the repository.
    await mkdir(dirname(profile), {recursive:true, mode:0o700});
    const setup = process.argv.includes('--setup');
    if (setup) {
        const launched=await openChrome(profile, {attach:false, initialUrl:loginUrl(CUSTOM)});
        if(process.argv.includes('--calibrate')) {
            try {
                console.log('Sign in in the opened Chrome window; calibration continues after Affiliate loads.');
                if(!await waitForAffiliatePage(launched, 10*60*1000)) fail('login_required');
                await launched.attach();
                await calibrate(launched.page);
            } finally { await launched.close(); }
        } else {
            console.log('Sign in manually, verify your Affiliate ID, inspect selectors, then close the browser.');
        }
        return;
    }
    if(process.env.SHOPEE_WORKER_AUTHORIZED !== '1') fail('automation_not_authorized');
    const token=process.env.SHOPEE_WORKER_TOKEN || '';
    if(token.length<32) fail('worker_token_required');
    const auto=process.argv.includes('--auto');
    let accountId;
    let c;
    if(auto){
        const ticket=process.env.SHOPEE_WORKER_PAIR_TICKET || '';
        if(!/^[0-9a-f]{64}$/.test(ticket)||! /^[0-9a-f]{64}$/.test(token)) fail('pairing_required');
        const res=await fetch('https://hoantienshopee.online/api/shopee-worker/pair',{
            method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json'},
            body:JSON.stringify({ticket,token}),redirect:'error',signal:AbortSignal.timeout(10000)
        });
        if(!res.ok) fail('pairing_failed');
        const data=await res.json();
        if(data.ok!==true||! /^[0-9]{5,20}$/.test(data.affiliate_id)) fail('pairing_failed');
        accountId=data.affiliate_id;
        delete process.env.SHOPEE_WORKER_PAIR_TICKET;
    }else{
        c=validateConfig(JSON.parse(await readFile(configPath,'utf8')));
        accountId=c.affiliateId;
    }
    const port=Number(process.env.SHOPEE_WORKER_PORT || '8765');
    if(!Number.isInteger(port)||port<1024||port>65535) fail('invalid_port');
    // Login happens before Playwright attaches, so Google/Shopee authenticate a normal Chrome session.
    const launched=await openChrome(profile, {attach:false, initialUrl:loginUrl(ACCOUNT)});
    let page=null;
    let busy=false, paused=false, status='connecting';
    let stopped=false;
    async function connect(){
        const deadline=Date.now()+10*60*1000;
        try {
            const attached=await waitForAffiliatePage(launched, 10*60*1000, urls => {
                if(urls.some(url => /buyer\/login|accounts\.google\.com|\/verify\/traffic/.test(url))) status='login_required';
            });
            if(!attached){if(!stopped) status='operator_required';return;}
            page=await launched.attach();
        } catch (e) {
            status=e.message==='unsupported_form'?'unsupported_form':'operator_required';
            return;
        }
        page.setDefaultTimeout(2500);
        while(!stopped&&Date.now()<deadline){
            try {
                const u=new URL(page.url());
                if(u.origin==='https://affiliate.shopee.vn' && (u.pathname==='/'||u.pathname.startsWith('/offer/'))){
                    await page.goto(ACCOUNT,{waitUntil:'domcontentloaded',timeout:8000}).catch(()=>{});
                }
                if(new URL(page.url()).origin==='https://affiliate.shopee.vn' && new URL(page.url()).pathname==='/account_setting'){
                    // A login modal may share this route. Never reload it while the operator is signing in.
                    const actual=await readCurrentAccount(page);
                    if(actual){
                        if(actual!==accountId){status='account_mismatch';return;}
                        await verifyForm(page);
                        status='ready';return;
                    }
                }
                status='login_required';
            }catch(e){
                if(e.message==='unsupported_form'){status='unsupported_form';return;}
                status='login_required';
            }
            await sleep(1500);
        }
        if(!stopped) status='operator_required';
    }
    const server=createServer(async (req,res)=>{
        if(!equalToken(req.headers.authorization, 'Bearer '+token)) return reply(res,401,{ok:false,error:'unauthorized'});
        if(req.method==='GET'&&req.url==='/health') return reply(res,status==='ready'&&!paused?200:503,{ok:status==='ready'&&!paused,busy,paused,status:paused?'operator_required':busy?'busy':status,affiliate_id:accountId});
        if(req.method!=='POST'||req.url!=='/v1/short-links') return reply(res,404,{ok:false});
        if(paused||busy||status!=='ready') return reply(res,503,{ok:false,error:paused?'operator_required':busy?'busy':status});
        busy=true;
        try {
            let job;
            try { job=validateJob(await readJson(req),accountId); }
            catch { return reply(res,400,{ok:false,error:'invalid_job'}); }
            try {
                const short_link=auto?await generateAuto(page,job):await generate(page,c,job);
                return reply(res,200,{ok:true,...job,short_link});
            } catch {
                // Fail closed. An operator must inspect and restart; no challenge bypass or retry.
                paused=true;
                console.error('Shopee UI verification failed; inspect the dedicated browser and restart manually.');
                return reply(res,503,{ok:false,error:'operator_required'});
            }
        } finally { busy=false; }
    });
    server.requestTimeout=30000;
    server.listen(port,'127.0.0.1',()=>console.log('Shopee worker listening on loopback only.'));
    const stop=async()=>{stopped=true;server.close();await launched.close();};
    process.once('SIGINT',stop);process.once('SIGTERM',stop);
    launched.onClose(()=>{stopped=true;server.close();});
    connect().catch(()=>{status='operator_required';});
}
if(process.argv[1] && import.meta.url===pathToFileURL(resolve(process.argv[1])).href) {
    main().catch(()=>{console.error('Worker startup failed; check configuration, profile and authorization.');process.exitCode=1;});
}
