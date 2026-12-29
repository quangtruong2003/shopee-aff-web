const ORIGIN = 'https://affiliate.shopee.vn';
export const CONVERSION_REPORT_URL = ORIGIN + '/report/conversion_report';
const REPORT_LIST_PATH = '/api/v3/report/list';
const DAY_SECONDS = 86400;
const MICRO_SCALE = 100000;
const MAX_SPAN_DAYS = 400;
const MIN_SPLIT_SECONDS = 60;
const TOLERANCE_VND = 1;
const SHOPEE_IMG_CODE_RE = /^[A-Za-z0-9._-]{8,120}$/;
const ALLOWED_IMAGE_HOST_RE = /^(?:cf\.shopee\.[a-z]{2,3}(?:\.[a-z]{2})?|(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)*susercontent\.com)$/i;
const IMAGE_CODE_EXT_RE = /\.(?:jpe?g|png|webp|gif|avif)$/i;

function makeError(code, message) {
    const err = new Error(message || code);
    err.code = code;
    return err;
}

function normalizeCursor(raw) {
    if (!raw || typeof raw !== 'object' || Array.isArray(raw)) {
        return null;
    }
    const fromTs = raw.from_ts;
    const toTs = raw.to_ts;
    if (!Number.isInteger(fromTs) || !Number.isInteger(toTs) || fromTs <= 0 || toTs < fromTs
        || (toTs - fromTs) > MAX_SPAN_DAYS * DAY_SECONDS) {
        return null;
    }
    if (!Array.isArray(raw.windows) || raw.windows.length === 0 || raw.windows.length > 500) {
        return null;
    }
    const windows = [];
    for (const win of raw.windows) {
        if (!win || typeof win !== 'object'
            || !Number.isInteger(win.start) || !Number.isInteger(win.end)
            || !Number.isInteger(win.page) || win.page < 1
            || win.start < fromTs || win.end > toTs || win.start > win.end) {
            return null;
        }
        windows.push({ start: win.start, end: win.end, page: win.page });
    }
    return { from_ts: fromTs, to_ts: toTs, windows };
}

export function validateConversionJob(job, expectedAccountId) {
    if (!job || typeof job !== 'object') {
        throw makeError('invalid_job', 'Missing conversion job payload.');
    }
    const affiliateId = typeof job.affiliate_id === 'string' ? job.affiliate_id.trim() : '';
    if (!/^[0-9]{5,20}$/.test(affiliateId) || affiliateId !== expectedAccountId) {
        throw makeError('invalid_job', 'Affiliate ID does not match active LG worker account.');
    }

    const nowSec = Math.floor(Date.now() / 1000);
    const allTime = Boolean(job.all_time);
    let cursor = null;
    let fromTs;
    let toTs;
    if (job.cursor !== undefined && job.cursor !== null) {
        cursor = normalizeCursor(job.cursor);
        if (!cursor) {
            throw makeError('invalid_job', 'Invalid conversion resume cursor.');
        }
        fromTs = cursor.from_ts;
        toTs = cursor.to_ts;
    } else {
        const defaultFrom = nowSec - (allTime ? 365 : 7) * DAY_SECONDS;
        fromTs = Number.isInteger(job.from_ts) && job.from_ts > 0 ? job.from_ts : defaultFrom;
        toTs = Number.isInteger(job.to_ts) && job.to_ts > 0 ? job.to_ts : nowSec;

        if (fromTs > toTs) {
            throw makeError('invalid_job', 'from_ts must be <= to_ts.');
        }
        if ((toTs - fromTs) > MAX_SPAN_DAYS * DAY_SECONDS) {
            throw makeError('invalid_job', 'Requested range exceeds maximum allowed history span.');
        }
    }

    const pageSize = Number.isInteger(job.page_size)
        ? Math.max(10, Math.min(100, job.page_size))
        : 50;
    const maxPages = Number.isInteger(job.max_pages)
        ? Math.max(1, Math.min(25, job.max_pages))
        : 20;
    const maxTotalPages = Number.isInteger(job.max_total_pages)
        ? Math.max(1, Math.min(1000, job.max_total_pages))
        : 200;

    return {
        affiliate_id: affiliateId,
        all_time: allTime,
        from_ts: fromTs,
        to_ts: toTs,
        page_size: pageSize,
        max_pages: maxPages,
        max_total_pages: maxTotalPages,
        cursor,
    };
}

/**
 * Splits a unix-second range into newest-first windows of at most `maxWindowDays` days.
 */
export function sliceUnixRange(fromTs, toTs, maxWindowDays = 30) {
    const span = Math.max(1, maxWindowDays) * DAY_SECONDS;
    const slices = [];
    let cursorEnd = toTs;

    while (cursorEnd >= fromTs) {
        const cursorStart = Math.max(fromTs, cursorEnd - span + 1);
        slices.push([cursorStart, cursorEnd]);
        if (cursorStart <= fromTs) {
            break;
        }
        cursorEnd = cursorStart - 1;
    }

    return slices;
}

function roundMoney(value) {
    if (value === null || value === undefined || !Number.isFinite(value)) {
        return null;
    }
    const rounded = Math.round(value * MICRO_SCALE) / MICRO_SCALE;
    return rounded === 0 ? 0 : rounded;
}

/**
 * Converts Shopee portal money values into `{ value, unit }`:
 * - In `rest_v3` (`/api/v3/report/list`), integer/digit amounts (numbers or digit strings)
 *   are stored in 10^5 micro-units (`value / 100_000 = VND`).
 * - Strings with decimal dots (e.g. `"4050.50"`) or GraphQL responses are already unscaled VND.
 * Preserves full numeric precision (does NOT prematurely floor).
 */
export function parsePortalMoneyWithUnit(raw, mode = 'rest_v3') {
    if (raw === null || raw === undefined || raw === '') {
        return null;
    }
    if (typeof raw === 'string') {
        const trimmed = raw.trim();
        if (trimmed === '' || trimmed === '-') {
            return null;
        }
        if (trimmed.includes('.')) {
            const num = Number(trimmed);
            return Number.isFinite(num) ? { value: num, unit: 'vnd' } : null;
        }
        const num = Number(trimmed);
        if (!Number.isFinite(num)) {
            return null;
        }
        return mode === 'rest_v3'
            ? { value: num / MICRO_SCALE, unit: 'micro_1e5' }
            : { value: num, unit: 'vnd' };
    }
    if (typeof raw === 'number' && Number.isFinite(raw)) {
        if (mode === 'rest_v3' && Number.isInteger(raw)) {
            return { value: raw / MICRO_SCALE, unit: 'micro_1e5' };
        }
        return { value: raw, unit: 'vnd' };
    }
    return null;
}

/**
 * Converts Shopee portal money values into VND float without flooring.
 */
export function parsePortalMoney(raw, mode = 'rest_v3') {
    return parsePortalMoneyWithUnit(raw, mode)?.value ?? null;
}

function parsePortalRateRatio(raw) {
    if (raw === null || raw === undefined || raw === '') {
        return null;
    }
    if (typeof raw === 'string' && (raw.trim() === '' || raw.trim() === '-')) {
        return null;
    }
    const num = Number(raw);
    if (!Number.isFinite(num) || num < 0) {
        return null;
    }
    if (num === 0) {
        return 0;
    }
    if (num <= 1) {
        return num;
    }
    if (num <= 100) {
        return num / 100;
    }
    return num / MICRO_SCALE;
}

/**
 * Normalizes a Shopee report product image code or HTTPS CDN URL into a validated HTTPS URL.
 * Rejects non-HTTPS schemes, credentials/ports, path traversal, and non-Shopee hosts.
 */
export function normalizeItemImageUrl(raw, { allowCode = true } = {}) {
    if (typeof raw !== 'string') {
        return null;
    }
    const trimmed = raw.trim();
    if (!trimmed || trimmed.length > 500) {
        return null;
    }
    if (!trimmed.includes('://')) {
        if (!allowCode) {
            return null;
        }
        if (SHOPEE_IMG_CODE_RE.test(trimmed)
            && !trimmed.includes('..')
            && !trimmed.startsWith('.')
            && !trimmed.endsWith('.')) {
            if (!trimmed.includes('.') || IMAGE_CODE_EXT_RE.test(trimmed) || allowCode === 'strict_code') {
                return `https://cf.shopee.vn/file/${trimmed}`;
            }
        }
        return null;
    }
    let parsed;
    try {
        parsed = new URL(trimmed);
    } catch {
        return null;
    }
    if (parsed.protocol !== 'https:' || parsed.username !== '' || parsed.password !== '' || parsed.port !== '') {
        return null;
    }
    if (!ALLOWED_IMAGE_HOST_RE.test(parsed.hostname)) {
        return null;
    }
    if (!parsed.pathname || parsed.pathname === '/') {
        return null;
    }
    const normalized = parsed.toString();
    return normalized.length <= 500 ? normalized : null;
}

function extractItemImageUrl(item) {
    if (!item || typeof item !== 'object') {
        return null;
    }
    const codeKeys = ['img_code', 'imgCode', 'image_code', 'imageCode'];
    for (const key of codeKeys) {
        const val = item[key];
        if (typeof val === 'string' && val.trim() !== '') {
            const url = normalizeItemImageUrl(val, { allowCode: 'strict_code' });
            if (url !== null) {
                return url;
            }
        }
    }
    const urlKeys = [
        'item_image_url',
        'itemImageUrl',
        'image_url',
        'imageUrl',
        'product_image',
        'productImage',
        'item_image',
        'itemImage',
        'image',
    ];
    for (const key of urlKeys) {
        const val = item[key];
        if (typeof val === 'string' && val.trim() !== '') {
            const url = normalizeItemImageUrl(val, { allowCode: true });
            if (url !== null) {
                return url;
            }
        }
    }
    return null;
}

