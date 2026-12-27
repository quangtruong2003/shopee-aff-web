import { createServer } from 'node:http';
import { spawn, execFile } from 'node:child_process';
import { promisify } from 'node:util';
import { timingSafeEqual } from 'node:crypto';
import { existsSync } from 'node:fs';
import { mkdir } from 'node:fs/promises';
import { dirname, resolve } from 'node:path';
import { homedir } from 'node:os';
import { pathToFileURL } from 'node:url';
import { validateJob } from './worker.mjs';

const execFileAsync = promisify(execFile);
const ORIGIN = 'https://affiliate.shopee.vn';
const ACCOUNT = ORIGIN + '/account_setting';
const SHORT_LINK = /^https:\/\/s\.shopee\.vn\/[A-Za-z0-9]+$/;
const fail = code => { throw new Error(code); };
const bridgePath = resolve(import.meta.dirname, 'uia-bridge.ps1');
const root = resolve(process.env.LOCALAPPDATA || homedir(), 'shopee-affiliate-worker');
const profile = resolve(process.env.SHOPEE_WORKER_PROFILE || resolve(root, 'profile-chrome'));
const chromePath = process.env.SHOPEE_WORKER_CHROME_PATH?.trim()
    || [process.env.PROGRAMFILES, process.env['PROGRAMFILES(X86)'], process.env.LOCALAPPDATA]
        .filter(Boolean)
        .map(base => resolve(base, 'Google', 'Chrome', 'Application', 'chrome.exe'))
        .find(candidate => existsSync(candidate));

function equalToken(a, b) {
    const aa = Buffer.from(a || ''), bb = Buffer.from(b);
    return aa.length === bb.length && timingSafeEqual(aa, bb);
}

