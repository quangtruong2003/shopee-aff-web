const button = document.querySelector('#sync');
const checkbox = document.querySelector('#auto');
const status = document.querySelector('#status');
const optionsButton = document.querySelector('#options');

const setStatus = (message, state = 'info') => {
    status.textContent = message;
    status.dataset.state = state;
};

chrome.storage.local.get(['auto', 'baseUrl', 'key']).then(({ auto, baseUrl, key }) => {
    checkbox.checked = Boolean(auto);
    setStatus(baseUrl && key ? 'URL và API Key đã lưu.' : 'Chưa cấu hình URL và API Key.', baseUrl && key ? 'success' : 'warning');
}).catch(() => {
    setStatus('Không đọc được cài đặt tiện ích.', 'error');
});

checkbox.addEventListener('change', async () => {
    const enabled = checkbox.checked;
    checkbox.disabled = true;
    setStatus('Đang lưu tùy chọn…');
    try {
        await chrome.storage.local.set({ auto: enabled });
        setStatus(enabled ? 'Đã bật tự đồng bộ.' : 'Đã tắt tự đồng bộ.', 'success');
    } catch {
        setStatus('Không lưu được tùy chọn tự đồng bộ.', 'error');
        checkbox.checked = !enabled;
    } finally {
        checkbox.disabled = false;
    }
});

button.addEventListener('click', async () => {
    button.disabled = true;
    button.setAttribute('aria-busy', 'true');
    setStatus('Đang đọc sản phẩm…');
    try {
        const [tab] = await chrome.tabs.query({ active: true, currentWindow: true });
        if (!tab?.id) {
            setStatus('Hãy mở trang sản phẩm trên shopee.vn.', 'error');
            return;
        }

        const result = await chrome.tabs.sendMessage(tab.id, { type: 'hub:syncTab' });
        if (!result?.message) {
            setStatus('Không nhận được kết quả đồng bộ. Hãy tải lại trang Shopee.', 'error');
            return;
        }

        setStatus(result.message, result.ok ? 'success' : 'error');
    } catch {
        setStatus('Hãy mở hoặc tải lại trang sản phẩm trên shopee.vn.', 'error');
    } finally {
        button.disabled = false;
        button.removeAttribute('aria-busy');
    }
});

optionsButton.addEventListener('click', async () => {
    try {
        await chrome.runtime.openOptionsPage();
    } catch {
        setStatus('Không mở được cài đặt kết nối.', 'error');
    }
});