export function normalizePortalStatus(raw, fallback = 'Pending') {
    if (raw === null || raw === undefined || raw === '') {
        return fallback;
    }
    if (typeof raw === 'number' && Number.isFinite(raw)) {
        switch (raw) {
            case 2:
                return 'Completed';
            case 3:
                return 'Cancelled';
            case 4:
                return 'Unpaid';
            case 5:
                return 'Invalid';
            case 1:
            case 0:
            default:
                return 'Pending';
        }
    }
    const str = String(raw).trim();
    if (/^\d+$/.test(str)) {
        return normalizePortalStatus(Number(str), fallback);
    }
    // Keep punctuation as clause boundaries so a negation in one clause cannot
    // swallow a terminal status keyword in a separate clause.
    const clauses = str
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .replace(/đ/g, 'd')
        .split(/[,.;:!?|/\n\r]+/)
        .map(part => part
            .replace(/[_-]+/g, ' ')
            .replace(/[^a-z0-9]+/g, ' ')
            .replace(/\s+/g, ' ')
            .trim())
        .filter(Boolean);
    const norm = clauses.join(' | ');
    const negationTokens = new Set(['khong', 'chua', 'ko', 'k', 'not', 'no', 'non']);
    const negationWindow = 4;

    const matchesKeyword = (keyword) => {
        let index = norm.indexOf(keyword);
        while (index !== -1) {
            const clauseStart = norm.lastIndexOf('|', index) + 1;
            const prefix = norm.slice(clauseStart, index).trim();
            const tokens = prefix === '' ? [] : prefix.split(/\s+/);
            const negated = tokens.slice(-negationWindow).some(token => negationTokens.has(token));
            if (!negated) {
                return true;
            }
            index = norm.indexOf(keyword, index + 1);
        }
        return false;
    };

    if (['invalid', 'khong hop le', 'fraud', 'gian lan'].some(matchesKeyword)) {
        return 'Invalid';
    }
    if (['cancel', 'da huy', 'huy', 'reject', 'tu choi', 'return', 'tra hang', 'refund', 'hoan tien', 'void'].some(matchesKeyword)) {
        return 'Cancelled';
    }
    if (['unpaid', 'chua thanh toan', 'waiting for payment', 'awaiting payment'].some(matchesKeyword)) {
        return 'Unpaid';
    }
    if (['paid', 'da thanh toan'].some(matchesKeyword)) {
        return 'Paid';
    }
    if (['pending', 'processing', 'dang xu ly', 'cho xac nhan', 'chua hoan thanh', 'khong hoan thanh', 'incomplete', 'unverified'].some(matchesKeyword)) {
        return 'Pending';
    }
    if (['complet', 'hoan thanh', 'da hoan thanh', 'validat', 'verif', 'approved'].some(matchesKeyword)) {
        return 'Completed';
    }
    return str || fallback;
}

function firstDefined(obj, keys) {
    if (!obj || typeof obj !== 'object') {
        return undefined;
    }
    for (const key of keys) {
        if (obj[key] !== undefined && obj[key] !== null && obj[key] !== '') {
            return obj[key];
        }
    }
    return undefined;
}

function firstDefinedAcross(objs, keys) {
    for (const obj of objs) {
        const val = firstDefined(obj, keys);
        if (val !== undefined) {
            return val;
        }
    }
    return undefined;
}

function parseFirstMoney(objs, keys, mode) {
    for (const obj of objs) {
        if (!obj || typeof obj !== 'object') {
            continue;
        }
        for (const key of keys) {
            if (obj[key] === undefined || obj[key] === null || obj[key] === '') {
                continue;
            }
            const parsed = parsePortalMoneyWithUnit(obj[key], mode);
            if (parsed !== null) {
                return { key, value: parsed.value, unit: parsed.unit };
            }
        }
    }
    return null;
}

function normalizeAsciiPhrase(raw) {
    return String(raw)
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .replace(/đ/g, 'd')
        .replace(/[_-]+/g, ' ')
        .replace(/[^a-z0-9]+/g, ' ')
        .replace(/\s+/g, ' ')
        .trim();
}

function parseBooleanFlag(raw) {
    if (raw === true || raw === 1) {
        return true;
    }
    if (raw === false || raw === 0) {
        return false;
    }
    if (typeof raw === 'string') {
        const norm = raw.trim().toLowerCase();
        if (norm === '1' || norm === 'true' || norm === 'yes') {
            return true;
        }
        if (norm === '0' || norm === 'false' || norm === 'no') {
            return false;
        }
    }
    return null;
}

function classifyFraud(rawFraudStatus, rawIsFraud) {
    const isFraudFlag = parseBooleanFlag(rawIsFraud);
    if (isFraudFlag === true) {
        return { state: 'rejected', label: 'fraud', isFraud: true };
    }

    if (rawFraudStatus === null || rawFraudStatus === undefined || rawFraudStatus === '') {
        return { state: 'unknown', label: null, isFraud: false };
    }

    const str = String(rawFraudStatus).trim();
    if (str === '') {
        return { state: 'unknown', label: null, isFraud: false };
    }

    if ((typeof rawFraudStatus === 'number' && Number.isFinite(rawFraudStatus)) || /^\d+$/.test(str)) {
        const num = Number(str);
        if (num === 2) {
            return { state: 'verified_clean', label: 'verified', isFraud: false };
        }
        if (num === 3 || num === 5) {
            return { state: 'rejected', label: 'fraud', isFraud: true };
        }
        if (num === 0 || num === 1) {
            return { state: 'pending', label: 'unverified', isFraud: false };
        }
        return { state: 'unknown', label: str, isFraud: false };
    }

    const normPhrase = normalizeAsciiPhrase(str);
    const normStatus = normalizePortalStatus(str, '');
    if (normStatus === 'Invalid' || normStatus === 'Cancelled') {
        return { state: 'rejected', label: str, isFraud: true };
    }
    if (['unverified', 'pending', 'checking', 'in review', 'chua xac minh', 'dang kiem tra'].includes(normPhrase)
        || normStatus === 'Pending') {
        return { state: 'pending', label: str, isFraud: false };
    }
    if (['verified', 'valid', 'clean', 'passed', 'approved', 'normal', 'clear'].includes(normPhrase)
        || normStatus === 'Completed') {
        return { state: 'verified_clean', label: str, isFraud: false };
    }
    if (['none', 'no', 'non fraud', 'not fraud', 'no fraud', 'khong gian lan', 'khong co dau hieu gian lan', 'khong phai gian lan'].includes(normPhrase)) {
        return { state: 'not_fraud', label: str, isFraud: false };
    }

    return { state: 'unknown', label: str, isFraud: false };
}

function resolveSettlementHint(conv, order, item) {
    const isEstimatedFlag = parseBooleanFlag(
        firstDefinedAcross([item, order, conv], ['is_estimated', 'isEstimated', 'estimated', 'is_provisional', 'isProvisional'])
    );
    const rawHint = firstDefinedAcross(
        [item, order, conv],
        ['commission_status', 'commissionStatus', 'settlement_status', 'settlementStatus', 'validation_status', 'validationStatus'],
    );
    const hintPhrase = rawHint !== undefined ? normalizeAsciiPhrase(rawHint) : '';
    const hintEstimated = isEstimatedFlag === true
        || ['estimated', 'provisional', 'pending', 'unconfirmed', 'unverified', 'processing'].includes(hintPhrase);
    const hintConfirmed = isEstimatedFlag !== true
        && ['confirmed', 'settled', 'validated', 'verified', 'approved', 'final', 'finalized'].includes(hintPhrase);
    return { hintEstimated, hintConfirmed };
}

function resolveMcnFromObjects(objs, mode, units, includeGenericKeys) {
    const splitShopee = parseFirstMoney(
        objs,
        includeGenericKeys
            ? ['item_mcn_management_fee_commission', 'mcn_management_fee_commission', 'mcnManagementFeeCommission']
            : ['item_mcn_management_fee_commission', 'itemMcnManagementFeeCommission'],
        mode,
    );
    const splitSeller = parseFirstMoney(
        objs,
        includeGenericKeys
            ? ['item_mcn_management_fee_seller_commission', 'mcn_management_fee_seller_commission', 'mcnManagementFeeSellerCommission']
            : ['item_mcn_management_fee_seller_commission', 'itemMcnManagementFeeSellerCommission'],
        mode,
    );
    const single = parseFirstMoney(
        objs,
        includeGenericKeys
            ? ['item_mcn_fee', 'itemMcnFee', 'mcn_management_fee', 'mcnManagementFee', 'mcn_fee', 'mcnFee']
            : ['item_mcn_fee', 'itemMcnFee'],
        mode,
    );

    if (splitShopee) {
        units.add(splitShopee.unit);
    }
    if (splitSeller) {
        units.add(splitSeller.unit);
    }
    if (single) {
        units.add(single.unit);
    }

    if ((splitShopee && splitShopee.value < 0) || (splitSeller && splitSeller.value < 0) || (single && single.value < 0)) {
        return { total: null, shopeeFee: null, sellerFee: null, conflict: true, hasSplit: false };
    }

    const hasSplit = splitShopee !== null || splitSeller !== null;
    const splitSum = hasSplit ? (splitShopee?.value ?? 0) + (splitSeller?.value ?? 0) : null;
    const singleVal = single !== null ? single.value : null;

    if (splitSum !== null && singleVal !== null) {
        if (Math.abs(splitSum - singleVal) <= TOLERANCE_VND) {
            return {
                total: splitSum,
                shopeeFee: splitShopee?.value ?? 0,
                sellerFee: splitSeller?.value ?? 0,
                conflict: false,
                hasSplit: true,
            };
        }
        if (splitSum === 0 && singleVal > 0) {
            return { total: singleVal, shopeeFee: null, sellerFee: null, conflict: false, hasSplit: false };
        }
        if (singleVal === 0 && splitSum > 0) {
            return {
                total: splitSum,
                shopeeFee: splitShopee?.value ?? 0,
                sellerFee: splitSeller?.value ?? 0,
                conflict: false,
                hasSplit: true,
            };
        }
        return { total: null, shopeeFee: null, sellerFee: null, conflict: true, hasSplit: false };
    }

    if (splitSum !== null) {
        return {
            total: splitSum,
            shopeeFee: splitShopee?.value ?? 0,
            sellerFee: splitSeller?.value ?? 0,
            conflict: false,
            hasSplit: true,
        };
    }

    if (singleVal !== null) {
        return { total: singleVal, shopeeFee: null, sellerFee: null, conflict: false, hasSplit: false };
    }

    return { total: null, shopeeFee: null, sellerFee: null, conflict: false, hasSplit: false };
}

