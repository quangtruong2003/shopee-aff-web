let auto = false;
let lastAttempt;
let pending;
let timer;
const observer = new MutationObserver(schedule);

function schedule() {
    if (!timer) {
        timer = setTimeout(() => {
            timer = undefined;
            if (auto) void sync(true).catch(() => {});
        }, 300);
    }
}

function toggleAuto(enabled) {
    auto = enabled;
    if (auto) {
        observer.observe(document.documentElement, { childList: true, subtree: true, characterData: true });
        schedule();
    } else {
        observer.disconnect();
    }
}

async function sync(automatic) {
    const product = readProduct();
    if (!product) return { ok: false, message: 'Hãy mở trang chi tiết Shopee và chờ thông tin tải xong.' };
    const identity = product.shop_id + '/' + product.item_id;
    if (pending?.identity === identity) return pending.request;
    if (automatic && identity === lastAttempt) return { ok: true };

    lastAttempt = identity;
    const request = chrome.runtime.sendMessage({ type: 'hub:sync', product, automatic });
    pending = { identity, request };
    try {
        return await request;
    } finally {
        if (pending?.request === request) pending = undefined;
    }
}

chrome.runtime.onMessage.addListener((message, sender, respond) => {
    if (sender.id !== chrome.runtime.id) return;
    if (message.type === 'hub:toggleAuto') {
        toggleAuto(message.enabled);
    } else if (message.type === 'hub:syncTab') {
        sync(false).then(respond, () => respond({ ok: false, message: 'Không gửi được dữ liệu từ tab này.' }));
        return true;
    }
});

chrome.runtime.sendMessage({ type: 'hub:autoEnabled' }).then(toggleAuto, () => {});
