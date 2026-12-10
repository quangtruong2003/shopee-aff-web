const form = document.querySelector('#settings');
const baseInput = document.querySelector('#base-url');
const keyInput = document.querySelector('#key');
const status = document.querySelector('#status');
const saveButton = document.querySelector('#save');
let current = {};

saveButton.disabled = true;
chrome.storage.local.get(['baseUrl', 'key']).then((settings) => {
    current = settings;
    baseInput.value = settings.baseUrl || '';
    if (settings.key) keyInput.placeholder = 'Đã lưu. Để trống để giữ key.';
}).catch(() => {
    status.textContent = 'Không đọc được cài đặt đã lưu.';
    status.dataset.state = 'error';
}).finally(() => {
    saveButton.disabled = false;
});

const pattern = (url) => url.protocol + '//' + url.hostname + '/*';
const setStatus = (message, state = 'info') => {
    status.textContent = message;
    status.dataset.state = state;
};

form.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (saveButton.disabled) return;

    let url;
    try {
        url = new URL(baseInput.value.trim());
    } catch {
        setStatus('Nhập URL hợp lệ của Hub.', 'error');
        baseInput.focus();
        return;
    }

    const localHttp = url.protocol === 'http:' && ['localhost', '127.0.0.1'].includes(url.hostname);
    if ((!localHttp && url.protocol !== 'https:') || url.username || url.password || url.search || url.hash || url.pathname !== '/') {
        setStatus('Nhập URL gốc HTTPS, hoặc HTTP cho localhost và 127.0.0.1.', 'error');
        baseInput.focus();
        return;
    }

    const key = keyInput.value.trim() || (url.origin === current.baseUrl ? current.key : '');
    if (!key) {
        setStatus('Nhập API Key cho URL này.', 'error');
        keyInput.focus();
        return;
    }

    saveButton.disabled = true;
    saveButton.setAttribute('aria-busy', 'true');
    setStatus('Đang lưu kết nối…');
    try {
        if (!await chrome.permissions.request({ origins: [pattern(url)] })) {
            setStatus('Cần cấp quyền truy cập Hub để lưu kết nối.', 'warning');
            return;
        }
        const previous = current.baseUrl ? pattern(new URL(current.baseUrl)) : null;
        const settings = { baseUrl: url.origin, key };
        await chrome.storage.local.set(settings);
        current = settings;
        if (previous && previous !== pattern(url)) {
            await chrome.permissions.remove({ origins: [previous] }).catch(() => {});
        }
        keyInput.value = '';
        keyInput.placeholder = 'Đã lưu. Để trống để giữ key.';
        setStatus('Đã lưu kết nối.', 'success');
    } catch {
        setStatus('Không lưu được kết nối.', 'error');
    } finally {
        saveButton.disabled = false;
        saveButton.removeAttribute('aria-busy');
    }
});