function resolveItemCommissionComponents(item, mode, isFlatConvNode) {
    const units = new Set();
    const explicitTotal = parseFirstMoney([item], ['item_total_commission', 'itemTotalCommission'], mode);
    const genericKeys = isFlatConvNode
        ? ['item_commission', 'itemCommission', 'commission']
        : ['item_commission', 'itemCommission', 'gross_commission', 'commission'];
    const genericComm = parseFirstMoney([item], genericKeys, mode);
    const explicitShopee = parseFirstMoney(
        [item],
        [
            'item_shopee_commission_capped',
            'itemShopeeCommissionCapped',
            'item_shopee_commission',
            'itemShopeeCommission',
            'shopee_commission',
            'shopeeCommission',
        ],
        mode,
    );
    const xtra = parseFirstMoney(
        [item],
        [
            'capped_brand_commission',
            'cappedBrandCommission',
            'item_seller_commission',
            'itemSellerCommission',
            'seller_commission',
            'sellerCommission',
            'brand_commission',
            'brandCommission',
        ],
        mode,
    );

    for (const entry of [explicitTotal, genericComm, explicitShopee, xtra]) {
        if (entry !== null) {
            units.add(entry.unit);
        }
    }

    const hasAny = explicitTotal !== null || genericComm !== null || explicitShopee !== null || xtra !== null;
    if (!hasAny) {
        return {
            hasItemComm: false,
            shopee: null,
            shopeeIsCapped: false,
            xtra: null,
            gross: null,
            grossFromExplicitTotal: false,
            conflict: false,
            units,
        };
    }

    if ((explicitTotal && explicitTotal.value < 0)
        || (genericComm && genericComm.value < 0)
        || (explicitShopee && explicitShopee.value < 0)
        || (xtra && xtra.value < 0)) {
        return {
            hasItemComm: true,
            shopee: explicitShopee && explicitShopee.value >= 0 ? explicitShopee.value : null,
            shopeeIsCapped: Boolean(explicitShopee && /capped/i.test(explicitShopee.key)),
            xtra: xtra && xtra.value >= 0 ? xtra.value : null,
            gross: null,
            grossFromExplicitTotal: false,
            conflict: true,
            units,
        };
    }

    const shopeeIsCapped = Boolean(explicitShopee && /capped/i.test(explicitShopee.key));
    const genericIsItemCommission = Boolean(genericComm && /^item_?commission$/i.test(genericComm.key));

    // Case 1: Both explicit Shopee component and Xtra component exist.
    if (explicitShopee !== null && xtra !== null) {
        const shopeeVal = explicitShopee.value;
        const xtraVal = xtra.value;
        const componentSum = shopeeVal + xtraVal;
        let conflict = false;
        let gross = componentSum;
        let grossFromExplicitTotal = false;

        if (explicitTotal !== null) {
            if (Math.abs(explicitTotal.value - componentSum) <= TOLERANCE_VND) {
                gross = explicitTotal.value;
                grossFromExplicitTotal = true;
            } else {
                conflict = true;
            }
        }

        if (!conflict && genericComm !== null) {
            if (Math.abs(genericComm.value - componentSum) <= TOLERANCE_VND) {
                if (!grossFromExplicitTotal) {
                    gross = genericComm.value;
                }
            } else if (Math.abs(genericComm.value - shopeeVal) <= TOLERANCE_VND) {
                // Generic field holds only the Shopee portion; use componentSum (or reconciled explicitTotal).
                if (!grossFromExplicitTotal) {
                    gross = componentSum;
                }
            } else {
                conflict = true;
            }
        }

        return {
            hasItemComm: true,
            shopee: shopeeVal,
            shopeeIsCapped,
            xtra: xtraVal,
            gross: conflict ? null : gross,
            grossFromExplicitTotal,
            conflict,
            units,
        };
    }

    // Case 2: Xtra component exists, explicit Shopee-named field is absent.
    if (explicitShopee === null && xtra !== null) {
        const xtraVal = xtra.value;

        // 2a: Explicit inclusive total + Xtra (no generic field).
        if (explicitTotal !== null && genericComm === null) {
            if (explicitTotal.value + TOLERANCE_VND < xtraVal) {
                return {
                    hasItemComm: true,
                    shopee: null,
                    shopeeIsCapped: false,
                    xtra: xtraVal,
                    gross: null,
                    grossFromExplicitTotal: false,
                    conflict: true,
                    units,
                };
            }
            return {
                hasItemComm: true,
                shopee: null,
                shopeeIsCapped: false,
                xtra: xtraVal,
                gross: explicitTotal.value,
                grossFromExplicitTotal: true,
                conflict: false,
                units,
            };
        }

        // 2b: Generic commission (e.g. REST v3 `item.item_commission` = Shopee platform pre-cap ONLY) + Xtra.
        if (genericComm !== null && explicitTotal === null) {
            if (genericIsItemCommission || mode === 'rest_v3' || genericComm.value + TOLERANCE_VND < xtraVal) {
                const shopeeVal = genericComm.value;
                return {
                    hasItemComm: true,
                    shopee: shopeeVal,
                    shopeeIsCapped: false,
                    xtra: xtraVal,
                    gross: shopeeVal + xtraVal,
                    grossFromExplicitTotal: false,
                    conflict: false,
                    units,
                };
            }
            // Non-REST generic `commission`/`gross_commission` >= xtra without explicit Shopee field.
            return {
                hasItemComm: true,
                shopee: null,
                shopeeIsCapped: false,
                xtra: xtraVal,
                gross: genericComm.value,
                grossFromExplicitTotal: false,
                conflict: false,
                units,
            };
        }

        // 2c: Both explicitTotal and genericComm exist alongside Xtra.
        if (explicitTotal !== null && genericComm !== null) {
            const shopeeVal = genericComm.value;
            const componentSum = shopeeVal + xtraVal;
            if (Math.abs(explicitTotal.value - componentSum) <= TOLERANCE_VND) {
                return {
                    hasItemComm: true,
                    shopee: shopeeVal,
                    shopeeIsCapped: false,
                    xtra: xtraVal,
                    gross: explicitTotal.value,
                    grossFromExplicitTotal: true,
                    conflict: false,
                    units,
                };
            }
            if (!genericIsItemCommission && mode !== 'rest_v3'
                && Math.abs(explicitTotal.value - genericComm.value) <= TOLERANCE_VND
                && explicitTotal.value + TOLERANCE_VND >= xtraVal) {
                return {
                    hasItemComm: true,
                    shopee: null,
                    shopeeIsCapped: false,
                    xtra: xtraVal,
                    gross: explicitTotal.value,
                    grossFromExplicitTotal: true,
                    conflict: false,
                    units,
                };
            }
            return {
                hasItemComm: true,
                shopee: genericIsItemCommission || mode === 'rest_v3' ? shopeeVal : null,
                shopeeIsCapped: false,
                xtra: xtraVal,
                gross: null,
                grossFromExplicitTotal: false,
                conflict: true,
                units,
            };
        }

        // 2d: Only Xtra component exists on item.
        return {
            hasItemComm: true,
            shopee: null,
            shopeeIsCapped: false,
            xtra: xtraVal,
            gross: xtraVal,
            grossFromExplicitTotal: false,
            conflict: false,
            units,
        };
    }

    // Case 3: Explicit Shopee component exists, no item-level Xtra.
    if (explicitShopee !== null && xtra === null) {
        const shopeeVal = explicitShopee.value;
        if (explicitTotal !== null) {
            if (explicitTotal.value + TOLERANCE_VND < shopeeVal) {
                return {
                    hasItemComm: true,
                    shopee: shopeeVal,
                    shopeeIsCapped,
                    xtra: null,
                    gross: null,
                    grossFromExplicitTotal: false,
                    conflict: true,
                    units,
                };
            }
            let conflict = false;
            if (genericComm !== null
                && Math.abs(genericComm.value - explicitTotal.value) > TOLERANCE_VND
                && Math.abs(genericComm.value - shopeeVal) > TOLERANCE_VND) {
                conflict = true;
            }
            return {
                hasItemComm: true,
                shopee: shopeeVal,
                shopeeIsCapped,
                xtra: null,
                gross: conflict ? null : explicitTotal.value,
                grossFromExplicitTotal: true,
                conflict,
                units,
            };
        }
        if (genericComm !== null) {
            const conflict = Math.abs(genericComm.value - shopeeVal) > TOLERANCE_VND;
            return {
                hasItemComm: true,
                shopee: shopeeVal,
                shopeeIsCapped,
                xtra: null,
                gross: conflict ? null : shopeeVal,
                grossFromExplicitTotal: false,
                conflict,
                units,
            };
        }
        return {
            hasItemComm: true,
            shopee: shopeeVal,
            shopeeIsCapped,
            xtra: null,
            gross: shopeeVal,
            grossFromExplicitTotal: false,
            conflict: false,
            units,
        };
    }

    // Case 4: No explicit Shopee or Xtra component fields on item.
    if (explicitTotal !== null && genericComm !== null) {
        if (Math.abs(explicitTotal.value - genericComm.value) <= TOLERANCE_VND) {
            return {
                hasItemComm: true,
                shopee: genericIsItemCommission || mode === 'rest_v3' ? genericComm.value : null,
                shopeeIsCapped: false,
                xtra: null,
                gross: explicitTotal.value,
                grossFromExplicitTotal: true,
                conflict: false,
                units,
            };
        }
        return {
            hasItemComm: true,
            shopee: genericIsItemCommission || mode === 'rest_v3' ? genericComm.value : null,
            shopeeIsCapped: false,
            xtra: null,
            gross: null,
            grossFromExplicitTotal: false,
            conflict: true,
            units,
        };
    }

    if (explicitTotal !== null) {
        return {
            hasItemComm: true,
            shopee: null,
            shopeeIsCapped: false,
            xtra: null,
            gross: explicitTotal.value,
            grossFromExplicitTotal: true,
            conflict: false,
            units,
        };
    }

    return {
        hasItemComm: true,
        shopee: genericIsItemCommission || mode === 'rest_v3' ? genericComm.value : null,
        shopeeIsCapped: false,
        xtra: null,
        gross: genericComm.value,
        grossFromExplicitTotal: false,
        conflict: false,
        units,
    };
}

function toTimestampSeconds(raw) {
    const num = Number(raw);
    if (!Number.isFinite(num) || num <= 0) {
        return null;
    }
    return num > 10_000_000_000 ? Math.floor(num / 1000) : Math.floor(num);
}

function extractSubs(conv, order, item) {
    const utm = String(
        firstDefined(conv, ['utm_content', 'utmContent', 'utm'])
        ?? firstDefined(order, ['utm_content', 'utmContent', 'utm'])
        ?? firstDefined(item, ['utm_content', 'utmContent', 'utm'])
        ?? ''
    ).trim();

    const subArray = Array.isArray(conv?.sub_ids)
        ? conv.sub_ids
        : (Array.isArray(conv?.subIds) ? conv.subIds : []);

    const out = { utm };
    for (let i = 1; i <= 5; i++) {
        const val = firstDefined(conv, [`sub_id${i}`, `subId${i}`, `sub${i}`])
            ?? firstDefined(order, [`sub_id${i}`, `subId${i}`, `sub${i}`])
            ?? firstDefined(item, [`sub_id${i}`, `subId${i}`, `sub${i}`])
            ?? subArray[i - 1];
        if (val !== undefined && val !== null && String(val).trim() !== '') {
            out[`sub_id${i}`] = String(val).trim();
        }
    }

    return out;
}

/**
 * Extracts raw conversion nodes and pagination metadata from either REST v3 or GraphQL portal JSON.
 */
