const reminderKey = 'home-screen-install';
const reminderDelay = 7 * 24 * 60 * 60 * 1000;

export function initHomeScreenInstall(closeSiteMenu, showToast) {
    const mobile = /Android|iPhone|iPad|iPod/.test(navigator.userAgent)
        || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    if (!mobile || navigator.standalone || window.matchMedia('(display-mode: standalone)').matches) return;

    const invite = document.querySelector('[data-install-invite]');
    if (!invite) return;
    const supportsInstall = typeof navigator.install === 'function';
    let prompt = null;
    let reminder = null;
    try { reminder = localStorage.getItem(reminderKey); } catch { /* Storage may be blocked. */ }

    const root = document.documentElement;
    root.toggleAttribute('data-install-available', supportsInstall && reminder !== 'installed');
    const timer = setTimeout(() => {
        if (reminder !== 'installed' && Number(reminder) <= Date.now()) invite.hidden = false;
    }, 5000);

    function dismiss(value = String(Date.now() + reminderDelay)) {
        clearTimeout(timer);
        if (invite.contains(document.activeElement)) document.querySelector('main')?.focus({ preventScroll: true });
        invite.hidden = true;
        try { localStorage.setItem(reminderKey, value); } catch { /* Storage may be blocked. */ }
    }

    function installed() {
        dismiss('installed');
        prompt = null;
        root.removeAttribute('data-install-available');
    }

    window.addEventListener('appinstalled', installed);
    window.addEventListener('beforeinstallprompt', (event) => {
        event.preventDefault();
        prompt = event;
        root.setAttribute('data-install-available', '');
    });
    invite.querySelector('[data-install-dismiss]').addEventListener('click', () => dismiss());
    document.addEventListener('click', async (event) => {
        if (!event.target.closest('[data-install-open]') || !root.hasAttribute('data-install-available')) return;
        closeSiteMenu({ instant: true });
        dismiss();
        const request = prompt;
        prompt = null;
        root.removeAttribute('data-install-available');
        try {
            if (supportsInstall) {
                await navigator.install();
                installed();
            } else {
                await request.prompt();
                if ((await request.userChoice).outcome === 'accepted') installed();
            }
        } catch (error) {
            if (supportsInstall) root.setAttribute('data-install-available', '');
            if (error.name !== 'AbortError') showToast('Không thể mở cửa sổ cài đặt.', 'error');
        }
    });
}
