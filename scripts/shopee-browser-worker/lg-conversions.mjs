const ORIGIN = 'https://affiliate.shopee.vn';
export const CONVERSION_REPORT_URL = ORIGIN + '/report/conversion_report';
const REPORT_LIST_PATH = '/api/v3/report/list';
const DAY_SECONDS = 86400;
const MICRO_SCALE = 100000;
const MAX_SPAN_DAYS = 400;
const MIN_SPLIT_SECONDS = 60;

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

/**
 * Converts Shopee portal money values into VND float:
 * - In `rest_v3` (`/api/v3/report/list`), integer/digit amounts are stored in 10^5 micro-units.
 * - Strings with decimal dots (e.g. `"4050.50"`) or GraphQL responses are already unscaled VND.
 */
export function parsePortalMoney(raw, mode = 'rest_v3') {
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
            return Number.isFinite(num) ? num : null;
        }
        const num = Number(trimmed);
        if (!Number.isFinite(num)) {
            return null;
        }
        return mode === 'rest_v3' ? num / MICRO_SCALE : num;
    }
    if (typeof raw === 'number' && Number.isFinite(raw)) {
        if (mode === 'rest_v3' && Number.isInteger(raw)) {
            return raw / MICRO_SCALE;
        }
        return raw;
    }
    return null;
}