export function extractConversionPayload(json) {
    if (!json || typeof json !== 'object') {
        return null;
    }

    const gqlReport = json?.data?.conversionReport || json?.data?.conversionReportV2;
    if (gqlReport && Array.isArray(gqlReport.nodes)) {
        return {
            mode: 'graphql',
            nodes: gqlReport.nodes,
            total: typeof gqlReport.pageInfo?.total === 'number'
                ? gqlReport.pageInfo.total
                : (typeof gqlReport.pageInfo?.totalCount === 'number' ? gqlReport.pageInfo.totalCount : null),
            hasNextPage: Boolean(gqlReport.pageInfo?.hasNextPage),
            scrollId: typeof gqlReport.pageInfo?.scrollId === 'string' ? gqlReport.pageInfo.scrollId : '',
        };
    }

    const code = json.code ?? json.error;
    if (code !== undefined && code !== 0 && code !== '0' && code !== null) {
        return null;
    }

    const container = json.data && typeof json.data === 'object' ? json.data : json;
    const list = Array.isArray(container.list)
        ? container.list
        : (Array.isArray(container.orders)
            ? container.orders
            : (Array.isArray(container.items) ? container.items : null));

    if (!Array.isArray(list)) {
        return null;
    }

    const totalRaw = container.total_count ?? container.total ?? container.totalCount ?? container.page_info?.total;
    const total = Number.isFinite(Number(totalRaw)) && totalRaw !== null && totalRaw !== ''
        ? Number(totalRaw)
        : null;

    return {
        mode: 'rest_v3',
        nodes: list,
        total,
        hasNextPage: Boolean(container.has_more ?? container.hasNextPage ?? false),
        scrollId: typeof container.scroll_id === 'string' ? container.scroll_id : '',
    };
}

/**
 * Flattens portal conversion records (`nodes -> orders -> items`, or flat items) into canonical
 * VND-denominated item records ready for Laravel's `ShopeeBrowserConversionClient`.
 */