function reply(res, status, payload) {
    res.writeHead(status, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' });
    res.end(JSON.stringify(payload));
}

async function readJson(req) {
    const chunks = []; let size = 0;
    for await (const chunk of req) {
        size += chunk.length;
        if (size > 4096) fail('request_too_large');
        chunks.push(chunk);
    }
    return JSON.parse(Buffer.concat(chunks).toString('utf8'));
}

async function runBridge(processId, action, args = [], timeout = 30000) {
    const cliArgs = ['-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', bridgePath, '-Action', action, '-ProcessId', String(processId), ...args];
    const { stdout } = await execFileAsync('powershell.exe', cliArgs, { timeout, windowsHide: true, maxBuffer: 64 * 1024 });
    const line = String(stdout).trim().split(/\r?\n/).filter(Boolean).pop() || '';
    return JSON.parse(line);
}

async function closeStaleChrome(env) {
    const script = [
        '$p = $env:SHOPEE_WORKER_CLEAN_PROFILE',
        "$plain = '--user-data-dir=' + $p",
        "$quoted = '--user-data-dir=\"' + $p + '\"'",
        "Get-CimInstance Win32_Process -Filter \"Name='chrome.exe'\" | Where-Object { $_.CommandLine -and ($_.CommandLine.Contains($plain) -or $_.CommandLine.Contains($quoted)) } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }",
    ].join('; ');
    await execFileAsync('powershell.exe', ['-NoProfile', '-NonInteractive', '-Command', script], {
        timeout: 15000, windowsHide: true, env: { ...env, SHOPEE_WORKER_CLEAN_PROFILE: profile },
    }).catch(() => {});
    await new Promise(resolveWait => setTimeout(resolveWait, 500));
}

async function main() {
    if (process.platform !== 'win32' || !chromePath) fail('chrome_not_found');
    const token = process.env.SHOPEE_WORKER_TOKEN || '';
    if (token.length < 32) fail('worker_token_required');
    const port = Number(process.env.SHOPEE_WORKER_PORT || '8766');
    if (!Number.isInteger(port) || port < 1024 || port > 65535) fail('invalid_port');

    let accountId = (process.env.SHOPEE_WORKER_AFFILIATE_ID || '').trim();
    const auto = process.argv.includes('--auto');
    if (!/^[0-9]{5,20}$/.test(accountId)) {
        const ticket = process.env.SHOPEE_WORKER_PAIR_TICKET || '';
        if (!auto || !/^[0-9a-f]{64}$/.test(ticket)) fail('pairing_required');
        const res = await fetch('https://hoantienshopee.online/api/shopee-worker/pair', {
            method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify({ ticket, token }), redirect: 'error', signal: AbortSignal.timeout(10000),
        });
        if (!res.ok) fail('pairing_failed');
        const data = await res.json();
        if (data.ok !== true || !/^[0-9]{5,20}$/.test(data.affiliate_id)) fail('pairing_failed');
        accountId = String(data.affiliate_id);
        delete process.env.SHOPEE_WORKER_PAIR_TICKET;
    }

    await mkdir(dirname(profile), { recursive: true, mode: 0o700 });
    const env = { ...process.env };
    for (const key of ['SHOPEE_WORKER_TOKEN', 'SHOPEE_WORKER_PAIR_TICKET', 'SHOPEE_WORKER_AUTHORIZED', 'SHOPEE_WORKER_AFFILIATE_ID']) delete env[key];
    await closeStaleChrome(env);
    const initialUrl = ORIGIN + '/offer/custom_link';
    const baseArgs = [`--user-data-dir=${profile}`, '--force-renderer-accessibility', '--no-first-run', '--no-default-browser-check'];
    const child = spawn(chromePath, [...baseArgs, 'about:blank'], { stdio: 'ignore', env });
    await new Promise(resolveWait => setTimeout(resolveWait, 4000));
    if (child.exitCode !== null) fail('chrome_launch_failed');
    // First paint from a neutral tab; Shopee's SPA reliably renders when opened as a second tab.
    // The bridge prunes every non-selected tab on each status/generate call, leaving one tab.
    spawn(chromePath, [`--user-data-dir=${profile}`, initialUrl], { stdio: 'ignore', env, detached: true }).unref();

    let busy = false, paused = false, stopped = false, status = 'connecting', refreshing = false, healing = false;
    let reloadAttempted = false, healBackoff = 10000, nextHealAt = 0;
    let lastError = '';
    const sleep = ms => new Promise(resolveWait => setTimeout(resolveWait, ms));
    const openFreshTab = () => {
        if (stopped || paused || healing || child.exitCode !== null) return false;
        healing = true;
        spawn(chromePath, [`--user-data-dir=${profile}`, initialUrl], { stdio: 'ignore', env, detached: true }).unref();
        setTimeout(() => { healing = false; }, 4000);
        return true;
    };
    const resetHeal = () => { reloadAttempted = false; healBackoff = 10000; nextHealAt = 0; };
    const heal = async () => {
        if (stopped || paused || healing || child.exitCode !== null) return;
        const now = Date.now();
        if (now < nextHealAt) return;
        if (!reloadAttempted) {
            reloadAttempted = true;
            healing = true;
            try {
                const info = await runBridge(child.pid, 'reload', [], 8000).catch(() => ({ ok: false }));
                nextHealAt = Date.now() + 4000;
                if (info?.ok === true) return;
            } finally { healing = false; }
        }
        if (!openFreshTab()) return;
        nextHealAt = Date.now() + healBackoff;
        healBackoff = Math.min(healBackoff * 2, 60000);
    };
    const waitForReady = async timeoutMs => {
        const deadline = Date.now() + timeoutMs;
        while (!stopped && child.exitCode === null && Date.now() < deadline) {
            await sleep(1000);
            try {
                const info = await runBridge(child.pid, 'status', [], 4000);
                if (info?.ok === true) return true;
            } catch {}
        }
        return false;
    };
    const refreshStatus = async () => {
        if (stopped || refreshing || busy || paused) return;
        if (child.exitCode !== null) { status = 'operator_required'; return; }
        refreshing = true;
        try {
            const info = await runBridge(child.pid, 'status', [], 10000);
            if (stopped) return;
            if (info?.error) throw new Error(info.error);
            status = info?.state === 'ready' ? 'ready' : info?.state === 'loading' ? 'connecting' : 'login_required';
            if (status === 'ready') resetHeal();
        } catch (e) {
            if (!stopped) { status = 'connecting'; await heal(); }
        } finally {
            refreshing = false;
        }
    };

    const server = createServer(async (req, res) => {
        if (!equalToken(req.headers.authorization, 'Bearer ' + token)) return reply(res, 401, { ok: false, error: 'unauthorized' });
        if (req.method === 'GET' && req.url === '/health') {
            const ready = status === 'ready' && !paused && !busy;
            return reply(res, ready ? 200 : 503, { ok: ready, busy, paused, status: paused ? 'operator_required' : busy ? 'busy' : status, affiliate_id: accountId });
        }
        if (req.method !== 'POST' || req.url !== '/v1/short-links') return reply(res, 404, { ok: false });
        if (paused || busy || status !== 'ready') return reply(res, 503, { ok: false, error: paused ? 'operator_required' : busy ? 'busy' : status });
        busy = true;
        try {
            let job;
            try { job = validateJob(await readJson(req), accountId); }
            catch { return reply(res, 400, { ok: false, error: 'invalid_job' }); }
            try {
                const budgetMs = 22000;
                const startedAt = Date.now();
                const generate = () => runBridge(child.pid, 'generate', [
                    '-ProductUrl', job.product_url,
                    '-SubIdsBase64', Buffer.from(JSON.stringify(job.sub_ids), 'utf8').toString('base64'),
                ], Math.max(2000, budgetMs - (Date.now() - startedAt)));
                let info;
                try {
                    info = await generate();
                    if (info?.ok !== true) throw new Error(info?.error || 'bridge_failed');
                } catch (firstError) {
                    lastError = String(firstError?.message || firstError).slice(0, 120);
                    if (paused || stopped || child.exitCode !== null || Date.now() - startedAt > 8000) throw firstError;
                    if (openFreshTab()) await waitForReady(Math.min(6000, budgetMs - (Date.now() - startedAt) - 3000));
                    info = await generate();
                }
                if (info?.ok !== true || typeof info.short_link !== 'string' || !SHORT_LINK.test(info.short_link)) {
                    throw new Error('bridge_failed:' + (info?.error || 'invalid_result'));
                }
                return reply(res, 200, { ok: true, product_url: job.product_url, affiliate_id: accountId, sub_ids: job.sub_ids, short_link: info.short_link });
            } catch (e) {
                lastError = String(e?.message || e).slice(0, 120);
                paused = true;
                console.error('Shopee UIA generation failed; inspect the dedicated Chrome window and restart manually.', lastError);
                return reply(res, 503, { ok: false, error: 'operator_required' });
            }
        } finally { busy = false; }
    });

    child.once('exit', () => { stopped = true; server.close(); });
    process.once('SIGINT', () => { stopped = true; child.kill(); server.close(); });
    process.once('SIGTERM', () => { stopped = true; child.kill(); server.close(); });
    server.listen(port, '127.0.0.1', () => console.log('Shopee UIA worker listening on loopback only.'));
    const timer = setInterval(() => void refreshStatus(), 2000);
    void refreshStatus();
    server.on('close', () => clearInterval(timer));
}

if (process.argv[1] && import.meta.url === pathToFileURL(resolve(process.argv[1])).href) {
    main().catch(error => {
        console.error('Shopee UIA worker startup failed; check configuration, profile and authorization.', String(error?.message || error).slice(0, 160));
        process.exitCode = 1;
    });
}
