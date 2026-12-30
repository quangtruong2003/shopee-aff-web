const PORTAL_ORIGIN = 'https://affiliate.shopee.vn';
const CUSTOM_LINK_URL = `${PORTAL_ORIGIN}/offer/custom_link`;
const CONFIG_PATH = '/api/v3/config/website';
const PROFILE_PATH = '/api/v3/user/profile';
const STATUS_PATH = '/api/v3/user/status';
const GQL_BATCH_CUSTOM_PATH = '/api/v3/gql?q=batchCustomLink';
const GEN_BY_ITEM_PATH = '/api/v1/link/gen_by_item';
const LINK_CONVERSION_PATH = '/api/v3/link/conversion';

const MAX_COOKIE_HEADER_BYTES = 16384;
const MAX_BATCH_URLS = 5;
const AFFILIATE_ID_RE = /^[0-9]{5,20}$/;
const PRODUCT_URL_RE = /^https:\/\/shopee\.vn\/product\/([0-9]+)\/([0-9]+)$/;
const SUB_SLOT_RE = /^[A-Za-z0-9_]{0,50}$/;
const SHORT_LINK_RE = /^https:\/\/(?:s\.shopee\.vn|shope\.ee|shopee\.ee|vn\.shp\.ee)\/[A-Za-z0-9]+$/;
const COOKIE_NAME_RE = /^[A-Za-z0-9!#$%&'*+\-.^_`|~]{1,128}$/;

const COOKIE_ATTRIBUTE_NAMES = new Set([
    'path',
    'domain',
    'expires',
    'max-age',
    'secure',
    'httponly',
    'samesite',
    'priority',
    'partitioned',
]);

const GQL_BATCH_CUSTOM_LINK_QUERY = `
    query batchGetCustomLink($linkParams: [CustomLinkParam!], $sourceCaller: SourceCaller){
      batchCustomLink(linkParams: $linkParams, sourceCaller: $sourceCaller){
        shortLink
        longLink
        failCode
      }
    }
    `;

const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
const CSRF_CACHE_TTL_MS = 10 * 60 * 1000;
const pageCsrfCache = new WeakMap();

function getCachedCsrfToken(rawPage) {
    const entry = rawPage ? pageCsrfCache.get(rawPage) : null;
    if (entry && entry.token && Date.now() < entry.expiresAt) {
        return entry.token;
    }
    return '';
}

function setCachedCsrfToken(rawPage, token) {
    if (!rawPage || typeof token !== 'string' || token.trim() === '') {
        return;
    }
    pageCsrfCache.set(rawPage, {
        token: token.trim(),
        expiresAt: Date.now() + CSRF_CACHE_TTL_MS,
    });
}

function clearCachedCsrfToken(rawPage) {
    if (rawPage) {
        pageCsrfCache.delete(rawPage);
    }
}

function makeError(code, message, status = 'error') {
    const err = new Error(message || code);
    err.code = code;
    err.status = status;
    return err;
}

function isLoginOrVerifyUrl(rawUrl) {
    try {
        const u = new URL(rawUrl);
        if (u.hostname === 'accounts.google.com') {
            return 'cookie_expired';
        }
        const pathAndQuery = `${u.pathname}${u.search}`.toLowerCase();
        if (pathAndQuery.includes('/verify/traffic') || pathAndQuery.includes('/verify/captcha')) {
            return 'verification_required';
        }
        if (/\/buyer\/login|\/login(?:\/|\?|$)/.test(pathAndQuery)) {
            return 'cookie_expired';
        }
    } catch {
        return null;
    }
    return null;
}

/**
 * Parses a raw `Cookie` header string into validated `{ name, value }` pairs.
 */
export function parseCookieHeaderPairs(raw) {
    if (typeof raw !== 'string') {
        return [];
    }
    const trimmed = raw.trim();
    if (!trimmed || Buffer.byteLength(trimmed, 'utf8') > MAX_COOKIE_HEADER_BYTES) {
        return [];
    }

    const map = new Map();
    for (const segment of trimmed.split(';')) {
        const part = segment.trim();
        const eq = part.indexOf('=');
        if (eq <= 0) {
            continue;
        }
        const name = part.slice(0, eq).trim();
        const value = part.slice(eq + 1).trim().replace(/[\r\n\0]/g, '');
        if (!name || !value || COOKIE_ATTRIBUTE_NAMES.has(name.toLowerCase())) {
            continue;
        }
        if (!COOKIE_NAME_RE.test(name) || value.includes(';')) {
            continue;
        }
        map.set(name, value);
    }

    return Array.from(map.entries(), ([name, value]) => ({ name, value }));
}

export function validatePortalShortLinkJob(job) {
    if (!job || typeof job !== 'object') {
        throw makeError('invalid_job', 'Missing portal short-link job payload.', 'invalid_input');
    }
    const affiliateId = typeof job.affiliate_id === 'string' ? job.affiliate_id.trim() : '';
    if (!AFFILIATE_ID_RE.test(affiliateId)) {
        throw makeError('invalid_affiliate_id', 'Affiliate ID is invalid.', 'invalid_input');
    }

    const rawUrls = Array.isArray(job.product_urls)
        ? job.product_urls
        : (typeof job.product_url === 'string' ? [job.product_url] : []);
    if (rawUrls.length === 0 || rawUrls.length > MAX_BATCH_URLS) {
        throw makeError('invalid_product_url', 'Between 1 and 5 Shopee VN product URLs are required.', 'invalid_input');
    }

    const productUrls = rawUrls.map(u => (typeof u === 'string' ? u.trim() : ''));
    for (const url of productUrls) {
        if (!PRODUCT_URL_RE.test(url)) {
            throw makeError('invalid_product_url', 'Product URL must be canonical https://shopee.vn/product/shop_id/item_id.', 'invalid_input');
        }
    }

    if (!Array.isArray(job.sub_ids) || job.sub_ids.length > 5) {
        throw makeError('invalid_sub_id', 'sub_ids must be an array of at most 5 slots.', 'invalid_input');
    }

    const subIds = [];
    for (let i = 0; i < 5; i++) {
        const slot = typeof job.sub_ids[i] === 'string' ? job.sub_ids[i].trim() : '';
        if (!SUB_SLOT_RE.test(slot)) {
            throw makeError('invalid_sub_id', 'Invalid Sub ID slot value.', 'invalid_input');
        }
        subIds.push(slot);
    }

    const cookieHeader = typeof job.cookie_header === 'string' ? job.cookie_header.trim() : '';

    return {
        affiliate_id: affiliateId,
        product_urls: productUrls,
        sub_ids: subIds,
        cookie_header: cookieHeader,
    };
}

/**
 * Applies validated `.shopee.vn` session cookies to Puppeteer Core 26 (`browser.setCookie`)
 * or Playwright (`page.context().addCookies`) so the real Chromium session matches the admin's QR login.
 */
export async function syncPortalCookiesToBrowser(browser, rawPage, cookieHeader) {
    const pairs = parseCookieHeaderPairs(cookieHeader);
    if (pairs.length === 0) {
        return 0;
    }

    const cookies = pairs.map(({ name, value }) => ({
        name,
        value,
        domain: '.shopee.vn',
        path: '/',
        secure: true,
    }));

    if (browser && typeof browser.setCookie === 'function') {
        await browser.setCookie(...cookies);
        return cookies.length;
    }
    if (rawPage && typeof rawPage.context === 'function') {
        const ctx = rawPage.context();
        if (ctx && typeof ctx.addCookies === 'function') {
            await ctx.addCookies(cookies);
            return cookies.length;
        }
    }
    if (rawPage && typeof rawPage.setCookie === 'function') {
        await rawPage.setCookie(...cookies);
        return cookies.length;
    }

    return 0;
}

/**
 * Reads back current `.shopee.vn` cookies from Chromium as a `Cookie` header string (max 16 KB).
 */
export async function readShopeeCookieHeader(browser, rawPage) {
    let rawCookies = [];
    try {
        if (browser && typeof browser.cookies === 'function') {
            rawCookies = await browser.cookies();
        } else if (rawPage && typeof rawPage.context === 'function') {
            const ctx = rawPage.context();
            if (ctx && typeof ctx.cookies === 'function') {
                rawCookies = await ctx.cookies([PORTAL_ORIGIN, 'https://shopee.vn']);
            }
        } else if (rawPage && typeof rawPage.cookies === 'function') {
            rawCookies = await rawPage.cookies(PORTAL_ORIGIN, 'https://shopee.vn');
        }
    } catch {
        return '';
    }

    const map = new Map();
    for (const c of Array.isArray(rawCookies) ? rawCookies : []) {
        const domain = String(c?.domain || '').toLowerCase();
        if (!domain.endsWith('shopee.vn')) {
            continue;
        }
        const name = String(c?.name || '').trim();
        const value = String(c?.value || '').trim().replace(/[\r\n\0]/g, '');
        if (!name || !value || !COOKIE_NAME_RE.test(name) || value.includes(';')) {
            continue;
        }
        map.set(name, value);
    }

    const parts = Array.from(map.entries(), ([name, value]) => `${name}=${value}`);
    const header = parts.join('; ');
    return Buffer.byteLength(header, 'utf8') <= MAX_COOKIE_HEADER_BYTES ? header : '';
}

async function waitForShopeeSecureFetchReady(rawPage, waitHookMs = 3500) {
    const deadline = Date.now() + Math.max(0, waitHookMs);
    while (Date.now() < deadline) {
        const urlIssue = isLoginOrVerifyUrl(rawPage.url());
        if (urlIssue) {
            return urlIssue;
        }

        const state = await rawPage.evaluate(() => {
            const hasShopeeScripts = Array.from(document.scripts || []).some(
                s => typeof s.src === 'string' && s.src.includes('shopeemobile.com'),
            );
            return {
                hooked: Boolean(window.__fu_hook),
                hasShopeeScripts,
                readyState: document.readyState,
            };
        }).catch(() => ({ hooked: false, hasShopeeScripts: false, readyState: 'loading' }));

        if (state.hooked || !state.hasShopeeScripts) {
            return null;
        }

        await sleep(200);
    }

    return isLoginOrVerifyUrl(rawPage.url());
}

async function ensureAffiliatePortalReady(rawPage, { forceReload = false, waitHookMs = 3500 } = {}) {
    let needsNavigate = forceReload;
    if (!needsNavigate) {
        try {
            const current = new URL(rawPage.url());
            if (current.origin !== PORTAL_ORIGIN || isLoginOrVerifyUrl(rawPage.url())) {
                needsNavigate = true;
            }
        } catch {
            needsNavigate = true;
        }
    }

    if (needsNavigate) {
        await rawPage.goto(CUSTOM_LINK_URL, { waitUntil: 'domcontentloaded', timeout: 15000 });
    }

    const issue = await waitForShopeeSecureFetchReady(rawPage, waitHookMs);
    if (issue === 'cookie_expired') {
        throw makeError('cookie_expired', 'Phiên Shopee trên trình duyệt đã hết hạn (chuyển hướng đăng nhập).', 'cookie_expired');
    }
    if (issue === 'verification_required') {
        throw makeError('verification_required', 'Shopee chuyển hướng sang trang xác thực (/verify/traffic).', 'verification_required');
    }
}

async function inPageJsonFetch(rawPage, path, { method = 'GET', headers = {}, body = undefined, timeoutMs } = {}) {
    return rawPage.evaluate(async ({ path, method, headers, body, timeoutMs }) => {
        try {
            const init = {
                method,
                credentials: 'include',
                headers: {
                    Accept: 'application/json, text/plain, */*',
                    'Affiliate-Program-Type': '1',
                    ...headers,
                },
            };
            if (body !== undefined) {
                init.body = body;
            }
            if (timeoutMs) {
                init.signal = AbortSignal.timeout(timeoutMs);
                init.redirect = 'error';
            }
            const res = await window.fetch(path, init);
            const text = await res.text();
            let json = null;
            try {
                json = JSON.parse(text);
            } catch {
                json = null;
            }
            return {
                ok: res.ok,
                status: res.status,
                url: res.url,
                csrfToken: res.headers.get('csrf-token') || res.headers.get('CSRF-Token') || '',
                json,
            };
        } catch (err) {
            return {
                ok: false,
                status: 0,
                url: '',
                csrfToken: '',
                json: null,
                networkError: String(err?.message || err || 'fetch_failed'),
            };
        }
    }, { path, method, headers, body, timeoutMs });
}

const OFFER_READ_BARRIERS = new Set([
    'login_required',
    'cookie_expired',
    'verification_required',
    'account_mismatch',
    'rate_limited',
    'forbidden',
]);

function offerPageError(issue) {
    if (issue === 'cookie_expired') {
        return makeError('cookie_expired', 'Cookie Shopee Affiliate đã hết hạn (chuyển hướng đăng nhập).', 'cookie_expired');
    }

    return makeError('verification_required', 'Shopee chuyển hướng sang trang xác thực (/verify/traffic).', 'verification_required');
}

async function waitForOfferSdkReady(rawPage, waitMs = 5000) {
    const deadline = Date.now() + waitMs;
    while (Date.now() < deadline) {
        const issue = isLoginOrVerifyUrl(rawPage.url());
        if (issue) {
            return issue;
        }
        const ready = await rawPage.evaluate(() => ({
            fu: Boolean(window.__fu_hook),
            sap: Boolean(window.__sap_hook_fetch),
        })).catch(() => ({ fu: false, sap: false }));
        if (ready.fu && ready.sap) {
            return null;
        }
        await sleep(150);
    }

    return isLoginOrVerifyUrl(rawPage.url());
}

/**
 * Shopee's offer endpoint runs behind the portal's anti-bot gate. Signed headers are only
 * accepted from the official product-offer page route, so each lookup opens that page
 * (the same request the Shopee frontend makes) before reading the offer in-page.
 */
async function navigateToOfferPage(rawPage, targetUrl) {
    await rawPage.goto(targetUrl, { waitUntil: 'domcontentloaded', timeout: 15000 });
    const issue = isLoginOrVerifyUrl(rawPage.url());
    if (issue) {
        throw offerPageError(issue);
    }
}

function isOfferResponseUrl(rawUrl, itemId) {
    try {
        const url = new URL(rawUrl);
        return url.origin === PORTAL_ORIGIN
            && url.pathname === '/api/v3/offer/product'
            && url.searchParams.get('item_id') === itemId;
    } catch {
        return false;
    }
}

async function readOfferDetailFromPage(rawPage, itemId, readInPage) {
    const responsePromise = typeof rawPage.waitForResponse === 'function'
        ? rawPage.waitForResponse(
            response => isOfferResponseUrl(response.url(), itemId),
            { timeout: 12000 },
        ).then(async response => ({
            status: response.status(),
            ok: response.status() >= 200 && response.status() < 300,
            url: response.url(),
            json: await response.json().catch(() => null),
        })).catch(() => null)
        : Promise.resolve(null);

    await navigateToOfferPage(rawPage, `${PORTAL_ORIGIN}/offer/product_offer/${itemId}`);
    const captured = await responsePromise;
    if (captured) {
        const pageIssue = isLoginOrVerifyUrl(rawPage.url());
        if (pageIssue) {
            throw offerPageError(pageIssue);
        }
        const error = classifyOfferInPageError(captured);
        if (error) {
            throw makeError(error.status);
        }
        return captured.json?.data;
    }

    const hookIssue = await waitForOfferSdkReady(rawPage);
    if (hookIssue) {
        throw offerPageError(hookIssue);
    }
    return readInPage(`/api/v3/offer/product?item_id=${itemId}`);
}

export async function fetchProductOffersInPage(rawPage, job, accountId) {
    const ids = job?.item_ids;
    const keyword = typeof job?.keyword === 'string' ? job.keyword.trim() : '';
    const detail = Array.isArray(ids) && ids.length > 0 && ids.length <= 6
        && ids.every(id => typeof id === 'string' && /^[1-9]\d{0,19}$/.test(id));
    const integerInRange = (value, min, max, fallback) => {
        if (value === undefined || value === null) return fallback;
        const number = Number(value);
        return Number.isInteger(number) && number >= min && number <= max ? number : null;
    };
    const listType = integerInRange(job?.list_type, 0, 20, 0);
    const sortType = integerInRange(job?.sort_type, 1, 20, 1);
    const pageOffset = integerInRange(job?.page_offset, 0, 100000, 0);
    const pageLimit = integerInRange(job?.page_limit, 1, 50, 30);
    const matchType = integerInRange(job?.match_type, 1, 3, null);
    const matchId = typeof job?.match_id === 'string' ? job.match_id.trim() : '';
    const filterTypes = Array.isArray(job?.filter_types)
        ? job.filter_types.filter(value => typeof value === 'string' && /^[A-Za-z0-9_]{1,40}$/.test(value)).slice(0, 20)
        : [];
    const filterShopTypes = Array.isArray(job?.filter_shop_types)
        ? job.filter_shop_types.filter(value => typeof value === 'string' && /^[A-Za-z0-9_]{1,40}$/.test(value)).slice(0, 20)
        : [];
    const searchValid = listType !== null && sortType !== null && pageOffset !== null && pageLimit !== null
        && keyword.length <= 120
        && (matchType === null ? matchId === '' : /^[1-9][0-9]{0,19}$/.test(matchId))
        && (keyword.length > 0 || job?.list_type !== undefined || matchType !== null || filterTypes.length > 0);
    if (!AFFILIATE_ID_RE.test(accountId) || job?.affiliate_id !== accountId ||
        !(detail ? !keyword && !matchId : ids === undefined && searchValid)) {
        throw makeError('invalid_job');
    }
    if (new URL(rawPage.url()).origin !== PORTAL_ORIGIN || isLoginOrVerifyUrl(rawPage.url())) {
        throw makeError('login_required');
    }
    const read = async path => {
        const resp = await inPageJsonFetch(rawPage, path, { timeoutMs: 3000 });
        const error = classifyOfferInPageError(resp);
        if (error) throw makeError(error.status);
        return resp.json.data;
    };
    const status = await read(STATUS_PATH);
    const actual = extractAffiliateId(status) || extractAffiliateId(status, await read(PROFILE_PATH));
    if (actual !== accountId) throw makeError('account_mismatch');
    const base = '/api/v3/offer/product';
    const initialUrl = rawPage.url();
    const restore = async () => {
        try {
            if (typeof rawPage.goto === 'function' && rawPage.url() !== initialUrl) {
                await rawPage.goto(initialUrl, { waitUntil: 'domcontentloaded', timeout: 15000 });
            }
        } catch {
            // Best-effort restore; callers re-verify readiness before writing short links.
        }
    };

    try {
        if (detail) {
            const offers = [];
            let firstError = null;
            for (const id of [...new Set(ids)]) {
                try {
                    const offer = await readOfferDetailFromPage(rawPage, id, read);
                    if (offer) offers.push(offer);
                } catch (error) {
                    firstError ??= error;
                    if (OFFER_READ_BARRIERS.has(error?.code)) {
                        throw error;
                    }
                }
            }
            if (!offers.length) throw firstError || makeError('no_offer');
            return { ok: true, affiliate_id: actual, offers };
        }
        await navigateToOfferPage(rawPage, `${PORTAL_ORIGIN}/offer/product_offer`);
        const hookIssue = await waitForOfferSdkReady(rawPage);
        if (hookIssue) throw offerPageError(hookIssue);
        const params = new URLSearchParams({
            list_type: String(listType),
            sort_type: String(sortType),
            page_offset: String(pageOffset),
            page_limit: String(pageLimit),
            client_type: '1',
        });
        if (keyword) params.set('keyword', keyword);
        if (matchType !== null) {
            params.set('match_type', String(matchType));
            params.set('match_id', matchId);
        }
        for (const value of filterTypes) params.append('filter_types', value);
        for (const value of filterShopTypes) params.append('filter_shop_types', value);
        return { ok: true, affiliate_id: actual, search: await read(base + '/list?' + params) };
    } finally {
        await restore();
    }
}

function classifyOfferInPageError(resp) {
    if (!resp || resp.status === 0) {
        return {
            status: 'error',
            error_code: 'network_error',
            message: resp?.networkError || 'Không gọi được API Shopee từ trình duyệt LG.',
        };
    }

    const urlIssue = isLoginOrVerifyUrl(resp.url || '');
    if (urlIssue === 'verification_required') {
        return {
            status: 'verification_required',
            error_code: 'verification_required',
            message: 'Shopee chuyển hướng sang trang xác thực (/verify/traffic).',
        };
    }
    if (urlIssue === 'cookie_expired') {
        return {
            status: 'cookie_expired',
            error_code: 'cookie_expired',
            message: 'Cookie Shopee Affiliate đã hết hạn (chuyển hướng đăng nhập).',
        };
    }

    if (resp.status === 429) {
        return {
            status: 'rate_limited',
            error_code: 'rate_limited',
            message: 'Shopee đang tạm giới hạn tần suất (HTTP 429).',
        };
    }

    const body = resp.json && typeof resp.json === 'object' ? resp.json : {};
    const sgwError = Number(body.error ?? body['3'] ?? body.code ?? 0);
    const actionType = Number(body.action_type ?? body['0'] ?? 0);
    const redirectToError = body.redirect_to_error_page ?? body['9'] ?? false;
    if (sgwError === 90309999 || (actionType === 2 && redirectToError === true)) {
        return {
            status: 'verification_required',
            error_code: sgwError === 90309999 ? '90309999' : 'verification_required',
            message: 'Shopee yêu cầu xác thực lưu lượng.',
        };
    }

    const code = 'code' in body ? Number(body.code) : null;
    const msg = String(body.msg ?? body.message ?? body.error_message ?? body.error_msg ?? '').trim();
    const lower = msg.toLowerCase();
    if (resp.status === 401 || body.is_login === false || code === 30001 || code === 30002
        || lower.includes('no login') || lower.includes('cookie incorrect')) {
        return {
            status: 'cookie_expired',
            error_code: code === 30001 || code === 30002 ? String(code) : 'cookie_expired',
            message: 'Phiên Cookie Shopee đã hết hạn hoặc không hợp lệ.',
        };
    }

    if (lower.includes('csrf')) {
        return {
            status: 'csrf_invalid',
            error_code: 'csrf_invalid',
            message: 'CSRF token đã hết hiệu lực.',
        };
    }

    if (code !== null && code !== 0) {
        return {
            status: 'error',
            error_code: `shopee_code_${code}`,
            message: msg ? `Shopee trả về lỗi (${code}): ${msg}` : `Shopee trả về mã lỗi ${code}.`,
        };
    }

    if (resp.status === 403) {
        return {
            status: 'forbidden',
            error_code: 'http_403',
            message: 'Shopee từ chối truy cập API offer (HTTP 403).',
        };
    }

    if (!resp.ok || !resp.json) {
        return {
            status: 'error',
            error_code: `http_${resp.status}`,
            message: `Shopee Affiliate trả về HTTP ${resp.status}.`,
        };
    }

    return null;
}

function classifyInPageError(resp, { isGraphQl = false } = {}) {
    if (!resp || resp.status === 0) {
        return {
            status: 'error',
            error_code: 'network_error',
            message: resp?.networkError || 'Không gọi được API Shopee từ trình duyệt LG.',
        };
    }

    const urlIssue = isLoginOrVerifyUrl(resp.url || '');
    if (urlIssue === 'verification_required') {
        return {
            status: 'verification_required',
            error_code: 'verification_required',
            message: 'Shopee chuyển hướng sang trang xác thực (/verify/traffic).',
        };
    }
    if (urlIssue === 'cookie_expired') {
        return {
            status: 'cookie_expired',
            error_code: 'cookie_expired',
            message: 'Cookie Shopee Affiliate đã hết hạn (chuyển hướng đăng nhập).',
        };
    }

    if (resp.status === 429) {
        return {
            status: 'rate_limited',
            error_code: 'rate_limited',
            message: 'Shopee đang tạm giới hạn tần suất (HTTP 429).',
        };
    }

    const body = resp.json && typeof resp.json === 'object' ? resp.json : {};
    const sgwError = Number(body.error ?? body['3'] ?? 0);
    const actionType = Number(body.action_type ?? body['0'] ?? 0);
    const redirectToError = body.redirect_to_error_page ?? body['9'] ?? false;
    if (sgwError === 90309999 || (actionType === 2 && redirectToError === true) || resp.status === 403) {
        const trackingId = String(body.tracking_id ?? body['1'] ?? '').trim();
        const suffix = trackingId ? ` (tracking_id: ${trackingId})` : '';
        return {
            status: 'verification_required',
            error_code: sgwError === 90309999 ? '90309999' : 'http_403_verification',
            message: `Shopee yêu cầu xác thực lưu lượng${suffix}.`,
        };
    }

    if (resp.status === 401) {
        return {
            status: 'cookie_expired',
            error_code: 'cookie_expired',
            message: 'Cookie Shopee Affiliate bị từ chối (HTTP 401).',
        };
    }

    if ('code' in body) {
        const code = Number(body.code);
        const msg = String(body.msg ?? body.message ?? '').trim();
        const lower = msg.toLowerCase();
        if (code === 30001 || code === 30002 || lower.includes('no login') || lower.includes('cookie incorrect')) {
            return {
                status: 'cookie_expired',
                error_code: String(code),
                message: `Phiên Cookie Shopee đã hết hạn hoặc không hợp lệ (mã ${code}).`,
            };
        }
        if (lower.includes('csrf')) {
            return {
                status: 'verification_required',
                error_code: 'csrf_invalid',
                message: 'CSRF token đã hết hiệu lực.',
            };
        }
        if (code !== 0) {
            return {
                status: 'error',
                error_code: `shopee_code_${code}`,
                message: msg ? `Shopee trả về lỗi (${code}): ${msg}` : `Shopee trả về mã lỗi ${code}.`,
            };
        }
    }

    if (isGraphQl && Array.isArray(body.errors) && body.errors.length > 0) {
        const first = body.errors[0] || {};
        const errMsg = String(first.message || 'Shopee GraphQL error.');
        const extCode = String(first.extensions?.code || '');
        const haystack = `${extCode} ${errMsg}`.toLowerCase();
        if (extCode === '30001' || extCode === '30002' || haystack.includes('no login') || haystack.includes('unauthorized')) {
            return {
                status: 'cookie_expired',
                error_code: extCode || 'cookie_expired',
                message: 'Cookie Shopee Affiliate đã hết hạn trên GraphQL.',
            };
        }
        if (haystack.includes('csrf')) {
            return {
                status: 'verification_required',
                error_code: 'csrf_invalid',
                message: 'CSRF token không hợp lệ trên GraphQL.',
            };
        }
        return {
            status: 'error',
            error_code: extCode || 'graphql_error',
            message: errMsg,
        };
    }

    if (!resp.ok || !resp.json) {
        return {
            status: 'error',
            error_code: `http_${resp.status}`,
            message: `Shopee Affiliate trả về HTTP ${resp.status}.`,
        };
    }

    return null;
}

function firstNonEmptyString(candidates) {
    for (const val of candidates) {
        if (typeof val === 'string' && val.trim() !== '') {
            return val.trim().slice(0, 120);
        }
    }
    return null;
}

function extractAffiliateId(statusData, profileData) {
    for (const raw of [
        statusData?.affiliate_id,
        statusData?.affiliateId,
        profileData?.affiliate_id,
        profileData?.affiliateId,
    ]) {
        if (typeof raw === 'number' || typeof raw === 'string') {
            const id = String(raw).trim();
            if (AFFILIATE_ID_RE.test(id)) {
                return id;
            }
        }
    }
    return null;
}

async function fetchCsrfTokenInPage(rawPage, { forceRefresh = false } = {}) {
    if (!forceRefresh) {
        const cached = getCachedCsrfToken(rawPage);
        if (cached) {
            return cached;
        }
    }
    const cfg = await inPageJsonFetch(rawPage, CONFIG_PATH);
    if (cfg.csrfToken) {
        setCachedCsrfToken(rawPage, cfg.csrfToken);
        return cfg.csrfToken;
    }
    const bodyToken = cfg.json?.data?.csrf_token;
    if (typeof bodyToken === 'string' && bodyToken.trim() !== '') {
        const trimmed = bodyToken.trim();
        setCachedCsrfToken(rawPage, trimmed);
        return trimmed;
    }
    const prof = await inPageJsonFetch(rawPage, PROFILE_PATH);
    if (prof.csrfToken) {
        setCachedCsrfToken(rawPage, prof.csrfToken);
    }
    return prof.csrfToken || '';
}

/**
 * Syncs optional cookies into the real Chromium session on LG, loads `affiliate.shopee.vn`,
 * and verifies session identity (`/api/v3/user/profile` + `/api/v3/user/status`) via in-page `window.fetch`.
 */
export async function fetchPortalSessionInPage(
    browser,
    rawPage,
    { cookieHeader = '', forceReload = false, waitHookMs = 3500 } = {},
) {
    const syncedCount = cookieHeader ? await syncPortalCookiesToBrowser(browser, rawPage, cookieHeader) : 0;
    await ensureAffiliatePortalReady(rawPage, {
        forceReload: forceReload || syncedCount > 0,
        waitHookMs,
    });

    const runOnce = async () => {
        clearCachedCsrfToken(rawPage);
        const cfg = await inPageJsonFetch(rawPage, CONFIG_PATH);
        let csrfToken = cfg.csrfToken || (typeof cfg.json?.data?.csrf_token === 'string' ? cfg.json.data.csrf_token.trim() : '');

        const profileResp = await inPageJsonFetch(rawPage, PROFILE_PATH);
        if (profileResp.csrfToken) {
            csrfToken = profileResp.csrfToken;
        }
        const profileErr = classifyInPageError(profileResp);
        if (profileErr) {
            return { ok: false, ...profileErr, csrf_token: csrfToken };
        }

        const statusResp = await inPageJsonFetch(rawPage, STATUS_PATH);
        if (statusResp.csrfToken) {
            csrfToken = statusResp.csrfToken;
        }
        setCachedCsrfToken(rawPage, csrfToken);
        const statusErr = classifyInPageError(statusResp);
        if (statusErr) {
            return { ok: false, ...statusErr, csrf_token: csrfToken };
        }

        const profileData = profileResp.json?.data && typeof profileResp.json.data === 'object' ? profileResp.json.data : {};
        const statusData = statusResp.json?.data && typeof statusResp.json.data === 'object' ? statusResp.json.data : {};
        const affiliateId = extractAffiliateId(statusData, profileData);
        const userName = firstNonEmptyString([
            profileData.shopee_user_name,
            profileData.affiliate_name,
            profileData.user_name,
            profileData.name,
            statusData.user_name,
            statusData.affiliate_name,
        ]);

        if (!affiliateId) {
            return {
                ok: false,
                status: 'cookie_expired',
                error_code: 'affiliate_id_missing',
                message: 'Phiên Cookie trên trình duyệt không trả về Affiliate ID hợp lệ.',
                csrf_token: csrfToken,
            };
        }

        const latestCookieHeader = await readShopeeCookieHeader(browser, rawPage);

        return {
            ok: true,
            status: 'ready',
            affiliate_id: affiliateId,
            user_name: userName,
            csrf_token: csrfToken,
            cookie_header: latestCookieHeader,
            error_code: null,
            message: `Đã đồng bộ và xác minh phiên Shopee trên Chromium LG (Affiliate ID ${affiliateId}).`,
        };
    };

    let result = await runOnce();
    if (!result.ok && result.status === 'verification_required') {
        await ensureAffiliatePortalReady(rawPage, { forceReload: true, waitHookMs });
        result = await runOnce();
    }

    return result;
}

/**
 * Generates up to 5 official Shopee VN short links using `window.fetch` inside the real
 * `affiliate.shopee.vn` Chromium tab so Shopee's official `sz-sdk` (`window.__fu_hook`) signs
 * `/api/v3/gql?q=batchCustomLink` natively without hitting `90309999`.
 */
export async function createPortalShortLinksInPage(
    browser,
    rawPage,
    rawJob,
    { fallbackAutoUi = null, waitHookMs = 3500, strictCurrentSession = false } = {},
) {
    const job = validatePortalShortLinkJob(rawJob);

    let needsReload = false;
    try {
        const current = new URL(rawPage.url());
        if (current.origin !== PORTAL_ORIGIN || isLoginOrVerifyUrl(rawPage.url())) {
            needsReload = true;
        }
    } catch {
        needsReload = true;
    }

    let reloaded = needsReload;
    if (strictCurrentSession) {
        // A queued writer may use only the normally authenticated page already verified by its preceding read.
        // A missing/denied session must be resolved by the operator; never import cookies or navigate/reload.
        if (needsReload) {
            const issue = isLoginOrVerifyUrl(rawPage.url()) || 'operator_required';
            throw makeError(issue, 'Phiên hiện tại cần được xác minh lại.', issue);
        }
    } else {
        if (job.cookie_header && needsReload) {
            await syncPortalCookiesToBrowser(browser, rawPage, job.cookie_header);
        }

        try {
            await ensureAffiliatePortalReady(rawPage, { forceReload: needsReload, waitHookMs });
        } catch (firstReadyErr) {
            if (job.cookie_header && ['cookie_expired', 'verification_required'].includes(firstReadyErr?.status)) {
                clearCachedCsrfToken(rawPage);
                await syncPortalCookiesToBrowser(browser, rawPage, job.cookie_header);
                await ensureAffiliatePortalReady(rawPage, { forceReload: true, waitHookMs });
                reloaded = true;
            } else {
                throw firstReadyErr;
            }
        }
    }

    const attemptBatchGql = async (forceCsrfRefresh = false) => {
        const csrfToken = strictCurrentSession
            ? getCachedCsrfToken(rawPage)
            : await fetchCsrfTokenInPage(rawPage, { forceRefresh: forceCsrfRefresh });
        const advancedLinkParams = {
            subId1: job.sub_ids[0],
            subId2: job.sub_ids[1],
            subId3: job.sub_ids[2],
            subId4: job.sub_ids[3],
            subId5: job.sub_ids[4],
        };
        const linkParams = job.product_urls.map(originalLink => ({
            originalLink,
            advancedLinkParams,
        }));

        const headers = { 'Content-Type': 'application/json' };
        if (csrfToken) {
            headers['CSRF-token'] = csrfToken;
        }

        const resp = await inPageJsonFetch(rawPage, GQL_BATCH_CUSTOM_PATH, {
            method: 'POST',
            headers,
            timeoutMs: strictCurrentSession ? 8000 : undefined,
            body: JSON.stringify({
                operationName: 'batchGetCustomLink',
                query: GQL_BATCH_CUSTOM_LINK_QUERY,
                variables: {
                    linkParams,
                    sourceCaller: 'CUSTOM_LINK_CALLER',
                },
            }),
        });

        if (!strictCurrentSession && resp.csrfToken) {
            setCachedCsrfToken(rawPage, resp.csrfToken);
        }

        const err = classifyInPageError(resp, { isGraphQl: true });
        if (err) {
            if (['verification_required', 'cookie_expired'].includes(err.status) || err.error_code === 'csrf_invalid') {
                clearCachedCsrfToken(rawPage);
            }
            return { ok: false, ...err, csrf_token: resp.csrfToken || csrfToken };
        }

        const rows = resp.json?.data?.batchCustomLink;
        if (!Array.isArray(rows) || rows.length !== job.product_urls.length) {
            return {
                ok: false,
                status: 'error',
                error_code: 'invalid_gql_response',
                message: 'Phản hồi batchCustomLink từ Chromium LG không đầy đủ.',
                csrf_token: resp.csrfToken || csrfToken,
            };
        }

        const items = [];
        let allOk = true;
        for (let i = 0; i < job.product_urls.length; i++) {
            const row = rows[i] && typeof rows[i] === 'object' ? rows[i] : {};
            const failCode = Number.isFinite(Number(row.failCode)) ? Number(row.failCode) : 0;
            const shortLink = typeof row.shortLink === 'string' ? row.shortLink.trim() : '';
            const longLink = typeof row.longLink === 'string' ? row.longLink.trim() : null;
            if (failCode !== 0 || !SHORT_LINK_RE.test(shortLink)) {
                allOk = false;
                items.push({
                    originalLink: job.product_urls[i],
                    shortLink: null,
                    longLink,
                    failCode: failCode !== 0 ? failCode : 1,
                    error: failCode === 2 ? 'URL không hợp lệ trên Shopee.' : `batchCustomLink failCode=${failCode}`,
                });
                continue;
            }
            items.push({
                originalLink: job.product_urls[i],
                shortLink,
                longLink,
                failCode: 0,
                error: null,
            });
        }

        if (!allOk) {
            return {
                ok: false,
                status: 'error',
                error_code: 'batch_custom_link_failed',
                message: items.find(x => x.error)?.error || 'batchCustomLink không trả về shortLink hợp lệ.',
                items,
                csrf_token: resp.csrfToken || csrfToken,
            };
        }

        return {
            ok: true,
            status: 'ready',
            affiliate_id: job.affiliate_id,
            endpoint_used: `lg_chromium:${GQL_BATCH_CUSTOM_PATH}`,
            items,
            csrf_token: resp.csrfToken || csrfToken,
        };
    };

    const attemptInPageRestItem = async () => {
        const items = [];
        for (const productUrl of job.product_urls) {
            const match = PRODUCT_URL_RE.exec(productUrl);
            if (!match) {
                return { ok: false, status: 'invalid_input', error_code: 'invalid_product_url', message: 'Invalid product URL.' };
            }
            const resp = await inPageJsonFetch(rawPage, GEN_BY_ITEM_PATH, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    shop_id: Number(match[1]),
                    item_id: Number(match[2]),
                    link_source: 4,
                    advanced: {
                        sub_id1: job.sub_ids[0],
                        sub_id2: job.sub_ids[1],
                        sub_id3: job.sub_ids[2],
                        sub_id4: job.sub_ids[3],
                        sub_id5: job.sub_ids[4],
                    },
                }),
            });
            const err = classifyInPageError(resp);
            if (err) {
                return { ok: false, ...err };
            }
            const data = resp.json?.data && typeof resp.json.data === 'object' ? resp.json.data : {};
            const shortLink = String(data.short_link || data.link || data.shortLink || '').trim();
            const longLink = typeof (data.long_link || data.longLink) === 'string'
                ? String(data.long_link || data.longLink).trim()
                : null;
            if (!SHORT_LINK_RE.test(shortLink)) {
                return { ok: false, status: 'error', error_code: 'missing_short_link', message: 'gen_by_item không trả về short_link hợp lệ.' };
            }
            items.push({
                originalLink: productUrl,
                shortLink,
                longLink,
                failCode: 0,
                error: null,
            });
        }
        return {
            ok: true,
            status: 'ready',
            affiliate_id: job.affiliate_id,
            endpoint_used: `lg_chromium:${GEN_BY_ITEM_PATH}`,
            items,
            csrf_token: '',
        };
    };

    const attemptInPageLinkConversion = async () => {
        const csrfToken = await fetchCsrfTokenInPage(rawPage);
        const items = [];
        for (const productUrl of job.product_urls) {
            const anRedir = `https://s.shopee.vn/an_redir?origin_link=${encodeURIComponent(productUrl)}&affiliate_id=${encodeURIComponent(job.affiliate_id)}`;
            const headers = { 'Content-Type': 'application/json' };
            if (csrfToken) {
                headers['CSRF-token'] = csrfToken;
            }
            const resp = await inPageJsonFetch(rawPage, LINK_CONVERSION_PATH, {
                method: 'POST',
                headers,
                body: JSON.stringify({
                    link: anRedir,
                    sub_ids: job.sub_ids,
                    sub_client_channel: 'website',
                }),
            });
            const err = classifyInPageError(resp);
            if (err) {
                return { ok: false, ...err };
            }
            const data = resp.json?.data && typeof resp.json.data === 'object' ? resp.json.data : {};
            const shortLink = String(data.link || data.short_link || '').trim();
            const longLink = typeof data.long_link === 'string' ? data.long_link.trim() : null;
            if (!SHORT_LINK_RE.test(shortLink)) {
                return { ok: false, status: 'error', error_code: 'missing_short_link', message: 'link/conversion không trả về link hợp lệ.' };
            }
            items.push({
                originalLink: productUrl,
                shortLink,
                longLink,
                failCode: 0,
                error: null,
            });
        }
        return {
            ok: true,
            status: 'ready',
            affiliate_id: job.affiliate_id,
            endpoint_used: `lg_chromium:${LINK_CONVERSION_PATH}`,
            items,
            csrf_token: csrfToken,
        };
    };

    let result = await attemptBatchGql();

    if (strictCurrentSession) {
        // One attempt only. Do not switch routes, recover authentication, or return session material.
        if (result.ok) {
            return { ...result, csrf_token: '', cookie_header: '' };
        }
        return {
            ok: false,
            status: result.status || 'error',
            affiliate_id: job.affiliate_id,
            endpoint_used: null,
            error_code: result.error_code || 'lg_portal_failed',
            error: 'Không tạo được short link từ phiên trình duyệt hiện tại.',
            items: [],
        };
    }

    // If cookies were out of sync or sz-sdk/CSRF was stale, sync cookies + reload once and retry.
    if (!result.ok && ['verification_required', 'cookie_expired'].includes(result.status)) {
        clearCachedCsrfToken(rawPage);
        if (job.cookie_header) {
            await syncPortalCookiesToBrowser(browser, rawPage, job.cookie_header);
        }
        await ensureAffiliatePortalReady(rawPage, { forceReload: true, waitHookMs });
        reloaded = true;
        result = await attemptBatchGql(true);
    }

    if (!result.ok && !['cookie_expired', 'rate_limited'].includes(result.status)) {
        const restItem = await attemptInPageRestItem();
        if (restItem.ok) {
            result = restItem;
        }
    }

    if (!result.ok && !['cookie_expired', 'rate_limited'].includes(result.status)) {
        const restConv = await attemptInPageLinkConversion();
        if (restConv.ok) {
            result = restConv;
        }
    }

    if (!result.ok && job.product_urls.length === 1 && typeof fallbackAutoUi === 'function'
        && !['cookie_expired', 'rate_limited'].includes(result.status)) {
        try {
            const uiShort = await fallbackAutoUi({
                product_url: job.product_urls[0],
                affiliate_id: job.affiliate_id,
                sub_ids: job.sub_ids,
            });
            if (typeof uiShort === 'string' && SHORT_LINK_RE.test(uiShort)) {
                result = {
                    ok: true,
                    status: 'ready',
                    affiliate_id: job.affiliate_id,
                    endpoint_used: 'lg_chromium:custom_link_ui',
                    items: [{
                        originalLink: job.product_urls[0],
                        shortLink: uiShort,
                        longLink: null,
                        failCode: 0,
                        error: null,
                    }],
                    csrf_token: '',
                };
            }
        } catch {
            // Retain the structured API error if the DOM fallback also fails.
        }
    }

    if (result.ok) {
        // Only read back browser cookies after a reload/re-sync; skip on steady-state hot path to avoid DB/crypto write per link.
        const latestCookieHeader = reloaded ? await readShopeeCookieHeader(browser, rawPage) : '';
        return {
            ...result,
            cookie_header: latestCookieHeader,
        };
    }

    return {
        ok: false,
        status: result.status || 'error',
        affiliate_id: job.affiliate_id,
        endpoint_used: null,
        error_code: result.error_code || 'lg_portal_failed',
        error: result.message || 'Không tạo được short link từ phiên Chromium LG.',
        items: result.items || [],
    };
}