export function flattenConversionNodes(nodes, mode = 'rest_v3') {
    const out = [];
    const commissionSource = mode === 'graphql' ? 'lg_worker_graphql' : 'lg_worker_rest_v3';

    for (const conv of Array.isArray(nodes) ? nodes : []) {
        if (!conv || typeof conv !== 'object') {
            continue;
        }

        const convId = String(firstDefined(conv, ['conversion_id', 'conversionId']) ?? '').trim();
        const checkoutId = String(firstDefined(conv, ['checkout_id', 'checkoutId']) ?? '').trim();

        // Read true affiliate conversion status; NEVER read `checkout_status` ("Waiting for payment"
        // is Shopee's affiliate invoice payout state, not buyer unpaid status).
        const convAffiliateStatusRaw = firstDefined(conv, ['conversion_status', 'conversionStatus']);
        const convStatusRaw = convAffiliateStatusRaw
            ?? firstDefined(conv, ['display_order_status', 'displayOrderStatus', 'order_status', 'orderStatus', 'status_code', 'status']);
        const convStatus = normalizePortalStatus(convStatusRaw, 'Pending');
        const convAffiliateStatus = convAffiliateStatusRaw !== undefined
            ? normalizePortalStatus(convAffiliateStatusRaw, '')
            : null;

        const buyerType = firstDefined(conv, ['buyer_type', 'buyerType']);
        const clickTime = toTimestampSeconds(firstDefined(conv, ['click_time', 'clickTime']));
        const purchaseTime = toTimestampSeconds(firstDefined(conv, ['purchase_time', 'purchaseTime', 'order_time']));
        const convCompleteTime = toTimestampSeconds(firstDefined(conv, ['complete_time', 'completeTime', 'checkout_complete_time']));

        const summaryObjs = conv.summary && typeof conv.summary === 'object' ? [conv.summary, conv] : [conv];
        const convUnits = new Set();

        const convShopeeGrossEntry = parseFirstMoney(
            summaryObjs,
            ['gross_commission', 'shopee_commission', 'shopeeCommission', 'total_shopee_commission', 'totalShopeeCommission'],
            mode,
        );
        const convShopeeCapEntry = parseFirstMoney(
            summaryObjs,
            ['capped_commission', 'cappedCommission', 'shopee_commission_capped', 'shopeeCommissionCapped', 'total_shopee_commission_capped'],
            mode,
        );
        const convBrandEntry = parseFirstMoney(
            summaryObjs,
            ['total_brand_commission', 'totalBrandCommission', 'brand_commission', 'brandCommission'],
            mode,
        );
        const convSellerEntry = parseFirstMoney(
            summaryObjs,
            ['eligible_seller_commission', 'eligibleSellerCommission', 'total_seller_commission', 'totalSellerCommission', 'seller_commission', 'sellerCommission'],
            mode,
        );
        const convEstimatedTotalEntry = parseFirstMoney(
            summaryObjs,
            [
                'estimated_total_commission',
                'estimatedTotalCommission',
                'estimated_total_commission_with_mcn',
                'estimatedTotalCommissionWithMcn',
                'total_commission',
                'totalCommission',
            ],
            mode,
        );
        const convExplicitNetEntry = parseFirstMoney(
            summaryObjs,
            ['affiliate_net_commission', 'affiliateNetCommission', 'net_commission', 'netCommission'],
            mode,
        );

        for (const entry of [
            convShopeeGrossEntry,
            convShopeeCapEntry,
            convBrandEntry,
            convSellerEntry,
            convEstimatedTotalEntry,
            convExplicitNetEntry,
        ]) {
            if (entry !== null) {
                convUnits.add(entry.unit);
            }
        }

        const convMcn = resolveMcnFromObjects(summaryObjs, mode, convUnits, true);
        const convMcnRateRaw = firstDefinedAcross(
            summaryObjs,
            ['mcn_management_fee_rate', 'mcnManagementFeeRate', 'mcn_fee_rate', 'linked_mcn_commission_rate', 'linkedMcnCommissionRate'],
        );
        const convMcnRate = parsePortalRateRatio(convMcnRateRaw);

        const convNegativeError = [
            convShopeeGrossEntry,
            convShopeeCapEntry,
            convBrandEntry,
            convSellerEntry,
            convEstimatedTotalEntry,
            convExplicitNetEntry,
        ].some(entry => entry !== null && entry.value < 0);

        const convShopeePostCap = convShopeeCapEntry !== null && convShopeeCapEntry.value >= 0
            ? convShopeeCapEntry.value
            : null;
        const convShopeePreCap = convShopeeGrossEntry !== null && convShopeeGrossEntry.value >= 0
            ? convShopeeGrossEntry.value
            : null;
        const convEffectiveShopee = convShopeePostCap ?? convShopeePreCap;

        let convXtra = null;
        let convXtraConflict = false;
        if (convBrandEntry !== null && convSellerEntry !== null) {
            const b = Math.max(0, convBrandEntry.value);
            const s = Math.max(0, convSellerEntry.value);
            if (Math.abs(b - s) <= TOLERANCE_VND) {
                convXtra = b;
            } else if (convEstimatedTotalEntry !== null && convEffectiveShopee !== null) {
                if (Math.abs(convEstimatedTotalEntry.value - (convEffectiveShopee + s)) <= TOLERANCE_VND) {
                    convXtra = s;
                } else if (Math.abs(convEstimatedTotalEntry.value - (convEffectiveShopee + b)) <= TOLERANCE_VND) {
                    convXtra = b;
                } else {
                    convXtraConflict = true;
                }
            } else {
                convXtraConflict = true;
            }
        } else if (convBrandEntry !== null && convBrandEntry.value >= 0) {
            convXtra = convBrandEntry.value;
        } else if (convSellerEntry !== null && convSellerEntry.value >= 0) {
            convXtra = convSellerEntry.value;
        }

        const convComponentSum = (convEffectiveShopee !== null && convXtra !== null)
            ? convEffectiveShopee + convXtra
            : null;

        let convInclusiveGross = null;
        let convFallbackGross = null;
        let convTotalConflict = convNegativeError || convXtraConflict || convMcn.conflict;
        if (!convTotalConflict) {
            if (convEstimatedTotalEntry !== null && convComponentSum !== null) {
                if (Math.abs(convEstimatedTotalEntry.value - convComponentSum) <= TOLERANCE_VND) {
                    convInclusiveGross = convEstimatedTotalEntry.value;
                } else if (/with_?mcn/i.test(convEstimatedTotalEntry.key)
                    && convMcn.total !== null
                    && convMcn.total > 0
                    && Math.abs(convEstimatedTotalEntry.value - Math.max(0, convComponentSum - convMcn.total)) <= TOLERANCE_VND) {
                    convInclusiveGross = convComponentSum;
                } else {
                    convTotalConflict = true;
                }
            } else if (convEstimatedTotalEntry !== null) {
                if (convXtra !== null && convEstimatedTotalEntry.value + TOLERANCE_VND < convXtra) {
                    convTotalConflict = true;
                } else {
                    convInclusiveGross = convEstimatedTotalEntry.value;
                }
            } else if (convComponentSum !== null) {
                convInclusiveGross = convComponentSum;
            } else if (convExplicitNetEntry !== null) {
                convInclusiveGross = convExplicitNetEntry.value + Math.max(0, convMcn.total ?? 0);
            }

            convFallbackGross = convInclusiveGross ?? convEffectiveShopee ?? convXtra;
        }

        const convExplicitNet = convExplicitNetEntry !== null && convExplicitNetEntry.value >= 0
            ? convExplicitNetEntry.value
            : null;

        const orders = Array.isArray(conv.orders) && conv.orders.length > 0
            ? conv.orders
            : [conv];

        const flattenedForConv = [];
        for (const order of orders) {
            if (!order || typeof order !== 'object') {
                continue;
            }
            const orderSn = String(
                firstDefined(order, ['order_sn', 'orderSn', 'order_id', 'orderId'])
                ?? firstDefined(conv, ['order_sn', 'orderSn', 'order_id', 'orderId'])
                ?? checkoutId
                ?? convId
                ?? ''
            ).trim();

            const orderAffiliateStatusRaw = firstDefined(order, ['display_order_status', 'displayOrderStatus', 'affiliate_order_status', 'affiliateOrderStatus']);
            const orderMarketplaceStatusRaw = firstDefined(order, ['order_status', 'orderStatus', 'status_code', 'status']);
            const orderAffiliateStatus = orderAffiliateStatusRaw !== undefined
                ? normalizePortalStatus(orderAffiliateStatusRaw, convStatus)
                : null;

            let orderStatus;
            if (orderAffiliateStatus !== null) {
                orderStatus = orderAffiliateStatus;
            } else if (convAffiliateStatus !== null) {
                orderStatus = convAffiliateStatus;
            } else if (orderMarketplaceStatusRaw !== undefined) {
                orderStatus = normalizePortalStatus(orderMarketplaceStatusRaw, convStatus);
            } else {
                orderStatus = convStatus;
            }

            const orderCompleteTime = toTimestampSeconds(
                firstDefined(order, ['complete_time', 'completeTime', 'checkout_complete_time'])
            ) ?? convCompleteTime;

            const orderAmount = parsePortalMoney(
                firstDefined(order, ['actual_amount', 'actualAmount', 'order_value', 'orderValue', 'purchase_value']),
                mode,
            );

            const items = Array.isArray(order.items) && order.items.length > 0
                ? order.items
                : [order];

            for (const item of items) {
                if (!item || typeof item !== 'object') {
                    continue;
                }
                const isFlatConvNode = item === conv;
                const itemId = String(firstDefined(item, ['item_id', 'itemId', 'product_id']) ?? '').trim();
                const modelId = String(firstDefined(item, ['model_id', 'modelId', 'variation_id']) ?? '').trim();
                const itemName = String(firstDefined(item, ['item_name', 'itemName', 'product_name', 'productName']) ?? '').trim();
                const shopId = String(firstDefined(item, ['shop_id', 'shopId']) ?? '').trim();
                const shopName = String(firstDefined(item, ['shop_name', 'shopName']) ?? '').trim();
                const qtyRaw = Number(firstDefined(item, ['qty', 'quantity']) ?? 1);
                const qty = Number.isFinite(qtyRaw) && qtyRaw > 0 ? Math.floor(qtyRaw) : 1;

                // Prioritize true affiliate item status (`affiliate_item_status`) over marketplace delivery status.
                const affiliateItemStatusRaw = firstDefined(item, ['affiliate_item_status', 'affiliateItemStatus']);
                const displayItemStatusRaw = firstDefined(item, ['display_item_status', 'displayItemStatus']);
                const marketplaceItemStatusRaw = firstDefined(item, ['item_status', 'itemStatus']);

                const itemAffiliateStatus = affiliateItemStatusRaw !== undefined
                    ? normalizePortalStatus(affiliateItemStatusRaw, '')
                    : null;
                let itemStatus = itemAffiliateStatus;
                if (itemStatus === null && displayItemStatusRaw !== undefined) {
                    itemStatus = normalizePortalStatus(displayItemStatusRaw, '');
                } else if (itemStatus === null && marketplaceItemStatusRaw !== undefined) {
                    itemStatus = normalizePortalStatus(marketplaceItemStatusRaw, '');
                }

                const rawIsFraud = firstDefined(item, ['is_fraud', 'isFraud'])
                    ?? firstDefined(order, ['is_fraud', 'isFraud'])
                    ?? firstDefined(conv, ['is_fraud', 'isFraud']);
                const rawFraudStatus = firstDefined(item, ['fraud_status', 'fraudStatus'])
                    ?? firstDefined(order, ['fraud_status', 'fraudStatus'])
                    ?? firstDefined(conv, ['fraud_status', 'fraudStatus'])
                    ?? null;
                const fraud = classifyFraud(rawFraudStatus, rawIsFraud);

                const fraudCompleteTime = toTimestampSeconds(
                    firstDefined(item, ['fraud_complete_time', 'fraudCompleteTime'])
                    ?? firstDefined(order, ['fraud_complete_time', 'fraudCompleteTime'])
                    ?? firstDefined(conv, ['fraud_complete_time', 'fraudCompleteTime'])
                );

                const invalidReason = firstDefined(item, ['fraud_reason', 'fraudReason', 'item_notes', 'itemNotes', 'invalid_reason', 'invalidReason', 'reject_reason', 'rejectReason'])
                    ?? firstDefined(order, ['fraud_reason', 'fraudReason', 'invalid_reason', 'invalidReason', 'reject_reason', 'rejectReason'])
                    ?? firstDefined(conv, ['fraud_reason', 'fraudReason', 'invalid_reason', 'invalidReason', 'reject_reason', 'rejectReason'])
                    ?? null;

                // Never let marketplace `"Completed"` mask a fraud-rejected row when affiliate status is absent.
                let effectiveOrderStatus = orderStatus;
                let effectiveItemStatus = itemStatus;
                if (fraud.isFraud) {
                    if (!['Cancelled', 'Invalid'].includes(effectiveOrderStatus)) {
                        effectiveOrderStatus = 'Invalid';
                    }
                    if (effectiveItemStatus !== null && !['Cancelled', 'Invalid'].includes(effectiveItemStatus)) {
                        effectiveItemStatus = 'Invalid';
                    }
                }

                const settlementHint = resolveSettlementHint(conv, order, item);

                const itemActualAmount = parsePortalMoney(
                    firstDefined(item, ['actual_amount', 'actualAmount', 'order_value', 'orderValue', 'purchase_value']),
                    mode,
                );
                const itemPrice = parsePortalMoney(
                    firstDefined(item, ['item_price', 'itemPrice', 'price']),
                    mode,
                );
                const resolvedOrderValue = itemActualAmount !== null
                    ? itemActualAmount
                    : (itemPrice !== null ? itemPrice * qty : (items.length === 1 && orderAmount !== null ? orderAmount : 0));

                const itemImageUrl = extractItemImageUrl(item);

                const comp = resolveItemCommissionComponents(item, mode, isFlatConvNode);
                const itemUnits = new Set(comp.units);
                const itemMcn = resolveMcnFromObjects([item], mode, itemUnits, !isFlatConvNode);
                const itemExplicitNetEntry = parseFirstMoney(
                    [item],
                    isFlatConvNode
                        ? ['item_net_commission', 'itemNetCommission']
                        : ['item_net_commission', 'itemNetCommission', 'affiliate_net_commission', 'affiliateNetCommission', 'net_commission', 'netCommission'],
                    mode,
                );
                if (itemExplicitNetEntry !== null) {
                    itemUnits.add(itemExplicitNetEntry.unit);
                }

                const itemExplicitNetConflict = itemExplicitNetEntry !== null && itemExplicitNetEntry.value < 0;
                const itemExplicitNet = itemExplicitNetEntry !== null && itemExplicitNetEntry.value >= 0
                    ? itemExplicitNetEntry.value
                    : null;

                const isRowCancelledOrFraud = fraud.isFraud
                    || ['Cancelled', 'Invalid'].includes(effectiveOrderStatus)
                    || (convAffiliateStatus !== null && ['Cancelled', 'Invalid'].includes(convAffiliateStatus))
                    || (effectiveItemStatus !== null && ['Cancelled', 'Invalid'].includes(effectiveItemStatus));

                const hasAffiliateCompletedStatus = convAffiliateStatus === 'Completed'
                    || orderAffiliateStatus === 'Completed'
                    || itemAffiliateStatus === 'Completed';

                const subs = extractSubs(conv, order, item);

                flattenedForConv.push({
                    order_sn: orderSn,
                    checkout_id: checkoutId || null,
                    conversion_id: convId || null,
                    item_id: itemId,
                    model_id: modelId,
                    item_name: itemName,
                    shop_id: shopId || null,
                    shop_name: shopName || null,
                    item_image_url: itemImageUrl,
                    qty,
                    price: Math.max(0, Math.round(itemPrice ?? resolvedOrderValue)),
                    order_value: Math.max(0, Math.round(resolvedOrderValue)),
                    status_code: effectiveOrderStatus.toLowerCase(),
                    status: effectiveOrderStatus,
                    item_status: effectiveItemStatus || null,
                    fraud_status: fraud.label,
                    invalid_reason: invalidReason !== null ? String(invalidReason).trim() : null,
                    buyer_type: buyerType !== undefined && buyerType !== null ? String(buyerType).trim() : null,
                    click_time: clickTime,
                    purchase_time: purchaseTime,
                    complete_time: orderCompleteTime,
                    ...subs,
                    _meta: {
                        isFlatConvNode,
                        convAffiliateStatus,
                        orderAffiliateStatus,
                        itemAffiliateStatus,
                        hasAffiliateCompletedStatus,
                        fraud,
                        fraudCompleteTime,
                        settlementHint,
                        isCancelledOrFraud: isRowCancelledOrFraud,
                        hasItemComm: comp.hasItemComm,
                        shopee: comp.shopee,
                        shopeeIsCapped: comp.shopeeIsCapped,
                        xtra: comp.xtra,
                        gross: comp.gross,
                        grossFromExplicitTotal: comp.grossFromExplicitTotal,
                        conflict: comp.conflict || itemMcn.conflict || itemExplicitNetConflict,
                        explicitMcn: itemMcn.total,
                        explicitNet: itemExplicitNet,
                        units: itemUnits,
                        scope: 'item',
                        unallocatable: false,
                        usedConvFields: false,
                    },
                    _raw: { conversion: conv, order, item },
                });
            }
        }

        const count = flattenedForConv.length;
        if (count === 0) {
            continue;
        }

        const singleOrderScope = orders.length > 1 ? 'checkout_allocated' : 'order_allocated';
        const activeRows = flattenedForConv.filter(row => !row._meta.isCancelledOrFraud);
        const hasCancelledRows = activeRows.length < count;

        // Step 1: Handle missing item-level commissions and single-item conversion-level Xtra inheritance.
        if (count === 1) {
            const row = flattenedForConv[0];
            const m = row._meta;
            if (!m.hasItemComm) {
                if (convTotalConflict) {
                    m.conflict = true;
                    m.gross = null;
                    m.usedConvFields = true;
                } else if (convFallbackGross !== null) {
                    m.shopee = convEffectiveShopee;
                    m.xtra = convXtra;
                    m.gross = convFallbackGross;
                    m.scope = singleOrderScope;
                    m.usedConvFields = true;
                } else if (m.explicitNet !== null) {
                    m.gross = m.explicitNet + Math.max(0, m.explicitMcn ?? convMcn.total ?? 0);
                }
            } else if (!m.conflict && m.xtra === null && convXtra !== null) {
                if (m.grossFromExplicitTotal) {
                    // Explicit inclusive total already includes Xtra; populate component only if math reconciles.
                    if (m.shopee !== null && Math.abs(m.gross - (m.shopee + convXtra)) <= TOLERANCE_VND) {
                        m.xtra = convXtra;
                        m.usedConvFields = true;
                    }
                } else {
                    // Single-item conversion where Xtra was reported only at conversion level.
                    const baseShopee = m.shopee ?? m.gross ?? 0;
                    if (convTotalConflict) {
                        m.conflict = true;
                        m.gross = null;
                    } else {
                        m.shopee = m.shopee ?? baseShopee;
                        m.xtra = convXtra;
                        m.gross = baseShopee + convXtra;
                        m.scope = singleOrderScope;
                    }
                    m.usedConvFields = true;
                }
            }
        } else {
            // Multi-item conversion: NEVER evenly split order/checkout gross across items.
            for (const row of flattenedForConv) {
                const m = row._meta;
                if (!m.hasItemComm && m.explicitNet === null) {
                    if (convFallbackGross !== null || convEffectiveShopee !== null || convXtra !== null || convExplicitNet !== null) {
                        m.scope = 'ambiguous';
                        m.unallocatable = true;
                        m.gross = null;
                        m.shopee = null;
                        m.xtra = null;
                        m.usedConvFields = true;
                    }
                }
            }
        }

        // Step 2: Apply Shopee platform cap (`conversion.capped_commission`) ONLY to the Shopee portion.
        // NEVER clamp or truncate Xtra!
        if (convShopeePostCap !== null) {
            const capPool = hasCancelledRows && activeRows.length > 0 ? activeRows : flattenedForConv;
            const poolAllUncappedShopee = capPool.length > 0 && capPool.every(
                r => !r._meta.conflict && !r._meta.unallocatable && r._meta.shopee !== null && !r._meta.shopeeIsCapped && !r._meta.grossFromExplicitTotal
            );
            if (poolAllUncappedShopee) {
                const sumPoolShopee = capPool.reduce((acc, r) => acc + Math.max(0, r._meta.shopee ?? 0), 0);
                if (sumPoolShopee > convShopeePostCap + 0.01) {
                    for (const r of capPool) {
                        const scaledShopee = (Math.max(0, r._meta.shopee) / sumPoolShopee) * convShopeePostCap;
                        r._meta.shopee = scaledShopee;
                        r._meta.gross = scaledShopee + Math.max(0, r._meta.xtra ?? 0);
                        r._meta.usedConvFields = true;
                        if (r._meta.scope === 'item') {
                            r._meta.scope = singleOrderScope;
                        }
                    }
                }
            }
        }

        // Step 3: Cross-check conversion-level Xtra & gross reconciliation across multi-item & single-item rows.
        const activeItemsHaveGross = activeRows.length > 0 && activeRows.every(r => !r._meta.conflict && !r._meta.unallocatable && r._meta.gross !== null);

        if (count > 1 && convXtra !== null && convXtra > 0 && activeItemsHaveGross) {
            const anyItemHasXtra = flattenedForConv.some(r => r._meta.xtra !== null);
            const sumActiveXtra = activeRows.reduce((acc, r) => acc + Math.max(0, r._meta.xtra ?? 0), 0);
            const sumAllXtra = flattenedForConv.reduce((acc, r) => acc + Math.max(0, r._meta.xtra ?? 0), 0);
            if (!anyItemHasXtra) {
                // Conversion reports Xtra > 0, but none of the multiple items have item-level Xtra breakdown.
                for (const r of activeRows) {
                    r._meta.scope = 'ambiguous';
                    r._meta.unallocatable = true;
                    r._meta.gross = null;
                    r._meta.usedConvFields = true;
                }
            } else if (Math.abs(sumAllXtra - convXtra) > TOLERANCE_VND && Math.abs(sumActiveXtra - convXtra) > TOLERANCE_VND) {
                for (const r of activeRows) {
                    r._meta.conflict = true;
                    r._meta.gross = null;
                    r._meta.usedConvFields = true;
                }
            }
        }

        if (convTotalConflict) {
            for (const r of flattenedForConv) {
                if (r._meta.usedConvFields || !r._meta.hasItemComm || count === 1) {
                    r._meta.conflict = true;
                    r._meta.gross = null;
                    r._meta.usedConvFields = true;
                }
            }
        } else if (convInclusiveGross !== null) {
            const allItemsStillHaveGross = flattenedForConv.every(
                r => !r._meta.conflict && !r._meta.unallocatable && r._meta.gross !== null
            );
            if (allItemsStillHaveGross) {
                const sumAllGross = flattenedForConv.reduce((acc, r) => acc + Math.max(0, r._meta.gross ?? 0), 0);
                const sumActiveGross = activeRows.reduce((acc, r) => acc + Math.max(0, r._meta.gross ?? 0), 0);
                const matchesAll = Math.abs(sumAllGross - convInclusiveGross) <= TOLERANCE_VND;
                const matchesActive = hasCancelledRows && Math.abs(sumActiveGross - convInclusiveGross) <= TOLERANCE_VND;
                if (!matchesAll && !matchesActive) {
                    for (const r of (hasCancelledRows && activeRows.length > 0 ? activeRows : flattenedForConv)) {
                        r._meta.conflict = true;
                        r._meta.gross = null;
                        r._meta.usedConvFields = true;
                    }
                }
            }
        }

        // Step 4: Allocate MCN fee (once, deterministically) and resolve NET (prefer explicit net without double deduction).
        const mcnPool = hasCancelledRows && activeRows.length > 0 ? activeRows : flattenedForConv;
        const mcnPoolAllResolved = mcnPool.length > 0 && mcnPool.every(
            r => !r._meta.conflict && !r._meta.unallocatable && r._meta.gross !== null
        );
        const sumPoolGross = mcnPoolAllResolved
            ? mcnPool.reduce((acc, r) => acc + Math.max(0, r._meta.gross ?? 0), 0)
            : 0;
        const sumPoolShopee = mcnPoolAllResolved
            ? mcnPool.reduce((acc, r) => acc + Math.max(0, r._meta.shopee ?? 0), 0)
            : 0;
        const sumPoolXtra = mcnPoolAllResolved
            ? mcnPool.reduce((acc, r) => acc + Math.max(0, r._meta.xtra ?? 0), 0)
            : 0;

        for (const row of flattenedForConv) {
            const m = row._meta;
            if (m.conflict || m.unallocatable || m.gross === null) {
                m.mcnFee = null;
                m.net = null;
                continue;
            }

            let mcnFee = null;
            if (m.explicitMcn !== null) {
                mcnFee = Math.max(0, m.explicitMcn);
            } else if (convMcn.total !== null) {
                m.usedConvFields = true;
                if (convMcn.total === 0) {
                    mcnFee = 0;
                } else if (count === 1) {
                    mcnFee = convMcn.total;
                } else if (m.isCancelledOrFraud && hasCancelledRows) {
                    mcnFee = 0;
                } else if (mcnPoolAllResolved && sumPoolGross > 0) {
                    if (convMcn.hasSplit && (convMcn.shopeeFee > 0 || convMcn.sellerFee > 0)
                        && (convMcn.shopeeFee === 0 || sumPoolShopee > 0)
                        && (convMcn.sellerFee === 0 || sumPoolXtra > 0)) {
                        const shopeeShare = convMcn.shopeeFee > 0
                            ? convMcn.shopeeFee * (Math.max(0, m.shopee ?? 0) / sumPoolShopee)
                            : 0;
                        const sellerShare = convMcn.sellerFee > 0
                            ? convMcn.sellerFee * (Math.max(0, m.xtra ?? 0) / sumPoolXtra)
                            : 0;
                        mcnFee = shopeeShare + sellerShare;
                    } else {
                        mcnFee = convMcn.total * (Math.max(0, m.gross) / sumPoolGross);
                    }
                } else {
                    m.scope = 'ambiguous';
                    m.unallocatable = true;
                    m.gross = null;
                    m.mcnFee = null;
                    m.net = null;
                    continue;
                }
            } else if (convMcnRate !== null) {
                m.usedConvFields = true;
                mcnFee = convMcnRate > 0 ? Math.max(0, m.gross) * convMcnRate : 0;
            }

            let net = null;
            if (m.explicitNet !== null) {
                if (mcnFee !== null) {
                    const expectedNet = Math.max(0, m.gross - mcnFee);
                    if (Math.abs(m.explicitNet - expectedNet) <= TOLERANCE_VND) {
                        net = Math.max(0, m.explicitNet);
                    } else {
                        m.conflict = true;
                        m.gross = null;
                        m.mcnFee = null;
                        m.net = null;
                        continue;
                    }
                } else if (m.explicitNet > m.gross + TOLERANCE_VND) {
                    m.conflict = true;
                    m.gross = null;
                    m.mcnFee = null;
                    m.net = null;
                    continue;
                } else {
                    net = Math.max(0, m.explicitNet);
                }
            } else if (count === 1 && convExplicitNet !== null) {
                m.usedConvFields = true;
                if (mcnFee !== null) {
                    const expectedNet = Math.max(0, m.gross - mcnFee);
                    if (Math.abs(convExplicitNet - expectedNet) <= TOLERANCE_VND) {
                        net = Math.max(0, convExplicitNet);
                    } else {
                        m.conflict = true;
                        m.gross = null;
                        m.mcnFee = null;
                        m.net = null;
                        continue;
                    }
                } else if (convExplicitNet > m.gross + TOLERANCE_VND) {
                    m.conflict = true;
                    m.gross = null;
                    m.mcnFee = null;
                    m.net = null;
                    continue;
                } else {
                    net = Math.max(0, convExplicitNet);
                }
            } else {
                net = Math.max(0, m.gross - Math.max(0, mcnFee ?? 0));
            }

            m.mcnFee = mcnFee;
            m.net = net;
        }

        // Step 5: Reconcile multi-item conversion explicit net if present.
        if (count > 1 && convExplicitNet !== null) {
            const allResolvedNet = flattenedForConv.every(r => !r._meta.conflict && !r._meta.unallocatable && r._meta.net !== null);
            const activeResolvedNet = activeRows.length > 0 && activeRows.every(r => !r._meta.conflict && !r._meta.unallocatable && r._meta.net !== null);
            if (allResolvedNet || activeResolvedNet) {
                const sumAllNet = allResolvedNet
                    ? flattenedForConv.reduce((acc, r) => acc + Math.max(0, r._meta.net ?? 0), 0)
                    : null;
                const sumActiveNet = activeResolvedNet
                    ? activeRows.reduce((acc, r) => acc + Math.max(0, r._meta.net ?? 0), 0)
                    : null;
                const netMatchesAll = sumAllNet !== null && Math.abs(sumAllNet - convExplicitNet) <= TOLERANCE_VND;
                const netMatchesActive = hasCancelledRows && sumActiveNet !== null && Math.abs(sumActiveNet - convExplicitNet) <= TOLERANCE_VND;
                if (!netMatchesAll && !netMatchesActive) {
                    const targetSum = hasCancelledRows && sumActiveNet !== null ? sumActiveNet : (sumAllNet ?? 0);
                    const rowsToFlag = hasCancelledRows && activeRows.length > 0 ? activeRows : flattenedForConv;
                    for (const r of rowsToFlag) {
                        r._meta.usedConvFields = true;
                        if (convMcn.total === null && convExplicitNet < targetSum - TOLERANCE_VND) {
                            r._meta.scope = 'ambiguous';
                            r._meta.unallocatable = true;
                        } else {
                            r._meta.conflict = true;
                        }
                        r._meta.gross = null;
                        r._meta.mcnFee = null;
                        r._meta.net = null;
                    }
                }
            }
        }

        // Step 6: Emit canonical contract records with certainty, reason, unit, scope, and image URL.
        for (const row of flattenedForConv) {
            const { _meta: m, _raw, ...clean } = row;

            const combinedUnits = new Set(m.units);
            if (m.usedConvFields || combinedUnits.size === 0) {
                for (const u of convUnits) {
                    if (m.usedConvFields || m.hasItemComm) {
                        combinedUnits.add(u);
                    }
                }
            }
            const commissionUnit = combinedUnits.size === 1 ? [...combinedUnits][0] : 'unknown';

            let certainty;
            let certaintyReason = null;

            const orderCompleted = clean.status === 'Completed'
                && (m.convAffiliateStatus === null || m.convAffiliateStatus === 'Completed');
            const itemCompleted = clean.item_status === null || clean.item_status === 'Completed';

            if (m.fraud.isFraud || clean.status === 'Invalid' || clean.item_status === 'Invalid') {
                certainty = 'unconfirmed';
                certaintyReason = 'fraud_or_invalid';
            } else if (!orderCompleted) {
                if (m.conflict) {
                    certainty = 'conflicting';
                    certaintyReason = 'component_mismatch';
                } else if (m.unallocatable) {
                    certainty = 'unconfirmed';
                    certaintyReason = 'order_level_unallocatable';
                } else if (clean.status === 'Cancelled') {
                    certainty = 'unconfirmed';
                    certaintyReason = 'order_not_completed';
                } else if (m.gross === null || m.net === null) {
                    certainty = 'unconfirmed';
                    certaintyReason = 'missing_commission';
                } else {
                    certainty = 'estimated';
                    certaintyReason = 'order_not_completed';
                }
            } else if (!itemCompleted) {
                if (m.conflict) {
                    certainty = 'conflicting';
                    certaintyReason = 'component_mismatch';
                } else if (m.unallocatable) {
                    certainty = 'unconfirmed';
                    certaintyReason = 'order_level_unallocatable';
                } else if (clean.item_status === 'Cancelled') {
                    certainty = 'unconfirmed';
                    certaintyReason = 'item_not_completed';
                } else if (m.gross === null || m.net === null) {
                    certainty = 'unconfirmed';
                    certaintyReason = 'missing_commission';
                } else {
                    certainty = 'estimated';
                    certaintyReason = 'item_not_completed';
                }
            } else if (m.conflict) {
                certainty = 'conflicting';
                certaintyReason = 'component_mismatch';
            } else if (m.unallocatable) {
                certainty = 'unconfirmed';
                certaintyReason = 'order_level_unallocatable';
            } else if (m.scope === 'ambiguous') {
                certainty = 'unconfirmed';
                certaintyReason = 'ambiguous_scope';
            } else if (m.gross === null || m.net === null) {
                certainty = 'unconfirmed';
                certaintyReason = 'missing_commission';
            } else if (m.fraud.state === 'pending' || m.settlementHint.hintEstimated) {
                certainty = 'estimated';
                certaintyReason = 'estimated_only';
            } else {
                const hasVerificationEvidence = (
                    m.fraud.state === 'verified_clean'
                    || (m.fraudCompleteTime !== null && m.fraudCompleteTime > 0)
                    || m.settlementHint.hintConfirmed
                );
                const passesRestAffiliateCheck = mode !== 'rest_v3' || m.hasAffiliateCompletedStatus;

                if (hasVerificationEvidence && passesRestAffiliateCheck) {
                    certainty = 'confirmed';
                    certaintyReason = null;
                } else {
                    certainty = 'estimated';
                    certaintyReason = 'estimated_only';
                }
            }

            const shopeeVnd = roundMoney(m.shopee);
            const xtraVnd = roundMoney(m.xtra);
            const grossVnd = roundMoney(m.gross);
            const mcnFeeVnd = roundMoney(m.mcnFee);
            const netVnd = roundMoney(m.net);

            const confirmedZero = certainty === 'confirmed' && netVnd === 0;

            out.push({
                ...clean,
                commission: grossVnd ?? 0,
                mcn_fee: mcnFeeVnd ?? 0,
                net_commission: netVnd ?? 0,
                shopee_commission_vnd: shopeeVnd,
                xtra_commission_vnd: xtraVnd,
                gross_commission_vnd: grossVnd,
                mcn_fee_vnd: mcnFeeVnd,
                net_commission_vnd: netVnd,
                commission_unit: commissionUnit,
                commission_scope: m.scope,
                commission_source: commissionSource,
                commission_certainty: certainty,
                commission_certainty_reason: certaintyReason,
                commission_confirmed_zero: confirmedZero,
                raw: _raw,
            });
        }
    }

    return out;
}

