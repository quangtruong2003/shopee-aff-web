const key = document.querySelector('#plain-key');
const status = document.querySelector('#copy-status');

document.querySelector('#copy-key').addEventListener('click', async () => {
    try {
        await navigator.clipboard.writeText(key.value);
        status.textContent = 'Đã sao chép.';
        status.dataset.state = 'success';
    } catch {
        key.select();
        status.textContent = 'Nhấn Ctrl+C hoặc Cmd+C để sao chép.';
        status.dataset.state = 'warning';
    }
});
