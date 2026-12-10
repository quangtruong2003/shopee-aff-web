importScripts('product.js');

const protectedStorage = chrome.storage.local.setAccessLevel({ accessLevel: 'TRUSTED_CONTEXTS' });
const storefronts = ['https://shopee.vn/*', 'https://www.shopee.vn/*'];

chrome.storage.onChanged.addListener((changes, area) => {
    if (area !== 'local' || !changes.auto) return;
    chrome.tabs.query({ url: storefronts }).then((tabs) => {
        for (const tab of tabs) {
            chrome.tabs.sendMessage(tab.id, { type: 'hub:toggleAuto', enabled: changes.auto.newValue }).catch(() => {});
        }
    }).catch(() => {});
});

chrome.runtime.onMessage.addListener((message, sender, respond) => {
    if (sender.id !== chrome.runtime.id || !sender.tab || sender.frameId !== 0 || !sender.url) return;
    const identity = productIdentity(sender.url);
    if (message.type === 'hub:autoEnabled') {
        protectedStorage.then(() => chrome.storage.local.get('auto')).then(({ auto }) => respond(Boolean(auto)), () => respond(false));
        return true;
    }
    if (message.type !== 'hub:sync' || !identity || message.product?.item_id !== identity.item_id
        || message.product?.shop_id !== identity.shop_id) return;

    submit(message).then(respond, () => respond({ ok: false, message: 'Không kết nối được Hub.' }));
    return true;
});

async function submit({ product, automatic }) {
    await protectedStorage;
    const { baseUrl, key, auto } = await chrome.storage.local.get(['baseUrl', 'key', 'auto']);
    if (automatic && !auto) return { ok: false, message: 'Đồng bộ tự động đã tắt.' };
    if (!baseUrl || !key) return { ok: false, message: 'Hãy lưu URL và API Key trong Cài đặt.' };

    const response = await fetch(baseUrl + '/api/v1/products/ingest', {
        method: 'POST',
        redirect: 'error',
        credentials: 'omit',
        headers: { 'X-API-Key': key, Accept: 'application/json', 'Content-Type': 'application/json' },
        body: JSON.stringify(product),
        signal: AbortSignal.timeout(7000),
    });
    const body = await response.json().catch(() => null);

    return response.ok && body?.status === 'success'
        ? { ok: true, message: 'Đã đồng bộ ' + product.product_name + '.' }
        : { ok: false, message: body?.message || 'Hub trả lỗi HTTP ' + response.status + '.' };
}