function isLoginUrl(urlString) {
    try {
        const u = new URL(urlString);
        if (u.hostname === 'accounts.google.com') {
            return true;
        }
        return /\/buyer\/login|\/verify\/|\/login(?:\/|\?|$)/.test(u.pathname + u.search);
    } catch {
        return false;
    }
}

async function fetchJsonInPage(rawPage, url, init = {}) {
    return rawPage.evaluate(async ({ url, init }) => {
        try {
            const resp = await fetch(url, {
                method: init.method || 'GET',
                credentials: 'include',
                headers: {
                    Accept: 'application/json, text/plain, */*',
                    ...(init.headers || {}),
                },
                ...(init.body !== undefined ? { body: init.body } : {}),
            });
            const text = await resp.text();
            let json = null;
            try {
                json = JSON.parse(text);
            } catch {
                json = null;
            }
            return { ok: true, status: resp.status, redirected: resp.redirected, url: resp.url, json };
        } catch (err) {
            return { ok: false, status: 0, redirected: false, url, json: null, error: String(err?.message || err) };
        }
    }, { url, init });
}

function buildRestUrl(template, startTs, endTs, pageNum, pageSize) {
    const u = new URL(template.url);
    if (u.origin !== ORIGIN || !u.pathname.startsWith('/api/')) {
        throw makeError('api_error', 'Unexpected report API origin.');
    }
    const startKey = template.startKey || 'purchase_time_s';
    const endKey = template.endKey || 'purchase_time_e';
    const pageKey = template.pageKey || 'page_num';
    const sizeKey = template.sizeKey || 'page_size';

    u.searchParams.set(startKey, String(startTs));
    u.searchParams.set(endKey, String(endTs));
    u.searchParams.set(pageKey, String(pageNum));
    u.searchParams.set(sizeKey, String(pageSize));
    if (!u.searchParams.has('version') && u.pathname === REPORT_LIST_PATH) {
        u.searchParams.set('version', '1');
    }
    return u.toString();
}