function parsePortalRateRatio(raw) {
    if (raw === null || raw === undefined || raw === '') {
        return 0;
    }
    const num = Number(raw);
    if (!Number.isFinite(num) || num <= 0) {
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

    for (const conv of Array.isArray(nodes) ? nodes : []) {
        if (!conv || typeof conv !== 'object') {
            continue;
        }

        const convId = String(firstDefined(conv, ['conversion_id', 'conversionId']) ?? '').trim();
        const checkoutId = String(firstDefined(conv, ['checkout_id', 'checkoutId']) ?? '').trim();
        const convStatusRaw = firstDefined(conv, ['conversion_status', 'conversionStatus', 'display_order_status', 'order_status', 'status_code', 'status']);
        const convStatus = normalizePortalStatus(convStatusRaw, 'Pending');
        const buyerType = firstDefined(conv, ['buyer_type', 'buyerType']);
        const clickTime = toTimestampSeconds(firstDefined(conv, ['click_time', 'clickTime']));
        const purchaseTime = toTimestampSeconds(firstDefined(conv, ['purchase_time', 'purchaseTime', 'order_time']));
        const convCompleteTime = toTimestampSeconds(firstDefined(conv, ['complete_time', 'completeTime', 'checkout_complete_time']));

        const summaryNode = conv.summary && typeof conv.summary === 'object' ? conv.summary : conv;
        const convGross = parsePortalMoney(
            firstDefined(summaryNode, ['gross_commission', 'total_commission', 'totalCommission', 'commission']),
            mode,
        );
        const convCapped = parsePortalMoney(
            firstDefined(summaryNode, ['capped_commission', 'estimated_total_commission', 'estimatedTotalCommission']),
            mode,
        );
        const convMcnFee = parsePortalMoney(
            firstDefined(summaryNode, ['mcn_management_fee', 'mcnManagementFee', 'mcn_fee', 'mcnFee']),
            mode,
        ) ?? 0;
        const convMcnRate = parsePortalRateRatio(
            firstDefined(summaryNode, ['mcn_management_fee_rate', 'mcnManagementFeeRate', 'mcn_fee_rate']),
        );
        const convNetExplicit = parsePortalMoney(
            firstDefined(summaryNode, ['net_commission', 'netCommission', 'estimated_total_commission_with_mcn']),
            mode,
        );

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

            const orderStatusRaw = firstDefined(order, ['display_order_status', 'order_status', 'orderStatus', 'status_code', 'status']);
            const orderStatus = orderStatusRaw !== undefined
                ? normalizePortalStatus(orderStatusRaw, convStatus)
                : convStatus;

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
                const itemId = String(firstDefined(item, ['item_id', 'itemId', 'product_id']) ?? '').trim();
                const modelId = String(firstDefined(item, ['model_id', 'modelId', 'variation_id']) ?? '').trim();
                const itemName = String(firstDefined(item, ['item_name', 'itemName', 'product_name', 'productName']) ?? '').trim();
                const shopId = String(firstDefined(item, ['shop_id', 'shopId']) ?? '').trim();
                const shopName = String(firstDefined(item, ['shop_name', 'shopName']) ?? '').trim();
                const qtyRaw = Number(firstDefined(item, ['qty', 'quantity']) ?? 1);
                const qty = Number.isFinite(qtyRaw) && qtyRaw > 0 ? Math.floor(qtyRaw) : 1;

                const itemStatusRaw = firstDefined(item, ['display_item_status', 'item_status', 'itemStatus']);
                const itemStatus = itemStatusRaw !== undefined ? normalizePortalStatus(itemStatusRaw, '') : null;
                const fraudStatus = firstDefined(item, ['fraud_status', 'fraudStatus'])
                    ?? firstDefined(order, ['fraud_status', 'fraudStatus'])
                    ?? firstDefined(conv, ['fraud_status', 'fraudStatus'])
                    ?? null;
                const invalidReason = firstDefined(item, ['item_notes', 'itemNotes', 'invalid_reason', 'invalidReason', 'reject_reason'])
                    ?? firstDefined(order, ['invalid_reason', 'invalidReason', 'reject_reason'])
                    ?? null;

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

                const itemTotalComm = parsePortalMoney(
                    firstDefined(item, ['item_total_commission', 'itemTotalCommission', 'item_commission', 'itemCommission', 'gross_commission', 'commission']),
                    mode,
                );
                const itemSellerComm = parsePortalMoney(
                    firstDefined(item, ['item_seller_commission', 'itemSellerCommission', 'seller_commission', 'sellerCommission']),
                    mode,
                );
                const itemShopeeComm = parsePortalMoney(
                    firstDefined(item, ['item_shopee_commission_capped', 'itemShopeeCommissionCapped', 'item_shopee_commission', 'shopee_commission']),
                    mode,
                );
                const itemExplicitNet = parsePortalMoney(
                    firstDefined(item, ['item_net_commission', 'itemNetCommission', 'net_commission', 'netCommission']),
                    mode,
                );
                const itemMcnFee = parsePortalMoney(
                    firstDefined(item, ['item_mcn_fee', 'mcn_management_fee', 'mcnManagementFee', 'mcn_fee']),
                    mode,
                );

                let rawItemGross = itemTotalComm;
                if (rawItemGross === null && (itemSellerComm !== null || itemShopeeComm !== null)) {
                    rawItemGross = Math.max(0, (itemSellerComm ?? 0) + (itemShopeeComm ?? 0));
                }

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
                    qty,
                    price: Math.max(0, Math.round(itemPrice ?? resolvedOrderValue)),
                    order_value: Math.max(0, Math.round(resolvedOrderValue)),
                    status_code: orderStatus.toLowerCase(),
                    status: orderStatus,
                    item_status: itemStatus || null,
                    fraud_status: fraudStatus !== null ? String(fraudStatus).trim() : null,
                    invalid_reason: invalidReason !== null ? String(invalidReason).trim() : null,
                    buyer_type: buyerType !== undefined && buyerType !== null ? String(buyerType).trim() : null,
                    click_time: clickTime,
                    purchase_time: purchaseTime,
                    complete_time: orderCompleteTime,
                    ...subs,
                    _raw_gross: rawItemGross,
                    _explicit_net: itemExplicitNet,
                    _explicit_mcn: itemMcnFee,
                    _raw: { conversion: conv, order, item },
                });
            }
        }

        const count = flattenedForConv.length;
        if (count === 0) {
            continue;
        }

        const sumRawGross = flattenedForConv.reduce((acc, row) => acc + Math.max(0, row._raw_gross ?? 0), 0);
        const convTargetGross = convCapped ?? convGross ?? (convNetExplicit !== null ? convNetExplicit + Math.max(0, convMcnFee) : null);

        for (const row of flattenedForConv) {
            let gross = row._raw_gross;
            if (gross === null) {
                if (convTargetGross !== null) {
                    gross = convTargetGross / count;
                } else {
                    gross = 0;
                }
            } else if (convCapped !== null && sumRawGross > 0 && sumRawGross > convCapped + 0.01) {
                // Respect Shopee checkout commission cap proportionally across items.
                gross = (gross / sumRawGross) * convCapped;
            }
            gross = Math.max(0, gross);

            let mcnFee = row._explicit_mcn;
            if (mcnFee === null) {
                if (convMcnFee > 0) {
                    const weight = sumRawGross > 0 && row._raw_gross !== null
                        ? Math.max(0, row._raw_gross) / sumRawGross
                        : 1 / count;
                    mcnFee = convMcnFee * weight;
                } else if (convMcnRate > 0) {
                    mcnFee = gross * convMcnRate;
                } else {
                    mcnFee = 0;
                }
            }
            mcnFee = Math.max(0, mcnFee);

            const net = row._explicit_net !== null
                ? Math.max(0, row._explicit_net)
                : Math.max(0, gross - mcnFee);

            const { _raw_gross, _explicit_net, _explicit_mcn, _raw, ...clean } = row;
            void _raw_gross;
            void _explicit_net;
            void _explicit_mcn;
            out.push({
                ...clean,
                commission: Number(gross.toFixed(2)),
                mcn_fee: Number(mcnFee.toFixed(2)),
                net_commission: Number(net.toFixed(2)),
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

    return {
        ok: true,
        mode: detectedMode,
        navigated,
        fetched_pages: fetchedPages,
        total_available: Math.max(totalAvailable, allItems.length),
        truncated: truncated || cursorOut !== null,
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