function inspectCapturedRestTemplate(urlString) {
    const u = new URL(urlString);
    if (u.origin !== ORIGIN || !u.pathname.startsWith('/api/')) {
        return null;
    }
    const keys = [...u.searchParams.keys()];
    const startKey = keys.find(k => /^(?:purchase_time_s|start_time|purchaseTimeStart|from)$/i.test(k)) || 'purchase_time_s';
    const endKey = keys.find(k => /^(?:purchase_time_e|end_time|purchaseTimeEnd|to)$/i.test(k)) || 'purchase_time_e';
    const pageKey = keys.find(k => /^(?:page_num|page|pageNum)$/i.test(k)) || 'page_num';
    const sizeKey = keys.find(k => /^(?:page_size|limit|pageSize)$/i.test(k)) || 'page_size';

    return {
        kind: 'rest',
        url: u.toString(),
        startKey,
        endKey,
        pageKey,
        sizeKey,
    };
}

function inspectCapturedGqlTemplate(urlString, postData) {
    const u = new URL(urlString);
    if (u.origin !== ORIGIN || !u.pathname.startsWith('/api/') || !postData) {
        return null;
    }
    let parsed;
    try {
        parsed = JSON.parse(postData);
    } catch {
        return null;
    }
    if (!parsed || typeof parsed !== 'object' || typeof parsed.query !== 'string') {
        return null;
    }
    if (!/conversionReport/i.test(parsed.query)) {
        return null;
    }
    return {
        kind: 'graphql',
        url: u.toString(),
        payload: parsed,
    };
}

async function discoverLiveReportEndpoint(rawPage) {
    let captured = null;

    const onResponse = async response => {
        if (captured) {
            return;
        }
        try {
            const url = response.url();
            const parsedUrl = new URL(url);
            if (parsedUrl.origin !== ORIGIN || !parsedUrl.pathname.startsWith('/api/')) {
                return;
            }
            if (response.status() < 200 || response.status() >= 300) {
                return;
            }
            const ct = (response.headers()['content-type'] || '').toLowerCase();
            if (!ct.includes('json')) {
                return;
            }
            const json = await response.json().catch(() => null);
            const extracted = extractConversionPayload(json);
            if (!extracted) {
                return;
            }
            const req = response.request();
            const method = req.method().toUpperCase();
            const template = method === 'POST'
                ? inspectCapturedGqlTemplate(url, req.postData())
                : inspectCapturedRestTemplate(url);
            if (template) {
                captured = { template, firstPayload: extracted };
            }
        } catch {
            // Ignore unrelated or aborted network responses during discovery.
        }
    };

    rawPage.on('response', onResponse);
    try {
        await rawPage.goto(CONVERSION_REPORT_URL, { waitUntil: 'domcontentloaded', timeout: 15000 });
        if (isLoginUrl(rawPage.url())) {
            throw makeError('login_required', 'LG Shopee session expired; login required.');
        }
        const deadline = Date.now() + 8000;
        while (!captured && Date.now() < deadline) {
            if (isLoginUrl(rawPage.url())) {
                throw makeError('login_required', 'LG Shopee session expired; login required.');
            }
            await new Promise(resolve => setTimeout(resolve, 250));
        }
    } finally {
        rawPage.off('response', onResponse);
    }

    return captured;
}

function buildGqlPayload(template, startTs, endTs, pageNum, pageSize, scrollId) {
    const base = structuredClone(template.payload);
    const vars = base.variables && typeof base.variables === 'object' ? base.variables : {};

    if ('purchaseTimeStart' in vars || 'purchaseTimeEnd' in vars) {
        vars.purchaseTimeStart = startTs;
        vars.purchaseTimeEnd = endTs;
    } else if ('startTime' in vars || 'endTime' in vars) {
        vars.startTime = startTs;
        vars.endTime = endTs;
    } else {
        vars.purchaseTimeStart = startTs;
        vars.purchaseTimeEnd = endTs;
    }

    if ('limit' in vars) {
        vars.limit = pageSize;
    } else if ('pageSize' in vars) {
        vars.pageSize = pageSize;
    }

    if (scrollId && ('scrollId' in vars || !('page' in vars))) {
        vars.scrollId = scrollId;
    } else if ('page' in vars) {
        vars.page = pageNum;
    }

    base.variables = vars;
    return JSON.stringify(base);
}

/**
 * Fetches conversion items directly from the authenticated `affiliate.shopee.vn` Chromium session on LG.
 * Tries the fast in-page REST v3 `/api/v3/report/list` endpoint first without navigating away from Custom Link,
 * and falls back to live SPA discovery on `/report/conversion_report` if needed.
 */
export async function fetchConversionsFromPage(rawPage, rawJob, expectedAccountId) {
    const job = validateConversionJob(rawJob, expectedAccountId);
    let navigated = false;

    if (isLoginUrl(rawPage.url())) {
        throw makeError('login_required', 'LG Shopee session requires login.');
    }

    try {
        const currentOrigin = new URL(rawPage.url()).origin;
        if (currentOrigin !== ORIGIN) {
            await rawPage.goto(CONVERSION_REPORT_URL, { waitUntil: 'domcontentloaded', timeout: 15000 });
            navigated = true;
            if (isLoginUrl(rawPage.url())) {
                throw makeError('login_required', 'LG Shopee session requires login.');
            }
        }
    } catch (err) {
        if (err?.code === 'login_required') {
            throw err;
        }
        await rawPage.goto(CONVERSION_REPORT_URL, { waitUntil: 'domcontentloaded', timeout: 15000 });
        navigated = true;
        if (isLoginUrl(rawPage.url())) {
            throw makeError('login_required', 'LG Shopee session requires login.');
        }
    }

    const queue = job.cursor
        ? job.cursor.windows.map(win => ({ ...win }))
        : sliceUnixRange(job.from_ts, job.to_ts, 30).map(([start, end]) => ({ start, end, page: 1 }));
    let template = {
        kind: 'rest',
        url: ORIGIN + REPORT_LIST_PATH,
        startKey: 'purchase_time_s',
        endKey: 'purchase_time_e',
        pageKey: 'page_num',
        sizeKey: 'page_size',
    };

    const allItems = [];
    let fetchedPages = 0;
    let totalAvailable = 0;
    let truncated = false;
    let detectedMode = 'rest_v3';
    let cursorOut = null;
    let partialError = null;

    const makeCursor = (pendingWindows) => ({
        from_ts: job.from_ts,
        to_ts: job.to_ts,
        windows: pendingWindows.map(win => ({ start: win.start, end: win.end, page: win.page })),
    });

    // Probe the first pending window so we fail fast or auto-discover the live SPA endpoint once.
    const firstWindow = queue[0];
    const probeStartPage = Math.max(1, firstWindow.page);
    const probeUrl = buildRestUrl(template, firstWindow.start, firstWindow.end, probeStartPage, job.page_size);
    let probeResp = await fetchJsonInPage(rawPage, probeUrl);
    let probeExtracted = probeResp.ok && probeResp.status === 200
        ? extractConversionPayload(probeResp.json)
        : null;

    if (!probeExtracted) {
        const discovered = await discoverLiveReportEndpoint(rawPage);
        navigated = true;
        if (!discovered) {
            if (probeResp.status === 401 || probeResp.status === 403 || isLoginUrl(probeResp.url || '')) {
                throw makeError('login_required', 'Phiên đăng nhập Shopee Affiliate trên LG đã hết hạn.');
            }
            throw makeError(
                'api_error',
                `Không thể đọc báo cáo chuyển đổi từ affiliate.shopee.vn (HTTP ${probeResp.status || 0}).`,
            );
        }
        template = discovered.template;
        probeExtracted = null;
    }

    let succeededSlices = 0;
    let stop = false;
    let windowOrdinal = 0;
    let probeConsumed = false;

    while (queue.length > 0 && !stop) {
        const win = queue.shift();
        const isFirstWindow = windowOrdinal === 0;
        windowOrdinal++;
        const startPage = template.kind === 'graphql' ? 1 : Math.max(1, win.page);
        const pageLimit = startPage + job.max_pages - 1;
        const itemsBeforeWindow = allItems.length;
        let scrollId = '';
        let sliceTotal = null;
        let windowComplete = false;
        let windowSplit = false;

        const failWindow = (message, pageNum) => {
            if (succeededSlices > 0 && job.all_time) {
                if (template.kind !== 'rest' && pageNum > startPage) {
                    // GraphQL cursors rely on an ephemeral scrollId, so retry the whole sub-window next run.
                    allItems.length = itemsBeforeWindow;
                }
                const retryPage = template.kind === 'rest' ? pageNum : 1;
                cursorOut = makeCursor([{ start: win.start, end: win.end, page: retryPage }, ...queue]);
                partialError = partialError || message;
                stop = true;
                return true;
            }
            return false;
        };

        for (let pageNum = startPage; pageNum <= pageLimit; pageNum++) {
            if (fetchedPages >= job.max_total_pages) {
                if (template.kind !== 'rest' && pageNum > startPage) {
                    allItems.length = itemsBeforeWindow;
                }
                cursorOut = makeCursor([
                    { start: win.start, end: win.end, page: template.kind === 'rest' ? pageNum : 1 },
                    ...queue,
                ]);
                partialError = partialError || 'Chạm giới hạn tổng số trang mỗi lượt; lịch sử sẽ tiếp tục ở lượt sau.';
                truncated = true;
                stop = true;
                break;
            }

            let extracted;

            if (isFirstWindow && pageNum === startPage && probeExtracted && !probeConsumed) {
                extracted = probeExtracted;
                probeConsumed = true;
            } else if (template.kind === 'graphql') {
                const body = buildGqlPayload(template, win.start, win.end, pageNum, job.page_size, scrollId);
                const resp = await fetchJsonInPage(rawPage, template.url, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body,
                });
                if (!resp.ok || resp.status === 401 || resp.status === 403 || isLoginUrl(resp.url || '')) {
                    if (resp.status === 401 || resp.status === 403 || isLoginUrl(resp.url || '')) {
                        throw makeError('login_required', 'Phiên đăng nhập Shopee Affiliate trên LG đã hết hạn.');
                    }
                    if (failWindow(`Lỗi gọi báo cáo Shopee (HTTP ${resp.status || 0}) tại cửa sổ cũ; dữ liệu lịch sử chưa đầy đủ.`, pageNum)) {
                        break;
                    }
                    throw makeError('api_error', `Lỗi gọi báo cáo Shopee (HTTP ${resp.status || 0}).`);
                }
                extracted = extractConversionPayload(resp.json);
            } else {
                const reqUrl = buildRestUrl(template, win.start, win.end, pageNum, job.page_size);
                const resp = await fetchJsonInPage(rawPage, reqUrl);
                if (!resp.ok || resp.status === 401 || resp.status === 403 || isLoginUrl(resp.url || '')) {
                    if (resp.status === 401 || resp.status === 403 || isLoginUrl(resp.url || '')) {
                        throw makeError('login_required', 'Phiên đăng nhập Shopee Affiliate trên LG đã hết hạn.');
                    }
                    if (failWindow(`Lỗi gọi báo cáo Shopee (HTTP ${resp.status || 0}) tại cửa sổ cũ; dữ liệu lịch sử chưa đầy đủ.`, pageNum)) {
                        break;
                    }
                    throw makeError('api_error', `Lỗi gọi báo cáo Shopee (HTTP ${resp.status || 0}).`);
                }
                extracted = extractConversionPayload(resp.json);
            }

            if (!extracted) {
                // During full-history backfill, Shopee may reject very old retention windows after recent slices succeed.
                if (succeededSlices > 0 && job.all_time && pageNum === startPage) {
                    if (failWindow('Phản hồi cửa sổ lịch sử cũ không đúng định dạng; dữ liệu lịch sử chưa đầy đủ.', pageNum)) {
                        break;
                    }
                }
                throw makeError('api_error', 'Phản hồi báo cáo chuyển đổi từ affiliate.shopee.vn không đúng định dạng.');
            }

            fetchedPages++;
            detectedMode = extracted.mode;
            if (extracted.total !== null && extracted.total !== undefined) {
                sliceTotal = extracted.total;
            }

            const flattened = flattenConversionNodes(extracted.nodes, extracted.mode);
            for (const row of flattened) {
                allItems.push(row);
            }

            const nodeCount = extracted.nodes.length;
            let hasMore = false;
            if (nodeCount > 0) {
                if (template.kind === 'graphql') {
                    if (extracted.hasNextPage && extracted.scrollId) {
                        hasMore = true;
                        scrollId = extracted.scrollId;
                    }
                } else if (sliceTotal !== null) {
                    hasMore = (pageNum * job.page_size) < sliceTotal;
                } else {
                    hasMore = extracted.hasNextPage || nodeCount >= job.page_size;
                }
            }

            if (!hasMore) {
                windowComplete = true;
                break;
            }

            if (pageNum >= pageLimit) {
                if (template.kind === 'rest') {
                    truncated = true;
                    partialError = partialError || 'Chạm giới hạn số trang mỗi cửa sổ; dữ liệu lịch sử chưa đầy đủ.';
                    cursorOut = makeCursor([{ start: win.start, end: win.end, page: pageNum + 1 }, ...queue]);
                    stop = true;
                    break;
                }

                if ((win.end - win.start) >= MIN_SPLIT_SECONDS) {
                    // GraphQL scrollIds expire between runs: discard the partial window and split it by time.
                    allItems.length = itemsBeforeWindow;
                    const mid = Math.floor((win.start + win.end) / 2);
                    queue.unshift({ start: win.start, end: mid, page: 1 });
                    queue.unshift({ start: mid + 1, end: win.end, page: 1 });
                    windowSplit = true;
                    break;
                }

                truncated = true;
                partialError = partialError || 'Chạm giới hạn số trang mỗi cửa sổ; dữ liệu lịch sử chưa đầy đủ.';
                cursorOut = makeCursor([{ start: win.start, end: win.end, page: pageNum + 1 }, ...queue]);
                stop = true;
                break;
            }
        }

        if (stop) {
            break;
        }
        if (windowSplit) {
            continue;
        }
        if (windowComplete) {
            succeededSlices++;
            totalAvailable += sliceTotal ?? 0;
        }
    }

    const uniqueOrderIds = new Set();
    let totalGmv = 0;
    let totalNet = 0;
    for (const item of allItems) {
        if (item.order_sn) {
            uniqueOrderIds.add(item.order_sn);
        }
        totalGmv += Number(item.order_value || 0);
        totalNet += Number(item.net_commission || 0);
    }

    const isTruncated = Boolean(truncated || cursorOut !== null || partialError !== null);
    const complete = !isTruncated && cursorOut === null && partialError === null;

    return {
        ok: true,
        mode: detectedMode,
        navigated,
        fetched_pages: fetchedPages,
        total_available: Math.max(totalAvailable, allItems.length),
        truncated: isTruncated,
        complete,
        session_lost: false,
        partial_error: partialError,
        cursor: cursorOut,
        summary: {
            orders: uniqueOrderIds.size,
            gmv: Math.round(totalGmv),
            estimated_total_commission: Math.round(totalNet),
        },
        items: allItems,
    };
}

/**
 * Builds the canonical HTTP 200 `/v1/conversions` response envelope for `lg-worker.mjs`.
 */
export function buildConversionsSuccessEnvelope(accountId, result) {
    const cursor = result.cursor ?? null;
    const partialError = result.partial_error ?? null;
    const truncated = Boolean(result.truncated || cursor !== null || partialError !== null);
    const complete = !truncated && cursor === null && partialError === null;

    return {
        ok: true,
        affiliate_id: accountId,
        mode: result.mode,
        fetched_pages: result.fetched_pages,
        total_available: result.total_available,
        truncated,
        complete,
        session_lost: false,
        partial_error: partialError,
        cursor,
        summary: result.summary,
        items: result.items,
    };
}

/**
 * Builds the canonical error `/v1/conversions` response envelope for `lg-worker.mjs`,
 * explicitly signaling `complete: false`, `truncated: true`, and `session_lost` on auth/session failure.
 */
export function buildConversionsErrorEnvelope(code, message = null, { statusField = null } = {}) {
    const normalizedCode = String(code || 'api_error');
    const sessionLost = normalizedCode === 'login_required' || normalizedCode === 'account_mismatch';

    return {
        ok: false,
        ...(statusField !== null ? { status: statusField } : (sessionLost ? { status: normalizedCode } : {})),
        error_code: normalizedCode,
        complete: false,
        truncated: true,
        session_lost: sessionLost,
        ...(message ? { error: message } : {}),
    };
}
